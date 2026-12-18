import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { boton, botonSuave, dinero, input } from '@/Components/Admin/Whatsapp';

const TIPOS_FOTO = ['image/jpeg', 'image/png', 'image/webp'];
const MAXIMO_FOTO = 15 * 1024 * 1024;

const lapiz = 'm16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L6.832 19.82a4.5 4.5 0 0 1-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 0 1 1.13-1.897L16.863 4.487Zm0 0L19.5 7.125';

export function IconoLapiz({ className = 'h-4 w-4' }) {
    return (
        <svg className={className} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.8} aria-hidden="true">
            <path strokeLinecap="round" strokeLinejoin="round" d={lapiz} />
        </svg>
    );
}

function IconoMas({ className = 'h-7 w-7' }) {
    return (
        <svg className={className} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.6} aria-hidden="true">
            <path strokeLinecap="round" strokeLinejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
        </svg>
    );
}

function errorDe(e) {
    const datos = e?.response?.data;
    return datos?.error || Object.values(datos?.errors ?? {})[0]?.[0] || (e?.response?.status === 413 ? 'La foto pesa demasiado.' : 'No se pudo guardar. Intenta de nuevo.');
}

/** Uploads a photo to the order's folder; it is not sent to the customer. */
async function subirFoto(archivo) {
    if (!archivo) throw new Error('Elige una foto.');
    if (!TIPOS_FOTO.includes(archivo.type)) throw new Error('El archivo tiene que ser una foto (JPG, PNG o WebP).');
    if (archivo.size > MAXIMO_FOTO) throw new Error('La foto pesa más de 15 MB.');
    const datos = new FormData();
    datos.append('foto', archivo);
    try {
        const { data } = await axios.post('/admin/whatsapp/pedidos/foto', datos, { headers: { Accept: 'application/json' } });
        return data; // { foto, url }
    } catch (e) {
        throw new Error(errorDe(e));
    }
}

/** The first image among the files dropped or chosen. */
const primeraImagen = (lista) => Array.from(lista ?? []).find((a) => a.type.startsWith('image/')) ?? Array.from(lista ?? [])[0];

/** Lets a box take an image dragged from the computer. */
function useSoltarFoto(alSoltar, activo = true) {
    const [encima, setEncima] = useState(false);
    if (!activo) return [false, {}];

    return [
        encima,
        {
            onDragOver: (e) => {
                if (!e.dataTransfer.types.includes('Files')) return;
                e.preventDefault();
                e.dataTransfer.dropEffect = 'copy';
                setEncima(true);
            },
            onDragLeave: (e) => !e.currentTarget.contains(e.relatedTarget) && setEncima(false),
            onDrop: (e) => {
                if (!e.dataTransfer.files.length) return;
                e.preventDefault();
                setEncima(false);
                alSoltar(primeraImagen(e.dataTransfer.files));
            },
        },
    ];
}

/**
 * One product of an order, with its photo. The pencil opens the editor right here: photo, name and,
 * while the order waits for payment, quantity and price. Without a photo, the box adds one with a tap
 * or by dragging an image onto it.
 */
