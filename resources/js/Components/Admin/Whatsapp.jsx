import { Link, usePage } from '@inertiajs/react';
import AdminLayout from '@/Pages/Admin/AdminLayout';

export const input = 'w-full border border-joya-border rounded-lg px-4 py-2.5 text-sm focus:border-vino focus:ring-1 focus:ring-vino/25';
export const boton = 'rounded-full bg-vino px-6 py-2.5 text-sm font-medium text-white hover:bg-vino-deep disabled:opacity-50';
export const botonSuave = 'rounded-full border border-joya-border px-4 py-2 text-sm text-tinta hover:border-vino hover:text-vino disabled:opacity-50';
export const tarjeta = 'rounded-[18px] border border-joya-border bg-white';

const pestanas = [
    { key: 'chats', label: 'Chats', href: '/admin/whatsapp' },
    { key: 'pedidos', label: 'Pedidos', href: '/admin/whatsapp/pedidos' },
    { key: 'qr', label: 'QR de cobro', href: '/admin/whatsapp/qr' },
    { key: 'contactos', label: 'Contactos', href: '/admin/whatsapp/contactos' },
    { key: 'ajustes', label: 'Información del bot', href: '/admin/whatsapp/ajustes' },
];

export function dinero(monto, moneda = 'Bs') {
    return `${moneda} ${Number(monto ?? 0).toLocaleString('es-BO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export function fecha(iso, conHora = true) {
    if (!iso) return '';
    const d = new Date(iso);
    const hoy = new Date();
    const mismoDia = d.toDateString() === hoy.toDateString();
    if (mismoDia && conHora) return d.toLocaleTimeString('es-BO', { hour: '2-digit', minute: '2-digit' });
    return d.toLocaleString('es-BO', conHora ? { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' } : { day: 'numeric', month: 'short', year: 'numeric' });
}

export default function WhatsappLayout({ activa, titulo, descripcion, children, ancho = 'max-w-7xl' }) {
    const { flash, errors } = usePage().props;
    const errores = Object.values(errors ?? {});

    return (
        <AdminLayout title={`WhatsApp - ${titulo}`} active="whatsapp">
            <div className={`mx-auto ${ancho} px-4 py-8 sm:px-6 lg:px-8`}>
                <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="font-display text-[40px] font-normal leading-none text-tinta">{titulo}</h1>
                        {descripcion && <p className="mt-1 max-w-2xl text-sm text-joya-gray">{descripcion}</p>}
                    </div>
                    <nav className="flex flex-wrap gap-1 rounded-full border border-joya-border bg-white p-1">
                        {pestanas.map((p) => (
                            <Link
                                key={p.key}
                                href={p.href}
                                className={`rounded-full px-4 py-1.5 text-[13px] transition-colors ${activa === p.key ? 'bg-vino text-white' : 'text-joya-gray hover:text-vino'}`}
                            >
                                {p.label}
                            </Link>
                        ))}
                    </nav>
                </div>

                {flash?.status && <div className="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm font-medium text-green-700">{flash.status}</div>}
                {errores.length > 0 && <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{errores.join(' ')}</div>}

                {children}
            </div>
        </AdminLayout>
    );
}
