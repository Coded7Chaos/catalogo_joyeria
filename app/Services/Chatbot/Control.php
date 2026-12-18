<?php

namespace App\Services\Chatbot;

use App\Models\WhatsappContacto;
use App\Models\WhatsappMensaje;
use App\Services\Auditoria;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Decides whether Claude may answer a chat, and keeps the daily count of what the API key spends.
 *
 * Order of the checks: the switch (and CHATBOT_ACTIVO), the chat's approval, opening hours
 * (only for automatic replies, a person pressing "Responder" skips them) and the daily limits.
 */
class Control
{
    /** Why Claude must not answer this chat now, or null when it may. */
    public function motivoParaNoResponder(WhatsappContacto $contacto, bool $manual = false): ?string
    {
        if (! $this->encendido()) {
            return 'Las respuestas del bot están apagadas.';
        }
        if ($contacto->aprobacion === 'bloqueado') {
            return 'Este chat está marcado como ignorado.';
        }
        if (! $contacto->aprobado() && $this->requiereAprobacion() && ! $manual) {
            return 'Chat nuevo: espera que alguien del equipo lo apruebe.';
        }
        if (! $manual && ! $this->dentroDeHorario()) {
            return 'Fuera del horario de respuesta del bot.';
        }

        return $this->limiteAlcanzado($contacto);
    }

    public function encendido(): bool
    {
        return (bool) config('chatbot.activo') && Ajustes::get('chatbot_respuestas_activas') === '1';
    }

    public function requiereAprobacion(): bool
    {
        return Ajustes::get('chatbot_requiere_aprobacion') !== '0';
    }

    public function dentroDeHorario(?CarbonInterface $momento = null): bool
    {
        if (Ajustes::get('chatbot_horario_activo') !== '1') {
            return true;
        }

        $ahora = ($momento ?? now())->copy()->setTimezone(config('chatbot.zona_horaria'));
        $dias = array_filter(explode(',', Ajustes::get('chatbot_horario_dias')));
        if (! in_array((string) $ahora->dayOfWeekIso, $dias, true)) {
            return false;
        }

        $hora = $ahora->format('H:i');
        $desde = Ajustes::get('chatbot_horario_desde') ?: '00:00';
        $hasta = Ajustes::get('chatbot_horario_hasta') ?: '23:59';

        // A range like 20:00 to 02:00 crosses midnight.
        return $desde <= $hasta
            ? $hora >= $desde && $hora < $hasta
            : $hora >= $desde || $hora < $hasta;
    }

    /** Daily caps, so a chatty or abusive number can't run up the bill. */
    public function limiteAlcanzado(WhatsappContacto $contacto): ?string
    {
        return $this->limiteDelChat($contacto) ?? $this->limiteGlobal();
    }

    public function limiteDelChat(WhatsappContacto $contacto): ?string
    {
        $porChat = (int) Ajustes::get('chatbot_max_respuestas_chat_dia');

        return $porChat > 0 && $this->respuestasHoy($contacto) >= $porChat
            ? "Este chat llegó al límite de {$porChat} respuestas del bot por día."
            : null;
    }

    public function limiteGlobal(): ?string
    {
        $total = (int) Ajustes::get('chatbot_max_respuestas_dia');
        if ($total > 0 && $this->respuestasHoy() >= $total) {
            return "El bot llegó al límite de {$total} respuestas por día entre todos los chats.";
        }

        return null;
    }

    /** Bot replies since midnight in the store's time zone, for one chat or for all. */
    public function respuestasHoy(?WhatsappContacto $contacto = null): int
    {
        $desde = now(config('chatbot.zona_horaria'))->startOfDay()->setTimezone(config('app.timezone'));

        return WhatsappMensaje::query()
            ->where('autor', 'bot')
            ->where('created_at', '>=', $desde)
            ->when($contacto, fn ($q) => $q->where('id_contacto', $contacto->id))
            ->count();
    }

    /** Seconds to wait after the customer's last message, so several messages get one answer. */
    public function esperaSegundos(): int
    {
        return max(0, min(120, (int) Ajustes::get('chatbot_espera_segundos')));
    }

    /**
     * Live buyers write "mio 20": with that setting on, their chat is approved without waiting for a person.
     * Returns true when it approved the chat now.
     */
    public function aprobarSiEsDelLive(WhatsappContacto $contacto): bool
    {
        if ($contacto->aprobacion !== 'pendiente' || Ajustes::get('chatbot_aprobar_live') !== '1') {
            return false;
        }

        $textos = $contacto->mensajes()->where('direccion', 'entrante')->latest('id')->limit(10)->pluck('texto');
        if (! $textos->contains(fn ($t) => Pedidos::pareceDelLive($t))) {
            return false;
        }

        $contacto->update(['aprobacion' => 'aprobado']);
        Auditoria::delBot('chat.aprobado_live', 'chat', $contacto, "Aprobó solo el chat de {$contacto->nombre_visible}: escribió por el live.");

        return true;
    }

