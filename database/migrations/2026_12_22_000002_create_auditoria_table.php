<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who changed what in the WhatsApp panel, and when: orders, chats, contacts, QRs and the bot's settings.
     * Done by a person (id_admin) or by the bot (id_admin null). Rows are never edited or deleted.
     */
    public function up(): void
    {
        Schema::create('auditoria', function (Blueprint $table) {
            $table->id();
            // The person's name is kept too, so the row still says who it was if the account is deleted.
            $table->unsignedBigInteger('id_admin')->nullable()->index();
            $table->string('autor', 150);
            $table->string('accion', 60)->index();
            // What it was about: pedido, chat, contacto, qr or ajustes, and its id.
            $table->string('tipo', 20);
            $table->unsignedBigInteger('id_objeto')->nullable();
            $table->string('descripcion', 500);
            // [{campo, antes, despues, formato}] for the fields that changed.
            $table->json('cambios')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['tipo', 'id_objeto']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auditoria');
    }
};
