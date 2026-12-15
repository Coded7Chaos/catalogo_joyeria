<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Checks with BNB the pending orders that have a BNB QR, in case a payment notice was lost.
// On Hostinger, add a cron job every minute: php artisan schedule:run
Artisan::command('bnb:revisar-pagos', function (\App\Services\Chatbot\Pedidos $pedidos) {
    $pagados = $pedidos->revisarPagosBnb();
    $this->info($pagados === 1 ? '1 pedido confirmado como pagado.' : "{$pagados} pedidos confirmados como pagados.");
})->purpose('Consulta a BNB los pedidos pendientes con QR de BNB');

\Illuminate\Support\Facades\Schedule::command('bnb:revisar-pagos')->everyFiveMinutes()->withoutOverlapping();

// BNB asks the store to change the authorizationId it gave before using the API for the first time.
Artisan::command('bnb:cambiar-clave', function (\App\Services\Chatbot\BnbCliente $bnb) {
    $this->line('La clave nueva necesita 15 caracteres o más, con al menos una letra, un número y un símbolo (+ - / * $ < > ! ¡ # | =).');
    $nueva = (string) $this->secret('Clave nueva (authorizationId)');
    if (mb_strlen($nueva) < 15 || ! preg_match('/\pL/u', $nueva) || ! preg_match('/\d/', $nueva) || ! preg_match('/[+\-\/*$<>!¡#|=]/u', $nueva)) {
        $this->error('La clave no cumple lo que pide BNB. No se cambió nada.');

        return 1;
    }
    if ($nueva !== (string) $this->secret('Repítela')) {
        $this->error('Las dos claves no son iguales. No se cambió nada.');

        return 1;
    }

    $bnb->cambiarAutorizacion($nueva);
    $this->info('BNB aceptó la clave nueva. Ponla ahora en BNB_AUTHORIZATION_ID del .env y corre php artisan config:cache.');

    return 0;
})->purpose('Cambia el authorizationId de BNB (obligatorio la primera vez)');
