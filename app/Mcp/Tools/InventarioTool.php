<?php

namespace App\Mcp\Tools;

use App\Mcp\CatalogoSchema;
use App\Mcp\McpAccess;
use App\Models\Categoria;
use App\Models\Producto;
use App\Models\Variante;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * The whole inventory in a short form, with what each product is missing (photos, description,
 * price, stock), so an assistant can see what to complete without reading every product in full.
 */
class InventarioTool extends Tool
{
    protected string $name = 'inventario_revisar';

    protected string $title = 'Revisar el inventario';

    protected string $description = 'Resumen corto de todos los productos con sus variantes (precio, stock, valores y cuántas fotos tienen) '
        .'y la lista "falta" de cada uno: fotos, descripción, precio o stock. Úsalo primero para saber qué completar, '
        .'y otra vez al final para comprobar que no quedó nada pendiente. Por defecto muestra solo los incompletos.';

    public function shouldRegister(): bool
    {
        try {
            app(McpAccess::class)->authorize('mcp:read');

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    private function esquema(): array
    {
        return CatalogoSchema::object([
            'solo_incompletos' => ['type' => 'boolean', 'description' => 'true (por defecto): solo productos a los que les falta algo. false: todos.'],
            'search' => ['type' => 'string', 'maxLength' => 150, 'description' => 'Parte del nombre del producto.'],
            'id_categoria' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Solo esta categoría y sus subcategorías.'],
            'page' => ['type' => 'integer', 'minimum' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Por defecto 50.'],
        ]);
    }

    public function toArray(): array
    {
        return [...parent::toArray(), 'inputSchema' => $this->esquema(), 'annotations' => [
            'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false,
        ]];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        try {
            app(McpAccess::class)->authorize('mcp:read');
            $args = $request->all();
            if (array_diff(array_keys($args), array_keys($this->esquema()['properties']))) {
                throw ValidationException::withMessages(['argumentos' => 'Hay argumentos desconocidos.']);
            }
            Validator::make($args, [
                'solo_incompletos' => 'sometimes|boolean', 'search' => 'sometimes|string|max:150',
                'id_categoria' => 'sometimes|integer|min:1', 'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100',
            ])->validate();
        } catch (AuthorizationException) {
            return Response::error('Acceso denegado: credencial vencida, revocada o sin permiso.');
        } catch (ValidationException $e) {
            return Response::error(json_encode(['mensaje' => 'Datos inválidos.', 'errores' => $e->errors()], JSON_UNESCAPED_UNICODE));
        }

        $consulta = Producto::with(['categoria', 'variantes.valores.atributo'])->orderBy('id');
        if (filled($args['search'] ?? null)) {
            $consulta->where('nombre', 'like', '%'.$args['search'].'%');
        }
        if (isset($args['id_categoria'])) {
            $consulta->whereIn('id_categoria', Categoria::idsConDescendientes((int) $args['id_categoria']));
        }
        $productos = $consulta->get();
        $fotos = \App\Models\VarianteImagen::whereIn('id_variante', $productos->flatMap->variantes->pluck('id'))
            ->selectRaw('id_variante, count(*) as n')->groupBy('id_variante')->pluck('n', 'id_variante');
        $rutas = [];
        $ruta = function (?Categoria $c) use (&$rutas): ?string {
            if (! $c) {
                return null;
            }

            return $rutas[$c->id] ??= collect($c->ruta())->pluck('categoria')->implode(' > ');
        };

        $filas = $productos->map(function (Producto $p) use ($fotos, $ruta) {
            $variantes = $p->variantes->map(fn (Variante $v) => [
                'id' => $v->id,
                'sku' => $v->sku,
                'precio' => (float) $v->precio,
                'stock' => (int) $v->stock,
                'valores' => $v->valores->map(fn ($valor) => ($valor->atributo?->nombre ?? 'Atributo').': '.$valor->valor)->implode(', ') ?: null,
                'fotos' => (int) ($fotos[$v->id] ?? 0),
            ])->values();

            $falta = array_values(array_filter([
                $variantes->isEmpty() ? 'variantes (no tiene ninguna: no se puede comprar)' : null,
                $variantes->contains(fn ($v) => $v['fotos'] === 0) ? 'fotos ('.$variantes->where('fotos', 0)->count().' variante(s) sin foto)' : null,
                blank($p->descripcion) ? 'descripción' : null,
                $variantes->contains(fn ($v) => $v['precio'] <= 0) ? 'precio (hay variantes en 0)' : null,
                $variantes->isNotEmpty() && $variantes->every(fn ($v) => $v['stock'] === 0) ? 'stock (todo en 0: ¿agotado o falta contarlo?)' : null,
            ]));

            return [
                'id' => $p->id,
                'nombre' => $p->nombre,
                'categoria' => $ruta($p->categoria),
                'descripcion' => filled($p->descripcion) ? mb_strimwidth($p->descripcion, 0, 80, '…') : null,
                'url' => $p->url,
                'variantes' => $variantes->all(),
                'falta' => $falta,
            ];
        });

        $incompletos = $filas->filter(fn ($f) => $f['falta'] !== []);
        $lista = ($args['solo_incompletos'] ?? true) ? $incompletos->values() : $filas->values();
        $porPagina = (int) ($args['per_page'] ?? 50);
        $pagina = (int) ($args['page'] ?? 1);

        return Response::structured([
            'resumen' => [
                'productos' => $filas->count(),
                'completos' => $filas->count() - $incompletos->count(),
                'incompletos' => $incompletos->count(),
                'sin_fotos' => $filas->filter(fn ($f) => collect($f['variantes'])->contains('fotos', 0))->count(),
                'sin_descripcion' => $filas->whereNull('descripcion')->count(),
                'variantes_sin_stock' => $filas->sum(fn ($f) => collect($f['variantes'])->where('stock', 0)->count()),
            ],
            'productos' => $lista->forPage($pagina, $porPagina)->values()->all(),
            'pagina' => $pagina,
            'ultima_pagina' => max(1, (int) ceil($lista->count() / $porPagina)),
        ]);
    }
}
