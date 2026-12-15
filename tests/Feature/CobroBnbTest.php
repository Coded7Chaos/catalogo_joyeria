<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\QrCobro;
use App\Models\Variante;
use App\Models\Venta;
use App\Models\WhatsappContacto;
use App\Services\Chatbot\ClienteClaude;
use App\Services\Chatbot\Pedidos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** BNB's QR Simple API, simulated: nothing here calls BNB, Meta or Claude. */
class CobroBnbTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = "\x89PNG\r\n\x1a\nqr-de-prueba";

    private ClaudeSimulado $claude;

    private Variante $anillo;

    /** What BNB answers to getQRStatusAsync. */
    private int $estadoBnb = 1;

    private bool $bnbFalla = false;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'chatbot.whatsapp.token' => 'token-de-prueba',
            'chatbot.whatsapp.phone_number_id' => '123456',
            'chatbot.whatsapp.app_secret' => 'secreto-app',
            'chatbot.claude.api_key' => 'clave-de-prueba',
            'chatbot.activo' => true,
            'chatbot.bnb.account_id' => 'cuenta-prueba',
            'chatbot.bnb.authorization_id' => 'autorizacion-prueba',
            'chatbot.bnb.clave_notificacion' => 'clave-secreta-del-aviso',
            'chatbot.bnb.dias_vigencia' => 1,
        ]);
        Cache::flush();
        Storage::fake('public');
        $this->withoutVite();

        Http::fake([
            'test.bnb.com.bo/ClientAuthentication.API/api/v1/auth/token' => Http::response(['success' => true, 'message' => 'token-bnb']),
            'test.bnb.com.bo/QRSimple.API/api/v1/main/getQRWithImageAsync' => fn () => $this->bnbFalla
                ? Http::response(['success' => false, 'message' => 'Servicio no disponible'])
                : Http::response(['id' => 59, 'qr' => base64_encode(self::PNG), 'success' => true, 'message' => null]),
            'test.bnb.com.bo/QRSimple.API/api/v1/main/getQRStatusAsync' => fn (Request $r) => $r->header('Authorization')[0] === 'Bearer token-vencido'
                ? Http::response([], 401)
                : Http::response([
                'id' => 59, 'statusId' => $this->estadoBnb, 'expirationDate' => '2026-12-16T00:00:00',
                'voucherId' => $this->estadoBnb === 2 ? '3JAO702813' : '0', 'success' => true, 'message' => null,
            ]),
            'test.bnb.com.bo/QRSimple.API/api/v1/main/CancelQRByIdAsync' => Http::response(['success' => true, 'message' => null]),
            'graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
            '*' => Http::response([], 404),
        ]);

        $this->claude = new ClaudeSimulado();
        $this->app->instance(ClienteClaude::class, $this->claude);

        $categoria = Categoria::create(['categoria' => 'Anillos', 'slug' => 'anillos']);
        $producto = Producto::create(['nombre' => 'Anillo Luna de plata', 'id_categoria' => $categoria->id, 'descripcion' => 'Plata 925']);
        $this->anillo = Variante::create(['sku' => 'AN-01', 'id_producto' => $producto->id, 'precio' => 150, 'stock' => 5]);
    }

    private function pedidoPorWhatsapp(int $cantidad = 2): Venta
    {
        $this->claude->respuestas = [
            ClaudeSimulado::herramienta('crear_pedido', ['productos' => [['id_variante' => $this->anillo->id, 'cantidad' => $cantidad]], 'entrega' => 'recojo', 'nombre' => 'Ana']),
            ClaudeSimulado::texto('Listo, te envié el QR para pagar.'),
        ];

        $cuerpo = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            'contacts' => [['wa_id' => '59170000001', 'profile' => ['name' => 'Ana']]],
            'messages' => [['from' => '59170000001', 'id' => 'wamid.'.uniqid(), 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Confirmo']]],
        ]]]]]]);

        $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $cuerpo, 'secreto-app'),
        ], $cuerpo)->assertOk();

        return Venta::latest('id')->firstOrFail();
    }

    private function aviso(array $cuerpo, string $clave = 'clave-secreta-del-aviso')
    {
        return $this->postJson("/webhooks/bnb/{$clave}/ReceiveNotification", $cuerpo);
    }

    private function avisoDePago(): array
    {
        return ['QRId' => '59', 'Gloss' => 'Pedido 1', 'sourceBankId' => 1, 'originName' => 'ANA PEREZ', 'VoucherId' => '3JAO702813',
            'TransactionDateTime' => '15/12/2026 10:30:15', 'additionalData' => 'venta:1', 'amount' => 300.0, 'currencyId' => 0];
    }

    private function llamadasBnb(string $metodo): array
    {
        return collect(Http::recorded())->map(fn ($par) => $par[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/'.$metodo))->values()->all();
    }

    private function enviosWhatsapp(): array
    {
        return collect(Http::recorded())->map(fn ($par) => $par[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/messages'))
            ->map(fn (Request $r) => $r->data())->values()->all();
    }

    public function test_each_order_gets_its_own_bnb_qr_with_the_exact_total(): void
    {
        // An uploaded QR of the same amount is not used while BNB works.
        QrCobro::create(['monto' => 300, 'url_imagen' => 'qr/300.png']);

        $venta = $this->pedidoPorWhatsapp();

        $generar = $this->llamadasBnb('getQRWithImageAsync')[0];
        $this->assertSame('Bearer token-bnb', $generar->header('Authorization')[0]);
        $this->assertSame(['currency' => 'BOB', 'gloss' => 'Pedido '.$venta->id, 'amount' => 300.0, 'singleUse' => true,
            'expirationDate' => now()->addDay()->toDateString(), 'additionalData' => 'venta:'.$venta->id, 'destinationAccountId' => '1'], $generar->data());

        $qr = $venta->qr;
        $this->assertSame('bnb', $qr->origen);
        $this->assertSame('59', $qr->bnb_qr_id);
        $this->assertSame('asignado', $qr->estado);
        $this->assertSame($venta->id, $qr->id_venta);
        $this->assertSame(self::PNG, Storage::disk('public')->get($qr->url_imagen));
        $this->assertSame('disponible', QrCobro::where('origen', 'manual')->first()->estado);

        $imagen = collect($this->enviosWhatsapp())->firstWhere('type', 'image');
        $this->assertStringEndsWith('/storage/'.$qr->url_imagen, $imagen['image']['link']);
        $this->assertStringContainsString('te confirmamos por aquí', $imagen['image']['caption']);

        // The bot is told that payment confirms itself, so it does not ask for a receipt.
        $resultado = json_decode($this->claude->llamadas[1]['mensajes'][2]['content'][0]['content'], true);
        $this->assertStringContainsString('se confirma solo', $resultado['qr']);
    }

    public function test_bnb_notice_confirms_the_order_after_asking_bnb_and_lowers_stock_once(): void
    {
        $venta = $this->pedidoPorWhatsapp();
        $this->estadoBnb = 2;

        $this->aviso($this->avisoDePago())->assertOk()->assertExactJson(['success' => true, 'message' => 'OK']);

        $venta->refresh();
        $this->assertSame('pagado', $venta->estado);
        $this->assertSame('banco', $venta->verificado_via);
        $this->assertNull($venta->verificado_por);
        $this->assertSame(3, $this->anillo->fresh()->stock);
        $this->assertSame('usado', $venta->qr->estado);
        $this->assertSame('3JAO702813', $venta->qr->bnb_voucher);
        $this->assertSame(['qrId' => 59], $this->llamadasBnb('getQRStatusAsync')[0]->data());
        $this->assertStringContainsString("#{$venta->id}", collect($this->enviosWhatsapp())->last()['text']['body']);

        // BNB repeating the notice changes nothing.
        $this->aviso($this->avisoDePago())->assertExactJson(['success' => true, 'message' => 'OK']);
        $this->assertSame(3, $this->anillo->fresh()->stock);
    }

    public function test_a_notice_is_not_trusted_until_bnb_says_the_qr_was_used(): void
    {
        $venta = $this->pedidoPorWhatsapp();
        $this->estadoBnb = 1;

        $this->aviso($this->avisoDePago())->assertOk()->assertJson(['success' => false]);

        $this->assertSame('pendiente', $venta->fresh()->estado);
        $this->assertSame(5, $this->anillo->fresh()->stock);
    }

    public function test_a_notice_with_the_wrong_secret_is_refused_without_asking_bnb(): void
    {
        $venta = $this->pedidoPorWhatsapp();
        $this->estadoBnb = 2;

        $this->aviso($this->avisoDePago(), 'otra-clave')->assertNotFound();
        $this->post('/webhooks/bnb/otra-clave/ReceiveNotification', $this->avisoDePago())->assertNotFound();

        $this->assertSame('pendiente', $venta->fresh()->estado);
        $this->assertSame([], $this->llamadasBnb('getQRStatusAsync'));
    }

    public function test_the_scheduled_check_confirms_payments_whose_notice_was_lost(): void
    {
        $venta = $this->pedidoPorWhatsapp();
        $this->estadoBnb = 2;

        $this->artisan('bnb:revisar-pagos')->expectsOutput('1 pedido confirmado como pagado.')->assertSuccessful();

        $this->assertSame('pagado', $venta->fresh()->estado);
        $this->assertSame(3, $this->anillo->fresh()->stock);
    }

    public function test_staff_can_ask_bnb_from_the_panel(): void
    {
        $venta = $this->pedidoPorWhatsapp();
        $admin = Cliente::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/revisar-bnb")->assertSessionHas('status');
        $this->assertSame('pendiente', $venta->fresh()->estado);

        $this->estadoBnb = 2;
        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/revisar-bnb")->assertSessionHasNoErrors();
        $this->assertSame('pagado', $venta->fresh()->estado);

        $this->actingAs($admin)->get('/admin/whatsapp/pedidos?estado=todos')->assertOk();
    }

    public function test_an_expired_qr_is_marked_and_the_order_stays_pending(): void
    {
        $venta = $this->pedidoPorWhatsapp();
        $this->estadoBnb = 3;

        $this->assertSame('vencido', app(Pedidos::class)->confirmarPagoBnb('59'));
        $this->assertSame('vencido', $venta->fresh()->qr->estado);
        $this->assertSame('pendiente', $venta->fresh()->estado);
    }

    public function test_cancelling_an_order_cancels_its_qr_at_bnb(): void
    {
        $venta = $this->pedidoPorWhatsapp();
        $admin = Cliente::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/cancelar")->assertSessionHasNoErrors();

        $this->assertSame(['qrId' => 59], $this->llamadasBnb('CancelQRByIdAsync')[0]->data());
        $this->assertSame('anulado', QrCobro::where('origen', 'bnb')->first()->estado);
        $this->assertSame('cancelado', $venta->fresh()->estado);
    }

    public function test_when_bnb_fails_the_uploaded_qr_of_the_same_amount_is_used(): void
    {
        $this->bnbFalla = true;
        $manual = QrCobro::create(['monto' => 300, 'url_imagen' => 'qr/300.png']);

        $venta = $this->pedidoPorWhatsapp();

        $this->assertSame($manual->id, $venta->id_qr);
        $this->assertSame(0, QrCobro::where('origen', 'bnb')->count());
    }

    public function test_without_bnb_credentials_nothing_is_sent_to_bnb(): void
    {
        config(['chatbot.bnb.account_id' => null]);
        QrCobro::create(['monto' => 300, 'url_imagen' => 'qr/300.png']);

        $venta = $this->pedidoPorWhatsapp();

        $this->assertSame('manual', $venta->qr->origen);
        $this->assertSame([], $this->llamadasBnb('getQRWithImageAsync'));
        $this->assertSame([], $this->llamadasBnb('token'));
    }

    public function test_a_refused_token_is_renewed_once(): void
    {
        Cache::put('bnb.token', 'token-vencido', now()->addMinutes(5));

        $estado = app(\App\Services\Chatbot\BnbCliente::class)->estado('59');

        $this->assertSame(['estado' => 1, 'voucher' => null], $estado);
        $this->assertSame('token-bnb', Cache::get('bnb.token'));
    }

    public function test_the_settings_page_shows_the_bnb_notice_url_only_to_admins(): void
    {
        $respuesta = $this->actingAs(Cliente::factory()->create(['role' => 'admin']))->get('/admin/whatsapp/ajustes')
            ->assertOk()
            ->assertDontSee('autorizacion-prueba');

        $props = $respuesta->viewData('page')['props'];
        $this->assertStringEndsWith('/webhooks/bnb/clave-secreta-del-aviso/ReceiveNotification', $props['webhook_bnb']);
        $this->assertTrue($props['configuracion']['bnb_account_id']);

        $this->actingAs(Cliente::factory()->create(['role' => 'cliente']))->get('/admin/whatsapp/ajustes')->assertRedirect('/');
    }
}

/** Answers like Claude without calling the API. */
class ClaudeSimulado implements ClienteClaude
{
    public array $respuestas = [];

    public array $llamadas = [];

    public function crear(array $sistema, array $mensajes, array $herramientas): array
    {
        $this->llamadas[] = compact('sistema', 'mensajes', 'herramientas');

        return array_shift($this->respuestas) ?? self::texto('...');
    }

    public static function texto(string $texto): array
    {
        $bloques = [['type' => 'text', 'text' => $texto]];

        return ['stop_reason' => 'end_turn', 'bloques' => $bloques, 'contenido' => $bloques];
    }

    public static function herramienta(string $nombre, array $entrada): array
    {
        $bloques = [['type' => 'tool_use', 'id' => 'toolu_'.uniqid(), 'name' => $nombre, 'input' => $entrada]];

        return ['stop_reason' => 'tool_use', 'bloques' => $bloques, 'contenido' => $bloques];
    }
}
