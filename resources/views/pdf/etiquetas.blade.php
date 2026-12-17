<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Etiquetas de pedidos</title>
{{-- Printed in black and white: no colors, only black, grays and lines. --}}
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
    /* dompdf adds the padding to the height: 131 + 2 × 7 = 145 */
    .etiqueta { height: 131pt; padding: 7pt 12pt; overflow: hidden; }
    table.fila { width: 100%; border-collapse: collapse; }
    table.fila td { padding: 0; vertical-align: bottom; }
    .numero { font-size: 15pt; font-weight: bold; }
    .telefono { text-align: right; font-size: 10.5pt; }
    .nombre { margin-top: 3pt; font-size: 17pt; font-weight: bold; line-height: 1.1; }
    .nombre .sin { font-size: 6.5pt; font-weight: normal; color: #555; }
    .punto { margin-top: 5pt; padding: 1pt 0 1pt 6pt; border-left: 2.5pt solid #000; font-size: 10pt; font-weight: bold; line-height: 1.2; }
    .punto .titulo { font-size: 6pt; font-weight: normal; letter-spacing: .4pt; color: #555; }
    .punto.falta { border-left-style: dashed; font-weight: normal; font-style: italic; }
    table.total { margin-top: 5pt; border-top: .75pt solid #000; }
    table.total td { padding-top: 3pt; }
    .total-texto { font-size: 9pt; padding-bottom: 2pt !important; }
    .total-texto strong { font-size: 8.5pt; }
    .total-monto { text-align: right; font-size: 17pt; font-weight: bold; }
    .nota { margin-top: 2pt; font-size: 7.5pt; font-style: italic; color: #333; }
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
                                <div class="etiqueta">
                                    <table class="fila">
                                        <tr>
                                            <td class="numero">Pedido #{{ $e['id'] }}</td>
                                            <td class="telefono">{{ $e['telefono'] }}</td>
                                        </tr>
                                    </table>
                                    <div class="nombre">
                                        {{ $e['nombre'] }}
                                        @if ($e['sin_nombre_entrega'])<span class="sin">(nombre de WhatsApp)</span>@endif
                                    </div>
                                    @if ($e['punto'])
                                        <div class="punto"><div class="titulo">PUNTO DE ENTREGA</div>{{ $e['punto'] }}</div>
                                    @else
                                        <div class="punto falta">Todavía no eligió el punto de entrega</div>
                                    @endif
                                    <table class="fila total">
                                        <tr>
                                            <td class="total-texto">Total @if ($e['falta'])<br><strong>Falta cobrar {{ $e['falta'] }}</strong>@endif</td>
                                            <td class="total-monto">{{ $e['total'] }}</td>
                                        </tr>
                                    </table>
                                    @if ($e['nota'])<div class="nota">Nota: {{ $e['nota'] }}</div>@endif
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
