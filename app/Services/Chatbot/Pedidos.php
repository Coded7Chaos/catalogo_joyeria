<?php

namespace App\Services\Chatbot;

use App\Models\QrCobro;
use App\Models\Variante;
use App\Models\Venta;
use App\Models\WhatsappContacto;
use App\Models\WhatsappMensaje;
use App\Services\Auditoria;
use App\Services\Avisos\Avisos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Orders taken over WhatsApp, paid by bank QR and confirmed by hand from the admin panel.
 *
 * Order states: pendiente (waiting for payment) → pagado (a person checked the payment) or cancelado.
 */
class Pedidos
{
    public function __construct(private Mensajeria $mensajeria) {}

    /**
     * Registers what a customer wants from a TikTok live: each product is a screenshot plus the
     * price said in the live ("mio 20"). While the customer has not sent a receipt, the open order
     * is replaced by the new list; after a receipt, a new order is created.
     *
     * @param  array<int, array{descripcion: string, precio: float|int|string, cantidad?: int, imagen?: int|null}>  $items
     *                                                                                                                      The second value says what to do about the QR:
     *                                                                                                                      'enviar' (send one), 'igual' (nothing changed, the customer has it), 'libre' (the total changed, but
     *                                                                                                                      the customer's open-amount QR works for any amount) or 'del_chat' (the team already sent a QR in the chat).
     * @return array{0: Venta, 1: string}
     */
    public function registrarDelLive(WhatsappContacto $contacto, array $items): array
    {
        $lineas = $this->lineas($contacto, $items);

        return DB::transaction(function () use ($contacto, $lineas) {
            $this->soltarCapturas($contacto, $lineas);

            $venta = $this->pedidoAbierto($contacto);
            $antes = $venta ? round((float) $venta->monto_total, 2) : null;
            $datos = $this->datosDeLineas($contacto, $lineas);

            if ($venta) {
                $venta->update($datos);
            } else {
                $venta = Venta::create($datos + $this->entregaPendiente($contacto) + $this->nuevoPedido($contacto));
            }
            $contacto->update(['pedido_por_revisar' => null]);

            $qr = match (true) {
                ! $venta->id_qr && $this->usarQrDelChat($venta) => 'del_chat',
                ! $venta->id_qr && $this->usarQrLibreQueYaTiene($venta) => 'libre',
                ! $venta->id_qr => 'enviar',
                $antes === $datos['monto_total'] => 'igual',
                $this->esMontoLibre($venta->qr) => 'libre',
                default => 'enviar',
            };

            return [$venta->fresh(['qr']), $qr];
        });
    }

    /**
     * The latest payment QR sent in this chat (by the bot or by a person) that no order uses yet, from the
     * last 3 days: the team sometimes sends it by hand before there is an order.
     *
     * @return array{0: WhatsappMensaje, 1: QrCobro}|null
     */
    public function qrSueltoDelChat(WhatsappContacto $contacto): ?array
    {
        $qrs = QrCobro::all();
        $ultimo = $contacto->mensajes()->where('direccion', 'saliente')->where('tipo', 'imagen')->where('estado', '!=', 'fallido')
            ->where('created_at', '>=', now()->subDays(3))->latest('id')->limit(40)->get()
            ->first(fn (WhatsappMensaje $m) => self::qrDelMensaje($m, $qrs) !== null);
        if (! $ultimo) {
            return null;
        }

        $idVenta = $ultimo->datos['venta'] ?? (preg_match('/Pedido #(\d+)/', (string) $ultimo->texto, $m) ? (int) $m[1] : null);
        if ($idVenta && Venta::whereKey($idVenta)->where('estado', '!=', 'cancelado')->exists()) {
            return null;
        }

        return [$ultimo, self::qrDelMensaje($ultimo, $qrs)];
    }

    /** The QR in a message the store sent: the QR image itself, or one the team uploaded that is the same file. */
    public static function qrDelMensaje(WhatsappMensaje $mensaje, $qrs = null): ?QrCobro
    {
        if ($mensaje->direccion !== 'saliente' || $mensaje->tipo !== 'imagen') {
            return null;
        }
        $qrs ??= QrCobro::all();

        return isset($mensaje->datos['qr'])
            ? $qrs->firstWhere('id', (int) $mensaje->datos['qr'])
            : $qrs->firstWhere('url_imagen', $mensaje->url_media);
    }

