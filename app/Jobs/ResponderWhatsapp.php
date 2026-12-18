<?php

namespace App\Jobs;

use App\Models\WhatsappContacto;
use App\Services\Chatbot\AsistenteVentas;
use App\Services\Chatbot\Control;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * Answers one chat. It runs in three ways, none needing a queue worker:
 * - from the cron runner (chatbot:responder), the usual way;
 * - right after the webhook answered Meta (afterResponse), only when the cron is not running:
 *   then it first waits, and gives up if the customer wrote again (that newer message answers);
 * - from the panel buttons ($manual).
 */
class ResponderWhatsapp
{
    use Dispatchable;

    /**
     * @param  bool  $manual  a person pressed "Responder con el bot" or "Aprobar"
     * @param  int|null  $esperarTrasMensaje  wait first, and only answer if this is still the customer's last message
     * @param  bool  $bloquear  wait for another reply to this chat to finish (false: skip the chat)
     * @param  bool  $porNota  a person left a note and asked the bot to act on it now
     */
    public function __construct(
        public int $idContacto,
        public bool $manual = false,
        public ?int $esperarTrasMensaje = null,
        public bool $bloquear = true,
        public bool $porNota = false,
    ) {
    }

    public function handle(AsistenteVentas $asistente, Control $control): void
    {
        if ($this->esperarTrasMensaje !== null) {
            Sleep::for($control->esperaSegundos())->seconds();

            $ultimo = WhatsappContacto::find($this->idContacto)?->mensajes()->where('direccion', 'entrante')->max('id');
            if ((int) $ultimo !== $this->esperarTrasMensaje) {
                return; // The customer kept writing; the job of their last message answers everything.
            }
        }

        $lock = Cache::lock('chatbot:contacto:'.$this->idContacto, 180);
        try {
            $tomado = $this->bloquear ? $lock->block(90) : $lock->get();
        } catch (LockTimeoutException) {
            $tomado = false;
        }
        if (! $tomado) {
            return;
        }

        try {
            $contacto = WhatsappContacto::find($this->idContacto);
            if ($contacto) {
                $asistente->responder($contacto, $this->manual, $this->porNota);
            }
        } finally {
            $lock->release();
        }
    }
}
