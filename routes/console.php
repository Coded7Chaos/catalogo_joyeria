<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// WhatsApp bot: answers waiting chats. Needs the server cron: * * * * * php artisan schedule:run
\Illuminate\Support\Facades\Schedule::command('chatbot:responder')->everyMinute();
