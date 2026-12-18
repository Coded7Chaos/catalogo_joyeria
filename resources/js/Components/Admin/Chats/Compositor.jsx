import { Popover, PopoverButton, PopoverPanel } from '@headlessui/react';
import axios from 'axios';
import { forwardRef, useEffect, useImperativeHandle, useRef, useState } from 'react';
import { borradores } from './borradores';
import Camara from './Camara';
import { grabar, puedeGrabar } from './grabadora';
import { Icono, MenuAcciones } from './Piezas';
import SelectorEmoji from './SelectorEmoji';
import Ubicacion from './Ubicacion';
import { ACEPTA_AUDIOS, ACEPTA_DOCUMENTOS, duracion, esTactil, prepararImagen, revisarArchivo, tamano } from './utilidades';

const MAXIMO_ARCHIVOS = 10;
const MAXIMO_GRABACION = 10 * 60; // seconds

function errorDeRespuesta(e) {
    if (e.response?.status === 413) return 'El archivo pesa más de lo que acepta el servidor. Prueba con uno más liviano.';
    const datos = e.response?.data;
    if (datos?.error) return datos.error;
    const primero = datos?.errors && Object.values(datos.errors)[0];
    if (primero) return Array.isArray(primero) ? primero[0] : primero;
    return 'No se pudo enviar. Revisa tu conexión e inténtalo de nuevo.';
}

function Adjunto({ a, quitar }) {
    return (
        <div className={`relative flex w-28 shrink-0 flex-col overflow-hidden rounded-lg border bg-white text-[11px] ${a.error ? 'border-red-300' : 'border-joya-border'}`} title={a.error || a.archivo.name}>
            {a.tipo === 'imagen' && a.url ? (
                <img src={a.url} alt="" className="h-20 w-full object-cover" />
            ) : a.tipo === 'video' && a.url ? (
                <video src={a.url} muted className="h-20 w-full bg-black object-cover" />
            ) : (
                <div className="grid h-20 place-items-center bg-humo text-joya-gray">
                    <Icono nombre={a.tipo === 'audio' ? 'musica' : 'documento'} className="h-7 w-7" />
                </div>
            )}
            <div className="truncate px-1.5 pt-1 text-tinta">{a.archivo.name}</div>
            <div className={`truncate px-1.5 pb-1 ${a.error ? 'text-red-600' : 'text-joya-gray'}`}>{a.error ? 'No se puede enviar' : tamano(a.archivo.size)}</div>
            <button type="button" onClick={quitar} className="absolute right-1 top-1 grid h-6 w-6 place-items-center rounded-full bg-black/60 text-white hover:bg-black/80" aria-label={`Quitar ${a.archivo.name}`}>
                <Icono nombre="cerrar" className="h-3.5 w-3.5" grosor={2.2} />
            </button>
        </div>
    );
}

/**
 * Where the team writes. Text, emojis, files (several at once), photos from the camera,
 * voice notes, a location, and replies quoting a message.
 */
