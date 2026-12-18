<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Etiquetas de pedidos</title>
{{--
    Printed in black and white: no colors, only black, grays and lines.
    Font sizes, line heights and spaces come per label from App\Services\Chatbot\EtiquetasPdf,
    which picks them so everything fits in the box. Keep both in step when changing a box here.
--}}
<style>
    @page { margin: 16pt 22pt; }
    body { margin: 0; font-family: 'DejaVu Sans', sans-serif; color: #000; font-size: 9pt; }
    .pagina { page-break-after: always; }
    .pagina:last-child { page-break-after: auto; }
    table.hoja { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .cabecera { font-size: 6.5pt; color: #555; }
    .cabecera td { height: 12pt; vertical-align: top; }
    td.celda { width: 50%; height: 145pt; padding: 0; border: 1px dashed #777; vertical-align: top; }
    td.vacia { border: none; }
    /* dompdf adds the padding to the height: 131 + 2 × 7 = 145 (EtiquetasPdf::ALTO is the 131). */
    .etiqueta { height: 131pt; padding: 7pt 12pt; overflow: hidden; }
    .contenido { overflow-wrap: break-word; }
    table.fila { width: 100%; border-collapse: collapse; }
    table.fila td { padding: 0; vertical-align: bottom; }
    .numero { font-weight: bold; white-space: nowrap; }
    .telefono { text-align: right; }
    .nombre { font-weight: bold; }
    .nombre .sin { font-size: 6.5pt; font-weight: normal; color: #555; }
    .punto { padding: 1pt 0 1pt 6pt; border-left: 2.5pt solid #000; font-weight: bold; }
    .punto .titulo { font-size: 6pt; font-weight: normal; letter-spacing: .4pt; color: #555; }
    .punto.falta { border-left-style: dashed; font-weight: normal; font-style: italic; }
    table.total { border-top: .75pt solid #000; }
    .total-texto { font-size: 9pt; padding-bottom: 2pt !important; white-space: nowrap; }
    .total-texto strong { font-size: 8.5pt; }
    .total-monto { text-align: right; font-weight: bold; white-space: nowrap; }
    .nota { font-style: italic; color: #333; }
</style>
</head>
<body>
@foreach ($paginas as $etiquetas)
    @php($etiquetas = $etiquetas->values())
    <div class="pagina">
        <table class="hoja cabecera">
            <tr>
                <td>{{ $tienda }} · {{ $titulo }} · {{ count($etiquetas) }} {{ count($etiquetas) === 1 ? 'pedido' : 'pedidos' }} en esta hoja</td>
                <td style="text-align: right">{{ $fecha }} · Hoja {{ $loop->iteration }} de {{ $loop->count }}</td>
            </tr>
        </table>
        <table class="hoja">
            @for ($fila = 0; $fila < 5; $fila++)
                <tr>
                    @for ($columna = 0; $columna < 2; $columna++)
                        @php($e = $etiquetas[$fila * 2 + $columna] ?? null)
                        <td class="celda {{ $e ? '' : 'vacia' }}">
                            @if ($e)
                                @php([$t, $lh] = [$e['t'], $e['css']])
                                <div class="etiqueta">
                                    <div class="contenido" data-i="{{ $e['i'] }}">
                                        <table class="fila">
                                            <tr>
                                                <td class="numero" style="font-size: {{ $t['numero'] }}pt; line-height: {{ $lh['numero'] }}pt">Pedido #{{ $e['id'] }}</td>
                                                <td class="telefono" style="font-size: {{ $t['telefono'] }}pt; line-height: {{ $lh['telefono'] }}pt">{{ $e['telefono'] }}</td>
                                            </tr>
                                        </table>
                                        <div class="nombre" style="margin-top: {{ $t['separa_nombre'] }}pt; font-size: {{ $t['nombre'] }}pt; line-height: {{ $lh['nombre'] }}pt">
                                            {{ $e['nombre'] }}
                                            @if ($e['sin_nombre_entrega'])<span class="sin">(nombre de WhatsApp)</span>@endif
                                        </div>
                                        @if ($e['punto'])
                                            <div class="punto" style="margin-top: {{ $t['separa_punto'] }}pt; font-size: {{ $t['punto'] }}pt; line-height: {{ $lh['punto'] }}pt"><div class="titulo" style="line-height: {{ $lh['titulo_punto'] }}pt">PUNTO DE ENTREGA</div>{{ $e['punto'] }}</div>
                                        @else
                                            <div class="punto falta" style="margin-top: {{ $t['separa_punto'] }}pt; font-size: {{ $t['punto'] }}pt; line-height: {{ $lh['punto_falta'] }}pt">Todavía no eligió el punto de entrega</div>
                                        @endif
                                        <table class="fila total" style="margin-top: {{ $t['separa_total'] }}pt">
                                            <tr>
                                                <td class="total-texto" style="padding-top: {{ $t['separa_monto'] }}pt; line-height: {{ $lh['texto_total'] }}pt">Total @if ($e['falta'])<br><strong>Falta cobrar {{ $e['falta'] }}</strong>@endif</td>
                                                <td class="total-monto" style="padding-top: {{ $t['separa_monto'] }}pt; font-size: {{ $t['total'] }}pt; line-height: {{ $lh['total'] }}pt">{{ $e['total'] }}</td>
                                            </tr>
                                        </table>
                                        @if ($e['nota'])<div class="nota" style="margin-top: {{ $t['separa_nota'] }}pt; font-size: {{ $t['nota'] }}pt; line-height: {{ $lh['nota'] }}pt">Nota: {{ $e['nota'] }}</div>@endif
                                    </div>
                                </div>
                            @endif
                        </td>
                    @endfor
                </tr>
            @endfor
        </table>
    </div>
@endforeach
</body>
</html>
