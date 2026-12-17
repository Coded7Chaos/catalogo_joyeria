<?php

namespace App\Services\Chatbot;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mime\MimeTypes;

/**
 * Thin client for the WhatsApp Cloud API (Meta Graph API).
 */
class WhatsappCliente
{
    public function configurado(): bool
    {
        return filled(config('chatbot.whatsapp.token')) && filled(config('chatbot.whatsapp.phone_number_id'));
    }

    /** Sends a text message and returns WhatsApp's message id. With $respondeA, it quotes that message. */
    public function enviarTexto(string $waId, string $texto, ?string $respondeA = null): string
    {
        return $this->enviar([
            'to' => $waId,
            'type' => 'text',
            'text' => ['body' => $texto, 'preview_url' => str_contains($texto, 'http')],
        ], $respondeA);
    }

    /**
     * Uploads a file to WhatsApp and returns its media id (valid for 30 days).
     * Uploading works from any server, unlike sending a link that Meta has to download.
     */
    public function subirMedia(string $contenido, string $mime, string $nombre): string
    {
        if (! $this->configurado()) {
            throw new RuntimeException('WhatsApp no está configurado: faltan WHATSAPP_TOKEN o WHATSAPP_PHONE_NUMBER_ID en .env.');
        }

        $respuesta = $this->http()->timeout(120)
            ->attach('file', $contenido, $nombre, ['Content-Type' => $mime])
            ->post($this->url('media'), ['messaging_product' => 'whatsapp', 'type' => $mime]);

        if (! $respuesta->successful() || blank($respuesta->json('id'))) {
            $detalle = $respuesta->json('error.message') ?? $respuesta->body();
            throw new RuntimeException('WhatsApp no aceptó el archivo: '.Str::limit((string) $detalle, 300));
        }

        return (string) $respuesta->json('id');
    }

    /**
     * Sends an uploaded file. $tipo is WhatsApp's: image, video, audio, document or sticker.
     * A voice note is an OGG/OPUS audio sent with voice=true.
     */
    public function enviarMedia(string $waId, string $tipo, string $mediaId, ?string $pie = null, ?string $nombreArchivo = null, bool $voz = false, ?string $respondeA = null): string
    {
        $media = ['id' => $mediaId];
        if (filled($pie) && in_array($tipo, ['image', 'video', 'document'], true)) {
            $media['caption'] = $pie;
        }
        if ($tipo === 'document' && filled($nombreArchivo)) {
            $media['filename'] = $nombreArchivo;
        }
        if ($tipo === 'audio' && $voz) {
            $media['voice'] = true;
        }

        return $this->enviar(['to' => $waId, 'type' => $tipo, $tipo => $media], $respondeA);
    }

    public function enviarUbicacion(string $waId, float $latitud, float $longitud, ?string $nombre = null, ?string $direccion = null, ?string $respondeA = null): string
    {
        $ubicacion = ['latitude' => $latitud, 'longitude' => $longitud];
        if (filled($nombre)) {
            $ubicacion['name'] = $nombre;
        }
        if (filled($direccion)) {
            $ubicacion['address'] = $direccion;
        }

        return $this->enviar(['to' => $waId, 'type' => 'location', 'location' => $ubicacion], $respondeA);
    }

    /** Reacts to a message with an emoji; an empty emoji takes the reaction away. */
    public function reaccionar(string $waId, string $waMessageId, string $emoji): string
    {
        return $this->enviar(['to' => $waId, 'type' => 'reaction', 'reaction' => ['message_id' => $waMessageId, 'emoji' => $emoji]]);
    }

    /** Sends an image by public URL (JPEG or PNG; WhatsApp does not take WebP). */
    public function enviarImagen(string $waId, string $urlPublica, ?string $pie = null): string
    {
        $imagen = ['link' => $urlPublica];
        if (filled($pie)) {
            $imagen['caption'] = $pie;
        }

        return $this->enviar(['to' => $waId, 'type' => 'image', 'image' => $imagen]);
    }

    /** Marks an incoming message as read, which also shows the blue ticks to the customer. */
    public function marcarLeido(string $waMessageId): void
    {
        $this->http()->post($this->url('messages'), [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $waMessageId,
        ]);
    }

    /**
     * Marks the message as read and shows "escribiendo…" to the customer until we send
     * something or for at most 25 seconds.
     */
    public function escribiendo(string $waMessageId): void
    {
        if (! $this->configurado()) {
            return;
        }

        $this->http()->timeout(5)->post($this->url('messages'), [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $waMessageId,
            'typing_indicator' => ['type' => 'text'],
        ]);
    }

    /**
     * Downloads a media file the customer sent and stores it on the public disk.
     * Returns the stored path, or null when it could not be fetched.
     */
    public function descargarMedia(string $mediaId, string $carpeta = 'whatsapp'): ?string
    {
        $info = $this->http()->get($this->base().'/'.$mediaId);
        if (! $info->successful() || blank($info->json('url'))) {
            return null;
        }

        $archivo = $this->http()->get($info->json('url'));
        if (! $archivo->successful()) {
            return null;
        }

        $ruta = $carpeta.'/'.now()->format('Y/m').'/'.Str::uuid().'.'.self::extension((string) $info->json('mime_type'));
        Storage::disk('public')->put($ruta, $archivo->body());

        return $ruta;
    }

    /** File extension for a MIME type such as "audio/ogg; codecs=opus". */
    public static function extension(string $mime): string
    {
        $mime = strtolower(trim(explode(';', $mime)[0]));

        return match ($mime) {
            'image/jpeg' => 'jpg',
            'audio/ogg' => 'ogg',
            'audio/mpeg' => 'mp3',
            'audio/mp4' => 'm4a',
            'video/mp4' => 'mp4',
            'text/plain' => 'txt',
            default => MimeTypes::getDefault()->getExtensions($mime)[0] ?? 'bin',
        };
    }

    private function enviar(array $cuerpo, ?string $respondeA = null): string
    {
        if (! $this->configurado()) {
            throw new RuntimeException('WhatsApp no está configurado: faltan WHATSAPP_TOKEN o WHATSAPP_PHONE_NUMBER_ID en .env.');
        }

        if ($respondeA) {
            $cuerpo['context'] = ['message_id' => $respondeA];
        }

        $respuesta = $this->http()->post($this->url('messages'), ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual'] + $cuerpo);

        if (! $respuesta->successful()) {
            $detalle = $respuesta->json('error.message') ?? $respuesta->body();
            throw new RuntimeException('WhatsApp rechazó el mensaje: '.Str::limit((string) $detalle, 300));
        }

        return (string) $respuesta->json('messages.0.id');
    }

    private function http(): PendingRequest
    {
        return Http::withToken((string) config('chatbot.whatsapp.token'))->acceptJson()->timeout(20);
    }

    private function base(): string
    {
        return rtrim(config('chatbot.whatsapp.graph_url'), '/').'/'.config('chatbot.whatsapp.api_version');
    }

    private function url(string $recurso): string
    {
        return $this->base().'/'.config('chatbot.whatsapp.phone_number_id').'/'.$recurso;
    }
}
