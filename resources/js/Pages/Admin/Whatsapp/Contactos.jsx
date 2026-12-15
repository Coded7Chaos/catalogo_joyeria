import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import WhatsappLayout, { boton, botonSuave, fecha, input, tarjeta } from '@/Components/Admin/Whatsapp';

function Fila({ c }) {
    const [editando, setEditando] = useState(false);
    const form = useForm({ nombre: c.nombre ?? '', notas: c.notas ?? '' });

    if (editando) {
        return (
            <li className="space-y-2 p-4">
                <input value={form.data.nombre} onChange={(e) => form.setData('nombre', e.target.value)} placeholder="Nombre" className={input} />
                <textarea rows={2} value={form.data.notas} onChange={(e) => form.setData('notas', e.target.value)} placeholder="Notas: talla, gustos, fechas especiales…" className={input} />
                <div className="flex gap-2">
                    <button onClick={() => form.put(`/admin/whatsapp/contactos/${c.id}`, { preserveScroll: true, onSuccess: () => setEditando(false) })} className={boton}>
                        Guardar
                    </button>
                    <button onClick={() => setEditando(false)} className={botonSuave}>
                        Cancelar
                    </button>
                </div>
            </li>
        );
    }

    return (
        <li className="flex flex-wrap items-center justify-between gap-3 p-4">
            <div className="min-w-0">
                <div className="text-sm font-medium text-tinta">{c.nombre_visible}</div>
                <div className="text-xs text-joya-gray">
                    +{c.wa_id}
                    {c.nombre_perfil && c.nombre && ` · en WhatsApp: ${c.nombre_perfil}`}
                    {c.ventas_count > 0 && ` · ${c.ventas_count} pedido${c.ventas_count === 1 ? '' : 's'}`}
                    {c.ultimo_mensaje_at && ` · último mensaje ${fecha(c.ultimo_mensaje_at)}`}
                </div>
                {c.notas && <div className="mt-1 whitespace-pre-line text-xs text-tinta/80">{c.notas}</div>}
            </div>
            <div className="flex gap-2">
                {c.ultimo_mensaje_at && (
                    <Link href={`/admin/whatsapp?c=${c.id}`} className={botonSuave}>
                        Ver chat
                    </Link>
                )}
                <button onClick={() => setEditando(true)} className={botonSuave}>
                    Editar
                </button>
                <button
                    onClick={() => confirm(`¿Eliminar a ${c.nombre_visible} y todo su chat?`) && router.delete(`/admin/whatsapp/contactos/${c.id}`, { preserveScroll: true })}
                    className={`${botonSuave} hover:border-red-400 hover:text-red-600`}
                >
                    Eliminar
                </button>
            </div>
        </li>
    );
}

export default function Contactos({ contactos, filtro }) {
    const [q, setQ] = useState(filtro ?? '');
    const nuevo = useForm({ wa_id: '', nombre: '', notas: '' });

    return (
        <WhatsappLayout activa="contactos" titulo="Contactos" descripcion="Quienes escribieron al WhatsApp de la tienda y los que guardes a mano, con tus notas sobre cada uno.">
            <div className="grid gap-6 lg:grid-cols-[1fr_340px]">
                <div className={tarjeta}>
                    <form
                        className="border-b border-joya-border p-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            router.get('/admin/whatsapp/contactos', { q }, { preserveState: true });
                        }}
                    >
                        <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Buscar por nombre, número o nota" className={input} />
                    </form>
                    <ul className="divide-y divide-joya-border">
                        {contactos.data.length === 0 && <li className="p-8 text-center text-sm text-joya-gray">No hay contactos.</li>}
                        {contactos.data.map((c) => (
                            <Fila key={c.id} c={c} />
                        ))}
                    </ul>
                    {contactos.last_page > 1 && (
                        <div className="flex justify-center gap-2 border-t border-joya-border p-3">
                            {contactos.links.map((l, i) =>
                                l.url ? (
                                    <Link key={i} href={l.url} className={`rounded-full px-3 py-1 text-sm ${l.active ? 'bg-vino text-white' : 'text-joya-gray'}`} dangerouslySetInnerHTML={{ __html: l.label }} />
                                ) : null,
                            )}
                        </div>
                    )}
                </div>

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        nuevo.post('/admin/whatsapp/contactos', { preserveScroll: true, onSuccess: () => nuevo.reset() });
                    }}
                    className={`${tarjeta} space-y-3 self-start p-6`}
                >
                    <h2 className="text-lg font-medium text-tinta">Nuevo contacto</h2>
                    <div>
                        <input value={nuevo.data.wa_id} onChange={(e) => nuevo.setData('wa_id', e.target.value)} placeholder="Número con código de país: 591 70000000" className={input} />
                        {nuevo.errors.wa_id && <p className="mt-1 text-xs text-red-500">{nuevo.errors.wa_id}</p>}
                    </div>
                    <input value={nuevo.data.nombre} onChange={(e) => nuevo.setData('nombre', e.target.value)} placeholder="Nombre" className={input} />
                    <textarea rows={3} value={nuevo.data.notas} onChange={(e) => nuevo.setData('notas', e.target.value)} placeholder="Notas" className={input} />
                    <button disabled={nuevo.processing || !nuevo.data.wa_id} className={boton}>
                        Guardar contacto
                    </button>
                    <p className="text-[11px] text-joya-gray">WhatsApp solo deja escribirle a alguien que te escribió en las últimas 24 horas, así que un contacto nuevo aparece en Chats cuando te escriba.</p>
                </form>
            </div>
        </WhatsappLayout>
    );
}
