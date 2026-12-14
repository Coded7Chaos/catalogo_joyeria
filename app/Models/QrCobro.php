<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A payment QR image made by a person in the bank's app for one fixed amount. */
class QrCobro extends Model
{
    protected $table = 'qr_cobros';

    protected $fillable = ['monto', 'url_imagen', 'descripcion', 'reutilizable', 'estado', 'id_venta'];

    protected $casts = [
        'monto' => 'decimal:2',
        'reutilizable' => 'boolean',
    ];

    protected $appends = ['url_publica'];

    public function getUrlPublicaAttribute(): string
    {
        return \Illuminate\Support\Facades\Storage::disk('public')->url($this->url_imagen);
    }

    public function venta()
    {
        return $this->belongsTo(Venta::class, 'id_venta');
    }
}
