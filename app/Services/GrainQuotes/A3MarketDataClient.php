<?php

namespace App\Services\GrainQuotes;

use Exception;

/**
 * Cliente mínimo del WebSocket público del "Visor de precios" de A3 Mercados (ex Matba-Rofex).
 *
 * El visor gratuito (visordeprecios.a3mercados.com.ar) se conecta como invitado, sin sesión ni token,
 * a wss://visordeprecios.a3mercados.com.ar/ws y se suscribe a market data con:
 *   {"_req":"S","topicType":"md","topics":["md.<securityId>", ...],"replace":false}
 * El servidor responde con ticks "M:<campos separados por |>" (ver constantes F_*).
 *
 * Se implementa a mano (sin librería) porque sólo hace falta conectar, suscribirse y leer el primer lote de ticks.
 */
class A3MarketDataClient
{
    private const HOST = 'visordeprecios.a3mercados.com.ar';
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    // Posición de cada campo en el tick "M:" (enum del JS del visor). STL = ajuste, REFP = ajuste anterior de referencia.
    public const F_ID = 0;
    public const F_LAST = 6;
    public const F_STL = 17;
    public const F_STLD = 18;
    public const F_REFP = 19;
    public const F_REFD = 20;

    // Una vez llegado el primer tick, se espera este margen por si el resto viene en otro mensaje.
    // Los ids que no existen (ej. un mes sin contrato) nunca responden, así que no se puede esperar a "todos".
    private const GRACE_SECONDS = 1.5;

    /**
     * @param string[] $securityIds ej. ['rx_DDA_TRI_ROS_DIC26', 'rx_DDA_TRI_ROS_P_DISPO']
     * @return array<string, string[]> securityId => campos del tick
     */
    public function fetchTicks(array $securityIds, int $timeoutSeconds = 15): array
    {
        $socket = $this->connect($timeoutSeconds);

        try {
            $this->sendText($socket, json_encode([
                '_req' => 'S',
                'topicType' => 'md',
                'topics' => array_map(fn ($id) => "md.{$id}", array_values($securityIds)),
                'replace' => false,
            ]));

            $wanted = array_flip($securityIds);
            $ticks = [];
            $deadline = microtime(true) + $timeoutSeconds;

            while (count($ticks) < count($wanted) && ($remaining = $deadline - microtime(true)) > 0) {
                $message = $this->readMessage($socket, $remaining);

                if ($message === null) {
                    break;
                }

                foreach ($this->splitTicks($message) as $tick) {
                    if (!str_starts_with($tick, 'M:')) {
                        continue;
                    }

                    $fields = explode('|', substr($tick, 2));

                    if (isset($wanted[$fields[self::F_ID]])) {
                        $ticks[$fields[self::F_ID]] = $fields;
                        $deadline = min($deadline, microtime(true) + self::GRACE_SECONDS);
                    }
                }
            }

            return $ticks;
        } finally {
            @fclose($socket);
        }
    }

    /** @return resource */
    private function connect(int $timeoutSeconds)
    {
        $context = stream_context_create(['ssl' => ['SNI_enabled' => true, 'peer_name' => self::HOST]]);
        $socket = @stream_socket_client('ssl://' . self::HOST . ':443', $errno, $errstr, $timeoutSeconds, STREAM_CLIENT_CONNECT, $context);

        if (!$socket) {
            throw new Exception("No se pudo conectar al WebSocket de A3 Mercados ({$errno}: {$errstr})");
        }

        stream_set_timeout($socket, $timeoutSeconds);

        $key = base64_encode(random_bytes(16));
        fwrite($socket, implode("\r\n", [
            'GET /ws?session_id=&conn_id= HTTP/1.1',
            'Host: ' . self::HOST,
            'Upgrade: websocket',
            'Connection: Upgrade',
            "Sec-WebSocket-Key: {$key}",
            'Sec-WebSocket-Version: 13',
            'Origin: https://' . self::HOST,
            'User-Agent: ' . self::USER_AGENT,
        ]) . "\r\n\r\n");

        $headers = '';
        while (!str_contains($headers, "\r\n\r\n")) {
            $line = fgets($socket);
            if ($line === false) {
                fclose($socket);
                throw new Exception('El WebSocket de A3 Mercados cerró la conexión durante el handshake');
            }
            $headers .= $line;
        }

        if (!preg_match('#^HTTP/1\.1 101#', $headers)) {
            fclose($socket);
            throw new Exception('El WebSocket de A3 Mercados rechazó el handshake: ' . strtok($headers, "\r\n"));
        }

        return $socket;
    }

