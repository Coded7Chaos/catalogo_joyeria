import { useEffect, useRef, useState } from 'react';
import { Icono, Modal } from './Piezas';

/** Takes a photo with the computer's camera. On phones the native camera opens instead (see Compositor). */
export default function Camara({ abierta, alCerrar, alTomar }) {
    const video = useRef(null);
    const flujo = useRef(null);
    const [camaras, setCamaras] = useState([]);
    const [indice, setIndice] = useState(0);
    const [foto, setFoto] = useState(null);
    const [error, setError] = useState('');

    const apagar = () => {
        flujo.current?.getTracks().forEach((t) => t.stop());
        flujo.current = null;
    };

    useEffect(() => {
        if (!abierta || foto) return undefined;
        let cancelado = false;
        setError('');
        (async () => {
            try {
                apagar();
                const id = camaras[indice]?.deviceId;
                const stream = await navigator.mediaDevices.getUserMedia({ video: id ? { deviceId: { exact: id } } : { facingMode: 'environment', width: { ideal: 1920 } }, audio: false });
                if (cancelado) return stream.getTracks().forEach((t) => t.stop());
                flujo.current = stream;
                if (video.current) video.current.srcObject = stream;
                if (camaras.length === 0) {
                    const dispositivos = await navigator.mediaDevices.enumerateDevices();
                    setCamaras(dispositivos.filter((d) => d.kind === 'videoinput'));
                }
            } catch (e) {
                setError(e?.name === 'NotAllowedError' ? 'El navegador no tiene permiso para usar la cámara. Permítelo en el candado de la barra de direcciones.' : 'No se encontró una cámara en esta computadora.');
            }
        })();
        return () => {
            cancelado = true;
            apagar();
        };
    }, [abierta, indice, foto]);

    const cerrar = () => {
        apagar();
        if (foto) URL.revokeObjectURL(foto.url);
        setFoto(null);
        alCerrar();
    };

    const tomar = () => {
        const v = video.current;
        if (!v?.videoWidth) return;
        const lienzo = document.createElement('canvas');
        lienzo.width = v.videoWidth;
        lienzo.height = v.videoHeight;
        lienzo.getContext('2d').drawImage(v, 0, 0);
        lienzo.toBlob(
            (blob) => {
                const archivo = new File([blob], `foto-${Date.now()}.jpg`, { type: 'image/jpeg' });
                setFoto({ archivo, url: URL.createObjectURL(blob) });
                apagar();
            },
            'image/jpeg',
            0.9,
        );
    };

    const usar = () => {
        alTomar(foto.archivo);
        URL.revokeObjectURL(foto.url);
        setFoto(null);
        alCerrar();
    };

    return (
        <Modal abierto={abierta} alCerrar={cerrar} titulo="Tomar una foto" ancho="max-w-2xl">
            <div className="relative overflow-hidden rounded-xl bg-black">
                {foto ? (
                    <img src={foto.url} alt="Foto tomada" className="max-h-[60dvh] w-full object-contain" />
                ) : (
                    <video ref={video} autoPlay playsInline muted className="max-h-[60dvh] w-full object-contain" />
                )}
                {error && <div className="absolute inset-0 grid place-items-center p-6 text-center text-sm text-white">{error}</div>}
            </div>
            <div className="mt-4 flex flex-wrap items-center justify-between gap-2">
                <button type="button" onClick={cerrar} className="rounded-full px-4 py-2 text-sm text-joya-gray hover:text-vino">
                    Cancelar
                </button>
                <div className="flex gap-2">
                    {foto ? (
                        <>
                            <button type="button" onClick={() => setFoto(null)} className="rounded-full border border-joya-border px-4 py-2 text-sm hover:border-vino hover:text-vino">
                                Repetir
                            </button>
                            <button type="button" onClick={usar} className="rounded-full bg-vino px-5 py-2 text-sm font-medium text-white hover:bg-vino-deep">
                                Usar foto
                            </button>
                        </>
                    ) : (
                        <>
                            {camaras.length > 1 && (
                                <button type="button" onClick={() => setIndice((i) => (i + 1) % camaras.length)} className="flex items-center gap-1.5 rounded-full border border-joya-border px-4 py-2 text-sm hover:border-vino hover:text-vino">
                                    <Icono nombre="rotar" className="h-4 w-4" /> Cambiar cámara
                                </button>
                            )}
                            <button type="button" onClick={tomar} disabled={Boolean(error)} className="flex items-center gap-2 rounded-full bg-vino px-5 py-2 text-sm font-medium text-white hover:bg-vino-deep disabled:opacity-40">
                                <Icono nombre="camara" className="h-4 w-4" /> Tomar foto
                            </button>
                        </>
                    )}
                </div>
            </div>
        </Modal>
    );
}
