<?php

namespace App\Jobs;

use App\Models\WhatsappContacto;
use App\Services\Chatbot\AsistenteVentas;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;

/**
 * Runs right after the webhook has answered Meta (dispatch()->afterResponse()), so no queue worker is needed.
 */
class ResponderWhatsapp
{
    use Dispatchable;

    /** $manual: a person pressed "Responder con el bot" in the panel. */
    public function __construct(public int $idContacto, public bool $manual = false)
    {
    }

    public function handle(AsistenteVentas $asistente): void
    {
        $lock = Cache::lock('chatbot:contacto:'.$this->idContacto, 180);

        // Another request is already answering this chat; it re-reads the chat before it finishes.
        if (! $lock->get()) {
            return;
        }

        try {
            for ($i = 0; $i < 3; $i++) {
                $contacto = WhatsappContacto::find($this->idContacto);
                if (! $contacto) {
                    return;
                }

                $ultimo = $contacto->mensajes()->latest('id')->value('id');
                $asistente->responder($contacto, $this->manual);

                // If the customer wrote again while we were answering, answer that too.
                $ultimoEntrante = $contacto->mensajes()->where('direccion', 'entrante')->latest('id')->value('id');
                if ($ultimoEntrante <= $ultimo) {
                    return;
                }
            }
        } finally {
            $lock->release();
        }
    }
}
