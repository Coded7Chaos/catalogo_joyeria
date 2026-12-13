import { Link, router, useForm, usePage } from '@inertiajs/react';
import axios from 'axios';
import { useState } from 'react';
import AdminLayout from './AdminLayout';

const input = 'w-full border border-joya-border rounded-lg px-4 py-2.5 text-sm focus:border-vino focus:ring-1 focus:ring-vino/25';
const etiqueta = 'mb-1.5 block text-sm font-medium text-joya-black';

const TIPOS = [
    { valor: 'individual', texto: 'Una imagen por cada foto', ayuda: 'Cada foto subida se envía por separado con este prompt.' },
    { valor: 'conjunto', texto: 'Todas las fotos en una imagen', ayuda: 'Todas las fotos se envían juntas y sale una sola imagen.' },
    { valor: 'plantilla', texto: 'Plantilla + fotos reales', ayuda: 'Se envía primero la imagen plantilla y después las fotos reales.' },
];

const vacia = { titulo: '', descripcion: '', prompt: '', tipo: 'individual', proporcion: '', orden: '', activo: true };

function FormAccion({ accion, proporciones, onCancelar }) {
    const form = useForm(accion ? { ...vacia, ...accion, descripcion: accion.descripcion ?? '', proporcion: accion.proporcion ?? '' } : vacia);
    const d = form.data;
    const tipo = TIPOS.find((t) => t.valor === d.tipo);

    const guardar = (e) => {
        e.preventDefault();
        const datos = { ...d, proporcion: d.proporcion || null, orden: d.orden === '' ? null : d.orden };
        form.transform(() => datos);
        if (accion) form.put(`/admin/estudio/botones/${accion.id}`, { preserveScroll: true });
        else form.post('/admin/estudio/botones', { preserveScroll: true, onSuccess: () => { form.reset(); onCancelar?.(); } });
    };

    return (
        <form onSubmit={guardar} className="space-y-4 rounded-[18px] border border-joya-border bg-white p-6">
            <div className="grid gap-4 sm:grid-cols-[1fr_1fr]">
                <div>
                    <label className={etiqueta}>Texto del botón</label>
                    <input value={d.titulo} onChange={(e) => form.setData('titulo', e.target.value)} maxLength={60} placeholder="Ej: Fondo blanco" className={input} />
                    {form.errors.titulo && <p className="mt-1 text-xs text-red-500">{form.errors.titulo}</p>}
                </div>
                <div>
                    <label className={etiqueta}>Descripción corta (opcional)</label>
                    <input value={d.descripcion} onChange={(e) => form.setData('descripcion', e.target.value)} maxLength={200} placeholder="Se muestra debajo del botón" className={input} />
                    {form.errors.descripcion && <p className="mt-1 text-xs text-red-500">{form.errors.descripcion}</p>}
                </div>
            </div>

            <div className="grid gap-4 sm:grid-cols-[1fr_180px_110px]">
                <div>
                    <label className={etiqueta}>Qué fotos usa</label>
                    <select value={d.tipo} onChange={(e) => form.setData('tipo', e.target.value)} className={input}>
                        {TIPOS.map((t) => (
                            <option key={t.valor} value={t.valor}>
                                {t.texto}
                            </option>
                        ))}
                    </select>
                    <p className="mt-1 text-[11px] text-joya-gray">{tipo?.ayuda}</p>
                </div>
                <div>
                    <label className={etiqueta}>Proporción</label>
                    <select value={d.proporcion} onChange={(e) => form.setData('proporcion', e.target.value)} className={input}>
                        <option value="">Automática</option>
                        {proporciones.map((p) => (
                            <option key={p} value={p}>
                                {p}
                                {p === '1:1' ? ' (cuadrada)' : p === '4:5' ? ' (Instagram)' : p === '9:16' ? ' (historia)' : ''}
                            </option>
                        ))}
                    </select>
                    {form.errors.proporcion && <p className="mt-1 text-xs text-red-500">{form.errors.proporcion}</p>}
                </div>
                <div>
                    <label className={etiqueta}>Orden</label>
                    <input type="number" min={0} value={d.orden} onChange={(e) => form.setData('orden', e.target.value)} className={input} />
                </div>
            </div>

            <div>
                <label className={etiqueta}>Prompt que se envía a Gemini</label>
                <textarea rows={8} value={d.prompt} onChange={(e) => form.setData('prompt', e.target.value)} className={`${input} font-mono text-[13px] leading-relaxed`} placeholder="Describe con detalle cómo debe quedar la imagen…" />
                {d.tipo === 'plantilla' && <p className="mt-1 text-[11px] text-joya-gray">Las imágenes llegan a Gemini marcadas como "PLANTILLA" y "PRODUCTO REAL 1, 2…": puedes nombrarlas así en el prompt.</p>}
                {form.errors.prompt && <p className="mt-1 text-xs text-red-500">{form.errors.prompt}</p>}
            </div>

            <div className="flex flex-wrap items-center gap-3">
                <label className="mr-auto flex items-center gap-2 text-sm text-joya-black">
                    <input type="checkbox" checked={!!d.activo} onChange={(e) => form.setData('activo', e.target.checked)} className="rounded border-joya-border text-vino focus:ring-vino" />
                    Visible en el Estudio
                </label>
                {accion && (
                    <button
                        type="button"
                        onClick={() => confirm(`¿Eliminar el botón "${accion.titulo}"?`) && router.delete(`/admin/estudio/botones/${accion.id}`, { preserveScroll: true })}
                        className="rounded-full px-4 py-2.5 text-sm text-joya-gray hover:text-red-600"
                    >
                        Eliminar
                    </button>
                )}
                {onCancelar && (
                    <button type="button" onClick={onCancelar} className="rounded-full px-4 py-2.5 text-sm text-joya-gray hover:text-vino">
                        Cancelar
                    </button>
                )}
                <button type="submit" disabled={form.processing} className="rounded-full bg-vino px-6 py-2.5 text-sm font-medium text-white hover:bg-vino-deep disabled:opacity-50">
                    {form.processing ? 'Guardando…' : form.recentlySuccessful ? 'Guardado ✓' : accion ? 'Guardar cambios' : 'Crear botón'}
                </button>
            </div>
        </form>
    );
}