    /**
     * An order without QR takes the QR the team already sent in the chat, if it fits (open amount, or that
     * exact amount), so it is not sent again. A receipt the customer sent after that QR goes into the order.
     * Returns the message of that QR, or null if there was none to use.
     */
    public function usarQrDelChat(Venta $venta): ?WhatsappMensaje
    {
        $contacto = $venta->contactoWhatsapp;
        if (! $contacto || $venta->estado !== 'pendiente' || $venta->id_qr || ! ($suelto = $this->qrSueltoDelChat($contacto))) {
            return null;
        }
        [$mensaje, $qr] = $suelto;
        $sirve = $this->esMontoLibre($qr) || round((float) $qr->monto, 2) === $venta->saldo;
        $libre = $qr->reutilizable || $qr->estado === 'disponible' || (int) $qr->id_venta === $venta->id;
        if (! $sirve || ! $libre) {
            return null;
        }

        DB::transaction(function () use ($venta, $qr, $mensaje) {
            $venta->update(['id_qr' => $qr->id]);
            if (! $qr->reutilizable) {
                $qr->update(['estado' => 'asignado', 'id_venta' => $venta->id]);
            }
            $mensaje->update(['datos' => [...($mensaje->datos ?? []), 'qr' => $qr->id, 'venta' => $venta->id]]);
        });

        if (blank($venta->url_comprobante)) {
            $usadas = $contacto->ventas()->get(['items_live', 'url_comprobante', 'pagos'])
                ->flatMap(fn (Venta $v) => [...array_column($v->items_live ?? [], 'imagen'), $v->url_comprobante, ...array_column($v->pagos ?? [], 'comprobante')])
                ->filter()->all();
            $comprobante = $contacto->mensajes()->where('direccion', 'entrante')->where('tipo', 'imagen')->where('id', '>', $mensaje->id)
                ->whereNotNull('url_media')->orderBy('id')->get()
                ->first(fn (WhatsappMensaje $m) => ! self::pareceDelLive($m->texto) && ! in_array($m->url_media, $usadas, true));
            if ($comprobante) {
                $venta->update(['url_comprobante' => $comprobante->url_media]);
                app(Avisos::class)->comprobante($venta);
            }
        }

        return $mensaje;
    }

    /**
     * An order the team creates by hand from the chat: the bot did not take it (the chat is attended by
     * a person, the price was missing...). It is always a new order, apart from any other.
     *
     * @param  array<int, array{descripcion: string, precio: float|int|string, cantidad?: int, imagen?: int|null}>  $items
     */
    public function crearPedido(WhatsappContacto $contacto, array $items, ?string $nombre = null, ?string $punto = null): Venta
    {
        $lineas = $this->lineas($contacto, $items);

        return DB::transaction(function () use ($contacto, $lineas, $nombre, $punto) {
            $this->soltarCapturas($contacto, $lineas);
            $entrega = array_filter($this->entrega($nombre, $punto));
            $venta = Venta::create($this->datosDeLineas($contacto, $lineas) + $entrega + $this->entregaPendiente($contacto) + $this->nuevoPedido($contacto));
            $contacto->update(['pedido_por_revisar' => null]);

            return $venta;
        });
    }

    /**
     * The team fixes an order: its products (only while it waits for payment) and who picks it up where.
     * $items null keeps the products. Returns whether the total changed, so the customer needs a new QR.
     */
    public function editarPedido(Venta $venta, ?array $items, ?string $nombre, ?string $punto): bool
    {
        if ($venta->estado === 'cancelado') {
            throw new InvalidArgumentException('Un pedido cancelado no se puede editar.');
        }

        $cambios = $this->entrega($nombre, $punto);
        $lineas = null;
        if ($items !== null) {
            $contacto = $venta->contactoWhatsapp;
            if ($venta->estado !== 'pendiente' || ! $contacto) {
                throw new InvalidArgumentException('Solo se pueden cambiar los productos de un pedido de WhatsApp que está por cobrar.');
            }
            $lineas = $this->lineas($contacto, $items);
            $cambios += $this->datosDeLineas($contacto, $lineas);

            $pagado = round((float) $venta->monto_pagado, 2);
            if ($pagado > 0 && $cambios['monto_total'] <= $pagado) {
                throw new InvalidArgumentException('El total no puede quedar en '.$this->dinero($cambios['monto_total'])
                    .': ya pagó '.$this->dinero($pagado).'. Si con eso está todo pagado, usa «Dar por pagado así».');
            }
        }
        $cambioTotal = isset($cambios['monto_total']) && $cambios['monto_total'] !== round((float) $venta->monto_total, 2);

        DB::transaction(function () use ($venta, $cambios, $cambioTotal, $lineas) {
            if ($lineas !== null) {
                $this->soltarCapturas($venta->contactoWhatsapp, $lineas);
            }
            // A QR for the old amount no longer fits: it goes back to the free ones (an open-amount QR still works).
            if ($cambioTotal && $venta->qr && ! $this->esMontoLibre($venta->qr)) {
                $this->liberarQr($venta);
                $cambios['id_qr'] = null;
            }
            $venta->update($cambios);
        });

        return $cambioTotal;
    }

