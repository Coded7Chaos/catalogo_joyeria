<?php

namespace App\Services\Chatbot;

use Barryvdh\DomPDF\PDF;
use DOMElement;
use Dompdf\FontMetrics;
use Dompdf\Frame;
use Dompdf\Frame\FrameTreeIterator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Order labels to print: US Letter, 2 × 5 per page, black and white.
 *
 * Every label has the same fixed box, so each one picks its own font sizes to fit everything
 * (long names, long pickup points, a balance, a note). The sizes come from the PDF font's real
 * widths; after rendering, each label is measured and the ones that still don't fit are made
 * smaller and the PDF is made again. A note is shortened only if nothing else is left to shrink.
 */
class EtiquetasPdf
{
    /** Usable box of a label, in points (see resources/views/pdf/etiquetas.blade.php). */
    public const ALTO = 131.0;

    /** Real width is ~259pt; a little less so a line is never counted shorter than it is. */
    private const ANCHO = 255.0;

    /** Room left at the bottom of the estimate, for rounding in the PDF layout. */
    private const HOLGURA = 3.0;

    /**
     * From the biggest to the smallest: order number, phone, name, pickup point, total, note,
     * and how much of the normal space between blocks is kept.
     */
    private const NIVELES = [
        ['numero' => 15, 'telefono' => 10.5, 'nombre' => 17, 'punto' => 10, 'total' => 17, 'nota' => 7.5, 'aire' => 1.0],
        ['numero' => 14, 'telefono' => 10, 'nombre' => 16, 'punto' => 9.5, 'total' => 16, 'nota' => 7.5, 'aire' => 0.9],
        ['numero' => 13.5, 'telefono' => 10, 'nombre' => 15, 'punto' => 9, 'total' => 16, 'nota' => 7, 'aire' => 0.8],
        ['numero' => 13, 'telefono' => 9.5, 'nombre' => 14, 'punto' => 8.5, 'total' => 15, 'nota' => 7, 'aire' => 0.7],
        ['numero' => 12, 'telefono' => 9, 'nombre' => 13, 'punto' => 8, 'total' => 14, 'nota' => 6.5, 'aire' => 0.6],
        ['numero' => 11.5, 'telefono' => 9, 'nombre' => 12, 'punto' => 7.5, 'total' => 13, 'nota' => 6.5, 'aire' => 0.5],
        ['numero' => 11, 'telefono' => 8.5, 'nombre' => 11, 'punto' => 7, 'total' => 12, 'nota' => 6, 'aire' => 0.4],
        ['numero' => 10, 'telefono' => 8, 'nombre' => 10, 'punto' => 6.5, 'total' => 11, 'nota' => 6, 'aire' => 0.3],
    ];

    private const FUENTE = 'DejaVu Sans';

    /** Lines next to the total: "Total" and "Falta cobrar …". */
    private const TEXTO_TOTAL = 9.0;

    private const TEXTO_FALTA = 8.5;

    private const LINEA_TOTAL = 11.0;

    /** "PUNTO DE ENTREGA", above the pickup point. */
    private const LINEA_TITULO_PUNTO = 7.5;

    /** "(nombre de WhatsApp)", after the name. */
    private const TEXTO_SIN_NOMBRE = 6.5;

    private FontMetrics $medidas;

    /** @var array<int, float> */
    private array $altos = [];

    /**
     * @param  Collection<int, array{id: int, nombre: string, sin_nombre_entrega: bool, telefono: ?string, punto: ?string, total: string, falta: ?string, nota: ?string}>  $etiquetas
     */
    public function crear(Collection $etiquetas, string $titulo, string $tienda, string $fecha): PDF
    {
        $etiquetas = $etiquetas->values()->map(fn (array $e) => $this->limpiar($e));
        $desde = [];

        // Normally once; again only if a label came out taller than estimated.
        for ($intento = 0; ; $intento++) {
            $pdf = app('dompdf.wrapper')->setPaper('letter');
            $this->medidas = $pdf->getDomPDF()->getFontMetrics();
            $listas = $etiquetas->map(fn (array $e, int $i) => $this->ajustar($e, $desde[$i] ?? 0) + ['i' => $i]);

            $pdf->loadView('pdf.etiquetas', [
                'paginas' => $listas->chunk(10),
                'titulo' => $titulo,
                'tienda' => $tienda,
                'fecha' => $fecha,
            ]);
            $this->medir($pdf);
            $pdf->render();

            $altas = array_keys(array_filter($this->altos, fn (float $alto) => $alto > self::ALTO));
            if ($altas === [] || $intento >= 3) {
                return $pdf;
            }
            foreach ($altas as $i) {
                $desde[$i] = $listas[$i]['nivel'] + 1;
            }
        }
    }

    /** Height each label's content took in the last PDF made, by position in the list. */
    public function altos(): array
    {
        return $this->altos;
    }

