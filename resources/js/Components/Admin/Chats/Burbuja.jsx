import { Popover, PopoverButton, PopoverPanel } from '@headlessui/react';
import { Icono, MenuAcciones, Palomitas } from './Piezas';
import SelectorEmoji from './SelectorEmoji';
import { enlaceMapa, hora, partesConEnlaces } from './utilidades';

function Texto({ texto }) {
    return (
        <div className="whitespace-pre-wrap break-words text-[14.5px] leading-snug">
            {partesConEnlaces(texto).map((p, i) =>
                p.enlace ? (
                    <a key={i} href={p.enlace} target="_blank" rel="noreferrer" className="text-sky-700 underline underline-offset-2">
                        {p.texto}
                    </a>
                ) : (
                    p.texto
                ),
            )}
        </div>
    );
}

function NoDisponible({ texto }) {
    return <div className="mb-1 rounded-lg bg-black/5 px-3 py-2 text-xs italic text-joya-gray">{texto}</div>;
}

function Contenido({ m, alVerImagen }) {
    const sinArchivo = !m.url && ['imagen', 'video', 'audio', 'documento', 'sticker'].includes(m.tipo);
    if (sinArchivo) return <NoDisponible texto="No se pudo descargar el archivo de WhatsApp." />;

    switch (m.tipo) {
        case 'imagen':
            return (
                <button type="button" onClick={() => alVerImagen(m.url)} className="mb-1 block overflow-hidden rounded-lg">
                    <img src={m.url} alt={m.texto || 'Foto'} loading="lazy" className="max-h-80 w-auto max-w-full object-cover" />
                </button>
            );
        case 'sticker':
            return <img src={m.url} alt="Sticker" loading="lazy" className="h-32 w-32 object-contain" />;
        case 'video':
            return <video src={m.url} controls playsInline preload="metadata" className="mb-1 max-h-80 w-full max-w-sm rounded-lg bg-black" />;
        case 'audio':
            return (
                <div className="mb-1 flex items-center gap-2">
                    <span className={`grid h-9 w-9 shrink-0 place-items-center rounded-full ${m.datos?.voz ? 'bg-emerald-100 text-emerald-700' : 'bg-orange-100 text-orange-700'}`} title={m.datos?.voz ? 'Nota de voz' : 'Audio'}>
                        <Icono nombre={m.datos?.voz ? 'microfono' : 'musica'} className="h-[18px] w-[18px]" />
                    </span>
                    <audio src={m.url} controls preload="metadata" className="h-10 w-[230px] max-w-full" />
                </div>
            );
        case 'documento': {
            const nombre = m.nombre_archivo || 'Documento';
            const extension = nombre.includes('.') ? nombre.split('.').pop().toUpperCase() : 'ARCHIVO';
            return (
                <a href={m.url} target="_blank" rel="noreferrer" download={nombre} className="mb-1 flex min-w-[220px] items-center gap-3 rounded-lg bg-black/5 px-3 py-2.5 hover:bg-black/10">
                    <span className="grid h-10 w-9 shrink-0 place-items-center rounded bg-white text-[10px] font-semibold text-vino shadow-sm">{extension.slice(0, 4)}</span>
                    <span className="min-w-0 flex-1 truncate text-sm text-tinta">{nombre}</span>
                    <Icono nombre="descargar" className="h-5 w-5 shrink-0 text-joya-gray" />
                </a>
            );
        }
        case 'ubicacion': {
            const { latitud, longitud, nombre, direccion } = m.datos ?? {};
            if (latitud == null) return <NoDisponible texto="Ubicación sin coordenadas." />;
            return (
                <a href={enlaceMapa(latitud, longitud)} target="_blank" rel="noreferrer" className="mb-1 block w-[260px] max-w-full overflow-hidden rounded-lg bg-black/5 hover:bg-black/10">
                    <span className="relative grid h-24 place-items-center bg-[linear-gradient(135deg,#e8f3ec_0%,#f6efe4_55%,#f3e3e7_100%)]">
                        <span className="absolute inset-0 opacity-40 [background-image:linear-gradient(#fff_1px,transparent_1px),linear-gradient(90deg,#fff_1px,transparent_1px)] [background-size:22px_22px]" />
                        <Icono nombre="ubicacion" className="relative h-9 w-9 text-red-500 drop-shadow" grosor={1.8} />
                    </span>
                    <span className="block px-3 py-2">
                        <span className="block text-sm font-medium text-tinta">{nombre || 'Ubicación'}</span>
                        {direccion && <span className="block text-xs text-joya-gray">{direccion}</span>}
                        <span className="mt-0.5 block text-xs text-sky-700">Abrir en Google Maps</span>
                    </span>
                </a>
            );
        }
        case 'contacto':
            return (
                <div className="mb-1 space-y-1.5">
                    {(m.datos?.contactos ?? []).map((c, i) => (
                        <div key={i} className="flex min-w-[200px] items-center gap-3 rounded-lg bg-black/5 px-3 py-2">
                            <Icono nombre="persona" className="h-8 w-8 shrink-0 rounded-full bg-white p-1.5 text-joya-gray" />
                            <div className="min-w-0">
                                <div className="truncate text-sm font-medium text-tinta">{c.nombre || 'Contacto'}</div>
                                {c.telefonos.map((t) => (
                                    <a key={t} href={`https://wa.me/${t.replace(/\D/g, '')}`} target="_blank" rel="noreferrer" className="block text-xs text-sky-700 underline-offset-2 hover:underline">
                                        {t}
                                    </a>
                                ))}
                            </div>
                        </div>
                    ))}
                </div>
            );
        case 'otro':
            return <NoDisponible texto="El cliente envió algo que WhatsApp no deja ver desde aquí: casi siempre una foto o video de «ver una vez», o una encuesta. Nadie puede abrirlo; pídele que lo envíe de nuevo como foto normal." />;
        default:
            return null;
    }
}

