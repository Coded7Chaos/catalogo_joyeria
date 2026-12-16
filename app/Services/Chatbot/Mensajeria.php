<?php

namespace App\Services\Chatbot;

use App\Models\WhatsappContacto;
use App\Models\WhatsappMensaje;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Stores every WhatsApp message (in and out) so the admin inbox shows the whole chat.
 */
class Mensajeria
{
    public function __construct(private WhatsappCliente $whatsapp)
    {
    }

    /**
     * Saves the messages and delivery statuses of one webhook call.
     * Returns the contacts that got a new customer message.
     *
     * @return array<int, WhatsappContacto>
     */
    public function procesarWebhook(array $payload): array
    {
        $contactos = [];

        foreach ($payload['entry'] ?? [] as $entrada) {
            foreach ($entrada['changes'] ?? [] as $cambio) {
                $valor = $cambio['value'] ?? [];
                if (! $this->esDeNuestroNumero($valor)) {
                    continue;
                }
                $perfiles = collect($valor['contacts'] ?? [])->keyBy('wa_id');

                foreach ($valor['messages'] ?? [] as $mensaje) {
                    $contacto = $this->guardarEntrante($mensaje, $perfiles->get($mensaje['from'] ?? '')['profile']['name'] ?? null);
                    if ($contacto) {
                        $contactos[$contacto->id] = $contacto;
                    }
                }

                foreach ($valor['statuses'] ?? [] as $estado) {
                    $this->actualizarEstado($estado);
                }
            }
        }

        return array_values($contactos);
    }

    /**
     * The Meta app can have other phone numbers (another business) sending to the same webhook.
     * Only messages and statuses for WHATSAPP_PHONE_NUMBER_ID belong to this store.
     */
    private function esDeNuestroNumero(array $valor): bool
    {
        $nuestro = (string) config('chatbot.whatsapp.phone_number_id');
        $destino = (string) ($valor['metadata']['phone_number_id'] ?? '');

        if ($nuestro !== '' && $destino !== '' && $destino !== $nuestro) {
            Log::info('WhatsApp webhook de otro número ignorado', ['phone_number_id' => $destino]);

            return false;
        }

        return true;
    }

    /** Sends a text to the contact, stores it and returns the stored message (failed sends are stored too). */
    public function enviarTexto(WhatsappContacto $contacto, string $texto, string $autor, ?int $idAdmin = null): WhatsappMensaje
    {
        $mensaje = $contacto->mensajes()->create([
            'direccion' => 'saliente',
            'autor' => $autor,
            'tipo' => 'texto',
            'texto' => $texto,
            'id_admin' => $idAdmin,
            'estado' => 'pendiente',
        ]);

        return $this->despachar($contacto, $mensaje, fn () => $this->whatsapp->enviarTexto($contacto->wa_id, $texto));
    }

    /** Sends an image stored on the public disk. */
    public function enviarImagen(WhatsappContacto $contacto, string $rutaPublica, ?string $pie, string $autor, ?int $idAdmin = null): WhatsappMensaje
    {
        $mensaje = $contacto->mensajes()->create([
            'direccion' => 'saliente',
            'autor' => $autor,
            'tipo' => 'imagen',
            'texto' => $pie,
            'url_media' => $rutaPublica,
            'id_admin' => $idAdmin,
            'estado' => 'pendiente',
        ]);

        $url = Storage::disk('public')->url($rutaPublica);

        return $this->despachar($contacto, $mensaje, fn () => $this->whatsapp->enviarImagen($contacto->wa_id, $url, $pie));
    }

    private function despachar(WhatsappContacto $contacto, WhatsappMensaje $mensaje, callable $envio): WhatsappMensaje
    {
        try {
            $waMessageId = $envio();
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo enviar un mensaje', ['contacto' => $contacto->id, 'error' => $e->getMessage()]);
            $mensaje->update(['estado' => 'fallido', 'error' => $e->getMessage()]);
            $waMessageId = null;
        }

        if ($waMessageId) {
            $mensaje->update(['wa_message_id' => $waMessageId, 'estado' => 'enviado']);
        }

        $contacto->update(['ultimo_mensaje_at' => now()]);

        return $mensaje;
    }

