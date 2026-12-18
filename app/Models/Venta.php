<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Venta extends Model
{
    protected $fillable= [
        'id_cliente',
        'monto_total',
        'monto_pagado',
        'pagos',
        'descuento_global',
        'url_comprobante',
        'estado',
        'observaciones',
        'nota_interna',
        'origen',
        'id_contacto_whatsapp',
        'id_qr',
        'verificado_por',
        'verificado_at',
        'items_live',
        'nombre_entrega',
        'punto_entrega',
        'entregado_at',
        'aviso_ventana_at',
        'avisos_ventana',
        'lectura_comprobante',
    ];

    protected $casts = [
        'verificado_at' => 'datetime',
        'entregado_at' => 'datetime',
        'aviso_ventana_at' => 'datetime',
        'items_live' => 'array',
        'pagos' => 'array',
        'lectura_comprobante' => 'array',
        'monto_pagado' => 'decimal:2',
    ];

    /** What the customer still owes. Zero once paid in full; on an order accepted as paid it is the amount forgiven. */
    public function getSaldoAttribute(): float
    {
        return max(0, round((float) $this->monto_total - (float) $this->monto_pagado, 2));
    }

    public function detallesVentas(){
        return $this->hasMany(DetalleVenta::class, 'id_venta');
    }

    public function cliente(){
        return $this->belongsTo(Cliente::class, 'id_cliente');
    }

    public function contactoWhatsapp(){
        return $this->belongsTo(WhatsappContacto::class, 'id_contacto_whatsapp');
    }

    public function qr(){
        return $this->belongsTo(QrCobro::class, 'id_qr');
    }

    public function verificador(){
        return $this->belongsTo(Cliente::class, 'verificado_por');
    }
}
