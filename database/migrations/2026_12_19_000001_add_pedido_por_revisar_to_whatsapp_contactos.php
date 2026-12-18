<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the bot wants to register an order a person must check first (a price far above the usual),
     * it keeps what it understood here, so the team creates the order from it in one step.
     *
     * Notes for the bot are stored as messages with direccion = 'interno' (the column already fits it).
     */
    public function up(): void
    {
        Schema::table('whatsapp_contactos', function (Blueprint $table) {
            $table->json('pedido_por_revisar')->nullable()->after('motivo_humano');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_contactos', function (Blueprint $table) {
            $table->dropColumn('pedido_por_revisar');
        });
    }
};
