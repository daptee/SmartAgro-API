<?php

namespace App\Http\Controllers;

use App\Models\GrainQuote;
use App\Models\Audith;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Services\GrainQuotes\GrainQuoteScraper;
use Illuminate\Support\Carbon;
use Exception;

class GrainQuoteController extends Controller
{
    // GET - Arma el Flash de Cotizaciones de granos desde las fuentes originales (BCR, A3, MAGyP, CBOT) y actualiza el mes en curso (público, sin token)
    public function refresh(Request $request, GrainQuoteScraper $scraper)
    {
        $message = "Error al actualizar las cotizaciones de granos";
        $action = "Actualizar cotizaciones de granos (público)";
        $data = null;
        $warnings = [];

        try {
            // El registro anterior se usa para completar las filas de una fuente que falle en esta corrida
            $previous = GrainQuote::orderBy('periodo', 'desc')->first();

            $granos = $scraper->build($previous?->data);
            $warnings = $scraper->errors();

            if ($this->countQuotes($granos) === 0) {
                throw new Exception("No se pudieron obtener cotizaciones de ninguna fuente: " . json_encode($warnings, JSON_UNESCAPED_UNICODE));
            }

            // Solo se actualiza el registro del mes en curso; los meses anteriores quedan como historial
            $periodo = Carbon::now()->format('Y-m');

            $data = GrainQuote::updateOrCreate(
                ['periodo' => $periodo],
                ['data' => $granos]
            );
            // updateOrCreate no toca updated_at si el JSON no cambió respecto a la última corrida;
            // se fuerza para que updated_at siempre refleje la última vez que el refresh trajo este dato.
            $data->touch();

            Audith::new(Auth::user()->id ?? null, $action, $request->all(), 200, compact("data", "warnings"));
        } catch (Exception $e) {
            Audith::new(Auth::user()->id ?? null, $action, $request->all(), 500, $e->getMessage());
            return response(["message" => $message, "error" => $e->getMessage()], 500);
        }

        return response(compact("data", "warnings"));
    }

    // GET LATEST - Retorna el período más actual guardado (público, sin token)
    public function latest(Request $request)
    {
        $message = "Error al obtener las últimas cotizaciones de granos";
        $action = "Últimas cotizaciones de granos (público)";
        $data = null;

        try {
            $data = GrainQuote::orderBy('periodo', 'desc')->first();

            Audith::new(Auth::user()->id ?? null, $action, $request->all(), 200, compact("data"));
        } catch (Exception $e) {
            Audith::new(Auth::user()->id ?? null, $action, $request->all(), 500, $e->getMessage());
            return response(["message" => $message, "error" => $e->getMessage()], 500);
        }

        return response(compact("data"));
    }

    private function countQuotes(array $granos): int
    {
        $total = 0;

        foreach ($granos['granos'] ?? [] as $sections) {
            foreach ($sections as $rows) {
                $total += count($rows);
            }
        }

        return $total;
    }
}
