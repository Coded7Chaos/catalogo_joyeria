<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // People who wrote to the store's WhatsApp number (or were saved by hand).
        Schema::create('whatsapp_contactos', function (Blueprint $table) {
            $table->id();
            $table->string('wa_id', 32)->unique();            // phone in international format, digits only
            $table->string('nombre_perfil')->nullable();       // name shown in their WhatsApp profile
            $table->string('nombre')->nullable();              // name the team saved
            $table->text('notas')->nullable();
            $table->foreignId('id_cliente')->nullable()->constrained('clientes')->nullOnDelete();
            $table->string('modo', 10)->default('bot');        // bot | humano
            $table->string('motivo_humano')->nullable();       // why a person took over
            $table->timestamp('ultimo_entrante_at')->nullable(); // opens WhatsApp's 24-hour reply window
            $table->timestamp('ultimo_mensaje_at')->nullable();
            $table->unsignedInteger('no_leidos')->default(0);
            $table->timestamps();
        });

        Schema::create('whatsapp_mensajes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_contacto')->constrained('whatsapp_contactos')->cascadeOnDelete();
            $table->string('wa_message_id')->nullable()->unique();
            $table->string('direccion', 10);                   // entrante | saliente
            $table->string('autor', 10);                       // cliente | bot | humano
            $table->string('tipo', 20)->default('texto');      // texto | imagen | audio | documento | otro
            $table->text('texto')->nullable();
            $table->string('url_media')->nullable();
            $table->string('estado', 20)->nullable();          // enviado | entregado | leido | fallido | recibido
            $table->text('error')->nullable();
            $table->foreignId('id_admin')->nullable()->constrained('clientes')->nullOnDelete();
            $table->timestamps();
            $table->index(['id_contacto', 'id']);
        });

        // Payment QR images made by a person in the bank app, each for one amount.
        Schema::create('qr_cobros', function (Blueprint $table) {
            $table->id();
            $table->decimal('monto', 10, 2);
            $table->string('url_imagen');
            $table->string('descripcion')->nullable();
            $table->boolean('reutilizable')->default(false);
            $table->string('estado', 15)->default('disponible'); // disponible | asignado | usado
            $table->unsignedBigInteger('id_venta')->nullable();
            $table->timestamps();
            $table->index(['estado', 'monto']);
        });

        Schema::table('ventas', function (Blueprint $table) {
            $table->string('origen', 20)->default('tienda');
            $table->foreignId('id_contacto_whatsapp')->nullable()->constrained('whatsapp_contactos')->nullOnDelete();
            $table->foreignId('id_qr')->nullable()->constrained('qr_cobros')->nullOnDelete();
            $table->foreignId('verificado_por')->nullable()->constrained('clientes')->nullOnDelete();
            $table->timestamp('verificado_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('verificado_por');
            $table->dropConstrainedForeignId('id_qr');
            $table->dropConstrainedForeignId('id_contacto_whatsapp');
            $table->dropColumn(['origen', 'verificado_at']);
        });
        Schema::dropIfExists('qr_cobros');
        Schema::dropIfExists('whatsapp_mensajes');
        Schema::dropIfExists('whatsapp_contactos');
    }
};
