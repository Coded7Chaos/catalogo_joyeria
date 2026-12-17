import { useEffect, useState } from 'react';

const MB = 1024 * 1024;
const DIA = 24 * 3600 * 1000;

/** Touch screens (phones, tablets): Enter makes a new line and the native camera opens. */
export function esTactil() {
    return typeof window !== 'undefined' && window.matchMedia?.('(hover: none) and (pointer: coarse)').matches;
}

/** Whether a CSS media query matches, updated when the window changes. */
export function useMedia(consulta) {
    const [coincide, setCoincide] = useState(() => typeof window !== 'undefined' && window.matchMedia(consulta).matches);
    useEffect(() => {
        const lista = window.matchMedia(consulta);
        const cambio = () => setCoincide(lista.matches);
        lista.addEventListener('change', cambio);
        cambio();
        return () => lista.removeEventListener('change', cambio);
    }, [consulta]);
    return coincide;
}

function inicioDelDia(d) {
    return new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
}

export function hora(iso) {
    if (!iso) return '';
    return new Date(iso).toLocaleTimeString('es-BO', { hour: '2-digit', minute: '2-digit' });
}

/** Like the chat list in WhatsApp: the time today, "Ayer", the weekday this week, then the date. */
export function fechaCorta(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    const dias = Math.round((inicioDelDia(new Date()) - inicioDelDia(d)) / DIA);
    if (dias <= 0) return hora(iso);
    if (dias === 1) return 'Ayer';
    if (dias < 7) return d.toLocaleDateString('es-BO', { weekday: 'long' });
    return d.toLocaleDateString('es-BO', { day: '2-digit', month: '2-digit', year: '2-digit' });
}

/** The label between days inside a chat. */
export function dia(iso) {
    const d = new Date(iso);
    const dias = Math.round((inicioDelDia(new Date()) - inicioDelDia(d)) / DIA);
    if (dias <= 0) return 'Hoy';
    if (dias === 1) return 'Ayer';
    if (dias < 7) return d.toLocaleDateString('es-BO', { weekday: 'long' });
    return d.toLocaleDateString('es-BO', { day: 'numeric', month: 'long', year: 'numeric' });
}

export function mismoDia(a, b) {
    return a && b && new Date(a).toDateString() === new Date(b).toDateString();
}

export function tamano(bytes) {
    if (!bytes && bytes !== 0) return '';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < MB) return `${Math.round(bytes / 1024)} KB`;
    return `${(bytes / MB).toFixed(1).replace('.', ',')} MB`;
}

