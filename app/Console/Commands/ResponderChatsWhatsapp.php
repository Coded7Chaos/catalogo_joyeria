<?php

namespace App\Console\Commands;

use App\Jobs\ResponderWhatsapp;
use App\Services\Chatbot\Control;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * Answers the chats whose customer stopped writing a few seconds ago. The scheduler starts it
 * every minute (cron: php artisan schedule:run) and it keeps checking for about 50 seconds.
 * Up to three copies run at once, so a busy live does not pile up; a lock per chat keeps
 * two copies from answering the same chat.
 */
class ResponderChatsWhatsapp extends Command
{
    protected $signature = 'chatbot:responder {--una-vez : Revisa los chats una sola vez y termina}';

    protected $description = 'Responde con el bot los chats de WhatsApp que esperan respuesta';

    private const TURNOS = 3;

    public function handle(Control $control): int
    {
        $control->latidoCron();

        $turno = $this->tomarTurno();
        if (! $turno) {
            return self::SUCCESS;
        }

        $hasta = now()->addSeconds(50);

        try {
            do {
                $control->latidoCron();

                if ($control->encendido() && $control->dentroDeHorario()) {
                    foreach ($control->chatsPorResponder() as $contacto) {
                        ResponderWhatsapp::dispatchSync($contacto->id, false, null, false);
                        if (now()->greaterThan($hasta)) {
                            break;
                        }
                    }
                }

                if ($this->option('una-vez')) {
                    break;
                }
                Sleep::for(4)->seconds();
            } while (now()->lessThan($hasta));
        } finally {
            $turno->release();
        }

        return self::SUCCESS;
    }

    private function tomarTurno(): ?\Illuminate\Contracts\Cache\Lock
    {
        for ($i = 0; $i < self::TURNOS; $i++) {
            $lock = Cache::lock('chatbot:cron:turno:'.$i, 120);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }
}
