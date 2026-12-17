import { useState } from 'react';
import { input } from '@/Components/Admin/Whatsapp';
import { Icono, Modal } from './Piezas';
import { leerCoordenadas, mapaIncrustado } from './utilidades';

/** Sends a location: the current one, or pasted coordinates / a Google Maps link. */
export default function Ubicacion({ abierta, alCerrar, alEnviar }) {
    const [lugar, setLugar] = useState('');
    const [nombre, setNombre] = useState('');
    const [direccion, setDireccion] = useState('');
    const [buscando, setBuscando] = useState(false);
    const [error, setError] = useState('');
    const coordenadas = leerCoordenadas(lugar);

    const miUbicacion = () => {
        if (!navigator.geolocation) return setError('Este navegador no puede leer la ubicación.');
        setBuscando(true);
        setError('');
        navigator.geolocation.getCurrentPosition(
            (p) => {
                setLugar(`${p.coords.latitude.toFixed(6)}, ${p.coords.longitude.toFixed(6)}`);
                setBuscando(false);
            },
            () => {
                setError('No se pudo leer tu ubicación. Revisa que el navegador tenga permiso.');
                setBuscando(false);
            },
            { enableHighAccuracy: true, timeout: 15000 },
        );
    };

    const cerrar = () => {
        setLugar('');
        setNombre('');
        setDireccion('');
        setError('');
        alCerrar();
    };

    const enviar = (e) => {
        e.preventDefault();
        if (!coordenadas) return setError('Escribe las coordenadas o pega un enlace de Google Maps.');
        alEnviar({ ...coordenadas, nombre: nombre.trim() || undefined, direccion: direccion.trim() || undefined });
        cerrar();
    };

    return (
        <Modal abierto={abierta} alCerrar={cerrar} titulo="Enviar una ubicación">
            <form onSubmit={enviar} className="space-y-3">
                <button type="button" onClick={miUbicacion} disabled={buscando} className="flex w-full items-center justify-center gap-2 rounded-full border border-joya-border px-4 py-2.5 text-sm hover:border-vino hover:text-vino disabled:opacity-50">
                    <Icono nombre="ubicacion" className="h-4 w-4" />
                    {buscando ? 'Buscando…' : 'Usar mi ubicación actual'}
                </button>
                <label className="block text-xs text-joya-gray">
                    O pega un enlace de Google Maps o las coordenadas
                    <input value={lugar} onChange={(e) => setLugar(e.target.value)} placeholder="-16.4955, -68.1336" className={`${input} mt-1`} />
                </label>
                {coordenadas && <iframe title="Vista previa" src={mapaIncrustado(coordenadas.latitud, coordenadas.longitud)} className="h-44 w-full rounded-lg border-0" />}
                <label className="block text-xs text-joya-gray">
                    Nombre del lugar (opcional)
                    <input value={nombre} onChange={(e) => setNombre(e.target.value)} placeholder="Teleférico Morado, estación Obelisco" className={`${input} mt-1`} maxLength={200} />
                </label>
                <label className="block text-xs text-joya-gray">
                    Indicaciones (opcional)
                    <input value={direccion} onChange={(e) => setDireccion(e.target.value)} placeholder="En la farmacia frente a la puerta principal" className={`${input} mt-1`} maxLength={300} />
                </label>
                {error && <p className="text-sm text-red-600">{error}</p>}
                <div className="flex justify-end gap-2 pt-1">
                    <button type="button" onClick={cerrar} className="rounded-full px-4 py-2 text-sm text-joya-gray hover:text-vino">
                        Cancelar
                    </button>
                    <button disabled={!coordenadas} className="rounded-full bg-vino px-5 py-2 text-sm font-medium text-white hover:bg-vino-deep disabled:opacity-40">
                        Enviar ubicación
                    </button>
                </div>
            </form>
        </Modal>
    );
}
