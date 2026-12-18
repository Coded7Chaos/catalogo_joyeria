<?php

namespace App\Services\Chatbot;

use App\Models\WhatsappContacto;
use App\Models\WhatsappMensaje;
use App\Support\ImagenOptimizada;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The customer's screenshots that Claude gets to see, so it can read "mio" and the price in them.
 * Switched on and off in the panel (Información del bot). Payment receipts are never sent:
 * a person checks those.
 */
class Capturas
{
    /** Longest side sent: a phone screenshot is then about 1,500 tokens and its text still reads well. */
    public const LADO_MAXIMO = 1568;

    private const TIPOS = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public static function activas(): bool
    {
        return Ajustes::get('chatbot_leer_imagenes') === '1';
    }

    /**
     * Ids of the chat's messages whose image goes to Claude: the most recent customer images,
     * leaving out the ones saved as a payment receipt.
     *
     * @param  Collection<int, WhatsappMensaje>  $mensajes
     * @return array<int, int>
     */
    public function elegir(WhatsappContacto $contacto, Collection $mensajes): array
    {
        if (! self::activas()) {
            return [];
        }

        $comprobantes = $contacto->ventas()->get(['url_comprobante', 'pagos'])
            ->flatMap(fn ($v) => [$v->url_comprobante, ...array_column($v->pagos ?? [], 'comprobante')])
            ->filter()->all();

        return $mensajes
            ->filter(fn (WhatsappMensaje $m) => $m->direccion === 'entrante' && $m->tipo === 'imagen'
                && filled($m->url_media) && ! in_array($m->url_media, $comprobantes, true))
            ->sortByDesc('id')
            ->take(max(0, (int) config('chatbot.claude.imagenes')))
            ->pluck('id')->all();
    }

    /** The image as a Claude content block, made smaller; null if it can't be read. */
    public function bloque(WhatsappMensaje $mensaje): ?array
    {
        try {
            $disco = Storage::disk('public');
            if (! $disco->exists($mensaje->url_media)) {
                return null;
            }

            if ($webp = ImagenOptimizada::webp($disco->path($mensaje->url_media), self::LADO_MAXIMO, 82)) {
                [$datos, $tipo] = [$webp, 'image/webp'];
            } else {
                // A GIF, or a server without GD: sent as it came if Claude accepts it.
                $datos = $disco->get($mensaje->url_media);
                $tipo = @getimagesizefromstring($datos)['mime'] ?? null;
                if (! in_array($tipo, self::TIPOS, true) || strlen($datos) > 3_500_000) {
                    return null;
                }
            }

            return ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $tipo, 'data' => base64_encode($datos)]];
        } catch (Throwable $e) {
            Log::warning('Chatbot: no se pudo preparar una captura para Claude', ['mensaje' => $mensaje->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
