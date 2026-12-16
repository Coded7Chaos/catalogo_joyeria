<?php

namespace App\Providers;

use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Claude or the store's local model, as chosen in the panel, each one the backup of the other.
        $this->app->bind(\App\Services\Chatbot\ClienteClaude::class, fn ($app) => new \App\Services\Chatbot\ClienteConRespaldo(
            $app->make(\App\Services\Chatbot\ClaudeSdk::class),
            $app->make(\App\Services\Chatbot\ModeloLocal::class),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);
    }
}
