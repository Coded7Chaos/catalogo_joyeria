<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phones and computers of the team that asked for notifications (the admin app, installed or
     * not): where the browser's push service delivers them, and the browser's keys to encrypt them.
     */
    public function up(): void
    {
        Schema::create('push_suscripciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_cliente')->constrained('clientes')->cascadeOnDelete();
            $table->text('endpoint');
            // sha256 of the endpoint, to find it (the endpoint itself is too long for an index).
            $table->string('endpoint_hash', 64)->unique();
            $table->string('p256dh', 120);
            $table->string('auth', 40);
            $table->string('dispositivo', 120)->nullable();
            $table->timestamp('ultimo_envio_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_suscripciones');
    }
};