export default function ProductoDelPedido({ pedido, item, indice, alAviso }) {
    const [editando, setEditando] = useState(false);
    const [ocupado, setOcupado] = useState(false);
    const [error, setError] = useState('');
    const elegir = useRef(null);
    const editable = pedido.estado !== 'cancelado';

    const guardar = async (datos) => {
        setOcupado(true);
        setError('');
        try {
            const { data } = await axios.post(`/admin/whatsapp/pedidos/${pedido.id}/productos/${indice}`, datos, { headers: { Accept: 'application/json' } });
            router.reload({ preserveScroll: true, onSuccess: () => alAviso(data.aviso) });
            setEditando(false);
        } catch (e) {
            setError(errorDe(e));
        } finally {
            setOcupado(false);
        }
    };

    // A photo added from the card itself (the + box, or dropped onto it) is saved at once.
    const agregarFoto = async (archivo) => {
        setOcupado(true);
        setError('');
        try {
            const { foto } = await subirFoto(archivo);
            await guardar({ foto });
        } catch (e) {
            setError(e.message);
            setOcupado(false);
        }
    };

    const [encima, soltar] = useSoltarFoto(agregarFoto, editable && !editando && !ocupado);

    if (editando) {
        return <Editor pedido={pedido} item={item} ocupado={ocupado} error={error} alGuardar={guardar} alCancelar={() => (setEditando(false), setError(''))} />;
    }

    return (
        <li className="w-28 text-xs sm:w-36">
            <div className="group relative aspect-square w-full" {...soltar}>
                {item.imagen ? (
                    <a href={item.imagen} target="_blank" rel="noreferrer" title="Ver la foto en grande">
                        <img src={item.imagen} alt={item.descripcion} className="h-full w-full rounded-lg border border-joya-border object-cover" />
                    </a>
                ) : editable ? (
                    <button
                        type="button"
                        onClick={() => elegir.current?.click()}
                        disabled={ocupado}
                        className="flex h-full w-full flex-col items-center justify-center gap-1 rounded-lg border border-dashed border-joya-border text-joya-gray transition-colors hover:border-vino hover:bg-rosa/20 hover:text-vino"
                        title="Agregar una foto: tócalo para elegirla o arrastra una imagen aquí"
                    >
                        <IconoMas />
                        <span>Agregar foto</span>
                    </button>
                ) : (
                    <div className="grid h-full w-full place-items-center rounded-lg border border-dashed border-joya-border text-joya-gray">Sin captura</div>
                )}

                {editable && (
                    <button
                        type="button"
                        onClick={() => setEditando(true)}
                        disabled={ocupado}
                        className="absolute right-1.5 top-1.5 grid h-8 w-8 place-items-center rounded-full bg-white/95 text-tinta shadow ring-1 ring-joya-border transition-opacity hover:text-vino focus-visible:opacity-100 [@media(hover:hover)]:opacity-0 [@media(hover:hover)]:group-hover:opacity-100"
                        aria-label={`Editar ${item.descripcion}`}
                        title="Editar este producto"
                    >
                        <IconoLapiz />
                    </button>
                )}

                {(encima || ocupado) && (
                    <div className="pointer-events-none absolute inset-0 grid place-items-center rounded-lg border-2 border-dashed border-vino bg-white/85 p-2 text-center text-[11px] text-vino">
                        {ocupado ? 'Guardando…' : item.imagen ? 'Suelta para cambiar la foto' : 'Suelta para agregar la foto'}
                    </div>
                )}
                <input ref={elegir} type="file" accept={TIPOS_FOTO.join(',')} className="hidden" onChange={(e) => (agregarFoto(e.target.files[0]), (e.target.value = ''))} />
            </div>
            <div className="mt-1 font-medium text-tinta">
                {item.cantidad} × {dinero(item.precio)}
            </div>
            <div className="text-joya-gray">{item.descripcion}</div>
            {error && <div className="mt-1 text-red-700">{error}</div>}
        </li>
    );
}