    /** Each page's frames are dropped right after it's drawn, so labels are measured then. */
    private function medir(PDF $pdf): void
    {
        $this->altos = [];
        $pdf->getDomPDF()->setCallbacks([['event' => 'end_page_render', 'f' => function (Frame $pagina) {
            foreach (new FrameTreeIterator($pagina) as $frame) {
                $nodo = $frame->get_node();
                if ($nodo instanceof DOMElement && $nodo->getAttribute('class') === 'contenido') {
                    $this->altos[(int) $nodo->getAttribute('data-i')] = $frame->get_border_box()[3];
                }
            }
        }]]);
    }

    /** Text the PDF font can draw: no emoji (they print as empty boxes), single spaces. */
    private function limpiar(array $e): array
    {
        $texto = function (?string $t): ?string {
            if ($t === null) {
                return null;
            }
            $t = preg_replace('/[\x{10000}-\x{10FFFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE00}-\x{FE0F}\x{200B}-\x{200D}\x{20E3}]/u', '', $t) ?? $t;
            $t = trim(preg_replace('/\s+/u', ' ', $t) ?? $t);

            return $t === '' ? null : $t;
        };

        return array_merge($e, [
            'nombre' => $texto($e['nombre']) ?? 'Sin nombre',
            'punto' => $texto($e['punto']),
            'nota' => $texto($e['nota']),
        ]);
    }

    /**
     * The biggest sizes (from level $desde on) at which the label fits. If even the smallest
     * doesn't fit, the note is shortened; then the pickup point; then the name.
     */
    private function ajustar(array $e, int $desde): array
    {
        $ultimo = count(self::NIVELES) - 1;
        for ($nivel = min($desde, $ultimo); $nivel <= $ultimo; $nivel++) {
            $t = $this->tamanos(self::NIVELES[$nivel], $e);
            if ($this->alto($e, $t) <= self::ALTO - self::HOLGURA) {
                return $e + ['nivel' => $nivel, 't' => $t, 'css' => $this->css($t)];
            }
        }

        // Smallest sizes. Extra levels past the last one ($desde > $ultimo) make texts shorter.
        $t = $this->tamanos(self::NIVELES[$ultimo], $e);
        $limite = self::ALTO - self::HOLGURA - max(0, $desde - $ultimo) * 6;
        foreach (['nota', 'punto', 'nombre'] as $campo) {
            while ($e[$campo] !== null && $this->alto($e, $t) > $limite) {
                $corto = $this->acortar($e[$campo]);
                if ($corto === null && $campo !== 'nota') {
                    break;
                }
                $e[$campo] = $corto;
            }
        }

        return $e + ['nivel' => max($desde, $ultimo), 't' => $t, 'css' => $this->css($t)];
    }

    /** One word less, with "…"; null when nothing is left (only for the note). */
    private function acortar(string $texto): ?string
    {
        $palabras = explode(' ', rtrim($texto, '…'));
        if (count($palabras) <= 1) {
            $corto = mb_substr($palabras[0], 0, (int) floor(mb_strlen($palabras[0]) * 0.8));

            return $corto === '' ? null : $corto.'…';
        }
        array_pop($palabras);

        return rtrim(implode(' ', $palabras), ' ,;.:-').'…';
    }

    /** Sizes of a level, with the total made smaller if it doesn't fit next to "Falta cobrar …". */
    private function tamanos(array $nivel, array $e): array
    {
        $izquierda = max(
            $this->ancho('Total', 'normal', self::TEXTO_TOTAL),
            $e['falta'] ? $this->ancho('Falta cobrar '.$e['falta'], 'bold', self::TEXTO_FALTA) : 0,
        );
        $porPunto = $this->ancho($e['total'], 'bold', 1);
        $nivel['total'] = min($nivel['total'], floor((self::ANCHO - $izquierda - 8) / $porPunto * 2) / 2);

        return $nivel + [
            'linea_numero' => round($nivel['numero'] * 1.2, 2),
            'linea_nombre' => round($nivel['nombre'] * 1.12, 2),
            'linea_punto' => round($nivel['punto'] * 1.22, 2),
            'linea_total' => round($nivel['total'] * 1.15, 2),
            'linea_nota' => round($nivel['nota'] * 1.25, 2),
            'separa_nombre' => round(3 * $nivel['aire'], 2),
            'separa_punto' => round(5 * $nivel['aire'], 2),
            'separa_total' => round(5 * $nivel['aire'], 2),
            'separa_monto' => round(3 * $nivel['aire'], 2),
            'separa_nota' => round(2 * $nivel['aire'], 2),
        ];
    }

