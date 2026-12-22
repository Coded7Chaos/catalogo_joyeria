<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Turns an uploaded photo into a light WebP for the web: straightens phone photos
 * (EXIF orientation), fits it in $max px and compresses it. A 4 MB phone picture
 * usually ends up around 150–300 KB, which keeps the store fast (and Google likes fast).
 */
class ImagenOptimizada
{
    /**
     * Saves a photo in the catalogue folder of the public disk and returns its /storage/ URL.
     * Converted to WebP when possible; otherwise (GIF, no GD) kept as it came.
     */
    public static function guardar(string $ruta, string $extension): string
    {
        if ($webp = self::webp($ruta)) {
            $path = 'catalogo/'.Str::random(40).'.webp';
            $ok = Storage::disk('public')->put($path, $webp);
        } else {
            $path = 'catalogo/'.Str::random(40).'.'.$extension;
            $ok = Storage::disk('public')->put($path, file_get_contents($ruta));
        }
        if (! $ok) {
            throw new \RuntimeException('No se pudo guardar la imagen.');
        }

        return '/storage/'.$path;
    }

    /**
     * Height ÷ width of a photo as the browser shows it, so the store can lay out the
     * catalogue before the photos load. Null for external or missing files.
     */
    public static function proporcion(?string $url): ?float
    {
        if (! $url || ! Str::startsWith($url, '/storage/')) {
            return null;
        }

        $ruta = Storage::disk('public')->path(Str::after($url, '/storage/'));
        $info = is_file($ruta) ? @getimagesize($ruta) : false;
        if (! $info || ! $info[0] || ! $info[1]) {
            return null;
        }

        // Phone photos kept as they came may be stored lying down, with a note to turn them.
        $girada = $info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')
            && (int) (@exif_read_data($ruta)['Orientation'] ?? 1) >= 5;

        return round($girada ? $info[0] / $info[1] : $info[1] / $info[0], 4);
    }

    /** WebP bytes, or null when it can't be converted (no GD, GIF, unreadable file). */
    public static function webp(string $ruta, int $max = 1600, int $calidad = 80): ?string
    {
        if (! function_exists('imagewebp')) {
            return null;
        }

        $info = @getimagesize($ruta);
        if (! $info) {
            return null;
        }

        // GIFs are left as they are: they may be animated.
        $imagen = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($ruta),
            IMAGETYPE_PNG => @imagecreatefrompng($ruta),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($ruta) : false,
            default => false,
        };
        if (! $imagen) {
            return null;
        }

        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $giro = match ((int) (@exif_read_data($ruta)['Orientation'] ?? 1)) {
                3 => 180,
                6 => -90,
                8 => 90,
                default => 0,
            };
            if ($giro !== 0 && ($rotada = imagerotate($imagen, $giro, 0))) {
                imagedestroy($imagen);
                $imagen = $rotada;
            }
        }

        $ancho = imagesx($imagen);
        $alto = imagesy($imagen);
        if (max($ancho, $alto) > $max) {
            $escala = $max / max($ancho, $alto);
            [$nuevoAncho, $nuevoAlto] = [max(1, (int) round($ancho * $escala)), max(1, (int) round($alto * $escala))];
            // imagescale() with IMG_BICUBIC returns false on some GD builds (the photo stayed full size):
            // imagecopyresampled works everywhere and looks as good.
            $reducida = imagecreatetruecolor($nuevoAncho, $nuevoAlto);
            imagealphablending($reducida, false);
            imagesavealpha($reducida, true);
            if (! imagecopyresampled($reducida, $imagen, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto)) {
                $reducida = imagescale($imagen, $nuevoAncho, $nuevoAlto);
            }
            if ($reducida) {
                imagedestroy($imagen);
                $imagen = $reducida;
            }
        }

        // Keep PNG transparency.
        imagepalettetotruecolor($imagen);
        imagealphablending($imagen, false);
        imagesavealpha($imagen, true);

        ob_start();
        $ok = imagewebp($imagen, null, $calidad);
        $bytes = ob_get_clean();
        imagedestroy($imagen);

        return $ok && $bytes ? $bytes : null;
    }
}
