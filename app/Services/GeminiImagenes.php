<?php

namespace App\Services;

use App\Models\Ajuste;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Generates catalogue photos with Gemini's image models (generateContent REST API).
 *
 * The API key comes from GEMINI_API_KEY in .env or, failing that, from the admin panel
 * (stored encrypted in "ajustes"). Errors are thrown as RuntimeException with a message
 * that can be shown as it is to the person using the panel.
 */
class GeminiImagenes
{
    public const PROPORCIONES = ['1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9'];

    private static function url(): string
    {
        return rtrim(config('services.gemini.url'), '/');
    }

    public static function clave(): ?string
    {
        if (filled($clave = config('services.gemini.key'))) {
            return $clave;
        }

        $guardada = Ajuste::get('gemini_api_key');
        if (! $guardada) {
            return null;
        }

        try {
            return Crypt::decryptString($guardada);
        } catch (\Throwable) {
            return null; // APP_KEY changed: the key has to be pasted again.
        }
    }

    /** Where the key comes from: "env", "panel" or null. */
    public static function origenClave(): ?string
    {
        if (filled(config('services.gemini.key'))) {
            return 'env';
        }

        return self::clave() ? 'panel' : null;
    }

    public static function modelo(): string
    {
        return Ajuste::get('gemini_modelo') ?: config('services.gemini.modelo');
    }

    /**
     * @param  array<int, array{texto?: string, ruta?: string, mime?: string}>  $partes  text and image pieces, in order
     * @return array{bytes: string, mime: string, texto: ?string}
     */
    public function generar(array $partes, ?string $proporcion = null): array
    {
        $clave = self::clave();
        if (! $clave) {
            throw new RuntimeException('Falta la clave de Gemini. Pégala en "Botones y ajustes".');
        }

        $parts = [];
        foreach ($partes as $parte) {
            if (isset($parte['texto'])) {
                $parts[] = ['text' => $parte['texto']];
            } else {
                $parts[] = ['inlineData' => [
                    'mimeType' => $parte['mime'],
                    'data' => base64_encode(file_get_contents($parte['ruta'])),
                ]];
            }
        }

        $config = ['responseModalities' => ['TEXT', 'IMAGE']];
        if ($proporcion) {
            $config['imageConfig'] = ['aspectRatio' => $proporcion];
        }

        try {
            $respuesta = Http::withHeaders(['x-goog-api-key' => $clave])
                ->timeout(170)
                ->post(self::url().'/models/'.self::modelo().':generateContent', [
                    'contents' => [['role' => 'user', 'parts' => $parts]],
                    'generationConfig' => $config,
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Gemini tardó demasiado o no respondió. Intenta de nuevo.');
        }

        if ($respuesta->failed()) {
            throw new RuntimeException($this->mensajeError($respuesta->status(), $respuesta->json('error.message')));
        }

        $texto = null;
        foreach ($respuesta->json('candidates.0.content.parts', []) as $part) {
            $imagen = $part['inlineData'] ?? $part['inline_data'] ?? null;
            if ($imagen && ! empty($imagen['data']) && empty($part['thought'])) {
                return [
                    'bytes' => base64_decode($imagen['data']),
                    'mime' => $imagen['mimeType'] ?? $imagen['mime_type'] ?? 'image/png',
                    'texto' => $texto,
                ];
            }
            if (isset($part['text']) && empty($part['thought'])) {
                $texto = trim($part['text']);
            }
        }

        $motivo = $respuesta->json('candidates.0.finishReason') ?? $respuesta->json('promptFeedback.blockReason');
        $mensaje = match (true) {
            in_array($motivo, ['SAFETY', 'IMAGE_SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'OTHER'], true) => 'Gemini se negó a crear esta imagen (filtro de seguridad). Prueba con otra foto o ajusta el prompt.',
            filled($texto) => 'Gemini no devolvió una imagen. Respondió: "'.str($texto)->limit(300).'"',
            default => 'Gemini no devolvió ninguna imagen. Intenta de nuevo.',
        };

        throw new RuntimeException($mensaje);
    }

    /** Models available to the key that can create images, to check the connection. */
    public function modelosDeImagen(?string $clave = null): array
    {
        $clave ??= self::clave();
        if (! $clave) {
            throw new RuntimeException('Falta la clave de Gemini.');
        }

        try {
            $respuesta = Http::withHeaders(['x-goog-api-key' => $clave])->timeout(20)->get(self::url().'/models', ['pageSize' => 1000]);
        } catch (ConnectionException) {
            throw new RuntimeException('No se pudo conectar con Gemini.');
        }

        if ($respuesta->failed()) {
            throw new RuntimeException($this->mensajeError($respuesta->status(), $respuesta->json('error.message')));
        }

        return collect($respuesta->json('models', []))
            ->filter(fn ($m) => str_contains($m['name'] ?? '', 'image') && in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true))
            ->map(fn ($m) => str_replace('models/', '', $m['name']))
            ->values()
            ->all();
    }

    private function mensajeError(int $estado, ?string $detalle): string
    {
        $base = match (true) {
            $estado === 400 && str_contains((string) $detalle, 'API key') => 'La clave de Gemini no es válida.',
            $estado === 400 => 'Gemini rechazó la solicitud.',
            $estado === 401, $estado === 403 => 'La clave de Gemini no tiene permiso. Revisa que sea correcta y que el proyecto tenga la API activa.',
            $estado === 404 => 'El modelo "'.self::modelo().'" no existe o tu clave no tiene acceso a él.',
            $estado === 429 => 'Se alcanzó el límite de uso de Gemini. Si es una clave gratuita, activa la facturación en Google AI Studio o espera un momento.',
            $estado >= 500 => 'Gemini tiene problemas en este momento. Intenta de nuevo en unos minutos.',
            default => 'Error de Gemini ('.$estado.').',
        };

        return $detalle ? $base.' Detalle: '.str($detalle)->limit(250) : $base;
    }
}
