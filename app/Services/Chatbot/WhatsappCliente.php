<?php

namespace App\Services\Chatbot;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Thin client for the WhatsApp Cloud API (Meta Graph API).
 */
class WhatsappCliente
{
    public function configurado(): bool
    {
        return filled(config('chatbot.whatsapp.token')) && filled(config('chatbot.whatsapp.phone_number_id'));
    }

    /** Sends a text message and returns WhatsApp's message id. */
    public function enviarTexto(string $waId, string $texto): string
    {
        return $this->enviar([
            'to' => $waId,
            'type' => 'text',
            'text' => ['body' => $texto, 'preview_url' => str_contains($texto, 'http')],
        ]);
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

        $extension = match ($info->json('mime_type')) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
            'audio/ogg', 'audio/ogg; codecs=opus' => 'ogg',
            default => 'bin',
        };
        $ruta = $carpeta.'/'.now()->format('Y/m').'/'.Str::uuid().'.'.$extension;
        Storage::disk('public')->put($ruta, $archivo->body());

        return $ruta;
    }

    private function enviar(array $cuerpo): string
    {
        if (! $this->configurado()) {
            throw new RuntimeException('WhatsApp no está configurado: faltan WHATSAPP_TOKEN o WHATSAPP_PHONE_NUMBER_ID en .env.');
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
