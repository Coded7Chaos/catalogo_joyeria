<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\Variante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The board needs the shape of each photo to fit them together without gaps. */
class CatalogoFotosTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_catalogo_envia_la_proporcion_de_cada_foto(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('catalogo/alta.jpg', UploadedFile::fake()->image('alta.jpg', 600, 800)->getContent());

        $fotos = [
            '/storage/catalogo/alta.jpg' => 1.3333,
            '/storage/catalogo/no-existe.jpg' => null,
            'https://example.com/foto.jpg' => null,
        ];
        $esperado = [];
        foreach ($fotos as $url => $proporcion) {
            $producto = Producto::factory()->create();
            Variante::factory()->create(['id_producto' => $producto->id, 'stock' => 3, 'url_foto' => $url]);
            $esperado[$producto->id] = $proporcion;
        }

        foreach (['/', '/catalogo'] as $ruta) {
            $productos = $this->get($ruta)->assertOk()->viewData('page')['props']['productos']['data'];
            $this->assertEquals($esperado, collect($productos)->pluck('foto_proporcion', 'id')->sortKeys()->all());
        }
    }
}
