<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ResponderWhatsapp;
use App\Models\Ajuste;
use App\Models\QrCobro;
use App\Models\Venta;
use App\Models\WhatsappContacto;
use App\Models\WhatsappMensaje;
use App\Services\Chatbot\Ajustes;
use App\Services\Chatbot\ClienteConRespaldo;
use App\Services\Chatbot\ModeloLocal;
use App\Services\Chatbot\Control;
use App\Services\Chatbot\Mensajeria;
use App\Services\Chatbot\Pedidos;
use App\Services\Chatbot\WhatsappCliente;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Admin panel > WhatsApp: the chat inbox, contacts, WhatsApp orders, payment QRs and the assistant's store information.
 */
class WhatsappAdminController extends Controller
{
    public function __construct(private Mensajeria $mensajeria, private Pedidos $pedidos, private Control $control)
    {
    }

    // ── Chats ────────────────────────────────────────────────────────────

    /** Tabs of the chat list. */
    private const VISTAS = ['todos', 'no_leidos', 'por_aprobar', 'persona', 'archivados'];

    public function chats(Request $request)
    {
        $q = trim($request->string('q')->toString());
        $ancla = $request->integer('m');
        $seleccionado = null;
        if ($request->filled('c')) {
            $seleccionado = WhatsappContacto::find($request->integer('c'));
            $seleccionado?->update(['no_leidos' => 0]);
        }

        return Inertia::render('Admin/Whatsapp/Chats', [
            ...$this->bandeja($q, $this->vista($request)),
            'seleccionado' => $seleccionado ? $this->detalleChat($seleccionado, ancla: $ancla) : null,
            'filtro' => $q,
            'vista' => $this->vista($request),
            'ancla' => $ancla ?: null,
            'configuracion' => $this->estadoConfiguracion(),
        ]);
    }

    /**
     * Polled by the open chat every few seconds: new messages, and the ones whose ticks or reactions changed.
     * With "antes" it loads older messages instead.
     */
    public function mensajes(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        if (! $request->filled('antes')) {
            $contacto->update(['no_leidos' => 0]);
        }

        return response()->json($this->detalleChat(
            $contacto,
            $request->integer('despues'),
            $request->integer('antes'),
            cambiosDesde: $request->string('cambios_desde')->toString(),
        ));
    }

    /** Polled by the chat list. */
    public function estado(Request $request)
    {
        return response()->json($this->bandeja(trim($request->string('q')->toString()), $this->vista($request)));
    }

