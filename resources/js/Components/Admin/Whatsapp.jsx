import { Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import AdminLayout from '@/Pages/Admin/AdminLayout';
import { recordarVista, vistaRecordada } from './ultimaVista';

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
    { key: 'auditoria', label: 'Auditoría', href: '/admin/whatsapp/auditoria' },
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

const HORA = 3600 * 1000;

/**
 * WhatsApp only lets the store write freely for 24 hours after the customer's last message.
 * Shows how long is left. With `soloSiQuedaPoco`, it shows only in the last 6 hours (for lists).
 */
export function Ventana({ desde, compacto = false, soloSiQuedaPoco = false }) {
    const [ahora, setAhora] = useState(() => Date.now());
    useEffect(() => {
        const timer = setInterval(() => setAhora(Date.now()), 30000);
        return () => clearInterval(timer);
    }, []);

    if (!desde) return null;
    const cierra = new Date(desde).getTime() + 24 * HORA;
    const resta = cierra - ahora;
    if (soloSiQuedaPoco && (resta <= 0 || resta > 6 * HORA)) return null;

    const base = 'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px]';
    const hasta = new Date(cierra).toLocaleString('es-BO', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

    if (resta <= 0) {
        return (
            <span className={`${base} bg-gray-100 text-gray-600`} title="WhatsApp no deja escribirle hasta que el cliente vuelva a escribir.">
                Ventana de 24 h cerrada
            </span>
        );
    }

    const h = Math.floor(resta / HORA);
    const m = Math.floor((resta % HORA) / 60000);
    const color = resta < HORA ? 'bg-red-100 text-red-700' : resta < 4 * HORA ? 'bg-amber-100 text-amber-800' : 'bg-emerald-50 text-emerald-700';
    const tiempo = h > 0 ? `${h} h ${m} min` : `${m} min`;

    return (
        <span className={`${base} ${color}`} title={`Puedes escribirle hasta el ${hasta}. Cada mensaje del cliente reinicia las 24 horas.`}>
            ⏱ {compacto ? tiempo : `Puedes escribirle ${tiempo} más`}
        </span>
    );
}

/**
 * `pantallaCompleta` fills the window below the admin bar on computers (the chats); the page's own content then scrolls inside.
 * On phones the page scrolls as usual, except with an open chat, which fills the screen.
 * `soloContenidoEnMovil` hides the title and tabs on phones, for an open chat.
 */
export default function WhatsappLayout({ activa, titulo, descripcion, children, ancho = 'max-w-7xl', pantallaCompleta = false, soloContenidoEnMovil = false }) {
    const { props, url } = usePage();
    const { flash, errors } = props;

    // Coming back to this page from another one opens it as it was.
    useEffect(() => {
        if (activa) recordarVista(activa, url);
    }, [activa, url]);
    const errores = Object.values(errors ?? {});

    const encabezado = (
        <div className={`flex flex-wrap items-end justify-between gap-x-4 gap-y-2 ${pantallaCompleta ? 'mb-3' : 'mb-6'} ${soloContenidoEnMovil ? 'hidden lg:flex' : ''}`}>
            <div>
                <h1 className={`font-display font-normal leading-none text-tinta ${pantallaCompleta ? 'text-[28px] sm:text-[32px]' : 'text-[40px]'}`}>{titulo}</h1>
                {descripcion && <p className="mt-1 max-w-2xl text-sm text-joya-gray">{descripcion}</p>}
            </div>
            <nav className="-mx-1 flex max-w-full gap-1 overflow-x-auto rounded-full border border-joya-border bg-white p-1">
                {pestanas.map((p) => (
                    <Link
                        key={p.key}
                        href={activa === p.key ? p.href : vistaRecordada(p.key, p.href)}
                        className={`shrink-0 rounded-full px-4 py-1.5 text-[13px] transition-colors ${activa === p.key ? 'bg-vino text-white' : 'text-joya-gray hover:text-vino'}`}
                    >
                        {p.label}
                    </Link>
                ))}
            </nav>
        </div>
    );

    const avisos = (
        <>
            {flash?.status && <div className="mb-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm font-medium text-green-700">{flash.status}</div>}
            {errores.length > 0 && <div className="mb-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{errores.join(' ')}</div>}
        </>
    );

    if (pantallaCompleta) {
        return (
            <AdminLayout title={`WhatsApp - ${titulo}`} active="whatsapp">
                <div className={`mx-auto flex flex-col lg:h-[calc(100dvh-4rem)] lg:min-h-[520px] ${ancho} ${soloContenidoEnMovil ? 'h-[calc(100dvh-4rem)] p-0 lg:px-6 lg:py-4' : 'min-h-[calc(100dvh-4rem)] px-3 py-3 sm:px-4 lg:px-6 lg:py-4'}`}>
                    {encabezado}
                    <div className={soloContenidoEnMovil ? 'px-2 pt-2 lg:p-0' : ''}>{avisos}</div>
                    {children}
                </div>
            </AdminLayout>
        );
    }

    return (
        <AdminLayout title={`WhatsApp - ${titulo}`} active="whatsapp">
            <div className={`mx-auto ${ancho} px-4 py-8 sm:px-6 lg:px-8`}>
                {encabezado}
                {avisos}
                {children}
            </div>
        </AdminLayout>
    );
}
