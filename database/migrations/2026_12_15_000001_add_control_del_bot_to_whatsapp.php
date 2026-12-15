<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // pendiente: nobody approved the chat yet, so Claude does not answer it.
        // aprobado: Claude may answer. bloqueado: spam or out of scope, Claude never answers.
        Schema::table('whatsapp_contactos', function (Blueprint $table) {
            $table->string('aprobacion', 12)->default('pendiente')->after('modo');
        });

        // One row per day with what the assistant spent, to watch the API key's usage.
        Schema::create('chatbot_uso_diario', function (Blueprint $table) {
            $table->id();
            $table->date('fecha')->unique();
            $table->unsignedInteger('respuestas')->default(0);   // replies sent by the bot
            $table->unsignedInteger('llamadas')->default(0);     // requests to Claude (one reply can take several)
            $table->unsignedBigInteger('tokens_entrada')->default(0);
            $table->unsignedBigInteger('tokens_salida')->default(0);
            $table->unsignedBigInteger('tokens_cache_lectura')->default(0);
            $table->unsignedBigInteger('tokens_cache_escritura')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_uso_diario');
        Schema::table('whatsapp_contactos', function (Blueprint $table) {
            $table->dropColumn('aprobacion');
        });
    }
};
