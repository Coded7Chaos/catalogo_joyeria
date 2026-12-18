<?php

namespace App\Services\Avisos;

use App\Models\Ajuste;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Sends Web Push notifications to browsers and installed apps (the admin PWA) with PHP's
 * openssl only, so the server needs no extra library or extension:
 * - RFC 8291: the message is encrypted for the browser (aes128gcm).
 * - RFC 8292 (VAPID): each request is signed with the site's key, created on first use and
 *   kept in the settings table, the private half encrypted with the app key.
 */
class WebPush
{
    private const CLAVE_PUBLICA = 'push_vapid_publica';

    private const CLAVE_PRIVADA = 'push_vapid_privada';

    /** Record size of the encrypted message (the RFC's usual value). */
    private const TAMANO_REGISTRO = 4096;

    /** The site's public key (base64url), which the browser needs to subscribe. */
    public function clavePublica(): string
    {
        return $this->claves()[0];
    }

    /**
     * Sends one notification. Returns the push service's HTTP status: 201 when delivered,
     * 404/410 when the browser dropped the subscription, 0 when it could not be reached.
     */
    public function enviar(string $endpoint, string $p256dh, string $auth, string $mensaje, int $segundosDeVida = 86400): int
    {
        $cuerpo = $this->cifrar($mensaje, self::decodificar($p256dh), self::decodificar($auth));
        $partes = parse_url($endpoint);
        $audiencia = $partes['scheme'].'://'.$partes['host'].(isset($partes['port']) ? ':'.$partes['port'] : '');

        try {
            return Http::withHeaders([
                'Authorization' => 'vapid t='.$this->jwt($audiencia).', k='.$this->clavePublica(),
                'Content-Encoding' => 'aes128gcm',
                'TTL' => (string) $segundosDeVida,
                'Urgency' => 'high',
            ])->withBody($cuerpo, 'application/octet-stream')->timeout(8)->post($endpoint)->status();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Encrypts a message for one browser (RFC 8291). $sal and $efimera (private and public key,
     * raw) are only given in tests, to compare with the RFC's example; normally they are random.
     */
    public function cifrar(string $mensaje, string $publicaNavegador, string $secreto, ?string $sal = null, ?array $efimera = null): string
    {
        if (strlen($publicaNavegador) !== 65 || strlen($secreto) !== 16) {
            throw new RuntimeException('La suscripción del navegador no es válida.');
        }

        $sal ??= random_bytes(16);
        if ($efimera === null) {
            $privada = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
            $publica = self::puntoPublico($privada);
        } else {
            [$privadaCruda, $publica] = $efimera;
            $privada = openssl_pkey_get_private(self::pemPrivada($privadaCruda, $publica));
        }

        $compartido = openssl_pkey_derive(openssl_pkey_get_public(self::pemPublica($publicaNavegador)), $privada, 32);
        if ($compartido === false) {
            throw new RuntimeException('No se pudo cifrar el aviso.');
        }

        $ikm = hash_hkdf('sha256', $compartido, 32, "WebPush: info\0".$publicaNavegador.$publica, $secreto);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $sal);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $sal);

        // One record: the message, then 0x02 (last record, no padding).
        $cifrado = openssl_encrypt($mensaje."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $etiqueta, '', 16);

        return $sal.pack('N', self::TAMANO_REGISTRO).chr(65).$publica.$cifrado.$etiqueta;
    }

    /** VAPID token (RFC 8292): a JWT signed with ES256, valid 12 hours, for one push service. */
    public function jwt(string $audiencia): string
    {
        $url = (string) config('app.url');
        $contacto = str_starts_with($url, 'https://') ? $url : 'mailto:'.(config('mail.from.address') ?: 'avisos@example.com');

        $datos = self::codificar(json_encode(['typ' => 'JWT', 'alg' => 'ES256']))
            .'.'.self::codificar(json_encode(['aud' => $audiencia, 'exp' => time() + 12 * 3600, 'sub' => $contacto], JSON_UNESCAPED_SLASHES));
        if (! openssl_sign($datos, $firmaDer, $this->claves()[1], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('No se pudo firmar el aviso.');
        }

        return $datos.'.'.self::codificar(self::firmaCruda($firmaDer));
    }

    /** [public key (base64url), private key (PEM)], created once and kept in the settings. */
    private function claves(): array
    {
        $publica = Ajuste::get(self::CLAVE_PUBLICA);
        $privada = Ajuste::get(self::CLAVE_PRIVADA);
        if ($publica && $privada) {
            return [$publica, Crypt::decryptString($privada)];
        }

        return Cache::lock('push-vapid', 10)->block(5, function () {
            Cache::forget('ajustes');
            if (($publica = Ajuste::get(self::CLAVE_PUBLICA)) && ($privada = Ajuste::get(self::CLAVE_PRIVADA))) {
                return [$publica, Crypt::decryptString($privada)];
            }

            $clave = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
            openssl_pkey_export($clave, $pem);
            $publica = self::codificar(self::puntoPublico($clave));
            Ajuste::guardar([self::CLAVE_PUBLICA => $publica, self::CLAVE_PRIVADA => Crypt::encryptString($pem)]);

            return [$publica, $pem];
        });
    }

    /** Uncompressed P-256 point: 0x04, x, y. */
    private static function puntoPublico(OpenSSLAsymmetricKey $clave): string
    {
        $ec = openssl_pkey_get_details($clave)['ec'];

        return "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    /** A raw P-256 public point as PEM (SubjectPublicKeyInfo). */
    private static function pemPublica(string $punto): string
    {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$punto;

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    /** A raw P-256 private key and its public point as PEM (RFC 5915). */
    private static function pemPrivada(string $privada, string $punto): string
    {
        $der = hex2bin('30770201010420').$privada.hex2bin('a00a06082a8648ce3d030107a144034200').$punto;

        return "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
    }

    /** openssl gives the signature in DER; JWT wants r and s, 32 bytes each. */
    private static function firmaCruda(string $der): string
    {
        $posicion = 2;
        $partes = [];
        for ($i = 0; $i < 2; $i++) {
            $largo = ord($der[$posicion + 1]);
            $entero = ltrim(substr($der, $posicion + 2, $largo), "\0");
            $partes[] = str_pad($entero, 32, "\0", STR_PAD_LEFT);
            $posicion += 2 + $largo;
        }

        return implode('', $partes);
    }

    public static function codificar(string $datos): string
    {
        return rtrim(strtr(base64_encode($datos), '+/', '-_'), '=');
    }

    public static function decodificar(string $texto): string
    {
        return (string) base64_decode(strtr($texto, '-_', '+/'), true);
    }
}
