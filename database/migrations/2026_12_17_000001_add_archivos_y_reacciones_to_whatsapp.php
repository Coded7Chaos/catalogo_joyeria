<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_contactos', function (Blueprint $table) {
            $table->timestamp('archivado_at')->nullable()->after('no_leidos');
            $table->timestamp('fijado_at')->nullable()->after('archivado_at');
        });

        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->string('nombre_archivo')->nullable()->after('url_media');
            $table->string('mime', 100)->nullable()->after('nombre_archivo');
            $table->json('datos')->nullable()->after('mime');                  // location, shared contacts, voice note
            $table->foreignId('responde_a')->nullable()->after('datos')        // the message this one quotes
                ->constrained('whatsapp_mensajes')->nullOnDelete();
            $table->string('reaccion_cliente', 32)->nullable()->after('responde_a');
            $table->string('reaccion_equipo', 32)->nullable()->after('reaccion_cliente');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('responde_a');
            $table->dropColumn(['nombre_archivo', 'mime', 'datos', 'reaccion_cliente', 'reaccion_equipo']);
        });

        Schema::table('whatsapp_contactos', function (Blueprint $table) {
            $table->dropColumn(['archivado_at', 'fijado_at']);
        });
    }
};
