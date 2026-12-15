import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import WhatsappLayout, { boton, botonSuave, dinero, fecha, tarjeta } from '@/Components/Admin/Whatsapp';

const filtros = [
    { key: 'pendiente', label: 'Por cobrar' },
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
            <p className="mb-2 text-amber-800">Este pedido no tiene QR. Haz uno de {dinero(pedido.total)} en la app del banco y súbelo, o usa uno que ya tengas de ese monto.</p>
            <div className="flex flex-wrap items-center gap-2">
                {pedido.qrs_disponibles.map((qr) => (
                    <button key={qr.id} onClick={() => enviar({ id_qr: qr.id })} className={botonSuave}>
                        Enviar QR #{qr.id}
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
                    <div className="text-xs text-joya-gray">
                        {fecha(p.fecha)}
                        {p.contacto && (
                            <>
                                {' · '}
                                <Link href={`/admin/whatsapp?c=${p.contacto.id}`} className="text-vino underline underline-offset-4">
                                    {p.contacto.nombre} (+{p.contacto.wa_id})
                                </Link>
                            </>
                        )}
                    </div>
                </div>
                <div className="text-right">
                    <div className="text-2xl font-medium text-tinta">{dinero(p.total)}</div>
                    {p.verificado_via === 'banco' ? (
                        <div className="text-xs text-joya-gray">
                            Confirmado por BNB · {fecha(p.verificado_at)}
                            {p.qr?.voucher ? ` · comprobante ${p.qr.voucher}` : ''}
                        </div>
                    ) : (
                        p.verificado_por && (
                            <div className="text-xs text-joya-gray">
                                Verificado por {p.verificado_por} · {fecha(p.verificado_at)}
                            </div>
                        )
                    )}
                </div>
            </div>

            <div className="mt-4 grid gap-4 md:grid-cols-[1fr_auto]">
                <div className="space-y-3">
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
                    {p.observaciones && <p className="whitespace-pre-line text-xs text-joya-gray">{p.observaciones}</p>}
                    {p.estado === 'pendiente' && !p.qr && <EnviarQr pedido={p} />}
                </div>

                <div className="flex gap-3">
                    {p.qr && (
                        <a href={p.qr.url} target="_blank" rel="noreferrer" className="text-center text-[11px] text-joya-gray">
                            <img src={p.qr.url} alt="QR enviado" className="h-28 w-28 rounded-lg border border-joya-border object-contain" />
                            {p.qr.bnb ? 'QR de BNB' : 'QR enviado'}
                            {p.qr.bnb && p.qr.vence && p.estado === 'pendiente' && (
                                <span className="block">vence {fecha(p.qr.vence)}</span>
                            )}
                        </a>
                    )}
                    {p.comprobante && (
                        <a href={p.comprobante} target="_blank" rel="noreferrer" className="text-center text-[11px] text-joya-gray">
                            <img src={p.comprobante} alt="Comprobante" className="h-28 w-28 rounded-lg border border-joya-border object-cover" />
                            Imagen del cliente
                        </a>
                    )}
                </div>
            </div>

            {p.estado === 'pendiente' && (
                <div className="mt-4 flex flex-wrap items-center gap-2 border-t border-joya-border pt-4">
                    {p.qr?.bnb && !confirmar && (
                        <>
                            <span className="w-full text-xs text-joya-gray">BNB confirma este pago solo. Si el cliente dice que pagó y no se confirma, revísalo aquí.</span>
                            <button onClick={() => router.post(`/admin/whatsapp/pedidos/${p.id}/revisar-bnb`, {}, { preserveScroll: true })} className={boton}>
                                Revisar en BNB
                            </button>
                        </>
                    )}
                    {confirmar ? (
                        <>
                            <span className="text-sm text-tinta">¿Confirmas que {dinero(p.total)} ya llegó a la cuenta del banco?</span>
                            <button onClick={() => router.post(`/admin/whatsapp/pedidos/${p.id}/verificar`, {}, { preserveScroll: true })} className={boton}>
                                Sí, pago verificado
                            </button>
                            <button onClick={() => setConfirmar(false)} className={botonSuave}>
                                No todavía
                            </button>
                        </>
                    ) : (
                        <>
                            <button onClick={() => setConfirmar(true)} className={p.qr?.bnb ? botonSuave : boton}>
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

export default function Pedidos({ pedidos, estado, conteo }) {
    return (
        <WhatsappLayout
            activa="pedidos"
            titulo="Pedidos por WhatsApp"
            descripcion="Revisa en la app del banco que el pago llegó y luego marca el pedido como pagado. Eso descuenta el stock y le avisa al cliente."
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
