<?php

namespace App\Services\GrainQuotes;

use DOMDocument;
use DOMXPath;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Arma el "Flash de Cotizaciones" de granos (mismo formato que publicaba la Bolsa de Cereales)
 * consultando directamente las fuentes originales, todas públicas y sin Cloudflare ni APIs pagas:
 *
 *  - Disponibles "Rosario $/t"   -> Pizarra de la Cámara Arbitral de la Bolsa de Comercio de Rosario (HTML)
 *  - Disponibles "A3 Mercados"    -> WebSocket público del visor de A3 Mercados (contrato XXX.ROS.P/DISPO)
 *  - Futuros A3 Mercados          -> mismo WebSocket, contrato de futuro Rosario más cercano (mes siguiente en adelante)
 *  - FOB MAGyP / FAS MAGyP        -> página de cotizaciones diarias del Ministerio de Agricultura (HTML)
 *  - CBOT                         -> API de gráficos de Yahoo Finance (futuro continuo, convertido de cents/bu a US$/t)
 *
 * Si una fuente falla, sus filas se completan con las del registro anterior (ver $fallback en build()).
 */
class GrainQuoteScraper
{
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const BCR_URL = 'https://www.cac.bcr.com.ar/es/precios-de-pizarra';
    private const MAGYP_URL = 'https://www.magyp.gob.ar/mercadosagropecuarios/precios.php';
    private const YAHOO_URL = 'https://query1.finance.yahoo.com/v8/finance/chart/';

    private const SECTION_DISPONIBLES = 'Disponibles';
    private const SECTION_FUTUROS = 'Futuros A3 Mercados';
    private const SECTION_FOB = 'FOB MAGyP';
    private const SECTION_CBOT = 'CBOT';
    private const SECTION_FAS = 'FAS MAGyP';

    // Por grano: clase del cartel en la pizarra BCR, prefijo del contrato en A3, bloque en MAGyP y futuro CBOT (null = no cotiza)
    private const GRAINS = [
        'trigo' => ['bcr' => 'board-trigo', 'a3' => 'TRI', 'magyp' => 'Trigo pan', 'cbot' => 'ZW=F', 'bushels_per_ton' => 36.7437],
        'maiz' => ['bcr' => 'board-maiz', 'a3' => 'MAI', 'magyp' => 'Maiz', 'cbot' => 'ZC=F', 'bushels_per_ton' => 39.3679],
        'soja' => ['bcr' => 'board-soja', 'a3' => 'SOJ', 'magyp' => 'Soja', 'cbot' => 'ZS=F', 'bushels_per_ton' => 36.7437],
        'girasol' => ['bcr' => 'board-girasol', 'a3' => 'GIR', 'magyp' => 'Girasol', 'cbot' => null, 'bushels_per_ton' => null],
    ];

    // Cuántos meses hacia adelante se buscan contratos de futuro en A3
    private const A3_FUTURE_MONTHS_AHEAD = 12;

    private const MONTHS_ES = ['ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'];
    private const MONTHS_EN_TO_ES = [
        'Jan' => 'Ene', 'Feb' => 'Feb', 'Mar' => 'Mar', 'Apr' => 'Abr', 'May' => 'May', 'Jun' => 'Jun',
        'Jul' => 'Jul', 'Aug' => 'Ago', 'Sep' => 'Sep', 'Oct' => 'Oct', 'Nov' => 'Nov', 'Dec' => 'Dic',
    ];

    /** @var string[] errores de las fuentes que fallaron en la última corrida */
    private array $errors = [];

