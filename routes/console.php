<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// WhatsApp bot: answers waiting chats. Needs the server cron: * * * * * php artisan schedule:run
\Illuminate\Support\Facades\Schedule::command('chatbot:responder')->everyMinute();

// Before the 24-hour WhatsApp window closes, customers with a paid order not delivered yet get a
// free message that asks them to confirm their delivery data (App\Services\Chatbot\AvisoVentana).
\Illuminate\Support\Facades\Schedule::command('chatbot:avisos')->everyFiveMinutes()->withoutOverlapping();