export function duracion(segundos) {
    const s = Math.max(0, Math.floor(segundos));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

/** Initials for the round avatar. */
export function iniciales(nombre) {
    const limpio = (nombre || '').replace(/^\+/, '').trim();
    if (/^\d+$/.test(limpio)) return limpio.slice(-2);
    const partes = limpio.split(/\s+/).filter(Boolean);
    return ((partes[0]?.[0] ?? '') + (partes[1]?.[0] ?? '')).toUpperCase() || '?';
}

const COLORES = ['bg-rose-100 text-rose-800', 'bg-amber-100 text-amber-800', 'bg-emerald-100 text-emerald-800', 'bg-sky-100 text-sky-800', 'bg-violet-100 text-violet-800', 'bg-fuchsia-100 text-fuchsia-800', 'bg-teal-100 text-teal-800'];
export function colorAvatar(id) {
    return COLORES[Math.abs(Number(id) || 0) % COLORES.length];
}

// What WhatsApp accepts. The server checks the same, this only warns before uploading.
const TIPOS = {
    'image/jpeg': ['imagen', 5],
    'image/png': ['imagen', 5],
    'image/webp': ['imagen', 5],
    'video/mp4': ['video', 16],
    'video/3gpp': ['video', 16],
    'audio/aac': ['audio', 16],
    'audio/amr': ['audio', 16],
    'audio/mpeg': ['audio', 16],
    'audio/mp4': ['audio', 16],
    'audio/x-m4a': ['audio', 16],
    'audio/ogg': ['audio', 16],
    'application/pdf': ['documento', 100],
    'text/plain': ['documento', 100],
    'application/msword': ['documento', 100],
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document': ['documento', 100],
    'application/vnd.ms-excel': ['documento', 100],
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': ['documento', 100],
    'application/vnd.ms-powerpoint': ['documento', 100],
    'application/vnd.openxmlformats-officedocument.presentationml.presentation': ['documento', 100],
};
const POR_EXTENSION = {
    pdf: 'application/pdf', txt: 'text/plain', doc: 'application/msword', xls: 'application/vnd.ms-excel', ppt: 'application/vnd.ms-powerpoint',
    docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    mp3: 'audio/mpeg', m4a: 'audio/mp4', aac: 'audio/aac', ogg: 'audio/ogg', opus: 'audio/ogg', amr: 'audio/amr', mp4: 'video/mp4', '3gp': 'video/3gpp',
};

export const ACEPTA_DOCUMENTOS = '.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt';
export const ACEPTA_AUDIOS = '.mp3,.m4a,.aac,.ogg,.opus,.amr,audio/mpeg,audio/mp4,audio/aac,audio/ogg';

export function mimeDe(archivo) {
    const tipo = (archivo.type || '').split(';')[0].toLowerCase();
    if (TIPOS[tipo]) return tipo;
    const extension = archivo.name?.split('.').pop()?.toLowerCase();
    return POR_EXTENSION[extension] ?? tipo;
}

/** { tipo } or { error } for a file before sending it. */
export function revisarArchivo(archivo) {
    const mime = mimeDe(archivo);
    const regla = TIPOS[mime];
    if (!regla) {
        if (mime.startsWith('video/')) return { error: 'WhatsApp solo acepta videos MP4. Grábalo o expórtalo en MP4.' };
        if (mime.startsWith('image/')) return { error: 'Este formato de foto no se puede enviar. Usa JPG o PNG.' };
        if (mime.startsWith('audio/')) return { error: 'WhatsApp solo acepta audios MP3, M4A, AAC, AMR u OGG.' };
        return { error: 'WhatsApp no deja enviar este tipo de archivo. Usa PDF, Word, Excel, PowerPoint o texto.' };
    }
    const [tipo, limite] = regla;
    if (archivo.size > limite * MB) return { error: `Pesa ${tamano(archivo.size)}: WhatsApp acepta hasta ${limite} MB.` };
    return { tipo };
}

/**
 * Photos WhatsApp doesn't take as they are (HEIC, GIF, more than 5 MB...) become a JPG
 * of at most 3000 px. If the browser can't read the photo, the original stays.
 */
export async function prepararImagen(archivo) {
    const mime = mimeDe(archivo);
    if (!mime.startsWith('image/')) return archivo;
    if (['image/jpeg', 'image/png', 'image/webp'].includes(mime) && archivo.size <= 5 * MB) return archivo;

    try {
        const imagen = await createImageBitmap(archivo);
        const escala = Math.min(1, 3000 / Math.max(imagen.width, imagen.height));
        const lienzo = document.createElement('canvas');
        lienzo.width = Math.round(imagen.width * escala);
        lienzo.height = Math.round(imagen.height * escala);
        const ctx = lienzo.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, lienzo.width, lienzo.height);
        ctx.drawImage(imagen, 0, 0, lienzo.width, lienzo.height);
        let calidad = 0.88;
        let blob = await new Promise((r) => lienzo.toBlob(r, 'image/jpeg', calidad));
        while (blob && blob.size > 5 * MB && calidad > 0.4) {
            calidad -= 0.15;
            blob = await new Promise((r) => lienzo.toBlob(r, 'image/jpeg', calidad));
        }
        if (!blob) return archivo;
        const nombre = (archivo.name || 'foto').replace(/\.[^.]+$/, '') + '.jpg';
        return new File([blob], nombre, { type: 'image/jpeg', lastModified: Date.now() });
    } catch {
        return archivo;
    }
}

/** Splits a text into plain parts and links, so links can be clicked. */
export function partesConEnlaces(texto) {
    const partes = [];
    const patron = /(https?:\/\/[^\s<]+[^\s<.,;:!?)\]'"])/gi;
    let ultimo = 0;
    for (const m of texto.matchAll(patron)) {
        if (m.index > ultimo) partes.push({ texto: texto.slice(ultimo, m.index) });
        partes.push({ texto: m[0], enlace: m[0] });
        ultimo = m.index + m[0].length;
    }
    if (ultimo < texto.length) partes.push({ texto: texto.slice(ultimo) });
    return partes;
}

/** Latitude and longitude from "-16.5, -68.1" or a Google Maps link. */
export function leerCoordenadas(texto) {
    const t = decodeURIComponent(texto || '');
    const m = t.match(/@(-?\d+\.\d+),\s*(-?\d+\.\d+)/) || t.match(/[?&](?:q|query|ll)=(-?\d+\.?\d*),\s*(-?\d+\.?\d*)/) || t.match(/(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/);
    if (!m) return null;
    const latitud = Number(m[1]);
    const longitud = Number(m[2]);
    if (Math.abs(latitud) > 90 || Math.abs(longitud) > 180) return null;
    return { latitud, longitud };
}

export function enlaceMapa(latitud, longitud) {
    return `https://www.google.com/maps/search/?api=1&query=${latitud},${longitud}`;
}

export function mapaIncrustado(latitud, longitud) {
    const d = 0.004;
    return `https://www.openstreetmap.org/export/embed.html?bbox=${longitud - d},${latitud - d},${longitud + d},${latitud + d}&layer=mapnik&marker=${latitud},${longitud}`;
}
