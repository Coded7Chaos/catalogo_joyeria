import { Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { Ventana } from '@/Components/Admin/Whatsapp';
import { Avatar, Icono, MenuAcciones, Palomitas } from './Piezas';
import { fechaCorta } from './utilidades';

const PESTANAS = [
    { clave: 'todos', texto: 'Todos' },
    { clave: 'no_leidos', texto: 'No leídos' },
    { clave: 'por_aprobar', texto: 'Por aprobar' },
    { clave: 'persona', texto: 'Atiende persona' },
    { clave: 'archivados', texto: 'Archivados' },
];

const VACIO = {
    todos: 'Todavía no hay chats. Aparecerán cuando alguien escriba al número de WhatsApp.',
    no_leidos: 'No hay mensajes sin leer.',
    por_aprobar: 'No hay chats nuevos esperando aprobación.',
    persona: 'Ningún chat está en manos de una persona ahora.',
    archivados: 'No hay chats archivados.',
};

/** Builds the chats URL keeping the search and the tab. */
export function urlChats({ c, m, q, vista } = {}) {
    const p = new URLSearchParams();
    if (c) p.set('c', c);
    if (m) p.set('m', m);
    if (q) p.set('q', q);
    if (vista && vista !== 'todos') p.set('vista', vista);
    const s = p.toString();
    return `/admin/whatsapp${s ? `?${s}` : ''}`;
}

function Resaltado({ texto, buscado }) {
    if (!buscado) return texto;
    const partes = texto.split(new RegExp(`(${buscado.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')})`, 'gi'));
    return partes.map((p, i) =>
        p.toLowerCase() === buscado.toLowerCase() ? (
            <mark key={i} className="rounded bg-amber-200/70 px-0.5 text-tinta">
                {p}
            </mark>
        ) : (
            p
        ),
    );
}

function FilaChat({ c, activo, filtro, vista, acciones }) {
    const sinLeer = c.no_leidos > 0;
    const quien = c.ultimo?.direccion === 'saliente' ? (c.ultimo.autor === 'bot' ? 'Bot: ' : 'Tú: ') : '';

    return (
        <li className="group relative">
            <Link
                href={urlChats({ c: c.id, q: filtro, vista })}
                preserveState
                preserveScroll
                className={`relative flex gap-3 px-3 py-3 transition-colors sm:px-4 ${activo ? 'bg-rosa/40' : c.fijado ? 'bg-amber-50 hover:bg-amber-100/70' : 'hover:bg-humo'}`}
            >
                {c.fijado && <span className="absolute inset-y-0 left-0 w-1 bg-amber-400" aria-hidden="true" />}
                <Avatar id={c.id} nombre={c.nombre} />
                <div className="min-w-0 flex-1">
                    <div className="flex items-baseline justify-between gap-2">
                        <span className={`truncate text-[15px] text-tinta ${sinLeer ? 'font-semibold' : 'font-medium'}`}>{c.nombre}</span>
                        <span className={`shrink-0 text-[11px] ${sinLeer ? 'font-semibold text-vino' : 'text-joya-gray'}`}>{fechaCorta(c.ultimo_mensaje_at)}</span>
                    </div>
                    <div className="mt-0.5 flex items-center gap-1.5">
                        {c.ultimo?.direccion === 'saliente' && <Palomitas estado={c.ultimo.estado} />}
                        <span className={`min-w-0 flex-1 truncate text-[13px] ${sinLeer ? 'text-tinta' : 'text-joya-gray'}`}>
                            {quien}
                            {c.ultimo?.texto || ' '}
                        </span>
                        {c.fijado && <Icono nombre="fijar" className="h-3.5 w-3.5 shrink-0 text-amber-600" />}
                        {sinLeer && <span className="grid h-5 min-w-5 shrink-0 place-items-center rounded-full bg-vino px-1.5 text-[11px] font-medium text-white">{c.no_leidos}</span>}
                        {/* Room for the menu button that shows on hover. */}
                        <span className="w-0 shrink-0 transition-all group-hover:w-6 [@media(hover:none)]:w-6" />
                    </div>
                    <div className="mt-1 flex flex-wrap gap-1 empty:hidden">
                        {c.archivado && <span className="rounded-full bg-gray-100 px-2 py-0.5 text-[10px] uppercase tracking-wider text-gray-600">Archivado</span>}
                        {c.cerrado && <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] uppercase tracking-wider text-emerald-700">Cerrado</span>}
                        {c.aprobacion === 'pendiente' && <span className="rounded-full bg-violet-100 px-2 py-0.5 text-[10px] uppercase tracking-wider text-violet-800">Por aprobar</span>}
                        {c.aprobacion === 'bloqueado' && <span className="rounded-full bg-gray-200 px-2 py-0.5 text-[10px] uppercase tracking-wider text-gray-600">Ignorado</span>}
                        {c.aprobacion === 'aprobado' && c.modo === 'humano' && <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] uppercase tracking-wider text-amber-800">Persona</span>}
                        {c.pedidos_pendientes > 0 && <span className="rounded-full bg-sky-50 px-2 py-0.5 text-[10px] uppercase tracking-wider text-sky-700">Pedido pendiente</span>}
                        <Ventana desde={c.ultimo_entrante_at} compacto soloSiQuedaPoco />
                    </div>
                </div>
            </Link>
            <div className="absolute right-2 top-9 opacity-0 transition-opacity focus-within:opacity-100 group-hover:opacity-100 [@media(hover:none)]:opacity-100">
                <MenuAcciones
                    etiqueta={`Opciones del chat con ${c.nombre}`}
                    className="grid h-7 w-7 place-items-center rounded-full bg-white/90 text-joya-gray shadow-sm hover:text-vino"
                    boton={<Icono nombre="flechaAbajo" className="h-4 w-4" grosor={2} />}
                    opciones={acciones(c)}
                />
            </div>
        </li>
    );
}

export default function ListaChats({ contactos, resultados, conteos, filtro, vista, seleccionadoId, acciones, className = '' }) {
    const [q, setQ] = useState(filtro ?? '');
    const primera = useRef(true);
    const busca = filtro !== '';

    // Searches while typing (a moment after the last key).
    useEffect(() => {
        if (primera.current) {
            primera.current = false;
            return;
        }
        const timer = setTimeout(() => {
            if (q.trim() === (filtro ?? '')) return;
            router.get(urlChats({ c: seleccionadoId, q: q.trim(), vista }), {}, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ['contactos', 'resultados', 'conteos', 'filtro', 'vista'],
            });
        }, 350);
        return () => clearTimeout(timer);
    }, [q]);

    const cambiarVista = (clave) =>
        router.get(urlChats({ c: seleccionadoId, vista: clave }), {}, { preserveState: true, preserveScroll: true, only: ['contactos', 'resultados', 'conteos', 'filtro', 'vista'] });

    return (
        <aside className={`min-h-0 flex-col rounded-[18px] border border-joya-border bg-white lg:overflow-hidden ${className}`}>
            <div className="sticky top-16 z-20 space-y-2.5 rounded-t-[18px] border-b border-joya-border bg-white p-3 lg:static">
                <label className="relative block">
                    <span className="sr-only">Buscar</span>
                    <Icono nombre="buscar" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-joya-gray" />
                    <input
                        type="search"
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        onKeyDown={(e) => e.key === 'Escape' && setQ('')}
                        placeholder="Buscar nombre, número o mensaje"
                        enterKeyHint="search"
                        className="w-full rounded-full border-0 bg-humo py-2.5 pl-9 pr-9 text-sm placeholder:text-joya-gray focus:ring-2 focus:ring-vino/25 [&::-webkit-search-cancel-button]:hidden"
                    />
                    {q && (
                        <button type="button" onClick={() => setQ('')} className="absolute right-2.5 top-1/2 -translate-y-1/2 rounded-full p-1 text-joya-gray hover:text-vino" aria-label="Borrar búsqueda">
                            <Icono nombre="cerrar" className="h-4 w-4" />
                        </button>
                    )}
                </label>
                {!busca && (
                    <div className="-mx-3 flex gap-1.5 overflow-x-auto px-3 pb-0.5 [scrollbar-width:none]">
                        {PESTANAS.map((p) => {
                            const n = p.clave === 'todos' ? 0 : conteos?.[p.clave] ?? 0;
                            return (
                                <button
                                    key={p.clave}
                                    type="button"
                                    onClick={() => cambiarVista(p.clave)}
                                    className={`shrink-0 rounded-full px-3 py-1 text-[13px] transition-colors ${vista === p.clave ? 'bg-vino text-white' : 'bg-humo text-joya-gray hover:text-vino'}`}
                                >
                                    {p.texto}
                                    {n > 0 && <span className={`ml-1.5 text-[11px] ${vista === p.clave ? 'text-white/80' : 'text-vino'}`}>{n}</span>}
                                </button>
                            );
                        })}
                    </div>
                )}
            </div>

            <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">
                {busca && <div className="px-4 pb-1 pt-3 text-[11px] font-medium uppercase tracking-wider text-joya-gray">Chats</div>}
                <ul className="divide-y divide-joya-border/60">
                    {contactos.map((c) => (
                        <FilaChat key={c.id} c={c} activo={seleccionadoId === c.id} filtro={filtro} vista={vista} acciones={acciones} />
                    ))}
                </ul>
                {contactos.length === 0 && <p className="px-6 py-8 text-center text-sm text-joya-gray">{busca ? 'Ningún nombre o número coincide.' : VACIO[vista]}</p>}

                {busca && (
                    <>
                        <div className="border-t border-joya-border px-4 pb-1 pt-3 text-[11px] font-medium uppercase tracking-wider text-joya-gray">Mensajes</div>
                        {resultados.length === 0 && <p className="px-6 py-6 text-center text-sm text-joya-gray">Ningún mensaje contiene «{filtro}».</p>}
                        <ul className="divide-y divide-joya-border/60">
                            {resultados.map((r) => (
                                <li key={r.id}>
                                    <Link href={urlChats({ c: r.id_contacto, m: r.id, q: filtro })} preserveState className="block px-4 py-2.5 hover:bg-humo">
                                        <div className="flex items-baseline justify-between gap-2">
                                            <span className="truncate text-sm font-medium text-tinta">{r.contacto}</span>
                                            <span className="shrink-0 text-[11px] text-joya-gray">{fechaCorta(r.fecha)}</span>
                                        </div>
                                        <p className="mt-0.5 line-clamp-2 text-[13px] text-joya-gray">
                                            {r.direccion === 'saliente' && (r.autor === 'bot' ? 'Bot: ' : 'Tú: ')}
                                            {r.direccion === 'interno' && 'Para el bot: '}
                                            <Resaltado texto={r.texto} buscado={filtro} />
                                        </p>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </div>
        </aside>
    );
}
