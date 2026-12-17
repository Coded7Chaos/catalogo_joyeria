import { router } from '@inertiajs/react';
import { useState } from 'react';
import { input } from '@/Components/Admin/Whatsapp';
import { Modal } from './Piezas';

/**
 * Deleting a chat asks twice: first what is lost, then the person types ELIMINAR.
 * The server checks the word too.
 */
export default function EliminarChat({ contacto, alCerrar, filtro, vista, seleccionadoId }) {
    const [paso, setPaso] = useState(1);
    const [palabra, setPalabra] = useState('');
    const [enviando, setEnviando] = useState(false);
    const listo = palabra.trim().toUpperCase() === 'ELIMINAR';

    const cerrar = () => {
        setPaso(1);
        setPalabra('');
        alCerrar();
    };

    const eliminar = (e) => {
        e.preventDefault();
        if (!listo) return;
        setEnviando(true);
        router.delete(`/admin/whatsapp/chats/${contacto.id}`, {
            data: { confirmacion: palabra, q: filtro || undefined, vista: vista !== 'todos' ? vista : undefined, c: seleccionadoId !== contacto.id ? seleccionadoId : undefined },
            onFinish: () => {
                setEnviando(false);
                cerrar();
            },
        });
    };

    const nombre = contacto?.nombre_visible ?? contacto?.nombre;

    return (
        <Modal abierto={Boolean(contacto)} alCerrar={cerrar} titulo={`¿Eliminar el chat con ${nombre}?`}>
            {paso === 1 ? (
                <>
                    <div className="space-y-2 text-sm text-joya-gray">
                        <p>
                            Se borran <strong className="text-tinta">{contacto?.total_mensajes ? `los ${contacto.total_mensajes} mensajes` : 'todos los mensajes'}</strong>, fotos, audios y archivos de este chat. <strong className="text-tinta">No se puede deshacer.</strong>
                        </p>
                        <p>Se conservan el contacto, sus notas, sus pedidos y los comprobantes y capturas que usan esos pedidos.</p>
                        <p>Si solo quieres sacarlo de la lista, mejor archívalo: no se borra nada.</p>
                    </div>
                    <div className="mt-5 flex flex-wrap justify-end gap-2">
                        <button type="button" onClick={cerrar} className="rounded-full border border-joya-border px-4 py-2 text-sm hover:border-vino hover:text-vino">
                            Cancelar
                        </button>
                        <button type="button" onClick={() => setPaso(2)} className="rounded-full bg-red-600 px-5 py-2 text-sm font-medium text-white hover:bg-red-700">
                            Sí, quiero eliminarlo
                        </button>
                    </div>
                </>
            ) : (
                <form onSubmit={eliminar}>
                    <label className="block text-sm text-joya-gray">
                        Para confirmar, escribe <strong className="text-tinta">ELIMINAR</strong>
                        <input autoFocus value={palabra} onChange={(e) => setPalabra(e.target.value)} autoComplete="off" className={`${input} mt-2 uppercase`} placeholder="ELIMINAR" />
                    </label>
                    <div className="mt-5 flex flex-wrap justify-end gap-2">
                        <button type="button" onClick={cerrar} className="rounded-full border border-joya-border px-4 py-2 text-sm hover:border-vino hover:text-vino">
                            Cancelar
                        </button>
                        <button disabled={!listo || enviando} className="rounded-full bg-red-600 px-5 py-2 text-sm font-medium text-white hover:bg-red-700 disabled:opacity-40">
                            {enviando ? 'Eliminando…' : 'Eliminar chat para siempre'}
                        </button>
                    </div>
                </form>
            )}
        </Modal>
    );
}
