<?php

namespace App\Services\Chatbot;

use App\Models\Categoria;
use App\Models\Producto;
use App\Models\Venta;
use App\Models\WhatsappContacto;

/**
 * Read-only view of the jewelry catalog for the assistant. Prices and stock always come from here.
 */
class Catalogo
{
    public function buscar(string $consulta, ?float $precioMaximo = null, int $limite = 8): array
    {
        $palabras = collect(preg_split('/\s+/', mb_strtolower(trim($consulta))))
            ->filter(fn ($p) => mb_strlen($p) >= 2)
            ->take(6);

        $productos = Producto::query()
            ->with(['categoria', 'tags', 'variantes' => fn ($q) => $q->with('valores.atributo')])
            ->whereHas('variantes')
            ->when($palabras->isNotEmpty(), function ($q) use ($palabras) {
                $q->where(function ($q) use ($palabras) {
                    foreach ($palabras as $palabra) {
                        $like = '%'.$palabra.'%';
                        $q->orWhere('nombre', 'like', $like)
                            ->orWhere('descripcion', 'like', $like)
                            ->orWhereHas('categoria', fn ($c) => $c->where('categoria', 'like', $like))
                            ->orWhereHas('tags', fn ($t) => $t->where('descripcion', 'like', $like))
                            ->orWhereHas('variantes.valores', fn ($v) => $v->where('valor', 'like', $like));
                    }
                });
            })
            ->when($precioMaximo, fn ($q) => $q->whereHas('variantes', fn ($v) => $v->where('precio', '<=', $precioMaximo)))
            ->limit(40)
            ->get();

        // Rank by how many search words each product matches.
        $productos = $productos->sortByDesc(function (Producto $p) use ($palabras) {
            $texto = mb_strtolower($p->nombre.' '.$p->descripcion.' '.($p->categoria->categoria ?? '').' '.$p->tags->pluck('descripcion')->implode(' '));

            return $palabras->filter(fn ($w) => str_contains($texto, $w))->count();
        })->take($limite);

        return [
            'moneda' => config('chatbot.moneda'),
            'resultados' => $productos->values()->map(fn (Producto $p) => $this->ficha($p))->all(),
        ];
    }

    public function categorias(): array
    {
        return Categoria::query()->orderBy('orden')->pluck('categoria')->all();
    }

    public function pedidosDe(WhatsappContacto $contacto): array
    {
        return $contacto->ventas()->with('detallesVentas')->latest('id')->limit(5)->get()
            ->map(fn (Venta $v) => [
                'pedido' => $v->id,
                'estado' => $v->estado,
                'total' => (float) $v->monto_total,
                'qr_enviado' => (bool) $v->id_qr,
                'fecha' => $v->created_at?->toDateString(),
                'productos' => $v->detallesVentas->count(),
            ])->all();
    }

    private function ficha(Producto $p): array
    {
        return [
            'producto' => $p->nombre,
            'categoria' => $p->categoria->categoria ?? null,
            'descripcion' => mb_strimwidth(strip_tags((string) $p->descripcion), 0, 300, '…'),
            'enlace' => $p->url,
            'variantes' => $p->variantes->map(fn ($v) => [
                'id_variante' => $v->id,
                'opciones' => $v->valores->map(fn ($val) => ($val->atributo->nombre ?? '').': '.$val->valor)->implode(', ') ?: null,
                'precio' => (float) $v->precio,
                'stock' => (int) $v->stock,
            ])->values()->all(),
        ];
    }
}
