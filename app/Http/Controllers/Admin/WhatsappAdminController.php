<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ResponderWhatsapp;
use App\Models\Ajuste;
use App\Models\QrCobro;
use App\Models\Venta;
use App\Models\WhatsappContacto;
use App\Services\Chatbot\Ajustes;
use App\Services\Chatbot\ClienteConRespaldo;
use App\Services\Chatbot\ModeloLocal;
use App\Services\Chatbot\Control;
use App\Services\Chatbot\Mensajeria;
use App\Services\Chatbot\Pedidos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Admin panel > WhatsApp: the chat inbox, contacts, WhatsApp orders, payment QRs and the assistant's store information.
 */
class WhatsappAdminController extends Controller
{
    public function __construct(private Mensajeria $mensajeria, private Pedidos $pedidos, private Control $control)
    {
    }

    // ── Chats ────────────────────────────────────────────────────────────

    public function chats(Request $request)
    {
        $seleccionado = null;
        if ($request->filled('c')) {
            $seleccionado = WhatsappContacto::find($request->integer('c'));
            $seleccionado?->update(['no_leidos' => 0]);
        }

        return Inertia::render('Admin/Whatsapp/Chats', [
            'contactos' => $this->listaChats($request->string('q')->toString()),
            'seleccionado' => $seleccionado ? $this->detalleChat($seleccionado) : null,
            'filtro' => $request->string('q')->toString(),
            'configuracion' => $this->estadoConfiguracion(),
        ]);
    }

    /** Polled by the open chat every few seconds. */
    public function mensajes(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $contacto->update(['no_leidos' => 0]);

        return response()->json($this->detalleChat($contacto, $request->integer('despues')));
    }

    /** Polled by the chat list. */
    public function estado(Request $request)
    {
        return response()->json(['contactos' => $this->listaChats($request->string('q')->toString())]);
    }

    public function enviar(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $datos = $request->validate([
            'texto' => 'nullable|string|max:4000|required_without:imagen',
            'imagen' => 'nullable|image|mimes:jpg,jpeg,png|max:5120',
        ]);

        if (! $contacto->ventana_abierta) {
            return back()->withErrors(['texto' => 'Pasaron más de 24 horas desde el último mensaje del cliente. WhatsApp no deja escribirle hasta que vuelva a escribir.']);
        }

        // A person replying takes the chat over, so the assistant doesn't answer on top of them.
        $contacto->update(['modo' => 'humano', 'motivo_humano' => $contacto->motivo_humano ?: 'Atendido por '.$request->user()->nombre]);

        $mensaje = isset($datos['imagen'])
            ? $this->mensajeria->enviarImagen($contacto, $datos['imagen']->store('whatsapp/enviados', 'public'), $datos['texto'] ?? null, 'humano', $request->user()->id)
            : $this->mensajeria->enviarTexto($contacto, $datos['texto'], 'humano', $request->user()->id);

        if ($mensaje->estado === 'fallido') {
            return back()->withErrors(['texto' => 'WhatsApp no aceptó el mensaje: '.$mensaje->error]);
        }

        return back();
    }

    public function modo(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $datos = $request->validate(['modo' => 'required|in:bot,humano']);

        $contacto->update([
            'modo' => $datos['modo'],
            'motivo_humano' => $datos['modo'] === 'humano' ? 'Tomado por '.$request->user()->nombre : null,
            // Handing the chat to the bot is also approving it.
            ...($datos['modo'] === 'bot' ? ['aprobacion' => 'aprobado'] : []),
        ]);

        return back()->with('status', $datos['modo'] === 'bot' ? 'El asistente vuelve a responder este chat.' : 'Tomaste el control de este chat.');
    }

    /** Approve a new chat (and let the bot answer it now), ignore it as spam, or put it back to pending. */
    public function aprobacion(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $datos = $request->validate(['aprobacion' => 'required|in:aprobado,bloqueado,pendiente']);

        $contacto->update(['aprobacion' => $datos['aprobacion']] + ($datos['aprobacion'] === 'aprobado' ? ['modo' => 'bot', 'motivo_humano' => null] : []));

        if ($datos['aprobacion'] === 'aprobado') {
            return $this->responderAhora($contacto, 'Chat aprobado.');
        }

        return back()->with('status', $datos['aprobacion'] === 'bloqueado'
            ? 'Chat ignorado: el bot no le responderá. Los mensajes se siguen guardando.'
            : 'El chat volvió a quedar pendiente de aprobación.');
    }