const Compositor = forwardRef(function Compositor({ contacto, contactoNombre, respondiendo, alCancelarRespuesta, alEnviado }, ref) {
    // What was being written in this chat stays when going to another page and back.
    const [texto, setTexto] = useState(() => borradores.texto(contacto.id));
    const [adjuntos, setAdjuntos] = useState(() => borradores.adjuntos(contacto.id));
    const [enviando, setEnviando] = useState(false);
    const [progreso, setProgreso] = useState(null);
    const [error, setError] = useState('');
    const [grabacion, setGrabacion] = useState(null);
    const [segundos, setSegundos] = useState(0);
    const [camara, setCamara] = useState(false);
    const [ubicacion, setUbicacion] = useState(false);
    const area = useRef(null);
    const entradas = { fotos: useRef(null), camaraMovil: useRef(null), documentos: useRef(null), audios: useRef(null) };

    const agregar = async (lista) => {
        const archivos = Array.from(lista ?? []);
        if (archivos.length === 0) return;
        setError('');
        const nuevos = [];
        for (const original of archivos) {
            const archivo = await prepararImagen(original);
            const revision = revisarArchivo(archivo);
            const tipo = revision.tipo ?? (archivo.type.startsWith('image/') ? 'imagen' : archivo.type.startsWith('video/') ? 'video' : 'documento');
            nuevos.push({ id: `${Date.now()}-${Math.random()}`, archivo, tipo, error: revision.error, url: ['imagen', 'video'].includes(tipo) ? URL.createObjectURL(archivo) : null });
        }
        setAdjuntos((previos) => {
            const todos = [...previos, ...nuevos];
            if (todos.length > MAXIMO_ARCHIVOS) setError(`Se pueden enviar hasta ${MAXIMO_ARCHIVOS} archivos a la vez.`);
            return todos.slice(0, MAXIMO_ARCHIVOS);
        });
        area.current?.focus();
    };

    useImperativeHandle(ref, () => ({ agregar, enfocar: () => area.current?.focus() }));

    const quitar = (id) =>
        setAdjuntos((lista) => {
            const a = lista.find((x) => x.id === id);
            if (a?.url) URL.revokeObjectURL(a.url);
            return lista.filter((x) => x.id !== id);
        });

    // Braces matter: whatever an effect returns, React calls it as its clean-up.
    useEffect(() => {
        borradores.guardarTexto(contacto.id, texto);
    }, [contacto.id, texto]);
    useEffect(() => {
        borradores.guardarAdjuntos(contacto.id, adjuntos);
    }, [contacto.id, adjuntos]);

    // The text box grows with the text, up to a limit.
    useEffect(() => {
        const el = area.current;
        if (!el) return;
        el.style.height = 'auto';
        el.style.height = `${Math.min(el.scrollHeight, 168)}px`;
    }, [texto]);

    useEffect(() => {
        if (respondiendo) area.current?.focus();
    }, [respondiendo]);

    // Recording timer; long recordings stop by themselves.
    useEffect(() => {
        if (!grabacion) return undefined;
        const timer = setInterval(() => {
            const s = (Date.now() - grabacion.inicio) / 1000;
            setSegundos(s);
            if (s >= MAXIMO_GRABACION) enviarGrabacion();
        }, 250);
        return () => clearInterval(timer);
    }, [grabacion]);

    // The store's payment QR, marked as the QR so the order and the bot know the customer has it.
    const enviarQr = async () => {
        setEnviando(true);
        setError('');
        try {
            const { data } = await axios.post(`/admin/whatsapp/chats/${contacto.id}/qr`, {}, { headers: { Accept: 'application/json' } });
            alEnviado(data.mensajes ?? []);
            if (data.error) setError(data.error);
        } catch (e) {
            setError(errorDeRespuesta(e));
        } finally {
            setEnviando(false);
        }
    };

    const enviar = async ({ voz = null, lugar = null } = {}) => {
        const textoLimpio = voz || lugar ? '' : texto.trim();
        const archivos = voz ? [voz] : lugar ? [] : adjuntos;
        if (!voz && !lugar && adjuntos.some((a) => a.error)) {
            setError('Quita los archivos marcados en rojo: WhatsApp no los acepta.');
            return;
        }
        if (!textoLimpio && archivos.length === 0 && !lugar) return;

        const datos = new FormData();
        if (textoLimpio) datos.append('texto', textoLimpio);
        if (respondiendo) datos.append('responde_a', respondiendo.id);
        archivos.forEach((a) => datos.append('archivos[]', a.archivo ?? a));
        if (voz) datos.append('voz', '1');
        if (lugar) Object.entries(lugar).forEach(([clave, valor]) => valor !== undefined && datos.append(`ubicacion[${clave}]`, valor));

        setEnviando(true);
        setError('');
        setProgreso(archivos.length ? 0 : null);
        try {
            const { data } = await axios.post(`/admin/whatsapp/chats/${contacto.id}/mensajes`, datos, {
                headers: { Accept: 'application/json' },
                onUploadProgress: (e) => archivos.length && e.total && setProgreso(Math.round((e.loaded * 100) / e.total)),
            });
            alEnviado(data.mensajes ?? []);
            if (data.error) setError(data.error);
            if (!voz && !lugar) {
                setTexto('');
                adjuntos.forEach((a) => a.url && URL.revokeObjectURL(a.url));
                setAdjuntos([]);
            }
            alCancelarRespuesta();
        } catch (e) {
            setError(errorDeRespuesta(e));
        } finally {
            setEnviando(false);
            setProgreso(null);
        }
    };

    const empezarGrabacion = async () => {
        setError('');
        try {
            const control = await grabar();
            setSegundos(0);
            setGrabacion({ control, inicio: Date.now() });
        } catch (e) {
            setError(e?.name === 'NotAllowedError' ? 'El navegador no tiene permiso para usar el micrófono. Permítelo en el candado de la barra de direcciones.' : 'No se encontró un micrófono.');
        }
    };

    const cancelarGrabacion = () => {
        grabacion?.control.cancelar();
        setGrabacion(null);
    };

    async function enviarGrabacion() {
        if (!grabacion) return;
        const { control, inicio } = grabacion;
        setGrabacion(null);
        if (Date.now() - inicio < 1000) {
            control.cancelar();
            setError('La nota de voz fue muy corta.');
            return;
        }
        try {
            await enviar({ voz: await control.terminar() });
        } catch (e) {
            setError(`No se pudo preparar la nota de voz: ${e.message}`);
        }
    }

    const insertarEmoji = (emoji) => {
        const el = area.current;
        const inicio = el?.selectionStart ?? texto.length;
        const fin = el?.selectionEnd ?? texto.length;
        setTexto(texto.slice(0, inicio) + emoji + texto.slice(fin));
        requestAnimationFrame(() => {
            if (!el) return;
            el.focus();
            el.setSelectionRange(inicio + emoji.length, inicio + emoji.length);
        });
    };

    const abrir = (entrada) => entradas[entrada].current?.click();
    const conContenido = texto.trim() !== '' || adjuntos.length > 0;
    const pieEnArchivo = texto.trim() !== '' && adjuntos.some((a) => ['imagen', 'video', 'documento'].includes(a.tipo));
    const boton = 'grid h-10 w-10 shrink-0 place-items-center rounded-full text-joya-gray transition-colors hover:bg-humo hover:text-vino disabled:opacity-40';

    return (
        <div className="shrink-0 border-t border-joya-border bg-white pb-[env(safe-area-inset-bottom)]">
            {respondiendo && (
                <div className="flex items-center gap-2 px-3 pt-2">
                    <div className="min-w-0 flex-1 rounded-lg border-l-4 border-vino/60 bg-humo px-3 py-1.5">
                        <div className="text-[11px] font-medium text-vino">Respondiendo a {respondiendo.direccion === 'entrante' ? contactoNombre : respondiendo.autor === 'bot' ? 'Bot' : 'ti'}</div>
                        <div className="truncate text-xs text-joya-gray">{respondiendo.texto || respondiendo.nombre_archivo || `[${respondiendo.tipo}]`}</div>
                    </div>
                    <button type="button" onClick={alCancelarRespuesta} className={boton} aria-label="No responder a ese mensaje">
                        <Icono nombre="cerrar" className="h-4 w-4" />
                    </button>
                </div>
            )}

            {adjuntos.length > 0 && (
                <div className="px-3 pt-2">
                    <div className="flex gap-2 overflow-x-auto pb-1">
                        {adjuntos.map((a) => (
                            <Adjunto key={a.id} a={a} quitar={() => quitar(a.id)} />
                        ))}
                    </div>
                    {pieEnArchivo && <p className="mt-1 text-[11px] text-joya-gray">El texto se envía como descripción de la primera foto, video o documento.</p>}
                    {adjuntos.filter((a) => a.error).map((a) => (
                        <p key={a.id} className="mt-1 text-[11px] text-red-600">
                            {a.archivo.name}: {a.error}
                        </p>
                    ))}
                </div>
            )}

            {error && <p className="px-4 pt-2 text-xs text-red-600">{error}</p>}
            {progreso !== null && (
                <div className="mx-4 mt-2 h-1 overflow-hidden rounded-full bg-humo">
                    <div className="h-full bg-vino transition-all" style={{ width: `${progreso}%` }} />
                </div>
            )}

            <div className="flex items-end gap-1 p-2 sm:gap-1.5 sm:p-3">
                {grabacion ? (
                    <>
                        <button type="button" onClick={cancelarGrabacion} className={boton} aria-label="Descartar la nota de voz" title="Descartar">
                            <Icono nombre="basura" />
                        </button>
                        <div className="flex h-10 flex-1 items-center gap-2 rounded-full bg-humo px-4 text-sm text-tinta">
                            <span className="h-2.5 w-2.5 animate-pulse rounded-full bg-red-500" />
                            Grabando nota de voz · {duracion(segundos)}
                        </div>
                        <button type="button" onClick={enviarGrabacion} className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-vino text-white hover:bg-vino-deep" aria-label="Enviar la nota de voz" title="Enviar">
                            <Icono nombre="enviar" />
                        </button>
                    </>
                ) : (
                    <>
                        <Popover className="relative hidden sm:block">
                            <PopoverButton className={boton} aria-label="Emojis" title="Emojis">
                                <Icono nombre="carita" />
                            </PopoverButton>
                            <PopoverPanel anchor={{ to: 'top start', gap: 8, padding: 8 }} className="z-[60]">
                                <SelectorEmoji alElegir={insertarEmoji} ancho={Math.min(350, window.innerWidth - 16)} alto={400} />
                            </PopoverPanel>
                        </Popover>
                        <MenuAcciones
                            ancla="top start"
                            etiqueta="Adjuntar"
                            className={boton}
                            boton={<Icono nombre="clip" />}
                            opciones={[
                                { texto: 'Fotos y videos', icono: 'foto', alHacer: () => abrir('fotos') },
                                { texto: 'Cámara', icono: 'camara', alHacer: () => (esTactil() ? abrir('camaraMovil') : setCamara(true)) },
                                { texto: 'Documento', icono: 'documento', alHacer: () => abrir('documentos') },
                                { texto: 'Audio', icono: 'musica', alHacer: () => abrir('audios') },
                                { texto: 'Ubicación', icono: 'ubicacion', alHacer: () => setUbicacion(true) },
                                { texto: 'QR de pago', icono: 'qr', alHacer: enviarQr },
                            ]}
                        />
                        <div className="relative flex min-w-0 flex-1 items-end rounded-3xl bg-humo">
                            <Popover className="relative sm:hidden">
                                <PopoverButton className="grid h-10 w-10 place-items-center rounded-full text-joya-gray" aria-label="Emojis">
                                    <Icono nombre="carita" />
                                </PopoverButton>
                                <PopoverPanel anchor={{ to: 'top start', gap: 8, padding: 8 }} className="z-[60]">
                                    <SelectorEmoji alElegir={insertarEmoji} ancho={Math.min(350, window.innerWidth - 16)} alto={360} />
                                </PopoverPanel>
                            </Popover>
                            <textarea
                                ref={area}
                                rows={1}
                                value={texto}
                                onChange={(e) => setTexto(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing && !esTactil()) {
                                        e.preventDefault();
                                        if (!enviando) enviar();
                                    }
                                }}
                                onPaste={(e) => {
                                    if (e.clipboardData.files.length > 0) {
                                        e.preventDefault();
                                        agregar(e.clipboardData.files);
                                    }
                                }}
                                placeholder={contacto.modo === 'bot' ? 'Escribe para responder tú (tomas el control del chat)' : 'Escribe un mensaje'}
                                className="max-h-[168px] min-h-[40px] flex-1 resize-none border-0 bg-transparent px-3 py-2.5 text-[15px] leading-5 placeholder:text-joya-gray focus:ring-0 sm:px-4"
                            />
                        </div>
                        {conContenido || !puedeGrabar() ? (
                            <button type="button" onClick={() => enviar()} disabled={enviando || !conContenido} className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-vino text-white hover:bg-vino-deep disabled:opacity-50" aria-label="Enviar" title="Enviar (Enter)">
                                {enviando ? <span className="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white" /> : <Icono nombre="enviar" />}
                            </button>
                        ) : (
                            <button type="button" onClick={empezarGrabacion} disabled={enviando} className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-vino text-white hover:bg-vino-deep disabled:opacity-50" aria-label="Grabar una nota de voz" title="Grabar nota de voz">
                                {enviando ? <span className="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white" /> : <Icono nombre="microfono" />}
                            </button>
                        )}
                    </>
                )}
            </div>

            <input ref={entradas.fotos} type="file" accept="image/*,video/mp4,video/3gpp,video/*" multiple hidden onChange={(e) => (agregar(e.target.files), (e.target.value = ''))} />
            <input ref={entradas.camaraMovil} type="file" accept="image/*" capture="environment" hidden onChange={(e) => (agregar(e.target.files), (e.target.value = ''))} />
            <input ref={entradas.documentos} type="file" accept={ACEPTA_DOCUMENTOS} multiple hidden onChange={(e) => (agregar(e.target.files), (e.target.value = ''))} />
            <input ref={entradas.audios} type="file" accept={ACEPTA_AUDIOS} multiple hidden onChange={(e) => (agregar(e.target.files), (e.target.value = ''))} />

            <Camara abierta={camara} alCerrar={() => setCamara(false)} alTomar={(foto) => agregar([foto])} />
            <Ubicacion abierta={ubicacion} alCerrar={() => setUbicacion(false)} alEnviar={(lugar) => enviar({ lugar })} />
        </div>
    );
});

export default Compositor;
