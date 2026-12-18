<?php

namespace App\Services\Chatbot;

use App\Models\Venta;
use App\Models\WhatsappContacto;
use App\Models\WhatsappMensaje;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Stores every WhatsApp message (in and out) so the admin inbox shows the whole chat.
 */
class Mensajeria
{
    /**
     * What WhatsApp takes, by MIME type: our message type, WhatsApp's type and the size limit in MB.
     * Anything else can't be sent (WhatsApp refuses it).
     */
    public const TIPOS_DE_ARCHIVO = [
        'image/jpeg' => ['imagen', 'image', 5],
        'image/png' => ['imagen', 'image', 5],
        'image/webp' => ['imagen', 'image', 5],
        'video/mp4' => ['video', 'video', 16],
        'video/3gpp' => ['video', 'video', 16],
        'audio/aac' => ['audio', 'audio', 16],
        'audio/amr' => ['audio', 'audio', 16],
        'audio/mpeg' => ['audio', 'audio', 16],
        'audio/mp4' => ['audio', 'audio', 16],
        'audio/ogg' => ['audio', 'audio', 16],
        'application/pdf' => ['documento', 'document', 100],
        'text/plain' => ['documento', 'document', 100],
        'application/msword' => ['documento', 'document', 100],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['documento', 'document', 100],
        'application/vnd.ms-excel' => ['documento', 'document', 100],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['documento', 'document', 100],
        'application/vnd.ms-powerpoint' => ['documento', 'document', 100],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['documento', 'document', 100],
    ];

    /** Other names the server gives to the same formats. */
    private const ALIAS_MIME = [
        'image/jpg' => 'image/jpeg',
        'audio/x-m4a' => 'audio/mp4',
        'audio/m4a' => 'audio/mp4',
        'audio/mp3' => 'audio/mpeg',
        'audio/x-aac' => 'audio/aac',
        'audio/opus' => 'audio/ogg',
        'video/3gp' => 'video/3gpp',
        'application/x-pdf' => 'application/pdf',
    ];

    public function __construct(private WhatsappCliente $whatsapp)
    {
    }

    /**
     * Saves the messages, reactions and delivery statuses of one webhook call.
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
                    // A reaction is not a new message: it goes on the message it reacts to, and the bot doesn't answer it.
                    if (($mensaje['type'] ?? '') === 'reaction') {
                        $this->guardarReaccion($mensaje['reaction'] ?? []);

                        continue;
                    }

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

    /** A note from the team that only the bot reads. It is never sent to WhatsApp. */
    public function notaParaBot(WhatsappContacto $contacto, string $texto, int $idAdmin): WhatsappMensaje
    {
        return $contacto->mensajes()->create([
            'direccion' => WhatsappMensaje::INTERNO,
            'autor' => 'humano',
            'tipo' => 'texto',
            'texto' => $texto,
            'id_admin' => $idAdmin,
            'estado' => 'pendiente',
        ]);
    }

    /** Sends a text to the contact, stores it and returns the stored message (failed sends are stored too). */
    public function enviarTexto(WhatsappContacto $contacto, string $texto, string $autor, ?int $idAdmin = null, ?WhatsappMensaje $respondeA = null): WhatsappMensaje
    {
        $mensaje = $contacto->mensajes()->create([
            'direccion' => 'saliente',
            'autor' => $autor,
            'tipo' => 'texto',
            'texto' => $texto,
            'id_admin' => $idAdmin,
            'responde_a' => $respondeA?->id,
            'estado' => 'pendiente',
        ]);

        return $this->despachar($contacto, $mensaje, fn () => $this->whatsapp->enviarTexto($contacto->wa_id, $texto, $respondeA?->wa_message_id));
    }

    /** Sends an image stored on the public disk, by its public link (the payment QRs). */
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

