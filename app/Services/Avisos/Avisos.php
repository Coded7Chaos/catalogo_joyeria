<?php

namespace App\Services\Avisos;

use App\Models\PushSuscripcion;
use App\Models\Venta;
use App\Models\WhatsappContacto;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Notifications on the team's phones and computers (the admin app), for what needs a person:
 * a chat the bot handed over, and a payment receipt to check. A failure here never stops the
 * bot: it is logged and the chat goes on.
 */
class Avisos
{
    public function __construct(private WebPush $push) {}

    /** The bot handed the chat to a person (odd price, the customer asked for someone, …). */
    public function chatParaPersona(WhatsappContacto $contacto, string $motivo): void
    {
        $this->enviar([
            'titulo' => $contacto->nombre_visible.' necesita a una persona',
            'texto' => $motivo,
            'url' => '/admin/whatsapp?c='.$contacto->id,
            'etiqueta' => 'chat-'.$contacto->id,
        ]);
    }

    /** A customer sent what looks like the payment receipt of an order. */
    public function comprobante(Venta $venta): void
    {
        $nombre = $venta->contactoWhatsapp?->nombre_visible ?? 'Un cliente';
        $this->enviar([
            'titulo' => "Comprobante del pedido #{$venta->id}",
            'texto' => "{$nombre} envió el comprobante de ".config('chatbot.moneda').' '.number_format((float) $venta->saldo, 2).'. Revisa el pago.',
            'url' => '/admin/whatsapp/pedidos?pedido='.$venta->id,
            'etiqueta' => 'pedido-'.$venta->id,
        ]);
    }

    /**
     * Sends to every device (or the ones given) and forgets those the browser dropped.
     * Returns how many got it.
     *
     * @param  array{titulo: string, texto: string, url: string, etiqueta: string}  $aviso
     * @param  Collection<int, PushSuscripcion>|null  $suscripciones
     */
    public function enviar(array $aviso, ?Collection $suscripciones = null): int
    {
        try {
            $suscripciones ??= PushSuscripcion::all();
            if ($suscripciones->isEmpty()) {
                return 0;
            }

            $mensaje = json_encode([
                'titulo' => mb_strimwidth($aviso['titulo'], 0, 80, '…'),
                'texto' => mb_strimwidth($aviso['texto'], 0, 220, '…'),
                'url' => $aviso['url'],
                'etiqueta' => $aviso['etiqueta'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $enviados = 0;
            foreach ($suscripciones as $s) {
                $estado = $this->push->enviar($s->endpoint, $s->p256dh, $s->auth, $mensaje);
                if ($estado >= 200 && $estado < 300) {
                    $enviados++;
                    $s->update(['ultimo_envio_at' => now()]);
                } elseif (in_array($estado, [404, 410], true)) {
                    $s->delete(); // Notifications were turned off or the app was uninstalled.
                } else {
                    Log::warning('Aviso push no entregado', ['estado' => $estado, 'suscripcion' => $s->id]);
                }
            }

            return $enviados;
        } catch (Throwable $e) {
            Log::warning('No se pudo enviar el aviso push', ['error' => $e->getMessage()]);

            return 0;
        }
    }
}
