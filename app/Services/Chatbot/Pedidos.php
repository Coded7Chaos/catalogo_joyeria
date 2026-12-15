<?php

namespace App\Services\Chatbot;

use App\Models\QrCobro;
use App\Models\Variante;
use App\Models\Venta;
use App\Models\WhatsappContacto;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Orders taken over WhatsApp, paid by bank QR and confirmed by hand from the admin panel.
 *
 * Order states: pendiente (waiting for payment) → pagado (a person checked the payment) or cancelado.
 */
class Pedidos
{
    public function __construct(private Mensajeria $mensajeria)
    {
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
        return QrCobro::where('monto', round((float) $venta->monto_total, 2))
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
        $pie = "Pedido #{$venta->id}: {$moneda} ".number_format((float) $venta->monto_total, 2).'. Cuando pagues, envíanos la captura del comprobante por aquí.';
        $mensaje = $this->mensajeria->enviarImagen($contacto, $qr->url_imagen, $pie, $autor, $idAdmin);

        return $mensaje->estado !== 'fallido';
    }

    /** A person checked the bank and confirms the payment. */
    public function verificarPago(Venta $venta, int $idAdmin): void
    {
        if ($venta->estado !== 'pendiente') {
            throw new InvalidArgumentException('Este pedido ya no está pendiente.');
        }

        DB::transaction(function () use ($venta, $idAdmin) {
            foreach ($venta->detallesVentas as $detalle) {
                Variante::whereKey($detalle->id_variante)->update([
                    'stock' => DB::raw('CASE WHEN stock >= '.(int) $detalle->cantidad.' THEN stock - '.(int) $detalle->cantidad.' ELSE 0 END'),
                ]);
            }

            if ($venta->qr && ! $venta->qr->reutilizable) {
                $venta->qr->update(['estado' => 'usado']);
            }

            $venta->update(['estado' => 'pagado', 'verificado_por' => $idAdmin, 'verificado_at' => now()]);
        });

        $contacto = $venta->contactoWhatsapp;
        $plantilla = Ajustes::get('chatbot_mensaje_pago_confirmado');
        if ($contacto && $contacto->ventana_abierta && filled($plantilla)) {
            $this->mensajeria->enviarTexto($contacto, str_replace('{pedido}', (string) $venta->id, $plantilla), 'humano', $idAdmin);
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

    private function liberarQr(Venta $venta): void
    {
        $qr = $venta->qr;
        if ($qr && ! $qr->reutilizable && $qr->estado === 'asignado') {
            $qr->update(['estado' => 'disponible', 'id_venta' => null]);
        }
    }
}