    /**
     * WhatsApp's type for a file, or why it can't be sent.
     *
     * @return array{0: string, 1: string, 2: string}|string [our type, WhatsApp's type, MIME] or the reason
     */
    public static function tipoDeArchivo(string $mime, int $bytes, bool $voz = false): array|string
    {
        $mime = strtolower(trim(explode(';', $mime)[0]));
        $mime = self::ALIAS_MIME[$mime] ?? $mime;
        // A voice note recorded on an iPhone is an MP4 with only sound.
        if ($voz && $mime === 'video/mp4') {
            $mime = 'audio/mp4';
        }

        $tipo = self::TIPOS_DE_ARCHIVO[$mime] ?? null;
        if (! $tipo) {
            return match (true) {
                str_starts_with($mime, 'video/') => 'WhatsApp solo acepta videos MP4 o 3GP.',
                str_starts_with($mime, 'image/') => 'WhatsApp solo acepta fotos JPG, PNG o WEBP.',
                str_starts_with($mime, 'audio/') => 'WhatsApp solo acepta audios MP3, M4A, AAC, AMR u OGG.',
                default => 'WhatsApp no deja enviar ese tipo de archivo. Envíalo como PDF, Word, Excel, PowerPoint o texto.',
            };
        }

        [$nuestro, $deWhatsapp, $limiteMb] = $tipo;
        if ($bytes > $limiteMb * 1024 * 1024) {
            $nombre = ['imagen' => 'fotos', 'video' => 'videos', 'audio' => 'audios', 'documento' => 'archivos'][$nuestro];

            return "WhatsApp no deja enviar {$nombre} de más de {$limiteMb} MB.";
        }

        return [$nuestro, $deWhatsapp, $mime];
    }

    /**
     * Sends a file already stored on the public disk: uploads it to WhatsApp and sends it.
     * $voz sends an OGG/OPUS audio as a voice note.
     */
    public function enviarArchivo(WhatsappContacto $contacto, string $rutaPublica, string $mime, string $nombreArchivo, ?string $pie, string $autor, ?int $idAdmin = null, bool $voz = false, ?WhatsappMensaje $respondeA = null): WhatsappMensaje
    {
        $disco = Storage::disk('public');
        $tipo = self::tipoDeArchivo($mime, (int) $disco->size($rutaPublica), $voz);
        if (is_string($tipo)) {
            throw new RuntimeException($tipo);
        }
        [$nuestro, $deWhatsapp, $mime] = $tipo;
        $voz = $voz && $mime === 'audio/ogg';

        $mensaje = $contacto->mensajes()->create([
            'direccion' => 'saliente',
            'autor' => $autor,
            'tipo' => $nuestro,
            'texto' => in_array($nuestro, ['imagen', 'video', 'documento'], true) ? $pie : null,
            'url_media' => $rutaPublica,
            'nombre_archivo' => $nombreArchivo,
            'mime' => $mime,
            'datos' => $voz ? ['voz' => true] : null,
            'id_admin' => $idAdmin,
            'responde_a' => $respondeA?->id,
            'estado' => 'pendiente',
        ]);

        return $this->despachar($contacto, $mensaje, function () use ($contacto, $disco, $rutaPublica, $mime, $nombreArchivo, $deWhatsapp, $mensaje, $voz, $respondeA) {
            $mediaId = $this->whatsapp->subirMedia($disco->get($rutaPublica), $mime, $nombreArchivo);

            return $this->whatsapp->enviarMedia($contacto->wa_id, $deWhatsapp, $mediaId, $mensaje->texto, $nombreArchivo, $voz, $respondeA?->wa_message_id);
        });
    }

