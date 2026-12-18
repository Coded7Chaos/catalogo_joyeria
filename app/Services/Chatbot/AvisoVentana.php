<?php

namespace App\Services\Chatbot;

use App\Models\Venta;
use App\Services\Auditoria;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * WhatsApp lets the store write freely only for 24 hours after the customer's last message.
 * Before that window closes, a customer with a paid order that is not delivered yet gets one
 * friendly message that asks them something: when they answer, the store has 24 more hours.
 * It is a normal message inside the window, so it costs nothing (no Meta template).
 */
class AvisoVentana
{
    public const ZONA = 'America/La_Paz';

    public function __construct(private Mensajeria $mensajeria) {}

    public function activo(): bool
    {
        return Ajustes::get('chatbot_aviso_ventana') === '1';
    }

    /** Sends the notices that are due now and returns how many chats got one. */
    public function enviarPendientes(?Carbon $ahora = null): int
    {
        $ahora ??= now();
        if (! $this->activo() || ! $this->enHorario($ahora)) {
            return 0;
        }

        $enviados = 0;
        foreach ($this->porAvisar() as $ventas) {
            $contacto = $ventas->first()->contactoWhatsapp;
            $cierra = $contacto->ultimo_entrante_at->copy()->addDay();

            // Not yet, or too late: the message must reach WhatsApp before the window closes.
            if ($ahora->lt($this->momentoAviso($cierra)) || $ahora->gte($cierra->copy()->subMinutes(5))) {
                continue;
            }

            $this->mensajeria->enviarTexto($contacto, $this->mensaje($ventas), 'bot');
            Auditoria::delBot('chat.aviso_ventana', 'chat', $contacto, 'Le escribió a '.$contacto->nombre_visible.' antes de que se cierren las 24 horas (pedido #'
                .$ventas->pluck('id')->implode(' y #').').');

            // Counted even if WhatsApp refused it, so a failing chat is not retried every few minutes.
            Venta::whereIn('id', $ventas->pluck('id'))->update([
                'aviso_ventana_at' => $ahora,
                'avisos_ventana' => DB::raw('avisos_ventana + 1'),
            ]);
            $enviados++;
        }

        return $enviados;
    }

    /**
     * Paid WhatsApp orders not delivered yet, grouped by chat, whose customer wrote in the last 24 hours
     * and did not get a notice since then (one notice per window, a few per order at most).
     * Chats the team closed are left alone: the conversation is over.
     *
     * @return Collection<int, Collection<int, Venta>>
     */
    public function porAvisar(): Collection
    {
        return Venta::query()
            ->where('origen', 'whatsapp')
            ->where('estado', 'pagado')
            ->whereNull('entregado_at')
            ->where('avisos_ventana', '<', (int) config('chatbot.aviso_ventana.maximo'))
            ->whereHas('contactoWhatsapp', fn ($q) => $q
                ->where('aprobacion', '!=', 'bloqueado')
                ->whereNull('cerrado_at')
                ->where('ultimo_entrante_at', '>', now()->subDay()))
            ->with('contactoWhatsapp')
            ->get()
            ->filter(fn (Venta $v) => $v->aviso_ventana_at === null || $v->aviso_ventana_at->lt($v->contactoWhatsapp->ultimo_entrante_at))
            ->groupBy('id_contacto_whatsapp');
    }

    /**
     * When to write: a few hours before the window closes, but never at night. If that moment falls
     * at night, the next morning when there is still time, otherwise the evening before.
     */
    public function momentoAviso(Carbon $cierra): Carbon
    {
        $desde = (int) config('chatbot.aviso_ventana.desde');
        $hasta = (int) config('chatbot.aviso_ventana.hasta');
        $ideal = $cierra->copy()->subHours((int) config('chatbot.aviso_ventana.horas_antes'))->setTimezone(self::ZONA);

        if ($ideal->hour >= $desde && $ideal->hour < $hasta) {
            return $ideal;
        }

        $tarde = $ideal->hour >= $hasta; // after closing time; otherwise it is early morning
        $manana = $ideal->copy()->addDays($tarde ? 1 : 0)->setTime($desde, 0);
        if ($manana->lte($cierra->copy()->subHour())) {
            return $manana;
        }

        return $ideal->copy()->subDays($tarde ? 0 : 1)->setTime($hasta, 0)->subMinutes(30);
    }

    public function enHorario(Carbon $momento): bool
    {
        $hora = $momento->copy()->setTimezone(self::ZONA)->hour;

        return $hora >= (int) config('chatbot.aviso_ventana.desde') && $hora < (int) config('chatbot.aviso_ventana.hasta');
    }

    /**
     * {pedido} is the order number; {confirmacion} asks to confirm the pickup point and name, or for them
     * when the customer did not give them yet; {nombre} and {punto} are those two alone.
     */
    public function mensaje(Collection $ventas): string
    {
        $ventas = $ventas->sortBy('id')->values();
        $ultima = $ventas->last();
        $nombre = (string) ($ultima->nombre_entrega ?: $ultima->contactoWhatsapp?->nombre);
        $punto = (string) $ultima->punto_entrega;

        $confirmacion = filled($ultima->nombre_entrega) && filled($punto)
            ? "¿Nos confirmas que lo dejamos en {$punto}, a nombre de {$ultima->nombre_entrega}?"
            : '¿Nos confirmas en qué punto lo quieres recoger y tu nombre y apellido para la entrega?';

        return trim(strtr(Ajustes::get('chatbot_mensaje_aviso_ventana'), [
            '{pedido}' => $ventas->pluck('id')->implode(' y #'),
            '{confirmacion}' => $confirmacion,
            '{nombre}' => $nombre,
            '{punto}' => $punto,
        ]));
    }
}
