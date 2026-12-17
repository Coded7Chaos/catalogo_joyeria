/**
 * Voice notes. WhatsApp shows a voice note only for OGG files with OPUS sound.
 * Firefox records OGG; Chrome and Edge record WebM with the same OPUS sound, so the sound is moved
 * into an OGG file here (nothing is re-encoded). Safari records M4A, which goes as a normal audio.
 */

const FORMATOS = ['audio/ogg;codecs=opus', 'audio/webm;codecs=opus', 'audio/mp4;codecs=mp4a.40.2', 'audio/mp4'];

export function puedeGrabar() {
    return typeof window !== 'undefined' && Boolean(navigator.mediaDevices?.getUserMedia && window.MediaRecorder);
}

export function formatoDeGrabacion() {
    return FORMATOS.find((f) => window.MediaRecorder?.isTypeSupported?.(f)) ?? '';
}

/**
 * WhatsApp wants voice notes in mono. Some microphones give stereo even when mono is asked for,
 * so their sound is mixed down to one channel before recording.
 */
export function enMono(stream) {
    const pista = stream.getAudioTracks()[0];
    const Contexto = window.AudioContext || window.webkitAudioContext;
    if (!Contexto || pista?.getSettings?.().channelCount === 1) return { flujo: stream, cerrar() {} };

    const contexto = new Contexto();
    const destino = contexto.createMediaStreamDestination();
    destino.channelCount = 1;
    destino.channelCountMode = 'explicit';
    destino.channelInterpretation = 'speakers';
    contexto.createMediaStreamSource(stream).connect(destino);
    contexto.resume?.();
    return { flujo: destino.stream, cerrar: () => contexto.close() };
}

/** Starts recording the microphone. Returns { terminar(): Promise<File>, cancelar() }. */
export async function grabar() {
    const stream = await navigator.mediaDevices.getUserMedia({ audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true } });
    const mono = enMono(stream);
    const formato = formatoDeGrabacion();
    const grabadora = new MediaRecorder(mono.flujo, formato ? { mimeType: formato, audioBitsPerSecond: 32000 } : undefined);
    const partes = [];
    grabadora.ondataavailable = (e) => e.data.size && partes.push(e.data);
    const detenida = new Promise((resolver) => (grabadora.onstop = resolver));
    grabadora.start(250);

    const soltarMicrofono = () => {
        stream.getTracks().forEach((t) => t.stop());
        mono.cerrar();
    };

    return {
        async terminar() {
            if (grabadora.state !== 'inactive') grabadora.stop();
            await detenida;
            soltarMicrofono();
            const tipo = grabadora.mimeType || formato;
            const blob = new Blob(partes, { type: tipo });
            if (tipo.includes('ogg')) return new File([blob], 'nota-de-voz.ogg', { type: 'audio/ogg' });
            if (tipo.includes('webm')) return new File([await webmAOgg(blob)], 'nota-de-voz.ogg', { type: 'audio/ogg' });
            return new File([blob], 'nota-de-voz.m4a', { type: 'audio/mp4' });
        },
        cancelar() {
            if (grabadora.state !== 'inactive') grabadora.stop();
            soltarMicrofono();
        },
    };
}

// ── WebM (Matroska) → OGG, without re-encoding ─────────────────────────────

const SEGMENTO = 0x18538067;
const CLUSTER = 0x1f43b675;
const PISTAS = 0x1654ae6b;
const PISTA = 0xae;
const GRUPO_DE_BLOQUE = 0xa0;
const DATOS_DEL_CODEC = 0x63a2;
const BLOQUE_SIMPLE = 0xa3;
const BLOQUE = 0xa1;
const CONTENEDORES = new Set([SEGMENTO, CLUSTER, PISTAS, PISTA, GRUPO_DE_BLOQUE]);

/** EBML variable-size number. Element ids keep their first bit; sizes don't. */
function leerNumero(datos, posicion, esTamano) {
    const primero = datos[posicion];
    let largo = 1;
    let marca = 0x80;
    while (largo <= 8 && !(primero & marca)) {
        largo++;
        marca >>= 1;
    }
    if (largo > 8) throw new Error('WebM dañado');

    let valor = esTamano ? primero & (marca - 1) : primero;
    let desconocido = esTamano && valor === marca - 1;
    for (let i = 1; i < largo; i++) {
        const byte = datos[posicion + i];
        valor = valor * 256 + byte;
        desconocido = desconocido && byte === 0xff;
    }
    return { valor, largo, desconocido };
}

/** The OPUS packets and the OPUS header stored in the WebM recording. */
export function leerWebm(datos) {
    const paquetes = [];
    let cabeceraOpus = null;
    let p = 0;

    while (p < datos.length - 1) {
        const id = leerNumero(datos, p, false);
        p += id.largo;
        const tamano = leerNumero(datos, p, true);
        p += tamano.largo;

        // Containers (with known or unknown size): read what's inside.
        if (CONTENEDORES.has(id.valor)) continue;

        const fin = tamano.desconocido ? datos.length : Math.min(datos.length, p + tamano.valor);
        if (id.valor === DATOS_DEL_CODEC) {
            cabeceraOpus = datos.slice(p, fin);
        } else if (id.valor === BLOQUE_SIMPLE || id.valor === BLOQUE) {
            const pista = leerNumero(datos, p, true);
            const banderas = datos[p + pista.largo + 2];
            if (banderas & 0x06) throw new Error('WebM con lacing: no se puede convertir');
            const inicio = p + pista.largo + 3;
            if (fin > inicio) paquetes.push(datos.slice(inicio, fin));
        }
        p = fin;
    }

    if (paquetes.length === 0) throw new Error('La grabación está vacía');
    return { paquetes, cabeceraOpus };
}

