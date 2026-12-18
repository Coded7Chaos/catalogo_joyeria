<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the team closed the chat because the conversation is over. While it is closed the bot does
     * not write to the customer on its own (the notice before the 24-hour window ends). It opens again
     * by itself when the customer writes.
     */
    public function up(): void
    {
        Schema::table('whatsapp_contactos', function (Blueprint $table) {
            $table->timestamp('cerrado_at')->nullable()->after('fijado_at');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_contactos', function (Blueprint $table) {
            $table->dropColumn('cerrado_at');
        });
    }
};