    /**
     * Sends what the team wrote: text, files (photos, videos, audios, documents, voice notes) and/or a location.
     * The text goes as the caption of the first photo, video or document, like in WhatsApp.
     */
    public function enviar(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $datos = $request->validate([
            'texto' => 'nullable|string|max:4096',
            'imagen' => 'nullable|file|max:102400',
            'archivos' => 'nullable|array|max:10',
            'archivos.*' => 'file|max:102400',
            'voz' => 'nullable|boolean',
            'responde_a' => 'nullable|integer',
            'ubicacion' => 'nullable|array',
            'ubicacion.latitud' => 'required_with:ubicacion|numeric|between:-90,90',
            'ubicacion.longitud' => 'required_with:ubicacion|numeric|between:-180,180',
            'ubicacion.nombre' => 'nullable|string|max:200',
            'ubicacion.direccion' => 'nullable|string|max:300',
        ], [
            'archivos.*.max' => 'Cada archivo puede pesar hasta 100 MB.',
            'archivos.max' => 'Puedes enviar hasta 10 archivos a la vez.',
        ]);

        $texto = trim((string) ($datos['texto'] ?? ''));
        $archivos = array_values(array_filter([...($datos['archivos'] ?? []), $datos['imagen'] ?? null]));
        $ubicacion = $datos['ubicacion'] ?? null;
        $voz = (bool) ($datos['voz'] ?? false);

        if ($texto === '' && $archivos === [] && ! $ubicacion) {
            return $this->errorAlEnviar($request, 'Escribe un mensaje o adjunta un archivo.');
        }
        if (! $contacto->ventana_abierta) {
            return $this->errorAlEnviar($request, 'Pasaron más de 24 horas desde el último mensaje del cliente. WhatsApp no deja escribirle hasta que vuelva a escribir.');
        }

        // Check every file before sending anything, so nothing goes half-sent.
        $tipos = [];
        foreach ($archivos as $i => $archivo) {
            $tipo = Mensajeria::tipoDeArchivo($this->mimeDe($archivo), (int) $archivo->getSize(), $voz);
            if (is_string($tipo)) {
                return $this->errorAlEnviar($request, $archivo->getClientOriginalName().': '.$tipo);
            }
            $tipos[$i] = $tipo;
        }

        // A person replying takes the chat over, so the assistant doesn't answer on top of them.
        $contacto->update(['modo' => 'humano', 'motivo_humano' => $contacto->motivo_humano ?: 'Atendido por '.$request->user()->nombre]);

        $idAdmin = $request->user()->id;
        $cita = isset($datos['responde_a']) ? $contacto->mensajes()->find($datos['responde_a']) : null;
        $tomarCita = function () use (&$cita) {
            [$usar, $cita] = [$cita, null];

            return $usar;
        };
        $enviados = [];
        $pieUsado = false;

        foreach ($archivos as $i => $archivo) {
            [$nuestro, , $mime] = $tipos[$i];
            $pie = null;
            if (! $pieUsado && $texto !== '' && in_array($nuestro, ['imagen', 'video', 'documento'], true)) {
                [$pie, $pieUsado] = [$texto, true];
            }
            $ruta = $archivo->storeAs('whatsapp/enviados/'.now()->format('Y/m'), Str::uuid().'.'.WhatsappCliente::extension($mime), 'public');
            $nombre = $archivo->getClientOriginalName() ?: basename($ruta);
            $enviados[] = $this->mensajeria->enviarArchivo($contacto, $ruta, $mime, $nombre, $pie, 'humano', $idAdmin, $voz, $tomarCita());
        }

        if ($ubicacion) {
            $enviados[] = $this->mensajeria->enviarUbicacion($contacto, (float) $ubicacion['latitud'], (float) $ubicacion['longitud'],
                $ubicacion['nombre'] ?? null, $ubicacion['direccion'] ?? null, 'humano', $idAdmin, $tomarCita());
        }

        if ($texto !== '' && ! $pieUsado) {
            $enviados[] = $this->mensajeria->enviarTexto($contacto, $texto, 'humano', $idAdmin, $tomarCita());
        }

        $fallido = collect($enviados)->firstWhere('estado', 'fallido');

        if ($request->expectsJson()) {
            return response()->json([
                'mensajes' => collect($enviados)->map(fn ($m) => $this->fichaMensaje($m->fresh(['admin:id,nombre', 'respondeA'])))->all(),
                'error' => $fallido ? 'WhatsApp no aceptó el mensaje: '.$fallido->error : null,
            ]);
        }
        if ($fallido) {
            return back()->withErrors(['texto' => 'WhatsApp no aceptó el mensaje: '.$fallido->error]);
        }

        return back();
    }

    /** The team reacts to a message, or takes its reaction away (empty emoji). */
    public function reaccion(Request $request, int $id)
    {
        $mensaje = WhatsappMensaje::with('contacto')->findOrFail($id);
        $emoji = (string) ($request->validate(['emoji' => 'nullable|string|max:32'])['emoji'] ?? '');

        try {
            $this->mensajeria->reaccionar($mensaje, $emoji);
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['mensaje' => $this->fichaMensaje($mensaje->fresh(['admin:id,nombre', 'respondeA']))]);
    }

    /** Archived chats leave the list until the customer writes again. */
    public function archivar(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $archivar = $request->boolean('archivado', true);
        $contacto->update(['archivado_at' => $archivar ? now() : null] + ($archivar ? ['fijado_at' => null] : []));

        return back()->with('status', $archivar
            ? "Chat de {$contacto->nombre_visible} archivado. Si el cliente vuelve a escribir, regresa a la lista."
            : "El chat de {$contacto->nombre_visible} volvió a la lista.");
    }

    /** Pinned chats stay on top of the list. */
    public function fijar(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $fijar = $request->boolean('fijado', true);
        $contacto->update(['fijado_at' => $fijar ? now() : null] + ($fijar ? ['archivado_at' => null] : []));

        return back()->with('status', $fijar ? 'Chat fijado arriba de la lista.' : 'El chat ya no está fijado.');
    }

