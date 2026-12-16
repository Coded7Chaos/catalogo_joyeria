import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import WhatsappLayout, { boton, botonSuave, dinero, fecha, tarjeta, Ventana } from '@/Components/Admin/Whatsapp';

const filtros = [
    { key: 'pendiente', label: 'Por cobrar' },
    { key: 'por_entregar', label: 'Por entregar' },
    { key: 'pagado', label: 'Pagados' },
    { key: 'cancelado', label: 'Cancelados' },
    { key: 'todos', label: 'Todos' },
];

const colorEstado = {
    pendiente: 'bg-amber-100 text-amber-800',
    pagado: 'bg-emerald-100 text-emerald-800',
    cancelado: 'bg-gray-100 text-gray-600',
};

function EnviarQr({ pedido }) {
    const enviar = (datos) =>
        router.post(`/admin/whatsapp/pedidos/${pedido.id}/qr`, datos, { preserveScroll: true, forceFormData: !!datos.imagen });

    return (
        <div className="rounded-xl border border-dashed border-amber-300 bg-amber-50/60 p-3 text-sm">
            <p className="mb-2 text-amber-800">Este pedido no tiene QR. Haz uno de {dinero(pedido.total)} en la app del banco y súbelo, o usa uno que ya tengas de ese monto o de monto libre.</p>
            <div className="flex flex-wrap items-center gap-2">
                {pedido.qrs_disponibles.map((qr) => (
                    <button key={qr.id} onClick={() => enviar({ id_qr: qr.id })} className={botonSuave}>
                        Enviar QR {Number(qr.monto) === 0 ? 'de monto libre' : `#${qr.id}`}
                        {qr.descripcion ? ` (${qr.descripcion})` : ''}
                    </button>
                ))}
                <label className="cursor-pointer rounded-full border border-joya-border bg-white px-4 py-2 text-sm hover:border-vino hover:text-vino">
                    Subir QR y enviarlo
                    <input
                        type="file"
                        accept="image/png,image/jpeg"
                        className="hidden"
                        onChange={(e) => e.target.files[0] && enviar({ imagen: e.target.files[0] })}
                    />
                </label>
            </div>
        </div>
    );
}

