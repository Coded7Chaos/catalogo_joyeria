<?php

namespace App\Services\Chatbot;

use App\Models\WhatsappContacto;
use App\Models\WhatsappMensaje;
use Carbon\CarbonInterface;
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

    /** Adds one request to Claude to today's usage. $uso holds the token counts the API returned. */
    public function registrarLlamada(array $uso): void
    {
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
            'COALESCE(SUM(respuestas),0) respuestas, COALESCE(SUM(llamadas),0) llamadas, '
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
