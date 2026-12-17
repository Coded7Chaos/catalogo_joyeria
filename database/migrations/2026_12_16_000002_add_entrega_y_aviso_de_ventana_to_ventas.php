<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            // When staff marked the order as delivered (left at the pickup point or handed over).
            $table->timestamp('entregado_at')->nullable()->after('verificado_at');
            // Last "your order is ready" notice sent before the 24-hour WhatsApp window closed, and how many.
            $table->timestamp('aviso_ventana_at')->nullable()->after('entregado_at');
            $table->unsignedTinyInteger('avisos_ventana')->default(0)->after('aviso_ventana_at');
        });
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropColumn(['entregado_at', 'aviso_ventana_at', 'avisos_ventana']);
        });
    }
};