function Pedido({ p }) {
    const [confirmar, setConfirmar] = useState(false);

    return (
        <li className={`${tarjeta} p-5`}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <div className="flex items-center gap-2">
                        <span className="text-lg font-medium text-tinta">Pedido #{p.id}</span>
                        <span className={`rounded-full px-2.5 py-0.5 text-[11px] uppercase tracking-wider ${colorEstado[p.estado] ?? 'bg-gray-100'}`}>{p.estado}</span>
                    </div>
                    <div className="text-xs text-joya-gray">Venta del {fecha(p.fecha)}</div>
                </div>
                <div className="text-right">
                    <div className="text-2xl font-medium text-tinta">{dinero(p.total)}</div>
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
                <div className="space-y-3">
                    {p.items.length > 0 && (
                        <ul className="flex flex-wrap gap-3">
                            {p.items.map((it, i) => (
                                <li key={i} className="w-36 text-xs">
                                    {it.imagen ? (
                                        <a href={it.imagen} target="_blank" rel="noreferrer">
                                            <img src={it.imagen} alt={it.descripcion} className="h-36 w-36 rounded-lg border border-joya-border object-cover" />
                                        </a>
                                    ) : (
                                        <div className="grid h-36 w-36 place-items-center rounded-lg border border-dashed border-joya-border text-joya-gray">Sin captura</div>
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
                    {p.estado === 'pendiente' && !p.qr && <EnviarQr pedido={p} />}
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
                            Comprobante
                        </a>
                    ) : (
                        p.estado === 'pendiente' && <div className="grid h-44 w-28 place-items-center rounded-lg border border-dashed border-joya-border p-2 text-center text-[11px] text-joya-gray">Sin comprobante todavía</div>
                    )}
                </div>
            </div>

            {p.estado === 'pagado' && (
                <div className="mt-4 flex flex-wrap items-center gap-3 border-t border-joya-border pt-4">
                    {p.entregado_at ? (
                        <>
                            <span className="rounded-full bg-emerald-50 px-3 py-1 text-sm text-emerald-700">✓ Entregado · {fecha(p.entregado_at)}</span>
                            <button
                                onClick={() => router.post(`/admin/whatsapp/pedidos/${p.id}/entregado`, {}, { preserveScroll: true })}
                                className="text-xs text-joya-gray underline hover:text-vino"
                            >
                                Deshacer
                            </button>
                        </>
                    ) : (
                        <>
                            <button onClick={() => router.post(`/admin/whatsapp/pedidos/${p.id}/entregado`, {}, { preserveScroll: true })} className={boton}>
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

            {p.estado === 'pendiente' && (
                <div className="mt-4 flex flex-wrap items-center gap-2 border-t border-joya-border pt-4">
                    {confirmar ? (
                        <>
                            <span className="text-sm text-tinta">¿Revisaste el comprobante y confirmas que {dinero(p.total)} ya llegó a la cuenta?</span>
                            <button onClick={() => router.post(`/admin/whatsapp/pedidos/${p.id}/verificar`, {}, { preserveScroll: true })} className={boton}>
                                Sí, pago verificado
                            </button>
                            <button onClick={() => setConfirmar(false)} className={botonSuave}>
                                No todavía
                            </button>
                        </>
                    ) : (
                        <>
                            <button onClick={() => setConfirmar(true)} className={boton}>
                                Pago verificado
                            </button>
                            <button
                                onClick={() => confirm(`¿Cancelar el pedido #${p.id}?`) && router.post(`/admin/whatsapp/pedidos/${p.id}/cancelar`, {}, { preserveScroll: true })}
                                className={botonSuave}
                            >
                                Cancelar pedido
                            </button>
                        </>
                    )}
                </div>
            )}
        </li>
    );
}

export default function Pedidos({ pedidos, estado, conteo, por_entregar: porEntregar }) {
    return (
        <WhatsappLayout
            activa="pedidos"
            titulo="Pedidos por WhatsApp"
            descripcion="Revisa el comprobante y en la app del banco que el pago llegó; luego marca el pedido como pagado. Eso le avisa al cliente."
        >
            <div className="mb-5 flex flex-wrap gap-2">
                {filtros.map((f) => (
                    <Link
                        key={f.key}
                        href={`/admin/whatsapp/pedidos?estado=${f.key}`}
                        className={`rounded-full border px-4 py-1.5 text-sm ${estado === f.key ? 'border-vino bg-vino text-white' : 'border-joya-border bg-white text-joya-gray hover:text-vino'}`}
                    >
                        {f.label}
                        {f.key === 'pendiente' && conteo > 0 && ` (${conteo})`}
                        {f.key === 'por_entregar' && porEntregar > 0 && ` (${porEntregar})`}
                    </Link>
                ))}
            </div>

            {pedidos.data.length === 0 ? (
                <div className={`${tarjeta} p-10 text-center text-sm text-joya-gray`}>No hay pedidos aquí.</div>
            ) : (
                <ul className="space-y-4">
                    {pedidos.data.map((p) => (
                        <Pedido key={p.id} p={p} />
                    ))}
                </ul>
            )}

            {pedidos.last_page > 1 && (
                <div className="mt-6 flex justify-center gap-2">
                    {pedidos.links.map((l, i) =>
                        l.url ? (
                            <Link key={i} href={l.url} preserveScroll className={`rounded-full px-3 py-1 text-sm ${l.active ? 'bg-vino text-white' : 'text-joya-gray'}`} dangerouslySetInnerHTML={{ __html: l.label }} />
                        ) : null,
                    )}
                </div>
            )}
        </WhatsappLayout>
    );
}