/** The product's editor, in place of its box on the card. */
function Editor({ pedido, item, ocupado, error, alGuardar, alCancelar }) {
    const [descripcion, setDescripcion] = useState(item.descripcion);
    const [cantidad, setCantidad] = useState(String(item.cantidad));
    const [precio, setPrecio] = useState(String(item.precio));
    // null: keep the photo; { foto, url }: a new one; false: no photo.
    const [foto, setFoto] = useState(null);
    const [subiendo, setSubiendo] = useState(false);
    const [errorFoto, setErrorFoto] = useState('');
    const elegir = useRef(null);
    const cobrando = pedido.estado === 'pendiente';
    const url = foto === false ? null : foto?.url ?? item.imagen;

    const cambiarFoto = async (archivo) => {
        setSubiendo(true);
        setErrorFoto('');
        try {
            setFoto(await subirFoto(archivo));
        } catch (e) {
            setErrorFoto(e.message);
        } finally {
            setSubiendo(false);
        }
    };
    const [encima, soltar] = useSoltarFoto(cambiarFoto, !subiendo && !ocupado);

    const enviar = (e) => {
        e.preventDefault();
        alGuardar({
            descripcion: descripcion.trim(),
            ...(cobrando ? { cantidad: parseInt(cantidad, 10) || 0, precio: String(precio).replace(',', '.') } : {}),
            ...(foto === false ? { quitar_foto: true } : foto ? { foto: foto.foto } : {}),
        });
    };

    const nuevoSubtotal = (parseInt(cantidad, 10) || 0) * (Number(String(precio).replace(',', '.')) || 0);
    const cambiaTotal = cobrando && Math.round(nuevoSubtotal * 100) !== Math.round(item.cantidad * item.precio * 100);

    return (
        <li className="w-full rounded-xl border border-vino/40 bg-rosa/10 p-3 text-sm sm:w-[26rem]">
            <form onSubmit={enviar} className="flex flex-col gap-3 sm:flex-row">
                <div className="w-28 shrink-0">
                    <div className="relative aspect-square w-full" {...soltar}>
                        <button
                            type="button"
                            onClick={() => elegir.current?.click()}
                            className="block h-full w-full overflow-hidden rounded-lg border border-dashed border-joya-border bg-white text-joya-gray hover:border-vino hover:text-vino"
                            title={url ? 'Cambiar la foto: tócala o arrastra otra imagen aquí' : 'Agregar una foto: tócalo o arrastra una imagen aquí'}
                        >
                            {url ? (
                                <img src={url} alt="" className="h-full w-full object-cover" />
                            ) : (
                                <span className="flex h-full flex-col items-center justify-center gap-1 text-xs">
                                    <IconoMas className="h-6 w-6" />
                                    Agregar foto
                                </span>
                            )}
                        </button>
                        {url && (
                            <span className="pointer-events-none absolute right-1.5 top-1.5 grid h-7 w-7 place-items-center rounded-full bg-white/95 text-tinta shadow ring-1 ring-joya-border">
                                <IconoLapiz className="h-3.5 w-3.5" />
                            </span>
                        )}
                        {(encima || subiendo) && (
                            <div className="pointer-events-none absolute inset-0 grid place-items-center rounded-lg border-2 border-dashed border-vino bg-white/85 p-2 text-center text-[11px] text-vino">
                                {subiendo ? 'Subiendo…' : 'Suelta la foto aquí'}
                            </div>
                        )}
                        <input ref={elegir} type="file" accept={TIPOS_FOTO.join(',')} className="hidden" onChange={(e) => (cambiarFoto(e.target.files[0]), (e.target.value = ''))} />
                    </div>
                    {url && (
                        <button type="button" onClick={() => setFoto(false)} className="mt-1 text-xs text-joya-gray underline underline-offset-4 hover:text-red-700">
                            Quitar foto
                        </button>
                    )}
                    {foto === false && item.imagen && (
                        <button type="button" onClick={() => setFoto(null)} className="mt-1 text-xs text-joya-gray underline underline-offset-4 hover:text-vino">
                            Dejar la que tenía
                        </button>
                    )}
                    {errorFoto && <p className="mt-1 text-xs text-red-700">{errorFoto}</p>}
                </div>

                <div className="min-w-0 flex-1 space-y-2">
                    <label className="block">
                        <span className="mb-1 block text-xs text-joya-gray">Nombre</span>
                        <input value={descripcion} onChange={(e) => setDescripcion(e.target.value)} maxLength={120} required autoFocus className={`${input} py-2`} />
                    </label>
                    <div className="flex gap-2">
                        <label className="block w-20">
                            <span className="mb-1 block text-xs text-joya-gray">Cantidad</span>
                            <input type="number" inputMode="numeric" min="1" step="1" value={cantidad} onChange={(e) => setCantidad(e.target.value)} disabled={!cobrando} required className={`${input} px-3 py-2 disabled:bg-humo disabled:text-joya-gray`} />
                        </label>
                        <label className="block flex-1">
                            <span className="mb-1 block text-xs text-joya-gray">Precio (Bs)</span>
                            <input type="number" inputMode="decimal" min="0.01" step="0.01" value={precio} onChange={(e) => setPrecio(e.target.value)} disabled={!cobrando} required className={`${input} px-3 py-2 disabled:bg-humo disabled:text-joya-gray`} />
                        </label>
                    </div>
                    {!cobrando && <p className="text-xs text-joya-gray">El pedido ya está pagado: la cantidad y el precio no se cambian, para que el total siga cuadrando con lo que pagó.</p>}
                    {cambiaTotal && (
                        <p className="text-xs text-amber-800">
                            Este producto quedará en {dinero(nuevoSubtotal)} y cambiará el total del pedido.
                            {pedido.qr && ' Si su QR era de un monto fijo, tendrás que enviarle uno nuevo.'}
                        </p>
                    )}
                    {error && <p className="text-xs text-red-700">{error}</p>}
                    <div className="flex flex-wrap gap-2 pt-1">
                        <button type="submit" disabled={ocupado || subiendo} className={`${boton} px-5 py-2`}>
                            {ocupado ? 'Guardando…' : 'Guardar'}
                        </button>
                        <button type="button" onClick={alCancelar} disabled={ocupado} className={botonSuave}>
                            Cancelar
                        </button>
                    </div>
                </div>
            </form>
        </li>
    );
}
