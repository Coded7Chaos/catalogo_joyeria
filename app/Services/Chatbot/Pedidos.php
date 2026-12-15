<?php

namespace App\Services\Chatbot;

use App\Models\QrCobro;
use App\Models\Variante;
use App\Models\Venta;
use App\Models\WhatsappContacto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Orders taken over WhatsApp and paid by bank QR.
 *
 * With BNB configured, each order gets its own QR from BNB's API and BNB confirms the payment.
 * Without it, the QR images uploaded by hand are used and a person confirms the payment from the panel.
 *
 * Order states: pendiente (waiting for payment) → pagado (BNB or a person confirmed it) or cancelado.
 */
class Pedidos
{
    public function __construct(private Mensajeria $mensajeria, private BnbCliente $bnb)
    {
    }

    /**
     * The QR to send for a new order: a new one from BNB when BNB is configured,
     * otherwise (or if BNB fails) a free uploaded QR of the same amount.
     */
    public function qrParaPedido(Venta $venta): ?QrCobro
    {
        if ($this->bnb->configurado()) {
            try {
                return $this->generarQrBnb($venta);
            } catch (Throwable $e) {
                Log::warning('No se pudo generar el QR de BNB para el pedido #'.$venta->id.': '.$e->getMessage());
            }
        }

        return $this->buscarQr($venta);
    }

    /** Asks BNB for a one-time QR with the order total and stores its image for WhatsApp. */
    public function generarQrBnb(Venta $venta): QrCobro
    {
        $vence = now()->addDays(max(1, (int) config('chatbot.bnb.dias_vigencia')));
        $qr = $this->bnb->generarQr((float) $venta->monto_total, 'Pedido '.$venta->id, $vence, 'venta:'.$venta->id);

        // PNG with a random name: WhatsApp downloads it from a public URL.
        $ruta = 'qr/'.Str::random(40).'.png';
        Storage::disk('public')->put($ruta, $qr['imagen']);

        return QrCobro::create([
            'origen' => 'bnb',
            'bnb_qr_id' => $qr['id'],
            'monto' => $venta->monto_total,
            'url_imagen' => $ruta,
            'descripcion' => 'BNB · Pedido #'.$venta->id,
            'reutilizable' => false,
            'estado' => 'disponible',
            'vence_at' => $vence->endOfDay(),
        ]);
    }

    /**
     * BNB said a QR was paid. The notice is not signed, so the QR's state is read again from BNB
     * and the order is only marked paid when BNB itself says the QR was used.
     *
     * Returns pagado, ya_pagado, sin_pago, vencido or desconocido.
     */
    public function confirmarPagoBnb(string $bnbQrId): string
    {
        $qr = QrCobro::where('origen', 'bnb')->where('bnb_qr_id', $bnbQrId)->first();
        $venta = $qr?->venta;
        if (! $qr || ! $venta) {
            return 'desconocido';
        }
        if ($venta->estado === 'pagado') {
            return 'ya_pagado';
        }

        $estado = $this->bnb->estado($bnbQrId);

        if ($estado['estado'] === BnbCliente::USADO) {
            $qr->update(['bnb_voucher' => $estado['voucher']]);
            try {
                $this->verificarPago($venta, null, 'banco');
            } catch (InvalidArgumentException) {
                return $venta->fresh()->estado === 'pagado' ? 'ya_pagado' : 'sin_pago';
            }

            return 'pagado';
        }

        if ($estado['estado'] === BnbCliente::EXPIRADO && $qr->estado === 'asignado') {
            $qr->update(['estado' => 'vencido']);

            return 'vencido';
        }

        return 'sin_pago';
    }

    /**
     * Checks with BNB every pending order that has a BNB QR, in case a notice was lost.
     *
     * @return int how many orders were confirmed as paid
     */
    public function revisarPagosBnb(): int
    {
        if (! $this->bnb->configurado()) {
            return 0;
        }

        $pagados = 0;
        QrCobro::where('origen', 'bnb')->where('estado', 'asignado')
            ->whereHas('venta', fn ($q) => $q->where('estado', 'pendiente'))
            ->orderBy('id')
            ->each(function (QrCobro $qr) use (&$pagados) {
                try {
                    if ($this->confirmarPagoBnb($qr->bnb_qr_id) === 'pagado') {
                        $pagados++;
                    }
                } catch (Throwable $e) {
                    Log::warning("No se pudo consultar en BNB el QR {$qr->bnb_qr_id}: ".$e->getMessage());
                }
            });

        return $pagados;
    }

