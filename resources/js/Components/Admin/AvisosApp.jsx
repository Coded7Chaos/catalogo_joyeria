import axios from 'axios';
import { useEffect, useState } from 'react';

/*
 * The bell in the admin bar: turns on notifications on this phone or computer (a chat that needs
 * a person, a payment receipt) and installs the panel as an app. Notifications come through the
 * service worker in public/sw.js; the server sends them with App\Services\Avisos\Avisos.
 */

// Chrome offers installing the app only once per page load: keep the offer for the button.
let ofertaInstalar = null;
if (typeof window !== 'undefined') {
    window.addEventListener('beforeinstallprompt', (evento) => {
        evento.preventDefault();
        ofertaInstalar = evento;
        window.dispatchEvent(new Event('ofertainstalar'));
    });
}

// iPads say they are a Mac; a Mac with a touch screen is an iPad.
const esIphone = () => !/Android/.test(navigator.userAgent) && (/iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1));
const enApp = () => window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
const puedeRecibir = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

/** The server's key comes as base64url; the browser wants bytes. */
function bytes(base64url) {
    const base64 = (base64url + '='.repeat((4 - (base64url.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
    return Uint8Array.from(atob(base64), (c) => c.charCodeAt(0));
}

async function registro() {
    return navigator.serviceWorker.register('/sw.js');
}

export default function AvisosApp() {
    const [abierto, setAbierto] = useState(false);
    // cargando | activo | apagado | bloqueado | iphone | sin-soporte
    const [estado, setEstado] = useState('cargando');
    const [ocupado, setOcupado] = useState(false);
    const [mensaje, setMensaje] = useState(null);
    const [puedeInstalar, setPuedeInstalar] = useState(Boolean(ofertaInstalar));
    const [instalada, setInstalada] = useState(false);

    useEffect(() => {
        setInstalada(enApp());
        // Pages opened from the store first have no manifest yet: the app can still be installed.
        if (!document.querySelector('link[rel="manifest"]')) {
            const enlace = document.createElement('link');
            enlace.rel = 'manifest';
            enlace.href = '/manifest.json';
            document.head.appendChild(enlace);
        }

        const alOfrecer = () => setPuedeInstalar(true);
        const alInstalar = () => {
            ofertaInstalar = null;
            setPuedeInstalar(false);
            setInstalada(true);
        };
        window.addEventListener('ofertainstalar', alOfrecer);
        window.addEventListener('appinstalled', alInstalar);

        (async () => {
            if (esIphone() && !enApp()) return setEstado('iphone');
            if (!puedeRecibir()) return setEstado('sin-soporte');
            try {
                const reg = await registro();
                const suscripcion = await reg.pushManager.getSubscription();
                if (Notification.permission === 'denied') return setEstado('bloqueado');
                if (!suscripcion) return setEstado('apagado');
                // The server may have forgotten this device (it was off for a long time): remind it.
                axios.post('/admin/avisos/suscripcion', suscripcion.toJSON()).catch(() => {});
                setEstado('activo');
            } catch {
                setEstado('sin-soporte');
            }
        })();

        return () => {
            window.removeEventListener('ofertainstalar', alOfrecer);
            window.removeEventListener('appinstalled', alInstalar);
        };
    }, []);

    const error = (e, texto) => setMensaje({ error: true, texto: e?.response?.data?.error ?? e?.response?.data?.message ?? texto });

    const probar = async (suscripcion) => {
        await axios.post('/admin/avisos/probar', { endpoint: suscripcion.endpoint });
        setMensaje({ texto: 'Te enviamos un aviso de prueba. Debería llegarte en unos segundos.' });
    };

    const activar = async () => {
        setOcupado(true);
        setMensaje(null);
        try {
            const permiso = await Notification.requestPermission();
            if (permiso !== 'granted') {
                setEstado(permiso === 'denied' ? 'bloqueado' : 'apagado');
                return;
            }
            const reg = await registro();
            await navigator.serviceWorker.ready;
            const { data } = await axios.get('/admin/avisos/clave');
            const opciones = { userVisibleOnly: true, applicationServerKey: bytes(data.clave) };
            let suscripcion;
            try {
                suscripcion = await reg.pushManager.subscribe(opciones);
            } catch {
                // Subscribed before with another key: start over.
                await (await reg.pushManager.getSubscription())?.unsubscribe();
                suscripcion = await reg.pushManager.subscribe(opciones);
            }
            await axios.post('/admin/avisos/suscripcion', suscripcion.toJSON());
            setEstado('activo');
            await probar(suscripcion);
        } catch (e) {
            error(e, 'No se pudieron activar los avisos. Intenta de nuevo.');
        } finally {
            setOcupado(false);
        }
    };

    const conSuscripcion = (accion) => async () => {
        setOcupado(true);
        setMensaje(null);
        try {
            const suscripcion = await (await registro()).pushManager.getSubscription();
            if (!suscripcion) {
                setEstado('apagado');
                return;
            }
            await accion(suscripcion);
        } catch (e) {
            error(e, 'Algo falló. Intenta de nuevo.');
        } finally {
            setOcupado(false);
        }
    };

    const desactivar = conSuscripcion(async (suscripcion) => {
        await axios.delete('/admin/avisos/suscripcion', { data: { endpoint: suscripcion.endpoint } });
        await suscripcion.unsubscribe();
        setEstado('apagado');
        setMensaje({ texto: 'Avisos desactivados en este dispositivo.' });
    });

    const instalar = async () => {
        if (!ofertaInstalar) return;
        ofertaInstalar.prompt();
        const { outcome } = await ofertaInstalar.userChoice;
        ofertaInstalar = null;
        setPuedeInstalar(false);
        if (outcome === 'accepted') setInstalada(true);
    };

    const botonPrincipal = 'w-full rounded-full bg-vino px-4 py-2 text-sm font-medium text-white hover:bg-vino-deep disabled:opacity-50';
    const botonSecundario = 'rounded-full border border-joya-border px-3 py-1.5 text-xs text-tinta hover:border-vino hover:text-vino disabled:opacity-50';

    return (
        <div className="relative">
            <button
                type="button"
                onClick={() => setAbierto(!abierto)}
                className="relative grid h-9 w-9 place-items-center rounded-full text-white/80 transition-colors hover:bg-white/10 hover:text-white"
                aria-label="Avisos y app"
                title="Avisos y app"
            >
                <svg className="h-5 w-5" fill="none" stroke="currentColor" strokeWidth={1.8} viewBox="0 0 24 24" aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0" />
                </svg>
                {estado === 'activo' && <span className="absolute right-1.5 top-1.5 h-2 w-2 rounded-full bg-emerald-400 ring-2 ring-vino-deep" />}
                {(estado === 'apagado' || estado === 'iphone') && <span className="absolute right-1.5 top-1.5 h-2 w-2 rounded-full bg-champan ring-2 ring-vino-deep" />}
            </button>

            {abierto && (
                <>
                    <button type="button" className="fixed inset-0 z-40 cursor-default" onClick={() => setAbierto(false)} aria-label="Cerrar" />
                    <div className="fixed inset-x-3 top-[4.25rem] z-50 rounded-2xl border border-joya-border bg-white p-4 text-left text-tinta shadow-xl sm:absolute sm:inset-x-auto sm:right-0 sm:top-11 sm:w-80">
                        <p className="text-sm font-semibold">Avisos en este dispositivo</p>
                        <p className="mt-1 text-xs leading-relaxed text-joya-gray">
                            Te llega un aviso cuando el bot pasa un chat a una persona (un precio raro, alguien pide hablar con una persona…) y cuando un cliente envía un comprobante de pago.
                        </p>

                        <div className="mt-3 space-y-2 text-sm">
                            {estado === 'cargando' && <p className="text-joya-gray">Revisando…</p>}
                            {estado === 'apagado' && (
                                <button type="button" onClick={activar} disabled={ocupado} className={botonPrincipal}>
                                    {ocupado ? 'Activando…' : 'Activar avisos aquí'}
                                </button>
                            )}
                            {estado === 'activo' && (
                                <>
                                    <p className="rounded-lg bg-emerald-50 px-3 py-2 text-emerald-800">✓ Activados en este dispositivo.</p>
                                    <div className="flex flex-wrap gap-2">
                                        <button type="button" onClick={conSuscripcion(probar)} disabled={ocupado} className={botonSecundario}>Enviar aviso de prueba</button>
                                        <button type="button" onClick={desactivar} disabled={ocupado} className={botonSecundario}>Desactivar</button>
                                    </div>
                                </>
                            )}
                            {estado === 'bloqueado' && (
                                <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs leading-relaxed text-amber-900">
                                    Los avisos están bloqueados para esta página. Ábrelos en los ajustes del navegador (el candado junto a la dirección → Notificaciones → Permitir) y vuelve aquí.
                                </p>
                            )}
                            {estado === 'iphone' && (
                                <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs leading-relaxed text-amber-900">
                                    En iPhone los avisos llegan solo con la app instalada: en Safari toca <strong>Compartir</strong> y luego <strong>«Agregar a inicio»</strong>. Ábrela desde ese ícono y activa los avisos aquí.
                                </p>
                            )}
                            {estado === 'sin-soporte' && (
                                <p className="rounded-lg bg-gray-50 px-3 py-2 text-xs leading-relaxed text-gray-700">
                                    Este navegador no puede recibir avisos. Usa Chrome en Android o en la computadora, o la app instalada en iPhone.
                                </p>
                            )}
                            {mensaje && <p className={`text-xs ${mensaje.error ? 'text-red-600' : 'text-emerald-700'}`}>{mensaje.texto}</p>}
                        </div>

                        <div className="mt-4 border-t border-joya-border pt-3">
                            <p className="text-sm font-semibold">App</p>
                            {instalada ? (
                                <p className="mt-1 text-xs text-joya-gray">Estás usando la app instalada.</p>
                            ) : puedeInstalar ? (
                                <>
                                    <p className="mt-1 text-xs text-joya-gray">Queda un ícono en tu celular o computadora y se abre como una app, sin la barra del navegador.</p>
                                    <button type="button" onClick={instalar} className={`${botonSecundario} mt-2`}>Instalar como app</button>
                                </>
                            ) : (
                                <p className="mt-1 text-xs leading-relaxed text-joya-gray">
                                    {esIphone()
                                        ? 'En Safari: Compartir → «Agregar a inicio».'
                                        : 'Para instalarla, abre el menú del navegador y elige «Instalar app» o «Agregar a la pantalla principal».'}
                                </p>
                            )}
                        </div>
                    </div>
                </>
            )}
        </div>
    );
}
