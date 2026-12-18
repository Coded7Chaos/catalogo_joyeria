<?php

namespace Tests\Feature;

use App\Models\Ajuste;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\QrCobro;
use App\Models\Variante;
use App\Models\Venta;
use App\Models\WhatsappContacto;
use App\Services\Chatbot\Pedidos;
use App\Services\Chatbot\ClienteClaude;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use App\Jobs\ResponderWhatsapp;
use App\Models\WhatsappMensaje;
use App\Services\Chatbot\AvisoVentana;
use App\Services\Chatbot\ClienteConRespaldo;
use App\Services\Chatbot\EtiquetasPdf;
use App\Models\PushSuscripcion;
use App\Services\Avisos\WebPush;
use App\Services\Chatbot\ModeloLocal;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

class ChatbotWhatsappTest extends TestCase
{
    use RefreshDatabase;

    private FakeClaude $claude;

    /** Queued answers of the local model (Ollama). */
    private array $ollama = [];

    /** What WhatsApp's media server returns for a customer's photo. */
    private string $archivo = 'jpgdata';

    private Variante $anillo;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'chatbot.whatsapp.token' => 'token-de-prueba',
            'chatbot.whatsapp.phone_number_id' => '123456',
            'chatbot.whatsapp.verify_token' => 'verificar-123',
            'chatbot.whatsapp.app_secret' => 'secreto-app',
            'chatbot.claude.api_key' => 'clave-de-prueba',
            'chatbot.activo' => true,
        ]);

        Storage::fake('public');
        Sleep::fake();
        $this->withoutVite();
        Http::fake([
            'graph.facebook.com/*/media-1' => Http::response(['url' => 'https://lookaside.fbsbx.com/archivo', 'mime_type' => 'image/jpeg']),
            'lookaside.fbsbx.com/*' => fn () => Http::response($this->archivo),
            'graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
            'graph.facebook.com/*/123456/media' => fn () => Http::response(['id' => 'subido-'.uniqid()]),
            // The store's local model (Ollama behind the Cloudflare Tunnel): answers queued in $this->ollama.
            'ia.test/*' => fn () => array_shift($this->ollama) ?? Http::response(['error' => 'sin respuesta de prueba'], 500),
            // A browser's push service (Chrome's). An endpoint with "vieja" was dropped by its browser.
            'fcm.googleapis.com/*' => fn ($pedido) => Http::response('', str_contains($pedido->url(), 'vieja') ? 410 : 201),
            '*' => Http::response([], 404),
        ]);

        $this->claude = new FakeClaude();
        $this->app->instance(ClienteClaude::class, $this->claude);

        // Most tests check what the bot says, so new chats don't wait for approval here.
        Ajuste::guardar(['chatbot_requiere_aprobacion' => '0']);

        $categoria = Categoria::create(['categoria' => 'Anillos', 'slug' => 'anillos']);
        $producto = Producto::create(['nombre' => 'Anillo Luna de plata', 'id_categoria' => $categoria->id, 'descripcion' => 'Plata 925']);
        $this->anillo = Variante::create(['sku' => 'AN-01', 'id_producto' => $producto->id, 'precio' => 150, 'stock' => 5]);
    }

    private function webhook(array $mensajes, ?string $firma = null, ?string $numero = null)
    {
        $cuerpo = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            ...($numero ? ['metadata' => ['display_phone_number' => '59170000000', 'phone_number_id' => $numero]] : []),
            'contacts' => [['wa_id' => '59170000001', 'profile' => ['name' => 'Ana']]],
            'messages' => $mensajes,
        ]]]]]]);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $firma ?? 'sha256='.hash_hmac('sha256', $cuerpo, 'secreto-app'),
        ], $cuerpo);
    }

    private function texto(string $texto, string $id = 'wamid.1'): array
    {
        return ['from' => '59170000001', 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $texto]];
    }

    private function enviosWhatsapp(): array
    {
        return collect(Http::recorded())->map(fn ($par) => $par[0])
            ->filter(fn ($r) => str_ends_with($r->url(), '/messages') && ! isset($r->data()['status']))
            ->map(fn ($r) => $r->data())->values()->all();
    }

    private function imagen(string $id, ?string $texto = null): array
    {
        return ['from' => '59170000001', 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'image',
            'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg'] + ($texto ? ['caption' => $texto] : [])];
    }

    /** The open order of the test customer, with a QR already sent. */
    private function pedidoConQr(float $monto, string $comprobante = ''): Venta
    {
        $contacto = WhatsappContacto::firstOrCreate(['wa_id' => '59170000001'], ['ultimo_entrante_at' => now()]);
        $qr = QrCobro::create(['monto' => $monto, 'url_imagen' => "qr/{$monto}.png", 'reutilizable' => true]);

        return Venta::create(['monto_total' => $monto, 'url_comprobante' => $comprobante, 'observaciones' => '', 'origen' => 'whatsapp',
            'id_contacto_whatsapp' => $contacto->id, 'id_qr' => $qr->id, 'items_live' => [['descripcion' => 'Producto del live', 'cantidad' => 1, 'precio' => $monto, 'imagen' => null]]]);
    }

    private function resultadoHerramienta(int $llamada): array
    {
        $resultado = collect($this->claude->llamadas[$llamada]['mensajes'])->last()['content'][0];

        return ['datos' => json_decode($resultado['content'], true) ?? $resultado['content'], 'error' => $resultado['isError']];
    }

    private function admin(): Cliente
    {
        return Cliente::factory()->create(['role' => 'admin']);
    }

    public function test_meta_verifies_the_webhook_with_the_token_from_env(): void
    {
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verificar-123&hub.challenge=987')->assertOk()->assertSeeText('987');
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=otro&hub.challenge=987')->assertForbidden();
    }

    public function test_messages_without_a_valid_signature_are_refused(): void
    {
        $this->webhook([$this->texto('hola')], 'sha256=falsa')->assertStatus(401);
        $this->assertDatabaseCount('whatsapp_mensajes', 0);
    }

    public function test_messages_for_another_number_of_the_same_meta_app_are_ignored(): void
    {
        $this->claude->respuestas = [FakeClaude::texto('Hola, ¿en qué te ayudo?')];

        $this->webhook([$this->texto('Hola, arreglan computadoras?')], null, '999999')->assertOk();
        $this->assertDatabaseCount('whatsapp_mensajes', 0);
        $this->assertSame([], $this->enviosWhatsapp());

        $this->webhook([$this->texto('Hola, tienen anillos?', 'wamid.2')], null, '123456')->assertOk();
        $this->assertDatabaseHas('whatsapp_mensajes', ['wa_message_id' => 'wamid.2']);
    }

    public function test_the_same_webhook_twice_is_stored_and_answered_once(): void
    {
        $this->claude->respuestas = [FakeClaude::texto('Hola')];
        $this->webhook([$this->texto('hola')]);
        $this->webhook([$this->texto('hola')]);

        $this->assertDatabaseCount('whatsapp_mensajes', 2);
        $this->assertCount(1, $this->claude->llamadas);
    }

    public function test_asking_for_a_person_hands_the_chat_over_and_the_bot_stops(): void
    {
        $this->claude->respuestas = [
            FakeClaude::herramienta('pasar_a_persona', ['motivo' => 'Quiere hablar con alguien por un cambio']),
            FakeClaude::texto('Claro, alguien del equipo te escribe en breve.'),
        ];

        $this->webhook([$this->texto('Quiero hablar con una persona')]);
        $contacto = WhatsappContacto::first();
        $this->assertSame('humano', $contacto->modo);
        $this->assertStringContainsString('cambio', $contacto->motivo_humano);

        $this->webhook([$this->texto('¿Hola?', 'wamid.2')]);
        $this->assertCount(2, $this->claude->llamadas);
        $this->assertSame(3, $contacto->mensajes()->count());
    }

    public function test_when_claude_fails_a_person_takes_over_and_nothing_is_sent(): void
    {
        $this->claude->error = new RuntimeException('Servicio no disponible');

        $this->webhook([$this->texto('hola')]);

        $contacto = WhatsappContacto::first();
        $this->assertSame('humano', $contacto->modo);
        $this->assertStringContainsString('Servicio no disponible', $contacto->motivo_humano);
        $this->assertSame([], $this->enviosWhatsapp());
    }

    public function test_only_admins_see_the_whatsapp_panel(): void
    {
        $this->get('/admin/whatsapp')->assertRedirect('/login');
        $this->actingAs(Cliente::factory()->create(['role' => 'cliente']))->get('/admin/whatsapp')->assertRedirect('/');
        $this->actingAs($this->admin())->get('/admin/whatsapp')->assertOk();
        $this->actingAs($this->admin())->get('/admin/whatsapp/ajustes')->assertOk()->assertDontSee('secreto-app');
    }

    public function test_a_manual_reply_takes_control_from_the_bot(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now()->subHour(), 'ultimo_mensaje_at' => now()]);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/whatsapp/chats/{$contacto->id}/mensajes", ['texto' => 'Hola, soy Mila de la tienda'])
            ->assertSessionHasNoErrors();

        $this->assertSame('humano', $contacto->fresh()->modo);
        $this->assertDatabaseHas('whatsapp_mensajes', ['autor' => 'humano', 'id_admin' => $admin->id, 'estado' => 'enviado']);

        $this->actingAs($admin)->post("/admin/whatsapp/chats/{$contacto->id}/modo", ['modo' => 'bot']);
        $this->assertSame('bot', $contacto->fresh()->modo);
    }

    public function test_no_manual_reply_after_the_24_hour_window(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now()->subDays(2)]);

        $this->actingAs($this->admin())->post("/admin/whatsapp/chats/{$contacto->id}/mensajes", ['texto' => 'Hola'])
            ->assertSessionHasErrors('texto');
        $this->assertSame([], $this->enviosWhatsapp());
    }

    public function test_verifying_a_payment_confirms_the_order_and_lowers_stock(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now()]);
        $qr = QrCobro::create(['monto' => 300, 'url_imagen' => 'qr/300.png', 'estado' => 'asignado']);
        $venta = Venta::create(['monto_total' => 300, 'url_comprobante' => '', 'observaciones' => '', 'origen' => 'whatsapp', 'id_contacto_whatsapp' => $contacto->id, 'id_qr' => $qr->id]);
        $venta->detallesVentas()->create(['id_variante' => $this->anillo->id, 'cantidad' => 2, 'precio_unitario' => 150, 'descuento_unitario' => 0, 'subtotal' => 300]);
        $admin = $this->admin();
        Ajuste::guardar(['chatbot_recojo' => 'Paquetería centro, de 9 a 18']);
        // Claude is down: the store's fixed message goes, with the pickup points.
        $this->claude->error = new \RuntimeException('API caída');

        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/verificar")->assertSessionHasNoErrors();

        $venta->refresh();
        $this->assertSame('pagado', $venta->estado);
        $this->assertSame($admin->id, $venta->verificado_por);
        $this->assertSame(3, $this->anillo->fresh()->stock);
        $this->assertSame('usado', $qr->fresh()->estado);
        $aviso = $this->enviosWhatsapp()[0]['text']['body'];
        $this->assertStringContainsString("#{$venta->id}", $aviso);
        $this->assertStringContainsString('¿En qué punto te gustaría recogerlo? Estos son nuestros puntos de entrega:', $aviso); // no pickup data yet
        $this->assertStringContainsString('Paquetería centro, de 9 a 18', $aviso);

        // A second click does nothing.
        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/verificar")->assertSessionHasErrors('pedido');
        $this->assertSame(3, $this->anillo->fresh()->stock);
    }

    public function test_cancelling_frees_the_qr_and_staff_can_send_one_for_an_order(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now()]);
        $venta = Venta::create(['monto_total' => 150, 'url_comprobante' => '', 'observaciones' => '', 'origen' => 'whatsapp', 'id_contacto_whatsapp' => $contacto->id]);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/qr", [
            'imagen' => UploadedFile::fake()->image('qr.png', 300, 300),
        ])->assertSessionHasNoErrors();

        $qr = QrCobro::firstOrFail();
        $this->assertSame('150.00', $qr->monto);
        $this->assertSame('asignado', $qr->estado);
        $this->assertSame('image', $this->enviosWhatsapp()[0]['type']);

        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/cancelar")->assertSessionHasNoErrors();
        $this->assertSame('cancelado', $venta->fresh()->estado);
        $this->assertSame('disponible', $qr->fresh()->estado);
    }

    public function test_qr_uploads_must_be_png_or_jpg(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/admin/whatsapp/qr', ['imagen' => UploadedFile::fake()->image('qr.webp'), 'monto' => 100])
            ->assertSessionHasErrors('imagen');
        $this->actingAs($admin)->post('/admin/whatsapp/qr', ['imagen' => UploadedFile::fake()->image('qr.png'), 'monto' => 100, 'reutilizable' => true])
            ->assertSessionHasNoErrors();

        $qr = QrCobro::firstOrFail();
        $this->assertTrue($qr->reutilizable);
        $this->assertStringEndsWith('.png', $qr->url_imagen);
    }

    public function test_store_information_for_the_bot_is_saved_and_used(): void
    {
        $this->actingAs($this->admin())->put('/admin/whatsapp/ajustes', [
            'chatbot_nombre_tienda' => 'Qué Elegancia',
            'chatbot_envios' => 'Enviamos a toda Bolivia por courier.',
            'chatbot_costo_envio' => '20',
        ])->assertSessionHasNoErrors();

        $this->claude->respuestas = [FakeClaude::texto('Hola')];
        $this->webhook([$this->texto('¿Hacen envíos?')]);

        $sistema = $this->claude->llamadas[0]['sistema'][0];
        $this->assertStringContainsString('Qué Elegancia', $sistema);
        $this->assertStringContainsString('Enviamos a toda Bolivia por courier.', $sistema);
    }

    // ── Control del bot ──────────────────────────────────────────────────

    public function test_a_new_chat_waits_for_approval_and_claude_is_not_called(): void
    {
        Ajuste::guardar(['chatbot_requiere_aprobacion' => '1']);

        $this->webhook([$this->texto('Hola, tienen anillos?')])->assertOk();

        $contacto = WhatsappContacto::firstWhere('wa_id', '59170000001');
        $this->assertSame('pendiente', $contacto->aprobacion);
        $this->assertCount(0, $this->claude->llamadas);
        $this->assertSame([], $this->enviosWhatsapp());
    }

    public function test_approving_a_chat_lets_the_bot_answer_the_waiting_message(): void
    {
        Ajuste::guardar(['chatbot_requiere_aprobacion' => '1']);
        $this->webhook([$this->texto('Hola, tienen anillos?')]);
        $contacto = WhatsappContacto::firstWhere('wa_id', '59170000001');
        $this->claude->respuestas = [FakeClaude::texto('¡Hola! Sí, tenemos el Anillo Luna de plata.')];

        $this->actingAs($this->admin())->post("/admin/whatsapp/chats/{$contacto->id}/aprobacion", ['aprobacion' => 'aprobado'])
            ->assertSessionHasNoErrors();

        $this->assertSame('aprobado', $contacto->fresh()->aprobacion);
        $this->assertCount(1, $this->claude->llamadas);
        $this->assertDatabaseHas('whatsapp_mensajes', ['autor' => 'bot', 'texto' => '¡Hola! Sí, tenemos el Anillo Luna de plata.']);
    }

    public function test_an_ignored_chat_never_reaches_claude(): void
    {
        WhatsappContacto::create(['wa_id' => '59170000001', 'aprobacion' => 'bloqueado']);

        $this->webhook([$this->texto('Compra seguidores baratos!!!')]);

        $this->assertCount(0, $this->claude->llamadas);
        $this->assertDatabaseHas('whatsapp_mensajes', ['texto' => 'Compra seguidores baratos!!!']);
    }

    public function test_the_switch_turns_off_every_reply(): void
    {
        $this->actingAs($this->admin())->post('/admin/whatsapp/encendido', ['activo' => false])->assertSessionHasNoErrors();

        $this->webhook([$this->texto('hola')]);

        $this->assertCount(0, $this->claude->llamadas);
    }

    public function test_outside_opening_hours_only_the_manual_button_answers(): void
    {
        $this->travelTo(now('America/La_Paz')->setTime(23, 30));
        Ajuste::guardar(['chatbot_horario_activo' => '1', 'chatbot_horario_desde' => '09:00', 'chatbot_horario_hasta' => '21:00']);

        $this->webhook([$this->texto('hola')]);
        $this->assertCount(0, $this->claude->llamadas);

        $contacto = WhatsappContacto::firstWhere('wa_id', '59170000001');
        $this->claude->respuestas = [FakeClaude::texto('¡Hola! ¿En qué te ayudo?')];
        $this->actingAs($this->admin())->post("/admin/whatsapp/chats/{$contacto->id}/responder");

        $this->assertCount(1, $this->claude->llamadas);
        $this->assertDatabaseHas('whatsapp_mensajes', ['autor' => 'bot', 'texto' => '¡Hola! ¿En qué te ayudo?']);
    }

    public function test_a_chat_that_reaches_its_daily_limit_goes_to_a_person(): void
    {
        Ajuste::guardar(['chatbot_max_respuestas_chat_dia' => '1']);
        $this->claude->respuestas = [FakeClaude::texto('Hola, ¿qué buscas?')];

        $this->webhook([$this->texto('hola')]);
        $this->webhook([$this->texto('hola otra vez', 'wamid.2')]);

        $this->assertCount(1, $this->claude->llamadas);
        $contacto = WhatsappContacto::firstWhere('wa_id', '59170000001');
        $this->assertSame('humano', $contacto->modo);
        $this->assertStringContainsString('límite', $contacto->motivo_humano);
    }

    public function test_token_usage_is_added_up_per_day_and_long_messages_are_cut(): void
    {
        config(['chatbot.claude.max_caracteres_mensaje' => 50]);
        $this->claude->respuestas = [FakeClaude::texto('Hola') + ['uso' => ['entrada' => 1200, 'salida' => 80, 'cache_lectura' => 900, 'cache_escritura' => 0]]];

        $this->webhook([$this->texto(str_repeat('spam ', 100))]);

        $this->assertDatabaseHas('chatbot_uso_diario', ['respuestas' => 1, 'llamadas' => 1, 'tokens_entrada' => 1200, 'tokens_salida' => 80, 'tokens_cache_lectura' => 900]);
        $enviado = $this->claude->llamadas[0]['mensajes'][0]['content'];
        $enviado = $enviado[0]['text'];
        $this->assertLessThan(80, mb_strlen($enviado));
        $this->assertStringContainsString('recortado', $enviado);
    }

    // ── Venta del live ───────────────────────────────────────────────────

    public function test_the_bot_answers_and_the_chat_is_stored(): void
    {
        $this->claude->respuestas = [FakeClaude::texto('¡Hola caserita! ¿Qué producto del live te gustó?')];

        $this->webhook([$this->texto('Hola, buenas noches')])->assertOk();

        $contacto = WhatsappContacto::firstWhere('wa_id', '59170000001');
        $this->assertSame('Ana', $contacto->nombre_perfil);
        $this->assertSame(['cliente', 'bot'], $contacto->mensajes()->orderBy('id')->pluck('autor')->all());

        $envio = $this->enviosWhatsapp()[0];
        $this->assertSame('59170000001', $envio['to']);
        $this->assertStringContainsString('caserita', $envio['text']['body']);

        $sistema = $this->claude->llamadas[0]['sistema'];
        $this->assertStringContainsString('no lo niegues', $sistema[0]);
        $this->assertStringContainsString('"mio 20"', $sistema[0]);
        $this->assertStringContainsString('Paga con este QR, por favor', $sistema[0]);
        $this->assertStringNotContainsString('te enviaremos otro QR', $sistema[0]);
        $this->assertStringContainsString('La Paz', $sistema[1]);
        $this->assertSame(['registrar_pedido', 'guardar_datos_entrega', 'revisar_comprobante', 'pasar_a_persona'], array_column($this->claude->llamadas[0]['herramientas'], 'name'));
    }

    public function test_a_live_buyer_gets_the_qr_for_the_price_they_wrote(): void
    {
        $qr = QrCobro::create(['monto' => 20, 'url_imagen' => 'qr/20.png', 'reutilizable' => true]);
        $this->claude->respuestas = [
            fn () => FakeClaude::herramienta('registrar_pedido', ['productos' => [
                ['descripcion' => 'Producto del live, plateado', 'precio' => 20, 'cantidad' => 1, 'imagen' => WhatsappMensaje::where('tipo', 'imagen')->value('id')],
            ]]),
            FakeClaude::texto('Buenas noches caserita, te adjunto el QR para el pago de tu producto.'),
        ];

        // The screenshot with "Mio 20" and a second message, in the same burst.
        $this->webhook([$this->imagen('wamid.1', 'Mio 20'), $this->texto('Plateado', 'wamid.2')]);

        // Claude reads both messages as one turn and never gets the picture itself.
        $turno = $this->claude->llamadas[0]['mensajes'][0];
        $this->assertSame('user', $turno['role']);
        $this->assertSame(['text', 'text'], array_column($turno['content'], 'type'));
        $this->assertMatchesRegularExpression('/^\[Imagen \d+, con el texto: Mio 20\]$/', $turno['content'][0]['text']);
        $this->assertSame('Plateado', $turno['content'][1]['text']);

        $venta = Venta::firstOrFail();
        $this->assertEquals(20, (float) $venta->monto_total);
        $this->assertSame('pendiente', $venta->estado);
        $this->assertSame($qr->id, $venta->id_qr);
        $this->assertSame('', $venta->url_comprobante); // the screenshot is not a receipt
        $this->assertStringStartsWith('whatsapp/', $venta->items_live[0]['imagen']);
        $this->assertSame('Producto del live, plateado', $venta->items_live[0]['descripcion']);
        $this->assertSame('disponible', $qr->fresh()->estado); // reusable

        $this->assertStringContainsString('QR de pago por Bs 20.00 se envía junto con tu respuesta', $this->resultadoHerramienta(1)['datos']['qr']);
        // One message: the QR image with the bot's reply as its text, not a QR plus a second, repeated message.
        $envios = $this->enviosWhatsapp();
        $this->assertCount(1, $envios);
        $this->assertStringEndsWith('/storage/qr/20.png', $envios[0]['image']['link']);
        $this->assertSame('Buenas noches caserita, te adjunto el QR para el pago de tu producto.', $envios[0]['image']['caption']);
        $this->assertSame(['qr' => $qr->id, 'venta' => $venta->id], WhatsappMensaje::where('tipo', 'imagen')->where('direccion', 'saliente')->firstOrFail()->datos);
    }

    public function test_without_a_qr_for_that_amount_the_open_amount_qr_goes_with_the_total(): void
    {
        QrCobro::create(['monto' => 20, 'url_imagen' => 'qr/20.png', 'reutilizable' => true]);
        $libre = QrCobro::create(['monto' => 0, 'url_imagen' => 'qr/libre.png', 'reutilizable' => true]);
        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Producto del live', 'precio' => 35, 'cantidad' => 1]]]),
            FakeClaude::texto('Te envié el QR.'),
        ];

        $this->webhook([$this->texto('mio 35')]);

        $this->assertSame($libre->id, Venta::firstOrFail()->id_qr);
        $this->assertCount(1, $this->enviosWhatsapp());
        $imagen = $this->enviosWhatsapp()[0];
        $this->assertStringEndsWith('/storage/qr/libre.png', $imagen['image']['link']);
        $this->assertSame('Te envié el QR.', $imagen['image']['caption']);
        $this->assertStringContainsString('monto libre', $this->resultadoHerramienta(1)['datos']['qr']);
        $this->assertStringContainsString('no digas que le enviarás otro QR', $this->resultadoHerramienta(1)['datos']['qr']);
    }

    public function test_an_order_without_any_qr_waits_for_the_team(): void
    {
        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Producto del live', 'precio' => 20, 'cantidad' => 1]]]),
            FakeClaude::texto('En un momento te enviamos el QR.'),
        ];

        $this->webhook([$this->texto('mio 20')]);

        $this->assertNull(Venta::firstOrFail()->id_qr);
        $this->assertStringContainsString('Todavía no hay un QR', $this->resultadoHerramienta(1)['datos']['qr']);
        $this->assertNull(collect($this->enviosWhatsapp())->firstWhere('type', 'image'));
    }

    public function test_more_units_before_paying_update_the_order_and_send_a_new_qr(): void
    {
        $qr20 = QrCobro::create(['monto' => 20, 'url_imagen' => 'qr/20.png']);
        $qr40 = QrCobro::create(['monto' => 40, 'url_imagen' => 'qr/40.png']);
        $producto = ['descripcion' => 'Producto del live', 'precio' => 20];
        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [$producto + ['cantidad' => 1]]]),
            FakeClaude::texto('Te envié el QR.'),
            FakeClaude::herramienta('registrar_pedido', ['productos' => [$producto + ['cantidad' => 2]]]),
            FakeClaude::texto('Listo, te envié el QR nuevo por las dos unidades.'),
        ];

        $this->webhook([$this->texto('mio 20')]);
        $this->webhook([$this->texto('quiero 2', 'wamid.2')]);

        $this->assertDatabaseCount('ventas', 1);
        $venta = Venta::firstOrFail();
        $this->assertEquals(40, (float) $venta->monto_total);
        $this->assertSame($qr40->id, $venta->id_qr);
        $this->assertSame('disponible', $qr20->fresh()->estado); // the first one-time QR is free again
        $this->assertSame('asignado', $qr40->fresh()->estado);
    }

    public function test_after_the_receipt_a_new_product_is_a_new_order(): void
    {
        $this->pedidoConQr(20, 'whatsapp/comprobante.jpg');
        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Otro producto', 'precio' => 15, 'cantidad' => 1]]]),
            FakeClaude::texto('Te envié el QR de tu nuevo producto.'),
        ];

        $this->webhook([$this->texto('también mio 15')]);

        $this->assertDatabaseCount('ventas', 2);
        $this->assertEquals(15, (float) Venta::latest('id')->first()->monto_total);
    }

    public function test_a_new_order_reuses_the_open_amount_qr_the_customer_already_has(): void
    {
        $libre = QrCobro::create(['monto' => 0, 'url_imagen' => 'qr/libre.png', 'reutilizable' => true]);
        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Tono 2', 'precio' => 20, 'cantidad' => 1]]]),
            FakeClaude::texto('Listo caserita, el total es Bs 20. Paga con este QR, por favor.'),
        ];
        $this->webhook([$this->texto('mio 20')]);
        Venta::firstOrFail()->update(['url_comprobante' => 'whatsapp/comprobante.jpg']); // she paid the first one

        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Tono 4', 'precio' => 20, 'cantidad' => 1]]]),
            FakeClaude::texto('Listo caserita, ya anoté tu tono 4. El total es Bs 20. Paga con el mismo QR, por favor.'),
        ];
        $this->webhook([$this->texto('también mio 20 el tono 4', 'wamid.2')]);

        $this->assertDatabaseCount('ventas', 2);
        $this->assertSame($libre->id, Venta::latest('id')->first()->id_qr);
        // The open-amount QR works for any amount: it is not sent again, and the bot is told so.
        $this->assertSame(['image', 'text'], array_column($this->enviosWhatsapp(), 'type'));
        $this->assertStringContainsString('No le digas que le enviarás otro QR', $this->resultadoHerramienta(3)['datos']['qr']);
    }

    public function test_the_qr_still_goes_when_the_bot_fails_after_taking_the_order(): void
    {
        QrCobro::create(['monto' => 20, 'url_imagen' => 'qr/20.png', 'reutilizable' => true]);
        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Producto del live', 'precio' => 20, 'cantidad' => 1]]]),
            fn () => throw new \RuntimeException('se cortó la conexión'),
        ];

        $this->webhook([$this->texto('mio 20')]);

        $venta = Venta::firstOrFail();
        $envios = $this->enviosWhatsapp();
        $this->assertCount(1, $envios);
        $this->assertSame("Caserita, tu pedido #{$venta->id} es de Bs 20.00. Paga con este QR, por favor, y después mándanos la captura del comprobante para que lo revisemos y preparemos tu pedido. ¡Gracias!", $envios[0]['image']['caption']);
    }

    public function test_an_odd_price_goes_to_a_person_and_no_qr_is_sent(): void
    {
        QrCobro::create(['monto' => 0, 'url_imagen' => 'qr/libre.png', 'reutilizable' => true]);
        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Producto del live', 'precio' => 450, 'cantidad' => 1]]]),
            FakeClaude::texto('¡Gracias caserita! En un momento alguien del equipo te confirma.'),
        ];

        $this->webhook([$this->texto('mio 450')]);

        $this->assertDatabaseCount('ventas', 0);
        $this->assertStringContainsString('revisará este pedido', $this->resultadoHerramienta(1)['datos']['revision']);
        $contacto = WhatsappContacto::first();
        $this->assertSame('humano', $contacto->modo);
        $this->assertStringContainsString('máximo normal de Bs 300', $contacto->motivo_humano);
        $this->assertNull(collect($this->enviosWhatsapp())->firstWhere('type', 'image'));
        $this->assertStringContainsString('alguien del equipo', $this->enviosWhatsapp()[0]['text']['body']);
    }

    public function test_zero_or_unreadable_prices_and_big_quantities_also_go_to_a_person(): void
    {
        foreach ([['precio' => 0, 'cantidad' => 1], ['precio' => '-20', 'cantidad' => 1], ['precio' => 'veinte', 'cantidad' => 1], ['precio' => 20, 'cantidad' => 15]] as $i => $caso) {
            WhatsappContacto::query()->delete();
            $this->claude->respuestas = [FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Producto del live'] + $caso]]), FakeClaude::texto('Ya te confirman.')];

            $this->webhook([$this->texto('mio', "wamid.caso{$i}")]);

            $this->assertSame('humano', WhatsappContacto::first()->modo, json_encode($caso));
        }
        $this->assertDatabaseCount('ventas', 0);
    }

    public function test_the_payment_message_confirms_the_pickup_data_when_the_customer_gave_it(): void
    {
        $venta = $this->pedidoConQr(20, 'whatsapp/comprobante.jpg');
        $venta->update(['nombre_entrega' => 'Dadiva Gutierrez', 'punto_entrega' => 'Paquetería centro']);
        Ajuste::guardar(['chatbot_respuestas_activas' => '0']); // bot off: the fixed message goes

        $this->actingAs($this->admin())->post("/admin/whatsapp/pedidos/{$venta->id}/verificar")->assertSessionHasNoErrors();

        $aviso = $this->enviosWhatsapp()[0]['text']['body'];
        $this->assertStringStartsWith('¡Ya verificamos tu pago!', $aviso);
        $this->assertStringContainsString('Entrega: Paquetería centro, a nombre de Dadiva Gutierrez.', $aviso);
        $this->assertStringNotContainsString('{', $aviso);
    }

    public function test_the_image_after_the_qr_is_saved_as_receipt_but_a_live_screenshot_is_not(): void
    {
        $venta = $this->pedidoConQr(20);
        WhatsappContacto::first()->update(['modo' => 'humano']);

        $this->webhook([$this->imagen('wamid.1', 'mio 15 tambien')]);
        $this->assertSame('', $venta->fresh()->url_comprobante);

        $this->webhook([$this->imagen('wamid.2')]);
        $ruta = $venta->fresh()->url_comprobante;
        $this->assertStringStartsWith('whatsapp/', $ruta);
        Storage::disk('public')->assertExists($ruta);
        $this->assertCount(0, $this->claude->llamadas);
    }

    public function test_the_bot_saves_the_name_and_pickup_point(): void
    {
        $venta = $this->pedidoConQr(20, 'whatsapp/comprobante.jpg');
        $this->claude->respuestas = [
            FakeClaude::herramienta('guardar_datos_entrega', ['nombre_completo' => 'Dadiva  Gutierrez', 'punto_entrega' => 'Paquetería centro']),
            FakeClaude::texto('¡Listo Dadiva! Te lo dejamos en la paquetería del centro.'),
        ];

        $this->webhook([$this->texto('En paquetería centro por favor, a nombre de Dadiva Gutierrez')]);

        $venta->refresh();
        $this->assertSame('Dadiva Gutierrez', $venta->nombre_entrega);
        $this->assertSame('Paquetería centro', $venta->punto_entrega);
        $this->assertSame('Dadiva Gutierrez', WhatsappContacto::first()->nombre);
        $this->assertStringContainsString('Comprobante: recibido', $this->claude->llamadas[0]['sistema'][1]);
    }

    public function test_live_chats_are_approved_by_themselves(): void
    {
        Ajuste::guardar(['chatbot_requiere_aprobacion' => '1', 'chatbot_aprobar_live' => '1']);

        $this->webhook([$this->texto('hola')]);
        $this->assertSame('pendiente', WhatsappContacto::first()->aprobacion);
        $this->assertCount(0, $this->claude->llamadas);

        $this->webhook([$this->texto('Mío 20', 'wamid.2')]);
        $this->assertSame('aprobado', WhatsappContacto::first()->aprobacion);
        $this->assertCount(1, $this->claude->llamadas);
    }

    // ── Espera y "escribiendo…" ──────────────────────────────────────────

    public function test_without_the_cron_the_webhook_waits_and_only_the_last_message_answers(): void
    {
        $this->claude->respuestas = [FakeClaude::texto('Hola caserita')];

        $this->webhook([$this->texto('hola')]);

        Sleep::assertSlept(fn ($duracion) => (int) $duracion->totalSeconds === 25, 1);
        $this->assertCount(1, $this->claude->llamadas);

        // A job whose message is no longer the last one gives up: the newer one answers.
        $contacto = WhatsappContacto::first();
        $primero = $contacto->mensajes()->where('direccion', 'entrante')->value('id');
        $contacto->mensajes()->create(['direccion' => 'entrante', 'autor' => 'cliente', 'tipo' => 'texto', 'texto' => 'otra cosa', 'estado' => 'recibido']);
        ResponderWhatsapp::dispatchSync($contacto->id, false, $primero);
        $this->assertCount(1, $this->claude->llamadas);
    }

    public function test_with_the_cron_the_runner_answers_once_after_the_customer_stops_writing(): void
    {
        app(\App\Services\Chatbot\Control::class)->latidoCron();
        $this->claude->respuestas = [FakeClaude::texto('Hola caserita, ¿qué producto te gustó?')];

        $this->webhook([$this->texto('hola'), $this->texto('vi algo en el live', 'wamid.2')]);
        $this->assertCount(0, $this->claude->llamadas); // the webhook leaves it to the cron

        $this->artisan('chatbot:responder --una-vez')->assertSuccessful();
        $this->assertCount(0, $this->claude->llamadas); // still within the waiting time

        $this->travel(30)->seconds();
        $this->artisan('chatbot:responder --una-vez')->assertSuccessful();
        $this->artisan('chatbot:responder --una-vez')->assertSuccessful();
        $this->assertCount(1, $this->claude->llamadas);
        $this->assertCount(1, $this->enviosWhatsapp());

        // "escribiendo…" was shown for the customer's last message.
        $escribiendo = collect(Http::recorded())->map(fn ($par) => $par[0]->data())->firstWhere('status', 'read');
        $this->assertSame(['type' => 'text'], $escribiendo['typing_indicator']);
        $this->assertSame('wamid.2', $escribiendo['message_id']);
    }

    public function test_a_message_is_not_sent_to_claude_twice_when_it_answers_nothing(): void
    {
        app(\App\Services\Chatbot\Control::class)->latidoCron();
        $this->claude->respuestas = [FakeClaude::texto('')];

        $this->webhook([$this->texto('jajaja')]);
        $this->travel(30)->seconds();
        $this->artisan('chatbot:responder --una-vez');
        $this->artisan('chatbot:responder --una-vez');

        $this->assertCount(1, $this->claude->llamadas);
        $this->assertSame([], $this->enviosWhatsapp());
    }

    // ── Panel ────────────────────────────────────────────────────────────

    public function test_paid_orders_show_the_buyer_the_chat_the_screenshot_and_the_receipt(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59177282320', 'nombre_perfil' => 'Magdiel', 'ultimo_entrante_at' => now()->subHours(20)]);
        Venta::create(['monto_total' => 20, 'url_comprobante' => 'whatsapp/comprobante.jpg', 'observaciones' => '', 'origen' => 'whatsapp', 'estado' => 'pagado',
            'id_contacto_whatsapp' => $contacto->id, 'nombre_entrega' => 'Dadiva Gutierrez', 'punto_entrega' => 'Paquetería centro',
            'items_live' => [['descripcion' => 'Producto del live, plateado', 'cantidad' => 1, 'precio' => 20, 'imagen' => 'whatsapp/captura.jpg']]]);

        $this->actingAs($this->admin())->get('/admin/whatsapp/pedidos?estado=pagado')->assertInertia(fn ($p) => $p
            ->component('Admin/Whatsapp/Pedidos')
            ->where('pedidos.data.0.comprador', 'Dadiva Gutierrez')
            ->where('pedidos.data.0.punto_entrega', 'Paquetería centro')
            ->where('pedidos.data.0.contacto.id', $contacto->id)
            ->where('pedidos.data.0.contacto.wa_id', '59177282320')
            ->where('pedidos.data.0.contacto.ultimo_entrante_at', $contacto->ultimo_entrante_at?->toIso8601String())
            ->where('pedidos.data.0.total', 20)
            ->where('pedidos.data.0.items.0.imagen', '/storage/whatsapp/captura.jpg')
            ->where('pedidos.data.0.comprobante', '/storage/whatsapp/comprobante.jpg'));
    }

    public function test_an_open_amount_qr_can_be_uploaded(): void
    {
        $this->actingAs($this->admin())->post('/admin/whatsapp/qr', ['imagen' => UploadedFile::fake()->image('qr.png'), 'libre' => true])
            ->assertSessionHasNoErrors();

        $qr = QrCobro::firstOrFail();
        $this->assertSame('0.00', $qr->monto);
        $this->assertTrue($qr->reutilizable);
    }

    // ── Aviso antes de que se cierre la ventana de 24 h ─────────────────

    private function laPaz(string $momento): Carbon
    {
        return Carbon::parse($momento, AvisoVentana::ZONA)->utc();
    }

    private function pedidoPagado(string $ultimoMensaje): Venta
    {
        $venta = $this->pedidoConQr(20, 'whatsapp/comprobante.jpg');
        $venta->update(['estado' => 'pagado', 'nombre_entrega' => 'Dadiva Gutierrez', 'punto_entrega' => 'Paquetería centro']);
        $venta->contactoWhatsapp->update(['ultimo_entrante_at' => $this->laPaz($ultimoMensaje)]);

        return $venta->fresh();
    }

    public function test_a_paid_order_not_delivered_gets_a_notice_a_few_hours_before_the_window_closes(): void
    {
        $venta = $this->pedidoPagado('2026-12-15 15:00'); // the window closes on the 16th at 15:00

        $this->travelTo($this->laPaz('2026-12-16 10:30'));
        $this->artisan('chatbot:avisos')->assertSuccessful();
        $this->assertSame([], $this->enviosWhatsapp()); // too early

        $this->travelTo($this->laPaz('2026-12-16 11:02'));
        $this->artisan('chatbot:avisos')->assertSuccessful();
        $this->artisan('chatbot:avisos')->assertSuccessful(); // only once per window

        $envios = $this->enviosWhatsapp();
        $this->assertCount(1, $envios);
        $texto = $envios[0]['text']['body'];
        $this->assertStringContainsString("Tu pedido #{$venta->id} ya está listo", $texto);
        $this->assertStringContainsString('¿Nos confirmas que lo dejamos en Paquetería centro, a nombre de Dadiva Gutierrez?', $texto);
        $this->assertSame(1, $venta->fresh()->avisos_ventana);
        $this->assertSame('bot', WhatsappMensaje::latest('id')->first()->autor);
        $this->assertDatabaseHas('auditoria', ['accion' => 'chat.aviso_ventana', 'id_admin' => null, 'autor' => 'Bot', 'id_objeto' => $venta->id_contacto_whatsapp]);

        // She answers, the window opens again, and a day later she gets a second and last notice.
        $venta->contactoWhatsapp->update(['ultimo_entrante_at' => $this->laPaz('2026-12-16 12:00')]);
        $this->travelTo($this->laPaz('2026-12-17 08:10'));
        $this->artisan('chatbot:avisos');
        $this->assertCount(2, $this->enviosWhatsapp());

        $venta->contactoWhatsapp->update(['ultimo_entrante_at' => $this->laPaz('2026-12-17 09:00')]);
        $this->travelTo($this->laPaz('2026-12-18 08:30'));
        $this->artisan('chatbot:avisos');
        $this->assertCount(2, $this->enviosWhatsapp());
    }

    public function test_no_notice_for_delivered_orders_when_it_is_off_or_at_night(): void
    {
        $venta = $this->pedidoPagado('2026-12-15 15:00');
        $this->travelTo($this->laPaz('2026-12-16 12:00'));

        Ajuste::guardar(['chatbot_aviso_ventana' => '0']);
        $this->artisan('chatbot:avisos');
        Ajuste::guardar(['chatbot_aviso_ventana' => '1']);
        $venta->update(['entregado_at' => now()]);
        $this->artisan('chatbot:avisos');
        $this->assertSame([], $this->enviosWhatsapp());

        // A window that closes at 1:00 is not announced at night: it goes out at 20:30 the evening before.
        $venta->update(['entregado_at' => null]);
        $venta->contactoWhatsapp->update(['ultimo_entrante_at' => $this->laPaz('2026-12-16 01:00')]);
        $this->travelTo($this->laPaz('2026-12-16 21:40'));
        $this->artisan('chatbot:avisos');
        $this->assertSame([], $this->enviosWhatsapp());

        $this->travelTo($this->laPaz('2026-12-16 20:35'));
        $this->artisan('chatbot:avisos');
        $this->assertCount(1, $this->enviosWhatsapp());
    }

    public function test_a_closed_chat_gets_no_notice_until_the_customer_writes_again(): void
    {
        $venta = $this->pedidoPagado('2026-12-15 15:00');
        $contacto = $venta->contactoWhatsapp;
        $admin = $this->admin();

        $this->travelTo($this->laPaz('2026-12-15 16:00'));
        $contacto->update(['ultimo_mensaje_at' => now()]); // so it shows in the chat list
        $this->actingAs($admin)->post("/admin/whatsapp/chats/{$contacto->id}/cerrar", ['cerrado' => true])->assertSessionHasNoErrors();
        $this->assertNotNull($contacto->fresh()->cerrado_at);
        $this->actingAs($admin)->get("/admin/whatsapp?c={$contacto->id}")->assertOk()
            ->assertInertia(fn ($pagina) => $pagina->where('seleccionado.contacto.cerrado', true)->where('contactos.0.cerrado', true));

        $this->travelTo($this->laPaz('2026-12-16 11:02'));
        $this->artisan('chatbot:avisos')->assertSuccessful();
        $this->assertSame([], $this->enviosWhatsapp());
        $this->assertSame(0, $venta->fresh()->avisos_ventana);

        // She writes again: a new conversation, so the chat opens by itself and the notice is back.
        $this->travelTo($this->laPaz('2026-12-16 12:00'));
        $this->webhook([$this->texto('Hola, ¿ya está mi pedido?', 'wamid.nuevo')])->assertOk();
        $this->assertNull($contacto->fresh()->cerrado_at);

        $this->travelTo($this->laPaz('2026-12-17 08:10'));
        $this->artisan('chatbot:avisos');
        $this->assertSame(1, $venta->fresh()->avisos_ventana);

        // The team can also open it again by hand.
        $contacto->update(['cerrado_at' => now()]);
        $this->actingAs($admin)->post("/admin/whatsapp/chats/{$contacto->id}/cerrar", ['cerrado' => false]);
        $this->assertNull($contacto->fresh()->cerrado_at);
    }

    public function test_the_notice_never_goes_out_at_night(): void
    {
        $avisos = app(AvisoVentana::class);
        $hora = fn (string $cierra) => $avisos->momentoAviso($this->laPaz($cierra))->setTimezone(AvisoVentana::ZONA)->format('Y-m-d H:i');

        $this->assertSame('2026-12-16 19:00', $hora('2026-12-16 23:00')); // 4 hours before
        $this->assertSame('2026-12-15 20:30', $hora('2026-12-16 02:00')); // the evening before
        $this->assertSame('2026-12-16 08:00', $hora('2026-12-16 11:00')); // in the morning, still in time
        $this->assertSame('2026-12-15 20:30', $hora('2026-12-16 08:30')); // morning would be too late

        $this->assertFalse($avisos->enHorario($this->laPaz('2026-12-16 21:00')));
        $this->assertTrue($avisos->enHorario($this->laPaz('2026-12-16 08:00')));
    }

    public function test_the_notice_asks_for_the_delivery_data_when_missing(): void
    {
        $venta = $this->pedidoPagado('2026-12-15 15:00');
        $venta->update(['nombre_entrega' => null, 'punto_entrega' => null]);

        $this->travelTo($this->laPaz('2026-12-16 11:30'));
        $this->artisan('chatbot:avisos');

        $this->assertStringContainsString('¿Nos confirmas en qué punto lo quieres recoger y tu nombre y apellido', $this->enviosWhatsapp()[0]['text']['body']);
    }

    public function test_staff_mark_paid_orders_as_delivered(): void
    {
        $venta = $this->pedidoPagado('2026-12-15 15:00');
        $pendiente = $this->pedidoConQr(30);

        $this->actingAs($this->admin())->get('/admin/whatsapp/pedidos?estado=por_entregar')->assertInertia(fn ($p) => $p
            ->where('conteos.por_entregar', 1)
            ->has('pedidos.data', 1)
            ->where('pedidos.data.0.id', $venta->id));

        $this->actingAs($this->admin())->post("/admin/whatsapp/pedidos/{$venta->id}/entregado")->assertSessionHasNoErrors();
        $this->assertNotNull($venta->fresh()->entregado_at);
        $this->actingAs($this->admin())->get('/admin/whatsapp/pedidos?estado=por_entregar')->assertInertia(fn ($p) => $p->has('pedidos.data', 0));

        $this->actingAs($this->admin())->post("/admin/whatsapp/pedidos/{$venta->id}/entregado"); // undo
        $this->assertNull($venta->fresh()->entregado_at);

        $this->actingAs($this->admin())->post("/admin/whatsapp/pedidos/{$pendiente->id}/entregado")->assertSessionHasErrors('pedido');
    }

    // ── Pagos parciales, notas, búsqueda y etiquetas ────────────────────

    public function test_a_partial_payment_keeps_the_order_open_for_the_rest(): void
    {
        $venta = $this->pedidoConQr(30, 'whatsapp/comprobante-1.jpg');
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/parcial", ['monto' => 25])->assertSessionHasNoErrors();

        $venta->refresh();
        $this->assertSame('pendiente', $venta->estado);
        $this->assertSame('25.00', $venta->monto_pagado);
        $this->assertSame(5.0, $venta->saldo);
        $this->assertSame('whatsapp/comprobante-1.jpg', $venta->pagos[0]['comprobante']);
        $this->assertSame('', $venta->url_comprobante); // the next receipt is saved too
        $this->assertSame([], $this->enviosWhatsapp()); // nothing is written to the customer unless asked
        $this->assertNull(app(Pedidos::class)->pedidoAbierto($venta->contactoWhatsapp)); // a new "mio" won't replace this order

        $this->actingAs($admin)->get('/admin/whatsapp/pedidos')->assertInertia(fn ($p) => $p
            ->where('conteos.deuda', 5)
            ->where('conteos.parciales', 1)
            ->where('pedidos.data.0.pagado', 25)
            ->where('pedidos.data.0.saldo', 5)
            ->where('pedidos.data.0.pagos.0.comprobante', '/storage/whatsapp/comprobante-1.jpg'));

        // What arrives can't cover everything or more: that is "Pago verificado".
        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/parcial", ['monto' => 5])->assertSessionHasErrors('pedido');

        // The rest arrives.
        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/verificar")->assertSessionHasNoErrors();
        $venta->refresh();
        $this->assertSame('pagado', $venta->estado);
        $this->assertSame('30.00', $venta->monto_pagado);
        $this->assertSame([25.0, 5.0], array_map(fn ($p) => (float) $p['monto'], $venta->pagos));
    }

    public function test_the_bot_asks_for_the_rest_only_when_staff_choose_it(): void
    {
        $venta = $this->pedidoConQr(30);
        QrCobro::create(['monto' => 5, 'url_imagen' => 'qr/5.png', 'reutilizable' => true]);

        $this->actingAs($this->admin())->post("/admin/whatsapp/pedidos/{$venta->id}/parcial", ['monto' => 25, 'pedir_resto' => true])->assertRedirect()->assertSessionHasNoErrors();

        $envio = $this->enviosWhatsapp()[0];
        $this->assertSame('image', $envio['type']);
        $this->assertStringContainsString('falta Bs 5.00 (ya recibimos Bs 25.00)', $envio['image']['caption']);

        // Without a QR for the rest, the customer is told one is coming.
        $otra = $this->pedidoConQr(40);
        $this->actingAs($this->admin())->post("/admin/whatsapp/pedidos/{$otra->id}/parcial", ['monto' => 15])->assertSessionHasNoErrors();
        $this->actingAs($this->admin())->post("/admin/whatsapp/pedidos/{$otra->id}/pedir-resto")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertStringContainsString('Falta Bs 25.00', collect($this->enviosWhatsapp())->last()['text']['body']);
    }

    public function test_staff_can_accept_an_order_with_what_was_paid(): void
    {
        $venta = $this->pedidoConQr(30);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/verificar", ['aceptar' => true])->assertSessionHasErrors('pedido'); // nothing paid yet

        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/parcial", ['monto' => 25]);
        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/verificar", ['aceptar' => true])->assertSessionHasNoErrors();

        $venta->refresh();
        $this->assertSame('pagado', $venta->estado);
        $this->assertSame('25.00', $venta->monto_pagado);
        $this->assertCount(1, $venta->pagos);
    }

    public function test_orders_have_tabs_search_notes_and_printable_labels(): void
    {
        $porCobrar = $this->pedidoConQr(30);
        $porCobrar->update(['nombre_entrega' => 'Valeria Gutiérrez', 'punto_entrega' => 'Plaza San Pedro']);
        $pagado = $this->pedidoPagado('2026-12-15 15:00');
        $entregado = $this->pedidoPagado('2026-12-15 16:00');
        $entregado->update(['entregado_at' => now()]);
        $cancelado = $this->pedidoConQr(20);
        $cancelado->update(['estado' => 'cancelado']);
        $admin = $this->admin();

        $ids = fn (string $url) => collect($this->actingAs($admin)->get($url)->viewData('page')['props']['pedidos']['data'])->pluck('id')->all();

        $this->assertSame([$porCobrar->id], $ids('/admin/whatsapp/pedidos'));
        $this->assertSame([$pagado->id], $ids('/admin/whatsapp/pedidos?estado=por_entregar'));
        $this->assertSame([$entregado->id], $ids('/admin/whatsapp/pedidos?estado=entregados'));
        $this->assertSame([$cancelado->id], $ids('/admin/whatsapp/pedidos?estado=cancelados'));
        $this->assertSame([$pagado->id], $ids('/admin/whatsapp/pedidos?estado=pagado')); // old links

        // Two searches, both in every tab: the exact order number, and the name only.
        $this->assertSame([$entregado->id], $ids("/admin/whatsapp/pedidos?pedido={$entregado->id}"));
        $this->assertSame([$entregado->id], $ids("/admin/whatsapp/pedidos?pedido=%23{$entregado->id}"));
        $this->assertSame([], $ids('/admin/whatsapp/pedidos?pedido=999999'));
        $this->assertSame([$porCobrar->id], $ids('/admin/whatsapp/pedidos?q=valeria')); // name given for the delivery
        $porCobrar->contactoWhatsapp->update(['nombre_perfil' => 'Ana Mamani', 'nombre' => 'Anita del live']);
        $this->assertCount(4, $ids('/admin/whatsapp/pedidos?q=mamani')); // WhatsApp name
        $this->assertCount(4, $ids('/admin/whatsapp/pedidos?q=anita')); // contact name
        $this->assertSame([], $ids('/admin/whatsapp/pedidos?q=70000001')); // not the phone number
        $this->assertSame([], $ids("/admin/whatsapp/pedidos?q={$entregado->id}")); // nor the order number
        $this->assertSame([], $ids('/admin/whatsapp/pedidos?q=San+Pedro')); // nor the pickup point
        $this->assertSame([$porCobrar->id], $ids("/admin/whatsapp/pedidos?pedido={$porCobrar->id}&q=valeria"));
        $this->assertSame([], $ids("/admin/whatsapp/pedidos?pedido={$pagado->id}&q=valeria"));

        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$pagado->id}/nota", ['nota' => 'Recoge su hermana'])->assertSessionHasNoErrors();
        $this->assertSame('Recoge su hermana', $pagado->fresh()->nota_interna);
        $this->assertSame([], $ids('/admin/whatsapp/pedidos?q=hermana')); // notes are not names
        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$pagado->id}/nota", ['nota' => ''])->assertSessionHasNoErrors();
        $this->assertNull($pagado->fresh()->nota_interna);

        $pdf = $this->actingAs($admin)->get('/admin/whatsapp/pedidos/etiquetas?estado=por_entregar');
        $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('etiquetas-por-entregar-', $pdf->headers->get('content-disposition'));
    }

    public function test_every_label_fits_its_box_however_long_its_texts_are(): void
    {
        $largo = fn (string $texto, int $letras) => mb_substr(str_repeat($texto.' ', 80), 0, $letras);
        $etiqueta = fn (array $datos) => $datos + ['sin_nombre_entrega' => false, 'telefono' => '71234567', 'punto' => 'El Prado', 'total' => 'Bs 35.00', 'falta' => null, 'nota' => null];
        $etiquetas = collect([
            $etiqueta(['id' => 1, 'nombre' => 'Ana Pérez']),
            $etiqueta(['id' => 2, 'nombre' => 'María Fernanda Gutiérrez Mamani de Quispe', 'punto' => 'Teleférico Morado, estación Obelisco, salida hacia la avenida Camacho', 'total' => 'Bs 1,250.00', 'falta' => 'Bs 650.00', 'nota' => 'Lleva dos collares y un juego de aretes; pidió bolsita de regalo y que se los entreguen juntos']),
            $etiqueta(['id' => 3, 'nombre' => 'Rosa Elena Choque Condori Vda. de Fernández Alanoca', 'sin_nombre_entrega' => true, 'telefono' => '+5491134567890', 'punto' => $largo('Zona Sur, calle 21 de Calacoto esquina Avenida Ballivián, frente al Megacenter', 180), 'total' => 'Bs 99,999.00', 'falta' => 'Bs 99,998.00', 'nota' => $largo('Entregar después de las 18:00', 160)]),
            // The longest the forms allow, words longer than a line, and a name with only emoji.
            $etiqueta(['id' => 99999, 'nombre' => $largo('Maximiliana Wilfreda Choquehuanca', 150), 'sin_nombre_entrega' => true, 'punto' => $largo('Avenida Mariscal Santa Cruz esquina Colón', 255), 'falta' => 'Bs 10.00', 'nota' => $largo('Regalo', 160)]),
            $etiqueta(['id' => 5, 'nombre' => str_repeat('W', 150), 'punto' => 'https://maps.app.goo.gl/AbCdEfGhIjKlMnOpQrStUvWxYz0123456789']),
            $etiqueta(['id' => 6, 'nombre' => '💕✨🌸', 'sin_nombre_entrega' => true, 'punto' => null, 'telefono' => null, 'nota' => '🎁']),
        ]);
        $todas = $etiquetas->concat($etiquetas)->values(); // 12 labels: two pages

        $etiquetasPdf = app(EtiquetasPdf::class);
        $pdf = $etiquetasPdf->crear($todas, 'Prueba', 'Tienda', 'hoy');

        // Measured in the PDF as drawn: no label is cut, so no row is pushed to another page either.
        $this->assertSame(2, $pdf->getDomPDF()->getCanvas()->get_page_count());
        $this->assertCount(12, $etiquetasPdf->altos());
        foreach ($etiquetasPdf->altos() as $i => $alto) {
            $this->assertLessThanOrEqual(EtiquetasPdf::ALTO, $alto, "La etiqueta del pedido #{$todas[$i]['id']} no entra.");
        }
        // A short label keeps its big letters: it isn't made smaller than it needs.
        $this->assertLessThan(100, $etiquetasPdf->altos()[0]);
    }

    // ── Cuando una persona atendió el chat ──────────────────────────────

    public function test_the_bot_reads_the_chat_before_telling_a_verified_payment_and_never_repeats_it(): void
    {
        $venta = $this->pedidoConQr(30, 'whatsapp/comprobante.jpg');
        $contacto = $venta->contactoWhatsapp;
        $contacto->update(['modo' => 'humano']);
        $admin = $this->admin();
        $this->actingAs($admin)->post("/admin/whatsapp/chats/{$contacto->id}/mensajes", ['texto' => 'Ya verificamos tu pago caserita, gracias! Buenas noches'])->assertSessionHasNoErrors();
        $enviados = count($this->enviosWhatsapp());

        // The person already said it: the bot reads the chat and writes nothing.
        $this->claude->respuestas = [FakeClaude::texto('[sin respuesta]')];
        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/verificar", ['avisar' => true])
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'en el chat ya se le había dicho'));
        $this->assertCount($enviados, $this->enviosWhatsapp());
        $llamada = $this->claude->llamadas[0];
        $this->assertSame([], $llamada['herramientas']);
        $ultimo = collect($llamada['mensajes'])->last()['content'];
        $this->assertStringContainsString("acaba de verificar el pago del pedido #{$venta->id}", end($ultimo)['text']);
        $this->assertStringContainsString('[Escrito por una persona del equipo] Ya verificamos tu pago', json_encode($llamada['mensajes'], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('pagado (el equipo ya verificó el pago)', $llamada['sistema'][1]);

        // Another order: the bot writes it, adapted to the chat.
        $otra = $this->pedidoConQr(25, 'whatsapp/comprobante2.jpg');
        $this->claude->respuestas = [FakeClaude::texto('¡Listo caserita! Tu pago del pedido está confirmado. ¿En qué punto lo recoges?')];
        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$otra->id}/verificar", ['avisar' => true])->assertSessionHasNoErrors();
        $this->assertStringStartsWith('¡Listo caserita!', collect($this->enviosWhatsapp())->last()['text']['body']);

        // Unticked: nobody writes, not even the bot.
        $tercera = $this->pedidoConQr(20, 'whatsapp/comprobante3.jpg');
        $llamadas = count($this->claude->llamadas);
        $enviados = count($this->enviosWhatsapp());
        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$tercera->id}/verificar", ['avisar' => false])->assertSessionHasNoErrors();
        $this->assertSame('pagado', $tercera->fresh()->estado);
        $this->assertCount($llamadas, $this->claude->llamadas);
        $this->assertCount($enviados, $this->enviosWhatsapp());
    }

    public function test_the_qr_the_team_sent_before_the_order_is_used_with_the_receipt_that_came_after(): void
    {
        $qr = QrCobro::create(['monto' => 0, 'url_imagen' => 'qr/libre.png', 'reutilizable' => true]);
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now(), 'ultimo_mensaje_at' => now(), 'modo' => 'bot']);
        $collar = $this->captura($contacto, 'mio 35', 'whatsapp/2026/12/collar.jpg');
        $admin = $this->admin();

        // The person sends the QR with the chat's button: it is the QR, and they now attend the chat.
        $this->actingAs($admin)->postJson("/admin/whatsapp/chats/{$contacto->id}/qr")->assertOk()->assertJsonPath('error', null);
        $this->assertSame('humano', $contacto->fresh()->modo);
        $this->assertSame($qr->id, WhatsappMensaje::where('direccion', 'saliente')->latest('id')->first()->datos['qr']);

        // The receipt arrives before there is any order: nothing to attach it to yet.
        $this->webhook([$this->imagen('wamid.2')]);
        $comprobante = WhatsappMensaje::where('direccion', 'entrante')->latest('id')->value('url_media');

        // The order form knows, and creating the order uses that QR and that receipt, without sending another QR.
        $this->actingAs($admin)->getJson("/admin/whatsapp/chats/{$contacto->id}/capturas")->assertJsonPath('qr_del_chat.libre', true);
        $imagenes = collect($this->enviosWhatsapp())->where('type', 'image')->count();
        $this->actingAs($admin)->postJson("/admin/whatsapp/chats/{$contacto->id}/pedidos", ['productos' => [['descripcion' => 'Collar', 'precio' => 35, 'cantidad' => 1, 'imagen' => $collar->id]], 'enviar_qr' => true])
            ->assertOk()->assertJsonPath('aviso', fn ($a) => str_contains($a, 'Se usó el QR que ya le enviaste') && str_contains($a, 'comprobante'));

        $venta = Venta::firstOrFail();
        $this->assertSame($qr->id, $venta->id_qr);
        $this->assertSame($comprobante, $venta->url_comprobante);
        $this->assertSame($imagenes, collect($this->enviosWhatsapp())->where('type', 'image')->count());
        $this->actingAs($admin)->getJson("/admin/whatsapp/chats/{$contacto->id}/capturas")->assertJsonPath('qr_del_chat', null);
    }

    public function test_a_qr_photo_uploaded_by_hand_is_recognised_and_the_bot_does_not_send_it_again(): void
    {
        $imagen = $this->png(300, 300);
        Storage::disk('public')->put('qr/libre.png', $imagen);
        QrCobro::create(['monto' => 0, 'url_imagen' => 'qr/libre.png', 'reutilizable' => true]);
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now(), 'ultimo_mensaje_at' => now(), 'modo' => 'humano', 'aprobacion' => 'aprobado']);

        $this->enviarDesdeElPanel($contacto, ['texto' => 'Aquí tienes el QR caserita', 'archivos' => [UploadedFile::fake()->createWithContent('qr.png', $imagen)]])->assertOk();
        $this->actingAs($this->admin())->post("/admin/whatsapp/chats/{$contacto->id}/modo", ['modo' => 'bot']);

        $this->claude->respuestas = [
            fn () => FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Aretes', 'precio' => 20, 'cantidad' => 1, 'imagen' => WhatsappMensaje::where('direccion', 'entrante')->value('id')]]]),
            FakeClaude::texto('¡Gracias! Tu total es Bs 20, págalo con el QR que te enviamos.'),
        ];
        $this->webhook([$this->imagen('wamid.1', 'mio 20')]);

        $this->assertStringContainsString('ya le envió el QR de monto libre', $this->resultadoHerramienta(1)['datos']['qr']);
        $this->assertSame(1, collect($this->enviosWhatsapp())->where('type', 'image')->count()); // only the person's
        $this->assertNotNull(Venta::firstOrFail()->id_qr);
        // The bot read that the person had sent the QR.
        $this->assertStringContainsString('[Escrito por una persona del equipo] [Se envió el QR de pago de monto libre: Aquí tienes el QR caserita]', json_encode($this->claude->llamadas[0]['mensajes'], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('todavía sin pedido registrado: no hace falta enviar otro', $this->claude->llamadas[0]['sistema'][1]);
    }

    public function test_an_open_amount_qr_is_not_sent_again_when_the_total_changes(): void
    {
        QrCobro::create(['monto' => 0, 'url_imagen' => 'qr/libre.png', 'reutilizable' => true]);
        $this->claude->respuestas = [
            fn () => FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Aretes', 'precio' => 20, 'cantidad' => 1, 'imagen' => WhatsappMensaje::where('direccion', 'entrante')->value('id')]]]),
            FakeClaude::texto('Te envié el QR.'),
            fn () => FakeClaude::herramienta('registrar_pedido', ['productos' => [
                ['descripcion' => 'Aretes', 'precio' => 20, 'cantidad' => 1, 'imagen' => WhatsappMensaje::where('direccion', 'entrante')->orderBy('id')->value('id')],
                ['descripcion' => 'Anillo', 'precio' => 15, 'cantidad' => 1, 'imagen' => WhatsappMensaje::where('direccion', 'entrante')->latest('id')->value('id')],
            ]]),
            FakeClaude::texto('Ahora tu total es Bs 35.'),
        ];

        $this->webhook([$this->imagen('wamid.1', 'mio 20')]);
        $this->webhook([$this->imagen('wamid.2', 'mio 15 también')]);

        $this->assertSame(1, collect($this->enviosWhatsapp())->where('type', 'image')->count());
        $this->assertStringContainsString('ya tiene el QR de monto libre', $this->resultadoHerramienta(3)['datos']['qr']);
        $this->assertEquals(35, (float) Venta::firstOrFail()->monto_total);

        // From the panel, a new total with that QR only tells the amount.
        $venta = Venta::firstOrFail();
        $this->actingAs($this->admin())->postJson("/admin/whatsapp/pedidos/{$venta->id}/editar", ['productos' => [['descripcion' => 'Aretes', 'precio' => 25, 'cantidad' => 1]], 'enviar_qr' => true])
            ->assertOk()->assertJsonPath('aviso', fn ($a) => str_contains($a, 'sin enviarle otro QR'));
        $this->assertSame(1, collect($this->enviosWhatsapp())->where('type', 'image')->count());
        $this->assertStringContainsString('ahora es de Bs 25.00', collect($this->enviosWhatsapp())->last()['text']['body']);
    }

    // ── El bot lee las capturas ─────────────────────────────────────────

    public function test_claude_sees_the_latest_screenshots_made_smaller(): void
    {
        $this->archivo = $this->png(1080, 2400);

        $this->webhook([$this->imagen('wamid.1')]);

        $imagenes = $this->imagenesEnviadas(0);
        $this->assertCount(1, $imagenes);
        $this->assertSame('image/webp', $imagenes[0]['source']['mediaType']);
        [$ancho, $alto] = getimagesizefromstring(base64_decode($imagenes[0]['source']['data']));
        $this->assertSame([706, 1568], [$ancho, $alto]);
        // Right after its "[Imagen N …]", so Claude knows its number.
        $bloques = collect($this->claude->llamadas[0]['mensajes'])->last()['content'];
        $this->assertStringStartsWith('[Imagen ', $bloques[array_search($imagenes[0], $bloques, true) - 1]['text']);
        $this->assertStringContainsString('busca sobre todo "mio" con un precio, o solo el precio', implode("\n", $this->claude->llamadas[0]['sistema']));

        // Only the 4 most recent go: older ones stay as text.
        foreach (range(2, 6) as $n) {
            $this->webhook([$this->imagen("wamid.{$n}")]);
        }
        $this->assertCount(4, $this->imagenesEnviadas(count($this->claude->llamadas) - 1));
    }

    public function test_receipts_reach_claude_only_with_their_switch_and_the_switch_turns_screenshots_off(): void
    {
        Ajuste::guardar(['chatbot_leer_comprobantes' => '0']);
        $this->archivo = $this->png(800, 1200);
        $venta = $this->pedidoConQr(30);

        $this->webhook([$this->imagen('wamid.1')]); // after the QR, without "mio": the receipt

        $this->assertNotSame('', (string) $venta->fresh()->url_comprobante);
        $this->assertSame([], $this->imagenesEnviadas(0));
        $this->assertNotContains('revisar_comprobante', array_column($this->claude->llamadas[0]['herramientas'], 'name'));
        $this->assertStringContainsString('dile que el equipo revisa el pago', $this->claude->llamadas[0]['sistema'][0]);

        $this->webhook([$this->imagen('wamid.2', 'mio 35')]);
        $this->assertCount(1, $this->imagenesEnviadas(1));

        Ajuste::guardar(['chatbot_leer_imagenes' => '0']);
        $this->webhook([$this->imagen('wamid.3', 'mio 40')]);
        $this->assertSame([], $this->imagenesEnviadas(2));
        $this->assertStringContainsString('No ves las imágenes', implode("\n", $this->claude->llamadas[2]['sistema']));
    }

    private function png(int $ancho, int $alto): string
    {
        $imagen = imagecreatetruecolor($ancho, $alto);
        imagefill($imagen, 0, 0, imagecolorallocate($imagen, 240, 200, 210));
        ob_start();
        imagepng($imagen);

        return ob_get_clean();
    }

    private function imagenesEnviadas(int $llamada): array
    {
        return collect($this->claude->llamadas[$llamada]['mensajes'])->flatMap(fn ($m) => is_array($m['content']) ? $m['content'] : [])
            ->filter(fn ($b) => is_array($b) && ($b['type'] ?? '') === 'image')->values()->all();
    }

    // ── El bot lee el comprobante y sigue con la venta ──────────────────

    /** The bot's reading of the receipt, sent as revisar_comprobante for the latest customer image. */
    private function leeElComprobante(array $lectura): \Closure
    {
        return fn () => FakeClaude::herramienta('revisar_comprobante', ['imagen' => WhatsappMensaje::where('tipo', 'imagen')->latest('id')->value('id')] + $lectura);
    }

    public function test_the_bot_reads_a_matching_receipt_and_goes_on_with_the_delivery(): void
    {
        $this->archivo = $this->png(800, 1200);
        $venta = $this->pedidoConQr(30);
        $this->claude->respuestas = [
            $this->leeElComprobante(['es_comprobante' => true, 'monto' => 30, 'fecha' => now('America/La_Paz')->toDateString()]),
            FakeClaude::texto('¡Gracias caserita! Recibimos tu comprobante. ¿En qué punto quieres recoger tu pedido y a nombre de quién?'),
        ];

        $this->webhook([$this->imagen('wamid.1')]);

        // Claude saw the receipt and knew which order it belongs to.
        $this->assertCount(1, $this->imagenesEnviadas(0));
        $this->assertStringContainsString("guardada como comprobante del pedido #{$venta->id}", json_encode($this->claude->llamadas[0]['mensajes'], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('revisar_comprobante', $this->claude->llamadas[0]['sistema'][0]);

        $resultado = $this->resultadoHerramienta(1);
        $this->assertFalse($resultado['error']);
        $this->assertStringContainsString('cuadra', $resultado['datos']['resultado']);
        $this->assertStringContainsString('Sigue ahora con la entrega', $resultado['datos']['resultado']);

        // The sale goes on: the bot still attends, the payment still waits for a person.
        $contacto = WhatsappContacto::firstOrFail();
        $this->assertSame('bot', $contacto->modo);
        $venta->refresh();
        $this->assertSame('pendiente', $venta->estado);
        $this->assertTrue($venta->lectura_comprobante['cuadra']);
        $this->assertSame(30.0, (float) $venta->lectura_comprobante['monto']);
        $this->assertStringContainsString('¿En qué punto', collect($this->enviosWhatsapp())->last()['text']['body']);

        // The next time, the bot knows it already read it.
        $this->claude->respuestas = [FakeClaude::texto('Perfecto.')];
        $this->webhook([$this->texto('Gracias', 'wamid.2')]);
        $this->assertStringContainsString('ya lo revisaste: cuadra', $this->claude->llamadas[2]['sistema'][1]);

        // The team sees what the bot read, under the receipt.
        $this->actingAs($this->admin())->get('/admin/whatsapp/pedidos')->assertInertia(fn ($pagina) => $pagina
            ->where('pedidos.data.0.lectura.cuadra', true)
            ->where('pedidos.data.0.lectura.monto', 30)
            ->etc());
    }

    public function test_a_receipt_that_does_not_match_goes_to_a_person(): void
    {
        $this->archivo = $this->png(800, 1200);
        $venta = $this->pedidoConQr(30);
        $this->claude->respuestas = [
            $this->leeElComprobante(['es_comprobante' => true, 'monto' => 20, 'fecha' => now('America/La_Paz')->subDays(5)->toDateString()]),
            FakeClaude::texto('Gracias caserita, el equipo revisa tu pago en un momento.'),
        ];

        $this->webhook([$this->imagen('wamid.1')]);

        $resultado = $this->resultadoHerramienta(1)['datos']['resultado'];
        $this->assertStringContainsString('no cuadra', $resultado);
        $this->assertStringContainsString('No sigas con la entrega', $resultado);

        $contacto = WhatsappContacto::firstOrFail();
        $this->assertSame('humano', $contacto->modo);
        $this->assertStringContainsString("Revisar el comprobante del pedido #{$venta->id}", $contacto->motivo_humano);
        $this->assertStringContainsString('pagó Bs 20.00 y falta Bs 30.00', $contacto->motivo_humano);
        $this->assertStringContainsString('no de hoy ni de ayer', $contacto->motivo_humano);
        $this->assertFalse($venta->fresh()->lectura_comprobante['cuadra']);
        $this->assertSame('Gracias caserita, el equipo revisa tu pago en un momento.', collect($this->enviosWhatsapp())->last()['text']['body']);
    }

    public function test_a_qr_or_unreadable_image_is_not_taken_as_a_payment(): void
    {
        $this->archivo = $this->png(800, 1200);
        $venta = $this->pedidoConQr(30);
        $this->claude->respuestas = [$this->leeElComprobante(['es_comprobante' => false])];

        $this->webhook([$this->imagen('wamid.1')]);

        $this->assertStringContainsString('no parece un comprobante de pago', WhatsappContacto::firstOrFail()->motivo_humano);
        $this->assertStringContainsString('no se lee el monto', $venta->fresh()->lectura_comprobante['problemas'][1]);
    }

    public function test_the_local_model_never_gets_the_receipt_tool(): void
    {
        Ajuste::guardar(['chatbot_proveedor' => 'local']);
        $this->assertFalse(\App\Services\Chatbot\Capturas::comprobantesActivos());

        Ajuste::guardar(['chatbot_proveedor' => 'claude']);
        $this->assertTrue(\App\Services\Chatbot\Capturas::comprobantesActivos());
    }

    public function test_delivery_data_given_before_there_is_an_order_goes_into_the_order(): void
    {
        QrCobro::create(['monto' => 0, 'url_imagen' => 'qr/libre.png', 'reutilizable' => true]);
        $this->claude->respuestas = [
            FakeClaude::herramienta('guardar_datos_entrega', ['nombre_completo' => 'Daniela Villanueva', 'punto_entrega' => 'El Ceibo']),
            FakeClaude::texto('Gracias Daniela, anoté El Ceibo.'),
        ];

        $this->webhook([$this->texto('Daniela Villanueva, en el Ceibo')]);

        // No order yet: the data is kept and the chat does not go to a person.
        $contacto = WhatsappContacto::firstOrFail();
        $this->assertSame('bot', $contacto->modo);
        $this->assertFalse($this->resultadoHerramienta(1)['error']);
        $this->assertStringContainsString('usa registrar_pedido', $this->resultadoHerramienta(1)['datos']['guardado']);
        $this->assertSame('El Ceibo', $contacto->entrega_pendiente['punto']);

        // The order made later (here by the bot) takes it.
        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Tono 1', 'precio' => 21, 'cantidad' => 1]]]),
            FakeClaude::texto('Listo.'),
        ];
        $this->webhook([$this->texto('mio 21 tono 1', 'wamid.2')]);

        $venta = Venta::firstOrFail();
        $this->assertSame(['Daniela Villanueva', 'El Ceibo'], [$venta->nombre_entrega, $venta->punto_entrega]);
        $this->assertNull($contacto->fresh()->entrega_pendiente);
    }

    // ── Fotos del equipo en los pedidos ─────────────────────────────────

    public function test_an_order_can_use_photos_the_team_sent_or_uploads(): void
    {
        $admin = $this->admin();
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now()]);
        $libre = QrCobro::create(['monto' => 0, 'url_imagen' => 'qr/libre.png', 'reutilizable' => true]);
        $mia = $contacto->mensajes()->create(['direccion' => 'saliente', 'autor' => 'humano', 'tipo' => 'imagen', 'url_media' => 'whatsapp/2026/12/aretes.jpg', 'estado' => 'enviado']);
        $qr = $contacto->mensajes()->create(['direccion' => 'saliente', 'autor' => 'humano', 'tipo' => 'imagen', 'url_media' => 'qr/libre.png', 'estado' => 'enviado', 'datos' => ['qr' => $libre->id]]);
        $cliente = $this->captura($contacto, 'mio 35');

        // The chat's photos: the customer's and the team's, never the payment QR.
        $capturas = collect($this->actingAs($admin)->getJson("/admin/whatsapp/chats/{$contacto->id}/capturas")->json('capturas'));
        $this->assertEqualsCanonicalizing([$mia->id, $cliente->id], $capturas->pluck('id')->all());
        $this->assertSame('equipo', $capturas->firstWhere('id', $mia->id)['de']);
        $this->assertSame('cliente', $capturas->firstWhere('id', $cliente->id)['de']);

        // A photo uploaded from the computer: made light and kept for the order, not sent to the chat.
        $subida = $this->actingAs($admin)->post('/admin/whatsapp/pedidos/foto', ['foto' => UploadedFile::fake()->createWithContent('anillo.png', $this->png(2400, 2400))])
            ->assertOk()->json();
        $this->assertMatchesRegularExpression('#^pedidos/[A-Za-z0-9]{40}\.webp$#', $subida['foto']);
        Storage::disk('public')->assertExists($subida['foto']);
        $this->assertSame([], $this->enviosWhatsapp());

        $this->actingAs($admin)->postJson("/admin/whatsapp/chats/{$contacto->id}/pedidos", ['productos' => [
            ['descripcion' => 'Aretes', 'precio' => 30, 'cantidad' => 1, 'imagen' => $mia->id],
            ['descripcion' => 'Anillo', 'precio' => 25, 'cantidad' => 1, 'foto' => $subida['foto']],
            ['descripcion' => 'Collar', 'precio' => 35, 'cantidad' => 1, 'imagen' => $cliente->id],
        ]])->assertOk();

        $venta = Venta::firstOrFail();
        $this->assertSame(['whatsapp/2026/12/aretes.jpg', $subida['foto'], 'whatsapp/2026/12/collar.jpg'], array_column($venta->items_live, 'imagen'));

        // Editing it brings each photo back as it was chosen.
        $edicion = $this->actingAs($admin)->get('/admin/whatsapp/pedidos')->viewData('page')['props']['pedidos']['data'][0]['edicion']['productos'];
        $this->assertSame([$mia->id, null, $cliente->id], array_column($edicion, 'imagen'));
        $this->assertSame([null, $subida['foto'], null], array_column($edicion, 'foto'));

        // The QR is not a product photo, and only uploaded photos of this folder are accepted.
        $this->actingAs($admin)->postJson("/admin/whatsapp/chats/{$contacto->id}/pedidos", ['productos' => [['precio' => 10, 'cantidad' => 1, 'imagen' => $qr->id]]])->assertStatus(422);
        $this->actingAs($admin)->postJson("/admin/whatsapp/chats/{$contacto->id}/pedidos", ['productos' => [['precio' => 10, 'cantidad' => 1, 'foto' => '../.env']]])
            ->assertStatus(422)->assertJsonPath('error', 'No se encontró la foto subida. Súbela de nuevo.');
        $this->actingAs($admin)->post('/admin/whatsapp/pedidos/foto', ['foto' => UploadedFile::fake()->create('nota.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
    }

    // ── Precio mínimo y avisos al equipo (app instalable) ───────────────

    public function test_a_price_below_the_minimum_goes_to_a_person_unless_the_team_wrote_it(): void
    {
        QrCobro::create(['monto' => 0, 'url_imagen' => 'qr/libre.png', 'reutilizable' => true]);
        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Producto del live', 'precio' => 2, 'cantidad' => 1]]]),
            FakeClaude::texto('En un momento alguien del equipo te confirma.'),
        ];
        $this->webhook([$this->texto('mio 2')]); // most likely 20

        $contacto = WhatsappContacto::firstOrFail();
        $this->assertDatabaseCount('ventas', 0);
        $this->assertSame('humano', $contacto->modo);
        $this->assertStringContainsString('precio de Bs 2, más bajo que el mínimo normal de Bs 10', $contacto->motivo_humano);
        $this->assertEquals(2, $contacto->pedido_por_revisar['productos'][0]['precio']);

        // The team says it really is Bs 5: then it is trusted.
        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Llavero', 'precio' => 5, 'cantidad' => 1]]]),
            FakeClaude::texto('Te envié el QR.'),
        ];
        $this->actingAs($this->admin())->postJson("/admin/whatsapp/chats/{$contacto->id}/nota-bot", ['texto' => 'Es un llavero de 5 Bs, sí cuesta 5', 'responder' => true])->assertOk();
        $this->assertEquals(5, (float) Venta::firstOrFail()->monto_total);

        // 0 turns the minimum off.
        Ajuste::guardar(['chatbot_precio_minimo' => '0']);
        $this->assertSame('0', \App\Services\Chatbot\Ajustes::get('chatbot_precio_minimo'));
    }

    public function test_push_messages_are_encrypted_as_the_web_push_standard_says(): void
    {
        // RFC 8291, appendix A: same keys and salt must give the same bytes.
        $b = fn (string $t) => WebPush::decodificar($t);
        $cuerpo = app(WebPush::class)->cifrar(
            $b('V2hlbiBJIGdyb3cgdXAsIEkgd2FudCB0byBiZSBhIHdhdGVybWVsb24'),
            $b('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'),
            $b('BTBZMqHH6r4Tts7J_aSIgg'),
            $b('DGv6ra1nlYgDCS1FRnbzlw'),
            [$b('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'), $b('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8')],
        );

        $this->assertSame(
            'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8'
            .'8pfeW0KbunFT06SuDKoJH9Ql87S1QUrdirN6GcG7sFz1y1sqLgVi1VhjVkHsUoEsbI_0LpXMuGvnzQ',
            WebPush::codificar(substr($cuerpo, 0, 86)).WebPush::codificar(substr($cuerpo, 86)),
        );
    }

    public function test_the_team_gets_a_notification_on_their_phones_when_the_bot_hands_a_chat_over(): void
    {
        $admin = $this->admin();
        $telefono = $this->navegador();
        $this->actingAs($admin)->postJson('/admin/avisos/suscripcion', $telefono['suscripcion'])->assertOk();
        PushSuscripcion::create(['id_cliente' => $admin->id, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/vieja', 'endpoint_hash' => PushSuscripcion::hash('https://fcm.googleapis.com/fcm/send/vieja'), 'p256dh' => $telefono['suscripcion']['keys']['p256dh'], 'auth' => $telefono['suscripcion']['keys']['auth']]);

        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Producto del live', 'precio' => 2, 'cantidad' => 1]]]),
            FakeClaude::texto('En un momento alguien del equipo te confirma.'),
        ];
        $this->webhook([$this->texto('mio 2')]);
        $contacto = WhatsappContacto::firstOrFail();

        $envio = $this->enviosPush()->first(fn ($p) => str_ends_with($p->url(), '/abc123'));
        $this->assertNotNull($envio);
        $this->assertSame('aes128gcm', $envio->header('Content-Encoding')[0]);
        $this->assertStringStartsWith('vapid t=', $envio->header('Authorization')[0]);
        $this->assertStringEndsWith(', k='.app(WebPush::class)->clavePublica(), $envio->header('Authorization')[0]);

        // Only the phone can read it, and it says what happened and where to go.
        $aviso = json_decode($this->descifrar($envio->body(), $telefono), true);
        $this->assertSame('Ana necesita a una persona', $aviso['titulo']);
        $this->assertStringContainsString('más bajo que el mínimo normal de Bs 10', $aviso['texto']);
        $this->assertSame("/admin/whatsapp?c={$contacto->id}", $aviso['url']);

        // The phone whose browser dropped the notifications is forgotten.
        $this->assertSame(['https://fcm.googleapis.com/fcm/send/abc123'], PushSuscripcion::pluck('endpoint')->all());
        $this->assertNotNull(PushSuscripcion::first()->ultimo_envio_at);
    }

    public function test_a_payment_receipt_notifies_the_team(): void
    {
        $venta = $this->pedidoConQr(30);
        $venta->contactoWhatsapp->update(['modo' => 'humano', 'nombre_perfil' => 'Ana']);
        $telefono = $this->navegador();
        $this->actingAs($this->admin())->postJson('/admin/avisos/suscripcion', $telefono['suscripcion'])->assertOk();

        $this->webhook([$this->imagen('wamid.2')]);

        $this->assertSame('whatsapp/'.now()->format('Y/m').'/', substr((string) $venta->fresh()->url_comprobante, 0, 17));
        $aviso = json_decode($this->descifrar($this->enviosPush()->sole()->body(), $telefono), true);
        $this->assertSame("Comprobante del pedido #{$venta->id}", $aviso['titulo']);
        $this->assertSame('Ana envió el comprobante de Bs 30.00. Revisa el pago.', $aviso['texto']);
        $this->assertSame('/admin/whatsapp/pedidos?pedido='.$venta->id, $aviso['url']);
    }

    public function test_each_phone_turns_its_notifications_on_tests_them_and_turns_them_off(): void
    {
        $admin = $this->admin();
        $telefono = $this->navegador();
        $endpoint = $telefono['suscripcion']['endpoint'];

        // The site's key is made once; its private half is stored encrypted.
        $clave = $this->actingAs($admin)->getJson('/admin/avisos/clave')->assertOk()->json('clave');
        $this->assertSame(65, strlen(WebPush::decodificar($clave)));
        $this->assertSame($clave, $this->actingAs($admin)->getJson('/admin/avisos/clave')->json('clave'));
        $this->assertStringNotContainsString('PRIVATE KEY', (string) Ajuste::find('push_vapid_privada')->valor);

        // Only real push services, over https.
        $otro = $telefono['suscripcion'];
        $this->actingAs($admin)->postJson('/admin/avisos/suscripcion', ['endpoint' => 'https://intranet.local/x'] + $otro)->assertStatus(422);
        $this->actingAs($admin)->postJson('/admin/avisos/suscripcion', ['endpoint' => 'http://fcm.googleapis.com/fcm/send/x'] + $otro)->assertJsonValidationErrors('endpoint');
        $this->actingAs($admin)->postJson('/admin/avisos/suscripcion', ['endpoint' => $endpoint, 'keys' => []])->assertJsonValidationErrors(['keys.p256dh', 'keys.auth']);
        $this->assertDatabaseCount('push_suscripciones', 0);

        $this->actingAs($admin)->postJson('/admin/avisos/suscripcion', $telefono['suscripcion'])->assertOk();
        $this->actingAs($admin)->postJson('/admin/avisos/suscripcion', $telefono['suscripcion'])->assertOk(); // again: same device
        $this->assertDatabaseCount('push_suscripciones', 1);

        $this->actingAs($admin)->postJson('/admin/avisos/probar', ['endpoint' => $endpoint])->assertOk();
        $this->assertSame('Avisos activados ✓', json_decode($this->descifrar($this->enviosPush()->sole()->body(), $telefono), true)['titulo']);

        $this->actingAs($admin)->deleteJson('/admin/avisos/suscripcion', ['endpoint' => $endpoint])->assertOk();
        $this->assertDatabaseCount('push_suscripciones', 0);
        $this->actingAs($admin)->postJson('/admin/avisos/probar', ['endpoint' => $endpoint])->assertStatus(422);

        // Customers can't: they are sent away from the panel.
        $this->actingAs(Cliente::factory()->create(['role' => 'cliente']))->postJson('/admin/avisos/suscripcion', $telefono['suscripcion'])->assertRedirect();
        $this->assertDatabaseCount('push_suscripciones', 0);
    }

    /** A browser's own keys and the subscription it would give the page. */
    private function navegador(): array
    {
        $privada = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($privada)['ec'];
        $publica = "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $secreto = random_bytes(16);

        return ['privada' => $privada, 'publica' => $publica, 'secreto' => $secreto, 'suscripcion' => [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123',
            'keys' => ['p256dh' => WebPush::codificar($publica), 'auth' => WebPush::codificar($secreto)],
        ]];
    }

    private function enviosPush()
    {
        return collect(Http::recorded())->map(fn ($par) => $par[0])->filter(fn ($r) => str_contains($r->url(), 'fcm.googleapis.com'))->values();
    }

    /** What the browser does with a push message (RFC 8291), with its private key. */
    private function descifrar(string $cuerpo, array $navegador): string
    {
        $sal = substr($cuerpo, 0, 16);
        $largo = ord($cuerpo[20]);
        $publicaServidor = substr($cuerpo, 21, $largo);
        $cifrado = substr($cuerpo, 21 + $largo);
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$publicaServidor), 64, "\n")."-----END PUBLIC KEY-----\n";

        $compartido = openssl_pkey_derive(openssl_pkey_get_public($pem), $navegador['privada'], 32);
        $ikm = hash_hkdf('sha256', $compartido, 32, "WebPush: info\0".$navegador['publica'].$publicaServidor, $navegador['secreto']);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $sal);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $sal);
        $plano = openssl_decrypt(substr($cifrado, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($cifrado, -16));
        $this->assertNotFalse($plano, 'El navegador no pudo descifrar el aviso.');
        $this->assertSame("\x02", substr($plano, -1));

        return substr($plano, 0, -1);
    }

    // ── Modelo local de respaldo (Ollama) ───────────────────────────────

    private function usarModeloLocal(string $proveedor = 'local', string $respaldo = '1'): void
    {
        config(['chatbot.local.url' => 'https://ia.test', 'chatbot.local.cf_access_id' => 'id.access', 'chatbot.local.cf_access_secret' => 'secreto-access']);
        Ajuste::guardar(['chatbot_proveedor' => $proveedor, 'chatbot_respaldo' => $respaldo, 'chatbot_local_modelo' => 'gemma4:e4b']);
        $this->app->instance(ClienteClaude::class, new ClienteConRespaldo($this->claude, app(ModeloLocal::class)));
    }

    private static function ollama(string $texto = '', array $herramientas = []): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response([
            'model' => 'gemma4:e4b',
            'message' => ['role' => 'assistant', 'content' => $texto]
                + ($herramientas ? ['tool_calls' => array_map(fn ($h) => ['function' => ['name' => $h[0], 'arguments' => $h[1]]], $herramientas)] : []),
            'done' => true,
            'prompt_eval_count' => 900,
            'eval_count' => 40,
        ]);
    }

    private function pedidosAlModeloLocal(): array
    {
        return collect(Http::recorded(fn ($r) => str_contains($r->url(), 'ia.test/api/chat')))->map(fn ($par) => $par[0])->values()->all();
    }

    public function test_the_local_model_takes_the_order_with_the_same_tools(): void
    {
        $this->usarModeloLocal();
        QrCobro::create(['monto' => 20, 'url_imagen' => 'qr/20.png', 'reutilizable' => true]);
        $this->ollama = [
            self::ollama('', [['registrar_pedido', ['productos' => [['descripcion' => 'Producto del live', 'precio' => 20, 'cantidad' => 1]]]]]),
            self::ollama("<think>registrado</think>Buenas noches caserita, te adjunto el QR para el pago de tu producto."),
        ];

        $this->webhook([$this->texto('mio 20')]);

        $this->assertCount(0, $this->claude->llamadas);
        $this->assertEquals(20, (float) Venta::firstOrFail()->monto_total);
        [$imagenQr] = $this->enviosWhatsapp();
        $this->assertCount(1, $this->enviosWhatsapp());
        $this->assertStringEndsWith('/storage/qr/20.png', $imagenQr['image']['link']);
        $this->assertSame('Buenas noches caserita, te adjunto el QR para el pago de tu producto.', $imagenQr['image']['caption']);

        [$primero, $segundo] = $this->pedidosAlModeloLocal();
        $this->assertSame('id.access', $primero->header('CF-Access-Client-Id')[0]);
        $this->assertSame('secreto-access', $primero->header('CF-Access-Client-Secret')[0]);
        $this->assertSame('gemma4:e4b', $primero['model']);
        $this->assertFalse($primero['stream']);
        $this->assertFalse($primero['think']);
        $this->assertSame('system', $primero['messages'][0]['role']);
        $this->assertStringContainsString('mio', $primero['messages'][0]['content']);
        $this->assertSame(['role' => 'user', 'content' => 'mio 20'], $primero['messages'][1]);
        $this->assertSame(['registrar_pedido', 'guardar_datos_entrega', 'pasar_a_persona'], array_column(array_column($primero['tools'], 'function'), 'name'));
        $this->assertSame('object', $primero['tools'][0]['function']['parameters']['type']);

        // The second request carries the tool call and its result, in Ollama's format.
        $segundo = json_decode($segundo->body(), true);
        $this->assertSame('registrar_pedido', $segundo['messages'][2]['tool_calls'][0]['function']['name']);
        $this->assertSame(20, $segundo['messages'][2]['tool_calls'][0]['function']['arguments']['productos'][0]['precio']);
        $this->assertSame('tool', $segundo['messages'][3]['role']);
        $this->assertSame('registrar_pedido', $segundo['messages'][3]['tool_name']);
        $this->assertStringContainsString('QR de pago por Bs 20.00', $segundo['messages'][3]['content']);

        $this->assertDatabaseHas('chatbot_uso_diario', ['llamadas_local' => 2, 'llamadas' => 0, 'respuestas' => 1]);
    }

    public function test_when_claude_fails_the_local_model_answers(): void
    {
        $this->usarModeloLocal('claude');
        $this->claude->error = new RuntimeException('Anthropic no responde');
        $this->ollama = [self::ollama('¡Hola caserita! ¿Qué producto te gustó?')];

        $this->webhook([$this->texto('hola')]);

        $this->assertCount(1, $this->claude->llamadas);
        $this->assertSame('¡Hola caserita! ¿Qué producto te gustó?', $this->enviosWhatsapp()[0]['text']['body']);
        $this->assertSame('bot', WhatsappContacto::first()->modo);
    }

    public function test_when_the_computer_is_off_claude_answers(): void
    {
        $this->usarModeloLocal('local');
        $this->ollama = [Http::response('Bad gateway', 530)];
        $this->claude->respuestas = [FakeClaude::texto('Hola caserita')];

        $this->webhook([$this->texto('hola')]);

        $this->assertCount(1, $this->claude->llamadas);
        $this->assertSame('Hola caserita', $this->enviosWhatsapp()[0]['text']['body']);
    }

    public function test_without_backup_a_failure_goes_to_a_person(): void
    {
        $this->usarModeloLocal('local', '0');
        $this->ollama = [Http::response('Bad gateway', 530)];

        $this->webhook([$this->texto('hola')]);

        $this->assertCount(0, $this->claude->llamadas);
        $this->assertSame('humano', WhatsappContacto::first()->modo);
        $this->assertSame([], $this->enviosWhatsapp());
    }

    public function test_a_backup_that_was_never_set_up_is_not_called(): void
    {
        $this->app->instance(ClienteClaude::class, new ClienteConRespaldo($this->claude, app(ModeloLocal::class)));
        $this->claude->error = new RuntimeException('Anthropic no responde');

        $this->webhook([$this->texto('hola')]);

        $this->assertSame([], $this->pedidosAlModeloLocal());
        $this->assertSame('humano', WhatsappContacto::first()->modo);
    }

    public function test_staff_switch_the_model_from_the_panel_and_test_the_connection(): void
    {
        $this->usarModeloLocal('claude');
        $admin = $this->admin();

        $this->actingAs($admin)->post('/admin/whatsapp/proveedor', ['proveedor' => 'local'])->assertSessionHas('status');
        $this->assertSame('local', ClienteConRespaldo::proveedor());
        $this->actingAs($admin)->get('/admin/whatsapp')->assertInertia(fn ($p) => $p
            ->where('configuracion.proveedor', 'local')
            ->where('configuracion.local_modelo', 'gemma4:e4b')
            ->where('configuracion.local_protegido', true));

        // Connected, with the model installed.
        $this->ollama = [Http::response(['models' => [['name' => 'gemma4:e4b']]]), self::ollama('listo')];
        $this->actingAs($admin)->post('/admin/whatsapp/modelo-local/probar')->assertSessionHas('status', fn ($s) => str_contains($s, 'Conectado con gemma4:e4b'));

        // The computer does not have that model.
        $this->ollama = [Http::response(['models' => [['name' => 'gemma4:e2b']]])];
        $this->actingAs($admin)->post('/admin/whatsapp/modelo-local/probar')->assertSessionHasErrors(['modelo_local' => 'La computadora responde, pero no tiene el modelo gemma4:e4b. Tiene: gemma4:e2b. Descárgalo con: ollama pull gemma4:e4b']);

        // Cloudflare Access sends a login page instead.
        $this->ollama = [Http::response('', 302, ['Location' => 'https://equipo.cloudflareaccess.com/login'])];
        $this->actingAs($admin)->post('/admin/whatsapp/modelo-local/probar')->assertSessionHasErrors(['modelo_local' => 'Cloudflare Access no dejó pasar al servidor: revisa CHATBOT_LOCAL_CF_ID y CHATBOT_LOCAL_CF_SECRET.']);

        $this->actingAs($admin)->post('/admin/whatsapp/proveedor', ['proveedor' => 'otro'])->assertSessionHasErrors('proveedor');
    }

    // ── Chats like WhatsApp ──────────────────────────────────────────────

    /** Sends to the chat like the panel does (JSON). */
    private function enviarDesdeElPanel(WhatsappContacto $contacto, array $datos)
    {
        return $this->actingAs($this->admin())->post("/admin/whatsapp/chats/{$contacto->id}/mensajes", $datos, ['Accept' => 'application/json']);
    }

    private function subidasWhatsapp(): array
    {
        return collect(Http::recorded())->map(fn ($par) => $par[0])->filter(fn ($r) => str_ends_with($r->url(), '/media'))->values()->all();
    }

    public function test_videos_stickers_locations_contacts_and_replies_from_the_customer_are_stored(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now(), 'ultimo_mensaje_at' => now(), 'modo' => 'humano']);
        $nuestro = $contacto->mensajes()->create(['direccion' => 'saliente', 'autor' => 'humano', 'tipo' => 'texto', 'texto' => '¿Te lo envío al Obelisco?', 'wa_message_id' => 'wamid.nuestro', 'estado' => 'leido']);
        $base = ['from' => '59170000001', 'timestamp' => (string) now()->timestamp];

        $this->webhook([
            $base + ['id' => 'wamid.v', 'type' => 'video', 'video' => ['id' => 'media-1', 'mime_type' => 'video/mp4', 'caption' => 'Así lo quiero']],
            $base + ['id' => 'wamid.s', 'type' => 'sticker', 'sticker' => ['id' => 'media-1', 'mime_type' => 'image/webp', 'animated' => false]],
            $base + ['id' => 'wamid.u', 'type' => 'location', 'location' => ['latitude' => -16.5, 'longitude' => -68.13, 'name' => 'Teleférico Morado', 'address' => 'Obelisco']],
            $base + ['id' => 'wamid.c', 'type' => 'contacts', 'contacts' => [['name' => ['formatted_name' => 'Mamá'], 'phones' => [['phone' => '+591 70000002']]]]],
            $base + ['id' => 'wamid.r', 'type' => 'text', 'text' => ['body' => 'Sí, ahí porfa'], 'context' => ['from' => '59170000000', 'id' => 'wamid.nuestro']],
            $base + ['id' => 'wamid.x', 'type' => 'unsupported', 'errors' => [['code' => 131051]]],
        ])->assertOk();

        $mensajes = $contacto->mensajes()->where('direccion', 'entrante')->orderBy('id')->get();
        $this->assertSame(['video', 'sticker', 'ubicacion', 'contacto', 'texto', 'otro'], $mensajes->pluck('tipo')->all());
        $this->assertSame('Así lo quiero', $mensajes[0]->texto);
        $this->assertNotNull($mensajes[0]->url_media);
        $this->assertSame(-16.5, $mensajes[2]->datos['latitud']);
        $this->assertSame('Teleférico Morado · Obelisco', $mensajes[2]->texto);
        $this->assertSame('Mamá +591 70000002', $mensajes[3]->texto);
        $this->assertSame($nuestro->id, $mensajes[4]->responde_a);

        // The panel shows the quoted message above the reply.
        $chat = $this->actingAs($this->admin())->getJson("/admin/whatsapp/chats/{$contacto->id}/mensajes")->json('mensajes');
        $this->assertSame('¿Te lo envío al Obelisco?', collect($chat)->firstWhere('texto', 'Sí, ahí porfa')['cita']['texto']);
    }

    public function test_the_bot_knows_which_message_the_customer_answers(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'aprobacion' => 'aprobado']);
        $contacto->mensajes()->create(['direccion' => 'saliente', 'autor' => 'bot', 'tipo' => 'texto', 'texto' => '¿Me pasas tu nombre completo?', 'wa_message_id' => 'wamid.pregunta']);

        $this->webhook([$this->texto('Ana Pérez') + ['context' => ['from' => '59170000000', 'id' => 'wamid.pregunta']]])->assertOk();

        $ultimo = collect($this->claude->llamadas[0]['mensajes'])->last()['content'][0]['text'];
        $this->assertSame('(Respondiendo a: «¿Me pasas tu nombre completo?») Ana Pérez', $ultimo);
    }

    public function test_a_customer_reaction_goes_on_the_message_and_the_bot_does_not_answer_it(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'aprobacion' => 'aprobado', 'ultimo_entrante_at' => now()->subHour(), 'ultimo_mensaje_at' => now()]);
        $mensaje = $contacto->mensajes()->create(['direccion' => 'saliente', 'autor' => 'bot', 'tipo' => 'texto', 'texto' => 'Tu pedido está listo', 'wa_message_id' => 'wamid.listo']);
        $reaccion = fn (array $datos) => ['from' => '59170000001', 'id' => 'wamid.reaccion'.uniqid(), 'timestamp' => (string) now()->timestamp, 'type' => 'reaction', 'reaction' => $datos];

        $this->webhook([$reaccion(['message_id' => 'wamid.listo', 'emoji' => '❤️'])])->assertOk();

        $this->assertSame('❤️', $mensaje->fresh()->reaccion_cliente);
        $this->assertSame(1, $contacto->mensajes()->count());
        $this->assertSame([], $this->claude->llamadas);

        // Taking the reaction away arrives without an emoji.
        $this->webhook([$reaccion(['message_id' => 'wamid.listo'])])->assertOk();
        $this->assertNull($mensaje->fresh()->reaccion_cliente);
    }

    public function test_staff_send_photos_documents_and_voice_notes_uploaded_to_whatsapp(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now()->subHour(), 'ultimo_mensaje_at' => now()]);
        $citado = $contacto->mensajes()->create(['direccion' => 'entrante', 'autor' => 'cliente', 'tipo' => 'texto', 'texto' => '¿Tienes fotos?', 'wa_message_id' => 'wamid.pregunta']);

        $this->enviarDesdeElPanel($contacto, [
            'texto' => 'Mira estos modelos',
            'responde_a' => $citado->id,
            'archivos' => [
                UploadedFile::fake()->image('anillo.jpg', 800, 800),
                // Word files look like ZIP files to the server: the extension decides.
                UploadedFile::fake()->createWithContent('catalogo.docx', 'PK contenido')->mimeType('application/zip'),
            ],
        ])->assertOk()->assertJsonPath('error', null)->assertJsonCount(2, 'mensajes');

        $this->enviarDesdeElPanel($contacto, ['voz' => true, 'archivos' => [UploadedFile::fake()->createWithContent('nota.ogg', 'OggS audio')->mimeType('audio/ogg')]])->assertOk();

        $this->assertCount(3, $this->subidasWhatsapp());
        $envios = $this->enviosWhatsapp();
        $this->assertSame('image', $envios[0]['type']);
        $this->assertSame('Mira estos modelos', $envios[0]['image']['caption']);
        $this->assertSame('wamid.pregunta', $envios[0]['context']['message_id']);
        $this->assertSame('document', $envios[1]['type']);
        $this->assertSame('catalogo.docx', $envios[1]['document']['filename']);
        $this->assertArrayNotHasKey('context', $envios[1]);
        $this->assertSame(['id' => $envios[2]['audio']['id'], 'voice' => true], $envios[2]['audio']);

        $this->assertSame(['imagen', 'documento', 'audio'], $contacto->mensajes()->where('direccion', 'saliente')->orderBy('id')->pluck('tipo')->all());
        $this->assertSame($citado->id, $contacto->mensajes()->where('tipo', 'imagen')->value('responde_a'));
        $this->assertSame('humano', $contacto->fresh()->modo);
        foreach ($contacto->mensajes()->whereNotNull('url_media')->pluck('url_media') as $ruta) {
            Storage::disk('public')->assertExists($ruta);
        }
    }

    public function test_files_whatsapp_refuses_are_not_sent(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now()->subHour(), 'ultimo_mensaje_at' => now()]);

        $this->enviarDesdeElPanel($contacto, ['texto' => 'Te paso las fotos', 'archivos' => [
            UploadedFile::fake()->image('ok.jpg'),
            UploadedFile::fake()->create('fotos.zip', 20, 'application/zip'),
        ]])->assertStatus(422)->assertJsonPath('error', 'fotos.zip: WhatsApp no deja enviar ese tipo de archivo. Envíalo como PDF, Word, Excel, PowerPoint o texto.');

        $this->enviarDesdeElPanel($contacto, ['archivos' => [UploadedFile::fake()->create('video.mp4', 17 * 1024, 'video/mp4')]])
            ->assertStatus(422)->assertJsonPath('error', 'video.mp4: WhatsApp no deja enviar videos de más de 16 MB.');

        $this->assertSame([], $this->enviosWhatsapp());
        $this->assertSame(0, $contacto->mensajes()->count());
    }

    public function test_staff_send_a_location_and_react_to_messages(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now()->subHour(), 'ultimo_mensaje_at' => now()]);
        $mensaje = $contacto->mensajes()->create(['direccion' => 'entrante', 'autor' => 'cliente', 'tipo' => 'texto', 'texto' => 'Ya pagué', 'wa_message_id' => 'wamid.pago']);

        $this->enviarDesdeElPanel($contacto, ['ubicacion' => ['latitud' => -16.5, 'longitud' => -68.13, 'nombre' => 'Teleférico Morado, estación Obelisco']])->assertOk();
        $this->assertSame(['latitude' => -16.5, 'longitude' => -68.13, 'name' => 'Teleférico Morado, estación Obelisco'], $this->enviosWhatsapp()[0]['location']);

        $this->actingAs($this->admin())->postJson("/admin/whatsapp/mensajes/{$mensaje->id}/reaccion", ['emoji' => '🙏'])
            ->assertOk()->assertJsonPath('mensaje.reaccion_equipo', '🙏');
        $this->assertSame(['message_id' => 'wamid.pago', 'emoji' => '🙏'], $this->enviosWhatsapp()[1]['reaction']);

        $this->actingAs($this->admin())->postJson("/admin/whatsapp/mensajes/{$mensaje->id}/reaccion", ['emoji' => ''])->assertOk();
        $this->assertNull($mensaje->fresh()->reaccion_equipo);
        $this->assertSame('', $this->enviosWhatsapp()[2]['reaction']['emoji']);
    }

    public function test_chats_go_by_date_with_pinned_ones_on_top_and_archived_ones_apart(): void
    {
        $chat = fn (string $wa, string $nombre, $cuando, array $extra = []) => WhatsappContacto::create($extra + ['wa_id' => $wa, 'nombre' => $nombre, 'ultimo_mensaje_at' => $cuando, 'aprobacion' => 'aprobado']);
        $viejo = $chat('59170000011', 'Rosa', now()->subDays(3));
        $nuevo = $chat('59170000012', 'Carla', now()->subMinutes(5));
        $medio = $chat('59170000013', 'Lucía', now()->subDay(), ['no_leidos' => 2, 'aprobacion' => 'pendiente']);
        $archivado = $chat('59170000014', 'Marta', now());
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/whatsapp/chats/{$archivado->id}/archivar", ['archivado' => true]);
        $this->actingAs($admin)->post("/admin/whatsapp/chats/{$viejo->id}/fijar", ['fijado' => true]);

        $lista = fn (string $consulta = '') => collect($this->actingAs($admin)->getJson('/admin/whatsapp/estado'.$consulta)->json('contactos'))->pluck('id')->all();
        $this->assertSame([$viejo->id, $nuevo->id, $medio->id], $lista());
        $this->assertSame([$archivado->id], $lista('?vista=archivados'));
        $this->assertSame([$medio->id], $lista('?vista=no_leidos'));
        $this->assertSame([$medio->id], $lista('?vista=por_aprobar'));
        $this->assertSame(['archivados' => 1, 'no_leidos' => 1, 'por_aprobar' => 1, 'persona' => 0, 'archivados_no_leidos' => 0],
            $this->actingAs($admin)->getJson('/admin/whatsapp/estado')->json('conteos'));

        // A new message brings the archived chat back to the list.
        $this->webhook([['from' => '59170000014', 'id' => 'wamid.vuelve', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Hola de nuevo']]])->assertOk();
        $this->assertNull($archivado->fresh()->archivado_at);
        $this->assertSame([$viejo->id, $archivado->id, $nuevo->id, $medio->id], $lista());

        // Marking as unread keeps a reminder.
        $this->actingAs($admin)->post("/admin/whatsapp/chats/{$nuevo->id}/no-leido")->assertRedirect('/admin/whatsapp');
        $this->assertSame(1, $nuevo->fresh()->no_leidos);
    }

    public function test_the_search_finds_chats_by_name_or_number_and_words_inside_the_messages(): void
    {
        $ana = WhatsappContacto::create(['wa_id' => '59171234567', 'nombre' => 'Ana Pérez', 'ultimo_mensaje_at' => now(), 'archivado_at' => now()]);
        $luis = WhatsappContacto::create(['wa_id' => '59176543210', 'nombre_perfil' => 'Luis', 'ultimo_mensaje_at' => now()]);
        $mensaje = $luis->mensajes()->create(['direccion' => 'entrante', 'autor' => 'cliente', 'tipo' => 'texto', 'texto' => 'Quiero el collar de perlas dorado para el sábado']);
        $admin = $this->admin();

        $buscar = fn (string $q) => $this->actingAs($admin)->getJson('/admin/whatsapp/estado?q='.urlencode($q))->json();

        $this->assertSame([$ana->id], collect($buscar('ana')['contactos'])->pluck('id')->all());
        $this->assertSame([$ana->id], collect($buscar('+591 712')['contactos'])->pluck('id')->all());
        $this->assertSame([$luis->id], collect($buscar('6543')['contactos'])->pluck('id')->all());

        $resultado = $buscar('perlas');
        $this->assertSame([], $resultado['contactos']);
        $this->assertSame([['id' => $mensaje->id, 'id_contacto' => $luis->id]], collect($resultado['resultados'])->map(fn ($r) => ['id' => $r['id'], 'id_contacto' => $r['id_contacto']])->all());
        $this->assertStringContainsString('collar de perlas', $resultado['resultados'][0]['texto']);

        // Opening a result loads the chat from a little before that message.
        for ($i = 0; $i < 100; $i++) {
            $luis->mensajes()->create(['direccion' => 'entrante', 'autor' => 'cliente', 'tipo' => 'texto', 'texto' => "Mensaje {$i}"]);
        }
        $this->actingAs($admin)->get("/admin/whatsapp?c={$luis->id}&m={$mensaje->id}")
            ->assertInertia(fn ($pagina) => $pagina->where('seleccionado.mensajes.0.id', $mensaje->id)->where('ancla', $mensaje->id)->where('seleccionado.hay_anteriores', false));
        $this->actingAs($admin)->get("/admin/whatsapp?c={$luis->id}")
            ->assertInertia(fn ($pagina) => $pagina->has('seleccionado.mensajes', 60)->where('seleccionado.hay_anteriores', true));
    }

    public function test_deleting_a_chat_needs_typing_eliminar_and_keeps_the_contact_and_its_orders(): void
    {
        $disco = Storage::disk('public');
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'nombre' => 'Ana', 'notas' => 'Clienta de los lives', 'ultimo_mensaje_at' => now()]);
        foreach (['whatsapp/2026/12/comprobante.jpg', 'whatsapp/2026/12/captura.jpg', 'whatsapp/2026/12/otra.jpg', 'qr/50.png'] as $ruta) {
            $disco->put($ruta, 'x');
            $contacto->mensajes()->create(['direccion' => 'entrante', 'autor' => 'cliente', 'tipo' => 'imagen', 'url_media' => $ruta]);
        }
        $venta = Venta::create(['monto_total' => 50, 'url_comprobante' => 'whatsapp/2026/12/comprobante.jpg', 'observaciones' => '', 'origen' => 'whatsapp',
            'id_contacto_whatsapp' => $contacto->id, 'items_live' => [['descripcion' => 'Aretes', 'cantidad' => 1, 'precio' => 50, 'imagen' => 'whatsapp/2026/12/captura.jpg']]]);
        $admin = $this->admin();

        $this->actingAs($admin)->delete("/admin/whatsapp/chats/{$contacto->id}")->assertSessionHasErrors('confirmacion');
        $this->actingAs($admin)->delete("/admin/whatsapp/chats/{$contacto->id}", ['confirmacion' => 'borrar'])->assertSessionHasErrors('confirmacion');
        $this->assertSame(4, $contacto->mensajes()->count());

        $this->actingAs($admin)->delete("/admin/whatsapp/chats/{$contacto->id}", ['confirmacion' => 'eliminar'])->assertRedirect('/admin/whatsapp');

        $this->assertSame(0, $contacto->mensajes()->count());
        $this->assertSame('Clienta de los lives', $contacto->fresh()->notas);
        $this->assertNull($contacto->fresh()->ultimo_mensaje_at);
        $this->assertSame($contacto->id, $venta->fresh()->id_contacto_whatsapp);
        $disco->assertExists(['whatsapp/2026/12/comprobante.jpg', 'whatsapp/2026/12/captura.jpg', 'qr/50.png']);
        $disco->assertMissing('whatsapp/2026/12/otra.jpg');
        $this->assertSame([], $this->actingAs($admin)->getJson('/admin/whatsapp/estado')->json('contactos'));
    }

    public function test_the_open_chat_gets_new_messages_and_the_ticks_and_reactions_that_changed(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now(), 'ultimo_mensaje_at' => now(), 'modo' => 'humano']);
        $enviado = $contacto->mensajes()->create(['direccion' => 'saliente', 'autor' => 'humano', 'tipo' => 'texto', 'texto' => 'Hola', 'wa_message_id' => 'wamid.hola', 'estado' => 'enviado']);
        $admin = $this->admin();
        $primera = $this->actingAs($admin)->getJson("/admin/whatsapp/chats/{$contacto->id}/mensajes")->json();

        $this->travel(5)->seconds();
        $cuerpo = ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.hola', 'status' => 'read']]]]]]]];
        $json = json_encode($cuerpo);
        $this->call('POST', '/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, 'secreto-app')], $json);
        $this->webhook([$this->texto('¡Gracias!', 'wamid.gracias')]);

        $cambios = $this->actingAs($admin)->getJson("/admin/whatsapp/chats/{$contacto->id}/mensajes?despues={$enviado->id}&cambios_desde=".urlencode($primera['servidor_at']))->json('mensajes');
        $this->assertSame([[$enviado->id, 'leido'], [$enviado->id + 1, 'recibido']], collect($cambios)->map(fn ($m) => [$m['id'], $m['estado']])->all());
    }

    /** A customer screenshot already stored in the test chat. */
    private function captura(WhatsappContacto $contacto, string $texto = 'mio', string $ruta = 'whatsapp/2026/12/collar.jpg'): WhatsappMensaje
    {
        return $contacto->mensajes()->create(['direccion' => 'entrante', 'autor' => 'cliente', 'tipo' => 'imagen', 'texto' => $texto, 'url_media' => $ruta, 'estado' => 'recibido']);
    }

    public function test_a_note_for_the_bot_never_reaches_the_customer_and_the_bot_acts_on_it(): void
    {
        $qr = QrCobro::create(['monto' => 35, 'url_imagen' => 'qr/35.png', 'reutilizable' => true]);
        $this->claude->respuestas = [FakeClaude::texto('¡Hola caserita! ¿Cuánto te dijeron en el live?')];
        $this->webhook([$this->imagen('wamid.1', 'mio')]); // no price
        $contacto = WhatsappContacto::firstOrFail();
        $captura = WhatsappMensaje::where('tipo', 'imagen')->value('id');
        $admin = $this->admin();
        $this->actingAs($admin)->post("/admin/whatsapp/chats/{$contacto->id}/modo", ['modo' => 'humano']);

        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Collar Luna dorado', 'precio' => 35, 'cantidad' => 1, 'imagen' => $captura]]]),
            FakeClaude::texto('¡Listo caserita! Te envié el QR de tu Collar Luna dorado.'),
        ];
        $respuesta = $this->actingAs($admin)->postJson("/admin/whatsapp/chats/{$contacto->id}/nota-bot", [
            'texto' => 'El collar de la captura cuesta 35. Se llama Collar Luna dorado',
            'responder' => true,
        ])->assertOk();

        $this->assertSame('interno', $respuesta->json('mensaje.direccion'));
        $this->assertStringContainsString('ya está respondiendo', $respuesta->json('aviso'));
        $this->assertSame('bot', $contacto->fresh()->modo); // the bot takes the chat back

        // The note goes in the instructions, never as a chat message; the bot is told to act on it.
        $llamada = $this->claude->llamadas[1];
        $this->assertStringContainsString("# Indicaciones del equipo para este chat\n- NUEVA (", $llamada['sistema'][1]);
        $this->assertStringContainsString('cuesta 35. Se llama Collar Luna dorado', $llamada['sistema'][1]);
        $this->assertStringNotContainsString('cuesta 35', json_encode(array_slice($llamada['mensajes'], 0, -1), JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('el equipo te dejó una indicación nueva', end($llamada['mensajes'])['content'][0]['text']);

        $venta = Venta::firstOrFail();
        $this->assertEquals(35, (float) $venta->monto_total);
        $this->assertSame($qr->id, $venta->id_qr);
        $this->assertSame('Collar Luna dorado', $venta->items_live[0]['descripcion']);
        $this->assertSame('leido', WhatsappMensaje::where('direccion', 'interno')->value('estado'));

        // WhatsApp got the bot's question and the QR with the bot's text: never the note.
        $envios = $this->enviosWhatsapp();
        $this->assertCount(2, $envios);
        $this->assertStringNotContainsString('cuesta 35', json_encode($envios));

        // Later the note is only context.
        $this->claude->respuestas = [FakeClaude::texto('¡Gracias!')];
        $this->webhook([$this->texto('Ya pagué', 'wamid.2')]);
        $this->assertStringContainsString('- Ya la tuviste en cuenta (', end($this->claude->llamadas)['sistema'][1]);
    }

    public function test_a_note_kept_for_later_does_not_call_the_bot_or_change_the_chat_list(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'nombre' => 'Ana', 'ultimo_entrante_at' => now(), 'ultimo_mensaje_at' => now(), 'modo' => 'humano']);
        $contacto->mensajes()->create(['direccion' => 'entrante', 'autor' => 'cliente', 'tipo' => 'texto', 'texto' => '¿Tienen el collar dorado?', 'estado' => 'recibido']);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson("/admin/whatsapp/chats/{$contacto->id}/nota-bot", ['texto' => 'Sí hay en dorado', 'responder' => false])
            ->assertOk()->assertJsonPath('aviso', 'Indicación guardada. El bot la tendrá en cuenta la próxima vez que responda este chat.');
        $this->actingAs($admin)->postJson("/admin/whatsapp/chats/{$contacto->id}/nota-bot", ['texto' => ''])->assertJsonValidationErrors('texto');

        $this->assertSame([], $this->claude->llamadas);
        $this->assertSame([], $this->enviosWhatsapp());
        $this->assertSame('humano', $contacto->fresh()->modo);
        $this->actingAs($admin)->get('/admin/whatsapp')->assertInertia(fn ($p) => $p->where('contactos.0.ultimo.texto', '¿Tienen el collar dorado?'));

        // Back with the bot, the customer's question still waits for an answer (the note is not a reply).
        $contacto->update(['modo' => 'bot']);
        $this->travel(30)->seconds();
        $this->assertSame([$contacto->id], app(\App\Services\Chatbot\Control::class)->chatsPorResponder()->pluck('id')->all());
    }

    public function test_a_price_the_team_wrote_is_not_sent_to_review(): void
    {
        QrCobro::create(['monto' => 0, 'url_imagen' => 'qr/libre.png', 'reutilizable' => true]);
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now(), 'ultimo_mensaje_at' => now()]);
        $this->captura($contacto, 'mio');
        $this->claude->respuestas = [
            FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Juego de collar y aretes', 'precio' => 450, 'cantidad' => 1]]]),
            FakeClaude::texto('Te envié el QR.'),
        ];

        $this->actingAs($this->admin())->postJson("/admin/whatsapp/chats/{$contacto->id}/nota-bot", ['texto' => 'Es el juego completo, cuesta 450', 'responder' => true])->assertOk();

        $this->assertEquals(450, (float) Venta::firstOrFail()->monto_total);
        $this->assertSame('bot', $contacto->fresh()->modo);
        $this->assertNull($contacto->fresh()->pedido_por_revisar);
    }

    public function test_an_order_the_bot_could_not_register_is_kept_to_create_it_in_one_step(): void
    {
        $this->claude->respuestas = [
            fn () => FakeClaude::herramienta('registrar_pedido', ['productos' => [['descripcion' => 'Producto del live', 'precio' => 450, 'cantidad' => 1, 'imagen' => WhatsappMensaje::where('tipo', 'imagen')->value('id')]]]),
            FakeClaude::texto('En un momento alguien del equipo te confirma.'),
        ];
        $this->webhook([$this->imagen('wamid.1', 'mio 450')]);

        $contacto = WhatsappContacto::firstOrFail();
        $this->assertDatabaseCount('ventas', 0);
        $this->assertSame('precio de Bs 450, más alto que el máximo normal de Bs 300', $contacto->pedido_por_revisar['motivo']);
        $this->assertEquals(450, $contacto->pedido_por_revisar['productos'][0]['precio']);
        $this->assertSame(WhatsappMensaje::where('tipo', 'imagen')->value('id'), $contacto->pedido_por_revisar['productos'][0]['imagen']);

        // The team fixes the price and creates it; the draft goes away.
        $admin = $this->admin();
        $this->actingAs($admin)->get("/admin/whatsapp?c={$contacto->id}")->assertInertia(fn ($p) => $p->where('seleccionado.contacto.pedido_por_revisar.productos.0.precio', 450));
        $this->actingAs($admin)->postJson("/admin/whatsapp/chats/{$contacto->id}/pedidos", ['productos' => [['precio' => 45, 'cantidad' => 1, 'imagen' => $contacto->pedido_por_revisar['productos'][0]['imagen']]]])->assertOk();
        $this->assertNull($contacto->fresh()->pedido_por_revisar);
        $this->assertEquals(45, (float) Venta::firstOrFail()->monto_total);

        // Or it is dismissed.
        $contacto->update(['pedido_por_revisar' => ['motivo' => 'x', 'productos' => []]]);
        $this->actingAs($admin)->deleteJson("/admin/whatsapp/chats/{$contacto->id}/pedido-por-revisar")->assertOk();
        $this->assertNull($contacto->fresh()->pedido_por_revisar);
    }

    public function test_staff_create_an_order_by_hand_from_the_screenshots_and_send_its_qr(): void
    {
        $qr = QrCobro::create(['monto' => 55, 'url_imagen' => 'qr/55.png', 'reutilizable' => true]);
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now(), 'ultimo_mensaje_at' => now(), 'modo' => 'humano']);
        $collar = $this->captura($contacto, 'mio', 'whatsapp/2026/12/collar.jpg');
        $aretes = $this->captura($contacto, 'y estos', 'whatsapp/2026/12/aretes.jpg');
        $otro = WhatsappContacto::create(['wa_id' => '59170000002']);
        $ajena = $this->captura($otro, 'mio', 'whatsapp/2026/12/ajena.jpg');
        $admin = $this->admin();

        $this->actingAs($admin)->getJson("/admin/whatsapp/chats/{$contacto->id}/capturas")
            ->assertJsonPath('capturas.0.id', $aretes->id)->assertJsonPath('capturas.1.id', $collar->id)->assertJsonCount(2, 'capturas');

        $url = "/admin/whatsapp/chats/{$contacto->id}/pedidos";
        $this->actingAs($admin)->postJson($url, ['productos' => []])->assertJsonValidationErrors('productos');
        $this->actingAs($admin)->postJson($url, ['productos' => [['cantidad' => 1]]])->assertJsonValidationErrors('productos.0.precio');
        $this->actingAs($admin)->postJson($url, ['productos' => [['precio' => 20, 'cantidad' => 1, 'imagen' => $ajena->id]]])
            ->assertStatus(422)->assertJsonPath('error', "No hay una imagen {$ajena->id} de un producto en este chat.");

        $respuesta = $this->actingAs($admin)->postJson($url, [
            'productos' => [
                ['descripcion' => 'Collar Luna', 'precio' => 35, 'cantidad' => 1, 'imagen' => $collar->id],
                ['descripcion' => '', 'precio' => '10', 'cantidad' => 2, 'imagen' => $aretes->id],
            ],
            'nombre_entrega' => 'Ana  Pérez',
            'punto_entrega' => 'El Ceibo',
            'enviar_qr' => true,
        ])->assertOk();

        $venta = Venta::firstOrFail();
        $this->assertSame("Pedido #{$venta->id} creado por Bs 55.00. Se le envió el QR de Bs 55.00.", $respuesta->json('aviso'));
        $this->assertEquals(55, (float) $venta->monto_total);
        $this->assertSame(['Collar Luna', 'Producto del live'], array_column($venta->items_live, 'descripcion'));
        $this->assertSame(['whatsapp/2026/12/collar.jpg', 'whatsapp/2026/12/aretes.jpg'], array_column($venta->items_live, 'imagen'));
        $this->assertSame(['Ana Pérez', 'El Ceibo', $qr->id], [$venta->nombre_entrega, $venta->punto_entrega, $venta->id_qr]);
        $this->assertSame('humano', $contacto->fresh()->modo); // creating an order doesn't change who attends the chat

        $qrEnviado = $this->enviosWhatsapp()[0];
        $this->assertStringContainsString("Caserita, tu pedido #{$venta->id} es de Bs 55.00. Paga con este QR, por favor", $qrEnviado['image']['caption']);
        $this->assertSame('humano', WhatsappMensaje::where('direccion', 'saliente')->value('autor'));

        $this->actingAs($admin)->getJson("/admin/whatsapp/chats/{$contacto->id}/capturas")->assertJsonPath('capturas.1.en_pedido', $venta->id);
    }

    public function test_staff_fix_an_order_and_a_new_total_needs_a_new_qr(): void
    {
        $venta = $this->pedidoConQr(30);
        $contacto = $venta->contactoWhatsapp;
        $collar = $this->captura($contacto);
        $admin = $this->admin();
        $url = "/admin/whatsapp/pedidos/{$venta->id}/editar";

        // The chat shows what the form needs.
        $this->actingAs($admin)->get("/admin/whatsapp?c={$contacto->id}")->assertInertia(fn ($p) => $p
            ->where('seleccionado.pedidos.0.edicion.productos.0.precio', 30)
            ->where('seleccionado.pedidos.0.edicion.productos_editables', true));

        $respuesta = $this->actingAs($admin)->postJson($url, [
            'productos' => [
                ['descripcion' => 'Collar Luna', 'precio' => 30, 'cantidad' => 1, 'imagen' => $collar->id],
                ['descripcion' => 'Aretes', 'precio' => 15, 'cantidad' => 2],
            ],
            'nombre_entrega' => 'Ana',
            'punto_entrega' => 'Faro Murillo',
        ])->assertOk();

        $venta->refresh();
        $this->assertEquals(60, (float) $venta->monto_total);
        $this->assertNull($venta->id_qr); // the Bs 30 QR no longer fits
        $this->assertSame('whatsapp/2026/12/collar.jpg', $venta->items_live[0]['imagen']);
        $this->assertSame(['Ana', 'Faro Murillo'], [$venta->nombre_entrega, $venta->punto_entrega]);
        $this->assertStringContainsString('ahora el total es Bs 60.00. Todavía no se le envió el QR del nuevo total.', $respuesta->json('aviso'));
        $this->assertSame([], $this->enviosWhatsapp());

        // With a new total and the box ticked, the open-amount QR goes with the amount.
        $libre = QrCobro::create(['monto' => 0, 'url_imagen' => 'qr/libre.png', 'reutilizable' => true]);
        $this->actingAs($admin)->postJson($url, ['productos' => [['descripcion' => 'Collar Luna', 'precio' => 40, 'cantidad' => 1, 'imagen' => $collar->id]], 'enviar_qr' => true])
            ->assertOk()->assertJsonPath('aviso', "Pedido #{$venta->id} guardado: ahora el total es Bs 40.00. Se le envió el QR de monto libre, con el total (Bs 40.00) en el texto.");
        $this->assertSame($libre->id, $venta->fresh()->id_qr);

        // After a partial payment the total can't go down to what was paid.
        $venta->update(['monto_pagado' => 25, 'pagos' => [['monto' => 25]]]);
        $this->actingAs($admin)->postJson($url, ['productos' => [['precio' => 25, 'cantidad' => 1]]])
            ->assertStatus(422)->assertJsonPath('error', 'El total no puede quedar en Bs 25.00: ya pagó Bs 25.00. Si con eso está todo pagado, usa «Dar por pagado así».');

        // A paid order keeps its products; its pickup data can still be fixed.
        $venta->update(['estado' => 'pagado']);
        $this->actingAs($admin)->postJson($url, ['productos' => [['precio' => 10, 'cantidad' => 1]]])->assertStatus(422);
        $this->actingAs($admin)->postJson($url, ['nombre_entrega' => 'Ana Pérez', 'punto_entrega' => 'El Ceibo'])->assertOk();
        $this->assertSame(['Ana Pérez', 'El Ceibo'], [$venta->fresh()->nombre_entrega, $venta->fresh()->punto_entrega]);
        $this->assertEquals(40, (float) $venta->fresh()->monto_total);
    }

    public function test_the_ai_puts_the_order_together_from_the_chat_without_saving_or_sending_anything(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'ultimo_entrante_at' => now(), 'ultimo_mensaje_at' => now(), 'modo' => 'humano']);
        $collar = $this->captura($contacto, 'mio 35');
        $contacto->mensajes()->create(['direccion' => 'saliente', 'autor' => 'humano', 'tipo' => 'texto', 'texto' => 'Ese collar es el Luna dorado, caserita', 'estado' => 'enviado']);
        $this->claude->respuestas = [FakeClaude::herramienta('proponer_pedido', ['productos' => [
            ['descripcion' => 'Collar Luna dorado', 'precio' => 35, 'cantidad' => 1, 'imagen' => $collar->id],
            ['descripcion' => 'Aretes', 'precio' => '20', 'cantidad' => 1, 'imagen' => 99999],
        ]])];
        $admin = $this->admin();

        $this->actingAs($admin)->postJson("/admin/whatsapp/chats/{$contacto->id}/armar-pedido")->assertOk()->assertExactJson(['productos' => [
            ['descripcion' => 'Collar Luna dorado', 'precio' => 35, 'cantidad' => 1, 'imagen' => $collar->id],
            ['descripcion' => 'Aretes', 'precio' => 20, 'cantidad' => 1, 'imagen' => null], // not a screenshot of this chat
        ]]);

        $llamada = $this->claude->llamadas[0];
        $this->assertSame(['proponer_pedido'], array_column($llamada['herramientas'], 'name'));
        $this->assertStringContainsString('[Escrito por una persona del equipo] Ese collar es el Luna dorado', json_encode($llamada['mensajes'], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('te pide que armes el pedido', end($llamada['mensajes'])['content'][0]['text']);
        $this->assertDatabaseCount('ventas', 0);
        $this->assertSame([], $this->enviosWhatsapp());

        $this->claude->respuestas = [FakeClaude::texto('No veo ningún producto pedido.')];
        $this->actingAs($admin)->postJson("/admin/whatsapp/chats/{$contacto->id}/armar-pedido")
            ->assertStatus(422)->assertJsonPath('error', 'La IA no encontró qué pedido armar: No veo ningún producto pedido.');
    }

    // ── Editar un producto desde la tarjeta del pedido, y la auditoría ──

    private function fotoSubida(Cliente $admin): string
    {
        return $this->actingAs($admin)->post('/admin/whatsapp/pedidos/foto', ['foto' => UploadedFile::fake()->createWithContent('brillo.png', $this->png(600, 600))])
            ->assertOk()->json('foto');
    }

    public function test_on_a_paid_order_staff_change_a_product_photo_and_name_but_not_its_price(): void
    {
        $venta = $this->pedidoPagado('2026-12-15 15:00');
        $admin = Cliente::factory()->create(['role' => 'admin', 'nombre' => 'Nicole']);
        $foto = $this->fotoSubida($admin);

        $this->actingAs($admin)->postJson("/admin/whatsapp/pedidos/{$venta->id}/productos/0", ['descripcion' => 'Brillito coquette tono 1', 'cantidad' => 1, 'precio' => 20, 'foto' => $foto])
            ->assertOk()->assertJsonPath('aviso', 'Producto guardado.');
        $item = $venta->fresh()->items_live[0];
        $this->assertSame(['Brillito coquette tono 1', 1, $foto], [$item['descripcion'], $item['cantidad'], $item['imagen']]);

        $registro = \App\Models\Auditoria::latest('id')->first();
        $this->assertSame([$admin->id, 'Nicole', 'pedido.producto_editado', 'pedido', $venta->id], [$registro->id_admin, $registro->autor, $registro->accion, $registro->tipo, $registro->id_objeto]);
        $this->assertSame(['Foto', 'Nombre'], array_column($registro->cambios, 'campo'));
        $this->assertSame(['Producto del live', 'Brillito coquette tono 1'], [$registro->cambios[1]['antes'], $registro->cambios[1]['despues']]);

        // Paid: what was paid must keep matching the total.
        $this->actingAs($admin)->postJson("/admin/whatsapp/pedidos/{$venta->id}/productos/0", ['descripcion' => 'Brillito', 'cantidad' => 2, 'precio' => 20])
            ->assertStatus(422)->assertJsonPath('error', 'La cantidad y el precio solo se pueden cambiar mientras el pedido está por cobrar: este ya está pagado.');
        $this->assertSame(20.0, (float) $venta->fresh()->monto_total);
        $this->assertSame('Brillito coquette tono 1', $venta->fresh()->items_live[0]['descripcion']);

        $this->actingAs($admin)->postJson("/admin/whatsapp/pedidos/{$venta->id}/productos/0", ['quitar_foto' => true])->assertOk();
        $this->assertNull($venta->fresh()->items_live[0]['imagen']);
        $this->actingAs($admin)->postJson("/admin/whatsapp/pedidos/{$venta->id}/productos/3", ['descripcion' => 'Otro'])->assertStatus(422);
        $this->actingAs($admin)->postJson("/admin/whatsapp/pedidos/{$venta->id}/productos/0", ['foto' => '../.env'])->assertStatus(422);
        $this->assertSame(2, \App\Models\Auditoria::where('accion', 'pedido.producto_editado')->count());
    }

    public function test_while_waiting_for_payment_a_new_quantity_changes_the_total_and_frees_a_fixed_qr(): void
    {
        $venta = $this->pedidoConQr(20);
        $qr = $venta->qr;
        $qr->update(['estado' => 'asignado', 'id_venta' => $venta->id, 'reutilizable' => false]);
        $admin = $this->admin();

        $this->actingAs($admin)->postJson("/admin/whatsapp/pedidos/{$venta->id}/productos/0", ['descripcion' => 'Aretes', 'cantidad' => 2, 'precio' => '15.50'])
            ->assertOk()->assertJsonPath('aviso', 'Producto guardado. El total del pedido ahora es Bs 31.00. Todavía no se le envió el QR del nuevo total: envíaselo desde la tarjeta.');

        $venta->refresh();
        $this->assertSame([31.0, null], [(float) $venta->monto_total, $venta->id_qr]);
        $this->assertSame('disponible', $qr->fresh()->estado);
        $cambios = collect(\App\Models\Auditoria::latest('id')->first()->cambios)->keyBy('campo');
        $this->assertSame([1, 2], [$cambios['Cantidad']['antes'], $cambios['Cantidad']['despues']]);
        $this->assertSame([20.0, 31.0], [(float) $cambios['Total del pedido']['antes'], (float) $cambios['Total del pedido']['despues']]);
        $this->assertSame([], $this->enviosWhatsapp()); // nothing goes to the customer
    }

    public function test_the_audit_page_shows_who_changed_what_and_what_the_bot_did(): void
    {
        $venta = $this->pedidoPagado('2026-12-15 15:00');
        $nicole = Cliente::factory()->create(['role' => 'admin', 'nombre' => 'Nicole']);
        $mila = Cliente::factory()->create(['role' => 'admin', 'nombre' => 'Mila']);

        $this->actingAs($nicole)->post("/admin/whatsapp/pedidos/{$venta->id}/entregado")->assertSessionHasNoErrors();
        $this->actingAs($mila)->put('/admin/whatsapp/ajustes', ['chatbot_precio_maximo' => '500'])->assertSessionHasNoErrors();
        app(\App\Services\Chatbot\AsistenteVentas::class)->pasarAPersona($venta->contactoWhatsapp, 'Pide un descuento');

        $pagina = fn (string $url) => $this->actingAs($mila)->get($url)->assertOk()->viewData('page')['props'];
        $todo = $pagina('/admin/whatsapp/auditoria');
        $this->assertSame(['Bot', 'Mila', 'Nicole'], array_column($todo['registros']['data'], 'autor'));
        $this->assertSame("Marcó como entregado el pedido #{$venta->id}.", $todo['registros']['data'][2]['descripcion']);
        $this->assertSame("/admin/whatsapp/pedidos?pedido={$venta->id}", $todo['registros']['data'][2]['enlace']);
        $this->assertSame(['Mila', 'Nicole'], array_column($todo['personas'], 'nombre'));
        $ajuste = $todo['registros']['data'][1]['cambios'][0];
        $this->assertSame(['Precio máximo normal', '300', '500'], [$ajuste['campo'], $ajuste['antes'], $ajuste['despues']]);

        $this->assertSame(['Bot'], array_column($pagina('/admin/whatsapp/auditoria?quien=bot')['registros']['data'], 'autor'));
        $this->assertSame(['Nicole'], array_column($pagina("/admin/whatsapp/auditoria?quien={$nicole->id}")['registros']['data'], 'autor'));
        $this->assertSame(['Nicole'], array_column($pagina("/admin/whatsapp/auditoria?pedido={$venta->id}")['registros']['data'], 'autor'));
        $this->assertSame(['Mila'], array_column($pagina('/admin/whatsapp/auditoria?tipo=ajustes')['registros']['data'], 'autor'));
        $this->assertCount(1, $pagina('/admin/whatsapp/auditoria?q=descuento')['registros']['data']);

        $this->actingAs(Cliente::factory()->create(['role' => 'cliente']))->get('/admin/whatsapp/auditoria')->assertRedirect('/');
    }
}

/** Answers like Claude without calling the API. */
class FakeClaude implements ClienteClaude
{
    public array $respuestas = [];

    public array $llamadas = [];

    public ?\Throwable $error = null;

    public function crear(array $sistema, array $mensajes, array $herramientas): array
    {
        $this->llamadas[] = compact('sistema', 'mensajes', 'herramientas');
        if ($this->error) {
            throw $this->error;
        }

        $respuesta = array_shift($this->respuestas) ?? self::texto('...');

        return $respuesta instanceof \Closure ? $respuesta() : $respuesta;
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