    /**
     * Creates the order with prices taken from the catalog, never from the chat.
     *
     * @param  array<int, array{id_variante: int, cantidad: int}>  $items
     */
    public function crear(WhatsappContacto $contacto, array $items, string $entrega, ?string $direccion, ?string $nombre, ?string $nota): Venta
    {
        if ($items === []) {
            throw new InvalidArgumentException('El pedido no tiene productos.');
        }

        return DB::transaction(function () use ($contacto, $items, $entrega, $direccion, $nombre, $nota) {
            $lineas = [];
            $subtotal = 0.0;

            foreach ($items as $item) {
                $cantidad = max(1, (int) ($item['cantidad'] ?? 1));
                $variante = Variante::with('producto')->find((int) ($item['id_variante'] ?? 0));
                if (! $variante || ! $variante->producto) {
                    throw new InvalidArgumentException('No existe la variante '.($item['id_variante'] ?? '?').'.');
                }
                if ($variante->stock < $cantidad) {
                    throw new InvalidArgumentException("Solo quedan {$variante->stock} unidades de {$variante->producto->nombre} (variante {$variante->id}).");
                }
                $precio = (float) $variante->precio;
                $lineas[] = [$variante, $cantidad, $precio];
                $subtotal += $precio * $cantidad;
            }

            $envio = $entrega === 'envio' ? Ajustes::costoEnvio($subtotal) : 0.0;
            $total = round($subtotal + $envio, 2);

            $observaciones = collect([
                $nombre ? 'Nombre: '.$nombre : null,
                'Entrega: '.($entrega === 'envio' ? 'envío' : 'recojo en tienda'),
                $direccion ? 'Dirección: '.$direccion : null,
                $envio > 0 ? 'Costo de envío: '.number_format($envio, 2) : null,
                $nota ? 'Nota: '.$nota : null,
                'WhatsApp: +'.$contacto->wa_id,
            ])->filter()->implode("\n");

            $venta = Venta::create([
                'id_cliente' => $contacto->id_cliente,
                'monto_total' => $total,
                'descuento_global' => 0,
                'url_comprobante' => '',
                'estado' => 'pendiente',
                'observaciones' => $observaciones,
                'origen' => 'whatsapp',
                'id_contacto_whatsapp' => $contacto->id,
            ]);

            foreach ($lineas as [$variante, $cantidad, $precio]) {
                $venta->detallesVentas()->create([
                    'id_variante' => $variante->id,
                    'cantidad' => $cantidad,
                    'precio_unitario' => $precio,
                    'descuento_unitario' => 0,
                    'subtotal' => round($precio * $cantidad, 2),
                ]);
            }

            if ($nombre && blank($contacto->nombre)) {
                $contacto->update(['nombre' => $nombre]);
            }

            return $venta;
        });
    }

    /** Finds a free QR whose amount matches the order total exactly. */
    public function buscarQr(Venta $venta): ?QrCobro
    {
        return QrCobro::where('origen', 'manual')
            ->where('monto', round((float) $venta->monto_total, 2))
            ->where('estado', 'disponible')
            ->orderByDesc('reutilizable') // keep one-time QRs for when there is no reusable one
            ->orderBy('id')
            ->first();
    }