    public function __construct(private A3MarketDataClient $a3Client)
    {
    }

    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @param array|null $previous el JSON 'data' del último registro guardado, para completar fuentes que fallen
     * @return array{fecha: string, granos: array<string, array<string, array<int, array{mercado: string, posicion: ?string, variacion: ?string, precio: ?string}>>>}
     */
    public function build(?array $previous = null): array
    {
        $this->errors = [];

        $bcr = $this->attempt('Pizarra BCR', fn () => $this->fetchBcr());
        $a3 = $this->attempt('A3 Mercados', fn () => $this->fetchA3());
        $magyp = $this->attempt('MAGyP', fn () => $this->fetchMagyp());
        $cbot = $this->attempt('CBOT (Yahoo Finance)', fn () => $this->fetchCbot());

        $granos = [];

        foreach (self::GRAINS as $grano => $config) {
            // [sección, índice dentro de la sección, fila nueva o null si la fuente falló]
            $slots = [
                [self::SECTION_DISPONIBLES, 0, $bcr === null ? null : ($bcr[$grano] ?? $this->emptyRow('Rosario $/t'))],
                [self::SECTION_DISPONIBLES, 1, $a3 === null ? null : ($a3[$grano]['disponible'] ?? $this->emptyRow('A3 Mercados'))],
                [self::SECTION_FUTUROS, 0, $a3 === null ? null : ($a3[$grano]['futuro'] ?? $this->emptyRow('Rosario US$/t'))],
                [self::SECTION_FOB, 0, $magyp === null ? null : ($magyp[$grano]['fob'] ?? $this->emptyRow('Spot US$/t'))],
            ];

            if ($config['cbot'] !== null) {
                $slots[] = [self::SECTION_CBOT, 0, $cbot === null ? null : ($cbot[$grano] ?? $this->emptyRow('US$/t'))];
            }

            $slots[] = [self::SECTION_FAS, 0, $magyp === null ? null : ($magyp[$grano]['fas'] ?? $this->emptyRow('Valor de Mercado'))];

            foreach ($slots as [$section, $index, $row]) {
                $fallback = $previous['granos'][$grano][$section][$index] ?? null;
                $row ??= $fallback;

                if ($row !== null) {
                    $granos[$grano][$section][$index] = $row;
                }
            }
        }

        return [
            'fecha' => Carbon::now()->format('d/m/Y'),
            'granos' => $granos,
        ];
    }

    private function attempt(string $source, callable $fetch): ?array
    {
        try {
            return $fetch();
        } catch (Exception $e) {
            $this->errors[$source] = $e->getMessage();
            Log::warning("Cotizaciones de granos: falló la fuente {$source}", ['error' => $e->getMessage()]);
            return null;
        }
    }

    // ---------------------------------------------------------------- Pizarra BCR

    /** @return array<string, array> grano => fila "Rosario $/t" */
    private function fetchBcr(): array
    {
        $xpath = $this->loadHtml($this->get(self::BCR_URL));

        // "Precios Pizarra del día 27/11/2026"
        $title = $xpath->query("//div[contains(@class, 'board-prices')]/h3")->item(0)?->textContent ?? '';
        $posicion = preg_match('#(\d{2}/\d{2})/\d{4}#', $title, $m) ? $m[1] : null;

        $rows = [];
        foreach (self::GRAINS as $grano => $config) {
            $board = $xpath->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' {$config['bcr']} ')]")->item(0);
            if (!$board) {
                continue;
            }

            // Si no hubo operaciones figura "S/C" y un valor estimado "(E) $271.320,00": se toma el estimado
            $estimated = $xpath->query(".//span[contains(@class, 'price-sc-estimated')]", $board)->item(0);
            $priceNode = $estimated ?? $xpath->query(".//div[contains(@class, 'price')]", $board)->item(0);
            $precio = $priceNode ? $this->parseArgentineNumber(preg_replace('/\(E\)|\$|\s/u', '', $priceNode->textContent)) : null;

            $direction = $xpath->query(".//span[contains(@class, 'direction')]", $board)->item(0)?->getAttribute('class');
            $variacion = match (true) {
                $direction === null => null,
                str_contains($direction, 'arrow-up') => 'up',
                str_contains($direction, 'arrow-down') => 'down',
                default => 'equal',
            };

