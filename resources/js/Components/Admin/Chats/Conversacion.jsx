import { Link, router } from '@inertiajs/react';
import axios from 'axios';
import { Fragment, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { boton, botonSuave, dinero, Ventana } from '@/Components/Admin/Whatsapp';
import Burbuja from './Burbuja';
import Compositor from './Compositor';
import { urlChats } from './ListaChats';
import { Avatar, Icono, MenuAcciones, Modal } from './Piezas';
import { dia, mismoDia, useMedia } from './utilidades';

const CADA = 3000; // ms between checks for new messages

/** Adds new messages at the end and replaces the ones that changed (ticks, reactions). */
function mezclar(previos, nuevos) {
    if (!nuevos?.length) return previos;
    const cambiados = new Map(nuevos.map((m) => [m.id, m]));
    const ultimo = previos.at(-1)?.id ?? 0;
    const actualizados = previos.map((m) => cambiados.get(m.id) ?? m);
    const agregados = nuevos.filter((m) => m.id > ultimo).sort((a, b) => a.id - b.id);
    return agregados.length || cambiados.size ? [...actualizados, ...agregados] : previos;
}

function Visor({ url, alCerrar }) {
    useEffect(() => {
        const tecla = (e) => e.key === 'Escape' && alCerrar();
        window.addEventListener('keydown', tecla);
        return () => window.removeEventListener('keydown', tecla);
    }, []);

    return (
        <div className="fixed inset-0 z-[80] flex flex-col bg-black/90" onClick={alCerrar}>
            <div className="flex justify-end gap-2 p-3">
                <a href={url} download target="_blank" rel="noreferrer" onClick={(e) => e.stopPropagation()} className="grid h-10 w-10 place-items-center rounded-full text-white hover:bg-white/10" aria-label="Descargar">
                    <Icono nombre="descargar" />
                </a>
                <button type="button" onClick={alCerrar} className="grid h-10 w-10 place-items-center rounded-full text-white hover:bg-white/10" aria-label="Cerrar">
                    <Icono nombre="cerrar" />
                </button>
            </div>
            <div className="flex min-h-0 flex-1 items-center justify-center p-3 pt-0">
                <img src={url} alt="" className="max-h-full max-w-full object-contain" onClick={(e) => e.stopPropagation()} />
            </div>
        </div>
    );
}

/** A note only the team sees (it is the contact's note, also editable in Contacts). */
function NotaDelChat({ contacto, abierto, alCerrar, alGuardar }) {
    const [texto, setTexto] = useState(contacto.notas ?? '');
    const [guardando, setGuardando] = useState(false);
    useEffect(() => {
        if (abierto) setTexto(contacto.notas ?? '');
    }, [abierto]);

    const guardar = (valor) => {
        setGuardando(true);
        router.put(`/admin/whatsapp/contactos/${contacto.id}`, { notas: valor }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                alGuardar(valor || null);
                alCerrar();
            },
            onFinish: () => setGuardando(false),
        });
    };

    return (
        <Modal abierto={abierto} alCerrar={alCerrar} titulo="Nota del chat">
            <p className="mb-3 text-sm text-joya-gray">Solo la ve el equipo, arriba del chat. Por ejemplo: «paga en la entrega», «cliente frecuente», «quiere el collar en dorado».</p>
            <textarea value={texto} onChange={(e) => setTexto(e.target.value)} rows={4} maxLength={2000} autoFocus className="w-full rounded-xl border-joya-border text-sm focus:border-vino focus:ring-vino/25" placeholder="Escribe la nota…" />
            <div className="mt-4 flex flex-wrap justify-end gap-2">
                {contacto.notas && (
                    <button type="button" disabled={guardando} onClick={() => guardar('')} className="mr-auto text-sm text-red-700 hover:underline">
                        Borrar nota
                    </button>
                )}
                <button type="button" onClick={alCerrar} className={botonSuave}>
                    Cancelar
                </button>
                <button type="button" disabled={guardando} onClick={() => guardar(texto.trim())} className={boton}>
                    Guardar nota
                </button>
            </div>
        </Modal>
    );
}