    /**
     * Changes one product of the order, right on its card: the photo and the name always; the quantity
     * and the price only while the order waits for payment, so what was paid always matches the total.
     *
     * @param  array{descripcion?: string, cantidad?: int, precio?: float|string, foto?: ?string, quitar_foto?: bool}  $datos
     * @return array{antes: array, despues: array, cambio_total: bool}
     */
    public function editarProducto(Venta $venta, int $indice, array $datos): array
    {
        if ($venta->estado === 'cancelado') {
            throw new InvalidArgumentException('Un pedido cancelado no se puede editar.');
        }
        $items = array_values($venta->items_live ?? []);
        if (! isset($items[$indice])) {
            throw new InvalidArgumentException('Ese producto ya no está en el pedido. Recarga la página.');
        }

        $antes = $items[$indice] + ['descripcion' => '', 'cantidad' => 1, 'precio' => 0, 'imagen' => null];
        $despues = $antes;

        if (array_key_exists('descripcion', $datos)) {
            $descripcion = trim(preg_replace('/\s+/', ' ', (string) $datos['descripcion']));
            if ($descripcion === '') {
                throw new InvalidArgumentException('Escribe el nombre del producto.');
            }
            $despues['descripcion'] = mb_substr($descripcion, 0, 120);
        }

        if (! empty($datos['quitar_foto'])) {
            $despues['imagen'] = null;
        } elseif (filled($datos['foto'] ?? null)) {
            $despues['imagen'] = self::fotoSubida((string) $datos['foto']);
        }

        $cantidad = array_key_exists('cantidad', $datos) ? (int) $datos['cantidad'] : (int) $antes['cantidad'];
        $precio = array_key_exists('precio', $datos) ? round((float) str_replace(',', '.', (string) $datos['precio']), 2) : round((float) $antes['precio'], 2);
        if ($cantidad !== (int) $antes['cantidad'] || $precio !== round((float) $antes['precio'], 2)) {
            if ($venta->estado !== 'pendiente') {
                throw new InvalidArgumentException('La cantidad y el precio solo se pueden cambiar mientras el pedido está por cobrar: este ya está pagado.');
            }
            if ($precio <= 0) {
                throw new InvalidArgumentException('El precio tiene que ser mayor a 0.');
            }
            if ($cantidad < 1 || $cantidad > config('chatbot.live.cantidad_maxima')) {
                throw new InvalidArgumentException('La cantidad va de 1 a '.config('chatbot.live.cantidad_maxima').'.');
            }
        }
        $despues['cantidad'] = $cantidad;
        $despues['precio'] = $precio;

        $items[$indice] = $despues;
        $cambios = $this->datosDeLineas($venta->contactoWhatsapp, $items);
        $cambioTotal = $cambios['monto_total'] !== round((float) $venta->monto_total, 2);

        $pagado = round((float) $venta->monto_pagado, 2);
        if ($cambioTotal && $pagado > 0 && $cambios['monto_total'] <= $pagado) {
            throw new InvalidArgumentException('El total no puede quedar en '.$this->dinero($cambios['monto_total'])
                .': ya pagó '.$this->dinero($pagado).'. Si con eso está todo pagado, usa «Dar por pagado así».');
        }

        DB::transaction(function () use ($venta, $cambios, $cambioTotal) {
            // A QR for the old amount no longer fits: it goes back to the free ones (an open-amount QR still works).
            if ($cambioTotal && $venta->qr && ! $this->esMontoLibre($venta->qr)) {
                $this->liberarQr($venta);
                $cambios['id_qr'] = null;
            }
            $venta->update($cambios);
        });

        return ['antes' => $antes, 'despues' => $despues, 'cambio_total' => $cambioTotal];
    }