            $rows[$grano] = $this->row('Rosario $/t', $posicion, $variacion, $precio);
        }

        if (empty($rows)) {
            throw new Exception('No se encontraron cotizaciones en la pizarra de la BCR (posible cambio de estructura del HTML)');
        }

        return $rows;
    }

    // ---------------------------------------------------------------- A3 Mercados

    /** @return array<string, array{disponible: ?array, futuro: ?array}> */
    private function fetchA3(): array
    {
        // Candidatos de futuro: desde el mes siguiente (la Bolsa nunca mostraba el contrato del mes en curso)
        $months = [];
        for ($i = 1; $i <= self::A3_FUTURE_MONTHS_AHEAD; $i++) {
            $date = Carbon::now()->startOfMonth()->addMonthsNoOverflow($i);
            $months[] = ['code' => self::MONTHS_ES[$date->month - 1] . $date->format('y'), 'label' => ucfirst(strtolower(self::MONTHS_ES[$date->month - 1]))];
        }

        $ids = [];
        foreach (self::GRAINS as $config) {
            $ids[] = "rx_DDA_{$config['a3']}_ROS_P_DISPO";
            foreach ($months as $month) {
                $ids[] = "rx_DDA_{$config['a3']}_ROS_{$month['code']}";
            }
        }

        $ticks = $this->a3Client->fetchTicks($ids);

        if (empty($ticks)) {
            throw new Exception('El WebSocket de A3 Mercados no devolvió cotizaciones');
        }

        $rows = [];
        foreach (self::GRAINS as $grano => $config) {
            $dispo = $ticks["rx_DDA_{$config['a3']}_ROS_P_DISPO"] ?? null;
            $rows[$grano]['disponible'] = $dispo ? $this->a3Row('A3 Mercados', $dispo) : null;
            $rows[$grano]['futuro'] = null;

            foreach ($months as $month) {
                $tick = $ticks["rx_DDA_{$config['a3']}_ROS_{$month['code']}"] ?? null;
                $row = $tick ? $this->a3Row("Rosario {$month['label']} US$/t", $tick) : null;

                if ($row !== null && $row['precio'] !== null) {
                    $rows[$grano]['futuro'] = $row;
                    break;
                }
            }
        }

        return $rows;
    }

    // Usa el ajuste del día (STL); si todavía no hay, el ajuste anterior (REFP). La variación compara STL contra REFP.
    private function a3Row(string $mercado, array $tick): array
    {
        $field = fn (int $index) => isset($tick[$index]) && $tick[$index] !== '' ? $tick[$index] : null;

        $settlement = $field(A3MarketDataClient::F_STL);
        $reference = $field(A3MarketDataClient::F_REFP);

        $price = $settlement ?? $reference;
        $date = $settlement !== null ? $field(A3MarketDataClient::F_STLD) : $field(A3MarketDataClient::F_REFD);

        $variacion = null;
        if ($settlement !== null && $reference !== null) {
            $variacion = $this->compare((float) $settlement, (float) $reference);
        }

        $posicion = $date !== null ? Carbon::parse(substr($date, 0, 10))->format('d/m') : null;

        return $this->row($mercado, $posicion, $variacion, $price !== null ? (float) $price : null);
    }

    // ---------------------------------------------------------------- MAGyP

    /** @return array<string, array{fob: ?array, fas: ?array}> */
    private function fetchMagyp(): array
    {
        $html = $this->get(self::MAGYP_URL);

        // "Cotizaciones de granos a:  30/11/2026"
        $posicion = preg_match('#Cotizaciones de granos a:\s*(\d{2}/\d{2})/\d{4}#', $html, $m) ? $m[1] : null;

        $rows = [];
        foreach (self::GRAINS as $grano => $config) {
            // Cada producto está entre comentarios <!-- Soja --> ... <!-- /Soja -->
            $label = preg_quote($config['magyp'], '#');
            if (!preg_match("#<!--\s*{$label}\s*-->(.*?)<!--\s*/{$label}\s*-->#s", $html, $block)) {
                continue;
            }

            $fob = preg_match('#FOB:\s*([\d.,]+)\s*USD/t\s*<img src="_img/(\w+)\.png"#', $block[1], $f) ? $f : null;
            // "<span id="textoFasSoja"></span>:  593.235  $/t  <img src="_img/baja.png" />" (girasol agrega "(*)")
            $fas = preg_match('#</span>\s*(?:\(\*\))?:\s*([\d.,]+)\s*\$/t\s*<img src="_img/(\w+)\.png"#', $block[1], $f2) ? $f2 : null;

            $rows[$grano] = [
                'fob' => $fob ? $this->row('Spot US$/t', $posicion, $this->magypArrow($fob[2]), $this->parseArgentineNumber($fob[1])) : null,
                'fas' => $fas ? $this->row('Valor de Mercado', $posicion, $this->magypArrow($fas[2]), $this->parseArgentineNumber($fas[1])) : null,
            ];
        }

        if (empty($rows)) {
            throw new Exception('No se encontraron cotizaciones en la página de MAGyP (posible cambio de estructura del HTML)');
        }

        return $rows;
    }

    private function magypArrow(string $image): ?string
    {
        return match ($image) {
            'sube' => 'up',
            'baja' => 'down',
            'igual' => 'equal',
            default => null,
        };
    }

    // ---------------------------------------------------------------- CBOT (Yahoo Finance)

    /** @return array<string, array> grano => fila CBOT */
    private function fetchCbot(): array
    {
        $rows = [];

        foreach (self::GRAINS as $grano => $config) {
            if ($config['cbot'] === null) {
                continue;
            }

            $response = Http::timeout(20)
                ->withHeaders(['User-Agent' => self::USER_AGENT])
                ->get(self::YAHOO_URL . urlencode($config['cbot']), ['range' => '10d', 'interval' => '1d']);

            if (!$response->successful()) {
                throw new Exception("Yahoo Finance respondió HTTP {$response->status()} para {$config['cbot']}");
            }

            $result = $response->json('chart.result.0');
            $closes = $result['indicators']['quote'][0]['close'] ?? [];
            $timestamps = $result['timestamp'] ?? [];

            // Cierres diarios válidos (Yahoo deja null en días sin dato)
            $series = [];
            foreach ($timestamps as $i => $timestamp) {
                if (isset($closes[$i])) {
                    $series[] = [$timestamp, (float) $closes[$i]];
                }
            }

            if (empty($series)) {
                throw new Exception("Yahoo Finance no devolvió cierres para {$config['cbot']}");
            }

            // Cotiza en centavos de dólar por bushel -> US$/t
            $toTon = fn (float $cents) => round($cents / 100 * $config['bushels_per_ton'], 2);

            [$timestamp, $last] = end($series);
            $prev = count($series) > 1 ? $series[count($series) - 2][1] : null;

            // shortName trae el mes del contrato vigente, ej. "Soybean Futures,Jan-2027"
            $month = preg_match('/,\s*([A-Z][a-z]{2})-\d/', $result['meta']['shortName'] ?? '', $m) ? (self::MONTHS_EN_TO_ES[$m[1]] ?? null) : null;

            $rows[$grano] = $this->row(
                $month ? "{$month}. US$/t" : 'US$/t',
                // Las barras diarias vienen fechadas a la medianoche de la zona del exchange que informa Yahoo
                Carbon::createFromTimestamp($timestamp, $result['meta']['exchangeTimezoneName'] ?? 'America/New_York')->format('d/m'),
                $prev !== null ? $this->compare($toTon($last), $toTon($prev)) : null,
                $toTon($last)
            );
        }

        return $rows;
    }

    // ---------------------------------------------------------------- helpers

    private function get(string $url): string
    {
        $response = Http::timeout(30)->withHeaders(['User-Agent' => self::USER_AGENT])->get($url);

        if (!$response->successful()) {
            throw new Exception("HTTP {$response->status()} al consultar {$url}");
        }

        return $response->body();
    }

    private function loadHtml(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    private function row(string $mercado, ?string $posicion, ?string $variacion, ?float $precio): array
    {
        return [
            'mercado' => $mercado,
            'posicion' => $posicion,
            'variacion' => $precio === null ? null : $variacion,
            'precio' => $precio === null ? null : $this->formatPrice($precio),
        ];
    }

    private function emptyRow(string $mercado): array
    {
        return $this->row($mercado, null, null, null);
    }

    private function compare(float $current, float $previous): string
    {
        return match (true) {
            $current > $previous => 'up',
            $current < $previous => 'down',
            default => 'equal',
        };
    }

    // Mismo formato que publicaba la Bolsa: sin separador de miles y con decimales sólo si los hay ("295000", "208.16")
    private function formatPrice(float $value): string
    {
        $formatted = number_format($value, 2, '.', '');

        return str_contains($formatted, '.') ? rtrim(rtrim($formatted, '0'), '.') : $formatted;
    }

    // "4.202,636" o "295.000,00" -> float. null si no es numérico (ej. "S/C")
    private function parseArgentineNumber(string $raw): ?float
    {
        $raw = trim($raw);

        if ($raw === '' || !preg_match('/^-?[\d.,]+$/', $raw)) {
            return null;
        }

        $normalized = str_replace(',', '.', str_replace('.', '', $raw));

        return is_numeric($normalized) ? (float) $normalized : null;
    }
}
