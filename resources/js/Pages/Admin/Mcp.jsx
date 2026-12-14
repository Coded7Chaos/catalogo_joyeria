import { router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AdminLayout from './AdminLayout';

const input = 'w-full border border-joya-border rounded-lg px-4 py-2.5 text-sm focus:border-vino focus:ring-1 focus:ring-vino/25';

const PERMISOS = {
    'mcp:read': 'Leer',
    'mcp:write': 'Crear y editar',
    'mcp:delete': 'Eliminar',
    'mcp:users': 'Usuarios',
};

const fecha = (iso) => (iso ? new Date(iso).toLocaleDateString('es-BO', { day: 'numeric', month: 'short', year: 'numeric' }) : '—');

const configAntigravity = (url, token) =>
    JSON.stringify({ mcpServers: { catalogo_joyeria: { serverUrl: url, headers: { Authorization: `Bearer ${token}` } } } }, null, 2);

function Copiable({ texto, etiqueta, multilinea = false }) {
    const [copiado, setCopiado] = useState(false);
    const copiar = async () => {
        try {
            await navigator.clipboard.writeText(texto);
            setCopiado(true);
            setTimeout(() => setCopiado(false), 2000);
        } catch {
            alert('No se pudo copiar. Selecciona el texto y cópialo a mano.');
        }
    };

    return (
        <div>
            <div className="mb-1.5 flex items-center justify-between">
                <span className="text-sm font-medium text-joya-black">{etiqueta}</span>
                <button type="button" onClick={copiar} className="rounded-full border border-joya-border px-3 py-1 text-xs text-joya-gray hover:border-vino hover:text-vino">
                    {copiado ? 'Copiado ✓' : 'Copiar'}
                </button>
            </div>
            {multilinea ? (
                <pre className="overflow-x-auto rounded-lg bg-tinta p-4 text-[12px] leading-relaxed text-white">{texto}</pre>
            ) : (
                <code className="block break-all rounded-lg bg-tinta px-4 py-3 text-[12px] text-white">{texto}</code>
            )}
        </div>
    );
}

export default function Mcp({ credenciales, urlMcp }) {
    const { flash } = usePage().props;
    const nueva = flash?.mcpNueva;
    const form = useForm({ nombre: 'antigravity', dias: 90, acceso: 'escritura', eliminar: false, usuarios: false });
    const d = form.data;

    const crear = (e) => {
        e.preventDefault();
        form.post('/admin/mcp', { preserveScroll: true });
    };

    const revocar = (c) => {
        if (confirm(`¿Revocar la credencial "${c.nombre}"? Las conexiones que la usan dejarán de funcionar.`)) {
            router.delete(`/admin/mcp/${c.id}`, { preserveScroll: true });
        }
    };

    return (
        <AdminLayout title="Conexión MCP" active="mcp">
            <div className="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
                <div className="mb-8">
                    <h1 className="font-display text-[40px] font-normal leading-none text-tinta">Conexión MCP</h1>
                    <p className="mt-1 max-w-2xl text-sm text-joya-gray">
                        Credenciales para que un asistente (Antigravity, Codex…) administre el catálogo y suba fotos a esta tienda. Cada una se puede revocar al instante.
                    </p>
                </div>

                {flash?.status && <div className="mb-6 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm font-medium text-green-600">{flash.status}</div>}

                {nueva && (
                    <div className="mb-8 space-y-5 rounded-[18px] border-2 border-vino/30 bg-white p-6">
                        <div>
                            <p className="font-medium text-vino">Credencial "{nueva.nombre}" lista</p>
                            <p className="mt-1 text-sm text-joya-gray">Cópiala ahora: por seguridad no se vuelve a mostrar. Si la pierdes, revócala y crea otra.</p>
                        </div>
                        <Copiable etiqueta="Configuración para Antigravity (mcp_config.json)" texto={configAntigravity(urlMcp, nueva.token)} multilinea />
                        <Copiable etiqueta="Solo la credencial" texto={nueva.token} />
                    </div>
                )}

                <div className="grid gap-6 lg:grid-cols-[1fr_380px]">
                    <div className="space-y-6">
                        <form onSubmit={crear} className="space-y-5 rounded-[18px] border border-joya-border bg-white p-6">
                            <p className="text-[11px] uppercase tracking-[0.2em] text-joya-gray">Nueva credencial</p>
                            <div className="grid gap-4 sm:grid-cols-[1fr_140px]">
                                <div>
                                    <label className="mb-1.5 block text-sm font-medium text-joya-black">Nombre</label>
                                    <input value={d.nombre} onChange={(e) => form.setData('nombre', e.target.value)} maxLength={60} placeholder="Ej: antigravity-laptop" className={input} />
                                    {form.errors.nombre && <p className="mt-1 text-xs text-red-500">{form.errors.nombre}</p>}
                                </div>
                                <div>
                                    <label className="mb-1.5 block text-sm font-medium text-joya-black">Días de validez</label>
                                    <input type="number" min={1} max={365} value={d.dias} onChange={(e) => form.setData('dias', e.target.value)} className={input} />
                                    {form.errors.dias && <p className="mt-1 text-xs text-red-500">{form.errors.dias}</p>}
                                </div>
                            </div>
                            <div className="space-y-2 text-sm text-joya-black">
                                <label className="flex items-center gap-2">
                                    <input type="radio" checked={d.acceso === 'escritura'} onChange={() => form.setData('acceso', 'escritura')} className="text-vino focus:ring-vino" />
                                    Leer, crear y editar el catálogo (incluye subir fotos)
                                </label>
                                <label className="flex items-center gap-2">
                                    <input type="radio" checked={d.acceso === 'lectura'} onChange={() => form.setData({ ...d, acceso: 'lectura', eliminar: false })} className="text-vino focus:ring-vino" />
                                    Solo consultar
                                </label>
                                <label className={`flex items-center gap-2 pl-6 ${d.acceso === 'lectura' ? 'opacity-40' : ''}`}>
                                    <input type="checkbox" disabled={d.acceso === 'lectura'} checked={d.eliminar} onChange={(e) => form.setData('eliminar', e.target.checked)} className="rounded border-joya-border text-vino focus:ring-vino" />
                                    Permitir eliminar
                                </label>
                                <label className="flex items-center gap-2 pl-6">
                                    <input type="checkbox" checked={d.usuarios} onChange={(e) => form.setData('usuarios', e.target.checked)} className="rounded border-joya-border text-vino focus:ring-vino" />
                                    Acceso a usuarios y clientes
                                </label>
                            </div>
                            <button type="submit" disabled={form.processing} className="rounded-full bg-vino px-6 py-2.5 text-sm font-medium text-white hover:bg-vino-deep disabled:opacity-50">
                                {form.processing ? 'Creando…' : 'Crear credencial'}
                            </button>
                        </form>

                        <div className="overflow-hidden rounded-[18px] border border-joya-border bg-white">
                            <p className="px-6 pt-5 text-[11px] uppercase tracking-[0.2em] text-joya-gray">Tus credenciales</p>
                            {credenciales.length === 0 ? (
                                <p className="px-6 py-6 text-sm text-joya-gray">Todavía no creaste ninguna.</p>
                            ) : (
                                <ul className="divide-y divide-joya-border">
                                    {credenciales.map((c) => (
                                        <li key={c.id} className="flex flex-wrap items-center gap-x-6 gap-y-2 px-6 py-4">
                                            <div className="min-w-[180px] flex-1">
                                                <p className="font-medium text-tinta">
                                                    {c.nombre} <span className="text-xs font-normal text-joya-gray">#{c.id}</span>
                                                </p>
                                                <p className="mt-0.5 text-xs text-joya-gray">{c.permisos.map((p) => PERMISOS[p] ?? p).join(' · ')}</p>
                                            </div>
                                            <div className="text-xs text-joya-gray">
                                                <p>Último uso: {c.ultimoUso ? fecha(c.ultimoUso) : 'nunca'}</p>
                                                <p className={c.vencida ? 'text-red-600' : ''}>
                                                    {c.vencida ? 'Venció' : 'Vence'}: {fecha(c.expira)}
                                                </p>
                                            </div>
                                            <button type="button" onClick={() => revocar(c)} className="text-xs text-joya-gray hover:text-red-600">
                                                Revocar
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </div>

                    <div className="space-y-6 text-sm">
                        <div className="rounded-[18px] border border-joya-border bg-white p-5">
                            <p className="mb-3 text-[11px] uppercase tracking-[0.2em] text-joya-gray">Conectar Antigravity</p>
                            <ol className="list-decimal space-y-2 pl-4 text-joya-gray">
                                <li>Crea una credencial aquí y copia la configuración.</li>
                                <li>
                                    En Antigravity abre el panel del agente → menú <b className="text-tinta">…</b> → <b className="text-tinta">MCP Servers</b> → <b className="text-tinta">Manage MCP Servers</b> →{' '}
                                    <b className="text-tinta">View raw config</b>.
                                </li>
                                <li>
                                    Pega el bloque dentro de <code className="text-tinta">mcpServers</code> (si ya tienes otros servidores, agrega solo <code className="text-tinta">catalogo_joyeria</code>) y guarda.
                                </li>
                                <li>Pulsa Refresh: deben aparecer las herramientas del catálogo.</li>
                            </ol>
                            <p className="mt-3 text-xs text-joya-gray">
                                Dirección del servidor: <code className="break-all text-tinta">{urlMcp}</code>
                            </p>
                        </div>
                        <div className="rounded-[18px] border border-joya-border bg-white p-5">
                            <p className="mb-3 text-[11px] uppercase tracking-[0.2em] text-joya-gray">Subir fotos de Gemini</p>
                            <p className="text-joya-gray">Descarga las imágenes a una carpeta y pídele al agente, por ejemplo:</p>
                            <p className="mt-2 rounded-lg bg-humo p-3 italic text-tinta">
                                "Sube las fotos de C:\Users\…\Descargas\anillo-luna al producto Anillo Luna, variante dorada, y ponles texto alternativo."
                            </p>
                            <p className="mt-2 text-xs text-joya-gray">
                                El agente usa <code>imagenes_preparar_subida</code> y un comando curl: las fotos viajan directo desde tu PC a la tienda y se guardan como WebP liviano.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </AdminLayout>
    );
}
