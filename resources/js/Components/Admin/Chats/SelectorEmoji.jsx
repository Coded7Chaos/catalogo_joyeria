import { lazy, Suspense } from 'react';

// The emoji list is big: it loads the first time someone opens it.
const EmojiPicker = lazy(() => import('emoji-picker-react'));

const CATEGORIAS = [
    { category: 'suggested', name: 'Usados hace poco' },
    { category: 'smileys_people', name: 'Caritas y personas' },
    { category: 'animals_nature', name: 'Animales y naturaleza' },
    { category: 'food_drink', name: 'Comida y bebida' },
    { category: 'travel_places', name: 'Viajes y lugares' },
    { category: 'activities', name: 'Actividades' },
    { category: 'objects', name: 'Objetos' },
    { category: 'symbols', name: 'Símbolos' },
    { category: 'flags', name: 'Banderas' },
];

export const REACCIONES = ['1f44d', '2764-fe0f', '1f602', '1f62e', '1f622', '1f64f'];

/**
 * The full emoji picker. With `reacciones`, it opens on WhatsApp's six quick reactions
 * and a + to see every emoji.
 */
export default function SelectorEmoji({ alElegir, reacciones = false, ancho = 340, alto = 380 }) {
    const elegir = (datos) => alElegir(datos.emoji);

    return (
        <Suspense fallback={<div className="grid place-items-center rounded-xl bg-white p-6 text-xs text-joya-gray shadow-lg" style={{ width: reacciones ? 300 : ancho, height: reacciones ? 56 : alto }}>Cargando emojis…</div>}>
            <EmojiPicker
                onEmojiClick={elegir}
                onReactionClick={elegir}
                reactionsDefaultOpen={reacciones}
                reactions={REACCIONES}
                allowExpandReactions
                emojiStyle="native"
                categories={CATEGORIAS}
                searchPlaceHolder="Buscar emoji (en inglés: heart, smile…)"
                searchPlaceholder="Buscar emoji (en inglés: heart, smile…)"
                previewConfig={{ showPreview: false }}
                lazyLoadEmojis
                autoFocusSearch={false}
                width={ancho}
                height={alto}
            />
        </Suspense>
    );
}
