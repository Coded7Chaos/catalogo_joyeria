/**
 * What the team was writing in each chat, so it is still there after going to another page and back.
 * The text and the message being answered stay in this browser (they survive a reload too);
 * attached files only while the panel is open, because a browser cannot keep files for later.
 */
const CLAVE = 'wa-borrador:';
const DURACION = 14 * 24 * 3600 * 1000; // a draft forgotten for two weeks is thrown away
const adjuntosEnMemoria = new Map();

function guardado(id) {
    try {
        const datos = JSON.parse(localStorage.getItem(CLAVE + id) ?? 'null');
        if (datos && Date.now() - (datos.at ?? 0) < DURACION) return datos;
        localStorage.removeItem(CLAVE + id);
    } catch {
        // Storage blocked or broken: no draft.
    }
    return null;
}

function guardar(id, cambios) {
    try {
        const datos = { ...guardado(id), ...cambios, at: Date.now() };
        if (!datos.texto && !datos.respondiendo) localStorage.removeItem(CLAVE + id);
        else localStorage.setItem(CLAVE + id, JSON.stringify(datos));
    } catch {
        // Storage full or blocked: the draft only lives while the page is open.
    }
}

export const borradores = {
    texto: (id) => guardado(id)?.texto ?? '',
    guardarTexto: (id, texto) => guardar(id, { texto }),
    respondiendo: (id) => guardado(id)?.respondiendo ?? null,
    guardarRespondiendo: (id, mensaje) => guardar(id, { respondiendo: mensaje }),
    adjuntos: (id) => adjuntosEnMemoria.get(id) ?? [],
    guardarAdjuntos: (id, lista) => {
        if (lista.length) adjuntosEnMemoria.set(id, lista);
        else adjuntosEnMemoria.delete(id);
    },
};
