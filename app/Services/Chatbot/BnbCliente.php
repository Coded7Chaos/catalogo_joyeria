<?php

namespace App\Services\Chatbot;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Client for Banco Nacional de Bolivia's Open Banking "QR Simple" API, as described in
 * "Documentacion QR API Market 2026" (auth/token, getQRWithImageAsync, getQRStatusAsync, CancelQRByIdAsync).
 *
 * Every call needs a Bearer token that BNB issues for the accountId and authorizationId it gives the store.
 */
class BnbCliente
{
    /** QR states as BNB numbers them. */
    public const NO_USADO = 1;

    public const USADO = 2;

    public const EXPIRADO = 3;

    public const CON_ERROR = 4;

    private const CACHE_TOKEN = 'bnb.token';

    public function configurado(): bool
    {
        return filled(config('chatbot.bnb.account_id')) && filled(config('chatbot.bnb.authorization_id'));
    }

    /**
     * Generates a one-time QR for an amount.
     *
     * @return array{id: string, imagen: string} BNB's QR id and the PNG image bytes.
     */
    public function generarQr(float $monto, string $glosa, Carbon $vence, string $datosAdicionales = ''): array
    {
        $respuesta = $this->llamar('getQRWithImageAsync', [
            'currency' => config('chatbot.bnb.moneda'),
            'gloss' => mb_substr($glosa, 0, 100),
            'amount' => round($monto, 2),
            'singleUse' => true,
            'expirationDate' => $vence->toDateString(),
            'additionalData' => $datosAdicionales,
            'destinationAccountId' => (string) config('chatbot.bnb.cuenta_destino'),
        ]);

        $id = $respuesta['id'] ?? null;
        $imagen = $this->bytesDeImagen($respuesta['qr'] ?? null);
        if (blank($id) || $imagen === null) {
            throw new RuntimeException('BNB no devolvió el QR generado.');
        }

        return ['id' => (string) $id, 'imagen' => $imagen];
    }

    /**
     * Reads a QR's state from BNB.
     *
     * @return array{estado: int, voucher: ?string}
     */
    public function estado(string $qrId): array
    {
        $respuesta = $this->llamar('getQRStatusAsync', ['qrId' => $this->idNumerico($qrId)]);
        $voucher = $respuesta['voucherId'] ?? null;

        return [
            'estado' => (int) ($respuesta['statusId'] ?? 0),
            'voucher' => blank($voucher) || (string) $voucher === '0' ? null : (string) $voucher,
        ];
    }

    /** Cancels a one-time QR that has not been paid yet. */
    public function anular(string $qrId): void
    {
        $this->llamar('CancelQRByIdAsync', ['qrId' => $this->idNumerico($qrId)]);
    }

    /**
     * Changes the authorizationId. BNB asks for this once before the first use, and the new value
     * then goes in BNB_AUTHORIZATION_ID.
     */
    public function cambiarAutorizacion(string $nueva): void
    {
        $respuesta = $this->http()
            ->withToken($this->token())
            ->post($this->urlAutenticacion('UpdateCredentials'), [
                'AccountId' => config('chatbot.bnb.account_id'),
                'actualAuthorizationId' => config('chatbot.bnb.authorization_id'),
                'newAuthorizationId' => $nueva,
            ]);

        $this->exigirExito($respuesta, 'cambiar la clave');
        Cache::forget(self::CACHE_TOKEN);
    }

    /** Calls a QR Simple method, getting a new token once if BNB refuses the cached one. */
    private function llamar(string $metodo, array $datos): array
    {
        $url = rtrim(config('chatbot.bnb.url_qr'), '/').'/'.$metodo;

        $respuesta = $this->http()->withToken($this->token())->post($url, $datos);
        if ($respuesta->status() === 401) {
            Cache::forget(self::CACHE_TOKEN);
            $respuesta = $this->http()->withToken($this->token())->post($url, $datos);
        }

        return $this->exigirExito($respuesta, $metodo);
    }

    private function token(): string
    {
        if (! $this->configurado()) {
            throw new RuntimeException('Faltan BNB_ACCOUNT_ID y BNB_AUTHORIZATION_ID en el .env.');
        }

        // BNB's documentation does not say how long a token lasts, so it is kept for a short time.
        return Cache::remember(self::CACHE_TOKEN, now()->addMinutes(20), function () {
            $respuesta = $this->http()->post($this->urlAutenticacion('token'), [
                'accountId' => config('chatbot.bnb.account_id'),
                'authorizationId' => config('chatbot.bnb.authorization_id'),
            ]);
            $datos = $this->exigirExito($respuesta, 'obtener el token');
            $token = $datos['message'] ?? null;
            if (! is_string($token) || $token === '') {
                throw new RuntimeException('BNB no devolvió el token.');
            }

            return $token;
        });
    }

    /** BNB answers 200 with success false when something is wrong, so both are checked. */
    private function exigirExito(Response $respuesta, string $que): array
    {
        $datos = $respuesta->json();
        if (! $respuesta->successful() || ! is_array($datos) || ($datos['success'] ?? false) !== true) {
            $mensaje = is_array($datos) && is_string($datos['message'] ?? null) ? $datos['message'] : 'HTTP '.$respuesta->status();

            throw new RuntimeException("BNB no pudo {$this->verbo($que)}: ".mb_substr($mensaje, 0, 200));
        }

        return $datos;
    }

    private function verbo(string $que): string
    {
        return match ($que) {
            'getQRWithImageAsync' => 'generar el QR',
            'getQRStatusAsync' => 'consultar el QR',
            'CancelQRByIdAsync' => 'anular el QR',
            default => $que,
        };
    }

    /** The image comes as a byte array; .NET usually sends that as base64 text, sometimes as a list of numbers. */
    private function bytesDeImagen(mixed $qr): ?string
    {
        if (is_string($qr) && $qr !== '') {
            $bytes = base64_decode(preg_replace('/^data:image\/\w+;base64,/', '', $qr), true);

            return $bytes === false || $bytes === '' ? null : $bytes;
        }

        if (is_array($qr) && $qr !== []) {
            return pack('C*', ...array_map('intval', $qr));
        }

        return null;
    }

    private function idNumerico(string $qrId): int|string
    {
        return ctype_digit($qrId) ? (int) $qrId : $qrId;
    }

    private function urlAutenticacion(string $metodo): string
    {
        return rtrim(config('chatbot.bnb.url_autenticacion'), '/').'/'.$metodo;
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->asJson()->timeout(config('chatbot.bnb.timeout'));
    }
}
