<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Cliente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Photo uploads for assistants: signed link + curl, and the panel page for MCP credentials. */
class McpImagenesTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $admin;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->admin = Cliente::factory()->create(['role' => 'admin']);
        $this->token = $this->admin->createToken('test', ['mcp:read', 'mcp:write'], now()->addDay())->plainTextToken;
    }

    private function tool(string $name, array $args = [], ?string $token = null): array
    {
        $r = $this->withToken($token ?? $this->token)->postJson('/mcp/catalogo', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args ?: (object) []],
        ])->assertOk();
        $this->assertFalse($r->json('result.isError'), $r->getContent());

        return $r->json('result.structuredContent');
    }

    /** Relative upload URL from the tool, as curl would use it. */
    private function enlace(): string
    {
        $url = $this->tool('imagenes_preparar_subida')['url_subida'];
        $this->assertStringStartsWith(url('/mcp/catalogo/imagenes?'), $url);

        return substr($url, strlen(url('')));
    }

    private function subir(string $enlace, array $archivos)
    {
        // A real curl upload has no Bearer header and no cookies.
        $this->flushHeaders();

        return $this->call('POST', $enlace, [], [], ['imagenes' => $archivos], ['HTTP_ACCEPT' => 'application/json']);
    }

    public function test_subir_varias_fotos_con_el_enlace_y_usarlas_en_un_producto(): void
    {
        $tool = $this->tool('imagenes_preparar_subida');
        $this->assertStringContainsString('curl.exe -sS -F "imagenes[]=@', $tool['comando_windows']);
        $this->assertSame(10, $tool['max_archivos_por_envio']);

        $r = $this->subir($this->enlace(), [
            UploadedFile::fake()->image('anillo luna.png', 2400, 2400),
            UploadedFile::fake()->image('collar.jpg', 800, 1000),
        ])->assertOk();

        $this->assertSame(['anillo luna.png', 'collar.jpg'], array_column($r->json('imagenes'), 'archivo'));
        foreach ($r->json('imagenes.*.url') as $url) {
            $this->assertMatchesRegularExpression('~^/storage/catalogo/[A-Za-z0-9]{40}\.webp$~', $url);
            $ruta = substr($url, strlen('/storage/'));
            Storage::disk('public')->assertExists($ruta);
            [$ancho, $alto] = getimagesizefromstring(Storage::disk('public')->get($ruta));
            $this->assertLessThanOrEqual(1600, max($ancho, $alto));
        }
        $this->assertDatabaseCount('mcp_audit_logs', 2);
        $this->assertDatabaseHas('mcp_audit_logs', ['herramienta' => 'imagenes_subir', 'cliente_id' => $this->admin->id]);

        $categoria = Categoria::create(['categoria' => 'Anillos']);
        $producto = $this->tool('productos_crear', ['datos' => ['nombre' => 'Anillo Luna', 'id_categoria' => $categoria->id, 'variantes' => [[
            'sku' => 'LUNA-01', 'precio' => 150, 'stock' => 2, 'valores' => [],
            'imagenes' => [['url' => $r->json('imagenes.0.url'), 'alt' => 'Anillo Luna']],
        ]]]])['datos'];
        $this->assertSame($r->json('imagenes.0.url'), $producto['variantes'][0]['imagenes'][0]['url']);
    }

    public function test_una_sola_foto_tambien_llega_como_imagen(): void
    {
        $this->flushHeaders();
        $this->call('POST', $this->enlace(), [], [], ['imagen' => UploadedFile::fake()->image('a.webp')], ['HTTP_ACCEPT' => 'application/json'])
            ->assertOk()->assertJsonCount(1, 'imagenes');
    }

    public function test_enlace_alterado_vencido_o_de_credencial_revocada_se_rechaza(): void
    {
        $enlace = $this->enlace();
        $foto = fn () => [UploadedFile::fake()->image('a.jpg')];

        $otro = $this->admin->createToken('otro', ['mcp:read', 'mcp:write'])->accessToken;
        $this->subir(preg_replace('/credencial=\d+/', 'credencial='.$otro->id, $enlace), $foto())->assertForbidden();
        $this->subir('/mcp/catalogo/imagenes?credencial=1', $foto())->assertForbidden();

        $this->travel(31)->minutes();
        $this->subir($enlace, $foto())->assertForbidden()->assertJsonPath('message', fn ($m) => str_contains($m, 'expiró'));
        $this->travelBack();

        $enlace = $this->enlace();
        $this->admin->tokens()->where('name', 'test')->delete();
        $this->subir($enlace, $foto())->assertForbidden()->assertJsonPath('message', fn ($m) => str_contains($m, 'revocada'));

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertDatabaseCount('mcp_audit_logs', 0);
    }

    public function test_archivos_invalidos_no_se_suben(): void
    {
        $enlace = $this->enlace();

        $this->subir($enlace, [])->assertStatus(422)->assertJsonPath('errores.0', fn ($m) => str_contains($m, 'imagenes[]'));
        $this->subir($enlace, [UploadedFile::fake()->image('ok.jpg'), UploadedFile::fake()->create('virus.exe', 10)])
            ->assertStatus(422)->assertJsonPath('errores.0', 'El archivo 2 no es una imagen.');
        $this->subir($enlace, [UploadedFile::fake()->image('grande.jpg')->size(11000)])->assertStatus(422);
        $this->subir($enlace, array_map(fn ($i) => UploadedFile::fake()->image("f$i.jpg"), range(1, 11)))
            ->assertStatus(422)->assertJsonPath('errores.0', 'Envía hasta 10 fotos por vez.');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_imagenes_crear_en_base64_tambien_guarda_webp(): void
    {
        $png = base64_encode(file_get_contents(base_path('public/images/favicon.png')));
        $url = $this->tool('imagenes_crear', ['datos' => ['base64' => $png]])['url'];
        $this->assertStringEndsWith('.webp', $url);
        Storage::disk('public')->assertExists(substr($url, strlen('/storage/')));
    }

    public function test_panel_crea_muestra_una_vez_y_revoca_credenciales(): void
    {
        $this->actingAs($this->admin)->get('/admin/mcp')->assertRedirect('/confirm-password');
        $this->actingAs(Cliente::factory()->create())->get('/admin/mcp')->assertRedirect('/');

        $sesion = ['auth.password_confirmed_at' => time()];
        $this->actingAs($this->admin)->withSession($sesion)->get('/admin/mcp')->assertInertia(fn ($p) => $p
            ->component('Admin/Mcp')->where('urlMcp', url('/mcp/catalogo'))->has('credenciales', 1)->where('credenciales.0.nombre', 'test'));

        $r = $this->actingAs($this->admin)->withSession($sesion)->from('/admin/mcp')->post('/admin/mcp', [
            'nombre' => 'antigravity', 'dias' => 90, 'acceso' => 'escritura', 'eliminar' => true, 'usuarios' => false,
        ])->assertRedirect('/admin/mcp');
        $nueva = $r->getSession()->get('mcp_nueva');
        $creada = $this->admin->tokens()->where('name', 'antigravity')->firstOrFail();
        $this->assertSame(['mcp:read', 'mcp:write', 'mcp:delete'], $creada->abilities);
        $this->assertEqualsWithDelta(now()->addDays(90)->timestamp, $creada->expires_at->timestamp, 5);
        $this->assertSame($creada->id, $nueva['id']);

        // The new credential works against the MCP server.
        $this->assertArrayHasKey('url_subida', $this->tool('imagenes_preparar_subida', token: $nueva['token']));

        $this->actingAs($this->admin)->withSession($sesion)->post('/admin/mcp', ['nombre' => 'lectura', 'dias' => 7, 'acceso' => 'lectura', 'eliminar' => true]);
        $this->assertSame(['mcp:read'], $this->admin->tokens()->where('name', 'lectura')->firstOrFail()->abilities);
        $this->actingAs($this->admin)->withSession($sesion)->post('/admin/mcp', ['nombre' => '', 'dias' => 0, 'acceso' => 'todo'])
            ->assertSessionHasErrors(['nombre', 'dias', 'acceso']);

        // Only your own credentials can be revoked.
        $ajeno = Cliente::factory()->create(['role' => 'admin'])->createToken('ajeno', ['mcp:read'])->accessToken;
        $this->actingAs($this->admin)->withSession($sesion)->delete("/admin/mcp/{$ajeno->id}")->assertNotFound();
        $this->actingAs($this->admin)->withSession($sesion)->delete("/admin/mcp/{$creada->id}")->assertSessionHasNoErrors();
        $this->assertModelMissing($creada);
        $this->assertModelExists($ajeno);
    }
}
