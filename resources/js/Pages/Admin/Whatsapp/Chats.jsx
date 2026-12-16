import { Link, router, useForm } from '@inertiajs/react';
import axios from 'axios';
import { useEffect, useRef, useState } from 'react';
import WhatsappLayout, { boton, botonSuave, dinero, fecha, input, tarjeta, Ventana } from '@/Components/Admin/Whatsapp';

const estadosMensaje = { pendiente: '…', enviado: '✓', entregado: '✓✓', leido: '✓✓', fallido: '!' };

function AvisoConfiguracion({ configuracion }) {
    const faltan = [
        !configuracion.whatsapp_token && 'WHATSAPP_TOKEN',
        !configuracion.whatsapp_phone_number_id && 'WHATSAPP_PHONE_NUMBER_ID',
        !configuracion.whatsapp_app_secret && 'WHATSAPP_APP_SECRET',
        !configuracion.anthropic_api_key && 'ANTHROPIC_API_KEY',
    ].filter(Boolean);
    if (faltan.length === 0 && configuracion.activo) return null;

    return (
        <div className="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            {faltan.length > 0 ? <>Faltan datos en el archivo .env del servidor: {faltan.join(', ')}. </> : null}
            {!configuracion.activo && 'El asistente está apagado (CHATBOT_ACTIVO=false): los mensajes se guardan pero nadie responde automáticamente. '}
            <Link href="/admin/whatsapp/ajustes" className="underline underline-offset-4">Ver cómo configurarlo</Link>
        </div>
    );
}

function ElegirModelo({ configuracion }) {
    const actual = configuracion.proveedor;
    const elegir = (proveedor) => proveedor !== actual && router.post('/admin/whatsapp/proveedor', { proveedor }, { preserveScroll: true });
    const opciones = [
        { clave: 'claude', texto: 'Claude', falta: !configuracion.anthropic_api_key && 'Falta ANTHROPIC_API_KEY en el servidor.' },
        { clave: 'local', texto: `Modelo local`, falta: !configuracion.local_url && 'Falta CHATBOT_LOCAL_URL: mira la guía del modelo local en Información del bot.' },
    ];

    return (
        <div className="flex items-center gap-2">
            <span className="text-xs text-joya-gray">Responde:</span>
            <div className="flex rounded-full border border-joya-border p-0.5" role="radiogroup" aria-label="Modelo que responde">
                {opciones.map((o) => (
                    <button
                        key={o.clave}
                        type="button"
                        role="radio"
                        aria-checked={actual === o.clave}
                        onClick={() => elegir(o.clave)}
                        disabled={Boolean(o.falta) && actual !== o.clave}
                        title={o.falta || (o.clave === 'local' ? configuracion.local_modelo : configuracion.modelo)}
                        className={`rounded-full px-3 py-1 text-xs transition-colors disabled:opacity-40 ${actual === o.clave ? 'bg-vino text-white' : 'text-joya-gray hover:text-vino'}`}
                    >
                        {o.texto}
                    </button>
                ))}
            </div>
        </div>
    );
}

function ControlBot({ configuracion }) {
    const encendido = configuracion.encendido;
    const cambiar = () => router.post('/admin/whatsapp/encendido', { activo: !encendido }, { preserveScroll: true });
    let detalle = 'Responde solo los chats aprobados.';
    if (!configuracion.activo) detalle = 'Apagado en el servidor (CHATBOT_ACTIVO=false).';
    else if (!encendido) detalle = 'Los mensajes se guardan, pero el bot no responde ninguno.';
    else if (configuracion.limite_global) detalle = configuracion.limite_global;
    else if (!configuracion.dentro_de_horario) detalle = 'Fuera del horario de respuesta: responde solo si presionas "Responder con el bot".';

    return (
        <div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-joya-border bg-white px-4 py-3">
            <div className="text-sm">
                <span className="font-medium text-tinta">Respuestas del bot: </span>
                <span className={encendido ? 'text-emerald-700' : 'text-red-700'}>{encendido ? 'encendidas' : 'apagadas'}</span>
                <span className="ml-2 text-xs text-joya-gray">{detalle}</span>
            </div>
            <div className="flex flex-wrap items-center gap-3">
                <ElegirModelo configuracion={configuracion} />
                <Link href="/admin/whatsapp/ajustes" className="text-xs text-joya-gray underline underline-offset-4 hover:text-vino">
                    Horario y límites
                </Link>
                <button
                    type="button"
                    role="switch"
                    aria-checked={encendido}
                    aria-label="Encender o apagar las respuestas del bot"
                    disabled={!configuracion.activo}
                    onClick={cambiar}
                    className={`relative h-6 w-11 rounded-full transition-colors disabled:opacity-40 ${encendido ? 'bg-emerald-500' : 'bg-gray-300'}`}
                >
                    <span className={`absolute top-0.5 h-5 w-5 rounded-full bg-white shadow transition-all ${encendido ? 'left-[22px]' : 'left-0.5'}`} />
                </button>
            </div>
        </div>
    );
}

