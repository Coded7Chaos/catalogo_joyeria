<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappContacto extends Model
{
    protected $table = 'whatsapp_contactos';

    protected $fillable = [
        'wa_id', 'nombre_perfil', 'nombre', 'notas', 'id_cliente', 'modo', 'aprobacion', 'motivo_humano', 'respondido_hasta',
        'ultimo_entrante_at', 'ultimo_mensaje_at', 'no_leidos', 'archivado_at', 'fijado_at', 'cerrado_at', 'pedido_por_revisar',
        'entrega_pendiente',
    ];

    protected $casts = [
        'ultimo_entrante_at' => 'datetime',
        'ultimo_mensaje_at' => 'datetime',
        'archivado_at' => 'datetime',
        'fijado_at' => 'datetime',
        'cerrado_at' => 'datetime',
        'pedido_por_revisar' => 'array',
        'entrega_pendiente' => 'array',
    ];

    protected $appends = ['nombre_visible', 'ventana_abierta'];

    public function mensajes()
    {
        return $this->hasMany(WhatsappMensaje::class, 'id_contacto');
    }

    /** The WhatsApp conversation itself, without the team's notes for the bot. */
    public function conversacion()
    {
        return $this->mensajes()->where('direccion', '!=', WhatsappMensaje::INTERNO);
    }

    public function ventas()
    {
        return $this->hasMany(Venta::class, 'id_contacto_whatsapp');
    }

    public function cliente()
    {
        return $this->belongsTo(Cliente::class, 'id_cliente');
    }

    public function getNombreVisibleAttribute(): string
    {
        return $this->nombre ?: ($this->nombre_perfil ?: '+'.$this->wa_id);
    }

    /** WhatsApp only allows free-form replies within 24 hours of the customer's last message. */
    public function getVentanaAbiertaAttribute(): bool
    {
        return $this->ultimo_entrante_at !== null && $this->ultimo_entrante_at->gt(now()->subHours(24));
    }

    public function atiendeBot(): bool
    {
        return $this->modo === 'bot';
    }

    public function aprobado(): bool
    {
        return $this->aprobacion === 'aprobado';
    }
}
