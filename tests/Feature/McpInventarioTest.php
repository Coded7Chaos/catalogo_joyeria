<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Variante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Completing the inventory through MCP: what is missing, adding photos and the step-by-step prompt. */
class McpInventarioTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = Cliente::factory()->create(['role' => 'admin']);
        $this->token = $admin->createToken('test', ['mcp:read', 'mcp:write'], now()->addDay())->plainTextToken;
    }

    private function rpc(string $method, array $params, ?string $token = null)
    {
        return $this->withToken($token ?? $this->token)->postJson('/mcp/catalogo', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])->assertOk();
    }

    private function tool(string $name, array $args = [], bool $error = false): array
    {
        $r = $this->rpc('tools/call', ['name' => $name, 'arguments' => $args ?: (object) []]);
        $this->assertSame($error, $r->json('result.isError'), $r->getContent());

        return $error ? ['texto' => $r->json('result.content.0.text')] : $r->json('result.structuredContent');
    }

    private function producto(string $nombre, Categoria $categoria, array $variantes, ?string $descripcion = 'Acero 316L'): Producto
    {
        $producto = Producto::create(['nombre' => $nombre, 'id_categoria' => $categoria->id, 'descripcion' => $descripcion]);
        foreach ($variantes as [$precio, $stock, $fotos]) {
            $variante = Variante::create(['id_producto' => $producto->id, 'precio' => $precio, 'stock' => $stock]);
            $variante->guardarImagenes(array_map(fn ($n) => ['url' => "/storage/catalogo/{$producto->id}-{$n}.webp"], $fotos > 0 ? range(1, $fotos) : []));
        }

        return $producto;
    }

    public function test_the_inventory_says_what_each_product_is_missing(): void
    {
        $joyeria = Categoria::create(['categoria' => 'Joyería']);
        $aretes = Categoria::create(['categoria' => 'Aretes', 'parent_id' => $joyeria->id]);
        $otros = Categoria::create(['categoria' => 'Bolsos']);
        $completo = $this->producto('Aretes Luna', $aretes, [[35, 4, 2]]);
        $sinFoto = $this->producto('Aretes Sol', $aretes, [[30, 2, 1], [30, 0, 0]], null);
        $agotado = $this->producto('Bolso rojo', $otros, [[0, 0, 1]]);
        Producto::create(['nombre' => 'Collar sin variantes', 'id_categoria' => $otros->id, 'descripcion' => 'x']);

        $r = $this->tool('inventario_revisar');

        $this->assertSame(['productos' => 4, 'completos' => 1, 'incompletos' => 3, 'sin_fotos' => 1, 'sin_descripcion' => 1, 'variantes_sin_stock' => 2], $r['resumen']);
        $this->assertNotContains($completo->id, array_column($r['productos'], 'id'));
        $fila = collect($r['productos'])->firstWhere('id', $sinFoto->id);
        $this->assertSame('Joyería > Aretes', $fila['categoria']);
        $this->assertSame(['fotos (1 variante(s) sin foto)', 'descripción'], $fila['falta']);
        $this->assertSame([1, 0], array_column($fila['variantes'], 'fotos'));
        $this->assertSame(['precio (hay variantes en 0)', 'stock (todo en 0: ¿agotado o falta contarlo?)'], collect($r['productos'])->firstWhere('id', $agotado->id)['falta']);
        $this->assertSame(['variantes (no tiene ninguna: no se puede comprar)'], collect($r['productos'])->firstWhere('nombre', 'Collar sin variantes')['falta']);

        // All of them, one category with its subcategories, a name, and pages.
        $this->assertCount(4, $this->tool('inventario_revisar', ['solo_incompletos' => false])['productos']);
        $this->assertSame([$sinFoto->id], array_column($this->tool('inventario_revisar', ['id_categoria' => $joyeria->id])['productos'], 'id'));
        $this->assertSame([$sinFoto->id], array_column($this->tool('inventario_revisar', ['search' => 'Sol'])['productos'], 'id'));
        $pagina = $this->tool('inventario_revisar', ['per_page' => 2, 'page' => 2]);
        $this->assertSame([2, 2], [$pagina['pagina'], $pagina['ultima_pagina']]);
        $this->assertCount(1, $pagina['productos']);

        $this->assertStringContainsString('argumentos', $this->tool('inventario_revisar', ['borrar' => true], error: true)['texto']);

        // A read-only credential can use it too.
        $lectura = Cliente::factory()->create(['role' => 'admin'])->createToken('lectura', ['mcp:read'], now()->addDay())->plainTextToken;
        $this->assertFalse($this->rpc('tools/call', ['name' => 'inventario_revisar', 'arguments' => (object) []], $lectura)->json('result.isError'));
    }

    public function test_photos_can_be_added_without_losing_the_gallery(): void
    {
        $producto = $this->producto('Anillo', Categoria::create(['categoria' => 'Anillos']), [[40, 3, 2]]);
        $variante = $producto->variantes()->first();
        [$primera, $segunda] = $variante->imagenes->pluck('url')->all();

        $r = $this->tool('variantes_actualizar', ['id' => $variante->id, 'datos' => ['imagenes_agregar' => [
            ['url' => $segunda, 'alt' => 'repetida'], ['url' => '/storage/catalogo/nueva.webp', 'alt' => 'Anillo de lado'],
        ]]]);
        $this->assertSame([$primera, $segunda, '/storage/catalogo/nueva.webp'], array_column($r['datos']['imagenes'], 'url'));
        $this->assertSame($primera, $variante->fresh()->url_foto);

        // Also from the product, for one of its variants.
        $this->tool('productos_actualizar', ['id' => $producto->id, 'datos' => ['variantes_update' => [
            ['id' => $variante->id, 'stock' => 5, 'imagenes_agregar' => [['url' => 'https://cdn.example.com/otra.webp']]],
        ]]]);
        $this->assertSame(4, $variante->imagenes()->count());
        $this->assertSame(5, $variante->fresh()->stock);

        // Not both at once, at most 12, and only when editing.
        $this->assertStringContainsString('no las dos a la vez', $this->tool('variantes_actualizar', ['id' => $variante->id, 'datos' => [
            'imagenes' => [['url' => $primera]], 'imagenes_agregar' => [['url' => '/storage/catalogo/x.webp']],
        ]], error: true)['texto']);
        $muchas = array_map(fn ($n) => ['url' => "/storage/catalogo/extra-{$n}.webp"], range(1, 9));
        $this->assertStringContainsString('hasta 12 fotos', $this->tool('variantes_actualizar', ['id' => $variante->id, 'datos' => ['imagenes_agregar' => $muchas]], error: true)['texto']);
        $this->assertSame(4, $variante->imagenes()->count());
        $this->tool('variantes_crear', ['datos' => ['id_producto' => $producto->id, 'precio' => 1, 'stock' => 1, 'imagenes_agregar' => [['url' => '/storage/catalogo/y.webp']]]], error: true);
    }

    public function test_the_prompt_guides_the_whole_job(): void
    {
        $this->assertSame('completar_inventario', $this->rpc('prompts/list', [])->json('result.prompts.0.name'));

        $texto = $this->rpc('prompts/get', ['name' => 'completar_inventario', 'arguments' => ['carpeta_fotos' => 'C:\\Fotos\\Aretes', 'indicaciones' => 'carga los aretes nuevos']])
            ->json('result.messages.0.content.text');

        $this->assertStringContainsString('inventario_revisar', $texto);
        $this->assertStringContainsString('C:\\Fotos\\Aretes', $texto);
        $this->assertStringContainsString('imagenes_agregar', $texto);
        $this->assertStringContainsString('Nunca inventes precios', $texto);
        $this->assertStringContainsString('carga los aretes nuevos', $texto);
    }
}
