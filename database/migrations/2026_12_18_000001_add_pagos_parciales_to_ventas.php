<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Partial payments: how much of the order has arrived, each payment with its receipt,
     * and a note only the team sees.
     */
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->decimal('monto_pagado', 10, 2)->default(0)->after('monto_total');
            $table->json('pagos')->nullable()->after('monto_pagado');
            $table->text('nota_interna')->nullable()->after('observaciones');
        });

        // Orders already paid were paid in full.
        DB::table('ventas')->where('estado', 'pagado')->update(['monto_pagado' => DB::raw('monto_total')]);
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropColumn(['monto_pagado', 'pagos', 'nota_interna']);
        });
    }
};
