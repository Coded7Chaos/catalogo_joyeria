import { Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import EditorPedido from '@/Components/Admin/Chats/EditorPedido';
import WhatsappLayout, { boton, botonSuave, dinero, fecha, input, tarjeta, Ventana } from '@/Components/Admin/Whatsapp';

const pestanas = [
    { key: 'por_cobrar', label: 'Por cobrar' },
    { key: 'por_entregar', label: 'Pagados · por entregar' },
    { key: 'entregados', label: 'Entregados' },
    { key: 'cancelados', label: 'Cancelados' },
];

const mantener = { preserveScroll: true };

function urlPedidos({ estado, q, pedido }) {
    const params = new URLSearchParams();
    if (pedido) params.set('pedido', pedido);
    if (q) params.set('q', q);
    if (!q && !pedido && estado && estado !== 'por_cobrar') params.set('estado', estado);
    const texto = params.toString();
    return `/admin/whatsapp/pedidos${texto ? `?${texto}` : ''}`;
}

/** What the order's badge says. */
function estadoDe(p) {
    if (p.estado === 'cancelado') return ['Cancelado', 'bg-gray-100 text-gray-600'];
    if (p.estado === 'pendiente') return p.pagado > 0 ? ['Pago parcial', 'bg-amber-100 text-amber-800'] : ['Por cobrar', 'bg-amber-100 text-amber-800'];
    if (p.entregado_at) return ['Entregado', 'bg-sky-100 text-sky-800'];
    return ['Pagado · por entregar', 'bg-emerald-100 text-emerald-800'];
}

function EnviarQr({ pedido }) {
    const enviar = (datos) => router.post(`/admin/whatsapp/pedidos/${pedido.id}/qr`, datos, { ...mantener, forceFormData: !!datos.imagen });
    const parcial = pedido.pagado > 0;

    return (
        <div className="rounded-xl border border-dashed border-amber-300 bg-amber-50/60 p-3 text-sm">
            <p className="mb-2 text-amber-800">
                {parcial ? `Para cobrar el resto, envía un QR de ${dinero(pedido.saldo)}` : `Este pedido no tiene QR. Haz uno de ${dinero(pedido.saldo)}`} en la app del banco y súbelo, o usa uno que ya tengas de ese monto o de monto libre.
            </p>
            <div className="flex flex-wrap items-center gap-2">
                {pedido.qrs_disponibles.map((qr) => (
                    <button key={qr.id} onClick={() => enviar({ id_qr: qr.id })} className={botonSuave}>
                        Enviar QR {Number(qr.monto) === 0 ? 'de monto libre' : `#${qr.id}`}
                        {qr.descripcion ? ` (${qr.descripcion})` : ''}
                    </button>
                ))}
                <label className="cursor-pointer rounded-full border border-joya-border bg-white px-4 py-2 text-sm hover:border-vino hover:text-vino">
                    Subir QR y enviarlo
                    <input type="file" accept="image/png,image/jpeg" className="hidden" onChange={(e) => e.target.files[0] && enviar({ imagen: e.target.files[0] })} />
                </label>
            </div>
        </div>
    );
}

/** Paid so far and still owed, with every payment and its receipt. */
function Cobro({ p }) {
    if (p.estado === 'cancelado' || (p.pagado <= 0 && p.pagos.length === 0)) return null;
    const porcentaje = Math.min(100, Math.round((p.pagado / p.total) * 100));
    const aceptado = p.estado === 'pagado' && p.saldo > 0;

    return (
        <div className="mt-4 rounded-xl border border-joya-border p-4 text-sm">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <span className="text-tinta">
                    Pagó <strong>{dinero(p.pagado)}</strong> de {dinero(p.total)}
                </span>
                {p.estado === 'pendiente' && p.saldo > 0 && <span className="font-medium text-amber-800">Falta {dinero(p.saldo)}</span>}
                {aceptado && <span className="text-joya-gray">Se aceptó con {dinero(p.saldo)} menos</span>}
            </div>
            <div className="mt-2 h-2 overflow-hidden rounded-full bg-humo">
                <div className={`h-full rounded-full ${porcentaje >= 100 || p.estado === 'pagado' ? 'bg-emerald-500' : 'bg-amber-400'}`} style={{ width: `${porcentaje}%` }} />
            </div>
            {p.pagos.length > 0 && (
                <ul className="mt-3 space-y-1 text-xs text-joya-gray">
                    {p.pagos.map((pago, i) => (
                        <li key={i} className="flex flex-wrap items-center gap-x-2">
                            <span className="font-medium text-tinta">{dinero(pago.monto)}</span>
                            <span>
                                · {fecha(pago.fecha)}
                                {pago.por && ` · verificó ${pago.por}`}
                            </span>
                            {pago.comprobante && (
                                <a href={pago.comprobante} target="_blank" rel="noreferrer" className="text-vino underline underline-offset-2">
                                    ver comprobante
                                </a>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function Nota({ p }) {
    const [editando, setEditando] = useState(false);
    const [texto, setTexto] = useState(p.nota ?? '');
    useEffect(() => setTexto(p.nota ?? ''), [p.nota]);

    const guardar = (valor) => router.post(`/admin/whatsapp/pedidos/${p.id}/nota`, { nota: valor }, { ...mantener, onSuccess: () => setEditando(false) });

    if (editando) {
        return (
            <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3">
                <textarea value={texto} onChange={(e) => setTexto(e.target.value)} rows={2} maxLength={2000} autoFocus placeholder="Por ejemplo: paga el resto en la entrega, quiere que le avisen antes…" className="w-full rounded-lg border-amber-200 bg-white text-sm focus:border-vino focus:ring-vino/25" />
                <div className="mt-2 flex flex-wrap justify-end gap-2">
                    {p.nota && (
                        <button onClick={() => guardar('')} className="mr-auto text-xs text-red-700 hover:underline">
                            Borrar nota
                        </button>
                    )}
                    <button onClick={() => setEditando(false)} className={botonSuave}>
                        Cancelar
                    </button>
                    <button onClick={() => guardar(texto.trim())} className={boton}>
                        Guardar nota
                    </button>
                </div>
            </div>
        );
    }

    return p.nota ? (
        <button onClick={() => setEditando(true)} className="mt-4 flex w-full items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-left text-sm text-amber-900 hover:bg-amber-100/70">
            <span aria-hidden="true">📝</span>
            <span className="flex-1 whitespace-pre-line">{p.nota}</span>
            <span className="text-xs text-amber-700 underline">Editar</span>
        </button>
    ) : (
        <button onClick={() => setEditando(true)} className="mt-3 text-xs text-joya-gray underline underline-offset-4 hover:text-vino">
            + Agregar nota
        </button>
    );
}

/** The actions on an order still being paid. */
function Cobrar({ p }) {
    const [modo, setModo] = useState(null); // 'verificar' | 'parcial' | 'aceptar'
    const [monto, setMonto] = useState('');
    const [pedirResto, setPedirResto] = useState(false);
    // If a person is attending the chat, they usually tell the customer themselves.
    const [avisar, setAvisar] = useState(p.contacto?.atiende !== 'persona');
    const parcial = p.pagado > 0;
    const llega = Number(monto) || 0;

    if (modo === 'verificar' || modo === 'aceptar') {
        return (
            <div className="mt-4 flex flex-wrap items-center gap-2 border-t border-joya-border pt-4">
                <span className="text-sm text-tinta">
                    {modo === 'aceptar'
                        ? `¿Dar el pedido por pagado con los ${dinero(p.pagado)} que llegaron? No se cobrarán los ${dinero(p.saldo)} que faltan.`
                        : parcial
                          ? `¿Revisaste el comprobante y confirmas que ya llegó el resto (${dinero(p.saldo)})?`
                          : `¿Revisaste el comprobante y confirmas que ${dinero(p.total)} ya llegó a la cuenta?`}
                </span>
                {p.contacto && (
                    <label className="flex w-full items-start gap-2 text-sm text-tinta">
                        <input type="checkbox" checked={avisar} onChange={(e) => setAvisar(e.target.checked)} className="mt-0.5 rounded border-joya-border text-vino focus:ring-vino/25" />
                        <span>
                            Avisarle por WhatsApp que su pago está confirmado
                            <span className="block text-xs text-joya-gray">
                                El bot lee el chat antes de escribir: si ya se lo dijiste, no le escribe nada, y si falta, le pregunta dónde recoger.
                                {p.contacto.atiende === 'persona' && ' Ahora tú estás atendiendo este chat.'}
                            </span>
                        </span>
                    </label>
                )}
                <button onClick={() => router.post(`/admin/whatsapp/pedidos/${p.id}/verificar`, { aceptar: modo === 'aceptar', avisar }, mantener)} className={boton}>
                    {modo === 'aceptar' ? 'Sí, darlo por pagado' : 'Sí, pago verificado'}
                </button>
                <button onClick={() => setModo(null)} className={botonSuave}>
                    No todavía
                </button>
            </div>
        );
    }

    if (modo === 'parcial') {
        const falta = Math.max(0, Math.round((p.saldo - llega) * 100) / 100);
        return (
            <form
                className="mt-4 space-y-3 border-t border-joya-border pt-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    router.post(`/admin/whatsapp/pedidos/${p.id}/parcial`, { monto, pedir_resto: pedirResto }, { ...mantener, onSuccess: () => setModo(null) });
                }}
            >
                <div className="flex flex-wrap items-end gap-3">
                    <label className="text-sm">
                        <span className="mb-1 block text-joya-gray">¿Cuánto llegó{parcial ? ' ahora' : ''}?</span>
                        <span className="relative block">
                            <span className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-joya-gray">Bs</span>
                            <input type="number" inputMode="decimal" step="0.01" min="0.01" max={p.saldo} value={monto} onChange={(e) => setMonto(e.target.value)} autoFocus required className={`${input} w-36 pl-9`} />
                        </span>
                    </label>
                    {llega > 0 && llega < p.saldo && (
                        <p className="pb-2 text-sm text-amber-800">
                            Quedará pagado {dinero(p.pagado + llega)}. Falta <strong>{dinero(falta)}</strong>.
                        </p>
                    )}
                    {llega >= p.saldo && <p className="pb-2 text-sm text-joya-gray">Eso ya cubre lo que falta: usa «Pago verificado».</p>}
                </div>
                <label className="flex items-start gap-2 text-sm text-tinta">
                    <input type="checkbox" checked={pedirResto} onChange={(e) => setPedirResto(e.target.checked)} className="mt-0.5 rounded border-joya-border text-vino focus:ring-vino/25" />
                    <span>
                        Que el bot le pida el resto ahora por WhatsApp
                        <span className="block text-xs text-joya-gray">Si no lo marcas, no se le escribe nada: puedes pedírselo después, escribirle tú o aceptar el pedido así.</span>
                    </span>
                </label>
                <div className="flex flex-wrap gap-2">
                    <button type="submit" disabled={!(llega > 0 && llega < p.saldo)} className={`${boton} disabled:opacity-50`}>
                        Guardar pago parcial
                    </button>
                    <button type="button" onClick={() => setModo(null)} className={botonSuave}>
                        Cancelar
                    </button>
                </div>
            </form>
        );
    }

    return (
        <div className="mt-4 flex flex-wrap items-center gap-2 border-t border-joya-border pt-4">
            <button onClick={() => setModo('verificar')} className={boton}>
                {parcial ? `Llegó el resto (${dinero(p.saldo)})` : 'Pago verificado'}
            </button>
            <button onClick={() => setModo('parcial')} className={botonSuave}>
                Pago parcial
            </button>
            {parcial && (
                <>
                    <button onClick={() => router.post(`/admin/whatsapp/pedidos/${p.id}/pedir-resto`, {}, mantener)} className={botonSuave}>
                        Que el bot pida el resto
                    </button>
                    <button onClick={() => setModo('aceptar')} className={botonSuave}>
                        Dar por pagado así
                    </button>
                </>
            )}
            <button
                onClick={() => confirm(`¿Cancelar el pedido #${p.id}?${parcial ? ` Ya pagó ${dinero(p.pagado)}: tendrás que devolvérselo o acordarlo con el cliente.` : ''}`) && router.post(`/admin/whatsapp/pedidos/${p.id}/cancelar`, {}, mantener)}
                className="ml-auto text-sm text-joya-gray underline underline-offset-4 hover:text-red-700"
            >
                Cancelar pedido
            </button>
        </div>
    );
}

function Pedido({ p, alAviso }) {
    const [etiqueta, color] = estadoDe(p);
    const [editando, setEditando] = useState(false);
    const editable = p.estado !== 'cancelado' && p.edicion?.id_contacto;

    return (
        <li className={`${tarjeta} p-4 sm:p-5`}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="text-lg font-medium text-tinta">Pedido #{p.id}</span>
                        <span className={`rounded-full px-2.5 py-0.5 text-[11px] uppercase tracking-wider ${color}`}>{etiqueta}</span>
                        {editable && (
                            <button type="button" onClick={() => setEditando(true)} className="rounded-full border border-joya-border px-3 py-0.5 text-xs text-joya-gray hover:border-vino hover:text-vino">
                                Editar pedido
                            </button>
                        )}
                    </div>
                    <div className="text-xs text-joya-gray">Venta del {fecha(p.fecha)}</div>
                </div>
                <div className="text-right">
                    <div className="text-2xl font-medium text-tinta">{dinero(p.total)}</div>
                    {p.estado === 'pendiente' && p.pagado > 0 && <div className="text-sm font-medium text-amber-800">Falta {dinero(p.saldo)}</div>}
                    {p.verificado_por && (
                        <div className="text-xs text-joya-gray">
                            Verificado por {p.verificado_por} · {fecha(p.verificado_at)}
                        </div>
                    )}
                </div>
            </div>

            <dl className="mt-4 grid gap-3 rounded-xl bg-humo/70 p-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <dt className="text-[11px] uppercase tracking-wider text-joya-gray">Nombre y apellido</dt>
                    <dd className="font-medium text-tinta">{p.comprador || <span className="font-normal text-joya-gray">Todavía no lo dio</span>}</dd>
                </div>
                <div>
                    <dt className="text-[11px] uppercase tracking-wider text-joya-gray">Contacto</dt>
                    <dd className="text-tinta">{p.contacto ? `+${p.contacto.wa_id}` : '—'}</dd>
                    {p.contacto && p.contacto.nombre !== p.comprador && <dd className="text-xs text-joya-gray">En WhatsApp: {p.contacto.nombre}</dd>}
                    {p.contacto && p.estado !== 'cancelado' && !p.entregado_at && (
                        <dd className="mt-1">
                            <Ventana desde={p.contacto.ultimo_entrante_at} compacto />
                        </dd>
                    )}
                </div>
                <div>
                    <dt className="text-[11px] uppercase tracking-wider text-joya-gray">Punto de entrega</dt>
                    <dd className="text-tinta">{p.punto_entrega || <span className="text-joya-gray">Todavía no lo eligió</span>}</dd>
                </div>
                <div className="flex items-center sm:justify-end">
                    {p.contacto && (
                        <Link href={`/admin/whatsapp?c=${p.contacto.id}`} className={botonSuave}>
                            Ver chat
                        </Link>
                    )}
                </div>
            </dl>

            <div className="mt-4 grid gap-4 md:grid-cols-[1fr_auto]">
                <div className="min-w-0 space-y-3">
                    {p.items.length > 0 && (
                        <ul className="flex flex-wrap gap-3">
                            {p.items.map((it, i) => (
                                <li key={i} className="w-28 text-xs sm:w-36">
                                    {it.imagen ? (
                                        <a href={it.imagen} target="_blank" rel="noreferrer">
                                            <img src={it.imagen} alt={it.descripcion} className="aspect-square w-full rounded-lg border border-joya-border object-cover" />
                                        </a>
                                    ) : (
                                        <div className="grid aspect-square w-full place-items-center rounded-lg border border-dashed border-joya-border text-joya-gray">Sin captura</div>
                                    )}
                                    <div className="mt-1 font-medium text-tinta">
                                        {it.cantidad} × {dinero(it.precio)}
                                    </div>
                                    <div className="text-joya-gray">{it.descripcion}</div>
                                </li>
                            ))}
                        </ul>
                    )}
                    <ul className="text-sm">
                        {p.productos.map((d, i) => (
                            <li key={i} className="flex justify-between gap-3 border-b border-joya-border/60 py-1.5">
                                <span>
                                    {d.cantidad} × {d.nombre} {d.sku && <span className="text-xs text-joya-gray">({d.sku})</span>}
                                </span>
                                <span>{dinero(d.subtotal)}</span>
                            </li>
                        ))}
                    </ul>
                    {p.items.length === 0 && p.observaciones && <p className="whitespace-pre-line text-xs text-joya-gray">{p.observaciones}</p>}
                    {p.estado === 'pendiente' && (!p.qr || p.pagado > 0) && <EnviarQr pedido={p} />}
                </div>

                <div className="flex gap-3">
                    {p.qr && (
                        <a href={p.qr.url} target="_blank" rel="noreferrer" className="text-center text-[11px] text-joya-gray">
                            <img src={p.qr.url} alt="QR enviado" className="h-28 w-28 rounded-lg border border-joya-border object-contain" />
                            QR enviado
                        </a>
                    )}
                    {p.comprobante ? (
                        <a href={p.comprobante} target="_blank" rel="noreferrer" className="text-center text-[11px] text-joya-gray" title="Abrir el comprobante en grande">
                            <img src={p.comprobante} alt="Comprobante de pago" className="h-44 w-28 rounded-lg border border-joya-border object-cover object-top" />
                            {p.pagado > 0 ? 'Comprobante nuevo' : 'Comprobante'}
                            {p.lectura && p.estado === 'pendiente' && <LecturaComprobante lectura={p.lectura} />}
                        </a>
                    ) : (
                        p.estado === 'pendiente' && <div className="grid h-44 w-28 place-items-center rounded-lg border border-dashed border-joya-border p-2 text-center text-[11px] text-joya-gray">{p.pagado > 0 ? 'Sin comprobante del resto' : 'Sin comprobante todavía'}</div>
                    )}
                </div>
            </div>

            <Cobro p={p} />
            <Nota p={p} />

            {p.estado === 'pagado' && (
                <div className="mt-4 flex flex-wrap items-center gap-3 border-t border-joya-border pt-4">
                    {p.entregado_at ? (
                        <>
                            <span className="rounded-full bg-emerald-50 px-3 py-1 text-sm text-emerald-700">✓ Entregado · {fecha(p.entregado_at)}</span>
                            <button onClick={() => router.post(`/admin/whatsapp/pedidos/${p.id}/entregado`, {}, mantener)} className="text-xs text-joya-gray underline hover:text-vino">
                                Deshacer
                            </button>
                        </>
                    ) : (
                        <>
                            <button onClick={() => router.post(`/admin/whatsapp/pedidos/${p.id}/entregado`, {}, mantener)} className={boton}>
                                Marcar como entregado
                            </button>
                            <span className="text-xs text-joya-gray">
                                {p.aviso_ventana_at && <>Aviso de 24 h enviado · {fecha(p.aviso_ventana_at)}. </>}
                                Hasta que lo marques, si la ventana de 24 h está por cerrarse le escribimos para que nos responda.
                            </span>
                        </>
                    )}
                </div>
            )}

            {p.estado === 'pendiente' && <Cobrar p={p} />}

            {editable && (
                <EditorPedido
                    abierto={editando}
                    alCerrar={() => setEditando(false)}
                    idContacto={p.edicion.id_contacto}
                    pedido={p.edicion}
                    ventanaAbierta={Boolean(p.contacto?.ultimo_entrante_at) && Date.now() - new Date(p.contacto.ultimo_entrante_at).getTime() < 24 * 3600 * 1000}
                    alGuardar={(aviso) => router.reload({ preserveScroll: true, onSuccess: () => alAviso(aviso) })}
                />
            )}
        </li>
    );
}

const lupa = (
    <svg className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-joya-gray" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
        <path strokeLinecap="round" strokeLinejoin="round" d="m21 21-5.2-5.2M10.5 18a7.5 7.5 0 1 0 0-15 7.5 7.5 0 0 0 0 15Z" />
    </svg>
);

const cajaBusqueda = 'w-full rounded-full border border-joya-border bg-white py-2.5 pl-9 pr-9 text-sm placeholder:text-joya-gray focus:border-vino focus:ring-2 focus:ring-vino/25 [&::-webkit-search-cancel-button]:hidden';

function CajaBusqueda({ etiqueta, valor, alCambiar, className, ...resto }) {
    return (
        <label className={`relative block w-full ${className}`}>
            <span className="sr-only">{etiqueta}</span>
            {lupa}
            <input type="search" enterKeyHint="search" value={valor} onChange={(e) => alCambiar(e.target.value)} className={cajaBusqueda} {...resto} />
            {valor && (
                <button type="button" onClick={() => alCambiar('')} className="absolute right-3 top-1/2 -translate-y-1/2 text-joya-gray hover:text-vino" aria-label={`Borrar ${etiqueta.toLowerCase()}`}>
                    ✕
                </button>
            )}
        </label>
    );
}

/** Two searches: the exact order number, and the name (WhatsApp, contact or delivery name). */
function Buscador({ filtro, numero, estado }) {
    const [q, setQ] = useState(filtro ?? '');
    const [pedido, setPedido] = useState(numero ?? '');
    const primera = useRef(true);

    useEffect(() => {
        if (primera.current) {
            primera.current = false;
            return;
        }
        const t = setTimeout(() => router.get(urlPedidos({ estado, q: q.trim(), pedido }), {}, { preserveState: true, replace: true }), 350);
        return () => clearTimeout(t);
    }, [q, pedido]);

    return (
        <div className="flex w-full gap-2 sm:max-w-lg">
            <CajaBusqueda
                etiqueta="Número de pedido"
                valor={pedido}
                alCambiar={(v) => setPedido(v.replace(/\D/g, ''))}
                inputMode="numeric"
                placeholder="Nº de pedido"
                className="max-w-[9.5rem] shrink-0"
            />
            <CajaBusqueda etiqueta="Nombre" valor={q} alCambiar={setQ} placeholder="Buscar por nombre" className="min-w-0 flex-1" />
        </div>
    );
}

/** What the bot read on the receipt: a help, the payment is still checked in the bank. */
function LecturaComprobante({ lectura }) {
    const leido = [lectura.monto != null && dinero(lectura.monto), lectura.fecha && lectura.fecha.split('-').reverse().join('/')].filter(Boolean).join(' · ');

    return (
        <span
            className={`mt-1 block w-28 rounded-md px-1.5 py-1 text-left text-[10px] leading-snug ${lectura.cuadra ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-800'}`}
            title={lectura.cuadra ? 'El bot leyó el comprobante y cuadra con el pedido. Igual revisa en el banco que el pago llegó.' : lectura.problemas.join('; ')}
        >
            <strong className="block">{lectura.cuadra ? 'El bot leyó: cuadra' : 'El bot leyó: revisar'}</strong>
            {leido}
            {!lectura.cuadra && lectura.problemas.length > 0 && <span className="block">{lectura.problemas.join('; ')}</span>}
        </span>
    );
}

export default function Pedidos({ pedidos, estado, filtro, numero, conteos }) {
    const buscando = Boolean(filtro || numero);
    const busqueda = [numero && `el nº #${numero}`, filtro && `«${filtro}»`].filter(Boolean).join(' y ');
    const [aviso, setAviso] = useState('');
    const pdf = `/admin/whatsapp/pedidos/etiquetas?${new URLSearchParams(buscando ? Object.fromEntries(Object.entries({ pedido: numero, q: filtro }).filter(([, v]) => v)) : { estado })}`;

    return (
        <WhatsappLayout activa="pedidos" titulo="Pedidos por WhatsApp" descripcion="Revisa el comprobante y en la app del banco que el pago llegó; luego marca el pedido como pagado o con pago parcial. Marcarlo pagado le avisa al cliente.">
            <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <Buscador filtro={filtro} numero={numero} estado={estado} />
                {pedidos.total > 0 && (
                    <a href={pdf} className={`${botonSuave} inline-flex items-center justify-center gap-2`}>
                        <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
                            <path strokeLinecap="round" strokeLinejoin="round" d="M12 3v12m0 0 4-4m-4 4-4-4M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2" />
                        </svg>
                        Etiquetas para imprimir (PDF)
                    </a>
                )}
            </div>

            <div className="-mx-4 mb-4 flex gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:flex-wrap sm:px-0">
                {pestanas.map((f) => (
                    <Link
                        key={f.key}
                        href={urlPedidos({ estado: f.key })}
                        preserveScroll
                        className={`shrink-0 rounded-full border px-4 py-1.5 text-sm ${!buscando && estado === f.key ? 'border-vino bg-vino text-white' : 'border-joya-border bg-white text-joya-gray hover:text-vino'}`}
                    >
                        {f.label}
                        {conteos[f.key] > 0 && <span className="ml-1.5 opacity-80">{conteos[f.key]}</span>}
                    </Link>
                ))}
            </div>

            {buscando ? (
                <p className="mb-4 text-sm text-joya-gray">
                    {pedidos.total} {pedidos.total === 1 ? 'pedido' : 'pedidos'} con {busqueda}, en todas las pestañas.
                </p>
            ) : (
                estado === 'por_cobrar' &&
                conteos.por_cobrar > 0 && (
                    <div className="mb-4 flex flex-wrap items-baseline gap-x-3 gap-y-1 rounded-2xl border border-amber-200 bg-amber-50 px-5 py-3">
                        <span className="text-sm text-amber-900">Total por cobrar</span>
                        <span className="text-2xl font-medium text-amber-900">{dinero(conteos.deuda)}</span>
                        <span className="text-xs text-amber-800">
                            {conteos.por_cobrar} {conteos.por_cobrar === 1 ? 'pedido' : 'pedidos'}
                            {conteos.parciales > 0 && `, ${conteos.parciales} con pago parcial`}
                        </span>
                    </div>
                )
            )}

            {aviso && (
                <div className="mb-4 flex items-start justify-between gap-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm font-medium text-green-700">
                    <span>{aviso}</span>
                    <button type="button" onClick={() => setAviso('')} className="text-green-700/70 hover:text-green-900" aria-label="Cerrar aviso">
                        ✕
                    </button>
                </div>
            )}

            {pedidos.data.length === 0 ? (
                <div className={`${tarjeta} p-10 text-center text-sm text-joya-gray`}>{buscando ? 'Ningún pedido coincide con la búsqueda.' : 'No hay pedidos aquí.'}</div>
            ) : (
                <ul className="space-y-4">
                    {pedidos.data.map((p) => (
                        <Pedido key={p.id} p={p} alAviso={setAviso} />
                    ))}
                </ul>
            )}

            {pedidos.last_page > 1 && (
                <div className="mt-6 flex flex-wrap justify-center gap-2">
                    {pedidos.links.map((l, i) =>
                        l.url ? <Link key={i} href={l.url} preserveScroll className={`rounded-full px-3 py-1 text-sm ${l.active ? 'bg-vino text-white' : 'text-joya-gray'}`} dangerouslySetInnerHTML={{ __html: l.label }} /> : null,
                    )}
                </div>
            )}
        </WhatsappLayout>
    );
}
