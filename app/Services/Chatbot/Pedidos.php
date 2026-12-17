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
     * Registers what a customer wants from a TikTok live: each product is a screenshot plus the
     * price said in the live ("mio 20"). While the customer has not sent a receipt, the open order
     * is replaced by the new list; after a receipt, a new order is created.
     *
     * @param  array<int, array{descripcion: string, precio: float|int|string, cantidad?: int, imagen?: int|null}>  $items
     * @return array{0: Venta, 1: bool} the order, and whether its total changed (a new QR is needed)
     */
    public function registrarDelLive(WhatsappContacto $contacto, array $items): array
    {
        if ($items === []) {
            throw new InvalidArgumentException('El pedido no tiene productos.');
        }

        $lineas = [];
        foreach ($items as $item) {
            $lineas[] = $this->lineaDelLive($contacto, (array) $item);
        }
        $total = round(collect($lineas)->sum(fn ($l) => $l['precio'] * $l['cantidad']), 2);

        return DB::transaction(function () use ($contacto, $lineas, $total) {
            $imagenes = array_filter(array_column($lineas, 'imagen'));

            // A product screenshot sent after the QR may have been saved as the receipt by mistake.
            if ($imagenes !== []) {
                $contacto->ventas()->where('estado', 'pendiente')->whereIn('url_comprobante', $imagenes)->update(['url_comprobante' => '']);
            }

            $venta = $this->pedidoAbierto($contacto);
            $antes = $venta ? round((float) $venta->monto_total, 2) : null;

            $datos = [
                'items_live' => $lineas,
                'monto_total' => $total,
                'observaciones' => collect($lineas)->map(fn ($l) => "{$l['cantidad']} × {$l['descripcion']} (".number_format($l['precio'], 2).')')
                    ->push('WhatsApp: +'.$contacto->wa_id)->implode("\n"),
            ];

            if ($venta) {
                $venta->update($datos);
            } else {
                $venta = Venta::create($datos + [
                    'id_cliente' => $contacto->id_cliente,
                    'descuento_global' => 0,
                    'url_comprobante' => '',
                    'estado' => 'pendiente',
                    'origen' => 'whatsapp',
                    'id_contacto_whatsapp' => $contacto->id,
                ]);
            }

            return [$venta, $antes === null || $antes !== $total || ! $venta->id_qr];
        });
    }

    /** The pending order the customer has not paid yet (no receipt), if any. */
    public function pedidoAbierto(WhatsappContacto $contacto): ?Venta
    {
        return $contacto->ventas()->where('estado', 'pendiente')
            ->where(fn ($q) => $q->whereNull('url_comprobante')->orWhere('url_comprobante', ''))
            ->latest('id')->first();
    }

    /**
     * Sends the payment QR for the order total. Returns how it went:
     * 'exacto' (a QR for that amount), 'libre' (an open-amount QR, the amount goes in the caption),
     * 'sin_qr' (no QR uploaded, the team sends one) or 'fallido' (WhatsApp did not take it).
     */
    public function enviarQrDelPedido(Venta $venta): string
    {
        $qr = $this->buscarQr($venta);
        if (! $qr) {
            if ($venta->id_qr) {
                DB::transaction(function () use ($venta) {
                    $this->liberarQr($venta);
                    $venta->update(['id_qr' => null]);
                });
            }

            return 'sin_qr';
        }

        if (! $this->enviarQr($venta, $qr)) {
            return 'fallido';
        }

        return $this->esMontoLibre($qr) ? 'libre' : 'exacto';
    }

    /** Name and pickup point for the customer's latest order that is not cancelled. */
    public function guardarEntrega(WhatsappContacto $contacto, string $nombre, string $punto, ?string $nota = null): Venta
    {
        $nombre = trim(preg_replace('/\s+/', ' ', $nombre));
        $punto = trim($punto);
        if ($nombre === '' || $punto === '') {
            throw new InvalidArgumentException('Faltan el nombre y apellido o el punto de entrega.');
        }

        $venta = $contacto->ventas()->whereIn('estado', ['pendiente', 'pagado'])->latest('id')->first();
        if (! $venta) {
            throw new InvalidArgumentException('Este cliente todavía no tiene un pedido.');
        }

        $venta->update([
            'nombre_entrega' => mb_substr($nombre, 0, 150),
            'punto_entrega' => mb_substr($punto, 0, 255),
            'observaciones' => trim(($venta->observaciones ?? '').($nota ? "\nNota: ".mb_substr($nota, 0, 300) : '')),
        ]);

        if (blank($contacto->nombre)) {
            $contacto->update(['nombre' => mb_substr($nombre, 0, 120)]);
        }

        return $venta;
    }

    /** "mio 20", "mío", "miooo": how buyers claim a product in the live. */
    public static function pareceDelLive(?string $texto): bool
    {
        return (bool) preg_match('/(^|\P{L})m[ií]+[oó]+(\P{L}|$)/iu', (string) $texto);
    }

    public function esMontoLibre(QrCobro $qr): bool
    {
        return round((float) $qr->monto, 2) == 0.0;
    }

    private function lineaDelLive(WhatsappContacto $contacto, array $item): array
    {
        $descripcion = trim((string) ($item['descripcion'] ?? ''));
        $precio = round((float) str_replace(',', '.', (string) ($item['precio'] ?? 0)), 2);
        $cantidad = (int) ($item['cantidad'] ?? 1);
        if ($descripcion === '') {
            throw new InvalidArgumentException('Cada producto necesita una descripción corta.');
        }
        if ($precio <= 0) {
            throw new InvalidArgumentException("El precio {$precio} no es válido. Pregúntale al cliente el precio que le dijeron en el live.");
        }
        if ($cantidad < 1 || $cantidad > config('chatbot.live.cantidad_maxima')) {
            throw new InvalidArgumentException("La cantidad {$cantidad} no es válida. Para pedidos grandes, pasa el chat a una persona.");
        }

        return [
            'descripcion' => mb_substr($descripcion, 0, 120),
            'cantidad' => $cantidad,
            'precio' => $precio,
            'imagen' => isset($item['imagen']) && $item['imagen'] ? $this->imagenDelCliente($contacto, (int) $item['imagen']) : null,
        ];
    }

    /** Path of an image the customer sent in this chat, by message id. */
    private function imagenDelCliente(WhatsappContacto $contacto, int $idMensaje): string
    {
        $ruta = $contacto->mensajes()->whereKey($idMensaje)->where('direccion', 'entrante')->where('tipo', 'imagen')->value('url_media');
        if (blank($ruta)) {
            throw new InvalidArgumentException("No hay una imagen {$idMensaje} del cliente en este chat.");
        }

        return $ruta;
    }

    /** A free QR for the exact total; if there is none, an open-amount QR (amount 0). */
    public function buscarQr(Venta $venta): ?QrCobro
    {
        $exacto = QrCobro::where('monto', round((float) $venta->monto_total, 2))
            ->where('estado', 'disponible')
            ->orderByDesc('reutilizable') // keep one-time QRs for when there is no reusable one
            ->orderBy('id')
            ->first();

        return $exacto ?? QrCobro::where('monto', 0)->where('estado', 'disponible')->orderByDesc('reutilizable')->orderBy('id')->first();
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

        $monto = config('chatbot.moneda').' '.number_format((float) $venta->monto_total, 2);
        $pie = $this->esMontoLibre($qr)
            ? "Pedido #{$venta->id}: {$monto}. Al pagar con este QR escribe el monto: {$monto}. Luego envíanos la captura del comprobante por aquí."
            : "Pedido #{$venta->id}: {$monto}. Cuando pagues, envíanos la captura del comprobante por aquí.";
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
            $this->mensajeria->enviarTexto($contacto, $this->mensajePagoConfirmado($venta, $plantilla), 'humano', $idAdmin);
        }
    }

    /**
     * {pedido} is the order number; {entrega} is the pickup point and name when the customer already
     * gave them, or the question for them when not; {nombre} and {punto} are those two alone.
     */
    public function mensajePagoConfirmado(Venta $venta, string $plantilla): string
    {
        $entrega = filled($venta->nombre_entrega) && filled($venta->punto_entrega)
            ? "Entrega: {$venta->punto_entrega}, a nombre de {$venta->nombre_entrega}. Te escribiremos por aquí cuando esté listo."
            : '¿En qué punto te gustaría recogerlo? Escríbenos también tu nombre y apellido para la entrega.';

        return trim(strtr($plantilla, [
            '{pedido}' => (string) $venta->id,
            '{entrega}' => $entrega,
            '{nombre}' => (string) ($venta->nombre_entrega ?: $venta->contactoWhatsapp?->nombre_visible),
            '{punto}' => (string) $venta->punto_entrega,
        ]));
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

    /**
     * An image that arrives after the QR is most likely the receipt, so it is saved as such
     * even when nobody (bot or person) answers the chat. The bot can correct it later.
     */
    public function adjuntarComprobante(WhatsappContacto $contacto, string $rutaImagen): void
    {
        $venta = $contacto->ventas()->where('estado', 'pendiente')->whereNotNull('id_qr')
            ->where(fn ($q) => $q->whereNull('url_comprobante')->orWhere('url_comprobante', ''))
            ->latest('id')->first();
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
