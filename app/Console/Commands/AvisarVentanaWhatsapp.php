<?php

namespace App\Console\Commands;

use App\Services\Chatbot\AvisoVentana;
use Illuminate\Console\Command;

class AvisarVentanaWhatsapp extends Command
{
    protected $signature = 'chatbot:avisos';

    protected $description = 'Escribe a los clientes con pedidos pagados sin entregar antes de que se cierre la ventana de 24 h de WhatsApp';

    public function handle(AvisoVentana $avisos): int
    {
        $enviados = $avisos->enviarPendientes();
        if ($enviados > 0) {
            $this->info("Avisos enviados: {$enviados}");
        }

        return self::SUCCESS;
    }
}