export default function Conversacion({ inicial, ancla, filtro, vista, acciones, className = '' }) {
    const [datos, setDatos] = useState(inicial);
    const [respondiendo, setRespondiendo] = useState(null);
    const [resaltado, setResaltado] = useState(null);
    const [cargando, setCargando] = useState(false);
    const [nuevosAbajo, setNuevosAbajo] = useState(0);
    const [visor, setVisor] = useState(null);
    const [arrastrando, setArrastrando] = useState(false);
    const [aviso, setAviso] = useState('');
    const [lejosDelFinal, setLejosDelFinal] = useState(false);
    const [editandoNota, setEditandoNota] = useState(false);
    const pantallaAncha = useMedia('(min-width: 768px)');
    const zona = useRef(null);
    const compositor = useRef(null);
    const datosRef = useRef(datos);
    const cercaDelFinal = useRef(true);
    const antesDeCargar = useRef(null);
    const ultimoId = useRef(inicial.mensajes.at(-1)?.id ?? 0);
    datosRef.current = datos;

    const { contacto, mensajes, pedidos } = datos;
    const nombre = contacto.nombre_visible;

    // Page reloads (approving, taking control...) bring fresh data: keep the older messages already loaded.
    useEffect(() => {
        setDatos((previos) => ({ ...inicial, hay_anteriores: previos.hay_anteriores, mensajes: mezclar(previos.mensajes, inicial.mensajes) }));
    }, [inicial]);

    // New messages, ticks and reactions every few seconds while the chat is open.
    useEffect(() => {
        const timer = setInterval(async () => {
            const actual = datosRef.current;
            try {
                const { data } = await axios.get(`/admin/whatsapp/chats/${actual.contacto.id}/mensajes`, {
                    params: { despues: actual.mensajes.at(-1)?.id ?? 0, cambios_desde: actual.servidor_at },
                });
                setDatos((previos) => ({ ...previos, contacto: data.contacto, pedidos: data.pedidos, pausa_bot: data.pausa_bot, servidor_at: data.servidor_at, mensajes: mezclar(previos.mensajes, data.mensajes) }));
            } catch {
                // Try again on the next round.
            }
        }, CADA);
        return () => clearInterval(timer);
    }, []);

    // First view: the searched message, or the end of the chat.
    useLayoutEffect(() => {
        const el = zona.current;
        if (!el) return;
        const buscado = ancla && document.getElementById(`m-${ancla}`);
        if (buscado) {
            buscado.scrollIntoView({ block: 'center' });
            resaltar(ancla);
        } else {
            el.scrollTop = el.scrollHeight;
        }
    }, []);

    // Keeps the view in place when older messages load above, and follows new ones at the end.
    useLayoutEffect(() => {
        const el = zona.current;
        if (!el) return;
        if (antesDeCargar.current) {
            const { alto, arriba } = antesDeCargar.current;
            el.scrollTop = arriba + (el.scrollHeight - alto);
            antesDeCargar.current = null;
        }
        const ultimo = mensajes.at(-1)?.id ?? 0;
        if (ultimo > ultimoId.current) {
            const llegados = mensajes.filter((m) => m.id > ultimoId.current);
            const propio = llegados.some((m) => m.direccion === 'saliente' && m.autor === 'humano');
            if (cercaDelFinal.current || propio) {
                el.scrollTo({ top: el.scrollHeight, behavior: 'smooth' });
            } else {
                setNuevosAbajo((n) => n + llegados.filter((m) => m.direccion === 'entrante').length);
            }
            ultimoId.current = ultimo;
        }
    }, [mensajes]);

    function resaltar(id) {
        setResaltado(id);
        setTimeout(() => setResaltado((actual) => (actual === id ? null : actual)), 2500);
    }

    const cargarAnteriores = async () => {
        if (cargando || !datosRef.current.hay_anteriores) return;
        const el = zona.current;
        setCargando(true);
        try {
            const primero = datosRef.current.mensajes[0]?.id;
            const { data } = await axios.get(`/admin/whatsapp/chats/${contacto.id}/mensajes`, { params: { antes: primero } });
            antesDeCargar.current = { alto: el.scrollHeight, arriba: el.scrollTop };
            setDatos((previos) => ({ ...previos, hay_anteriores: data.hay_anteriores, mensajes: [...data.mensajes.filter((m) => m.id < (previos.mensajes[0]?.id ?? Infinity)), ...previos.mensajes] }));
        } catch {
            setAviso('No se pudieron cargar los mensajes anteriores.');
        } finally {
            setCargando(false);
        }
    };

    const alDesplazar = () => {
        const el = zona.current;
        cercaDelFinal.current = el.scrollHeight - el.scrollTop - el.clientHeight < 150;
        setLejosDelFinal(!cercaDelFinal.current);
        if (cercaDelFinal.current && nuevosAbajo) setNuevosAbajo(0);
        if (el.scrollTop < 120) cargarAnteriores();
    };

    const bajar = () => {
        zona.current?.scrollTo({ top: zona.current.scrollHeight, behavior: 'smooth' });
        setNuevosAbajo(0);
    };

    const irACita = (id) => {
        const el = document.getElementById(`m-${id}`);
        if (el) {
            el.scrollIntoView({ block: 'center', behavior: 'smooth' });
            resaltar(id);
        } else {
            router.visit(urlChats({ c: contacto.id, m: id, q: filtro, vista }), { preserveState: true, preserveScroll: true });
        }
    };

    const actualizarMensaje = (id, cambios) => setDatos((previos) => ({ ...previos, mensajes: previos.mensajes.map((m) => (m.id === id ? { ...m, ...cambios } : m)) }));

    const reaccionar = async (m, emoji) => {
        actualizarMensaje(m.id, { reaccion_equipo: emoji || null });
        try {
            const { data } = await axios.post(`/admin/whatsapp/mensajes/${m.id}/reaccion`, { emoji });
            actualizarMensaje(m.id, data.mensaje);
        } catch (e) {
            actualizarMensaje(m.id, { reaccion_equipo: m.reaccion_equipo });
            mostrarAviso(e.response?.data?.error ?? 'WhatsApp no aceptó la reacción.');
        }
    };

    const copiar = async (texto) => {
        try {
            await navigator.clipboard.writeText(texto);
            mostrarAviso('Texto copiado.');
        } catch {
            mostrarAviso('No se pudo copiar.');
        }
    };

    function mostrarAviso(texto) {
        setAviso(texto);
        setTimeout(() => setAviso((actual) => (actual === texto ? '' : actual)), 3500);
    }

    const cambiarModo = (modo) => router.post(`/admin/whatsapp/chats/${contacto.id}/modo`, { modo }, { preserveScroll: true, preserveState: true });
    const cambiarAprobacion = (aprobacion) => router.post(`/admin/whatsapp/chats/${contacto.id}/aprobacion`, { aprobacion }, { preserveScroll: true, preserveState: true });
    const responderConBot = () => router.post(`/admin/whatsapp/chats/${contacto.id}/responder`, {}, { preserveScroll: true, preserveState: true });
    const esperaRespuesta = contacto.ventana_abierta && mensajes.at(-1)?.direccion === 'entrante';

    const opcionesBot = [
        contacto.aprobacion === 'aprobado' && esperaRespuesta && { texto: 'Responder con el bot', icono: 'enviar', alHacer: responderConBot },
        contacto.aprobacion === 'aprobado' && (contacto.modo === 'bot' ? { texto: 'Tomar el control', icono: 'persona', alHacer: () => cambiarModo('humano') } : { texto: 'Devolver al bot', icono: 'rotar', alHacer: () => cambiarModo('bot') }),
    ].filter(Boolean);

    const soltar = (e) => {
        e.preventDefault();
        setArrastrando(false);
        if (contacto.ventana_abierta && e.dataTransfer.files.length) compositor.current?.agregar(e.dataTransfer.files);
    };

    return (
        <section
            className={`relative min-h-0 flex-col overflow-hidden bg-white lg:rounded-[18px] lg:border lg:border-joya-border ${className}`}
            onDragOver={(e) => {
                if (contacto.ventana_abierta && e.dataTransfer.types.includes('Files')) {
                    e.preventDefault();
                    setArrastrando(true);
                }
            }}
            onDragLeave={(e) => !e.currentTarget.contains(e.relatedTarget) && setArrastrando(false)}
            onDrop={soltar}
        >
            <header className="flex shrink-0 items-center gap-2 border-b border-joya-border px-2 py-2 sm:gap-3 sm:px-4">
                <Link href={urlChats({ q: filtro, vista })} preserveState className="grid h-10 w-10 shrink-0 place-items-center rounded-full text-joya-gray hover:bg-humo hover:text-vino lg:hidden" aria-label="Volver a los chats">
                    <Icono nombre="atras" />
                </Link>
                <Avatar id={contacto.id} nombre={nombre} className="h-10 w-10 text-sm" />
                <div className="min-w-0 flex-1">
                    <div className="truncate text-[15px] font-medium text-tinta">{nombre}</div>
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-joya-gray">
                        <span>+{contacto.wa_id}</span>
                        {contacto.nombre_perfil && contacto.nombre_perfil !== nombre && <span className="hidden sm:inline">· en WhatsApp: {contacto.nombre_perfil}</span>}
                        <span className="hidden sm:inline">
                            <Ventana desde={contacto.ultimo_entrante_at} />
                        </span>
                        <span className="sm:hidden">
                            <Ventana desde={contacto.ultimo_entrante_at} compacto />
                        </span>
                    </div>
                </div>
                <div className="hidden shrink-0 gap-2 md:flex">
                    {opcionesBot.map((o) => (
                        <button key={o.texto} onClick={o.alHacer} className={botonSuave}>
                            {o.texto}
                        </button>
                    ))}
                </div>
                <MenuAcciones
                    className="grid h-10 w-10 shrink-0 place-items-center rounded-full text-joya-gray hover:bg-humo hover:text-vino"
                    boton={<Icono nombre="mas" className="h-6 w-6" grosor={2.4} />}
                    etiqueta="Opciones del chat"
                    opciones={[...(pantallaAncha ? [] : opcionesBot), { texto: contacto.notas ? 'Editar nota del chat' : 'Agregar nota al chat', icono: 'nota', alHacer: () => setEditandoNota(true) }, ...acciones({ ...contacto, nombre }, true)]}
                />
            </header>

            {contacto.aprobacion === 'pendiente' && (
                <div className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-violet-200 bg-violet-50 px-4 py-2.5 text-sm text-violet-900">
                    <span>Chat nuevo. Claude no responde hasta que lo apruebes. Revisa que sea un cliente real.</span>
                    <span className="flex gap-2">
                        <button onClick={() => cambiarAprobacion('aprobado')} className={`${boton} px-4 py-2`}>
                            Aprobar
                        </button>
                        <button onClick={() => cambiarAprobacion('bloqueado')} className={botonSuave}>
                            Ignorar
                        </button>
                    </span>
                </div>
            )}
            {contacto.aprobacion === 'bloqueado' && (
                <div className="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-joya-border bg-humo px-4 py-2 text-xs text-joya-gray">
                    <span>Chat ignorado: Claude nunca le responde. Puedes responder tú a mano.</span>
                    <button onClick={() => cambiarAprobacion('pendiente')} className="text-vino underline underline-offset-4">
                        Dejar de ignorar
                    </button>
                </div>
            )}
            {contacto.aprobacion === 'aprobado' && contacto.modo === 'bot' && datos.pausa_bot && <div className="shrink-0 border-b border-sky-200 bg-sky-50 px-4 py-2 text-xs text-sky-800">El bot no responde solo ahora: {datos.pausa_bot}</div>}
            {contacto.aprobacion === 'aprobado' && contacto.modo === 'humano' && (
                <div className="shrink-0 border-b border-amber-200 bg-amber-50 px-4 py-2 text-xs text-amber-800">
                    Atiende una persona: el bot no responde este chat.{contacto.motivo_humano && <> Motivo: {contacto.motivo_humano}</>}
                </div>
            )}
            {pedidos?.length > 0 && (
                <div className="flex shrink-0 gap-2 overflow-x-auto border-b border-joya-border px-4 py-2 text-xs">
                    {pedidos.map((p) => {
                        const parcial = p.estado === 'pendiente' && Number(p.monto_pagado) > 0;
                        return (
                            <Link key={p.id} href={`/admin/whatsapp/pedidos?q=${p.id}`} className={`shrink-0 rounded-full px-2.5 py-1 hover:text-vino ${parcial ? 'bg-amber-100 text-amber-800' : 'bg-humo text-joya-gray'}`}>
                                #{p.id} · {dinero(p.monto_total)} · {parcial ? `pago parcial, falta ${dinero(p.monto_total - p.monto_pagado)}` : p.estado}
                                {p.estado === 'pendiente' && !p.id_qr && ' · sin QR'}
                            </Link>
                        );
                    })}
                </div>
            )}

            {contacto.notas && (
                <button type="button" onClick={() => setEditandoNota(true)} className="flex shrink-0 items-start gap-2 border-b border-amber-200 bg-amber-50 px-4 py-2 text-left text-xs text-amber-900 hover:bg-amber-100/70">
                    <Icono nombre="nota" className="mt-px h-4 w-4 shrink-0" />
                    <span className="line-clamp-2 whitespace-pre-line">{contacto.notas}</span>
                </button>
            )}

            <div ref={zona} onScroll={alDesplazar} className="min-h-0 flex-1 space-y-1.5 overflow-y-auto overscroll-contain bg-humo/70 px-3 py-3 sm:px-6">
                {datos.hay_anteriores ? (
                    <div className="flex justify-center pb-2">
                        <button type="button" onClick={cargarAnteriores} disabled={cargando} className="rounded-full bg-white px-4 py-1.5 text-xs text-joya-gray shadow-sm hover:text-vino disabled:opacity-60">
                            {cargando ? 'Cargando…' : 'Ver mensajes anteriores'}
                        </button>
                    </div>
                ) : (
                    mensajes.length > 0 && <p className="mx-auto max-w-sm pb-2 text-center text-[11px] text-joya-gray">Inicio del chat guardado.</p>
                )}
                {mensajes.length === 0 && <p className="py-10 text-center text-sm text-joya-gray">Todavía no hay mensajes en este chat.</p>}
                {mensajes.map((m, i) => (
                    <Fragment key={m.id}>
                        {!mismoDia(m.fecha, mensajes[i - 1]?.fecha) && (
                            <div className="sticky top-0 z-10 flex justify-center py-1.5">
                                <span className="rounded-full bg-white/95 px-3 py-1 text-[11px] font-medium capitalize text-joya-gray shadow-sm">{dia(m.fecha)}</span>
                            </div>
                        )}
                        <Burbuja
                            m={m}
                            contactoNombre={nombre}
                            resaltado={resaltado === m.id}
                            puedeEscribir={contacto.ventana_abierta}
                            alResponder={(mensaje) => {
                                setRespondiendo(mensaje);
                                compositor.current?.enfocar();
                            }}
                            alReaccionar={reaccionar}
                            alIrACita={irACita}
                            alVerImagen={setVisor}
                            alCopiar={copiar}
                        />
                    </Fragment>
                ))}
            </div>

            {nuevosAbajo > 0 || lejosDelFinal ? (
                <button type="button" onClick={bajar} className="absolute bottom-24 right-4 z-20 flex h-10 min-w-10 items-center justify-center gap-1 rounded-full bg-white px-3 text-joya-gray shadow-lg hover:text-vino" aria-label="Ir al último mensaje">
                    {nuevosAbajo > 0 && <span className="text-xs font-medium text-vino">{nuevosAbajo}</span>}
                    <Icono nombre="flechaAbajo" className="h-4 w-4" grosor={2.2} />
                </button>
            ) : null}

            {aviso && <div className="pointer-events-none absolute bottom-24 left-1/2 z-30 -translate-x-1/2 rounded-full bg-tinta/90 px-4 py-2 text-xs text-white shadow-lg">{aviso}</div>}

            {contacto.ventana_abierta ? (
                <Compositor ref={compositor} contacto={contacto} contactoNombre={nombre} respondiendo={respondiendo} alCancelarRespuesta={() => setRespondiendo(null)} alEnviado={(nuevos) => setDatos((previos) => ({ ...previos, mensajes: mezclar(previos.mensajes, nuevos) }))} />
            ) : (
                <div className="shrink-0 border-t border-joya-border bg-humo px-5 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] text-xs text-joya-gray">
                    Pasaron más de 24 horas desde el último mensaje del cliente, y WhatsApp no deja escribirle hasta que vuelva a escribir.
                </div>
            )}

            {arrastrando && (
                <div className="pointer-events-none absolute inset-0 z-40 grid place-items-center bg-white/85 text-center">
                    <div className="rounded-2xl border-2 border-dashed border-vino/50 px-10 py-8 text-sm text-vino">
                        <Icono nombre="clip" className="mx-auto mb-2 h-8 w-8" />
                        Suelta los archivos para enviarlos
                    </div>
                </div>
            )}

            {visor && <Visor url={visor} alCerrar={() => setVisor(null)} />}
            <NotaDelChat contacto={contacto} abierto={editandoNota} alCerrar={() => setEditandoNota(false)} alGuardar={(notas) => setDatos((previos) => ({ ...previos, contacto: { ...previos.contacto, notas } }))} />
        </section>
    );
}
