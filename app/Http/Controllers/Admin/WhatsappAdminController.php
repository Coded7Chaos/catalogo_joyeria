<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ResponderWhatsapp;
use App\Models\Ajuste;
use App\Models\Cliente;
use App\Models\QrCobro;
use App\Models\Venta;
use App\Models\WhatsappContacto;
use App\Models\WhatsappMensaje;
use App\Services\Auditoria;
use App\Services\Chatbot\Ajustes;
use App\Services\Chatbot\AsistenteVentas;
use App\Services\Chatbot\ClienteConRespaldo;
use App\Services\Chatbot\Control;
use App\Services\Chatbot\EtiquetasPdf;
use App\Services\Chatbot\Mensajeria;
use App\Services\Chatbot\ModeloLocal;
use App\Services\Chatbot\Pedidos;
use App\Services\Chatbot\WhatsappCliente;
use App\Support\ImagenOptimizada;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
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
            $enviado = $this->mensajeria->enviarArchivo($contacto, $ruta, $mime, $nombre, $pie, 'humano', $idAdmin, $voz, $tomarCita());
            if ($nuestro === 'imagen' && ($qr = $this->qrConLaMismaImagen($ruta))) {
                $enviado->update(['datos' => [...($enviado->datos ?? []), 'qr' => $qr->id]]);
            }
            $enviados[] = $enviado;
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
        Auditoria::deModelo($archivar ? 'chat.archivado' : 'chat.desarchivado', 'chat', $contacto,
            ($archivar ? 'Archivó el chat de ' : 'Sacó de archivados el chat de ').$contacto->nombre_visible.'.');

        return back()->with('status', $archivar
            ? "Chat de {$contacto->nombre_visible} archivado. Si el cliente vuelve a escribir, regresa a la lista."
            : "El chat de {$contacto->nombre_visible} volvió a la lista.");
    }

    /**
     * A closed chat is a conversation that is over: the bot does not write to the customer on its own
     * (the notice before the 24-hour window ends). It opens again by itself when the customer writes.
     */
    public function cerrar(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $cerrar = $request->boolean('cerrado', true);
        $contacto->update(['cerrado_at' => $cerrar ? now() : null]);
        Auditoria::deModelo($cerrar ? 'chat.cerrado' : 'chat.reabierto', 'chat', $contacto,
            ($cerrar ? 'Cerró el chat de ' : 'Reabrió el chat de ').$contacto->nombre_visible.'.');

        return back()->with('status', $cerrar
            ? "Chat de {$contacto->nombre_visible} cerrado. El bot no le escribirá por su cuenta; si el cliente vuelve a escribir, se abre solo."
            : "El chat de {$contacto->nombre_visible} está abierto otra vez.");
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
        Auditoria::deModelo('chat.eliminado', 'chat', $contacto, "Eliminó el chat de {$contacto->nombre_visible} (+{$contacto->wa_id}): {$borrados} ".($borrados === 1 ? 'mensaje' : 'mensajes').'.');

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
        Auditoria::deModelo('chat.modo', 'chat', $contacto, $datos['modo'] === 'bot'
            ? "Devolvió al bot el chat de {$contacto->nombre_visible}."
            : "Tomó el control del chat de {$contacto->nombre_visible}.");

        return back()->with('status', $datos['modo'] === 'bot' ? 'El asistente vuelve a responder este chat.' : 'Tomaste el control de este chat.');
    }

    /** Approve a new chat (and let the bot answer it now), ignore it as spam, or put it back to pending. */
    public function aprobacion(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $datos = $request->validate(['aprobacion' => 'required|in:aprobado,bloqueado,pendiente']);

        $contacto->update(['aprobacion' => $datos['aprobacion']] + ($datos['aprobacion'] === 'aprobado' ? ['modo' => 'bot', 'motivo_humano' => null] : []));
        Auditoria::deModelo('chat.aprobacion', 'chat', $contacto, match ($datos['aprobacion']) {
            'aprobado' => "Aprobó el chat de {$contacto->nombre_visible}: el bot puede responderle.",
            'bloqueado' => "Ignoró el chat de {$contacto->nombre_visible}: el bot no le responde.",
            default => "Dejó pendiente de aprobación el chat de {$contacto->nombre_visible}.",
        });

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
        Auditoria::registrar('ajustes.encendido', 'ajustes', null, $datos['activo'] ? 'Encendió las respuestas del bot.' : 'Apagó las respuestas del bot.');

        return back()->with('status', $datos['activo'] ? 'Respuestas del bot encendidas.' : 'Respuestas del bot apagadas: los mensajes se guardan y nadie responde solo.');
    }

    /** Quick switch between Claude and the store's local model, from the chat page. */
    public function proveedor(Request $request)
    {
        $datos = $request->validate(['proveedor' => 'required|in:claude,local']);
        Ajuste::guardar(['chatbot_proveedor' => $datos['proveedor']]);
        Auditoria::registrar('ajustes.proveedor', 'ajustes', null, $datos['proveedor'] === 'local' ? 'Cambió a que responda el modelo local.' : 'Cambió a que responda Claude.');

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
        $ultimo = $contacto->conversacion()->latest('id')->first();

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
        $contacto = WhatsappContacto::create($datos + ['aprobacion' => 'aprobado']);
        Auditoria::deModelo('contacto.creado', 'contacto', $contacto, "Agregó el contacto {$contacto->nombre_visible} (+{$contacto->wa_id}).");

        return back()->with('status', 'Contacto guardado.');
    }

    public function contactoUpdate(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $antes = $contacto->only(['nombre', 'notas']);
        $contacto->update($this->validarContacto($request));
        $cambios = Auditoria::diferencias($antes, $contacto->only(['nombre', 'notas']), ['nombre' => 'Nombre', 'notas' => 'Notas']);
        if ($cambios !== []) {
            Auditoria::deModelo('contacto.editado', 'contacto', $contacto, "Editó el contacto +{$contacto->wa_id}.", $cambios);
        }

        return back()->with('status', 'Contacto actualizado.');
    }

    public function contactoDestroy(int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $contacto->delete();
        Auditoria::deModelo('contacto.eliminado', 'contacto', $contacto, "Eliminó el contacto {$contacto->nombre_visible} (+{$contacto->wa_id}) y su chat.");

        return redirect()->route('admin.whatsapp.contactos')->with('status', 'Contacto y su chat eliminados.');
    }

    // ── Pedidos ──────────────────────────────────────────────────────────

    /** Tabs of the orders page: what each one shows. Old links (?estado=pendiente) still work. */
    private const PESTANAS_PEDIDOS = ['por_cobrar', 'por_entregar', 'entregados', 'cancelados'];

    private const PESTANAS_ANTIGUAS = ['pendiente' => 'por_cobrar', 'pagado' => 'por_entregar', 'cancelado' => 'cancelados'];

    /** What the audit log compares when an order is edited. */
    private const CAMPOS_PEDIDO = [
        'nombre_entrega' => 'Nombre y apellido',
        'punto_entrega' => 'Punto de entrega',
        'productos' => 'Productos',
        'total' => 'Total',
    ];

    private const ETIQUETAS_AJUSTES = [
        'chatbot_nombre_tienda' => 'Nombre de la tienda',
        'chatbot_presentacion' => 'Sobre la tienda',
        'chatbot_horario' => 'Horario, dirección y contacto',
        'chatbot_envios' => 'Envíos a otras ciudades o delivery',
        'chatbot_costo_envio' => 'Costo de envío',
        'chatbot_envio_gratis_desde' => 'Envío gratis desde',
        'chatbot_recojo' => 'Puntos de entrega',
        'chatbot_politicas' => 'Cambios, devoluciones y garantía',
        'chatbot_preguntas' => 'Preguntas frecuentes',
        'chatbot_instrucciones' => 'Indicaciones para el bot',
        'chatbot_mensaje_pago_confirmado' => 'Mensaje cuando verificas un pago',
        'chatbot_mensaje_traspaso' => 'Qué decir al pasar el chat a una persona',
        'chatbot_mensaje_aviso_ventana' => 'Mensaje del aviso de 24 horas',
        'chatbot_mensaje_qr' => 'Mensaje al enviar el QR',
        'chatbot_respuestas_activas' => 'Respuestas del bot encendidas',
        'chatbot_requiere_aprobacion' => 'Aprobar cada chat nuevo',
        'chatbot_horario_activo' => 'Responder solo en un horario',
        'chatbot_horario_desde' => 'Horario desde',
        'chatbot_horario_hasta' => 'Horario hasta',
        'chatbot_horario_dias' => 'Días del horario',
        'chatbot_max_respuestas_chat_dia' => 'Máximo de respuestas por chat al día',
        'chatbot_max_respuestas_dia' => 'Máximo de respuestas al día',
        'chatbot_aprobar_live' => 'Aprobar solos los chats del live',
        'chatbot_espera_segundos' => 'Esperar antes de responder (segundos)',
        'chatbot_precio_minimo' => 'Precio mínimo normal',
        'chatbot_precio_maximo' => 'Precio máximo normal',
        'chatbot_aviso_ventana' => 'Aviso antes de que se cierren las 24 horas',
        'chatbot_leer_imagenes' => 'El bot lee las capturas',
        'chatbot_leer_comprobantes' => 'El bot lee los comprobantes',
        'chatbot_proveedor' => 'Quién responde',
        'chatbot_respaldo' => 'Si falla, que responda el otro modelo',
        'chatbot_local_modelo' => 'Modelo local',
    ];

    /** @return array<string, mixed> the order's fields the audit log compares (see CAMPOS_PEDIDO) */
    private function fotoParaAuditoria(Venta $venta): array
    {
        return [
            'nombre_entrega' => $venta->nombre_entrega,
            'punto_entrega' => $venta->punto_entrega,
            'productos' => Pedidos::resumenProductos($venta->items_live),
            'total' => (float) $venta->monto_total,
        ];
    }

    /**
     * Changes one product of an order from its card: its photo (a new one, another one or none), its name,
     * and while the order waits for payment, its quantity and price.
     */
    public function pedidoProducto(Request $request, int $id, int $indice)
    {
        $venta = Venta::with(['qr', 'contactoWhatsapp'])->findOrFail($id);
        $maximo = max(1, (int) config('chatbot.live.cantidad_maxima'));
        $datos = $request->validate([
            'descripcion' => 'sometimes|required|string|max:120',
            'cantidad' => "sometimes|required|integer|min:1|max:{$maximo}",
            'precio' => 'sometimes|required|numeric|min:0.01|max:100000',
            'foto' => 'nullable|string|max:255',
            'quitar_foto' => 'nullable|boolean',
        ], [
            'descripcion.required' => 'Escribe el nombre del producto.',
            'descripcion.max' => 'El nombre puede tener hasta 120 letras.',
            'cantidad.*' => "La cantidad va de 1 a {$maximo}.",
            'precio.required' => 'Escribe el precio.',
            'precio.numeric' => 'El precio tiene que ser un número, por ejemplo 35 o 35.50.',
            'precio.min' => 'El precio tiene que ser mayor a 0.',
        ]);

        $totalAntes = (float) $venta->monto_total;
        try {
            $resultado = $this->pedidos->editarProducto($venta, $indice, $datos);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        [$antes, $despues] = [$resultado['antes'], $resultado['despues']];
        $url = fn ($ruta) => filled($ruta) ? Storage::disk('public')->url($ruta) : null;
        $cambios = Auditoria::diferencias(
            ['foto' => $url($antes['imagen']), 'descripcion' => $antes['descripcion'], 'cantidad' => $antes['cantidad'], 'precio' => $antes['precio']],
            ['foto' => $url($despues['imagen']), 'descripcion' => $despues['descripcion'], 'cantidad' => $despues['cantidad'], 'precio' => $despues['precio']],
            ['foto' => 'Foto', 'descripcion' => 'Nombre', 'cantidad' => 'Cantidad', 'precio' => 'Precio'],
            ['foto' => 'imagen', 'precio' => 'dinero'],
        );
        $venta->refresh();
        if ($resultado['cambio_total']) {
            $cambios[] = ['campo' => 'Total del pedido', 'antes' => $totalAntes, 'despues' => (float) $venta->monto_total, 'formato' => 'dinero'];
        }
        if ($cambios === []) {
            return response()->json(['aviso' => 'No había nada que cambiar.']);
        }

        $nombre = $antes['descripcion'] !== $despues['descripcion'] ? "«{$antes['descripcion']}» (ahora «{$despues['descripcion']}»)" : "«{$despues['descripcion']}»";
        Auditoria::deModelo('pedido.producto_editado', 'pedido', $venta, "Editó el producto {$nombre} del pedido #{$id}.", $cambios);

        $aviso = 'Producto guardado.';
        if ($resultado['cambio_total']) {
            $aviso .= ' El total del pedido ahora es '.$this->dinero($venta->monto_total).'.';
            if ($venta->estado === 'pendiente' && ! $venta->id_qr) {
                $aviso .= ' Todavía no se le envió el QR del nuevo total: envíaselo desde la tarjeta.';
            }
        }

        return response()->json(['aviso' => $aviso]);
    }

    public function pedidos(Request $request)
    {
        [$estado, $q, $numero] = $this->filtroPedidos($request);

        return Inertia::render('Admin/Whatsapp/Pedidos', [
            'pedidos' => $this->consultaPedidos($estado, $q, $numero)
                ->with(['detallesVentas.variante.producto', 'qr', 'contactoWhatsapp', 'verificador:id,nombre'])
                ->latest('id')
                ->paginate(20)->withQueryString()
                ->through(fn (Venta $v) => $this->fichaPedido($v)),
            'estado' => $estado,
            'filtro' => $q,
            'numero' => $numero,
            'conteos' => $this->conteosPedidos(),
        ]);
    }

    /** Printable labels (US Letter, 10 per page) of the orders in the tab or search being viewed. */
    public function pedidoEtiquetas(Request $request, EtiquetasPdf $etiquetasPdf)
    {
        [$estado, $q, $numero] = $this->filtroPedidos($request);
        $pedidos = $this->consultaPedidos($estado, $q, $numero)
            ->with('contactoWhatsapp')
            ->orderByRaw("CASE WHEN punto_entrega IS NULL OR punto_entrega = '' THEN 1 ELSE 0 END")
            ->orderBy('punto_entrega')->orderBy('id')
            ->limit(400)->get();

        if ($pedidos->isEmpty()) {
            return back()->withErrors(['pedido' => 'No hay pedidos para imprimir aquí.']);
        }

        $titulos = ['por_cobrar' => 'Por cobrar', 'por_entregar' => 'Pagados · por entregar', 'entregados' => 'Entregados', 'cancelados' => 'Cancelados', 'todos' => 'Todos'];
        $nombre = 'etiquetas-'.str_replace('_', '-', $estado).'-'.now(config('chatbot.zona_horaria'))->format('Y-m-d').'.pdf';

        return $etiquetasPdf->crear(
            $pedidos->map(fn (Venta $v) => $this->etiqueta($v)),
            match (true) {
                $numero !== '' && $q !== '' => "Pedido #{$numero} · «{$q}»",
                $numero !== '' => "Pedido #{$numero}",
                $q !== '' => "Búsqueda «{$q}»",
                default => $titulos[$estado],
            },
            config('app.name'),
            now(config('chatbot.zona_horaria'))->locale('es')->isoFormat('D [de] MMMM YYYY, HH:mm'),
        )->download($nombre);
    }

    public function pedidoVerificar(Request $request, int $id)
    {
        $aceptar = $request->boolean('aceptar');
        try {
            $venta = Venta::findOrFail($id);
            $aviso = $this->pedidos->verificarPago($venta, $request->user()->id, $aceptar, $request->boolean('avisar', true));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['pedido' => $e->getMessage()]);
        }
        Auditoria::deModelo($aceptar ? 'pedido.aceptado' : 'pedido.pago_verificado', 'pedido', $venta, $aceptar
            ? "Dio por pagado el pedido #{$id} con ".$this->dinero($venta->fresh()->monto_pagado).' de '.$this->dinero($venta->monto_total).'.'
            : "Verificó el pago del pedido #{$id} (".$this->dinero($venta->monto_total).').');

        $cliente = match ($aviso) {
            'bot', 'plantilla' => 'Se le escribió al cliente que su pago está confirmado.',
            'nada' => 'No se le escribió al cliente: en el chat ya se le había dicho.',
            'cerrada' => 'No se le pudo escribir al cliente: pasaron más de 24 horas desde su último mensaje.',
            default => 'No se le escribió al cliente.',
        };

        return back()->with('status', ($aceptar
            ? "Pedido #{$id} aceptado como pagado con lo que llegó. Se descontó el stock. "
            : "Pago del pedido #{$id} verificado. Se descontó el stock. ").$cliente);
    }

    /** Part of the money arrived. Optionally, the customer is asked right away for the rest. */
    public function pedidoParcial(Request $request, int $id)
    {
        $datos = $request->validate([
            'monto' => 'required|numeric|min:0.01|max:9999999',
            'pedir_resto' => 'boolean',
        ], ['monto.required' => 'Escribe cuánto llegó.', 'monto.min' => 'Escribe cuánto llegó.']);

        $venta = Venta::with(['qr', 'contactoWhatsapp'])->findOrFail($id);
        try {
            $this->pedidos->registrarPagoParcial($venta, (float) $datos['monto'], $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['pedido' => $e->getMessage()]);
        }
        Auditoria::deModelo('pedido.pago_parcial', 'pedido', $venta, "Registró un pago parcial de ".$this->dinero($datos['monto'])." en el pedido #{$id}; falta ".$this->dinero($venta->fresh()->saldo).'.');

        $estado = "Pago parcial del pedido #{$id} guardado: llegó ".$this->dinero($datos['monto']).', falta '.$this->dinero($venta->fresh()->saldo).'.';

        return $request->boolean('pedir_resto') ? $this->pedirResto($venta->fresh(['qr', 'contactoWhatsapp']), $estado) : back()->with('status', $estado);
    }

    /** The bot writes to the customer asking for what is still owed. */
    public function pedidoSaldo(int $id)
    {
        return $this->pedirResto(Venta::with(['qr', 'contactoWhatsapp'])->findOrFail($id));
    }

    public function pedidoNota(Request $request, int $id)
    {
        $datos = $request->validate(['nota' => 'nullable|string|max:2000']);
        $venta = Venta::findOrFail($id);
        $antes = $venta->nota_interna;
        $venta->update(['nota_interna' => filled($datos['nota'] ?? null) ? trim($datos['nota']) : null]);
        $cambios = Auditoria::diferencias(['nota' => $antes], ['nota' => $venta->nota_interna], ['nota' => 'Nota']);
        if ($cambios !== []) {
            Auditoria::deModelo('pedido.nota', 'pedido', $venta, ($venta->nota_interna ? 'Guardó la nota' : 'Borró la nota')." del pedido #{$id}.", $cambios);
        }

        return back()->with('status', "Nota del pedido #{$id} guardada.");
    }

    // ── Notes for the bot, and orders made or fixed by hand ─────────────────

    /**
     * A note only the bot reads ("the necklace in the screenshot costs 35"). With "responder", the bot
     * takes the chat back and acts on it now, even if the customer wrote nothing new.
     */
    public function notaParaBot(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $datos = $request->validate(['texto' => 'required|string|max:1000', 'responder' => 'nullable|boolean'], [
            'texto.required' => 'Escribe la indicación para el bot.',
            'texto.max' => 'La indicación puede tener hasta 1000 letras.',
        ]);

        $nota = $this->mensajeria->notaParaBot($contacto, trim($datos['texto']), $request->user()->id);
        Auditoria::deModelo('chat.nota_bot', 'chat', $contacto, "Le dejó una indicación al bot en el chat de {$contacto->nombre_visible}: «".trim($datos['texto']).'»');
        $aviso = $request->boolean('responder')
            ? $this->responderPorNota($contacto)
            : 'Indicación guardada. El bot la tendrá en cuenta la próxima vez que responda este chat.';

        return response()->json(['mensaje' => $this->fichaMensaje($nota->fresh(['admin:id,nombre', 'respondeA'])), 'aviso' => $aviso]);
    }

    private function responderPorNota(WhatsappContacto $contacto): string
    {
        if (! $contacto->ventana_abierta) {
            return 'Indicación guardada. El bot no puede escribirle ahora porque pasaron más de 24 horas desde el último mensaje del cliente: la usará cuando vuelva a escribir.';
        }
        if (! $contacto->mensajes()->where('direccion', 'entrante')->exists()) {
            return 'Indicación guardada. El bot la usará cuando el cliente escriba.';
        }

        $contacto->update(['modo' => 'bot', 'motivo_humano' => null, 'aprobacion' => 'aprobado']);
        $motivo = $this->control->motivoParaNoResponder($contacto->fresh(), true);
        if ($motivo !== null) {
            return 'Indicación guardada, pero el bot no responderá ahora: '.$motivo;
        }

        ResponderWhatsapp::dispatch($contacto->id, true, null, true, true)->afterResponse();

        return 'Indicación guardada. El bot vuelve a atender este chat y ya está respondiendo con ella.';
    }

    /** The customer's screenshots in this chat, to pick the products of an order. */
    public function capturas(int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $ventas = $contacto->ventas()->where('estado', '!=', 'cancelado')->get(['id', 'items_live', 'url_comprobante', 'pagos']);
        $enPedido = [];
        $comprobantes = [];
        foreach ($ventas as $v) {
            foreach ($v->items_live ?? [] as $item) {
                if (filled($item['imagen'] ?? null)) {
                    $enPedido[$item['imagen']] = $v->id;
                }
            }
            foreach ([$v->url_comprobante, ...array_column($v->pagos ?? [], 'comprobante')] as $ruta) {
                if (filled($ruta)) {
                    $comprobantes[$ruta] = $v->id;
                }
            }
        }

        // The customer's photos and the ones the team sent (not the payment QRs), newest first.
        $qrs = QrCobro::all();
        $capturas = $contacto->mensajes()->whereIn('direccion', ['entrante', 'saliente'])->where('tipo', 'imagen')->whereNotNull('url_media')
            ->where('estado', '!=', 'fallido')->latest('id')->limit(60)->get()
            ->reject(fn (WhatsappMensaje $m) => $m->direccion === 'saliente' && Pedidos::qrDelMensaje($m, $qrs))
            ->take(40)->values()
            ->map(fn (WhatsappMensaje $m) => [
                'id' => $m->id,
                'url' => $m->url_publica,
                'texto' => $m->texto,
                'fecha' => $m->created_at?->toIso8601String(),
                'de' => $m->direccion === 'entrante' ? 'cliente' : 'equipo',
                'en_pedido' => $enPedido[$m->url_media] ?? null,
                'comprobante_de' => $comprobantes[$m->url_media] ?? null,
            ]);

        $suelto = $this->pedidos->qrSueltoDelChat($contacto);

        return response()->json([
            'capturas' => $capturas,
            'qr_del_chat' => $suelto ? [
                'libre' => $this->pedidos->esMontoLibre($suelto[1]),
                'monto' => (float) $suelto[1]->monto,
                'fecha' => $suelto[0]->created_at?->toIso8601String(),
            ] : null,
        ]);
    }

    /**
     * The "QR de pago" button of the chat: sends the store's QR (the open-amount one, or the one for the
     * exact amount of the open order). If the customer has an order waiting for its QR, it goes with it.
     */
    public function enviarQrDelChat(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        if (! $contacto->ventana_abierta) {
            return response()->json(['error' => 'Pasaron más de 24 horas desde el último mensaje del cliente. WhatsApp no deja escribirle hasta que vuelva a escribir.'], 422);
        }

        $venta = $contacto->ventas()->where('estado', 'pendiente')->latest('id')->first();
        $qr = $venta ? $this->pedidos->buscarQr($venta) : QrCobro::where('monto', 0)->where('estado', 'disponible')->orderByDesc('reutilizable')->orderBy('id')->first();
        if (! $qr) {
            return response()->json(['error' => 'No hay un QR de monto libre'.($venta ? ' ni uno de '.$this->dinero($venta->saldo) : '').'. Súbelo en «QR de cobro».'], 422);
        }

        // A person sending something takes the chat over, as when writing.
        $contacto->update(['modo' => 'humano', 'motivo_humano' => $contacto->motivo_humano ?: 'Atendido por '.$request->user()->nombre]);
        $idAdmin = $request->user()->id;

        if ($venta) {
            $this->pedidos->enviarQr($venta, $qr, 'humano', $idAdmin);
            $mensaje = $contacto->mensajes()->where('direccion', 'saliente')->latest('id')->first();
            Auditoria::deModelo('pedido.qr_enviado', 'pedido', $venta, "Envió desde el chat el QR ".($this->pedidos->esMontoLibre($qr) ? 'de monto libre' : 'de '.$this->dinero($qr->monto))." del pedido #{$venta->id}.");
        } else {
            $mensaje = $this->mensajeria->enviarImagen($contacto, $qr->url_imagen,
                'Caserita, te envío el QR para el pago. Cuando pagues, mándanos la captura del comprobante por aquí, por favor, para que lo revisemos y preparemos tu pedido. ¡Gracias!', 'humano', $idAdmin);
            $mensaje->update(['datos' => ['qr' => $qr->id]]);
        }

        return response()->json([
            'mensajes' => [$this->fichaMensaje($mensaje->fresh(['admin:id,nombre', 'respondeA']))],
            'error' => $mensaje->estado === 'fallido' ? 'WhatsApp no aceptó el QR: '.$mensaje->error : null,
        ]);
    }

    /** The AI reads the chat and fills the order form; a person checks it before creating the order. */
    public function armarPedido(int $id, AsistenteVentas $asistente)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        try {
            $productos = $asistente->proponerPedido($contacto);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::error('Chatbot: no pudo armar el pedido', ['contacto' => $contacto->id, 'error' => $e->getMessage()]);

            return response()->json(['error' => 'La IA no pudo armar el pedido ahora. Intenta de nuevo o llénalo a mano.'], 422);
        }

        if ($productos === []) {
            return response()->json(['error' => 'La IA no encontró productos para un pedido en este chat.'], 422);
        }

        return response()->json(['productos' => $productos]);
    }

    /** A product photo the team uploads for an order, made light; the order form then sends its path. */
    public function fotoDePedido(Request $request)
    {
        $request->validate(['foto' => 'required|image|mimes:jpg,jpeg,png,webp|max:15360'], [
            'foto.required' => 'Elige una foto.',
            'foto.image' => 'El archivo tiene que ser una foto (JPG, PNG o WebP).',
            'foto.mimes' => 'El archivo tiene que ser una foto (JPG, PNG o WebP).',
            'foto.max' => 'La foto pesa más de 15 MB.',
        ]);
        $archivo = $request->file('foto');
        $webp = ImagenOptimizada::webp($archivo->getRealPath());
        $extension = $webp ? 'webp' : (in_array($archivo->extension(), ['jpg', 'jpeg', 'png', 'webp'], true) ? $archivo->extension() : 'jpg');
        $ruta = Pedidos::CARPETA_FOTOS.'/'.Str::random(40).'.'.$extension;
        if (! Storage::disk('public')->put($ruta, $webp ?? file_get_contents($archivo->getRealPath()))) {
            return response()->json(['error' => 'No se pudo guardar la foto. Intenta de nuevo.'], 500);
        }

        return response()->json(['foto' => $ruta, 'url' => Storage::disk('public')->url($ruta)]);
    }

    /** A new order made by hand from the chat, and optionally its payment QR sent right away. */
    public function pedidoCrear(Request $request, int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $datos = $this->validarPedido($request, true);

        try {
            $venta = $this->pedidos->crearPedido($contacto, $this->productosDe($datos), $datos['nombre_entrega'] ?? null, $datos['punto_entrega'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
        Auditoria::deModelo('pedido.creado', 'pedido', $venta, "Creó el pedido #{$venta->id} para {$contacto->nombre_visible} por ".$this->dinero($venta->monto_total).': '.Pedidos::resumenProductos($venta->items_live).'.');

        $aviso = "Pedido #{$venta->id} creado por ".$this->dinero($venta->monto_total).'.';
        if ($this->pedidos->usarQrDelChat($venta)) {
            $venta->refresh();
            $aviso .= ' Se usó el QR que ya le enviaste por el chat, sin enviarle otro'
                .(filled($venta->url_comprobante) ? ', y se guardó el comprobante que mandó después.' : '.');
        } elseif ($request->boolean('enviar_qr')) {
            $aviso .= ' '.$this->enviarQrManual($venta, $request->user()->id);
        }

        return response()->json(['pedido' => $venta->id, 'aviso' => $aviso]);
    }

    /** Fixes an order: products, prices and screenshots (while it waits for payment), name and pickup point. */
    public function pedidoEditar(Request $request, int $id)
    {
        $venta = Venta::with(['qr', 'contactoWhatsapp'])->findOrFail($id);
        $datos = $this->validarPedido($request, false);
        $antes = $this->fotoParaAuditoria($venta);

        try {
            $cambioTotal = $this->pedidos->editarPedido($venta, isset($datos['productos']) ? $this->productosDe($datos) : null,
                $datos['nombre_entrega'] ?? null, $datos['punto_entrega'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $venta->refresh();
        $cambios = Auditoria::diferencias($antes, $this->fotoParaAuditoria($venta), self::CAMPOS_PEDIDO, ['total' => 'dinero']);
        if ($cambios !== []) {
            Auditoria::deModelo('pedido.editado', 'pedido', $venta, "Editó el pedido #{$id}.", $cambios);
        }
        $aviso = "Pedido #{$id} guardado".($cambioTotal ? ': ahora el total es '.$this->dinero($venta->monto_total) : '').'.';
        if ($cambioTotal && $venta->estado === 'pendiente') {
            $aviso .= $request->boolean('enviar_qr')
                ? ' '.$this->enviarQrManual($venta, $request->user()->id)
                : ' Todavía no se le envió el QR del nuevo total.';
        }

        return response()->json(['pedido' => $venta->id, 'aviso' => $aviso]);
    }

    /** The order the bot could not register is dismissed. */
    public function descartarPedidoPorRevisar(int $id)
    {
        $contacto = WhatsappContacto::findOrFail($id);
        $porRevisar = $contacto->pedido_por_revisar;
        $contacto->update(['pedido_por_revisar' => null]);
        if ($porRevisar) {
            Auditoria::deModelo('chat.pedido_descartado', 'chat', $contacto, "Descartó el pedido que el bot dejó por revisar en el chat de {$contacto->nombre_visible}: "
                .Pedidos::resumenProductos($porRevisar['productos'] ?? []).'.');
        }

        return response()->json(['ok' => true]);
    }

    private function validarPedido(Request $request, bool $conProductos): array
    {
        $maximo = max(1, (int) config('chatbot.live.cantidad_maxima'));

        return $request->validate([
            'productos' => ($conProductos ? 'required' : 'nullable').'|array|min:1|max:20',
            'productos.*.descripcion' => 'nullable|string|max:120',
            'productos.*.precio' => 'required|numeric|min:0.01|max:100000',
            'productos.*.cantidad' => "required|integer|min:1|max:{$maximo}",
            'productos.*.imagen' => 'nullable|integer',
            'productos.*.foto' => 'nullable|string|max:255',
            'nombre_entrega' => 'nullable|string|max:150',
            'punto_entrega' => 'nullable|string|max:255',
            'enviar_qr' => 'nullable|boolean',
        ], [
            'productos.required' => 'Agrega al menos un producto.',
            'productos.min' => 'Agrega al menos un producto.',
            'productos.max' => 'Un pedido puede tener hasta 20 productos.',
            'productos.*.precio.required' => 'Falta el precio de un producto.',
            'productos.*.precio.numeric' => 'Cada precio tiene que ser un número, por ejemplo 35 o 35.50.',
            'productos.*.precio.min' => 'Cada precio tiene que ser mayor a 0.',
            'productos.*.cantidad.*' => "La cantidad de cada producto va de 1 a {$maximo}.",
        ]);
    }

    private function productosDe(array $datos): array
    {
        return collect($datos['productos'] ?? [])->map(fn ($p) => [
            'descripcion' => trim((string) ($p['descripcion'] ?? '')) ?: 'Producto del live',
            'precio' => $p['precio'],
            'cantidad' => (int) $p['cantidad'],
            'imagen' => $p['imagen'] ?? null,
            'foto' => $p['foto'] ?? null,
        ])->all();
    }

    private function enviarQrManual(Venta $venta, int $idAdmin): string
    {
        if (! $venta->contactoWhatsapp?->ventana_abierta) {
            return 'No se le envió el QR: pasaron más de 24 horas desde su último mensaje.';
        }
        // The open-amount QR the customer has works for any total: only the new amount goes.
        if ($venta->qr && $this->pedidos->esMontoLibre($venta->qr)) {
            return $this->pedidos->avisarNuevoTotal($venta, 'humano', $idAdmin)
                ? 'Ya tenía el QR de monto libre: se le escribió el nuevo total ('.$this->dinero($venta->saldo).'), sin enviarle otro QR.'
                : 'WhatsApp no dejó enviarle el nuevo total: escríbeselo desde el chat.';
        }

        return match ($this->pedidos->enviarQrDelPedido($venta, 'humano', $idAdmin)) {
            'exacto' => 'Se le envió el QR de '.$this->dinero($venta->saldo).'.',
            'libre' => 'Se le envió el QR de monto libre, con el total ('.$this->dinero($venta->saldo).') en el texto.',
            'fallido' => 'WhatsApp no dejó enviar el QR: intenta de nuevo desde Pedidos.',
            default => 'No hay un QR de '.$this->dinero($venta->saldo).' ni de monto libre: súbelo desde Pedidos para enviárselo.',
        };
    }

    /** What the order form needs to fix an order, with each screenshot's message, so it can be kept or changed. */
    private function edicionPedido(Venta $v): array
    {
        $items = collect($v->items_live ?? []);
        $rutas = $items->pluck('imagen')->filter()->unique()->values();
        $mensajes = $rutas->isEmpty() || ! $v->id_contacto_whatsapp ? collect()
            : WhatsappMensaje::where('id_contacto', $v->id_contacto_whatsapp)->whereIn('direccion', ['entrante', 'saliente'])->whereIn('url_media', $rutas)->pluck('id', 'url_media');

        return [
            'id' => $v->id,
            'id_contacto' => $v->id_contacto_whatsapp,
            'estado' => $v->estado,
            'total' => (float) $v->monto_total,
            'pagado' => (float) $v->monto_pagado,
            'tiene_qr' => (bool) $v->id_qr,
            'qr_libre' => $v->qr && $this->pedidos->esMontoLibre($v->qr),
            'nombre_entrega' => $v->nombre_entrega,
            'punto_entrega' => $v->punto_entrega,
            // Products can change only while the order waits for payment.
            'productos_editables' => $v->estado === 'pendiente' && $v->id_contacto_whatsapp !== null,
            'productos' => $items->map(fn ($i) => [
                'descripcion' => $i['descripcion'] ?? '',
                'cantidad' => (int) ($i['cantidad'] ?? 1),
                'precio' => (float) ($i['precio'] ?? 0),
                'imagen' => $mensajes[$i['imagen'] ?? ''] ?? null,
                // A photo uploaded to the order (not from the chat) keeps its path.
                'foto' => str_starts_with((string) ($i['imagen'] ?? ''), Pedidos::CARPETA_FOTOS.'/') ? $i['imagen'] : null,
                'url' => filled($i['imagen'] ?? null) ? Storage::disk('public')->url($i['imagen']) : null,
            ])->values()->all(),
        ];
    }

    private function pedirResto(Venta $venta, string $antes = ''): RedirectResponse
    {
        try {
            $resultado = $this->pedidos->pedirSaldo($venta);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['pedido' => $e->getMessage()]);
        }
        if ($resultado !== 'cerrada') {
            Auditoria::deModelo('pedido.pedir_resto', 'pedido', $venta, "Pidió al bot que le cobre el resto (".$this->dinero($venta->saldo).") del pedido #{$venta->id}.");
        }

        $antes = $antes !== '' ? $antes.' ' : '';

        return match ($resultado) {
            'cerrada' => back()->with($antes !== '' ? ['status' => trim($antes)] : [])->withErrors(['pedido' => 'No se pudo pedir el resto: pasaron más de 24 horas desde el último mensaje del cliente, o WhatsApp lo rechazó.']),
            'sin_qr' => back()->with('status', $antes.'Se le pidió el resto al cliente. No hay un QR de '.$this->dinero($venta->saldo).' ni de monto libre: envíale uno desde aquí.'),
            default => back()->with('status', $antes.'Se le pidió el resto al cliente con el QR de '.$this->dinero($venta->saldo).'.'),
        };
    }

    /** @return array{0: string, 1: string, 2: string} the tab, the name searched and the order number searched (digits only) */
    private function filtroPedidos(Request $request): array
    {
        $estado = $request->string('estado', 'por_cobrar')->toString();
        $estado = self::PESTANAS_ANTIGUAS[$estado] ?? $estado;
        if (! in_array($estado, [...self::PESTANAS_PEDIDOS, 'todos'], true)) {
            $estado = 'por_cobrar';
        }

        return [$estado, trim($request->string('q')->toString()), preg_replace('/\D/', '', $request->string('pedido')->toString())];
    }

    /**
     * WhatsApp orders of a tab. A search looks in every tab: the order number finds that exact order,
     * and the name looks only at names (WhatsApp profile, contact and the name given for the delivery).
     */
    private function consultaPedidos(string $estado, string $q, string $numero = '')
    {
        $consulta = Venta::query()->where('origen', 'whatsapp');

        if ($numero !== '' || $q !== '') {
            if ($numero !== '') {
                $consulta->whereKey((int) $numero);
            }
            if ($q !== '') {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
                $consulta->where(fn ($w) => $w->where('nombre_entrega', 'like', $like)
                    ->orWhereHas('contactoWhatsapp', fn ($c) => $c->where('nombre', 'like', $like)->orWhere('nombre_perfil', 'like', $like)));
            }

            return $consulta;
        }

        return match ($estado) {
            'por_cobrar' => $consulta->where('estado', 'pendiente'),
            'por_entregar' => $consulta->where('estado', 'pagado')->whereNull('entregado_at'),
            'entregados' => $consulta->where('estado', 'pagado')->whereNotNull('entregado_at'),
            'cancelados' => $consulta->where('estado', 'cancelado'),
            default => $consulta,
        };
    }

    /** How many orders each tab has, and exactly how much money is still owed. */
    private function conteosPedidos(): array
    {
        $fila = Venta::where('origen', 'whatsapp')->selectRaw("
            SUM(CASE WHEN estado = 'pendiente' THEN 1 ELSE 0 END) AS por_cobrar,
            SUM(CASE WHEN estado = 'pendiente' AND monto_pagado > 0 THEN 1 ELSE 0 END) AS parciales,
            SUM(CASE WHEN estado = 'pendiente' THEN monto_total - monto_pagado ELSE 0 END) AS deuda,
            SUM(CASE WHEN estado = 'pagado' AND entregado_at IS NULL THEN 1 ELSE 0 END) AS por_entregar,
            SUM(CASE WHEN estado = 'pagado' AND entregado_at IS NOT NULL THEN 1 ELSE 0 END) AS entregados,
            SUM(CASE WHEN estado = 'cancelado' THEN 1 ELSE 0 END) AS cancelados
        ")->first();

        return [
            'por_cobrar' => (int) $fila->por_cobrar,
            'parciales' => (int) $fila->parciales,
            'deuda' => round((float) $fila->deuda, 2),
            'por_entregar' => (int) $fila->por_entregar,
            'entregados' => (int) $fila->entregados,
            'cancelados' => (int) $fila->cancelados,
        ];
    }

    /** What goes on a printed label. */
    /** What goes on a printed label: who, where and how much. Products are left out (they rarely have a name). */
    private function etiqueta(Venta $v): array
    {
        $wa = $v->contactoWhatsapp?->wa_id;

        return [
            'id' => $v->id,
            'nombre' => $v->nombre_entrega ?: $v->contactoWhatsapp?->nombre_visible ?: 'Sin nombre',
            'sin_nombre_entrega' => blank($v->nombre_entrega),
            // Bolivian numbers without the country code (591).
            'telefono' => $wa ? (str_starts_with($wa, '591') && strlen($wa) > 8 ? substr($wa, 3) : '+'.$wa) : null,
            'punto' => $v->punto_entrega,
            'total' => $this->dinero($v->monto_total),
            'falta' => $v->estado === 'pendiente' && $v->saldo > 0 && (float) $v->monto_pagado > 0 ? $this->dinero($v->saldo) : null,
            // The label makes its letters smaller to fit it; only a very long note gets cut there.
            'nota' => $v->nota_interna ? Str::limit($v->nota_interna, 160) : null,
        ];
    }

    private function dinero(float|string|null $monto): string
    {
        return config('chatbot.moneda').' '.number_format((float) $monto, 2);
    }

    public function pedidoCancelar(int $id)
    {
        try {
            $venta = Venta::findOrFail($id);
            $this->pedidos->cancelar($venta);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['pedido' => $e->getMessage()]);
        }
        Auditoria::deModelo('pedido.cancelado', 'pedido', $venta, "Canceló el pedido #{$id} (".$this->dinero($venta->monto_total).').');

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
        Auditoria::deModelo($venta->entregado_at ? 'pedido.entregado' : 'pedido.entrega_deshecha', 'pedido', $venta, $venta->entregado_at
            ? "Marcó como entregado el pedido #{$id}."
            : "Deshizo la entrega del pedido #{$id}: vuelve a estar por entregar.");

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
                'monto' => $venta->saldo,
                'url_imagen' => $this->guardarQr($datos['imagen']),
                'descripcion' => 'Pedido #'.$venta->id,
                'reutilizable' => false,
            ])
            : QrCobro::findOrFail($datos['id_qr']);

        if (! $this->pedidos->esMontoLibre($qr) && round((float) $qr->monto, 2) !== $venta->saldo) {
            return back()->withErrors(['pedido' => 'El QR es de '.$qr->monto.' y se deben '.$venta->saldo.'. Usa un QR del mismo monto.']);
        }

        $enviado = $this->pedidos->enviarQr($venta, $qr, 'humano', $request->user()->id);
        Auditoria::deModelo('pedido.qr_enviado', 'pedido', $venta, ($enviado ? 'Envió' : 'Asignó (WhatsApp no lo envió)')." el QR ".($this->pedidos->esMontoLibre($qr) ? 'de monto libre' : 'de '.$this->dinero($qr->monto))." del pedido #{$venta->id}.");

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
        $qr = QrCobro::create([
            'monto' => $libre ? 0 : round((float) $datos['monto'], 2),
            'url_imagen' => $this->guardarQr($datos['imagen']),
            'descripcion' => $datos['descripcion'] ?? null,
            'reutilizable' => $libre || $request->boolean('reutilizable'),
        ]);
        Auditoria::deModelo('qr.creado', 'qr', $qr, 'Subió un QR '.($libre ? 'de monto libre' : 'de '.$this->dinero($qr->monto)).($qr->descripcion ? " ({$qr->descripcion})" : '').'.');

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
        Auditoria::deModelo('qr.eliminado', 'qr', $qr, 'Eliminó el QR #'.$qr->id.' '.($this->pedidos->esMontoLibre($qr) ? 'de monto libre' : 'de '.$this->dinero($qr->monto)).'.');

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
        $reglas['chatbot_precio_minimo'] = 'nullable|numeric|min:0|max:100000';
        $reglas['chatbot_precio_maximo'] = 'nullable|numeric|min:0|max:100000';
        $reglas['chatbot_aviso_ventana'] = 'nullable|in:0,1';
        $reglas['chatbot_proveedor'] = 'nullable|in:claude,local';
        $reglas['chatbot_respaldo'] = 'nullable|in:0,1';
        $reglas['chatbot_leer_imagenes'] = 'nullable|in:0,1';
        $reglas['chatbot_leer_comprobantes'] = 'nullable|in:0,1';
        $reglas['chatbot_local_modelo'] = ['nullable', 'max:100', 'regex:/^[\w.\-:\/]+$/'];

        $datos = $request->validate($reglas);
        $nuevos = collect($datos)->map(fn ($v) => (string) ($v ?? ''))->all();
        $guardados = Ajustes::todos();
        $antes = collect($nuevos)->mapWithKeys(fn ($v, $clave) => [$clave => $guardados[$clave] ?? ''])->all();
        Ajuste::guardar($nuevos);
        $etiquetas = collect($nuevos)->keys()->mapWithKeys(fn ($clave) => [$clave => self::ETIQUETAS_AJUSTES[$clave] ?? $clave])->all();
        $cambios = Auditoria::diferencias($antes, $nuevos, $etiquetas);
        if ($cambios !== []) {
            Auditoria::registrar('ajustes.guardados', 'ajustes', null, 'Cambió la información del bot: '.collect($cambios)->pluck('campo')->implode(', ').'.', $cambios);
        }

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
            ->addSelect(['ultimo_id' => WhatsappMensaje::selectRaw('MAX(id)')->whereColumn('id_contacto', 'whatsapp_contactos.id')->where('direccion', '!=', WhatsappMensaje::INTERNO)])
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
                'cerrado' => $c->cerrado_at !== null,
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
            'contacto' => $fresco->only(['id', 'wa_id', 'nombre', 'nombre_perfil', 'notas', 'modo', 'aprobacion', 'motivo_humano', 'nombre_visible', 'ventana_abierta', 'ultimo_entrante_at', 'pedido_por_revisar'])
                + ['archivado' => $fresco->archivado_at !== null, 'fijado' => $fresco->fijado_at !== null, 'cerrado' => $fresco->cerrado_at !== null, 'total_mensajes' => $contacto->mensajes()->count()],
            // Why the bot would not answer this chat on its own right now (null: it would).
            'pausa_bot' => $this->control->motivoParaNoResponder($fresco),
            'mensajes' => $mensajes->map(fn ($m) => $this->fichaMensaje($m))->values()->all(),
            'hay_anteriores' => $despues > 0 ? null : ($primero !== null && $contacto->mensajes()->where('id', '<', $primero)->exists()),
            'pedidos' => $contacto->ventas()->latest('id')->limit(5)->get()
                ->map(fn (Venta $v) => $v->only(['id', 'estado', 'monto_total', 'monto_pagado', 'id_qr', 'created_at']) + ['edicion' => $this->edicionPedido($v)])->all(),
            'servidor_at' => now()->toIso8601String(),
        ];
    }

    private function fichaPedido(Venta $v): array
    {
        return [
            'id' => $v->id,
            'estado' => $v->estado,
            'total' => (float) $v->monto_total,
            'pagado' => (float) $v->monto_pagado,
            'saldo' => $v->saldo,
            'pagos' => $this->pagosDe($v),
            'nota' => $v->nota_interna,
            'observaciones' => $v->observaciones,
            'comprobante' => $v->url_comprobante ? Storage::disk('public')->url($v->url_comprobante) : null,
            // What the bot read on this same receipt, as a help for whoever verifies the payment.
            'lectura' => filled($v->url_comprobante) && ($v->lectura_comprobante['ruta'] ?? null) === $v->url_comprobante
                ? collect($v->lectura_comprobante)->only(['monto', 'fecha', 'cuadra', 'problemas'])->all()
                : null,
            'fecha' => $v->created_at?->toIso8601String(),
            'contacto' => $v->contactoWhatsapp ? [
                'id' => $v->contactoWhatsapp->id,
                'nombre' => $v->contactoWhatsapp->nombre_visible,
                'wa_id' => $v->contactoWhatsapp->wa_id,
                'ultimo_entrante_at' => $v->contactoWhatsapp->ultimo_entrante_at?->toIso8601String(),
                'atiende' => $v->contactoWhatsapp->modo === 'humano' ? 'persona' : 'bot',
            ] : null,
            'qr' => $v->qr ? ['id' => $v->qr->id, 'url' => $v->qr->url_publica, 'monto' => (float) $v->qr->monto] : null,
            'qrs_disponibles' => QrCobro::where('estado', 'disponible')->whereIn('monto', [$v->saldo, 0])->orderByDesc('monto')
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
            'edicion' => $this->edicionPedido($v),
            'productos' => $v->detallesVentas->map(fn ($d) => [
                'nombre' => $d->variante?->producto?->nombre ?? 'Variante '.$d->id_variante,
                'sku' => $d->variante?->sku,
                'cantidad' => $d->cantidad,
                'subtotal' => (float) $d->subtotal,
            ])->all(),
        ];
    }

    /** Each payment that arrived, with its receipt and who checked it. */
    private function pagosDe(Venta $v): array
    {
        $pagos = collect($v->pagos ?? []);
        $nombres = Cliente::whereIn('id', $pagos->pluck('por')->filter()->unique())->pluck('nombre', 'id');

        return $pagos->map(fn ($p) => [
            'monto' => (float) $p['monto'],
            'fecha' => $p['fecha'] ?? null,
            'por' => $nombres[$p['por'] ?? 0] ?? null,
            'comprobante' => filled($p['comprobante'] ?? null) ? Storage::disk('public')->url($p['comprobante']) : null,
        ])->all();
    }

    private function validarContacto(Request $request): array
    {
        return $request->validate([
            'nombre' => 'nullable|string|max:120',
            'notas' => 'nullable|string|max:2000',
        ]);
    }

    /** Payment QRs keep their original PNG/JPG format, because WhatsApp does not send WebP images. */
    /** The payment QR whose image is this same file, when the team sends the QR as a photo. */
    private function qrConLaMismaImagen(string $ruta): ?QrCobro
    {
        $disco = Storage::disk('public');
        $hash = $disco->exists($ruta) ? hash('sha256', $disco->get($ruta)) : null;

        return $hash ? QrCobro::all()->first(fn (QrCobro $qr) => $disco->exists($qr->url_imagen) && hash('sha256', $disco->get($qr->url_imagen)) === $hash) : null;
    }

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