/** The ☺ button with WhatsApp's quick reactions and the full list. */
function BotonReaccion({ m, alReaccionar }) {
    return (
        <Popover className="relative">
            <PopoverButton className="grid h-7 w-7 place-items-center rounded-full text-joya-gray hover:bg-white hover:text-vino focus:outline-none" title="Reaccionar" aria-label="Reaccionar">
                <Icono nombre="carita" className="h-[18px] w-[18px]" />
            </PopoverButton>
            <PopoverPanel anchor={{ to: 'top', gap: 6, padding: 8 }} className="z-[60]">
                {({ close }) => (
                    <SelectorEmoji
                        reacciones
                        ancho={Math.min(340, window.innerWidth - 16)}
                        alElegir={(emoji) => {
                            alReaccionar(m, emoji === m.reaccion_equipo ? '' : emoji);
                            close();
                        }}
                    />
                )}
            </PopoverPanel>
        </Popover>
    );
}

/** A note from the team for the bot: it never goes to WhatsApp. */
function NotaParaBot({ m, resaltado }) {
    return (
        <div id={`m-${m.id}`} className="flex justify-center py-1">
            <div className={`w-full max-w-md rounded-xl border border-dashed border-amber-300 bg-amber-50 px-3.5 py-2 text-amber-950 transition-shadow ${resaltado ? 'ring-2 ring-amber-400 ring-offset-2 ring-offset-humo' : ''}`}>
                <div className="mb-0.5 flex items-center gap-1.5 text-[10px] uppercase tracking-wider text-amber-700">
                    <Icono nombre="robot" className="h-3.5 w-3.5" />
                    Para el bot · {m.admin || 'Equipo'} · el cliente no lo ve
                </div>
                <Texto texto={m.texto} />
                <div className="mt-0.5 text-right text-[10.5px] text-amber-700">
                    {m.estado === 'leido' ? '✓ El bot ya lo leyó' : 'El bot lo lee cuando responda'} · {hora(m.fecha)}
                </div>
            </div>
        </div>
    );
}

