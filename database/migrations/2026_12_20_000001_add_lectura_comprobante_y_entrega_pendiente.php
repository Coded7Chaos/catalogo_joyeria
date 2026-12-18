<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the bot read on the receipt (amount, date, whether it matches), for the person who verifies.
        Schema::table('ventas', function (Blueprint $table) {
            $table->json('lectura_comprobante')->nullable();
        });
        // Name and pickup point the customer gave before there was an order: they go into the next one.
        Schema::table('whatsapp_contactos', function (Blueprint $table) {
            $table->json('entrega_pendiente')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ventas', fn (Blueprint $table) => $table->dropColumn('lectura_comprobante'));
        Schema::table('whatsapp_contactos', fn (Blueprint $table) => $table->dropColumn('entrega_pendiente'));
    }
};
