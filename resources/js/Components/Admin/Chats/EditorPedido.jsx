import axios from 'axios';
import { useEffect, useState } from 'react';
import { boton, botonSuave, dinero } from '@/Components/Admin/Whatsapp';
import { Icono, Modal } from './Piezas';

const campo = 'w-full rounded-lg border-joya-border px-3 py-2 text-sm focus:border-vino focus:ring-vino/25';

let siguiente = 1;
const nuevaLinea = (datos = {}) => ({ descripcion: '', precio: '', cantidad: 1, imagen: null, url: null, ...datos, clave: siguiente++ });

/** The price a live buyer wrote next to the screenshot ("mio 20" → 20), to start with. */
export function precioDe(texto) {
    const numero = String(texto ?? '').match(/\d+(?:[.,]\d{1,2})?/);
    return numero ? numero[0].replace(',', '.') : '';
}

function errorDe(e) {
    const datos = e.response?.data;
    if (datos?.error) return datos.error;
    if (datos?.errors) return Object.values(datos.errors).flat()[0];
    return 'No se pudo guardar. Revisa tu conexión e intenta de nuevo.';
}

/** The customer's screenshots: a tap adds one to the order, or puts it on the product being changed. */
function Capturas({ capturas, lineas, eligiendo, alElegir }) {
    if (capturas === null) return <p className="py-3 text-xs text-joya-gray">Cargando las capturas del chat…</p>;
    if (capturas.length === 0) return <p className="py-3 text-xs text-joya-gray">El cliente todavía no envió fotos en este chat. Puedes agregar productos sin captura.</p>;

    return (
        <div className="flex gap-2 overflow-x-auto pb-1">
            {capturas.map((c) => {
                const usada = lineas.some((l) => l.imagen === c.id);
                return (
                    <button
                        key={c.id}
                        type="button"
                        onClick={() => alElegir(c)}
                        title={c.texto || 'Captura sin texto'}
                        className={`relative h-28 w-20 shrink-0 overflow-hidden rounded-lg border bg-humo ${usada ? 'border-vino ring-2 ring-vino' : eligiendo ? 'border-vino/50 hover:ring-2 hover:ring-vino/50' : 'border-joya-border hover:border-vino'}`}
                    >
                        <img src={c.url} alt="" loading="lazy" className="h-full w-full object-cover" />
                        {usada && <span className="absolute right-1 top-1 grid h-5 w-5 place-items-center rounded-full bg-vino text-[11px] text-white">✓</span>}
                        {(c.texto || c.comprobante_de || c.en_pedido) && (
                            <span className="absolute inset-x-0 bottom-0 truncate bg-black/60 px-1 py-0.5 text-[10px] text-white">
                                {c.comprobante_de ? `Comprobante #${c.comprobante_de}` : c.en_pedido ? `En pedido #${c.en_pedido}` : c.texto}
                            </span>
                        )}
                    </button>
                );
            })}
        </div>
    );
}

/**
 * The order form: create an order by hand from a chat, or fix one.
 * `pedido`: the order's `edicion` data (null for a new order). `inicial`: products to start with
 * (a screenshot, or what the bot could not register). For a new order, the AI can fill it from the chat.
 */