    // Los ticks llegan como texto suelto ("X:{...}", "pong") o como array JSON de strings (["M:...","M:..."])
    private function splitTicks(string $message): array
    {
        if (str_starts_with($message, '[')) {
            $decoded = json_decode($message, true);
            return is_array($decoded) ? array_filter($decoded, 'is_string') : [];
        }

        return [$message];
    }

    /** @param resource $socket */
    private function sendText($socket, string $payload, int $opcode = 0x1): void
    {
        $length = strlen($payload);
        $header = chr(0x80 | $opcode);

        if ($length < 126) {
            $header .= chr(0x80 | $length);
        } elseif ($length < 65536) {
            $header .= chr(0x80 | 126) . pack('n', $length);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $length);
        }

        // Los frames del cliente siempre van enmascarados (RFC 6455)
        $mask = random_bytes(4);
        $masked = '';
        for ($i = 0; $i < $length; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }

        fwrite($socket, $header . $mask . $masked);
    }

    /**
     * Lee un mensaje de texto completo (uniendo fragmentos). Devuelve null si se agotó el tiempo o se cerró la conexión.
     * @param resource $socket
     */
    private function readMessage($socket, float $timeoutSeconds): ?string
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $message = '';

        while (true) {
            $head = $this->readExact($socket, 2, $deadline);
            if ($head === null) {
                return null;
            }

            $fin = (ord($head[0]) & 0x80) !== 0;
            $opcode = ord($head[0]) & 0x0F;
            $masked = (ord($head[1]) & 0x80) !== 0;
            $length = ord($head[1]) & 0x7F;

            if ($length === 126) {
                $ext = $this->readExact($socket, 2, $deadline);
                $length = $ext === null ? null : unpack('n', $ext)[1];
            } elseif ($length === 127) {
                $ext = $this->readExact($socket, 8, $deadline);
                $length = $ext === null ? null : unpack('J', $ext)[1];
            }

            if ($length === null) {
                return null;
            }

            $mask = $masked ? $this->readExact($socket, 4, $deadline) : '';
            $payload = $length > 0 ? $this->readExact($socket, $length, $deadline) : '';

            if ($mask === null || $payload === null) {
                return null;
            }

            if ($masked) {
                for ($i = 0; $i < $length; $i++) {
                    $payload[$i] = $payload[$i] ^ $mask[$i % 4];
                }
            }

            switch ($opcode) {
                case 0x8: // close
                    return null;
                case 0x9: // ping -> pong
                    $this->sendText($socket, $payload, 0xA);
                    continue 2;
                case 0xA: // pong
                    continue 2;
            }

            $message .= $payload;

            if ($fin) {
                return $message;
            }
        }
    }

    /** @param resource $socket */
    private function readExact($socket, int $length, float $deadline): ?string
    {
        $buffer = '';

        while (strlen($buffer) < $length) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                return null;
            }

            stream_set_timeout($socket, (int) floor($remaining), (int) (($remaining - floor($remaining)) * 1_000_000));
            $chunk = fread($socket, $length - strlen($buffer));

            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($socket);
                if ($meta['timed_out'] || $meta['eof']) {
                    return null;
                }
                continue;
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }
}
