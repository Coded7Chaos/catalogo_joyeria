import { Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import WhatsappLayout, { dinero, tarjeta } from '@/Components/Admin/Whatsapp';

function urlAuditoria(filtros) {
    const params = new URLSearchParams(Object.entries(filtros).filter(([, v]) => v));
    const texto = params.toString();
    return `/admin/whatsapp/auditoria${texto ? `?${texto}` : ''}`;
}

/** Day and exact time, so two changes close together can be told apart. */
function momento(iso) {
    return new Date(iso).toLocaleString('es-BO', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' });
}

const campo = 'max-w-full rounded-full border border-joya-border bg-white px-4 py-2 text-sm focus:border-vino focus:ring-2 focus:ring-vino/25';

function Valor({ valor, formato }) {
    if (valor === null || valor === undefined || valor === '') return <span className="italic text-joya-gray">vacío</span>;
    if (formato === 'imagen') {
        return (
            <a href={valor} target="_blank" rel="noreferrer">
                <img src={valor} alt="" className="h-14 w-14 rounded-md border border-joya-border object-cover" />
            </a>
        );
    }
    if (formato === 'dinero') return <span>{dinero(valor)}</span>;
    if (valor === '1' || valor === '0') return <span>{valor === '1' ? 'Sí' : 'No'}</span>;
    return <span className="whitespace-pre-line break-words">{String(valor)}</span>;
}

function Cambios({ cambios }) {
    const [abierto, setAbierto] = useState(cambios.length <= 3 && cambios.every((c) => String(c.antes ?? '').length + String(c.despues ?? '').length < 300));
    if (cambios.length === 0) return null;

    if (!abierto) {
        return (
            <button type="button" onClick={() => setAbierto(true)} className="mt-1 text-xs text-vino underline underline-offset-4">
                Ver {cambios.length === 1 ? 'el cambio' : `los ${cambios.length} cambios`}
            </button>
        );
    }

    return (
        <dl className="mt-2 space-y-2 rounded-xl bg-humo/70 p-3 text-xs">
            {cambios.map((c, i) => (
                <div key={i} className="grid gap-1 sm:grid-cols-[10rem_1fr]">
                    <dt className="font-medium text-tinta">{c.campo}</dt>
                    <dd className="flex flex-wrap items-center gap-2 text-joya-gray">
                        <span className="max-w-full rounded-md bg-white px-2 py-1 line-through decoration-red-300">
                            <Valor valor={c.antes} formato={c.formato} />
                        </span>
                        <span aria-hidden="true">→</span>
                        <span className="max-w-full rounded-md bg-white px-2 py-1 text-tinta">
                            <Valor valor={c.despues} formato={c.formato} />
                        </span>
                    </dd>
                </div>
            ))}
        </dl>
    );
}

function Filtros({ filtros, tipos, personas }) {
    const [texto, setTexto] = useState({ pedido: filtros.pedido ?? '', q: filtros.q ?? '' });
    const primera = useRef(true);
    const ir = (cambios) => router.get(urlAuditoria({ ...filtros, ...cambios }), {}, { preserveState: true, preserveScroll: true, replace: true });

    // The two text boxes search a moment after typing stops.
    useEffect(() => {
        if (primera.current) {
            primera.current = false;
            return;
        }
        const t = setTimeout(() => ir(texto), 350);
        return () => clearTimeout(t);
    }, [texto.pedido, texto.q]);

    const hayFiltros = Object.values(filtros).some(Boolean);

    return (
        <div className="mb-5 flex flex-wrap items-center gap-2">
            <select value={filtros.tipo} onChange={(e) => ir({ tipo: e.target.value })} className={`${campo} pr-9`} aria-label="Qué cambió">
                <option value="">Todo</option>
                {Object.entries(tipos).map(([clave, nombre]) => (
                    <option key={clave} value={clave}>
                        {nombre}
                    </option>
                ))}
            </select>
            <select value={filtros.quien} onChange={(e) => ir({ quien: e.target.value })} className={`${campo} pr-9`} aria-label="Quién">
                <option value="">Todas las personas y el bot</option>
                <option value="bot">Solo el bot</option>
                {personas.map((p) => (
                    <option key={p.id} value={p.id}>
                        {p.nombre}
                    </option>
                ))}
            </select>
            <input
                type="search"
                inputMode="numeric"
                value={texto.pedido}
                onChange={(e) => setTexto((t) => ({ ...t, pedido: e.target.value.replace(/\D/g, '') }))}
                placeholder="Nº de pedido"
                aria-label="Número de pedido"
                className={`${campo} w-36`}
            />
            <input type="search" value={texto.q} onChange={(e) => setTexto((t) => ({ ...t, q: e.target.value }))} placeholder="Buscar en lo que pasó" aria-label="Buscar" className={`${campo} min-w-0 flex-1 sm:max-w-xs`} />
            {hayFiltros && (
                <Link href="/admin/whatsapp/auditoria" className="text-sm text-joya-gray underline underline-offset-4 hover:text-vino">
                    Quitar filtros
                </Link>
            )}
        </div>
    );
}

export default function Auditoria({ registros, filtros, tipos, personas }) {
    return (
        <WhatsappLayout activa="auditoria" titulo="Auditoría" descripcion="Quién cambió qué y cuándo: pedidos, chats, contactos, QR y la información del bot. También lo que el bot hizo por su cuenta. Nada de aquí se puede borrar.">
            <Filtros filtros={filtros} tipos={tipos} personas={personas} />

            {registros.data.length === 0 ? (
                <div className={`${tarjeta} p-10 text-center text-sm text-joya-gray`}>{Object.values(filtros).some(Boolean) ? 'No hay cambios con esos filtros.' : 'Todavía no hay cambios registrados.'}</div>
            ) : (
                <ol className={`${tarjeta} divide-y divide-joya-border`}>
                    {registros.data.map((r) => (
                        <li key={r.id} className="flex gap-3 px-4 py-3 sm:px-5">
                            <span className={`mt-0.5 grid h-8 w-8 shrink-0 place-items-center rounded-full text-xs font-medium ${r.es_bot ? 'bg-sky-50 text-sky-700' : 'bg-rosa/60 text-vino'}`} aria-hidden="true">
                                {r.es_bot ? '🤖' : r.autor.trim().charAt(0).toUpperCase()}
                            </span>
                            <div className="min-w-0 flex-1">
                                <div className="flex flex-wrap items-baseline gap-x-2 text-sm">
                                    <span className="font-medium text-tinta">{r.autor}</span>
                                    <span className="text-xs text-joya-gray">{momento(r.fecha)}</span>
                                    <span className="rounded-full bg-humo px-2 py-0.5 text-[10px] uppercase tracking-wider text-joya-gray">{r.tipo_texto}</span>
                                </div>
                                <p className="text-sm text-tinta">
                                    {r.descripcion}{' '}
                                    {r.enlace && (
                                        <Link href={r.enlace} className="whitespace-nowrap text-xs text-vino underline underline-offset-4">
                                            Ver
                                        </Link>
                                    )}
                                </p>
                                <Cambios cambios={r.cambios} />
                            </div>
                        </li>
                    ))}
                </ol>
            )}

            {registros.last_page > 1 && (
                <div className="mt-6 flex flex-wrap justify-center gap-2">
                    {registros.links.map((l, i) =>
                        l.url ? <Link key={i} href={l.url} preserveScroll className={`rounded-full px-3 py-1 text-sm ${l.active ? 'bg-vino text-white' : 'text-joya-gray'}`} dangerouslySetInnerHTML={{ __html: l.label }} /> : null,
                    )}
                </div>
            )}
        </WhatsappLayout>
    );
}
