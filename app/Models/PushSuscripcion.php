<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A phone or computer of the team that receives notifications (see App\Services\Avisos\Avisos). */
class PushSuscripcion extends Model
{
    protected $table = 'push_suscripciones';

    protected $fillable = ['id_cliente', 'endpoint', 'endpoint_hash', 'p256dh', 'auth', 'dispositivo', 'ultimo_envio_at'];

    protected $casts = ['ultimo_envio_at' => 'datetime'];

    public static function hash(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    public function usuario()
    {
        return $this->belongsTo(Cliente::class, 'id_cliente');
    }
}