    /** Leaves the chat marked as unread, as a reminder to come back to it. */
    public function noLeido(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $contacto->update(['no_leidos' => max(1, (int) $contacto->no_leidos)]);

        return redirect()->route('admin.whatsapp.chats', $this->volverA($request, $id));
    }

    /**
     * Deletes the chat's messages and files. Asked twice in the panel, and the second time
     * the person has to type ELIMINAR. The contact and its orders stay.
     */
    public function eliminar(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $request->merge(['confirmacion' => mb_strtoupper(trim((string) $request->input('confirmacion')))]);
        $request->validate(['confirmacion' => 'required|in:ELIMINAR'], ['confirmacion.*' => 'Para eliminar el chat escribe ELIMINAR.']);

        $borrados = $this->mensajeria->eliminarChat($contacto);

        return redirect()->route('admin.whatsapp.chats', $this->volverA($request, $id))
            ->with('status', "Chat de {$contacto->nombre_visible} eliminado (".$borrados.($borrados === 1 ? " mensaje" : " mensajes")."). El contacto y sus pedidos se conservan.");
    }

    /** Back to the list as it was (search, tab, open chat), closing the chat that was just changed. */
    private function volverA(Request $request, int $cerrar): array
    {
        $destino = array_filter($request->only('q', 'vista', 'c'));
        if ((int) ($destino['c'] ?? 0) === $cerrar) {
            unset($destino['c']);
        }

        return $destino;
    }

    private function errorAlEnviar(Request $request, string $error)
    {
        return $request->expectsJson()
            ? response()->json(['error' => $error], 422)
            : back()->withErrors(['texto' => $error]);
    }

    /** The file's real type. Word, Excel and PowerPoint files look like ZIP files to the server, so their extension decides. */
    private function mimeDe(UploadedFile $archivo): string
    {
        $detectado = strtolower((string) $archivo->getMimeType());
        if (! is_string(Mensajeria::tipoDeArchivo($detectado, 0))) {
            return $detectado;
        }

        $porExtension = MimeTypes::getDefault()->getMimeTypes(strtolower($archivo->getClientOriginalExtension()))[0] ?? null;
        $generico = in_array($detectado, ['application/zip', 'application/octet-stream', 'application/x-ole-storage', 'application/cdfv2', 'application/vnd.ms-office'], true);

        return $generico && $porExtension && ! is_string(Mensajeria::tipoDeArchivo($porExtension, 0)) ? $porExtension : $detectado;
    }

    private function vista(Request $request): string
    {
        $vista = $request->string('vista')->toString();

        return in_array($vista, self::VISTAS, true) ? $vista : 'todos';
    }

    /** The chat list, the messages that match the search and how many chats each tab has. */
    private function bandeja(string $q, string $vista): array
    {
        return [
            'contactos' => $this->listaChats($q, $vista),
            'resultados' => $q === '' ? [] : $this->buscarMensajes($q),
            'conteos' => $this->conteos(),
        ];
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

    /** Chats by date of the last message, pinned ones first. A search looks in every chat, archived ones too. */
    private function listaChats(string $q, string $vista): array
    {
        $digitos = preg_replace('/\D/', '', $q);

        $contactos = WhatsappContacto::query()
            ->whereNotNull('ultimo_mensaje_at')
            ->when($q === '', fn ($query) => match ($vista) {
                'archivados' => $query->whereNotNull('archivado_at'),
                'no_leidos' => $query->whereNull('archivado_at')->where('no_leidos', '>', 0),
                'por_aprobar' => $query->whereNull('archivado_at')->where('aprobacion', 'pendiente'),
                'persona' => $query->whereNull('archivado_at')->where('aprobacion', 'aprobado')->where('modo', 'humano'),
                default => $query->whereNull('archivado_at'),
            })
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('nombre', 'like', "%{$q}%")
                ->orWhere('nombre_perfil', 'like', "%{$q}%")
                ->when(strlen($digitos) >= 3, fn ($w) => $w->orWhere('wa_id', 'like', "%{$digitos}%"))))
            ->withCount(['ventas as pedidos_pendientes' => fn ($v) => $v->where('estado', 'pendiente')])
            ->addSelect(['ultimo_id' => WhatsappMensaje::selectRaw('MAX(id)')->whereColumn('id_contacto', 'whatsapp_contactos.id')])
            ->orderByRaw('fijado_at IS NULL')
            ->orderByDesc('fijado_at')
            ->orderByDesc('ultimo_mensaje_at')
            ->limit(300)
            ->get();