    /**
     * Links a QR to the order and sends it to the customer by WhatsApp.
     * Returns false when the order has no WhatsApp chat or the 24-hour window is closed.
     */
    public function enviarQr(Venta $venta, QrCobro $qr, string $autor = 'bot', ?int $idAdmin = null): bool
    {
        DB::transaction(function () use ($venta, $qr) {
            if ($venta->id_qr && $venta->id_qr !== $qr->id) {
                $this->liberarQr($venta);
            }
            $venta->update(['id_qr' => $qr->id]);
            if (! $qr->reutilizable) {
                $qr->update(['estado' => 'asignado', 'id_venta' => $venta->id]);
            }
        });

        $contacto = $venta->contactoWhatsapp;
        if (! $contacto || ! $contacto->ventana_abierta) {
            return false;
        }

        $moneda = config('chatbot.moneda');
        $pie = "Pedido #{$venta->id}: {$moneda} ".number_format((float) $venta->monto_total, 2).'. '
            .($qr->esDeBnb()
                ? 'Este QR es solo para tu pedido'.($qr->vence_at ? ' y vale hasta el '.$qr->vence_at->format('d/m/Y') : '').'. Cuando pagues, te confirmamos por aquí.'
                : 'Cuando pagues, envíanos la captura del comprobante por aquí.');
        $mensaje = $this->mensajeria->enviarImagen($contacto, $qr->url_imagen, $pie, $autor, $idAdmin);

        return $mensaje->estado !== 'fallido';
    }

    /**
     * Confirms the payment: a person who checked the bank ($via persona), or BNB itself ($via banco).
     */
    public function verificarPago(Venta $venta, ?int $idAdmin, string $via = 'persona'): void
    {
        DB::transaction(function () use ($venta, $idAdmin, $via) {
            // Locked, so that BNB's notice and a person's click can't both lower the stock.
            $actual = Venta::whereKey($venta->id)->lockForUpdate()->first();
            if (! $actual || $actual->estado !== 'pendiente') {
                throw new InvalidArgumentException('Este pedido ya no está pendiente.');
            }

            foreach ($venta->detallesVentas as $detalle) {
                Variante::whereKey($detalle->id_variante)->update([
                    'stock' => DB::raw('CASE WHEN stock >= '.(int) $detalle->cantidad.' THEN stock - '.(int) $detalle->cantidad.' ELSE 0 END'),
                ]);
            }

            if ($venta->qr && ! $venta->qr->reutilizable) {
                $venta->qr->update(['estado' => 'usado']);
            }

            $venta->update(['estado' => 'pagado', 'verificado_por' => $idAdmin, 'verificado_at' => now(), 'verificado_via' => $via]);
        });

        $contacto = $venta->contactoWhatsapp;
        $plantilla = Ajustes::get('chatbot_mensaje_pago_confirmado');
        if ($contacto && $contacto->ventana_abierta && filled($plantilla)) {
            $this->mensajeria->enviarTexto($contacto, str_replace('{pedido}', (string) $venta->id, $plantilla), $via === 'banco' ? 'bot' : 'humano', $idAdmin);
        }
    }

    public function cancelar(Venta $venta): void
    {
        if ($venta->estado !== 'pendiente') {
            throw new InvalidArgumentException('Solo se puede cancelar un pedido pendiente.');
        }

        DB::transaction(function () use ($venta) {
            $this->liberarQr($venta);
            $venta->update(['estado' => 'cancelado', 'id_qr' => null]);
        });
    }

    /** Saves the last image a customer sent as the receipt of their pending order. */
    public function adjuntarComprobante(WhatsappContacto $contacto, string $rutaImagen): void
    {
        $venta = $contacto->ventas()->where('estado', 'pendiente')->whereNotNull('id_qr')->latest('id')->first();
        $venta?->update(['url_comprobante' => $rutaImagen]);
    }

    /** An uploaded QR goes back to the free ones; a BNB QR belongs to one order, so it is cancelled at BNB. */
    private function liberarQr(Venta $venta): void
    {
        $qr = $venta->qr;
        if (! $qr || $qr->reutilizable || $qr->estado !== 'asignado') {
            return;
        }

        if ($qr->esDeBnb()) {
            try {
                $this->bnb->anular($qr->bnb_qr_id);
            } catch (Throwable $e) {
                Log::warning("No se pudo anular en BNB el QR {$qr->bnb_qr_id}: ".$e->getMessage());
            }
            $qr->update(['estado' => 'anulado']);

            return;
        }

        $qr->update(['estado' => 'disponible', 'id_venta' => null]);
    }
}