/** Samples (at 48 kHz) in one OPUS packet, from its first byte (RFC 6716). */
export function muestrasOpus(paquete) {
    const toc = paquete[0];
    const config = toc >> 3;
    let ms;
    if (config < 12) ms = [10, 20, 40, 60][config % 4];
    else if (config < 16) ms = [10, 20][config % 2];
    else ms = [2.5, 5, 10, 20][config % 4];
    const codigo = toc & 3;
    const cuadros = codigo === 0 ? 1 : codigo === 3 ? paquete[1] & 0x3f : 2;
    return Math.round(ms * 48 * cuadros);
}

const TABLA_CRC = (() => {
    const tabla = new Uint32Array(256);
    for (let i = 0; i < 256; i++) {
        let r = i << 24;
        for (let j = 0; j < 8; j++) r = r & 0x80000000 ? (r << 1) ^ 0x04c11db7 : r << 1;
        tabla[i] = r >>> 0;
    }
    return tabla;
})();

function crc(bytes) {
    let c = 0;
    for (let i = 0; i < bytes.length; i++) c = ((c << 8) ^ TABLA_CRC[((c >>> 24) ^ bytes[i]) & 0xff]) >>> 0;
    return c;
}

function paginaOgg(paquetes, granulo, serie, secuencia, banderas) {
    const lacing = [];
    for (const paquete of paquetes) {
        let n = paquete.length;
        while (n >= 255) {
            lacing.push(255);
            n -= 255;
        }
        lacing.push(n);
    }
    const cuerpo = paquetes.reduce((total, paquete) => total + paquete.length, 0);
    const pagina = new Uint8Array(27 + lacing.length + cuerpo);
    const vista = new DataView(pagina.buffer);
    pagina.set([0x4f, 0x67, 0x67, 0x53], 0); // "OggS"
    vista.setUint8(4, 0);
    vista.setUint8(5, banderas);
    vista.setBigUint64(6, BigInt(granulo), true);
    vista.setUint32(14, serie, true);
    vista.setUint32(18, secuencia, true);
    vista.setUint8(26, lacing.length);
    pagina.set(lacing, 27);
    let o = 27 + lacing.length;
    for (const paquete of paquetes) {
        pagina.set(paquete, o);
        o += paquete.length;
    }
    vista.setUint32(22, crc(pagina), true);
    return pagina;
}

function texto(t) {
    return new TextEncoder().encode(t);
}

function cabeceraPorDefecto() {
    const cabecera = new Uint8Array(19);
    cabecera.set(texto('OpusHead'), 0);
    const vista = new DataView(cabecera.buffer);
    vista.setUint8(8, 1); // version
    vista.setUint8(9, 1); // mono
    vista.setUint16(10, 312, true); // pre-skip
    vista.setUint32(12, 48000, true);
    return cabecera;
}

/** OGG file (RFC 7845) with the given OPUS packets. */
export function escribirOgg(paquetes, cabeceraOpus) {
    const serie = (Math.random() * 0xffffffff) >>> 0;
    const cabecera = cabeceraOpus && new TextDecoder().decode(cabeceraOpus.slice(0, 8)) === 'OpusHead' ? cabeceraOpus : cabeceraPorDefecto();
    const vendedor = texto('catalogo-joyeria');
    const etiquetas = new Uint8Array(8 + 4 + vendedor.length + 4);
    etiquetas.set(texto('OpusTags'), 0);
    new DataView(etiquetas.buffer).setUint32(8, vendedor.length, true);
    etiquetas.set(vendedor, 12);

    const paginas = [paginaOgg([cabecera], 0, serie, 0, 0x02), paginaOgg([etiquetas], 0, serie, 1, 0)];
    let granulo = 0;
    let secuencia = 2;
    for (let i = 0; i < paquetes.length; ) {
        const pagina = [];
        let segmentos = 0;
        // About one second per page, never more than 255 segments.
        while (i < paquetes.length && pagina.length < 50) {
            const necesita = Math.floor(paquetes[i].length / 255) + 1;
            if (segmentos + necesita > 255) break;
            segmentos += necesita;
            granulo += muestrasOpus(paquetes[i]);
            pagina.push(paquetes[i++]);
        }
        paginas.push(paginaOgg(pagina, granulo, serie, secuencia++, i >= paquetes.length ? 0x04 : 0));
    }

    return new Blob(paginas, { type: 'audio/ogg' });
}

export async function webmAOgg(blob) {
    const { paquetes, cabeceraOpus } = leerWebm(new Uint8Array(await blob.arrayBuffer()));
    return escribirOgg(paquetes, cabeceraOpus);
}
