import { Link } from '@inertiajs/react';
import axios from 'axios';
import { useEffect, useRef, useState } from 'react';
import AdminLayout from './AdminLayout';

const TIPO_AYUDA = {
    individual: 'Crea una imagen por cada foto',
    conjunto: 'Junta todas las fotos en una imagen',
    plantilla: 'Usa la plantilla + tus fotos reales',
};

let siguienteId = 1;
const conVista = (files) =>
    Array.from(files || [])
        .filter((f) => f.type.startsWith('image/'))
        .map((file) => ({ id: siguienteId++, file, url: URL.createObjectURL(file) }));

function ZonaFotos({ titulo, ayuda, fotos, onAgregar, onQuitar, multiple = true, className = '' }) {
    const [arrastrando, setArrastrando] = useState(false);
    const inputRef = useRef(null);

    return (
        <div className={className}>
            <div className="mb-2 flex items-baseline justify-between gap-3">
                <p className="text-sm font-medium text-joya-black">{titulo}</p>
                {ayuda && <p className="text-[11px] text-joya-gray">{ayuda}</p>}
            </div>
            <div
                onDrop={(e) => {
                    e.preventDefault();
                    setArrastrando(false);
                    onAgregar(e.dataTransfer.files);
                }}
                onDragOver={(e) => {
                    e.preventDefault();
                    setArrastrando(true);
                }}
                onDragLeave={() => setArrastrando(false)}
                className={`rounded-[14px] border-2 border-dashed p-3 transition-colors ${arrastrando ? 'border-vino bg-rosa/50' : 'border-joya-border'}`}
            >
                <input
                    ref={inputRef}
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    multiple={multiple}
                    className="hidden"
                    onChange={(e) => {
                        onAgregar(e.target.files);
                        e.target.value = '';
                    }}
                />
                <div className="flex flex-wrap gap-3">
                    {fotos.map((f) => (
                        <div key={f.id} className="group relative h-28 w-28 overflow-hidden rounded-[12px] border border-joya-border bg-humo">
                            <img src={f.url} alt="" className="h-full w-full object-cover" />
                            <button
                                type="button"
                                onClick={() => onQuitar(f.id)}
                                className="absolute right-1 top-1 grid h-6 w-6 place-items-center rounded-full bg-black/60 text-xs text-white hover:bg-red-500"
                                aria-label="Quitar foto"
                            >
                                ✕
                            </button>
                        </div>
                    ))}
                    {(multiple || fotos.length === 0) && (
                        <button
                            type="button"
                            onClick={() => inputRef.current?.click()}
                            className="flex h-28 w-28 flex-col items-center justify-center rounded-[12px] border border-joya-border text-joya-gray transition-colors hover:border-vino hover:text-vino"
                        >
                            <span className="text-2xl leading-none">+</span>
                            <span className="mt-1 px-2 text-center text-[11px]">{multiple ? 'Agregar fotos' : 'Subir plantilla'}</span>
                        </button>
                    )}
                </div>
                <p className="mt-2 text-[11px] text-joya-gray">Arrastra aquí o haz click en +. JPG, PNG o WebP.</p>
            </div>
        </div>
    );
}

function Tarjeta({ imagen, trabajo, onVer, onEliminar }) {
    if (trabajo && trabajo.estado !== 'listo') {
        return (
            <div className="overflow-hidden rounded-[14px] border border-joya-border bg-white">
                <div className={`grid aspect-square place-items-center p-4 text-center ${trabajo.estado === 'error' ? 'bg-red-50' : 'bg-humo'}`}>
                    {trabajo.estado === 'error' ? (
                        <p className="text-xs text-red-600">{trabajo.error}</p>
                    ) : (
                        <div className="flex flex-col items-center gap-2">
                            <div className="h-6 w-6 animate-spin rounded-full border-2 border-vino border-t-transparent" />
                            <span className="text-xs text-joya-gray">{trabajo.estado === 'espera' ? 'En espera…' : 'Creando imagen…'}</span>
                        </div>
                    )}
                </div>
                <p className="truncate px-3 py-2 text-xs text-joya-gray">{trabajo.titulo}</p>
            </div>
        );
    }

    return (
        <div className="group overflow-hidden rounded-[14px] border border-joya-border bg-white">
            <button type="button" onClick={() => onVer(imagen)} className="block aspect-square w-full bg-humo">
                <img src={imagen.url} alt="" loading="lazy" className="h-full w-full object-contain" />
            </button>
            <div className="flex items-center gap-2 px-3 py-2">
                <a href={imagen.url} download={imagen.nombre} className="text-xs font-medium text-vino underline underline-offset-4">
                    Descargar
                </a>
                <button type="button" onClick={() => onEliminar(imagen)} className="ml-auto text-xs text-joya-gray hover:text-red-600">
                    Eliminar
                </button>
            </div>
        </div>
    );
}

