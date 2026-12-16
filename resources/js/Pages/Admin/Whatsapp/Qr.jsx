import { router, useForm } from '@inertiajs/react';
import { useRef } from 'react';
import WhatsappLayout, { boton, botonSuave, dinero, input, tarjeta } from '@/Components/Admin/Whatsapp';

const etiquetas = {
    disponible: 'bg-emerald-100 text-emerald-800',
    asignado: 'bg-amber-100 text-amber-800',
    usado: 'bg-gray-100 text-gray-600',
};

export default function Qr({ qrs, moneda }) {
    const archivo = useRef(null);
    const form = useForm({ imagen: null, monto: '', descripcion: '', reutilizable: false, libre: false });

    const guardar = (e) => {
        e.preventDefault();
        form.post('/admin/whatsapp/qr', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                if (archivo.current) archivo.current.value = '';
            },
        });
    };

    return (
        <WhatsappLayout
            activa="qr"
            titulo="QR de cobro"
            descripcion="Sube aquí los QR que hacen en la app del banco. Si hay uno del monto exacto del pedido, el bot envía ese; si no, envía el QR de monto libre con el total escrito para que el cliente lo ponga al pagar."
        >
            <div className="grid gap-6 lg:grid-cols-[360px_1fr]">
                <form onSubmit={guardar} className={`${tarjeta} space-y-4 p-6 self-start`}>
                    <h2 className="text-lg font-medium text-tinta">Nuevo QR</h2>
                    <div>
                        <label className="mb-1.5 block text-sm font-medium text-joya-black">Imagen del QR (PNG o JPG)</label>
                        <input ref={archivo} type="file" accept="image/png,image/jpeg" onChange={(e) => form.setData('imagen', e.target.files[0] ?? null)} className="block w-full text-sm" />
                        {form.errors.imagen && <p className="mt-1 text-xs text-red-500">{form.errors.imagen}</p>}
                    </div>
                    <label className="flex items-start gap-2 text-sm">
                        <input type="checkbox" checked={form.data.libre} onChange={(e) => form.setData('libre', e.target.checked)} className="mt-0.5 rounded border-joya-border text-vino" />
                        <span>
                            QR de monto libre
                            <span className="block text-xs text-joya-gray">El QR del banco con monto 0, donde el cliente escribe cuánto paga. Sirve para todos los pedidos.</span>
                        </span>
                    </label>
                    {!form.data.libre && (
                        <div>
                            <label className="mb-1.5 block text-sm font-medium text-joya-black">Monto ({moneda})</label>
                            <input type="number" step="0.01" min="0.01" value={form.data.monto} onChange={(e) => form.setData('monto', e.target.value)} className={input} />
                            {form.errors.monto && <p className="mt-1 text-xs text-red-500">{form.errors.monto}</p>}
                        </div>
                    )}
                    <div>
                        <label className="mb-1.5 block text-sm font-medium text-joya-black">Descripción (opcional)</label>
                        <input value={form.data.descripcion} onChange={(e) => form.setData('descripcion', e.target.value)} placeholder="Ej.: BNB, vence el 31/12" className={input} />
                    </div>
                    <label className={`flex items-start gap-2 text-sm ${form.data.libre ? 'hidden' : ''}`}>
                        <input type="checkbox" checked={form.data.reutilizable} onChange={(e) => form.setData('reutilizable', e.target.checked)} className="mt-0.5 rounded border-joya-border text-vino" />
                        <span>
                            Se puede usar para varios pedidos
                            <span className="block text-xs text-joya-gray">Márcalo si el banco permite pagar ese QR más de una vez. Si no, se usa en un solo pedido.</span>
                        </span>
                    </label>
                    <button disabled={form.processing || !form.data.imagen || (!form.data.libre && !form.data.monto)} className={boton}>
                        Guardar QR
                    </button>
                </form>

                <div>
                    {qrs.length === 0 ? (
                        <div className={`${tarjeta} p-10 text-center text-sm text-joya-gray`}>Todavía no hay QR. Sube el primero con el formulario.</div>
                    ) : (
                        <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                            {qrs.map((qr) => (
                                <li key={qr.id} className={`${tarjeta} p-4`}>
                                    <a href={qr.url_publica} target="_blank" rel="noreferrer">
                                        <img src={qr.url_publica} alt={`QR ${qr.monto}`} className="mx-auto h-40 w-40 object-contain" />
                                    </a>
                                    <div className="mt-3 flex items-center justify-between">
                                        <span className="text-lg font-medium">{Number(qr.monto) === 0 ? 'Monto libre' : dinero(qr.monto, moneda)}</span>
                                        <span className={`rounded-full px-2.5 py-0.5 text-[11px] uppercase tracking-wider ${etiquetas[qr.estado]}`}>{qr.estado}</span>
                                    </div>
                                    {qr.descripcion && <p className="mt-1 text-xs text-joya-gray">{qr.descripcion}</p>}
                                    <p className="mt-1 text-xs text-joya-gray">
                                        {qr.reutilizable ? 'Para varios pedidos' : 'Para un solo pedido'}
                                        {qr.id_venta && ` · pedido #${qr.id_venta}`}
                                    </p>
                                    {qr.estado !== 'asignado' && (
                                        <button
                                            onClick={() => confirm('¿Eliminar este QR?') && router.delete(`/admin/whatsapp/qr/${qr.id}`, { preserveScroll: true })}
                                            className={`${botonSuave} mt-3 w-full`}
                                        >
                                            Eliminar
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>
        </WhatsappLayout>
    );
}
