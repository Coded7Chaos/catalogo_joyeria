import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { EditorialTile, ProductTile } from './BoardTile';
import ProductMosaic from './ProductMosaic';
import Pagination from './Pagination';
import { CloseIcon, FilterIcon, SearchIcon } from './Icons';
import { aplanarCategorias, categoriaUrl, editorialTiles, frasesRelleno } from '@/lib/catalogo';

const toggle = (arr, id) => (arr.includes(id) ? arr.filter((x) => x !== id) : [...arr, id]);

const scrollToCatalog = () => document.getElementById('catalogo')?.scrollIntoView({ behavior: 'smooth' });

const sectionLabel = 'mb-3 block text-[11px] uppercase tracking-[0.2em] text-tinta/55';

const chip = (isActive) =>
    `shrink-0 rounded-full px-4 py-2 text-sm transition-colors ${
        isActive ? 'bg-vino text-white' : 'bg-white text-tinta hover:bg-rosa-deep'
    }`;

/**
 * Pinterest-style board from the Figma Make design with the store's filters.
 * Categories are real links (/categoria/…) so Google can follow them; the rest
 * of the filters (search, attribute values, price, tags) are sent to `baseUrl`
 * as query params.
 */
export default function CatalogoTablero({
    baseUrl,
    productos,
    atributos = [],
    tags = [],
    rangoPrecio,
    filtros,
    categoria = null,
    title,
    showEditorial = true,
}) {
    const { categoriasMenu = [] } = usePage().props;

    const [search, setSearch] = useState(filtros.search || '');
    const [selectedValores, setSelectedValores] = useState((filtros.valores || []).map(String));
    const [selectedTags, setSelectedTags] = useState((filtros.tags || []).map(String));
    const [precioMin, setPrecioMin] = useState(filtros.precio_min || '');
    const [precioMax, setPrecioMax] = useState(filtros.precio_max || '');
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [active, setActive] = useState(null);
    const [saved, setSaved] = useState(() => new Set());
    const [canHover, setCanHover] = useState(true);
    const debounceRef = useRef(null);

    useEffect(() => {
        const mq = window.matchMedia('(hover: hover) and (pointer: fine)');
        const sync = () => setCanHover(mq.matches);
        sync();
        mq.addEventListener('change', sync);
        return () => mq.removeEventListener('change', sync);
    }, []);

    useEffect(() => {
        if (!filtersOpen) return;
        const onKey = (e) => e.key === 'Escape' && setFiltersOpen(false);
        document.addEventListener('keydown', onKey);
        document.body.style.overflow = 'hidden';
        return () => {
            document.removeEventListener('keydown', onKey);
            document.body.style.overflow = '';
        };
    }, [filtersOpen]);

    useEffect(() => () => clearTimeout(debounceRef.current), []);

    const buildFilters = useCallback(
        (overrides = {}) => {
            const f = {
                search: overrides.search !== undefined ? overrides.search : search,
                valores: overrides.valores !== undefined ? overrides.valores : selectedValores,
                tags: overrides.tags !== undefined ? overrides.tags : selectedTags,
                precio_min: overrides.precio_min !== undefined ? overrides.precio_min : precioMin,
                precio_max: overrides.precio_max !== undefined ? overrides.precio_max : precioMax,
            };
            const params = {};
            if (f.search) params.search = f.search;
            if (f.valores?.length) params.valores = f.valores;
            if (f.tags?.length) params.tags = f.tags;
            if (f.precio_min) params.precio_min = f.precio_min;
            if (f.precio_max) params.precio_max = f.precio_max;
            return params;
        },
        [search, selectedValores, selectedTags, precioMin, precioMax],
    );

    const applyFilters = useCallback(
        (overrides = {}) => {
            setActive(null);
            router.get(baseUrl, buildFilters(overrides), { preserveState: true, preserveScroll: true, replace: true });
        },
        [baseUrl, buildFilters],
    );

    const debounced = (overrides) => {
        clearTimeout(debounceRef.current);
        debounceRef.current = setTimeout(() => applyFilters(overrides), 400);
    };

    const handleSearchChange = (value) => {
        setSearch(value);
        debounced({ search: value });
    };

    const handleValorToggle = (id) => {
        const n = toggle(selectedValores, id.toString());
        setSelectedValores(n);
        applyFilters({ valores: n });
    };
    const handleTagToggle = (id) => {
        const n = toggle(selectedTags, id.toString());
        setSelectedTags(n);
        applyFilters({ tags: n });
    };

    const handlePrecioChange = (type, value) => {
        if (type === 'min') setPrecioMin(value);
        else setPrecioMax(value);
        debounced(type === 'min' ? { precio_min: value } : { precio_max: value });
    };

    const clearFilters = () => {
        setSearch('');
        setSelectedValores([]);
        setSelectedTags([]);
        setPrecioMin('');
        setPrecioMax('');
        setActive(null);
        router.get(baseUrl, {}, { preserveState: true, preserveScroll: true, replace: true });
    };

    const toggleSave = useCallback((id) => {
        setSaved((prev) => {
            const next = new Set(prev);
            if (next.has(id)) next.delete(id);
            else next.add(id);
            return next;
        });
    }, []);

    const hasActiveFilters = search || selectedValores.length || selectedTags.length || precioMin || precioMax;

    const valoresPorId = useMemo(
        () => Object.fromEntries(atributos.flatMap((a) => a.valores.map((v) => [String(v.id), { ...v, atributo: a.nombre }]))),
        [atributos],
    );

    const activeChips = [];
    if (search) activeChips.push({ label: `“${search}”`, onRemove: () => handleSearchChange('') });
    selectedValores.forEach((id) => {
        const v = valoresPorId[id];
        activeChips.push({ label: v ? `${v.atributo}: ${v.valor}` : 'Filtro', onRemove: () => handleValorToggle(id) });
    });
    selectedTags.forEach((id) => {
        const t = tags.find((t) => t.id.toString() === id);
        activeChips.push({ label: t?.descripcion || 'Etiqueta', onRemove: () => handleTagToggle(id) });
    });
    if (precioMin || precioMax) {
        activeChips.push({
            label: `Bs. ${precioMin || rangoPrecio?.min || 0} – ${precioMax || rangoPrecio?.max || '…'}`,
            onRemove: () => {
                setPrecioMin('');
                setPrecioMax('');
                applyFilters({ precio_min: '', precio_max: '' });
            },
        });
    }

    const todas = useMemo(() => aplanarCategorias(categoriasMenu), [categoriasMenu]);
    const nombreCategoria = useMemo(() => Object.fromEntries(todas.map((c) => [c.id, c.categoria])), [todas]);
    const porId = useMemo(() => Object.fromEntries(todas.map((c) => [c.id, c])), [todas]);

    // One row of tabs per level of the current category: roots, then its subcategories, and so on.
    const ruta = categoria?.ruta ?? [];
    const filasSub = ruta
        .map((nivel, i) => ({ padre: porId[nivel.id], activa: ruta[i + 1] }))
        .filter(({ padre }) => padre?.hijas?.length);

    const items = useMemo(() => {
        const promotion = productos.data.find((p) => p.tags?.some((tag) => tag.descripcion.toUpperCase() === 'DESCUENTO'));
        const list = productos.data.map((p, i) => ({
            key: `p${p.id}`, producto: p, proporcion: p.foto_proporcion,
            doble: productos.data.length >= 4 && (i % 8 === 0 || (promotion ? p.id === promotion.id : i % 8 === 3)),
        }));
        if (showEditorial && !hasActiveFilters && productos.current_page === 1 && list.length >= 4) {
            for (const { at, ...tile } of editorialTiles.slice(0, list.length >= 6 ? 3 : 2)) {
                list.splice(Math.min(at, list.length), 0, { key: tile.id, frase: true, ...tile });
            }
        }
        return list;
    }, [productos, showEditorial, hasActiveFilters]);
    // Phrases that aren't on the board yet, to fill the spots where no photo fits.
    const frasesLibres = useMemo(() => frasesRelleno.filter((f) => !items.some((it) => it.kind === f)), [items]);

    const filterPanel = (
        <div className="space-y-8">
            <div>
                <span className={sectionLabel}>Buscar</span>
                <label className="flex h-11 items-center gap-2.5 rounded-full border border-tinta/15 bg-white px-4 focus-within:border-vino focus-within:ring-1 focus-within:ring-vino/25">
                    <SearchIcon width={18} height={18} className="shrink-0 opacity-60" />
                    <input
                        type="search"
                        placeholder="Nombre de la pieza"
                        value={search}
                        onChange={(e) => handleSearchChange(e.target.value)}
                        className="w-full min-w-0 border-0 bg-transparent p-0 text-sm outline-none placeholder:text-tinta/45 focus:ring-0 [&::-webkit-search-cancel-button]:hidden"
                    />
                </label>
            </div>

            {atributos
                .filter((a) => a.valores?.length)
                .map((atributo) => (
                    <div key={atributo.id}>
                        <span className={sectionLabel}>{atributo.nombre}</span>
                        <div className="flex flex-wrap gap-2.5">
                            {atributo.valores.map((valor) => {
                                const on = selectedValores.includes(valor.id.toString());
                                return atributo.tipo === 'color' ? (
                                    <button
                                        key={valor.id}
                                        onClick={() => handleValorToggle(valor.id)}
                                        title={valor.valor}
                                        aria-label={valor.valor}
                                        aria-pressed={on}
                                        className={`h-9 w-9 rounded-full ring-offset-2 transition-all ${
                                            on ? 'scale-110 ring-2 ring-vino' : 'ring-1 ring-tinta/15 hover:ring-vino/40'
                                        }`}
                                        style={{ backgroundColor: valor.cod_hex || '#e5e0d8' }}
                                    />
                                ) : (
                                    <button
                                        key={valor.id}
                                        onClick={() => handleValorToggle(valor.id)}
                                        aria-pressed={on}
                                        className={`min-w-[44px] rounded-full border px-4 py-2 text-sm transition-colors ${
                                            on ? 'border-vino bg-vino text-white' : 'border-tinta/15 text-tinta hover:border-vino'
                                        }`}
                                    >
                                        {valor.valor}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                ))}

            {rangoPrecio && (
                <div>
                    <span className={sectionLabel}>Precio (Bs.)</span>
                    <div className="flex items-center gap-2">
                        <input
                            type="number"
                            aria-label="Precio mínimo"
                            placeholder={`${rangoPrecio.min || 0}`}
                            value={precioMin}
                            onChange={(e) => handlePrecioChange('min', e.target.value)}
                            className="h-11 w-full rounded-full border-tinta/15 px-4 text-sm focus:border-vino focus:ring-vino/25"
                        />
                        <span className="text-tinta/40">–</span>
                        <input
                            type="number"
                            aria-label="Precio máximo"
                            placeholder={`${rangoPrecio.max || 999}`}
                            value={precioMax}
                            onChange={(e) => handlePrecioChange('max', e.target.value)}
                            className="h-11 w-full rounded-full border-tinta/15 px-4 text-sm focus:border-vino focus:ring-vino/25"
                        />
                    </div>
                </div>
            )}

            {tags?.length > 0 && (
                <div>
                    <span className={sectionLabel}>Etiquetas</span>
                    <div className="flex flex-wrap gap-2">
                        {tags.map((tag) => {
                            const on = selectedTags.includes(tag.id.toString());
                            return (
                                <button
                                    key={tag.id}
                                    onClick={() => handleTagToggle(tag.id)}
                                    aria-pressed={on}
                                    className={`rounded-full px-3.5 py-1.5 text-xs uppercase tracking-[0.12em] transition-colors ${
                                        on ? 'bg-vino text-white' : 'bg-rosa text-vino hover:bg-rosa-deep'
                                    }`}
                                >
                                    {tag.descripcion}
                                </button>
                            );
                        })}
                    </div>
                </div>
            )}
        </div>
    );

    return (
        <section id="catalogo" className="scroll-mt-[73px] bg-rosa lg:scroll-mt-[121px]">
            <div className="mx-auto max-w-[1440px] px-3 py-14 sm:px-8 lg:py-20">
                <div className="flex flex-col gap-6 px-2 sm:px-0 lg:flex-row lg:items-end lg:justify-between">
                    <div>
                        <p className="text-[13px] font-medium uppercase tracking-[0.22em] text-vino-soft">
                            {ruta.length > 1 ? ruta[ruta.length - 2].categoria : 'Catálogo'}
                        </p>
                        {/* Category pages already have their <h1> (the category name); the home board is a section. */}
                        {(() => {
                            const Titulo = categoria || title ? 'h1' : 'h2';
                            return (
                                <Titulo className="mt-2 font-display text-[44px] font-normal leading-none text-tinta sm:text-[60px]">
                                    {categoria?.categoria ??
                                        title ?? (
                                            <>
                                                El <em>tablero</em> de joyas
                                            </>
                                        )}
                                </Titulo>
                            );
                        })()}
                        {categoria?.descripcion && (
                            <p className="mt-4 max-w-2xl whitespace-pre-line text-[15px] leading-relaxed text-tinta/75">{categoria.descripcion}</p>
                        )}
                        <p className="mt-3 max-w-md text-[15px] text-tinta/65">
                            {productos.total} {productos.total === 1 ? 'pieza' : 'piezas'} ·{' '}
                            {canHover ? 'pasa el cursor sobre una pieza para ver su precio.' : 'toca una pieza para ver su precio.'}
                        </p>
                    </div>
                    <nav aria-label="Categorías" className="no-scrollbar -mx-5 flex gap-2 overflow-x-auto px-5 lg:mx-0 lg:px-0">
                        <Link href="/catalogo" className={chip(!categoria)}>
                            Todo
                        </Link>
                        {categoriasMenu.map((c) => (
                            <Link key={c.id} href={categoriaUrl(c)} className={chip(ruta[0]?.id === c.id)}>
                                {c.categoria}
                            </Link>
                        ))}
                        <button
                            onClick={() => setFiltersOpen(true)}
                            className="inline-flex shrink-0 items-center gap-2 rounded-full border border-vino/25 bg-white px-4 py-2 text-sm text-vino transition-colors hover:border-vino"
                        >
                            <FilterIcon width={16} height={16} />
                            Filtros
                            {activeChips.length > 0 && (
                                <span className="grid h-5 min-w-[20px] place-items-center rounded-full bg-vino px-1 text-[11px] text-white">
                                    {activeChips.length}
                                </span>
                            )}
                        </button>
                    </nav>
                </div>

                {filasSub.map(({ padre, activa }) => (
                    <nav
                        key={padre.id}
                        aria-label={`Subcategorías de ${padre.categoria}`}
                        className="no-scrollbar -mx-3 mt-4 flex gap-2 overflow-x-auto px-5 sm:mx-0 sm:px-0"
                    >
                        <Link href={categoriaUrl(padre)} className={`${chip(!activa)} border border-vino/15 !py-1.5 text-[13px]`}>
                            Todo {padre.categoria}
                        </Link>
                        {padre.hijas.map((h) => (
                            <Link
                                key={h.id}
                                href={categoriaUrl(h)}
                                className={`${chip(activa?.id === h.id)} border border-vino/15 !py-1.5 text-[13px]`}
                            >
                                {h.categoria}
                            </Link>
                        ))}
                    </nav>
                ))}

                {activeChips.length > 0 && (
                    <div className="mt-6 flex flex-wrap items-center gap-2 px-2 sm:px-0">
                        {activeChips.map((c, i) => (
                            <span key={i} className="inline-flex items-center gap-1.5 rounded-full bg-white py-1 pl-3 pr-1.5 text-sm text-tinta">
                                {c.label}
                                <button
                                    onClick={c.onRemove}
                                    aria-label={`Quitar ${c.label}`}
                                    className="grid h-6 w-6 place-items-center rounded-full text-tinta/50 hover:bg-rosa hover:text-vino"
                                >
                                    <CloseIcon width={14} height={14} />
                                </button>
                            </span>
                        ))}
                        <button onClick={clearFilters} className="ml-1 text-sm text-vino underline underline-offset-4">
                            Limpiar todo
                        </button>
                    </div>
                )}

                {productos.data.length > 0 ? (
                    <ProductMosaic items={items} frasesLibres={frasesLibres.length}>
                        {(it) =>
                            it.frase ? (
                                <EditorialTile kind={it.kind ?? frasesLibres[it.relleno % frasesLibres.length]} />
                            ) : (
                                <ProductTile
                                    producto={it.producto}
                                    categoria={nombreCategoria[it.producto.id_categoria]}
                                    active={active === it.producto.id}
                                    saved={saved.has(it.producto.id)}
                                    canHover={canHover}
                                    onActivate={setActive}
                                    onSave={toggleSave}
                                />
                            )
                        }
                    </ProductMosaic>
                ) : (
                    <div className="py-20 text-center">
                        <p className="font-display text-2xl text-tinta/60">No encontramos piezas con esos filtros.</p>
                        {hasActiveFilters && (
                            <button
                                onClick={clearFilters}
                                className="mt-6 rounded-full bg-vino px-7 py-3 text-sm font-medium text-white transition-colors hover:bg-vino-deep"
                            >
                                Limpiar filtros
                            </button>
                        )}
                    </div>
                )}

                <Pagination links={productos.links} onSuccess={scrollToCatalog} className="mt-12" />
            </div>

            {/* Filters drawer */}
            {filtersOpen && (
                <div className="fixed inset-0 z-50" role="dialog" aria-modal="true" aria-label="Filtros">
                    <button
                        aria-label="Cerrar filtros"
                        onClick={() => setFiltersOpen(false)}
                        className="absolute inset-0 bg-vino-deep/60 backdrop-blur-sm"
                    />
                    <div className="absolute right-0 top-0 flex h-full w-[380px] max-w-[90vw] animate-rise flex-col bg-white shadow-2xl">
                        <div className="flex items-center justify-between border-b border-vino/10 px-6 py-5">
                            <h3 className="font-display text-[28px] leading-none">Filtros</h3>
                            <button
                                onClick={() => setFiltersOpen(false)}
                                aria-label="Cerrar"
                                className="grid h-10 w-10 place-items-center rounded-full hover:bg-humo"
                            >
                                <CloseIcon />
                            </button>
                        </div>
                        <div className="custom-scrollbar flex-1 overflow-y-auto px-6 py-6">{filterPanel}</div>
                        <div className="flex gap-3 border-t border-vino/10 px-6 py-4">
                            {hasActiveFilters && (
                                <button
                                    onClick={clearFilters}
                                    className="flex-1 rounded-full border border-tinta/15 py-3 text-sm text-tinta transition-colors hover:border-vino"
                                >
                                    Limpiar
                                </button>
                            )}
                            <button
                                onClick={() => setFiltersOpen(false)}
                                className="flex-1 rounded-full bg-vino py-3 text-sm font-medium text-white transition-colors hover:bg-vino-deep"
                            >
                                Ver {productos.total} {productos.total === 1 ? 'pieza' : 'piezas'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </section>
    );
}
