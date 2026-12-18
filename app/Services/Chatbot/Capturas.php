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
 * The customer's images that Claude gets to see: product screenshots, to read "mio" and the price, and
 * payment receipts, to check amount and date and go on with the sale. Each has its own switch in the
 * panel (Información del bot). A person still verifies every payment.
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

    /** Only Claude reads receipts: the local model gets no images and could make up an amount. */
    public static function comprobantesActivos(): bool
    {
        return Ajustes::get('chatbot_leer_comprobantes') === '1' && ClienteConRespaldo::proveedor() === 'claude';
    }

    /** Receipts saved in this customer's orders: image path => order id. */
    public function comprobantes(WhatsappContacto $contacto): array
    {
        $rutas = [];
        foreach ($contacto->ventas()->get(['id', 'url_comprobante', 'pagos']) as $v) {
            foreach ([$v->url_comprobante, ...array_column($v->pagos ?? [], 'comprobante')] as $ruta) {
                if (filled($ruta)) {
                    $rutas[$ruta] = $v->id;
                }
            }
        }

        return $rutas;
    }

    /**
     * Ids of the chat's messages whose image goes to Claude: the most recent customer images, receipts
     * only when the bot reads receipts and screenshots only when it reads screenshots.
     *
     * @param  Collection<int, WhatsappMensaje>  $mensajes
     * @return array<int, int>
     */
    public function elegir(WhatsappContacto $contacto, Collection $mensajes, ?array $comprobantes = null): array
    {
        [$capturas, $recibos] = [self::activas(), self::comprobantesActivos()];
        if (! $capturas && ! $recibos) {
            return [];
        }
        $comprobantes ??= $this->comprobantes($contacto);

        return $mensajes
            ->filter(fn (WhatsappMensaje $m) => $m->direccion === 'entrante' && $m->tipo === 'imagen' && filled($m->url_media)
                && (isset($comprobantes[$m->url_media]) ? $recibos : $capturas))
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