    /** "Responder con el bot": Claude answers the last message now, even outside opening hours. */
    public function responder(int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $contacto->update(['modo' => 'bot', 'motivo_humano' => null, 'aprobacion' => 'aprobado']);

        return $this->responderAhora($contacto, '');
    }

    /** Quick switch for the bot's replies, from the chat page. */
    public function encendido(Request $request)
    {
        $datos = $request->validate(['activo' => 'required|boolean']);
        Ajuste::guardar(['chatbot_respuestas_activas' => $datos['activo'] ? '1' : '0']);

        return back()->with('status', $datos['activo'] ? 'Respuestas del bot encendidas.' : 'Respuestas del bot apagadas: los mensajes se guardan y nadie responde solo.');
    }

    /** Quick switch between Claude and the store's local model, from the chat page. */
    public function proveedor(Request $request)
    {
        $datos = $request->validate(['proveedor' => 'required|in:claude,local']);
        Ajuste::guardar(['chatbot_proveedor' => $datos['proveedor']]);

        return back()->with('status', $datos['proveedor'] === 'local'
            ? 'Ahora responde el modelo local ('.app(ModeloLocal::class)->modelo().').'
            : 'Ahora responde Claude.');
    }

    /** Checks from the panel that the local model answers through the tunnel. */
    public function probarModeloLocal(ModeloLocal $local)
    {
        $prueba = $local->probar();

        return $prueba['ok'] ? back()->with('status', $prueba['mensaje']) : back()->withErrors(['modelo_local' => $prueba['mensaje']]);
    }

    private function responderAhora(WhatsappContacto $contacto, string $prefijo)
    {
        $motivo = $this->control->motivoParaNoResponder($contacto->fresh(), true);
        $ultimo = $contacto->mensajes()->latest('id')->first();

        if ($motivo !== null) {
            return back()->with('status', trim($prefijo.' El bot no responderá ahora: '.$motivo));
        }
        if (! $ultimo || $ultimo->direccion !== 'entrante') {
            return back()->with('status', trim($prefijo.' El bot responderá cuando el cliente vuelva a escribir.'));
        }
        if (! $contacto->ventana_abierta) {
            return back()->with('status', trim($prefijo.' Pasaron más de 24 horas: el bot responderá cuando el cliente vuelva a escribir.'));
        }

        ResponderWhatsapp::dispatch($contacto->id, true)->afterResponse();

        return back()->with('status', trim($prefijo.' El bot está respondiendo; su mensaje aparece en unos segundos.'));
    }

    // ── Contactos ────────────────────────────────────────────────────────

    public function contactos(Request $request)
    {
        $q = $request->string('q')->toString();

        return Inertia::render('Admin/Whatsapp/Contactos', [
            'contactos' => WhatsappContacto::query()
                ->withCount('ventas')
                ->when($q, fn ($query) => $query->where(fn ($w) => $w->where('nombre', 'like', "%{$q}%")
                    ->orWhere('nombre_perfil', 'like', "%{$q}%")
                    ->orWhere('wa_id', 'like', '%'.preg_replace('/\D/', '', $q).'%')
                    ->orWhere('notas', 'like', "%{$q}%")))
                ->orderByDesc('ultimo_mensaje_at')->orderBy('nombre')
                ->paginate(30)->withQueryString(),
            'filtro' => $q,
        ]);
    }

    public function contactoStore(Request $request)
    {
        $datos = $this->validarContacto($request);
        $datos['wa_id'] = preg_replace('/\D/', '', $request->validate(['wa_id' => 'required|string|max:32'])['wa_id']);

        if (strlen($datos['wa_id']) < 8) {
            return back()->withErrors(['wa_id' => 'Escribe el número con código de país, por ejemplo 591 70000000.']);
        }
        if (WhatsappContacto::where('wa_id', $datos['wa_id'])->exists()) {
            return back()->withErrors(['wa_id' => 'Ese número ya está en tus contactos.']);
        }

        // Numbers saved by hand are known people, so the bot may answer them without approval.
        WhatsappContacto::create($datos + ['aprobacion' => 'aprobado']);

        return back()->with('status', 'Contacto guardado.');
    }

