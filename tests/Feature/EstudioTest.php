<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Models\Cliente;
use App\Models\EstudioAccion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EstudioTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['services.gemini.key' => 'clave-de-prueba', 'services.gemini.modelo' => 'gemini-2.5-flash-image']);
    }

    private function admin(): Cliente
    {
        $admin = Cliente::factory()->create();
        $admin->role = 'admin';
        $admin->save();

        return $admin;
    }

    private function geminiDevuelveImagen(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [
                ['text' => 'Aquí está tu imagen.'],
                ['inlineData' => ['mimeType' => 'image/png', 'data' => self::PNG]],
            ]], 'finishReason' => 'STOP']],
        ])]);
    }

    private function accion(string $titulo): EstudioAccion
    {
        return EstudioAccion::where('titulo', $titulo)->firstOrFail();
    }

    public function test_la_migracion_crea_los_botones_de_ejemplo(): void
    {
        $this->assertSame(['Fondo blanco', 'Dentro de otra imagen', 'Juntar en una foto'], EstudioAccion::orderBy('orden')->pluck('titulo')->all());
        $this->assertSame('plantilla', $this->accion('Dentro de otra imagen')->tipo);
    }

    public function test_solo_admins_entran_al_estudio(): void
    {
        $this->get('/admin/estudio')->assertRedirect('/login');
        $this->actingAs(Cliente::factory()->create())->get('/admin/estudio')->assertRedirect('/');
        $this->actingAs($this->admin())->get('/admin/estudio')->assertOk();
    }

    public function test_la_pagina_muestra_botones_activos_e_imagenes(): void
    {
        $this->accion('Juntar en una foto')->update(['activo' => false]);
        Storage::disk('public')->put('estudio/20261213-120000-fondo-blanco-abc123.png', 'x');

        $this->actingAs($this->admin())->get('/admin/estudio')->assertInertia(fn ($p) => $p
            ->component('Admin/Estudio')
            ->has('acciones', 2)
            ->where('acciones.0.titulo', 'Fondo blanco')
            ->where('configurado', true)
            ->has('generadas', 1)
            ->where('generadas.0.url', '/storage/estudio/20261213-120000-fondo-blanco-abc123.png'));
    }

    public function test_fondo_blanco_envia_la_foto_y_el_prompt_guardado(): void
    {
        $this->geminiDevuelveImagen();
        $accion = $this->accion('Fondo blanco');
        $accion->update(['prompt' => 'PROMPT GUARDADO DE PRUEBA']);

        $respuesta = $this->actingAs($this->admin())->post('/admin/estudio/generar', [
            'accion_id' => $accion->id,
            'imagenes' => [UploadedFile::fake()->image('anillo.jpg', 400, 400)],
        ])->assertOk()->assertJsonPath('texto', 'Aquí está tu imagen.');

        $nombre = $respuesta->json('imagen.nombre');
        $this->assertMatchesRegularExpression('/^\d{8}-\d{6}-fondo-blanco-[a-z0-9]{6}\.png$/', $nombre);
        Storage::disk('public')->assertExists('estudio/'.$nombre);
        $this->assertSame(base64_decode(self::PNG), Storage::disk('public')->get('estudio/'.$nombre));

        Http::assertSent(function (PeticionHttp $peticion) {
            $parts = $peticion['contents'][0]['parts'];

            return $peticion->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash-image:generateContent'
                && $peticion->hasHeader('x-goog-api-key', 'clave-de-prueba')
                && count($parts) === 2
                && $parts[0]['inlineData']['mimeType'] === 'image/jpeg'
                && strlen($parts[0]['inlineData']['data']) > 100
                && $parts[1]['text'] === 'PROMPT GUARDADO DE PRUEBA'
                && $peticion['generationConfig']['imageConfig']['aspectRatio'] === '1:1'
                && $peticion['generationConfig']['responseModalities'] === ['TEXT', 'IMAGE'];
        });
    }

    public function test_boton_individual_acepta_una_foto_por_pedido(): void
    {
        Http::fake();

        $this->actingAs($this->admin())->postJson('/admin/estudio/generar', [
            'accion_id' => $this->accion('Fondo blanco')->id,
            'imagenes' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')],
        ])->assertStatus(422)->assertJsonValidationErrors('imagenes');

        Http::assertNothingSent();
    }

    public function test_plantilla_exige_plantilla_y_envia_las_imagenes_en_orden(): void
    {
        $admin = $this->admin();
        $accion = $this->accion('Dentro de otra imagen');

        $this->actingAs($admin)->postJson('/admin/estudio/generar', [
            'accion_id' => $accion->id,
            'imagenes' => [UploadedFile::fake()->image('real.jpg')],
        ])->assertStatus(422)->assertJsonValidationErrors(['plantilla' => 'Sube la imagen plantilla.']);

        $this->geminiDevuelveImagen();
        $this->actingAs($admin)->post('/admin/estudio/generar', [
            'accion_id' => $accion->id,
            'plantilla' => UploadedFile::fake()->image('plantilla.png'),
            'imagenes' => [UploadedFile::fake()->image('real1.jpg'), UploadedFile::fake()->image('real2.webp')],
        ])->assertOk();

        Http::assertSent(function (PeticionHttp $peticion) use ($accion) {
            $p = $peticion['contents'][0]['parts'];

            return count($p) === 7
                && str_starts_with($p[0]['text'], 'Imagen PLANTILLA')
                && $p[1]['inlineData']['mimeType'] === 'image/png'
                && $p[2]['text'] === 'Imagen de PRODUCTO REAL 1:'
                && $p[3]['inlineData']['mimeType'] === 'image/jpeg'
                && $p[4]['text'] === 'Imagen de PRODUCTO REAL 2:'
                && $p[5]['inlineData']['mimeType'] === 'image/webp'
                && $p[6]['text'] === $accion->prompt
                && ! isset($peticion['generationConfig']['imageConfig']);
        });
    }

    public function test_errores_de_gemini_se_explican(): void
    {
        $admin = $this->admin();
        $datos = fn () => ['accion_id' => $this->accion('Fondo blanco')->id, 'imagenes' => [UploadedFile::fake()->image('a.jpg')]];

        Http::fake(['*' => Http::response(['error' => ['message' => 'API key not valid. Please pass a valid API key.']], 400)]);
        $this->actingAs($admin)->postJson('/admin/estudio/generar', $datos())
            ->assertStatus(502)->assertJsonPath('message', fn ($m) => str_starts_with($m, 'La clave de Gemini no es válida.'));

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'IMAGE_SAFETY', 'content' => ['parts' => []]]]])]);
        $this->actingAs($admin)->postJson('/admin/estudio/generar', $datos())
            ->assertStatus(502)->assertJsonPath('message', fn ($m) => str_contains($m, 'filtro de seguridad'));

        Storage::disk('public')->assertDirectoryEmpty('estudio');
    }

    public function test_sin_clave_no_se_llama_a_gemini(): void
    {
        config(['services.gemini.key' => null]);
        Http::fake();

        $this->actingAs($this->admin())->postJson('/admin/estudio/generar', [
            'accion_id' => $this->accion('Fondo blanco')->id,
            'imagenes' => [UploadedFile::fake()->image('a.jpg')],
        ])->assertStatus(502)->assertJsonPath('message', 'Falta la clave de Gemini. Pégala en "Botones y ajustes".');

        Http::assertNothingSent();
    }

    public function test_clave_y_modelo_guardados_desde_el_panel(): void
    {
        config(['services.gemini.key' => null]);
        $admin = $this->admin();

        $this->actingAs($admin)->put('/admin/estudio/ajustes', ['clave' => ' AIzaPanel1234 ', 'modelo' => 'gemini-3-pro-image-preview'])
            ->assertSessionHasNoErrors();

        $guardada = Ajuste::get('gemini_api_key');
        $this->assertNotSame('AIzaPanel1234', $guardada); // encrypted at rest
        $this->assertSame('AIzaPanel1234', Crypt::decryptString($guardada));

        $this->actingAs($admin)->get('/admin/estudio/botones')->assertInertia(fn ($p) => $p
            ->component('Admin/EstudioAcciones')
            ->has('acciones', 3)
            ->where('ajustes.origenClave', 'panel')
            ->where('ajustes.claveTermina', '1234')
            ->where('ajustes.modelo', 'gemini-3-pro-image-preview')
            ->missing('ajustes.clave'));

        $this->geminiDevuelveImagen();
        $this->actingAs($admin)->post('/admin/estudio/generar', [
            'accion_id' => $this->accion('Fondo blanco')->id,
            'imagenes' => [UploadedFile::fake()->image('a.jpg')],
        ])->assertOk();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/models/gemini-3-pro-image-preview:generateContent') && $r->hasHeader('x-goog-api-key', 'AIzaPanel1234'));

        // An empty key field keeps the saved key; the checkbox removes it.
        $this->actingAs($admin)->put('/admin/estudio/ajustes', ['clave' => '', 'modelo' => ''])->assertSessionHasNoErrors();
        $this->assertSame('AIzaPanel1234', Crypt::decryptString(Ajuste::get('gemini_api_key')));
        $this->actingAs($admin)->put('/admin/estudio/ajustes', ['borrar_clave' => true])->assertSessionHasNoErrors();
        $this->assertNull(Ajuste::get('gemini_api_key'));

        $this->actingAs($admin)->put('/admin/estudio/ajustes', ['modelo' => 'modelo con espacios'])->assertSessionHasErrors('modelo');
    }

    public function test_editar_crear_y_eliminar_botones(): void
    {
        $admin = $this->admin();
        $accion = $this->accion('Fondo blanco');

        $this->actingAs($admin)->put("/admin/estudio/botones/{$accion->id}", [
            'titulo' => 'Fondo blanco puro',
            'descripcion' => '',
            'prompt' => 'Nuevo prompt',
            'tipo' => 'individual',
            'proporcion' => '4:5',
            'orden' => 5,
            'activo' => true,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('estudio_acciones', ['id' => $accion->id, 'titulo' => 'Fondo blanco puro', 'prompt' => 'Nuevo prompt', 'proporcion' => '4:5', 'orden' => 5]);

        $this->actingAs($admin)->post('/admin/estudio/botones', [
            'titulo' => 'Sobre terciopelo', 'prompt' => 'Pon la joya sobre terciopelo vino', 'tipo' => 'individual', 'activo' => true,
        ])->assertSessionHasNoErrors();
        $nuevo = $this->accion('Sobre terciopelo');
        $this->assertSame(6, $nuevo->orden);
        $this->assertNull($nuevo->proporcion);

        $this->actingAs($admin)->post('/admin/estudio/botones', ['titulo' => '', 'prompt' => '', 'tipo' => 'otro', 'proporcion' => '7:3'])
            ->assertSessionHasErrors(['titulo', 'prompt', 'tipo', 'proporcion']);

        $this->actingAs($admin)->delete("/admin/estudio/botones/{$nuevo->id}")->assertSessionHasNoErrors();
        $this->assertModelMissing($nuevo);

        // A hidden button can't be used.
        $accion->update(['activo' => false]);
        $this->actingAs($admin)->postJson('/admin/estudio/generar', ['accion_id' => $accion->id, 'imagenes' => [UploadedFile::fake()->image('a.jpg')]])->assertNotFound();
    }

    public function test_probar_conexion_lista_modelos_de_imagen(): void
    {
        Http::fake(['*' => Http::response(['models' => [
            ['name' => 'models/gemini-2.5-flash', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/gemini-2.5-flash-image', 'supportedGenerationMethods' => ['generateContent', 'countTokens']],
            ['name' => 'models/imagen-4.0-generate-001', 'supportedGenerationMethods' => ['predict']],
        ]])]);

        $this->actingAs($this->admin())->postJson('/admin/estudio/probar')
            ->assertOk()
            ->assertJson(['ok' => true, 'modelos' => ['gemini-2.5-flash-image'], 'modeloDisponible' => true]);
    }

    public function test_eliminar_imagen_generada_sin_salir_de_la_carpeta(): void
    {
        $admin = $this->admin();
        Storage::disk('public')->put('estudio/a.png', 'x');
        Storage::disk('public')->put('secreto.png', 'x');

        $this->actingAs($admin)->deleteJson('/admin/estudio/imagenes/a.png')->assertOk();
        Storage::disk('public')->assertMissing('estudio/a.png');

        $this->actingAs($admin)->deleteJson('/admin/estudio/imagenes/..%2Fsecreto.png')->assertNotFound();
        Storage::disk('public')->assertExists('secreto.png');
    }
}
