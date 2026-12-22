/**
 * Layout of the catalog board: photos of one or two columns, packed so that no
 * spot of the background is left empty.
 *
 * A two-column photo needs its columns to end at the same height, and so does the
 * end of the board. When they don't, the difference is closed, in this order of
 * preference, by: bringing a nearby product forward, trimming a few pixels off the
 * photos of those columns, or filling the spot with one of the store's phrases.
 * Several arrangements are tried and the one with the lowest cost is kept.
 */

/** Shortest phrase tile that still reads well, in px. */
const RELLENO_MINIMO = 56;

/** Photos keep their proportions, except extremely wide or tall ones (height / width). */
const PROPORCION = { min: 0.5, max: 1.8 };

const COSTO = {
    adelantar: 0.4, // per position a tile moves ahead of its turn
    cambiarTamano: 2.5, // showing a tile in one column instead of two, or the other way around
    recorte: 200, // × (fraction of the photo trimmed)²: 5% → 0.5, 15% → 4.5
    relleno: 4, // each phrase added to fill a spot
    rellenoRepetido: 20, // …when every phrase is already on the board
    rellenoAlto: 12, // × (how much taller than 1.6 times its width)²
    frasesJuntas: 3, // a phrase next to another one
    desnivel: 0.6, // leaving a column behind, per column width
};

const ARREGLOS = 40; // arrangements kept at each step
const CANDIDATOS = 5; // upcoming tiles considered for each spot

/** Phrases are plain color, so they take more of the adjustment than photos do. */
const elasticidad = (pieza) => (pieza.item.frase ? 2 : 1);

/** Copy of a list with one element changed (Array.prototype.with is missing on older phones). */
const con = (lista, indice, valor) => lista.map((x, i) => (i === indice ? valor : x));

const suma = (lista, fn) => lista.reduce((total, x) => total + fn(x), 0);

const elasticidadTotal = (piezas) => suma(piezas, (p) => elasticidad(p) * p.alto);

/** Grows (or shrinks) a run of stacked tiles by `delta` px, shared in proportion to their height. */
function ajustar(piezas, delta) {
    const total = elasticidadTotal(piezas);
    let acumulado = 0;
    let movido = 0;
    return piezas.map((p) => {
        acumulado += (delta * elasticidad(p) * p.alto) / total;
        const extra = Math.round(acumulado) - movido;
        const nueva = { ...p, y: p.y + movido, alto: p.alto + extra };
        movido += extra;
        return nueva;
    });
}

const costoAjuste = (piezas, delta) => COSTO.recorte * (delta / elasticidadTotal(piezas)) ** 2 * Math.sqrt(piezas.length);

/**
 * @param items    [{ key, proporcion, proporcionDoble?, doble, frase }] in the desired order
 * @param medidas  { columnas, ancho, gap, frasesLibres } — ancho is the whole board's, in px
 * @returns        [{ item, columna, columnas, y, alto }], where fillers have item.relleno = 0, 1, 2…
 */