export default function Estudio({ acciones, generadas: inicial, configurado, maxFotos }) {
    const [fotos, setFotos] = useState([]);
    const [plantilla, setPlantilla] = useState([]);
    const [trabajos, setTrabajos] = useState([]);
    const [generadas, setGeneradas] = useState(inicial);
    const [aviso, setAviso] = useState('');
    const [viendo, setViendo] = useState(null);

    const hayPlantilla = acciones.some((a) => a.tipo === 'plantilla');
    const ocupado = trabajos.some((t) => t.estado === 'espera' || t.estado === 'creando');

    useEffect(() => {
        const cerrar = (e) => e.key === 'Escape' && setViendo(null);
        window.addEventListener('keydown', cerrar);
        return () => window.removeEventListener('keydown', cerrar);
    }, []);

    const actualizar = (id, cambios) => setTrabajos((ts) => ts.map((t) => (t.id === id ? { ...t, ...cambios } : t)));

    const enviar = async (trabajo, accion, archivos, archivoPlantilla) => {
        actualizar(trabajo.id, { estado: 'creando' });
        const fd = new FormData();
        fd.append('accion_id', accion.id);
        archivos.forEach((f) => fd.append('imagenes[]', f));
        if (archivoPlantilla) fd.append('plantilla', archivoPlantilla);
        try {
            const { data } = await axios.post('/admin/estudio/generar', fd, { timeout: 240000 });
            actualizar(trabajo.id, { estado: 'listo', imagen: data.imagen });
            setGeneradas((g) => [data.imagen, ...g]);
        } catch (e) {
            const errores = e.response?.data?.errors;
            const mensaje = errores ? Object.values(errores).flat()[0] : e.response?.data?.message;
            actualizar(trabajo.id, {
                estado: 'error',
                error: mensaje || (e.code === 'ECONNABORTED' ? 'Tardó demasiado. Intenta de nuevo.' : 'No se pudo crear la imagen.'),
            });
        }
    };

    const usar = async (accion) => {
        setAviso('');
        if (!configurado) return setAviso('Primero pega tu clave de Gemini en "Botones y ajustes".');
        if (fotos.length === 0) return setAviso(accion.tipo === 'plantilla' ? 'Sube al menos una foto real del producto.' : 'Sube al menos una foto.');
        if (accion.tipo === 'plantilla' && plantilla.length === 0) return setAviso('Este botón necesita también una imagen plantilla.');
        const limite = accion.tipo === 'plantilla' ? maxFotos - 1 : maxFotos;
        if (accion.tipo !== 'individual' && fotos.length > limite) return setAviso(`Este botón acepta hasta ${limite} fotos a la vez.`);

        const grupos = accion.tipo === 'individual' ? fotos.map((f) => [f.file]) : [fotos.map((f) => f.file)];
        const nuevos = grupos.map((archivos, i) => ({
            id: `${Date.now()}-${i}`,
            titulo: accion.titulo + (grupos.length > 1 ? ` · foto ${i + 1}` : ''),
            estado: 'espera',
            archivos,
        }));
        setTrabajos((ts) => [...nuevos, ...ts]);

        // One at a time, so several photos don't hit Gemini's rate limit together.
        for (const t of nuevos) {
            await enviar(t, accion, t.archivos, accion.tipo === 'plantilla' ? plantilla[0].file : null);
        }
    };

    const eliminar = async (imagen) => {
        if (!confirm('¿Eliminar esta imagen generada?')) return;
        await axios.delete(`/admin/estudio/imagenes/${encodeURIComponent(imagen.nombre)}`);
        setGeneradas((g) => g.filter((x) => x.nombre !== imagen.nombre));
        setTrabajos((ts) => ts.filter((t) => t.imagen?.nombre !== imagen.nombre));
    };

    const enCurso = trabajos.filter((t) => t.estado !== 'listo');

    return (
        <AdminLayout title="Estudio IA" active="estudio">
            <div className="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
                <div className="mb-8 flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="font-display text-[40px] font-normal leading-none text-tinta">Estudio IA</h1>
                        <p className="mt-1 max-w-2xl text-sm text-joya-gray">Sube tus fotos y elige un botón: Gemini crea la imagen de catálogo con el prompt guardado en ese botón.</p>
                    </div>
                    <Link href="/admin/estudio/botones" className="rounded-full border border-joya-border px-4 py-2 text-xs uppercase tracking-[0.12em] text-joya-gray hover:border-vino hover:text-vino">
                        Botones y ajustes
                    </Link>
                </div>

                {!configurado && (
                    <div className="mb-6 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        Falta conectar Gemini. Ve a{' '}
                        <Link href="/admin/estudio/botones" className="font-medium underline">
                            Botones y ajustes
                        </Link>{' '}
                        y pega tu clave de API.
                    </div>
                )}

                <div className="space-y-6 rounded-[18px] border border-joya-border bg-white p-6">
                    <div className={`grid gap-6 ${hayPlantilla ? 'lg:grid-cols-[1fr_auto]' : ''}`}>
                        <ZonaFotos
                            titulo="1. Tus fotos"
                            ayuda={`Hasta ${maxFotos} por imagen`}
                            fotos={fotos}
                            onAgregar={(files) => setFotos((f) => [...f, ...conVista(files)])}
                            onQuitar={(id) => setFotos((f) => f.filter((x) => x.id !== id))}
                        />
                        {hayPlantilla && (
                            <ZonaFotos
                                titulo="Imagen plantilla"
                                ayuda={'Solo para: ' + acciones.filter((a) => a.tipo === 'plantilla').map((a) => a.titulo).join(', ')}
                                fotos={plantilla}
                                multiple={false}
                                onAgregar={(files) => setPlantilla(conVista(files).slice(0, 1))}
                                onQuitar={() => setPlantilla([])}
                                className="lg:w-[320px]"
                            />
                        )}
                    </div>

                    <div>
                        <p className="mb-2 text-sm font-medium text-joya-black">2. Elige qué hacer</p>
                        {acciones.length === 0 ? (
                            <p className="text-sm text-joya-gray">
                                No hay botones activos.{' '}
                                <Link href="/admin/estudio/botones" className="text-vino underline">
                                    Crea uno
                                </Link>
                                .
                            </p>
                        ) : (
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                {acciones.map((a) => (
                                    <button
                                        key={a.id}
                                        type="button"
                                        disabled={ocupado}
                                        onClick={() => usar(a)}
                                        className="rounded-[14px] border border-joya-border bg-white p-4 text-left transition-colors hover:border-vino hover:bg-rosa/30 disabled:cursor-wait disabled:opacity-50"
                                    >
                                        <span className="block font-medium text-vino">{a.titulo}</span>
                                        {a.descripcion && <span className="mt-1 block text-xs text-joya-gray">{a.descripcion}</span>}
                                        <span className="mt-2 block text-[10px] uppercase tracking-[0.15em] text-joya-gray/80">{TIPO_AYUDA[a.tipo]}</span>
                                    </button>
                                ))}
                            </div>
                        )}
                        {aviso && <p className="mt-3 text-sm text-red-600">{aviso}</p>}
                        {ocupado && <p className="mt-3 text-xs text-joya-gray">Cada imagen tarda entre 10 y 40 segundos. No cierres esta página.</p>}
                    </div>
                </div>

                <div className="mt-10">
                    <div className="mb-4 flex items-baseline justify-between">
                        <h2 className="font-display text-[28px] font-normal text-tinta">Imágenes generadas</h2>
                        <span className="text-xs text-joya-gray">Se guardan en el servidor hasta que las elimines</span>
                    </div>
                    {enCurso.length === 0 && generadas.length === 0 ? (
                        <p className="rounded-[18px] border border-dashed border-joya-border p-10 text-center text-sm text-joya-gray">Aún no hay imágenes. Sube una foto y presiona un botón.</p>
                    ) : (
                        <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                            {enCurso.map((t) => (
                                <div key={t.id} className="relative">
                                    <Tarjeta trabajo={t} />
                                    {t.estado === 'error' && (
                                        <button
                                            type="button"
                                            onClick={() => setTrabajos((ts) => ts.filter((x) => x.id !== t.id))}
                                            className="absolute right-2 top-2 grid h-6 w-6 place-items-center rounded-full bg-white text-xs text-joya-gray shadow hover:text-red-600"
                                            aria-label="Cerrar"
                                        >
                                            ✕
                                        </button>
                                    )}
                                </div>
                            ))}
                            {generadas.map((g) => (
                                <Tarjeta key={g.nombre} imagen={g} onVer={setViendo} onEliminar={eliminar} />
                            ))}
                        </div>
                    )}
                </div>
            </div>

            {viendo && (
                <div className="fixed inset-0 z-[60] flex items-center justify-center bg-black/80 p-4" onClick={() => setViendo(null)}>
                    <img src={viendo.url} alt="" className="max-h-[85vh] max-w-full rounded-lg bg-white object-contain" onClick={(e) => e.stopPropagation()} />
                    <div className="absolute bottom-6 flex gap-3" onClick={(e) => e.stopPropagation()}>
                        <a href={viendo.url} download={viendo.nombre} className="rounded-full bg-white px-5 py-2 text-sm font-medium text-vino">
                            Descargar
                        </a>
                        <button type="button" onClick={() => setViendo(null)} className="rounded-full border border-white/60 px-5 py-2 text-sm text-white">
                            Cerrar
                        </button>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}
