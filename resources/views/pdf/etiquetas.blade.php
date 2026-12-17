<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Etiquetas de pedidos</title>
<style>
    @page { margin: 20pt 24pt; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: 'DejaVu Sans', sans-serif; color: #2b1d1f; font-size: 8.5pt; }
    .pagina { page-break-after: always; }
    .pagina:last-child { page-break-after: auto; }
    .cabecera { font-size: 7pt; color: #8a7b7d; }
    .cabecera td { height: 14pt; vertical-align: top; }
    table.hoja { width: 100%; border-collapse: collapse; table-layout: fixed; }
    td.celda { width: 50%; height: 178pt; padding: 0; border: 1px dashed #b9aeb0; vertical-align: top; }
    /* dompdf adds the padding to the height: 160 + 2 × 9 = 178 */
    td.vacia { border: none; }
    .etiqueta { height: 160pt; padding: 9pt 12pt; overflow: hidden; }
    .arriba { width: 100%; border-collapse: collapse; }
    .numero { font-size: 20pt; font-weight: bold; color: #5c1a2b; line-height: 1; }
    .estado { text-align: right; vertical-align: top; }
    .telefono { margin-top: 3pt; font-size: 7.5pt; color: #6b5c5e; }
    .chip { display: inline-block; padding: 2pt 6pt; border-radius: 8pt; font-size: 6.5pt; font-weight: bold; letter-spacing: .3pt; background: #e7f4ec; color: #1f6b41; }
    .chip.alerta { background: #fdf0d5; color: #8a5300; }
    .nombre { margin-top: 4pt; font-size: 12.5pt; font-weight: bold; line-height: 1.15; }
    .nombre .sin { font-size: 7pt; font-weight: normal; color: #8a7b7d; }
    .punto { margin-top: 4pt; padding: 3pt 6pt; background: #f6efe9; border-left: 2.5pt solid #5c1a2b; font-size: 9pt; font-weight: bold; line-height: 1.2; }
    .punto .titulo { font-size: 6.5pt; font-weight: normal; color: #8a7b7d; text-transform: uppercase; letter-spacing: .4pt; }
    .punto.falta { border-left-color: #c58a2a; font-weight: normal; color: #8a5300; }
    table.items { width: 100%; margin-top: 3pt; border-collapse: collapse; font-size: 7.5pt; }
    table.items td { padding: .6pt 0; border-bottom: .5pt solid #eee4e5; }
    table.items td.monto { text-align: right; white-space: nowrap; padding-left: 6pt; width: 52pt; }
    .total td { border-bottom: none !important; font-weight: bold; font-size: 8.5pt; padding-top: 2pt !important; }
    .nota { margin-top: 2pt; font-size: 7pt; font-style: italic; color: #6b5c5e; }
</style>
</head>
<body>
@foreach ($paginas as $numeroPagina => $etiquetas)
    @php($etiquetas = $etiquetas->values())
    <div class="pagina">
        <table class="hoja cabecera">
            <tr>
                <td>{{ $tienda }} · {{ $titulo }} · {{ count($etiquetas) }} {{ count($etiquetas) === 1 ? 'pedido' : 'pedidos' }} en esta hoja</td>
                <td style="text-align: right">{{ $fecha }} · Hoja {{ $loop->iteration }} de {{ $loop->count }}</td>
            </tr>
        </table>
        <table class="hoja">
            @for ($fila = 0; $fila < 4; $fila++)
                <tr>
                    @for ($columna = 0; $columna < 2; $columna++)
                        @php($e = $etiquetas[$fila * 2 + $columna] ?? null)
                        <td class="celda {{ $e ? '' : 'vacia' }}">
                            @if ($e)
                                <div class="etiqueta">
                                    <table class="arriba">
                                        <tr>
                                            <td><div class="numero">#{{ $e['id'] }}</div></td>
                                            <td class="estado">
                                                <span class="chip {{ $e['alerta'] ? 'alerta' : '' }}">{{ $e['estado'] }}</span>
                                                <div class="telefono">{{ $e['telefono'] ? $e['telefono'].' · ' : '' }}Pedido del {{ $e['fecha'] }}</div>
                                            </td>
                                        </tr>
                                    </table>
                                    <div class="nombre">
                                        {{ $e['nombre'] }}
                                        @if ($e['sin_nombre_entrega'])<span class="sin">(nombre de WhatsApp)</span>@endif
                                    </div>
                                    @if ($e['punto'])
                                        <div class="punto"><div class="titulo">Punto de entrega</div>{{ $e['punto'] }}</div>
                                    @else
                                        <div class="punto falta">Todavía no eligió el punto de entrega</div>
                                    @endif
                                    <table class="items">
                                        @foreach ($e['lineas'] as $linea)
                                            <tr><td>{{ \Illuminate\Support\Str::limit($linea['texto'], 52) }}</td><td class="monto">{{ number_format($linea['monto'], 2) }}</td></tr>
                                        @endforeach
                                        @if ($e['mas'] > 0)
                                            <tr><td colspan="2">y {{ $e['mas'] }} {{ $e['mas'] === 1 ? 'producto' : 'productos' }} más</td></tr>
                                        @endif
                                        <tr class="total"><td>Total</td><td class="monto">{{ $e['total'] }}</td></tr>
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