    /** The template's line-height values, for lines as tall as the ones above. */
    private function css(array $t): array
    {
        return [
            'numero' => $this->alturaCss($t['linea_numero'], 'bold', $t['numero']),
            'telefono' => $this->alturaCss($t['linea_numero'], 'normal', $t['telefono']),
            'nombre' => $this->alturaCss($t['linea_nombre'], 'bold', $t['nombre']),
            'punto' => $this->alturaCss($t['linea_punto'], 'bold', $t['punto']),
            'punto_falta' => $this->alturaCss($t['linea_punto'], 'italic', $t['punto']),
            'titulo_punto' => $this->alturaCss(self::LINEA_TITULO_PUNTO, 'normal', 6),
            'total' => $this->alturaCss($t['linea_total'], 'bold', $t['total']),
            'texto_total' => $this->alturaCss(self::LINEA_TOTAL, 'normal', self::TEXTO_TOTAL),
            'nota' => $this->alturaCss($t['linea_nota'], 'italic', $t['nota']),
        ];
    }

    /**
     * dompdf makes each line (line-height ÷ font size) × the font's own height tall, and DejaVu's
     * height is ~1.28 × its size. So to get lines of $alto points, line-height must be smaller.
     */
    private function alturaCss(float $alto, string $estilo, float $tamano): float
    {
        $fuente = $this->medidas->getFont(self::FUENTE, $estilo);

        return round($alto * $tamano / $this->medidas->getFontHeight($fuente, $tamano), 3);
    }

    /** Estimated height of the label's content, in points, with the same boxes as the template. */
    private function alto(array $e, array $t): float
    {
        $ancho = self::ANCHO;

        // Order number and phone, side by side (two lines if they don't fit).
        $cabecera = $this->ancho('Pedido #'.$e['id'], 'bold', $t['numero']) + $this->ancho((string) $e['telefono'], 'normal', $t['telefono']) + 8 > $ancho ? 2 : 1;
        $alto = $cabecera * $t['linea_numero'];

        $nombre = [[$e['nombre'], 'bold', $t['nombre']]];
        if ($e['sin_nombre_entrega']) {
            $nombre[] = ['(nombre de WhatsApp)', 'normal', self::TEXTO_SIN_NOMBRE];
        }
        $alto += $t['separa_nombre'] + $this->lineas($nombre, $ancho) * $t['linea_nombre'];

        // Pickup point: 2.5pt line + 6pt space on the left, 1pt above and below.
        $alto += $t['separa_punto'] + 2;
        $alto += $e['punto'] !== null
            ? self::LINEA_TITULO_PUNTO + $this->lineas([[$e['punto'], 'bold', $t['punto']]], $ancho - 8.5) * $t['linea_punto']
            : $this->lineas([['Todavía no eligió el punto de entrega', 'italic', $t['punto']]], $ancho - 8.5) * $t['linea_punto'];

        // Line, space, and the taller of the total or "Total / Falta cobrar".
        $alto += $t['separa_total'] + 0.75 + $t['separa_monto'] + max($t['linea_total'], ($e['falta'] ? 2 : 1) * self::LINEA_TOTAL + 2);

        if ($e['nota'] !== null) {
            $alto += $t['separa_nota'] + $this->lineas([['Nota: '.$e['nota'], 'italic', $t['nota']]], $ancho) * $t['linea_nota'];
        }

        return $alto;
    }

    /**
     * Lines the text takes when wrapped like the PDF does: at spaces, and words longer than a
     * line are split anywhere (overflow-wrap). Parts can have different fonts and sizes.
     *
     * @param  list<array{0: string, 1: string, 2: float}>  $partes  text, weight/style, size
     */
    private function lineas(array $partes, float $ancho): int
    {
        $lineas = 1;
        $usado = 0.0;
        foreach ($partes as [$texto, $estilo, $tamano]) {
            $espacio = $this->ancho(' ', $estilo, $tamano);
            foreach (preg_split('/ +/u', trim($texto), -1, PREG_SPLIT_NO_EMPTY) as $palabra) {
                $w = $this->ancho($palabra, $estilo, $tamano);
                if ($usado > 0 && $usado + $espacio + $w <= $ancho) {
                    $usado += $espacio + $w;

                    continue;
                }
                if ($usado > 0) {
                    $lineas++;
                }
                $usado = 0.0;
                if ($w <= $ancho) {
                    $usado = $w;

                    continue;
                }
                // Longer than a line: split letter by letter.
                foreach (mb_str_split($palabra) as $letra) {
                    $l = $this->ancho($letra, $estilo, $tamano);
                    if ($usado + $l > $ancho) {
                        $lineas++;
                        $usado = 0.0;
                    }
                    $usado += $l;
                }
            }
        }

        return $lineas;
    }

    private function ancho(string $texto, string $estilo, float $tamano): float
    {
        return $this->medidas->getTextWidth($texto, $this->medidas->getFont(self::FUENTE, $estilo), $tamano);
    }
}