function Ajustes({ ajustes }) {
    const form = useForm({ clave: '', borrar_clave: false, modelo: ajustes.modelo });
    const [prueba, setPrueba] = useState(null);
    const [probando, setProbando] = useState(false);

    const probar = async () => {
        setProbando(true);
        setPrueba(null);
        try {
            const { data } = await axios.post('/admin/estudio/probar');
            setPrueba(data);
        } catch (e) {
            setPrueba({ ok: false, message: e.response?.data?.message || 'No se pudo probar la conexión.' });
        } finally {
            setProbando(false);
        }
    };

    const origen = {
        env: `Configurada en el archivo .env del servidor (termina en …${ajustes.claveTermina}).`,
        panel: `Guardada aquí (termina en …${ajustes.claveTermina}).`,
    }[ajustes.origenClave];

    return (
        <div className="rounded-[18px] border border-joya-border bg-white p-6">
            <p className="mb-4 text-[11px] uppercase tracking-[0.2em] text-joya-gray">Conexión con Gemini</p>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put('/admin/estudio/ajustes', { preserveScroll: true, onSuccess: () => form.setData((d) => ({ ...d, clave: '', borrar_clave: false })) });
                }}
                className="space-y-4"
            >
                <div>
                    <label className={etiqueta}>Clave de API</label>
                    <p className={`mb-2 text-xs ${origen ? 'text-emerald-700' : 'text-amber-700'}`}>{origen || 'Todavía no hay una clave.'}</p>
                    {ajustes.origenClave !== 'env' && (
                        <>
                            <input type="password" autoComplete="off" value={form.data.clave} onChange={(e) => form.setData('clave', e.target.value)} placeholder={ajustes.origenClave ? 'Pega una clave nueva para reemplazarla' : 'Pega aquí tu clave (empieza con AIza…)'} className={`${input} font-mono`} />
                            {ajustes.origenClave === 'panel' && (
                                <label className="mt-2 flex items-center gap-2 text-xs text-joya-gray">
                                    <input type="checkbox" checked={form.data.borrar_clave} onChange={(e) => form.setData('borrar_clave', e.target.checked)} className="rounded border-joya-border text-vino focus:ring-vino" />
                                    Borrar la clave guardada
                                </label>
                            )}
                        </>
                    )}
                    <p className="mt-1 text-[11px] text-joya-gray">
                        Créala en{' '}
                        <a href="https://aistudio.google.com/apikey" target="_blank" rel="noopener noreferrer" className="text-vino underline">
                            aistudio.google.com/apikey
                        </a>
                        . Se guarda cifrada.
                    </p>
                </div>
                <div>
                    <label className={etiqueta}>Modelo</label>
                    <input value={form.data.modelo} onChange={(e) => form.setData('modelo', e.target.value)} placeholder={ajustes.modeloPorDefecto} className={`${input} font-mono`} />
                    <p className="mt-1 text-[11px] text-joya-gray">Déjalo vacío para usar {ajustes.modeloPorDefecto}.</p>
                    {form.errors.modelo && <p className="mt-1 text-xs text-red-500">{form.errors.modelo}</p>}
                </div>
                <div className="flex flex-wrap gap-3">
                    <button type="submit" disabled={form.processing} className="rounded-full bg-vino px-6 py-2.5 text-sm font-medium text-white hover:bg-vino-deep disabled:opacity-50">
                        {form.processing ? 'Guardando…' : 'Guardar'}
                    </button>
                    <button type="button" onClick={probar} disabled={probando} className="rounded-full border border-joya-border px-5 py-2.5 text-sm text-joya-gray hover:border-vino hover:text-vino disabled:opacity-50">
                        {probando ? 'Probando…' : 'Probar conexión'}
                    </button>
                </div>
            </form>

            {prueba && (
                <div className={`mt-4 rounded-lg border px-4 py-3 text-sm ${prueba.ok ? (prueba.modeloDisponible ? 'border-green-200 bg-green-50 text-green-700' : 'border-amber-200 bg-amber-50 text-amber-800') : 'border-red-200 bg-red-50 text-red-700'}`}>
                    {!prueba.ok && prueba.message}
                    {prueba.ok && (
                        <>
                            <p>{prueba.modeloDisponible ? `Conexión correcta. El modelo ${prueba.modelo} está disponible.` : `La clave funciona, pero el modelo ${prueba.modelo} no aparece en tu cuenta. Elige uno de la lista:`}</p>
                            {prueba.modelos.length > 0 && (
                                <div className="mt-2 flex flex-wrap gap-2">
                                    {prueba.modelos.map((m) => (
                                        <button key={m} type="button" onClick={() => form.setData('modelo', m)} className="rounded-full border border-current/30 bg-white px-3 py-1 font-mono text-[11px] hover:border-vino hover:text-vino">
                                            {m}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </>
                    )}
                </div>
            )}
        </div>
    );
}

export default function EstudioAcciones({ acciones, ajustes, proporciones }) {
    const { flash } = usePage().props;
    const [creando, setCreando] = useState(false);

    return (
        <AdminLayout title="Estudio IA · Botones" active="estudio">
            <div className="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
                <div className="mb-8 flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <Link href="/admin/estudio" className="text-xs uppercase tracking-[0.15em] text-joya-gray hover:text-vino">
                            ← Estudio IA
                        </Link>
                        <h1 className="mt-2 font-display text-[40px] font-normal leading-none text-tinta">Botones y ajustes</h1>
                        <p className="mt-1 max-w-2xl text-sm text-joya-gray">Cada botón tiene el texto que ves en el Estudio y el prompt que se envía a Gemini por detrás.</p>
                    </div>
                    {!creando && (
                        <button type="button" onClick={() => setCreando(true)} className="rounded-full bg-vino px-6 py-2.5 text-sm font-medium text-white hover:bg-vino-deep">
                            + Nuevo botón
                        </button>
                    )}
                </div>

                {flash?.status && <div className="mb-6 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm font-medium text-green-600">{flash.status}</div>}

                <div className="grid gap-6 lg:grid-cols-[1fr_380px]">
                    <div className="space-y-6">
                        {creando && <FormAccion proporciones={proporciones} onCancelar={() => setCreando(false)} />}
                        {acciones.map((a) => (
                            <FormAccion key={`${a.id}-${a.updated_at}`} accion={a} proporciones={proporciones} />
                        ))}
                        {acciones.length === 0 && !creando && <p className="rounded-[18px] border border-dashed border-joya-border p-10 text-center text-sm text-joya-gray">No hay botones todavía.</p>}
                    </div>
                    <div className="space-y-6">
                        <Ajustes ajustes={ajustes} />
                        <div className="rounded-[18px] border border-joya-border bg-white p-5 text-sm text-joya-gray">
                            <p className="mb-3 text-[11px] uppercase tracking-[0.2em]">Consejos para el prompt</p>
                            <ul className="list-disc space-y-2 pl-4">
                                <li>Pide que la joya se conserve "exactamente igual": forma, color, metal y piedras.</li>
                                <li>Describe fondo, luz y encuadre con detalle; Gemini sigue mejor las instrucciones concretas.</li>
                                <li>Cierra con "No agregues texto, logos ni marcas de agua".</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </AdminLayout>
    );
}