        $ultimos = WhatsappMensaje::whereIn('id', $contactos->pluck('ultimo_id')->filter())->get()->keyBy('id');

        return $contactos->map(function (WhatsappContacto $c) use ($ultimos) {
            $ultimo = $ultimos->get($c->ultimo_id);

            return [
                'id' => $c->id,
                'nombre' => $c->nombre_visible,
                'wa_id' => $c->wa_id,
                'modo' => $c->modo,
                'aprobacion' => $c->aprobacion,
                'no_leidos' => $c->no_leidos,
                'pedidos_pendientes' => $c->pedidos_pendientes,
                'archivado' => $c->archivado_at !== null,
                'fijado' => $c->fijado_at !== null,
                'ultimo' => $ultimo ? [
                    'texto' => $this->vistaPrevia($ultimo),
                    'direccion' => $ultimo->direccion,
                    'autor' => $ultimo->autor,
                    'estado' => $ultimo->estado,
                ] : null,
                'ultimo_entrante_at' => $c->ultimo_entrante_at?->toIso8601String(),
                'ultimo_mensaje_at' => $c->ultimo_mensaje_at?->toIso8601String(),
            ];
        })->all();
    }

    /** Messages that contain the searched words, newest first, with the part around the match. */
    private function buscarMensajes(string $q): array
    {
        return WhatsappMensaje::query()
            ->where(fn ($w) => $w->where('texto', 'like', "%{$q}%")->orWhere('nombre_archivo', 'like', "%{$q}%"))
            ->whereHas('contacto', fn ($c) => $c->whereNotNull('ultimo_mensaje_at'))
            ->with('contacto')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (WhatsappMensaje $m) => [
                'id' => $m->id,
                'id_contacto' => $m->id_contacto,
                'contacto' => $m->contacto->nombre_visible,
                'direccion' => $m->direccion,
                'autor' => $m->autor,
                'texto' => $this->fragmento((string) ($m->texto ?: $m->nombre_archivo), $q),
                'fecha' => $m->created_at?->toIso8601String(),
            ])->all();
    }

    private function fragmento(string $texto, string $q): string
    {
        $texto = preg_replace('/\s+/u', ' ', $texto);
        $pos = mb_stripos($texto, $q);
        if ($pos === false || $pos < 40) {
            return Str::limit($texto, 110);
        }

        return '…'.Str::limit(mb_substr($texto, $pos - 30), 100);
    }

    /** How many chats each tab of the list has. */
    private function conteos(): array
    {
        $fila = WhatsappContacto::query()->whereNotNull('ultimo_mensaje_at')->selectRaw("
            SUM(CASE WHEN archivado_at IS NOT NULL THEN 1 ELSE 0 END) AS archivados,
            SUM(CASE WHEN archivado_at IS NULL AND no_leidos > 0 THEN 1 ELSE 0 END) AS no_leidos,
            SUM(CASE WHEN archivado_at IS NULL AND aprobacion = 'pendiente' THEN 1 ELSE 0 END) AS por_aprobar,
            SUM(CASE WHEN archivado_at IS NULL AND aprobacion = 'aprobado' AND modo = 'humano' THEN 1 ELSE 0 END) AS persona,
            SUM(CASE WHEN archivado_at IS NOT NULL AND no_leidos > 0 THEN 1 ELSE 0 END) AS archivados_no_leidos
        ")->first();

        return collect(['archivados', 'no_leidos', 'por_aprobar', 'persona', 'archivados_no_leidos'])
            ->mapWithKeys(fn ($clave) => [$clave => (int) ($fila->{$clave} ?? 0)])->all();
    }

    /** One line about a message, for the chat list and quoted replies. */
    private function vistaPrevia(WhatsappMensaje $m): string
    {
        $texto = trim(preg_replace('/\s+/u', ' ', (string) $m->texto));
        $etiqueta = match ($m->tipo) {
            'imagen' => '📷 Foto',
            'video' => '🎥 Video',
            'audio' => ($m->datos['voz'] ?? false) ? '🎤 Nota de voz' : '🎵 Audio',
            'sticker' => '💟 Sticker',
            'ubicacion' => '📍 Ubicación',
            'contacto' => '👤 Contacto',
            'otro' => '⚠️ Mensaje que solo se ve en el celular',
            default => null,
        };

        if ($m->tipo === 'documento') {
            return Str::limit('📄 '.($texto ?: ($m->nombre_archivo ?: 'Documento')), 90);
        }

        return Str::limit($etiqueta ? ($texto !== '' ? "{$etiqueta}: {$texto}" : $etiqueta) : $texto, 90);
    }

    private function fichaMensaje(WhatsappMensaje $m): array
    {
        return [
            'id' => $m->id,
            'direccion' => $m->direccion,
            'autor' => $m->autor,
            'tipo' => $m->tipo,
            'texto' => $m->texto,
            'url' => $m->url_publica,
            'nombre_archivo' => $m->nombre_archivo,
            'mime' => $m->mime,
            'datos' => $m->datos,
            'estado' => $m->estado,
            'error' => $m->error,
            'admin' => $m->admin?->nombre,
            'fecha' => $m->created_at?->toIso8601String(),
            'en_whatsapp' => filled($m->wa_message_id),
            'reaccion_cliente' => $m->reaccion_cliente,
            'reaccion_equipo' => $m->reaccion_equipo,
            'cita' => $m->respondeA ? [
                'id' => $m->respondeA->id,
                'direccion' => $m->respondeA->direccion,
                'autor' => $m->respondeA->autor,
                'texto' => $this->vistaPrevia($m->respondeA),
            ] : null,
        ];
    }

    /**
     * One chat's messages. By default the latest 60; "antes" loads 60 older ones; "ancla" (a search result)
     * loads from a little before that message to the end; "despues" is the poll: new messages and
     * the ones that changed (ticks, reactions) since "cambiosDesde".
     */
    private function detalleChat(WhatsappContacto $contacto, int $despues = 0, int $antes = 0, int $ancla = 0, string $cambiosDesde = ''): array
    {
        $consulta = $contacto->mensajes()->with(['admin:id,nombre', 'respondeA']);

        if ($despues > 0) {
            $desde = rescue(fn () => $cambiosDesde !== '' ? Carbon::parse($cambiosDesde)->subSecond() : null, null, false);
            $mensajes = $consulta->where(fn ($w) => $w->where('id', '>', $despues)->when($desde, fn ($w) => $w->orWhere('updated_at', '>=', $desde)))
                ->orderBy('id')->limit(500)->get();
        } elseif ($antes > 0) {
            $mensajes = $consulta->where('id', '<', $antes)->latest('id')->limit(60)->get()->sortBy('id')->values();
        } elseif ($ancla > 0 && $contacto->mensajes()->whereKey($ancla)->exists()) {
            $desdeId = $contacto->mensajes()->where('id', '<', $ancla)->latest('id')->skip(29)->value('id')
                ?? $contacto->mensajes()->min('id');
            $mensajes = $consulta->where('id', '>=', $desdeId)->orderBy('id')->get();
        } else {
            $mensajes = $consulta->latest('id')->limit(60)->get()->sortBy('id')->values();
        }

        $primero = $mensajes->first()?->id;
        $fresco = $contacto->fresh();

        return [
            'contacto' => $fresco->only(['id', 'wa_id', 'nombre', 'nombre_perfil', 'notas', 'modo', 'aprobacion', 'motivo_humano', 'nombre_visible', 'ventana_abierta', 'ultimo_entrante_at'])
                + ['archivado' => $fresco->archivado_at !== null, 'fijado' => $fresco->fijado_at !== null, 'total_mensajes' => $contacto->mensajes()->count()],
            // Why the bot would not answer this chat on its own right now (null: it would).
            'pausa_bot' => $this->control->motivoParaNoResponder($fresco),
            'mensajes' => $mensajes->map(fn ($m) => $this->fichaMensaje($m))->values()->all(),
            'hay_anteriores' => $despues > 0 ? null : ($primero !== null && $contacto->mensajes()->where('id', '<', $primero)->exists()),
            'pedidos' => $contacto->ventas()->latest('id')->limit(5)->get(['id', 'estado', 'monto_total', 'id_qr', 'created_at']),
            'servidor_at' => now()->toIso8601String(),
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