    public function contactoUpdate(Request $request, int $id)
    {
        WhatsappContacto::findOrFail($id)->update($this->validarContacto($request));

        return back()->with('status', 'Contacto actualizado.');
    }

    public function contactoDestroy(int $id)
    {
        WhatsappContacto::findOrFail($id)->delete();

        return redirect()->route('admin.whatsapp.contactos')->with('status', 'Contacto y su chat eliminados.');
    }

    // ── Pedidos ──────────────────────────────────────────────────────────

    public function pedidos(Request $request)
    {
        $estado = $request->string('estado', 'pendiente')->toString();

        return Inertia::render('Admin/Whatsapp/Pedidos', [
            'pedidos' => Venta::query()
                ->where('origen', 'whatsapp')
                ->when($estado === 'por_entregar', fn ($q) => $q->where('estado', 'pagado')->whereNull('entregado_at'))
                ->when(! in_array($estado, ['todos', 'por_entregar'], true), fn ($q) => $q->where('estado', $estado))
                ->with(['detallesVentas.variante.producto', 'qr', 'contactoWhatsapp', 'verificador:id,nombre'])
                ->latest('id')
                ->paginate(20)->withQueryString()
                ->through(fn (Venta $v) => $this->fichaPedido($v)),
            'estado' => $estado,
            'conteo' => Venta::where('origen', 'whatsapp')->where('estado', 'pendiente')->count(),
            'por_entregar' => Venta::where('origen', 'whatsapp')->where('estado', 'pagado')->whereNull('entregado_at')->count(),
        ]);
    }

    public function pedidoVerificar(Request $request, int $id)
    {
        try {
            $this->pedidos->verificarPago(Venta::findOrFail($id), $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['pedido' => $e->getMessage()]);
        }

        return back()->with('status', "Pago del pedido #{$id} verificado. Se descontó el stock y se avisó al cliente.");
    }

    public function pedidoCancelar(int $id)
    {
        try {
            $this->pedidos->cancelar(Venta::findOrFail($id));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['pedido' => $e->getMessage()]);
        }