    /**
     * Chats where the customer stopped writing at least the waiting time ago and nobody answered yet.
     * The cron runner (chatbot:responder) answers them.
     */
    public function chatsPorResponder(int $limite = 30): \Illuminate\Support\Collection
    {
        // The team's notes for the bot are not part of the conversation.
        $ultimaDireccion = "(SELECT m.direccion FROM whatsapp_mensajes m WHERE m.id_contacto = whatsapp_contactos.id AND m.direccion <> 'interno' ORDER BY m.id DESC LIMIT 1)";
        $ultimoEntrante = "(SELECT MAX(m.id) FROM whatsapp_mensajes m WHERE m.id_contacto = whatsapp_contactos.id AND m.direccion = 'entrante')";

        return WhatsappContacto::query()
            ->where('modo', 'bot')
            ->where('aprobacion', '!=', 'bloqueado')
            ->when($this->requiereAprobacion(), fn ($q) => $q->where('aprobacion', 'aprobado'))
            ->where('ultimo_entrante_at', '<=', now()->subSeconds($this->esperaSegundos()))
            ->where('ultimo_entrante_at', '>=', now()->subHours(config('chatbot.responder_hasta_horas')))
            ->whereRaw("{$ultimaDireccion} = 'entrante'")
            ->whereRaw("COALESCE(respondido_hasta, 0) < {$ultimoEntrante}")
            ->orderBy('ultimo_entrante_at')
            ->limit($limite)
            ->get();
    }

    /** The cron runner calls this every few seconds; the panel uses it to tell whether the cron is set up. */
    public function latidoCron(): void
    {
        Cache::put('chatbot:cron:latido', now()->timestamp, now()->addMinutes(10));
    }

    public function cronFunciona(): bool
    {
        $ultimo = (int) Cache::get('chatbot:cron:latido', 0);

        return $ultimo > 0 && now()->timestamp - $ultimo <= 150;
    }

    /** Adds one request to Claude to today's usage. $uso holds the token counts the API returned. */
    public function registrarLlamada(array $uso): void
    {
        if (($uso['proveedor'] ?? 'claude') === 'local') {
            $this->sumar(['llamadas_local' => 1]);

            return;
        }

        $this->sumar([
            'llamadas' => 1,
            'tokens_entrada' => (int) ($uso['entrada'] ?? 0),
            'tokens_salida' => (int) ($uso['salida'] ?? 0),
            'tokens_cache_lectura' => (int) ($uso['cache_lectura'] ?? 0),
            'tokens_cache_escritura' => (int) ($uso['cache_escritura'] ?? 0),
        ]);
    }

    public function registrarRespuesta(): void
    {
        $this->sumar(['respuestas' => 1]);
    }

    /** Usage of today and of the current month, with the estimated cost in US$. */
    public function resumenUso(): array
    {
        $zona = config('chatbot.zona_horaria');
        $hoy = now($zona)->toDateString();
        $inicioMes = now($zona)->startOfMonth()->toDateString();

        $fila = fn ($query) => (array) $query->selectRaw(
            'COALESCE(SUM(respuestas),0) respuestas, COALESCE(SUM(llamadas),0) llamadas, COALESCE(SUM(llamadas_local),0) llamadas_local, '
            .'COALESCE(SUM(tokens_entrada),0) tokens_entrada, COALESCE(SUM(tokens_salida),0) tokens_salida, '
            .'COALESCE(SUM(tokens_cache_lectura),0) tokens_cache_lectura, COALESCE(SUM(tokens_cache_escritura),0) tokens_cache_escritura'
        )->first();

        $hoyFila = $fila(DB::table('chatbot_uso_diario')->where('fecha', $hoy));
        $mesFila = $fila(DB::table('chatbot_uso_diario')->where('fecha', '>=', $inicioMes));

        return [
            'hoy' => $hoyFila + ['costo' => $this->costo($hoyFila)],
            'mes' => $mesFila + ['costo' => $this->costo($mesFila)],
            'modelo' => config('chatbot.claude.modelo'),
        ];
    }

    private function costo(array $fila): ?float
    {
        $precio = config('chatbot.precios.'.config('chatbot.claude.modelo'));
        if (! $precio) {
            return null;
        }

        return round((
            $fila['tokens_entrada'] * $precio['entrada']
            + $fila['tokens_salida'] * $precio['salida']
            + $fila['tokens_cache_lectura'] * $precio['cache_lectura']
            + $fila['tokens_cache_escritura'] * $precio['cache_escritura']
        ) / 1_000_000, 4);
    }

    private function sumar(array $columnas): void
    {
        $fecha = now(config('chatbot.zona_horaria'))->toDateString();
        DB::table('chatbot_uso_diario')->insertOrIgnore(['fecha' => $fecha, 'created_at' => now(), 'updated_at' => now()]);

        $cambios = collect($columnas)->mapWithKeys(fn ($n, $col) => [$col => DB::raw("{$col} + ".(int) $n)])->all();
        DB::table('chatbot_uso_diario')->where('fecha', $fecha)->update($cambios + ['updated_at' => now()]);
    }
}
