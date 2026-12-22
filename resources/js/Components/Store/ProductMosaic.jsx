import { useCallback, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { armarMosaico } from '@/lib/mosaico';

/** Board of photos (one or two columns wide) and phrases, fitted together without gaps. */
export default function ProductMosaic({ items, frasesLibres = 0, children }) {
    const ref = useRef(null);
    const [medidas, setMedidas] = useState(null);
    // Shape of the photos the server couldn't measure (external links), known once they load.
    const [cargadas, setCargadas] = useState({});

    useLayoutEffect(() => {
        const grid = ref.current;
        const medir = () => {
            const estilo = getComputedStyle(grid);
            // Not gridTemplateColumns: when a phone is turned upright it still counts the tiles of the
            // third column, placed for the previous width.
            const columnas = parseInt(estilo.getPropertyValue('--columnas'), 10) || 2;
            const gap = parseFloat(estilo.columnGap) || 0;
            const ancho = grid.clientWidth;
            setMedidas((m) => (m && m.columnas === columnas && m.gap === gap && m.ancho === ancho ? m : { columnas, gap, ancho }));
        };
        medir();
        const observer = new ResizeObserver(medir);
        observer.observe(grid);
        return () => observer.disconnect();
    }, []);

    const piezas = useMemo(() => {
        if (!medidas) return [];
        const conocidas = items.map((it) => (it.proporcion ? it : { ...it, proporcion: cargadas[it.key] }));
        return armarMosaico(conocidas, { ...medidas, frasesLibres });
    }, [items, medidas, cargadas, frasesLibres]);

    const alCargar = useCallback((item, { target }) => {
        if (item.proporcion || !target.naturalWidth) return;
        setCargadas((c) => ({ ...c, [item.key]: target.naturalHeight / target.naturalWidth }));
    }, []);

    return (
        <div ref={ref} className="product-mosaic mt-8">
            {piezas.map(({ item, columna, columnas, y, alto }) => (
                <div
                    key={item.key}
                    className="min-w-0"
                    style={{ gridColumn: `${columna + 1} / span ${columnas}`, gridRow: `${y + 1} / span ${alto}` }}
                    onLoad={(e) => alCargar(item, e)}
                >
                    {children(item)}
                </div>
            ))}
        </div>
    );
}