function ListaChats({ contactos, seleccionadoId, filtro }) {
    const [q, setQ] = useState(filtro ?? '');

    return (
        <aside className={`${tarjeta} flex h-[calc(100vh-15rem)] min-h-[420px] flex-col overflow-hidden`}>
            <form
                className="border-b border-joya-border p-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    router.get('/admin/whatsapp', { q, c: seleccionadoId || undefined }, { preserveState: true });
                }}
            >
                <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Buscar nombre o número" className={input} />
            </form>
            <ul className="flex-1 divide-y divide-joya-border overflow-y-auto">
                {contactos.length === 0 && <li className="p-6 text-center text-sm text-joya-gray">Todavía no hay chats. Aparecerán cuando alguien escriba al número de WhatsApp.</li>}
                {contactos.map((c) => (
                    <li key={c.id}>
                        <Link
                            href={`/admin/whatsapp?c=${c.id}${filtro ? `&q=${encodeURIComponent(filtro)}` : ''}`}
                            preserveScroll
                            className={`block px-4 py-3 transition-colors ${seleccionadoId === c.id ? 'bg-rosa/40' : 'hover:bg-humo'}`}
                        >
                            <div className="flex items-center justify-between gap-2">
                                <span className="truncate text-sm font-medium text-tinta">{c.nombre}</span>
                                <span className="shrink-0 text-[11px] text-joya-gray">{fecha(c.ultimo_mensaje_at)}</span>
                            </div>
                            <div className="mt-0.5 flex items-center justify-between gap-2">
                                <span className="truncate text-xs text-joya-gray">{c.ultimo_texto || ' '}</span>
                                {c.no_leidos > 0 && <span className="grid h-5 min-w-5 place-items-center rounded-full bg-vino px-1.5 text-[11px] text-white">{c.no_leidos}</span>}
                            </div>
                            <div className="mt-1 flex flex-wrap gap-1">
                                {c.aprobacion === 'pendiente' && <span className="rounded-full bg-violet-100 px-2 py-0.5 text-[10px] uppercase tracking-wider text-violet-800">Por aprobar</span>}
                                {c.aprobacion === 'bloqueado' && <span className="rounded-full bg-gray-200 px-2 py-0.5 text-[10px] uppercase tracking-wider text-gray-600">Ignorado</span>}
                                {c.aprobacion !== 'aprobado' ? null : c.modo === 'humano' ? (
                                    <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] uppercase tracking-wider text-amber-800">Persona</span>
                                ) : (
                                    <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] uppercase tracking-wider text-emerald-700">Bot</span>
                                )}
                                {c.pedidos_pendientes > 0 && <span className="rounded-full bg-sky-50 px-2 py-0.5 text-[10px] uppercase tracking-wider text-sky-700">Pedido pendiente</span>}
                                <Ventana desde={c.ultimo_entrante_at} compacto soloSiQuedaPoco />
                            </div>
                        </Link>
                    </li>
                ))}
            </ul>
        </aside>
    );
}

function Burbuja({ m }) {
    const entrante = m.direccion === 'entrante';
    const color = entrante ? 'bg-white border border-joya-border' : m.autor === 'bot' ? 'bg-emerald-50 border border-emerald-100' : 'bg-rosa/60 border border-rosa';
    const quien = entrante ? null : m.autor === 'bot' ? 'Bot' : m.admin || 'Equipo';

    return (
        <div className={`flex ${entrante ? 'justify-start' : 'justify-end'}`}>
            <div className={`max-w-[80%] rounded-2xl px-3.5 py-2 text-sm ${color}`}>
                {quien && <div className="mb-0.5 text-[10px] uppercase tracking-wider text-joya-gray">{quien}</div>}
                {m.url && m.tipo === 'imagen' && (
                    <a href={m.url} target="_blank" rel="noreferrer">
                        <img src={m.url} alt="" className="mb-1 max-h-64 rounded-lg" />
                    </a>
                )}
                {m.url && m.tipo !== 'imagen' && (
                    <a href={m.url} target="_blank" rel="noreferrer" className="mb-1 block text-vino underline">
                        Abrir archivo
                    </a>
                )}
                {m.texto && <div className="whitespace-pre-wrap break-words">{m.texto}</div>}
                {!m.texto && !m.url && <div className="italic text-joya-gray">[{m.tipo}]</div>}
                <div className="mt-1 flex items-center justify-end gap-1 text-[10px] text-joya-gray">
                    {fecha(m.fecha)}
                    {!entrante && <span className={m.estado === 'leido' ? 'text-sky-600' : m.estado === 'fallido' ? 'text-red-600' : ''}>{estadosMensaje[m.estado] ?? ''}</span>}
                </div>
                {m.estado === 'fallido' && m.error && <div className="mt-1 text-[11px] text-red-600">{m.error}</div>}
            </div>
        </div>
    );
}

