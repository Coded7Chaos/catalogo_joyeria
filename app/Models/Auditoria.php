<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One change in the WhatsApp panel: who (a person or the bot), what and when. */
class Auditoria extends Model
{
    protected $table = 'auditoria';

    public const UPDATED_AT = null;

    protected $fillable = ['id_admin', 'autor', 'accion', 'tipo', 'id_objeto', 'descripcion', 'cambios', 'ip'];

    protected $casts = [
        'cambios' => 'array',
        'created_at' => 'datetime',
    ];

    public function admin()
    {
        return $this->belongsTo(Cliente::class, 'id_admin');
    }
}
