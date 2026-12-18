<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappMensaje extends Model
{
    /**
     * A note from the team for the bot (direccion 'interno'): it is never sent to WhatsApp and the
     * customer never sees it. Its estado is 'pendiente' until the bot reads it, then 'leido'.
     */
    public const INTERNO = 'interno';

    protected $table = 'whatsapp_mensajes';

    protected $fillable = [
        'id_contacto', 'wa_message_id', 'direccion', 'autor', 'tipo', 'texto', 'url_media',
        'nombre_archivo', 'mime', 'datos', 'responde_a', 'reaccion_cliente', 'reaccion_equipo',
        'estado', 'error', 'id_admin',
    ];

    protected $casts = [
        'datos' => 'array',
    ];

    protected $appends = ['url_publica'];

    public function getUrlPublicaAttribute(): ?string
    {
        return $this->url_media ? \Illuminate\Support\Facades\Storage::disk('public')->url($this->url_media) : null;
    }

    public function contacto()
    {
        return $this->belongsTo(WhatsappContacto::class, 'id_contacto');
    }

    /** The message this one quotes (a WhatsApp reply). */
    public function respondeA()
    {
        return $this->belongsTo(self::class, 'responde_a');
    }

    public function admin()
    {
        return $this->belongsTo(Cliente::class, 'id_admin');
    }
}
