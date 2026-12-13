# Estudio IA (fotos de catálogo con Gemini)

En **Admin → Estudio IA** se suben fotos y se presiona un botón. Cada botón tiene un
prompt guardado que se envía a Gemini junto con las fotos; la imagen que devuelve queda
en `storage/app/public/estudio` y se puede descargar o eliminar desde la misma página.

## Botones

Se editan en **Estudio IA → Botones y ajustes** (`/admin/estudio/botones`). Cada botón tiene:

- **Texto del botón** y una **descripción corta** opcional.
- **Qué fotos usa**:
  - *Una imagen por cada foto*: cada foto se envía por separado (ej. "Fondo blanco").
  - *Todas las fotos en una imagen*: hasta 6 fotos juntas dan una sola imagen.
  - *Plantilla + fotos reales*: se envía la plantilla y luego hasta 5 fotos reales
    (ej. "Dentro de otra imagen"). Las imágenes llegan marcadas como `PLANTILLA` y
    `PRODUCTO REAL 1, 2…`.
- **Proporción** de la imagen (1:1, 4:5, 9:16…) o automática.
- **Prompt**: el texto que recibe Gemini.

La migración crea tres botones de ejemplo: "Fondo blanco", "Dentro de otra imagen" y
"Juntar en una foto".

## Clave de Gemini

1. Crear una clave en https://aistudio.google.com/apikey (con facturación activa en ese
   proyecto: la generación de imágenes no entra en el nivel gratuito).
2. Pegarla en **Botones y ajustes** (se guarda cifrada con `APP_KEY`) o ponerla en el
   `.env` del servidor como `GEMINI_API_KEY=...` (tiene prioridad).
3. Presionar **Probar conexión**: muestra los modelos de imagen disponibles para la clave.

El modelo por defecto es `gemini-2.5-flash-image`. Se cambia en la misma página o con
`GEMINI_IMAGE_MODEL` en el `.env`.

Si se cambia `APP_KEY`, la clave guardada en el panel deja de poder leerse y hay que
pegarla de nuevo.

## Notas técnicas

- `App\Services\GeminiImagenes` llama a `models/{modelo}:generateContent` de
  `generativelanguage.googleapis.com/v1beta` (`GEMINI_API_URL` solo para pruebas).
- Las fotos de más de 4 MB o de más de 2048 px se reducen a WebP antes de enviarse.
- Cada pedido puede tardar hasta ~40 s; el controlador sube el límite de ejecución de
  PHP a 200 s para ese pedido.
- Pruebas: `tests/Feature/EstudioTest.php` (Gemini simulado con `Http::fake`).