    public function enviarUbicacion(WhatsappContacto $contacto, float $latitud, float $longitud, ?string $nombre, ?string $direccion, string $autor, ?int $idAdmin = null, ?WhatsappMensaje $respondeA = null): WhatsappMensaje
    {
        $mensaje = $contacto->mensajes()->create([
            'direccion' => 'saliente',
            'autor' => $autor,
            'tipo' => 'ubicacion',
            'texto' => trim(implode(' · ', array_filter([$nombre, $direccion]))) ?: null,
            'datos' => ['latitud' => $latitud, 'longitud' => $longitud, 'nombre' => $nombre, 'direccion' => $direccion],
            'id_admin' => $idAdmin,
            'responde_a' => $respondeA?->id,
            'estado' => 'pendiente',
        ]);

        return $this->despachar($contacto, $mensaje, fn () => $this->whatsapp->enviarUbicacion($contacto->wa_id, $latitud, $longitud, $nombre, $direccion, $respondeA?->wa_message_id));
    }

    /** The team reacts to a message (an empty emoji takes the reaction away). Throws when WhatsApp refuses it. */
    public function reaccionar(WhatsappMensaje $mensaje, string $emoji): void
    {
        if (! $mensaje->wa_message_id) {
            throw new RuntimeException('Ese mensaje no llegó a WhatsApp, así que no se puede reaccionar.');
        }

        $this->whatsapp->reaccionar($mensaje->contacto->wa_id, $mensaje->wa_message_id, $emoji);
        $mensaje->update(['reaccion_equipo' => $emoji === '' ? null : $emoji]);
    }

    /**
     * Deletes every message of the chat and its files. The contact (name, notes, approval)
     * and its orders stay, and so do the files an order uses (receipts, live screenshots).
     * Returns how many messages were deleted.
     */
    public function eliminarChat(WhatsappContacto $contacto): int
    {
        $disco = Storage::disk('public');
        $rutas = $contacto->mensajes()->whereNotNull('url_media')->pluck('url_media')->unique();

        foreach ($rutas as $ruta) {
            // Only files that came with the chat: the QR images belong to the QR list.
            if (! str_starts_with($ruta, 'whatsapp/')) {
                continue;
            }
            $usadoEnPedido = Venta::where('url_comprobante', $ruta)->orWhere('items_live', 'like', '%'.basename($ruta).'%')->exists();
            if (! $usadoEnPedido) {
                $disco->delete($ruta);
            }
        }

        $contacto->mensajes()->update(['responde_a' => null]);
        $borrados = $contacto->mensajes()->delete();
        $contacto->update(['ultimo_mensaje_at' => null, 'no_leidos' => 0, 'archivado_at' => null, 'fijado_at' => null]);

        return $borrados;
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

        $contenido = $this->leerContenido($datos);

        $urlMedia = null;
        if ($contenido['media']) {
            try {
                $urlMedia = $this->whatsapp->descargarMedia($contenido['media']);
            } catch (Throwable $e) {
                Log::warning('WhatsApp: no se pudo descargar un archivo', ['error' => $e->getMessage()]);
            }
        }

        $cuando = isset($datos['timestamp']) ? now()->setTimestamp((int) $datos['timestamp']) : now();
        $citado = isset($datos['context']['id'])
            ? WhatsappMensaje::where('wa_message_id', $datos['context']['id'])->where('id_contacto', $contacto->id)->value('id')
            : null;

        $contacto->mensajes()->create([
            'wa_message_id' => $waMessageId,
            'direccion' => 'entrante',
            'autor' => 'cliente',
            'tipo' => $contenido['tipo'],
            'texto' => $contenido['texto'],
            'url_media' => $urlMedia,
            'nombre_archivo' => $contenido['nombre'],
            'mime' => $contenido['mime'],
            'datos' => $contenido['datos'],
            'responde_a' => $citado,
            'estado' => 'recibido',
        ]);

        $contacto->ultimo_entrante_at = $cuando;
        $contacto->ultimo_mensaje_at = $cuando;
        $contacto->no_leidos = (int) $contacto->no_leidos + 1;
        // Like WhatsApp: a new message brings an archived chat back to the list.
        $contacto->archivado_at = null;
        // A closed chat opens again: the customer started a new conversation.
        $contacto->cerrado_at = null;
        $contacto->save();

        // A screenshot with "mio 20" is a product from the live, not a receipt.
        if ($contenido['tipo'] === 'imagen' && $urlMedia && ! Pedidos::pareceDelLive($contenido['texto'])) {
            app(Pedidos::class)->adjuntarComprobante($contacto, $urlMedia);
        }

        return $contacto;
    }