export default function Burbuja({ m, contactoNombre, resaltado, puedeEscribir, alResponder, alReaccionar, alIrACita, alVerImagen, alCopiar, alCrearPedido }) {
    if (m.direccion === 'interno') return <NotaParaBot m={m} resaltado={resaltado} />;

    const saliente = m.direccion === 'saliente';
    const sticker = m.tipo === 'sticker';
    const quien = saliente ? (m.autor === 'bot' ? 'Bot' : m.admin || 'Equipo') : null;
    const color = sticker ? '' : !saliente ? 'bg-white border border-joya-border' : m.autor === 'bot' ? 'bg-emerald-50 border border-emerald-100' : 'bg-rosa/60 border border-rosa';
    const mostrarTexto = m.texto && !['ubicacion', 'contacto'].includes(m.tipo) && !(m.tipo === 'documento' && m.texto === m.nombre_archivo);
    const reacciones = [m.reaccion_cliente && { emoji: m.reaccion_cliente, quien: contactoNombre }, m.reaccion_equipo && { emoji: m.reaccion_equipo, quien: 'Tú' }].filter(Boolean);
    const sePuedeResponder = puedeEscribir && m.en_whatsapp;

    const acciones = (
        <div className="flex shrink-0 items-center self-center opacity-0 transition-opacity focus-within:opacity-100 group-hover:opacity-100 [@media(hover:none)]:opacity-60">
            {sePuedeResponder && <BotonReaccion m={m} alReaccionar={alReaccionar} />}
            <MenuAcciones
                ancla={saliente ? 'bottom end' : 'bottom start'}
                className="grid h-7 w-7 place-items-center rounded-full text-joya-gray hover:bg-white hover:text-vino"
                boton={<Icono nombre="flechaAbajo" className="h-4 w-4" grosor={2} />}
                etiqueta="Opciones del mensaje"
                opciones={[
                    { texto: 'Responder', icono: 'responder', alHacer: () => alResponder(m), oculto: !sePuedeResponder },
                    { texto: 'Crear pedido con esta captura', icono: 'bolsa', alHacer: () => alCrearPedido(m), oculto: saliente || m.tipo !== 'imagen' || !m.url || !alCrearPedido },
                    { texto: 'Quitar mi reacción', icono: 'carita', alHacer: () => alReaccionar(m, ''), oculto: !m.reaccion_equipo || !puedeEscribir },
                    { texto: 'Copiar texto', icono: 'copiar', alHacer: () => alCopiar(m.texto), oculto: !m.texto },
                    { texto: 'Descargar', icono: 'descargar', alHacer: () => window.open(m.url, '_blank'), oculto: !m.url },
                    { texto: 'Ver en el mapa', icono: 'ubicacion', alHacer: () => window.open(enlaceMapa(m.datos.latitud, m.datos.longitud), '_blank'), oculto: m.tipo !== 'ubicacion' },
                ]}
            />
        </div>
    );

    return (
        <div id={`m-${m.id}`} className={`group flex items-end gap-1 ${saliente ? 'justify-end' : 'justify-start'} ${reacciones.length ? 'mb-4' : ''}`}>
            {saliente && acciones}
            <div className="relative min-w-0 max-w-[88%] sm:max-w-[72%]">
                <div
                    onDoubleClick={() => sePuedeResponder && alResponder(m)}
                    className={`rounded-2xl ${sticker ? '' : 'px-3 py-2'} ${color} ${saliente ? 'rounded-br-md' : 'rounded-bl-md'} ${resaltado ? 'ring-2 ring-amber-400 ring-offset-2 ring-offset-humo' : ''} transition-shadow`}
                >
                    {quien && <div className="mb-0.5 text-[10px] uppercase tracking-wider text-joya-gray">{quien}</div>}
                    {m.cita && (
                        <button type="button" onClick={() => alIrACita(m.cita.id)} className="mb-1.5 block w-full rounded-lg border-l-4 border-vino/60 bg-black/5 px-2.5 py-1.5 text-left hover:bg-black/10">
                            <span className="block text-[11px] font-medium text-vino">{m.cita.direccion === 'entrante' ? contactoNombre : m.cita.autor === 'bot' ? 'Bot' : 'Tú'}</span>
                            <span className="line-clamp-2 block text-xs text-joya-gray">{m.cita.texto}</span>
                        </button>
                    )}
                    <Contenido m={m} alVerImagen={alVerImagen} />
                    {mostrarTexto && <Texto texto={m.texto} />}
                    <div className="mt-0.5 flex items-center justify-end gap-1 text-[10.5px] text-joya-gray">
                        {hora(m.fecha)}
                        {saliente && <Palomitas estado={m.estado} />}
                    </div>
                    {m.estado === 'fallido' && m.error && <div className="mt-1 max-w-sm text-[11px] leading-snug text-red-600">{m.error}</div>}
                </div>
                {reacciones.length > 0 && (
                    <div className={`absolute -bottom-3.5 flex gap-0.5 rounded-full border border-joya-border bg-white px-1.5 py-0.5 text-sm shadow-sm ${saliente ? 'right-3' : 'left-3'}`}>
                        {reacciones.map((r) => (
                            <span key={r.quien} title={`${r.quien} reaccionó con ${r.emoji}`}>
                                {r.emoji}
                            </span>
                        ))}
                    </div>
                )}
            </div>
            {!saliente && acciones}
        </div>
    );
}
