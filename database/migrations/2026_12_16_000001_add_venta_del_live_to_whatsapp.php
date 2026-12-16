<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sales from the TikTok lives: the product is a screenshot and the price is what was said in the live.
        Schema::table('ventas', function (Blueprint $table) {
            $table->json('items_live')->nullable();             // [{descripcion, cantidad, precio, imagen}]
            $table->string('nombre_entrega', 150)->nullable();  // first and last name for the pickup point
            $table->string('punto_entrega', 255)->nullable();
        });

        // Id of the last customer message the bot already handled, so the same message is never answered twice.
        Schema::table('whatsapp_contactos', function (Blueprint $table) {
            $table->unsignedBigInteger('respondido_hasta')->nullable()->after('no_leidos');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_contactos', function (Blueprint $table) {
            $table->dropColumn('respondido_hasta');
        });
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropColumn(['items_live', 'nombre_entrega', 'punto_entrega']);
        });
    }
};