function Conversacion({ inicial }) {
    const [datos, setDatos] = useState(inicial);
    const fin = useRef(null);
    const archivo = useRef(null);
    const form = useForm({ texto: '', imagen: null });
    const { contacto, mensajes, pedidos } = datos;

    useEffect(() => setDatos(inicial), [inicial]);

    // New messages every 4 seconds while the chat is open.
    useEffect(() => {
        const timer = setInterval(async () => {
            const ultimo = datos.mensajes.at(-1)?.id ?? 0;
            try {
                const { data } = await axios.get(`/admin/whatsapp/chats/${contacto.id}/mensajes`, { params: { despues: ultimo } });
                setDatos((prev) => {
                    const ids = new Set(prev.mensajes.map((m) => m.id));
                    const nuevos = data.mensajes.filter((m) => !ids.has(m.id));
                    // Delivery ticks change on messages we already have.
                    const actualizados = prev.mensajes.map((m) => data.mensajes.find((n) => n.id === m.id) ?? m);
                    return { ...prev, contacto: data.contacto, pedidos: data.pedidos, pausa_bot: data.pausa_bot, mensajes: [...actualizados, ...nuevos] };
                });
            } catch {
                // Try again on the next tick.
            }
        }, 4000);
        return () => clearInterval(timer);
    }, [contacto.id, datos.mensajes]);

    useEffect(() => {
        fin.current?.scrollIntoView({ block: 'end', inline: 'nearest' });
    }, [mensajes.length]);

    const enviar = (e) => {
        e.preventDefault();
        form.post(`/admin/whatsapp/chats/${contacto.id}/mensajes`, {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                form.reset();
                if (archivo.current) archivo.current.value = '';
            },
        });
    };

    const cambiarModo = (modo) => router.post(`/admin/whatsapp/chats/${contacto.id}/modo`, { modo }, { preserveScroll: true });
    const cambiarAprobacion = (aprobacion) => router.post(`/admin/whatsapp/chats/${contacto.id}/aprobacion`, { aprobacion }, { preserveScroll: true });
    const responderConBot = () => router.post(`/admin/whatsapp/chats/${contacto.id}/responder`, {}, { preserveScroll: true });
    const esperaRespuesta = contacto.ventana_abierta && mensajes.at(-1)?.direccion === 'entrante';

    return (
        <section className={`${tarjeta} flex h-[calc(100vh-15rem)] min-h-[420px] flex-col overflow-hidden`}>
            <header className="flex flex-wrap items-center justify-between gap-3 border-b border-joya-border px-5 py-3">
                <div>
                    <div className="text-base font-medium text-tinta">{contacto.nombre_visible}</div>
                    <div className="text-xs text-joya-gray">
                        +{contacto.wa_id}
                        {contacto.nombre_perfil && contacto.nombre_perfil !== contacto.nombre_visible && <> · en WhatsApp: {contacto.nombre_perfil}</>}
                    </div>
                    <div className="mt-1">
                        <Ventana desde={contacto.ultimo_entrante_at} />
                    </div>
                </div>
                <div className="flex flex-wrap gap-2">
                    {contacto.aprobacion === 'aprobado' && esperaRespuesta && (
                        <button onClick={responderConBot} className={botonSuave} title="Claude responde el último mensaje ahora, aunque esté fuera de horario">
                            Responder con el bot
                        </button>
                    )}
                    {contacto.aprobacion === 'aprobado' &&
                        (contacto.modo === 'bot' ? (
                            <button onClick={() => cambiarModo('humano')} className={botonSuave}>
                                Tomar el control
                            </button>
                        ) : (
                            <button onClick={() => cambiarModo('bot')} className={botonSuave}>
                                Devolver al bot
                            </button>
                        ))}
                </div>
            </header>

            {contacto.aprobacion === 'pendiente' && (
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-violet-200 bg-violet-50 px-5 py-3 text-sm text-violet-900">
                    <span>Chat nuevo. Claude no responde hasta que lo apruebes. Revisa que sea un cliente real.</span>
                    <span className="flex gap-2">
                        <button onClick={() => cambiarAprobacion('aprobado')} className={boton}>
                            Aprobar y que responda el bot
                        </button>
                        <button onClick={() => cambiarAprobacion('bloqueado')} className={botonSuave}>
                            Ignorar
                        </button>
                    </span>
                </div>
            )}

            {contacto.aprobacion === 'bloqueado' && (
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-joya-border bg-humo px-5 py-2 text-xs text-joya-gray">
                    <span>Chat ignorado: Claude nunca le responde. Puedes responder tú a mano.</span>
                    <button onClick={() => cambiarAprobacion('pendiente')} className="text-vino underline underline-offset-4">
                        Dejar de ignorar
                    </button>
                </div>
            )}

            {contacto.aprobacion === 'aprobado' && contacto.modo === 'bot' && datos.pausa_bot && (
                <div className="border-b border-sky-200 bg-sky-50 px-5 py-2 text-xs text-sky-800">El bot no responde solo ahora: {datos.pausa_bot}</div>
            )}

            {contacto.aprobacion === 'aprobado' && contacto.modo === 'humano' && (
                <div className="border-b border-amber-200 bg-amber-50 px-5 py-2 text-xs text-amber-800">
                    Atiende una persona: el bot no responde este chat.{contacto.motivo_humano && <> Motivo: {contacto.motivo_humano}</>}
                </div>
            )}

            {pedidos?.length > 0 && (
                <div className="flex flex-wrap gap-2 border-b border-joya-border px-5 py-2 text-xs">
                    {pedidos.map((p) => (
                        <Link key={p.id} href={`/admin/whatsapp/pedidos?estado=${p.estado}`} className="rounded-full bg-humo px-2.5 py-1 text-joya-gray hover:text-vino">
                            #{p.id} · {dinero(p.monto_total)} · {p.estado}
                            {p.estado === 'pendiente' && !p.id_qr && ' · sin QR'}
                        </Link>
                    ))}
                </div>
            )}

            <div className="flex-1 space-y-2 overflow-y-auto bg-humo/60 px-4 py-4">
                {mensajes.map((m) => (
                    <Burbuja key={m.id} m={m} />
                ))}
                <div ref={fin} />
            </div>

            {contacto.ventana_abierta ? (
                <form onSubmit={enviar} className="border-t border-joya-border p-3">
                    {form.data.imagen && (
                        <div className="mb-2 text-xs text-joya-gray">
                            Imagen: {form.data.imagen.name}{' '}
                            <button type="button" className="text-vino underline" onClick={() => form.setData('imagen', null)}>
                                quitar
                            </button>
                        </div>
                    )}
                    <div className="flex items-end gap-2">
                        <textarea
                            rows={2}
                            value={form.data.texto}
                            onChange={(e) => form.setData('texto', e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter' && !e.shiftKey) enviar(e);
                            }}
                            placeholder={contacto.modo === 'bot' ? 'Escribe para responder tú. Al enviar, tomas el control del chat.' : 'Escribe una respuesta'}
                            className={`${input} resize-none`}
                        />
                        <label className="cursor-pointer rounded-full border border-joya-border px-3 py-2.5 text-sm text-joya-gray hover:text-vino" title="Adjuntar imagen JPG o PNG">
                            📎
                            <input ref={archivo} type="file" accept="image/png,image/jpeg" className="hidden" onChange={(e) => form.setData('imagen', e.target.files[0] ?? null)} />
                        </label>
                        <button disabled={form.processing || (!form.data.texto.trim() && !form.data.imagen)} className={boton}>
                            Enviar
                        </button>
                    </div>
                </form>
            ) : (
                <div className="border-t border-joya-border bg-humo px-5 py-3 text-xs text-joya-gray">
                    Pasaron más de 24 horas desde el último mensaje del cliente, y WhatsApp no deja escribirle hasta que vuelva a escribir.
                </div>
            )}
        </section>
    );
}