    /** @return array{tipo: string, texto: ?string, media: ?string, mime: ?string, nombre: ?string, datos: ?array} */
    private function leerContenido(array $datos): array
    {
        $tipo = $datos['type'] ?? '';
        $media = is_array($datos[$tipo] ?? null) ? $datos[$tipo] : [];
        $base = ['texto' => null, 'media' => null, 'mime' => null, 'nombre' => null, 'datos' => null];
        $archivo = fn (string $nuestro, ?string $texto = null, ?array $extra = null) => ['tipo' => $nuestro, 'texto' => $texto,
            'media' => $media['id'] ?? null, 'mime' => $media['mime_type'] ?? null, 'nombre' => $media['filename'] ?? null, 'datos' => $extra];

        return match ($tipo) {
            'text' => ['tipo' => 'texto', 'texto' => $datos['text']['body'] ?? ''] + $base,
            'image' => $archivo('imagen', $media['caption'] ?? null),
            'video' => $archivo('video', $media['caption'] ?? null),
            'document' => $archivo('documento', $media['caption'] ?? ($media['filename'] ?? null)),
            'audio' => $archivo('audio', null, ! empty($media['voice']) ? ['voz' => true] : null),
            'sticker' => $archivo('sticker', null, ! empty($media['animated']) ? ['animado' => true] : null),
            'button' => ['tipo' => 'texto', 'texto' => $datos['button']['text'] ?? ''] + $base,
            'interactive' => ['tipo' => 'texto', 'texto' => $datos['interactive']['button_reply']['title'] ?? ($datos['interactive']['list_reply']['title'] ?? '')] + $base,
            'location' => ['tipo' => 'ubicacion', 'texto' => trim(implode(' · ', array_filter([$media['name'] ?? null, $media['address'] ?? null]))) ?: null,
                'datos' => [
                    'latitud' => (float) ($media['latitude'] ?? 0),
                    'longitud' => (float) ($media['longitude'] ?? 0),
                    'nombre' => $media['name'] ?? null,
                    'direccion' => $media['address'] ?? null,
                ]] + $base,
            'contacts' => $this->contactosCompartidos($datos['contacts'] ?? []) + $base,
            // Polls, view-once media and the like: WhatsApp doesn't hand them to the API.
            default => ['tipo' => 'otro'] + $base,
        };
    }

    /** Contacts the customer shared: names and phone numbers. */
    private function contactosCompartidos(array $contactos): array
    {
        $lista = collect($contactos)->map(fn ($c) => [
            'nombre' => $c['name']['formatted_name'] ?? trim(($c['name']['first_name'] ?? '').' '.($c['name']['last_name'] ?? '')),
            'telefonos' => collect($c['phones'] ?? [])->pluck('phone')->filter()->values()->all(),
        ])->all();

        $texto = collect($lista)->map(fn ($c) => trim($c['nombre'].' '.implode(', ', $c['telefonos'])))->implode("\n");

        return ['tipo' => 'contacto', 'texto' => $texto ?: null, 'datos' => ['contactos' => $lista]];
    }

    /** The customer reacted to one of the chat's messages (no emoji: they took the reaction away). */
    private function guardarReaccion(array $reaccion): void
    {
        if (empty($reaccion['message_id'])) {
            return;
        }

        WhatsappMensaje::where('wa_message_id', $reaccion['message_id'])
            ->update(['reaccion_cliente' => ($reaccion['emoji'] ?? '') === '' ? null : $reaccion['emoji'], 'updated_at' => now()]);
    }

    private function actualizarEstado(array $estado): void
    {
        $nuevo = match ($estado['status'] ?? '') {
            'sent' => 'enviado',
            'delivered' => 'entregado',
            'read', 'played' => 'leido',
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