    /** The order's products in one line, for the audit log: "2 × Brillo (Bs 10.00), 1 × Aretes (Bs 25.00)". */
    public static function resumenProductos(?array $items): string
    {
        return collect($items ?? [])->map(fn ($i) => ($i['cantidad'] ?? 1).' × '.($i['descripcion'] ?? 'Producto')
            .' ('.config('chatbot.moneda').' '.number_format((float) ($i['precio'] ?? 0), 2).')')->implode(', ');
    }

    /** @return array<int, array{descripcion: string, cantidad: int, precio: float, imagen: ?string}> */
    private function lineas(WhatsappContacto $contacto, array $items): array
    {
        if ($items === []) {
            throw new InvalidArgumentException('El pedido no tiene productos.');
        }

        return array_map(fn ($item) => $this->lineaDelLive($contacto, (array) $item), array_values($items));
    }

    private function datosDeLineas(?WhatsappContacto $contacto, array $lineas): array
    {
        return [
            'items_live' => $lineas,
            'monto_total' => round(collect($lineas)->sum(fn ($l) => $l['precio'] * $l['cantidad']), 2),
            'observaciones' => collect($lineas)->map(fn ($l) => "{$l['cantidad']} × {$l['descripcion']} (".number_format($l['precio'], 2).')')
                ->when($contacto, fn ($c) => $c->push('WhatsApp: +'.$contacto->wa_id))->implode("\n"),
        ];
    }

    private function nuevoPedido(WhatsappContacto $contacto): array
    {
        return [
            'id_cliente' => $contacto->id_cliente,
            'descuento_global' => 0,
            'url_comprobante' => '',
            'estado' => 'pendiente',
            'origen' => 'whatsapp',
            'id_contacto_whatsapp' => $contacto->id,
        ];
    }

    /** The name and pickup point the customer gave when there was no order yet; they are used once. */
    private function entregaPendiente(WhatsappContacto $contacto): array
    {
        $pendiente = $contacto->entrega_pendiente;
        if (! $pendiente) {
            return [];
        }
        $contacto->update(['entrega_pendiente' => null]);

        return array_filter([
            'nombre_entrega' => $pendiente['nombre'] ?? null,
            'punto_entrega' => $pendiente['punto'] ?? null,
        ]);
    }

    private function entrega(?string $nombre, ?string $punto): array
    {
        $nombre = trim(preg_replace('/\s+/', ' ', (string) $nombre));
        $punto = trim((string) $punto);

        return [
            'nombre_entrega' => $nombre === '' ? null : mb_substr($nombre, 0, 150),
            'punto_entrega' => $punto === '' ? null : mb_substr($punto, 0, 255),
        ];
    }

    /** A product screenshot sent after the QR may have been saved as the receipt by mistake. */
    private function soltarCapturas(WhatsappContacto $contacto, array $lineas): void
    {
        $imagenes = array_values(array_filter(array_column($lineas, 'imagen')));
        if ($imagenes !== []) {
            $contacto->ventas()->where('estado', 'pendiente')->whereIn('url_comprobante', $imagenes)->update(['url_comprobante' => '']);
        }
    }

    /** The pending order the customer has not paid yet (no receipt, nothing paid), if any. */
    public function pedidoAbierto(WhatsappContacto $contacto): ?Venta
    {
        return $contacto->ventas()->where('estado', 'pendiente')->where('monto_pagado', 0)
            ->where(fn ($q) => $q->whereNull('url_comprobante')->orWhere('url_comprobante', ''))
            ->latest('id')->first();
    }

    /**
     * Sends the payment QR for the order total. Returns how it went:
     * 'exacto' (a QR for that amount), 'libre' (an open-amount QR, the amount goes in the caption),
     * 'sin_qr' (no QR uploaded, the team sends one) or 'fallido' (WhatsApp did not take it).
     */
    public function enviarQrDelPedido(Venta $venta, string $autor = 'bot', ?int $idAdmin = null): string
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