        return back()->with('status', "Pedido #{$id} cancelado.");
    }

    /** Marks a paid order as delivered, or undoes it. Delivered orders get no more 24-hour notices. */
    public function pedidoEntregado(int $id)
    {
        $venta = Venta::findOrFail($id);
        if ($venta->estado !== 'pagado') {
            return back()->withErrors(['pedido' => 'Solo un pedido pagado se puede marcar como entregado.']);
        }

        $venta->update(['entregado_at' => $venta->entregado_at ? null : now()]);

        return back()->with('status', $venta->entregado_at ? "Pedido #{$id} entregado." : "El pedido #{$id} vuelve a estar por entregar.");
    }

    /** Sends a QR for this order: an existing one, or a new image uploaded for its exact total. */
    public function pedidoQr(Request $request, int $id)
    {
        $venta = Venta::with('contactoWhatsapp')->findOrFail($id);
        if ($venta->estado !== 'pendiente') {
            return back()->withErrors(['pedido' => 'Este pedido ya no está pendiente.']);
        }

        $datos = $request->validate([
            'id_qr' => 'nullable|integer|exists:qr_cobros,id|required_without:imagen',
            'imagen' => 'nullable|image|mimes:jpg,jpeg,png|max:5120',
        ]);

        $qr = isset($datos['imagen'])
            ? QrCobro::create([
                'monto' => $venta->monto_total,
                'url_imagen' => $this->guardarQr($datos['imagen']),
                'descripcion' => 'Pedido #'.$venta->id,
                'reutilizable' => false,
            ])
            : QrCobro::findOrFail($datos['id_qr']);

        if (! $this->pedidos->esMontoLibre($qr) && round((float) $qr->monto, 2) !== round((float) $venta->monto_total, 2)) {
            return back()->withErrors(['pedido' => 'El QR es de '.$qr->monto.' y el pedido de '.$venta->monto_total.'. Usa un QR del mismo monto.']);
        }

        $enviado = $this->pedidos->enviarQr($venta, $qr, 'humano', $request->user()->id);

        return $enviado
            ? back()->with('status', "QR enviado al cliente del pedido #{$venta->id}.")
            : back()->withErrors(['pedido' => 'El QR quedó asignado, pero no se pudo enviar por WhatsApp (pasaron más de 24 horas o WhatsApp lo rechazó). Revisa el chat.']);
    }

    // ── QR de cobro ──────────────────────────────────────────────────────

    public function qrs()
    {
        return Inertia::render('Admin/Whatsapp/Qr', [
            'qrs' => QrCobro::with('venta:id,estado')->orderByRaw("CASE estado WHEN 'disponible' THEN 0 WHEN 'asignado' THEN 1 ELSE 2 END")
                ->orderBy('monto')->get(),
            'moneda' => config('chatbot.moneda'),
        ]);
    }

    public function qrStore(Request $request)
    {
        $libre = $request->boolean('libre');
        $datos = $request->validate([
            'imagen' => 'required|image|mimes:jpg,jpeg,png|max:5120',
            'monto' => $libre ? 'nullable' : 'required|numeric|min:0.01|max:9999999',
            'descripcion' => 'nullable|string|max:255',
            'reutilizable' => 'boolean',
        ], ['imagen.mimes' => 'Sube el QR como JPG o PNG: WhatsApp no envía imágenes WebP.']);

        // An open-amount QR (amount 0): the customer types the amount, so it serves every order.
        QrCobro::create([
            'monto' => $libre ? 0 : round((float) $datos['monto'], 2),
            'url_imagen' => $this->guardarQr($datos['imagen']),
            'descripcion' => $datos['descripcion'] ?? null,
            'reutilizable' => $libre || $request->boolean('reutilizable'),
        ]);

        return back()->with('status', 'QR guardado.');
    }

    public function qrDestroy(int $id)
    {
        $qr = QrCobro::findOrFail($id);
        if ($qr->estado === 'asignado') {
            return back()->withErrors(['qr' => 'Este QR está asignado a un pedido pendiente. Cancela o verifica ese pedido primero.']);
        }

        Venta::where('id_qr', $qr->id)->update(['id_qr' => null]);
        Storage::disk('public')->delete($qr->url_imagen);
        $qr->delete();

        return back()->with('status', 'QR eliminado.');
    }

    // ── Información del asistente ────────────────────────────────────────

    public function ajustes()
    {
        return Inertia::render('Admin/Whatsapp/Ajustes', [
            'ajustes' => Ajustes::todos(),
            'uso' => $this->control->resumenUso(),
            'zona' => config('chatbot.zona_horaria'),
            'webhook' => route('webhooks.whatsapp'),
            'configuracion' => $this->estadoConfiguracion(),
            'moneda' => config('chatbot.moneda'),
        ]);
    }

    public function ajustesUpdate(Request $request)
    {
        $reglas = collect(Ajustes::CLAVES)->mapWithKeys(fn ($v, $clave) => [$clave => 'nullable|string|max:5000'])->all();
        $reglas['chatbot_costo_envio'] = 'nullable|numeric|min:0';
        $reglas['chatbot_envio_gratis_desde'] = 'nullable|numeric|min:0';
        foreach (['chatbot_respuestas_activas', 'chatbot_requiere_aprobacion', 'chatbot_horario_activo'] as $clave) {
            $reglas[$clave] = 'nullable|in:0,1';
        }
        $reglas['chatbot_horario_desde'] = ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];
        $reglas['chatbot_horario_hasta'] = ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];
        $reglas['chatbot_horario_dias'] = ['nullable', 'regex:/^[1-7](,[1-7])*$/'];
        $reglas['chatbot_max_respuestas_chat_dia'] = 'nullable|integer|min:0|max:1000';
        $reglas['chatbot_max_respuestas_dia'] = 'nullable|integer|min:0|max:100000';
        $reglas['chatbot_aprobar_live'] = 'nullable|in:0,1';
        $reglas['chatbot_espera_segundos'] = 'nullable|integer|min:0|max:120';
        $reglas['chatbot_precio_maximo'] = 'nullable|numeric|min:0|max:100000';
        $reglas['chatbot_aviso_ventana'] = 'nullable|in:0,1';
        $reglas['chatbot_proveedor'] = 'nullable|in:claude,local';
        $reglas['chatbot_respaldo'] = 'nullable|in:0,1';
        $reglas['chatbot_local_modelo'] = ['nullable', 'max:100', 'regex:/^[\w.\-:\/]+$/'];

        $datos = $request->validate($reglas);
        Ajuste::guardar(collect($datos)->map(fn ($v) => (string) ($v ?? ''))->all());

        return back()->with('status', 'Información del asistente guardada.');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function listaChats(string $q = ''): array
    {
        return WhatsappContacto::query()
            ->whereNotNull('ultimo_mensaje_at')
            ->when($q, fn ($query) => $query->where(fn ($w) => $w->where('nombre', 'like', "%{$q}%")
                ->orWhere('nombre_perfil', 'like', "%{$q}%")
                ->orWhere('wa_id', 'like', "%{$q}%")))
            ->withCount(['ventas as pedidos_pendientes' => fn ($v) => $v->where('estado', 'pendiente')])
            ->addSelect(['ultimo_texto' => \App\Models\WhatsappMensaje::select('texto')
                ->whereColumn('id_contacto', 'whatsapp_contactos.id')->latest('id')->limit(1)])
            ->orderByRaw("CASE WHEN aprobacion = 'pendiente' AND no_leidos > 0 THEN 0 WHEN modo = 'humano' AND no_leidos > 0 THEN 1 WHEN aprobacion = 'bloqueado' THEN 3 ELSE 2 END")
            ->orderByDesc('ultimo_mensaje_at')
            ->limit(200)
            ->get()
            ->map(fn (WhatsappContacto $c) => [
                'id' => $c->id,
                'nombre' => $c->nombre_visible,
                'wa_id' => $c->wa_id,
                'modo' => $c->modo,
                'aprobacion' => $c->aprobacion,
                'motivo_humano' => $c->motivo_humano,
                'no_leidos' => $c->no_leidos,
                'pedidos_pendientes' => $c->pedidos_pendientes,
                'ultimo_texto' => Str::limit((string) $c->ultimo_texto, 70),
                'ultimo_entrante_at' => $c->ultimo_entrante_at?->toIso8601String(),
                'ultimo_mensaje_at' => $c->ultimo_mensaje_at?->toIso8601String(),
            ])->all();
    }

    private function detalleChat(WhatsappContacto $contacto, int $despues = 0): array
    {
        $mensajes = $contacto->mensajes()
            ->with('admin:id,nombre')
            ->when($despues > 0, fn ($q) => $q->where('id', '>', $despues), fn ($q) => $q->latest('id')->limit(150))
            ->get()->sortBy('id')->values();

        return [
            'contacto' => $contacto->fresh()->only(['id', 'wa_id', 'nombre', 'nombre_perfil', 'notas', 'modo', 'aprobacion', 'motivo_humano', 'nombre_visible', 'ventana_abierta', 'ultimo_entrante_at']),
            // Why the bot would not answer this chat on its own right now (null: it would).
            'pausa_bot' => $this->control->motivoParaNoResponder($contacto->fresh()),
            'mensajes' => $mensajes->map(fn ($m) => [
                'id' => $m->id,
                'direccion' => $m->direccion,
                'autor' => $m->autor,
                'tipo' => $m->tipo,
                'texto' => $m->texto,
                'url' => $m->url_publica,
                'estado' => $m->estado,
                'error' => $m->error,
                'admin' => $m->admin?->nombre,
                'fecha' => $m->created_at?->toIso8601String(),
            ])->all(),
            'pedidos' => $contacto->ventas()->latest('id')->limit(5)->get(['id', 'estado', 'monto_total', 'id_qr', 'created_at']),
        ];
    }

    private function fichaPedido(Venta $v): array
    {
        return [
            'id' => $v->id,
            'estado' => $v->estado,
            'total' => (float) $v->monto_total,
            'observaciones' => $v->observaciones,
            'comprobante' => $v->url_comprobante ? Storage::disk('public')->url($v->url_comprobante) : null,
            'fecha' => $v->created_at?->toIso8601String(),
            'contacto' => $v->contactoWhatsapp ? [
                'id' => $v->contactoWhatsapp->id,
                'nombre' => $v->contactoWhatsapp->nombre_visible,
                'wa_id' => $v->contactoWhatsapp->wa_id,
                'ultimo_entrante_at' => $v->contactoWhatsapp->ultimo_entrante_at?->toIso8601String(),
            ] : null,
            'qr' => $v->qr ? ['id' => $v->qr->id, 'url' => $v->qr->url_publica, 'monto' => (float) $v->qr->monto] : null,
            'qrs_disponibles' => QrCobro::where('estado', 'disponible')->whereIn('monto', [$v->monto_total, 0])->orderByDesc('monto')
                ->get(['id', 'monto', 'descripcion', 'reutilizable']),
            'comprador' => $v->nombre_entrega,
            'punto_entrega' => $v->punto_entrega,
            'items' => collect($v->items_live ?? [])->map(fn ($i) => [
                'descripcion' => $i['descripcion'] ?? '',
                'cantidad' => (int) ($i['cantidad'] ?? 1),
                'precio' => (float) ($i['precio'] ?? 0),
                'imagen' => filled($i['imagen'] ?? null) ? Storage::disk('public')->url($i['imagen']) : null,
            ])->all(),
            'verificado_por' => $v->verificador?->nombre,
            'verificado_at' => $v->verificado_at?->toIso8601String(),
            'entregado_at' => $v->entregado_at?->toIso8601String(),
            'aviso_ventana_at' => $v->aviso_ventana_at?->toIso8601String(),
            'productos' => $v->detallesVentas->map(fn ($d) => [
                'nombre' => $d->variante?->producto?->nombre ?? 'Variante '.$d->id_variante,
                'sku' => $d->variante?->sku,
                'cantidad' => $d->cantidad,
                'subtotal' => (float) $d->subtotal,
            ])->all(),
        ];
    }

    private function validarContacto(Request $request): array
    {
        return $request->validate([
            'nombre' => 'nullable|string|max:120',
            'notas' => 'nullable|string|max:2000',
        ]);
    }

    /** Payment QRs keep their original PNG/JPG format, because WhatsApp does not send WebP images. */
    private function guardarQr($archivo): string
    {
        return $archivo->storeAs('qr', Str::uuid().'.'.$archivo->extension(), 'public');
    }

    /** Only says whether each setting exists; secret values never leave the server. */
    private function estadoConfiguracion(): array
    {
        return [
            'whatsapp_token' => filled(config('chatbot.whatsapp.token')),
            'whatsapp_phone_number_id' => filled(config('chatbot.whatsapp.phone_number_id')),
            'whatsapp_verify_token' => filled(config('chatbot.whatsapp.verify_token')),
            'whatsapp_app_secret' => filled(config('chatbot.whatsapp.app_secret')),
            'anthropic_api_key' => filled(config('chatbot.claude.api_key')),
            'activo' => (bool) config('chatbot.activo'),
            'encendido' => $this->control->encendido(),
            'dentro_de_horario' => $this->control->dentroDeHorario(),
            'limite_global' => $this->control->limiteGlobal(),
            'cron' => $this->control->cronFunciona(),
            'comando_cron' => 'cd "'.base_path().'" && php artisan schedule:run',
            'modelo' => config('chatbot.claude.modelo'),
            'proveedor' => ClienteConRespaldo::proveedor(),
            'respaldo' => Ajustes::get('chatbot_respaldo') === '1',
            'local_url' => filled(config('chatbot.local.url')),
            'local_protegido' => app(ModeloLocal::class)->protegido(),
            'local_modelo' => app(ModeloLocal::class)->modelo(),
        ];
    }
}