export default function EditorPedido({ abierto, alCerrar, idContacto, pedido = null, inicial = null, ventanaAbierta = true, alGuardar }) {
    const nuevo = !pedido;
    const editables = nuevo || pedido.productos_editables;
    const [lineas, setLineas] = useState([]);
    const [nombre, setNombre] = useState('');
    const [punto, setPunto] = useState('');
    const [enviarQr, setEnviarQr] = useState(true);
    const [capturas, setCapturas] = useState(null);
    const [qrDelChat, setQrDelChat] = useState(null);
    const [eligiendo, setEligiendo] = useState(null);
    const [armando, setArmando] = useState(false);
    const [guardando, setGuardando] = useState(false);
    const [error, setError] = useState('');
    const [aviso, setAviso] = useState('');

    useEffect(() => {
        if (!abierto) return;
        setLineas((pedido?.productos ?? inicial ?? []).map((p) => nuevaLinea({ ...p, precio: p.precio ? String(p.precio) : '' })));
        setNombre(pedido?.nombre_entrega ?? '');
        setPunto(pedido?.punto_entrega ?? '');
        setEnviarQr(ventanaAbierta);
        setEligiendo(null);
        setError('');
        setAviso('');
        setCapturas(null);
        setQrDelChat(null);
        if (idContacto) {
            axios
                .get(`/admin/whatsapp/chats/${idContacto}/capturas`)
                .then(({ data }) => {
                    setCapturas(data.capturas);
                    setQrDelChat(data.qr_del_chat ?? null);
                })
                .catch(() => setCapturas([]));
        }
    }, [abierto]);

    const urlDe = (l) => l.url ?? capturas?.find((c) => c.id === l.imagen)?.url ?? null;
    const cambiar = (clave, cambios) => setLineas((ls) => ls.map((l) => (l.clave === clave ? { ...l, ...cambios } : l)));
    const quitar = (clave) => setLineas((ls) => ls.filter((l) => l.clave !== clave));
    const total = lineas.reduce((suma, l) => suma + (parseFloat(String(l.precio).replace(',', '.')) || 0) * (parseInt(l.cantidad, 10) || 0), 0);
    const cambioTotal = !nuevo && Math.abs(total - pedido.total) > 0.004;
    // A QR the team already sent in the chat is used by the new order if it fits (open amount, or that amount).
    const usaQrDelChat = nuevo && qrDelChat && (qrDelChat.libre || Math.abs(qrDelChat.monto - total) < 0.005);

    const elegir = (c) => {
        if (eligiendo) {
            cambiar(eligiendo, { imagen: c.id, url: c.url });
            setEligiendo(null);
            return;
        }
        const ya = lineas.find((l) => l.imagen === c.id);
        if (ya) {
            document.getElementById(`linea-${ya.clave}`)?.querySelector('input')?.focus();
            return;
        }
        setLineas((ls) => [...ls, nuevaLinea({ imagen: c.id, url: c.url, precio: precioDe(c.texto) })]);
    };

    const armarConIa = async () => {
        setArmando(true);
        setError('');
        setAviso('');
        try {
            const { data } = await axios.post(`/admin/whatsapp/chats/${idContacto}/armar-pedido`);
            setLineas(data.productos.map((p) => nuevaLinea({ ...p, precio: p.precio ? String(p.precio) : '' })));
            setAviso('La IA armó el pedido leyendo el chat. Revisa las capturas, los precios y los nombres antes de crearlo.');
        } catch (e) {
            setError(errorDe(e));
        } finally {
            setArmando(false);
        }
    };

    const guardar = async () => {
        setError('');
        if (editables) {
            if (lineas.length === 0) return setError('Agrega al menos un producto: toca una captura del cliente o «Agregar producto sin captura».');
            if (lineas.some((l) => !(parseFloat(String(l.precio).replace(',', '.')) > 0))) return setError('Cada producto necesita su precio.');
        }
        setGuardando(true);
        try {
            const { data } = await axios.post(nuevo ? `/admin/whatsapp/chats/${idContacto}/pedidos` : `/admin/whatsapp/pedidos/${pedido.id}/editar`, {
                ...(editables && {
                    productos: lineas.map((l) => ({ descripcion: l.descripcion.trim(), precio: String(l.precio).replace(',', '.'), cantidad: parseInt(l.cantidad, 10) || 1, imagen: l.imagen })),
                }),
                nombre_entrega: nombre,
                punto_entrega: punto,
                enviar_qr: nuevo ? enviarQr : cambioTotal && enviarQr,
            });
            alGuardar?.(data.aviso);
            alCerrar();
        } catch (e) {
            setError(errorDe(e));
        } finally {
            setGuardando(false);
        }
    };

    return (
        <Modal abierto={abierto} alCerrar={alCerrar} titulo={nuevo ? 'Nuevo pedido' : `Editar pedido #${pedido.id}`} ancho="max-w-2xl">
            {nuevo && idContacto && (
                <div className="mb-4 flex flex-wrap items-center gap-3 rounded-xl bg-humo/80 p-3">
                    <button type="button" onClick={armarConIa} disabled={armando} className={`${botonSuave} inline-flex items-center gap-2 bg-white`}>
                        <Icono nombre="chispas" className="h-4 w-4 text-vino" />
                        {armando ? 'Leyendo el chat…' : 'Que la IA arme el pedido'}
                    </button>
                    <span className="min-w-[200px] flex-1 text-xs text-joya-gray">Lee la conversación y tus mensajes para el bot, y llena el pedido. Tú lo revisas antes de crearlo.</span>
                </div>
            )}

            {editables ? (
                <>
                    <h3 className="mb-2 text-sm font-medium text-tinta">Productos</h3>
                    {lineas.length === 0 && <p className="mb-2 rounded-xl border border-dashed border-joya-border px-4 py-3 text-sm text-joya-gray">Toca abajo las capturas de los productos que compra el cliente.</p>}
                    <ul className="space-y-2">
                        {lineas.map((l, i) => {
                            const url = urlDe(l);
                            return (
                                <li key={l.clave} id={`linea-${l.clave}`} className={`flex gap-3 rounded-xl border p-2.5 ${eligiendo === l.clave ? 'border-vino bg-rosa/20' : 'border-joya-border'}`}>
                                    <div className="relative shrink-0">
                                        <button
                                            type="button"
                                            onClick={() => setEligiendo(eligiendo === l.clave ? null : l.clave)}
                                            title={url ? 'Cambiar la captura' : 'Elegir una captura'}
                                            className="block h-24 w-[68px] overflow-hidden rounded-lg border border-joya-border bg-humo"
                                        >
                                            {url ? <img src={url} alt="" className="h-full w-full object-cover" /> : <span className="grid h-full place-items-center px-1 text-center text-[10px] text-joya-gray">{eligiendo === l.clave ? 'Elige abajo' : 'Sin captura · elegir'}</span>}
                                        </button>
                                        {url && (
                                            <button type="button" onClick={() => cambiar(l.clave, { imagen: null, url: null })} className="absolute -right-1.5 -top-1.5 grid h-5 w-5 place-items-center rounded-full bg-white text-joya-gray shadow ring-1 ring-joya-border hover:text-red-600" aria-label="Quitar la captura" title="Quitar la captura">
                                                <Icono nombre="cerrar" className="h-3 w-3" grosor={2.4} />
                                            </button>
                                        )}
                                    </div>
                                    <div className="min-w-0 flex-1 space-y-2">
                                        <label className="block text-[11px] text-joya-gray">
                                            Producto {i + 1}
                                            <input value={l.descripcion} onChange={(e) => cambiar(l.clave, { descripcion: e.target.value })} maxLength={120} placeholder="Nombre, ej.: Collar Luna dorado" className={`${campo} mt-0.5`} />
                                        </label>
                                        <div className="flex items-end gap-2">
                                            <span className="hidden flex-1 self-center text-xs text-joya-gray sm:block">{eligiendo === l.clave ? 'Toca una captura de abajo para este producto.' : url ? 'Toca la foto para cambiarla.' : ''}</span>
                                            <label className="min-w-0 flex-1 text-[11px] text-joya-gray sm:w-24 sm:flex-none">
                                                Precio (Bs)
                                                <input value={l.precio} onChange={(e) => cambiar(l.clave, { precio: e.target.value })} inputMode="decimal" placeholder="0" className={`${campo} mt-0.5`} />
                                            </label>
                                            <label className="w-16 shrink-0 text-[11px] text-joya-gray">
                                                Cant.
                                                <input type="number" min={1} value={l.cantidad} onChange={(e) => cambiar(l.clave, { cantidad: e.target.value })} className={`${campo} mt-0.5 px-2`} />
                                            </label>
                                            <button type="button" onClick={() => quitar(l.clave)} className="grid h-[38px] w-9 shrink-0 place-items-center rounded-lg text-joya-gray hover:bg-red-50 hover:text-red-600" aria-label={`Quitar el producto ${i + 1}`} title="Quitar del pedido">
                                                <Icono nombre="basura" className="h-[18px] w-[18px]" />
                                            </button>
                                        </div>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                    <div className="mt-2 flex flex-wrap items-center justify-between gap-2">
                        <button type="button" onClick={() => setLineas((ls) => [...ls, nuevaLinea()])} className="text-sm text-vino underline-offset-4 hover:underline">
                            + Agregar producto sin captura
                        </button>
                        <span className="text-sm text-tinta">
                            Total <strong className="text-base">{dinero(total)}</strong>
                            {!nuevo && cambioTotal && <span className="ml-1 text-xs text-joya-gray">(antes {dinero(pedido.total)})</span>}
                        </span>
                    </div>

                    <div className="mt-4 rounded-xl border border-joya-border p-3">
                        <div className="mb-2 text-xs text-joya-gray">{eligiendo ? 'Elige la captura para ese producto:' : 'Capturas del cliente en este chat (toca una para agregarla al pedido):'}</div>
                        <Capturas capturas={capturas} lineas={lineas} eligiendo={eligiendo} alElegir={elegir} />
                    </div>
                </>
            ) : (
                <div className="mb-2 rounded-xl bg-humo/80 p-3 text-sm text-joya-gray">
                    Este pedido ya {pedido.estado === 'pagado' ? 'está pagado' : 'no está por cobrar'}: sus productos y su total ya no cambian. Aquí puedes corregir el nombre y el punto de entrega.
                </div>
            )}

            <div className="mt-4 grid gap-3 sm:grid-cols-2">
                <label className="text-[11px] text-joya-gray">
                    Nombre y apellido para la entrega
                    <input value={nombre} onChange={(e) => setNombre(e.target.value)} maxLength={150} placeholder="Opcional" className={`${campo} mt-0.5`} />
                </label>
                <label className="text-[11px] text-joya-gray">
                    Punto de entrega
                    <input value={punto} onChange={(e) => setPunto(e.target.value)} maxLength={255} placeholder="Opcional" className={`${campo} mt-0.5`} />
                </label>
            </div>

            {usaQrDelChat && (
                <p className="mt-4 rounded-xl bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
                    Ya le enviaste el QR {qrDelChat.libre ? 'de monto libre' : `de ${dinero(qrDelChat.monto)}`} por el chat a las{' '}
                    {new Date(qrDelChat.fecha).toLocaleTimeString('es-BO', { hour: '2-digit', minute: '2-digit' })}: el pedido usa ese y no se le envía otro. Si después mandó su comprobante, se guarda en el pedido.
                </p>
            )}
            {editables && (nuevo || cambioTotal) && !usaQrDelChat && (
                <label className="mt-4 flex items-start gap-2 text-sm text-tinta">
                    <input type="checkbox" checked={enviarQr && ventanaAbierta} disabled={!ventanaAbierta} onChange={(e) => setEnviarQr(e.target.checked)} className="mt-0.5 rounded border-joya-border text-vino focus:ring-vino/25" />
                    <span>
                        {nuevo ? 'Enviarle ahora el QR de pago' : pedido.qr_libre ? 'Escribirle el nuevo total' : 'Enviarle el QR del nuevo total'} por {dinero(Math.max(0, total - (pedido?.pagado ?? 0)))}
                        <span className="block text-xs text-joya-gray">
                            {ventanaAbierta ? 'Va con el número de pedido y le pide la captura del comprobante.' : 'No se puede: pasaron más de 24 horas desde su último mensaje.'}
                            {!nuevo && pedido.qr_libre && ' Ya tiene el QR de monto libre, que sirve para cualquier monto: no se le envía otro.'}
                            {!nuevo && pedido.tiene_qr && !pedido.qr_libre && ' El QR anterior ya no sirve para este total.'}
                        </span>
                    </span>
                </label>
            )}

            {aviso && <p className="mt-4 rounded-xl bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{aviso}</p>}
            {error && <p className="mt-4 rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}

            <div className="mt-5 flex flex-wrap justify-end gap-2">
                <button type="button" onClick={alCerrar} className={botonSuave}>
                    Cancelar
                </button>
                <button type="button" onClick={guardar} disabled={guardando || armando} className={boton}>
                    {guardando ? 'Guardando…' : nuevo ? 'Crear pedido' : 'Guardar cambios'}
                </button>
            </div>
        </Modal>
    );
}