export function armarMosaico(items, { columnas, ancho, gap, frasesLibres = 0 }) {
    if (!items.length || !(ancho > 0)) return [];

    const anchoColumna = (ancho - gap * (columnas - 1)) / columnas;
    // With fewer tiles than columns the row simply ends earlier, instead of filling up with phrases.
    const usadas = Math.min(columnas, Math.max(2, items.length));

    const altoDe = (item, doble) => {
        const propia = (doble && item.proporcionDoble) || item.proporcion || 1;
        const proporcion = Math.min(PROPORCION.max, Math.max(PROPORCION.min, propia));
        return Math.round((doble ? anchoColumna * 2 + gap : anchoColumna) * proporcion);
    };

    // `y` is where the next tile of each column starts; `tramo`, its tiles since the last
    // two-column one (those can still be adjusted); `cerradas`, the tiles already settled.
    const inicio = {
        y: Array(usadas).fill(0),
        tramo: Array.from({ length: usadas }, () => []),
        cerradas: [],
        resto: items,
        rellenos: 0,
        costo: 0,
    };

    const todas = (e) => [...e.cerradas, ...e.tramo.flat()];

    const tocaFrase = (e, columna, y, alto) =>
        todas(e).some(
            (p) =>
                p.item.frase &&
                p.columna <= columna + 1 &&
                p.columna + p.columnas >= columna &&
                p.y <= y + alto + gap &&
                p.y + p.alto + gap >= y,
        );

    /** Fills the bottom of a column with a phrase, down to `hasta`. Null if it wouldn't fit. */
    const rellenar = (e, columna, hasta) => {
        const y = e.y[columna];
        const alto = hasta - y - gap;
        if (alto < RELLENO_MINIMO) return null;
        const pieza = { item: { key: `relleno-${e.rellenos}`, frase: true, relleno: e.rellenos }, columna, columnas: 1, y, alto };
        return {
            ...e,
            y: con(e.y, columna, hasta),
            tramo: con(e.tramo, columna, [...e.tramo[columna], pieza]),
            rellenos: e.rellenos + 1,
            costo:
                e.costo +
                (e.rellenos < frasesLibres ? COSTO.relleno : COSTO.rellenoRepetido) +
                (tocaFrase(e, columna, y, alto) ? COSTO.frasesJuntas : 0) +
                COSTO.rellenoAlto * Math.max(0, alto / anchoColumna - 1.6) ** 2,
        };
    };

    /** Trims the photos of a column so that it ends at `hasta`. Null if there is nothing to trim. */
    const estirar = (e, columna, hasta) => {
        const delta = hasta - e.y[columna];
        if (delta === 0) return e;
        const tramo = e.tramo[columna];
        if (!tramo.length || -delta > elasticidadTotal(tramo) / 3) return null;
        return {
            ...e,
            y: con(e.y, columna, hasta),
            tramo: con(e.tramo, columna, ajustar(tramo, delta)),
            costo: e.costo + costoAjuste(tramo, delta),
        };
    };

    const colocarSimple = (e, item) => {
        const columna = e.y.indexOf(Math.min(...e.y));
        const pieza = { item, columna, columnas: 1, y: e.y[columna], alto: altoDe(item, false) };
        const y = con(e.y, columna, pieza.y + pieza.alto + gap);
        return [{ ...e, y, tramo: con(e.tramo, columna, [...e.tramo[columna], pieza]) }];
    };

    const colocarDoble = (e, item) => {
        const opciones = [];
        for (let c = 0; c + 1 < usadas; c++) {
            const [a, b] = [c, c + 1];
            const [corta, larga] = e.y[a] <= e.y[b] ? [a, b] : [b, a];
            const [pesoCorta, pesoLarga] = [corta, larga].map((i) => elasticidadTotal(e.tramo[i]));
            const encuentro =
                pesoCorta + pesoLarga > 0
                    ? Math.round(e.y[corta] + ((e.y[larga] - e.y[corta]) * pesoCorta) / (pesoCorta + pesoLarga))
                    : e.y[larga];

            const recortada = estirar(e, corta, encuentro);
            for (const nivelada of [recortada && estirar(recortada, larga, encuentro), rellenar(e, corta, e.y[larga])]) {
                if (!nivelada || nivelada.y[a] !== nivelada.y[b]) continue;
                const pieza = { item, columna: a, columnas: 2, y: nivelada.y[a], alto: altoDe(item, true) };
                const fin = pieza.y + pieza.alto + gap;
                opciones.push({
                    ...nivelada,
                    y: con(con(nivelada.y, a, fin), b, fin),
                    tramo: con(con(nivelada.tramo, a, []), b, []),
                    cerradas: [...nivelada.cerradas, ...nivelada.tramo[a], ...nivelada.tramo[b], pieza],
                    costo: nivelada.costo + (COSTO.desnivel * (pieza.y - Math.min(...e.y))) / anchoColumna,
                });
            }
        }
        return opciones;
    };

    /** Brings every column to the same end, so the board finishes in a straight line. */
    const terminar = (e) => {
        const finales = [...new Set([...e.y, Math.round(suma(e.y, (y) => y) / usadas)])];
        return finales.flatMap((fin) => {
            let r = e;
            for (let c = 0; c < usadas && r; c++) {
                if (r.y[c] === fin) continue;
                // A two-column photo at the very end is trimmed as a whole.
                const doble = r.cerradas.find((p) => p.columnas === 2 && p.columna === c && p.y + p.alto + gap === r.y[c]);
                if (doble && !r.tramo[c].length && !r.tramo[c + 1].length && r.y[c + 1] === r.y[c]) {
                    const delta = fin - r.y[c];
                    if (Math.abs(delta) <= doble.alto / 3) {
                        r = {
                            ...r,
                            y: con(con(r.y, c, fin), c + 1, fin),
                            cerradas: r.cerradas.map((p) => (p === doble ? { ...p, alto: p.alto + delta } : p)),
                            costo: r.costo + costoAjuste([doble], delta),
                        };
                        continue;
                    }
                }
                const opciones = [estirar(r, c, fin), rellenar(r, c, fin)].filter(Boolean);
                r = opciones.sort((x, z) => x.costo - z.costo)[0] ?? null;
            }
            return r ? [r] : [];
        });
    };

    let arreglos = [inicio];
    for (let paso = 0; paso < items.length; paso++) {
        arreglos = arreglos
            .flatMap((e) =>
                e.resto.slice(0, CANDIDATOS).flatMap((item, k) => {
                    const base = { ...e, resto: e.resto.filter((x) => x !== item), costo: e.costo + COSTO.adelantar * k };
                    const cambiada = { ...base, costo: base.costo + COSTO.cambiarTamano };
                    return [
                        ...colocarSimple(item.doble ? cambiada : base, item),
                        ...colocarDoble(item.doble ? base : cambiada, item),
                    ];
                }),
            )
            .sort((a, b) => a.costo - b.costo)
            .slice(0, ARREGLOS);
    }

    const mejor = arreglos.flatMap(terminar).sort((a, b) => a.costo - b.costo)[0];
    // Reading order (and keyboard focus) follows what is seen on screen.
    return todas(mejor).sort((a, b) => a.y - b.y || a.columna - b.columna);
}
