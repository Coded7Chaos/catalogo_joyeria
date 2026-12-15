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
use App\Services\Chatbot\ClienteClaude;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ChatbotWhatsappTest extends TestCase
{
    use RefreshDatabase;

    private FakeClaude $claude;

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
        $this->withoutVite();
        Http::fake([
            'graph.facebook.com/*/media-1' => Http::response(['url' => 'https://lookaside.fbsbx.com/archivo', 'mime_type' => 'image/jpeg']),
            'lookaside.fbsbx.com/*' => Http::response('jpgdata'),
            'graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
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
            ->filter(fn ($r) => str_ends_with($r->url(), '/messages'))
            ->map(fn ($r) => $r->data())->values()->all();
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

    public function test_the_bot_answers_with_catalog_prices_and_the_chat_is_stored(): void
    {
        $this->claude->respuestas = [
            FakeClaude::herramienta('buscar_productos', ['consulta' => 'anillo plata']),
            FakeClaude::texto('¡Hola Ana! Tenemos el Anillo Luna de plata a Bs 150. ¿Qué talla usas?'),
        ];

        $this->webhook([$this->texto('Hola, tienen anillos de plata?')])->assertOk();

        $contacto = WhatsappContacto::firstWhere('wa_id', '59170000001');
        $this->assertSame('Ana', $contacto->nombre_perfil);
        $this->assertSame(['cliente', 'bot'], $contacto->mensajes()->orderBy('id')->pluck('autor')->all());

        // The search result Claude got back has the real price and stock.
        $resultado = json_decode($this->claude->llamadas[1]['mensajes'][2]['content'][0]['content'], true);
        $this->assertEquals(150, $resultado['resultados'][0]['variantes'][0]['precio']);

        $envio = $this->enviosWhatsapp()[0];
        $this->assertSame('59170000001', $envio['to']);
        $this->assertStringContainsString('Bs 150', $envio['text']['body']);

        // The system prompt tells it not to deny being automated when asked sincerely.
        $this->assertStringContainsString('no lo niegues', $this->claude->llamadas[0]['sistema'][0]);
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

    public function test_an_order_gets_the_qr_with_the_exact_total_and_shipping(): void
    {
        Ajuste::guardar(['chatbot_costo_envio' => '15']);
        $qr = QrCobro::create(['monto' => 315, 'url_imagen' => 'qr/315.png', 'descripcion' => 'BNB 315']);

        $this->claude->respuestas = [
            FakeClaude::herramienta('crear_pedido', [
                'productos' => [['id_variante' => $this->anillo->id, 'cantidad' => 2]],
                'entrega' => 'envio', 'direccion' => 'Av. Ballivián 123', 'nombre' => 'Ana Pérez',
            ]),
            FakeClaude::texto('Listo, te envié el QR para pagar.'),
        ];

        $this->webhook([$this->texto('Sí, confirmo los dos anillos con envío')]);

        $venta = Venta::firstOrFail();
        $this->assertEquals(315, (float) $venta->monto_total);
        $this->assertSame('pendiente', $venta->estado);
        $this->assertSame('whatsapp', $venta->origen);
        $this->assertSame($qr->id, $venta->id_qr);
        $this->assertSame('asignado', $qr->fresh()->estado);
        $this->assertSame(5, $this->anillo->fresh()->stock); // stock only goes down once the payment is verified

        $imagen = collect($this->enviosWhatsapp())->firstWhere('type', 'image');
        $this->assertStringEndsWith('/storage/qr/315.png', $imagen['image']['link']);
        $this->assertSame('Ana Pérez', WhatsappContacto::first()->nombre);
    }

    public function test_an_order_without_a_matching_qr_waits_for_the_team(): void
    {
        QrCobro::create(['monto' => 99, 'url_imagen' => 'qr/99.png']);
        $this->claude->respuestas = [
            FakeClaude::herramienta('crear_pedido', ['productos' => [['id_variante' => $this->anillo->id, 'cantidad' => 1]], 'entrega' => 'recojo']),
            FakeClaude::texto('En un momento te enviamos el QR.'),
        ];

        $this->webhook([$this->texto('Lo recojo')]);

        $this->assertNull(Venta::first()->id_qr);
        $resultado = json_decode($this->claude->llamadas[1]['mensajes'][2]['content'][0]['content'], true);
        $this->assertStringContainsString('Todavía no hay un QR', $resultado['qr']);
        $this->assertNull(collect($this->enviosWhatsapp())->firstWhere('type', 'image'));
    }

    public function test_the_bot_cannot_sell_more_than_the_stock(): void
    {
        $this->claude->respuestas = [
            FakeClaude::herramienta('crear_pedido', ['productos' => [['id_variante' => $this->anillo->id, 'cantidad' => 9]], 'entrega' => 'recojo']),
            FakeClaude::texto('Solo me quedan 5.'),
        ];

        $this->webhook([$this->texto('Quiero 9')]);

        $this->assertDatabaseCount('ventas', 0);
        $this->assertTrue($this->claude->llamadas[1]['mensajes'][2]['content'][0]['isError']);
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

    public function test_a_receipt_image_is_attached_to_the_pending_order(): void
    {
        $contacto = WhatsappContacto::create(['wa_id' => '59170000001', 'modo' => 'humano']);
        $qr = QrCobro::create(['monto' => 150, 'url_imagen' => 'qr/150.png', 'estado' => 'asignado']);
        $venta = Venta::create(['monto_total' => 150, 'url_comprobante' => '', 'observaciones' => '', 'origen' => 'whatsapp', 'id_contacto_whatsapp' => $contacto->id, 'id_qr' => $qr->id]);

        $this->webhook([['from' => '59170000001', 'id' => 'wamid.img', 'type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg']]]);

        $ruta = $venta->fresh()->url_comprobante;
        $this->assertStringStartsWith('whatsapp/', $ruta);
        Storage::disk('public')->assertExists($ruta);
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

        $this->actingAs($admin)->post("/admin/whatsapp/pedidos/{$venta->id}/verificar")->assertSessionHasNoErrors();

        $venta->refresh();
        $this->assertSame('pagado', $venta->estado);
        $this->assertSame($admin->id, $venta->verificado_por);
        $this->assertSame(3, $this->anillo->fresh()->stock);
        $this->assertSame('usado', $qr->fresh()->estado);
        $this->assertStringContainsString("#{$venta->id}", $this->enviosWhatsapp()[0]['text']['body']);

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
        $this->assertLessThan(80, mb_strlen($enviado));
        $this->assertStringContainsString('recortado', $enviado);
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