export default function Chats({ contactos: iniciales, seleccionado, filtro, configuracion }) {
    const [contactos, setContactos] = useState(iniciales);
    useEffect(() => setContactos(iniciales), [iniciales]);

    // Refresh the chat list every 8 seconds.
    useEffect(() => {
        const timer = setInterval(async () => {
            try {
                const { data } = await axios.get('/admin/whatsapp/estado', { params: { q: filtro || undefined } });
                setContactos(data.contactos);
            } catch {
                // Try again on the next tick.
            }
        }, 8000);
        return () => clearInterval(timer);
    }, [filtro]);

    return (
        <WhatsappLayout activa="chats" titulo="Chats de WhatsApp" descripcion="Lo que escriben los clientes y lo que responde el bot. Puedes responder tú y tomar el control de cualquier chat.">
            <AvisoConfiguracion configuracion={configuracion} />
            <ControlBot configuracion={configuracion} />
            <div className="grid gap-4 lg:grid-cols-[340px_1fr]">
                <ListaChats contactos={contactos} seleccionadoId={seleccionado?.contacto.id} filtro={filtro} />
                {seleccionado ? (
                    <Conversacion key={seleccionado.contacto.id} inicial={seleccionado} />
                ) : (
                    <div className={`${tarjeta} grid min-h-[420px] place-items-center p-10 text-center text-sm text-joya-gray`}>Elige un chat de la lista para verlo.</div>
                )}
            </div>
        </WhatsappLayout>
    );
}