        if (! $this->enviarQr($venta, $qr, $autor, $idAdmin)) {
            return 'fallido';
        }

        return $this->esMontoLibre($qr) ? 'libre' : 'exacto';
    }

    /**
     * Name and pickup point for the customer's latest order that is not cancelled. With no order yet
     * (the team sent the QR by hand, say), they are kept and go into the next order; returns null then.
     */
    public function guardarEntrega(WhatsappContacto $contacto, string $nombre, string $punto, ?string $nota = null): ?Venta
    {
        $nombre = trim(preg_replace('/\s+/', ' ', $nombre));
        $punto = trim($punto);
        if ($nombre === '' || $punto === '') {
            throw new InvalidArgumentException('Faltan el nombre y apellido o el punto de entrega.');
        }

        $venta = $contacto->ventas()->whereIn('estado', ['pendiente', 'pagado'])->latest('id')->first();
        if (! $venta) {
            $contacto->update(['entrega_pendiente' => ['nombre' => mb_substr($nombre, 0, 150), 'punto' => mb_substr($punto, 0, 255), 'nota' => $nota ? mb_substr($nota, 0, 300) : null]]
                + (blank($contacto->nombre) ? ['nombre' => mb_substr($nombre, 0, 120)] : []));

            return null;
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
            'imagen' => match (true) {
                filled($item['foto'] ?? null) => self::fotoSubida((string) $item['foto']),
                ! empty($item['imagen']) => $this->imagenDelChat($contacto, (int) $item['imagen']),
                default => null,
            },
        ];
    }

    /** Folder of the public disk for the product photos the team uploads to an order. */
    public const CARPETA_FOTOS = 'pedidos';

    /** A photo the team uploaded for an order (see fotoDePedido); only paths in that folder are accepted. */
    public static function fotoSubida(string $ruta): string
    {
        if (! preg_match('#^'.self::CARPETA_FOTOS.'/[A-Za-z0-9]{40}\.(webp|jpe?g|png)$#', $ruta) || ! Storage::disk('public')->exists($ruta)) {
            throw new InvalidArgumentException('No se encontró la foto subida. Súbela de nuevo.');
        }

        return $ruta;
    }

    /** Path of an image sent in this chat, by message id: by the customer or by the team (not a payment QR). */
    private function imagenDelChat(WhatsappContacto $contacto, int $idMensaje): string
    {
        $mensaje = $contacto->mensajes()->whereKey($idMensaje)->whereIn('direccion', ['entrante', 'saliente'])->where('tipo', 'imagen')->first();
        if (! $mensaje || blank($mensaje->url_media) || ($mensaje->direccion === 'saliente' && self::qrDelMensaje($mensaje))) {
            throw new InvalidArgumentException("No hay una imagen {$idMensaje} de un producto en este chat.");
        }

        return $mensaje->url_media;
    }

    /** A free QR for the exact amount owed; if there is none, an open-amount QR (amount 0). */
    public function buscarQr(Venta $venta): ?QrCobro
    {
        $exacto = QrCobro::where('monto', $venta->saldo)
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
        $this->asignarQr($venta, $qr);

        return $this->enviarImagenDelQr($venta->refresh(), $qr, null, $autor, $idAdmin);
    }

    /** Links a QR to the order, without sending it yet. */
    public function asignarQr(Venta $venta, QrCobro $qr): void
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
    }

    /**
     * Sends the order's QR image. $pie is the text under the image: the bot's own reply, so QR and
     * message go as one; without it, a warm default text with the total. False if it could not go.
     */
    public function enviarImagenDelQr(Venta $venta, QrCobro $qr, ?string $pie = null, string $autor = 'bot', ?int $idAdmin = null): bool
    {
        $contacto = $venta->contactoWhatsapp;
        if (! $contacto || ! $contacto->ventana_abierta) {
            return false;
        }

        $mensaje = $this->mensajeria->enviarImagen($contacto, $qr->url_imagen, filled($pie) ? $pie : $this->pieDelQr($venta), $autor, $idAdmin);
        $mensaje->update(['datos' => ['qr' => $qr->id, 'venta' => $venta->id]]);

        return $mensaje->estado !== 'fallido';
    }

    /** The default text under a QR image: warm, with the order and what to pay. */
    public function pieDelQr(Venta $venta): string
    {
        $monto = $this->dinero($venta->saldo);

        return (float) $venta->monto_pagado > 0
            ? "Caserita, para completar tu pedido #{$venta->id} falta {$monto} (ya recibimos ".$this->dinero($venta->monto_pagado).'). '
                .'Paga ese monto con este QR, por favor, y después mándanos la captura del comprobante para que lo revisemos. ¡Gracias!'
            : "Caserita, tu pedido #{$venta->id} es de {$monto}. Paga con este QR, por favor, y después mándanos la captura del comprobante "
                .'para que lo revisemos y preparemos tu pedido. ¡Gracias!';
    }

    /**
     * A new order of a customer who got the open-amount QR in this chat in the last 12 hours (for an earlier order)
     * uses that same QR: it works for any amount, so it is not sent again. Only when there is no QR for
     * the exact amount, which would be the one sent.
     */
    public function usarQrLibreQueYaTiene(Venta $venta): bool
    {
        $contacto = $venta->contactoWhatsapp;
        $elegido = $contacto ? $this->buscarQr($venta) : null;
        if (! $elegido || ! $this->esMontoLibre($elegido)) {
            return false;
        }

        $yaLoTiene = $contacto->mensajes()->where('direccion', 'saliente')->where('tipo', 'imagen')->where('estado', '!=', 'fallido')
            ->where('created_at', '>=', now()->subHours(12))->latest('id')->limit(40)->get()
            ->contains(fn (WhatsappMensaje $m) => self::qrDelMensaje($m)?->is($elegido));
        if (! $yaLoTiene) {
            return false;
        }
        $this->asignarQr($venta, $elegido);

        return true;
    }

    /**
     * The order's total changed but the customer already has its open-amount QR: a new image is not
     * needed, only the new amount to type when paying.
     */
    public function avisarNuevoTotal(Venta $venta, string $autor = 'bot', ?int $idAdmin = null): bool
    {
        $contacto = $venta->contactoWhatsapp;
        if (! $contacto || ! $contacto->ventana_abierta) {
            return false;
        }
        $monto = $this->dinero($venta->saldo);
        $mensaje = $this->mensajeria->enviarTexto($contacto, "Caserita, tu pedido #{$venta->id} ahora es de {$monto}. Puedes pagarlo con el mismo QR que te enviamos, por favor, "
            .'y después mándanos la captura del comprobante para que lo revisemos y preparemos tu pedido. ¡Gracias!', $autor, $idAdmin);

        return $mensaje->estado !== 'fallido';
    }

    /**
     * Part of the money arrived (say 25 of 30). It is recorded with its receipt and the order stays
     * pending for the rest; the receipt slot is freed so the next receipt is saved too.
     */
    public function registrarPagoParcial(Venta $venta, float $monto, int $idAdmin): void
    {
        if ($venta->estado !== 'pendiente') {
            throw new InvalidArgumentException('Este pedido ya no está pendiente.');
        }
        $monto = round($monto, 2);
        if ($monto <= 0) {
            throw new InvalidArgumentException('Escribe cuánto llegó.');
        }
        if ($monto >= $venta->saldo) {
            throw new InvalidArgumentException('Con '.$this->dinero($monto).' ya se paga todo lo que falta ('.$this->dinero($venta->saldo).'). Usa «Pago verificado».');
        }

        DB::transaction(function () use ($venta, $monto, $idAdmin) {
            // A one-time QR was already paid with, even if not in full: it can't go to another order.
            if ($venta->qr && ! $venta->qr->reutilizable) {
                $venta->qr->update(['estado' => 'usado']);
            }
            $venta->update([
                'pagos' => [...($venta->pagos ?? []), $this->pago($venta, $monto, $idAdmin)],
                'monto_pagado' => round((float) $venta->monto_pagado + $monto, 2),
                'url_comprobante' => '',
            ]);
        });
    }

    /**
     * Asks the customer by WhatsApp for what is still owed, with a QR for that amount if there is one.
     * Returns 'exacto', 'libre', 'sin_qr' (the message went without a QR) or 'cerrada' (24 hours passed).
     */
    public function pedirSaldo(Venta $venta): string
    {
        if ($venta->estado !== 'pendiente' || $venta->saldo <= 0) {
            throw new InvalidArgumentException('Este pedido no tiene nada por cobrar.');
        }
        $contacto = $venta->contactoWhatsapp;
        if (! $contacto || ! $contacto->ventana_abierta) {
            return 'cerrada';
        }

        $qr = $this->buscarQr($venta);
        if ($qr) {
            return $this->enviarQr($venta, $qr) ? ($this->esMontoLibre($qr) ? 'libre' : 'exacto') : 'cerrada';
        }

        $this->mensajeria->enviarTexto($contacto, "¡Gracias! Recibimos {$this->dinero($venta->monto_pagado)} de tu pedido #{$venta->id}. "
            ."Falta {$this->dinero($venta->saldo)} para completarlo: en un momento te enviamos el QR para pagar el resto.", 'bot');

        return 'sin_qr';
    }

    /**
     * A person checked the bank and confirms the payment. With $aceptarComoEsta the order counts as
     * paid with what already arrived, and the rest is forgiven.
     */
    /**
     * Returns how the customer was told: 'bot' (the bot wrote it reading the chat), 'nada' (the chat already
     * said it), 'plantilla' (the fixed message went), 'cerrada' (24 hours passed) or 'no' (not asked to).
     */
    public function verificarPago(Venta $venta, int $idAdmin, bool $aceptarComoEsta = false, bool $avisar = true): string
    {
        if ($venta->estado !== 'pendiente') {
            throw new InvalidArgumentException('Este pedido ya no está pendiente.');
        }
        if ($aceptarComoEsta && (float) $venta->monto_pagado <= 0) {
            throw new InvalidArgumentException('Este pedido no tiene ningún pago registrado.');
        }

        DB::transaction(function () use ($venta, $idAdmin, $aceptarComoEsta) {
            if (! $aceptarComoEsta) {
                $venta->update([
                    'pagos' => [...($venta->pagos ?? []), $this->pago($venta, $venta->saldo, $idAdmin)],
                    'monto_pagado' => $venta->monto_total,
                ]);
            }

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

        if (! $avisar || ! $venta->contactoWhatsapp) {
            return 'no';
        }

        return app(AsistenteVentas::class)->avisarPagoVerificado($venta->fresh(['contactoWhatsapp']));
    }

    /**
     * {pedido} is the order number; {entrega} is the pickup point and name when the customer already
     * gave them, or the question for them (with the pickup points) when not; {nombre} and {punto} are those
     * two alone; {puntos} is the store's list of pickup points.
     */
    public function mensajePagoConfirmado(Venta $venta, string $plantilla): string
    {
        $puntos = trim(Ajustes::get('chatbot_recojo'));
        $conPuntos = $puntos !== '' && ! str_contains($plantilla, '{puntos}');
        $entrega = filled($venta->nombre_entrega) && filled($venta->punto_entrega)
            ? "Entrega: {$venta->punto_entrega}, a nombre de {$venta->nombre_entrega}. Te escribiremos por aquí cuando esté listo."
            : '¿En qué punto te gustaría recogerlo?'.($conPuntos ? " Estos son nuestros puntos de entrega:\n{$puntos}\n\n" : ' ')
                .'Escríbenos también tu nombre y apellido para la entrega.';

        return trim(strtr($plantilla, [
            '{pedido}' => (string) $venta->id,
            '{entrega}' => $entrega,
            '{puntos}' => $puntos,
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
        if ($venta) {
            $venta->update(['url_comprobante' => $rutaImagen]);
            Auditoria::delBot('pedido.comprobante', 'pedido', $venta, "Guardó el comprobante que mandó {$contacto->nombre_visible} para el pedido #{$venta->id}.");
            app(Avisos::class)->comprobante($venta);
        }
    }

    private function pago(Venta $venta, float $monto, int $idAdmin): array
    {
        return [
            'monto' => round($monto, 2),
            'fecha' => now()->toIso8601String(),
            'por' => $idAdmin,
            'comprobante' => filled($venta->url_comprobante) ? $venta->url_comprobante : null,
        ];
    }

    private function dinero(float|string|null $monto): string
    {
        return config('chatbot.moneda').' '.number_format((float) $monto, 2);
    }

    private function liberarQr(Venta $venta): void
    {
        $qr = $venta->qr;
        if ($qr && ! $qr->reutilizable && $qr->estado === 'asignado') {
            $qr->update(['estado' => 'disponible', 'id_venta' => null]);
        }
    }
}