    private function guardarEntrante(array $datos, ?string $nombrePerfil): ?WhatsappContacto
    {
        $waId = preg_replace('/\D/', '', (string) ($datos['from'] ?? ''));
        $waMessageId = $datos['id'] ?? null;
        if ($waId === '' || ! $waMessageId) {
            return null;
        }

        // Meta can deliver the same webhook more than once.
        if (WhatsappMensaje::where('wa_message_id', $waMessageId)->exists()) {
            return null;
        }

        $contacto = WhatsappContacto::firstOrCreate(['wa_id' => $waId]);
        if ($nombrePerfil && $contacto->nombre_perfil !== $nombrePerfil) {
            $contacto->nombre_perfil = $nombrePerfil;
        }

        [$tipo, $texto, $mediaId] = $this->leerContenido($datos);

        $urlMedia = null;
        if ($mediaId) {
            try {
                $urlMedia = $this->whatsapp->descargarMedia($mediaId);
            } catch (Throwable $e) {
                Log::warning('WhatsApp: no se pudo descargar un archivo', ['error' => $e->getMessage()]);
            }
        }

        $cuando = isset($datos['timestamp']) ? now()->setTimestamp((int) $datos['timestamp']) : now();

        $contacto->mensajes()->create([
            'wa_message_id' => $waMessageId,
            'direccion' => 'entrante',
            'autor' => 'cliente',
            'tipo' => $tipo,
            'texto' => $texto,
            'url_media' => $urlMedia,
            'estado' => 'recibido',
        ]);

        $contacto->ultimo_entrante_at = $cuando;
        $contacto->ultimo_mensaje_at = $cuando;
        $contacto->no_leidos = (int) $contacto->no_leidos + 1;
        $contacto->save();

        // A screenshot with "mio 20" is a product from the live, not a receipt.
        if ($tipo === 'imagen' && $urlMedia && ! Pedidos::pareceDelLive($texto)) {
            app(Pedidos::class)->adjuntarComprobante($contacto, $urlMedia);
        }

        return $contacto;
    }

    /** @return array{0: string, 1: ?string, 2: ?string} type, text, media id */
    private function leerContenido(array $datos): array
    {
        return match ($datos['type'] ?? '') {
            'text' => ['texto', $datos['text']['body'] ?? '', null],
            'image' => ['imagen', $datos['image']['caption'] ?? null, $datos['image']['id'] ?? null],
            'document' => ['documento', $datos['document']['caption'] ?? ($datos['document']['filename'] ?? null), $datos['document']['id'] ?? null],
            'audio' => ['audio', null, $datos['audio']['id'] ?? null],
            'button' => ['texto', $datos['button']['text'] ?? '', null],
            'interactive' => ['texto', $datos['interactive']['button_reply']['title'] ?? ($datos['interactive']['list_reply']['title'] ?? ''), null],
            'location' => ['otro', 'Ubicación: '.($datos['location']['latitude'] ?? '?').', '.($datos['location']['longitude'] ?? '?'), null],
            default => ['otro', null, null],
        };
    }

    private function actualizarEstado(array $estado): void
    {
        $nuevo = match ($estado['status'] ?? '') {
            'sent' => 'enviado',
            'delivered' => 'entregado',
            'read' => 'leido',
            'failed' => 'fallido',
            default => null,
        };
        if (! $nuevo || empty($estado['id'])) {
            return;
        }

        $mensaje = WhatsappMensaje::where('wa_message_id', $estado['id'])->first();
        if (! $mensaje) {
            return;
        }

        // Statuses can arrive out of order; never move a message backwards.
        $orden = ['pendiente' => 0, 'enviado' => 1, 'entregado' => 2, 'leido' => 3, 'fallido' => 4];
        if (($orden[$nuevo] ?? 0) < ($orden[$mensaje->estado] ?? 0)) {
            return;
        }

        $mensaje->update([
            'estado' => $nuevo,
            'error' => $nuevo === 'fallido' ? ($estado['errors'][0]['title'] ?? $estado['errors'][0]['message'] ?? 'Falló el envío') : $mensaje->error,
        ]);
    }
}
