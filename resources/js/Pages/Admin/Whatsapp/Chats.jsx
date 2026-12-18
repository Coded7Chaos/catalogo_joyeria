import { Link, router } from '@inertiajs/react';
import axios from 'axios';
import { useEffect, useState } from 'react';
import WhatsappLayout, { tarjeta } from '@/Components/Admin/Whatsapp';
import Conversacion from '@/Components/Admin/Chats/Conversacion';
import EliminarChat from '@/Components/Admin/Chats/EliminarChat';
import ListaChats from '@/Components/Admin/Chats/ListaChats';

function AvisoConfiguracion({ configuracion }) {
    const faltan = [
        !configuracion.whatsapp_token && 'WHATSAPP_TOKEN',
        !configuracion.whatsapp_phone_number_id && 'WHATSAPP_PHONE_NUMBER_ID',
        !configuracion.whatsapp_app_secret && 'WHATSAPP_APP_SECRET',
        !configuracion.anthropic_api_key && 'ANTHROPIC_API_KEY',
    ].filter(Boolean);
    if (faltan.length === 0 && configuracion.activo) return null;

    return (
        <div className="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">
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
        <div className="mb-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-xl border border-joya-border bg-white px-4 py-2.5">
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

export default function Chats({ contactos: iniciales, resultados: resultadosIniciales, conteos: conteosIniciales, seleccionado, filtro, vista, ancla, configuracion }) {
    const [contactos, setContactos] = useState(iniciales);
    const [resultados, setResultados] = useState(resultadosIniciales ?? []);
    const [conteos, setConteos] = useState(conteosIniciales ?? {});
    const [eliminando, setEliminando] = useState(null);
    const seleccionadoId = seleccionado?.contacto.id;

    useEffect(() => setContactos(iniciales), [iniciales]);
    useEffect(() => setResultados(resultadosIniciales ?? []), [resultadosIniciales]);
    useEffect(() => setConteos(conteosIniciales ?? {}), [conteosIniciales]);

    // Refresh the chat list every few seconds.
    useEffect(() => {
        const timer = setInterval(async () => {
            try {
                const { data } = await axios.get('/admin/whatsapp/estado', { params: { q: filtro || undefined, vista } });
                setContactos(data.contactos);
                setResultados(data.resultados);
                setConteos(data.conteos);
            } catch {
                // Try again on the next round.
            }
        }, 6000);
        return () => clearInterval(timer);
    }, [filtro, vista]);

    const dondeEstoy = { q: filtro || undefined, vista: vista !== 'todos' ? vista : undefined, c: seleccionadoId };
    const mantener = { preserveScroll: true, preserveState: true };

    /** Options of a chat, in the list and in the open chat's menu (the open chat shows "Cerrar chat" on its own). */
    const acciones = (c, enConversacion = false) => [
        { texto: c.fijado ? 'Dejar de fijar' : 'Fijar arriba', icono: 'fijar', alHacer: () => router.post(`/admin/whatsapp/chats/${c.id}/fijar`, { fijado: !c.fijado }, mantener), oculto: c.archivado },
        { texto: c.cerrado ? 'Reabrir chat' : 'Cerrar chat', icono: c.cerrado ? 'rotar' : 'listo', alHacer: () => router.post(`/admin/whatsapp/chats/${c.id}/cerrar`, { cerrado: !c.cerrado }, mantener), oculto: enConversacion },
        { texto: c.archivado ? 'Sacar de archivados' : 'Archivar chat', icono: 'archivar', alHacer: () => router.post(`/admin/whatsapp/chats/${c.id}/archivar`, { archivado: !c.archivado }, mantener) },
        { texto: 'Marcar como no leído', icono: 'noLeido', alHacer: () => router.post(`/admin/whatsapp/chats/${c.id}/no-leido`, dondeEstoy, mantener) },
        { texto: 'Editar contacto y notas', icono: 'persona', alHacer: () => router.visit(`/admin/whatsapp/contactos?q=${c.wa_id}`) },
        { texto: 'Eliminar chat…', icono: 'basura', peligro: true, alHacer: () => setEliminando(c) },
    ];

    return (
        <WhatsappLayout activa="chats" titulo="Chats de WhatsApp" ancho="max-w-none" pantallaCompleta soloContenidoEnMovil={Boolean(seleccionado)}>
            <div className={seleccionado ? 'hidden lg:block' : ''}>
                <AvisoConfiguracion configuracion={configuracion} />
                <ControlBot configuracion={configuracion} />
            </div>
            <div className="flex min-h-0 flex-1 gap-4">
                <ListaChats
                    className={`${seleccionado ? 'hidden lg:flex' : 'flex'} w-full shrink-0 lg:w-[360px] xl:w-[400px]`}
                    contactos={contactos}
                    resultados={resultados}
                    conteos={conteos}
                    filtro={filtro}
                    vista={vista}
                    seleccionadoId={seleccionadoId}
                    acciones={acciones}
                />
                {seleccionado ? (
                    <Conversacion key={`${seleccionadoId}-${ancla ?? ''}`} className="flex min-w-0 flex-1" inicial={seleccionado} ancla={ancla} filtro={filtro} vista={vista} acciones={acciones} />
                ) : (
                    <div className={`${tarjeta} hidden min-w-0 flex-1 place-items-center p-10 text-center lg:grid`}>
                        <div className="max-w-sm text-sm text-joya-gray">
                            <div className="mx-auto mb-4 grid h-16 w-16 place-items-center rounded-full bg-rosa/50 text-3xl">💬</div>
                            <p className="text-base text-tinta">Elige un chat para verlo</p>
                            <p className="mt-1">Busca por nombre, número o cualquier palabra de un mensaje. Puedes responder con texto, emojis, fotos, documentos, notas de voz y ubicaciones.</p>
                        </div>
                    </div>
                )}
            </div>
            <EliminarChat contacto={eliminando} alCerrar={() => setEliminando(null)} filtro={filtro} vista={vista} seleccionadoId={seleccionadoId} />
        </WhatsappLayout>
    );
}
