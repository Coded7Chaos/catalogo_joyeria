<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\CatalogoController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\Admin\AvisosController;
use App\Http\Controllers\Admin\WhatsappAdminController;
use App\Http\Controllers\McpCredencialesController;
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\IsAdmin;

// Public routes
Route::get('/', [CatalogoController::class, 'home'])->name('home');
Route::get('/catalogo', [CatalogoController::class, 'index'])->name('catalogo.index');
Route::get('/categoria/{slug}', [CatalogoController::class, 'categoria'])->name('categoria.show');
Route::get('/producto/{slug}', [CatalogoController::class, 'show'])->name('producto.show');
// Old product links (/catalogo/15) redirect to the product's own URL.
Route::get('/catalogo/{id}', [CatalogoController::class, 'showPorId'])->whereNumber('id')->name('catalogo.show');

// WhatsApp Cloud API webhook (Meta calls it; protected by the signature, not by login)
Route::get('/webhooks/whatsapp', [\App\Http\Controllers\WhatsappWebhookController::class, 'verificar'])->name('webhooks.whatsapp.verificar');
Route::post('/webhooks/whatsapp', [\App\Http\Controllers\WhatsappWebhookController::class, 'recibir'])->name('webhooks.whatsapp');

// SEO
Route::get('/sitemap.xml', [CatalogoController::class, 'sitemap'])->name('sitemap');
Route::get('/robots.txt', [CatalogoController::class, 'robots'])->name('robots');

// Authenticated user routes
Route::middleware('auth')->group(function () {
    Route::get('/mi-cuenta', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/mi-cuenta', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/mi-cuenta', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

// Admin routes
Route::middleware(['auth', IsAdmin::class])->prefix('admin')->group(function () {
    Route::get('/', [AdminController::class, 'dashboard'])->name('admin.dashboard');

    // Notifications on this phone or computer (admin app)
    Route::get('/avisos/clave', [AvisosController::class, 'clave'])->name('admin.avisos.clave');
    Route::post('/avisos/suscripcion', [AvisosController::class, 'suscribir'])->name('admin.avisos.suscribir');
    Route::delete('/avisos/suscripcion', [AvisosController::class, 'desuscribir'])->name('admin.avisos.desuscribir');
    Route::post('/avisos/probar', [AvisosController::class, 'probar'])->name('admin.avisos.probar');

    // Image upload
    Route::post('/upload-image', [AdminController::class, 'uploadImage'])->name('admin.upload-image');

    // Productos
    Route::get('/productos', [AdminController::class, 'productos'])->name('admin.productos');
    Route::post('/productos', [AdminController::class, 'productoStore'])->name('admin.productos.store');
    Route::put('/productos/{id}', [AdminController::class, 'productoUpdate'])->name('admin.productos.update');
    Route::delete('/productos/{id}', [AdminController::class, 'productoDestroy'])->name('admin.productos.destroy');

    // Variantes
    Route::post('/productos/{id}/variantes', [AdminController::class, 'varianteStore'])->name('admin.variantes.store');
    Route::put('/variantes/{id}', [AdminController::class, 'varianteUpdate'])->name('admin.variantes.update');
    Route::delete('/variantes/{id}', [AdminController::class, 'varianteDestroy'])->name('admin.variantes.destroy');

    // Usuarios
    Route::get('/usuarios', [AdminController::class, 'usuarios'])->name('admin.usuarios');
    Route::post('/usuarios', [AdminController::class, 'usuarioStore'])->name('admin.usuarios.store');
    Route::put('/usuarios/{id}', [AdminController::class, 'usuarioUpdate'])->name('admin.usuarios.update');
    Route::delete('/usuarios/{id}', [AdminController::class, 'usuarioDestroy'])->name('admin.usuarios.destroy');
    Route::put('/usuarios/{id}/password', [AdminController::class, 'usuarioPassword'])->name('admin.usuarios.password');

    // Categorias
    Route::get('/categorias', [AdminController::class, 'categorias'])->name('admin.categorias');
    Route::post('/categorias', [AdminController::class, 'categoriaStore'])->name('admin.categorias.store');
    Route::put('/categorias/{id}', [AdminController::class, 'categoriaUpdate'])->name('admin.categorias.update');
    Route::delete('/categorias/{id}', [AdminController::class, 'categoriaDestroy'])->name('admin.categorias.destroy');

    // Atributos de las variantes (Talla, Color, Material…) y sus valores
    Route::get('/atributos', [AdminController::class, 'atributos'])->name('admin.atributos');
    Route::post('/atributos', [AdminController::class, 'atributoStore'])->name('admin.atributos.store');
    Route::put('/atributos/{id}', [AdminController::class, 'atributoUpdate'])->name('admin.atributos.update');
    Route::delete('/atributos/{id}', [AdminController::class, 'atributoDestroy'])->name('admin.atributos.destroy');
    Route::post('/atributos/{id}/valores', [AdminController::class, 'valorStore'])->name('admin.valores.store');
    Route::put('/valores/{id}', [AdminController::class, 'valorUpdate'])->name('admin.valores.update');
    Route::delete('/valores/{id}', [AdminController::class, 'valorDestroy'])->name('admin.valores.destroy');

    // SEO
    Route::get('/seo', [AdminController::class, 'seo'])->name('admin.seo');
    Route::put('/seo', [AdminController::class, 'seoUpdate'])->name('admin.seo.update');

    // Conexión MCP (credenciales para asistentes). Pide la contraseña otra vez.
    Route::middleware('password.confirm')->group(function () {
        Route::get('/mcp', [McpCredencialesController::class, 'index'])->name('admin.mcp');
        Route::post('/mcp', [McpCredencialesController::class, 'store'])->name('admin.mcp.store');
        Route::delete('/mcp/{id}', [McpCredencialesController::class, 'destroy'])->name('admin.mcp.destroy');
    });

    // Tags
    Route::get('/tags', [AdminController::class, 'tags'])->name('admin.tags');
    Route::post('/tags', [AdminController::class, 'tagStore'])->name('admin.tags.store');
    Route::put('/tags/{id}', [AdminController::class, 'tagUpdate'])->name('admin.tags.update');
    Route::delete('/tags/{id}', [AdminController::class, 'tagDestroy'])->name('admin.tags.destroy');

    // Proveedores
    Route::get('/proveedores', [AdminController::class, 'proveedores'])->name('admin.proveedores');
    Route::post('/proveedores', [AdminController::class, 'proveedorStore'])->name('admin.proveedores.store');
    Route::put('/proveedores/{id}', [AdminController::class, 'proveedorUpdate'])->name('admin.proveedores.update');
    Route::delete('/proveedores/{id}', [AdminController::class, 'proveedorDestroy'])->name('admin.proveedores.destroy');

    // WhatsApp: chats, contactos, pedidos, QR de cobro e información del asistente
    Route::prefix('whatsapp')->name('admin.whatsapp.')->controller(WhatsappAdminController::class)->group(function () {
        Route::get('/', 'chats')->name('chats');
        Route::get('/chats/{id}/mensajes', 'mensajes')->name('mensajes');
        Route::post('/chats/{id}/mensajes', 'enviar')->name('enviar');
        Route::post('/chats/{id}/modo', 'modo')->name('modo');
        Route::post('/chats/{id}/aprobacion', 'aprobacion')->name('aprobacion');
        Route::post('/chats/{id}/responder', 'responder')->name('responder');
        Route::post('/chats/{id}/archivar', 'archivar')->name('archivar');
        Route::post('/chats/{id}/fijar', 'fijar')->name('fijar');
        Route::post('/chats/{id}/cerrar', 'cerrar')->name('cerrar');
        Route::post('/chats/{id}/no-leido', 'noLeido')->name('no-leido');
        Route::post('/chats/{id}/nota-bot', 'notaParaBot')->name('nota-bot');
        Route::get('/chats/{id}/capturas', 'capturas')->name('capturas');
        Route::post('/chats/{id}/qr', 'enviarQrDelChat')->name('chat-qr');
        Route::post('/chats/{id}/armar-pedido', 'armarPedido')->name('armar-pedido');
        Route::post('/chats/{id}/pedidos', 'pedidoCrear')->name('pedidos.crear');
        Route::delete('/chats/{id}/pedido-por-revisar', 'descartarPedidoPorRevisar')->name('pedido-por-revisar.descartar');
        Route::delete('/chats/{id}', 'eliminar')->name('eliminar');
        Route::post('/mensajes/{id}/reaccion', 'reaccion')->name('reaccion');
        Route::post('/encendido', 'encendido')->name('encendido');
        Route::post('/proveedor', 'proveedor')->name('proveedor');
        Route::post('/modelo-local/probar', 'probarModeloLocal')->name('modelo-local.probar');
        Route::get('/estado', 'estado')->name('estado');

        Route::get('/contactos', 'contactos')->name('contactos');
        Route::post('/contactos', 'contactoStore')->name('contactos.store');
        Route::put('/contactos/{id}', 'contactoUpdate')->name('contactos.update');
        Route::delete('/contactos/{id}', 'contactoDestroy')->name('contactos.destroy');

        Route::get('/pedidos', 'pedidos')->name('pedidos');
        Route::get('/pedidos/etiquetas', 'pedidoEtiquetas')->name('pedidos.etiquetas');
        Route::post('/pedidos/{id}/verificar', 'pedidoVerificar')->name('pedidos.verificar');
        Route::post('/pedidos/{id}/parcial', 'pedidoParcial')->name('pedidos.parcial');
        Route::post('/pedidos/{id}/pedir-resto', 'pedidoSaldo')->name('pedidos.pedir-resto');
        Route::post('/pedidos/{id}/nota', 'pedidoNota')->name('pedidos.nota');
        Route::post('/pedidos/foto', 'fotoDePedido')->name('pedidos.foto');
        Route::post('/pedidos/{id}/editar', 'pedidoEditar')->name('pedidos.editar');
        Route::post('/pedidos/{id}/productos/{indice}', 'pedidoProducto')->whereNumber('indice')->name('pedidos.producto');
        Route::post('/pedidos/{id}/cancelar', 'pedidoCancelar')->name('pedidos.cancelar');
        Route::post('/pedidos/{id}/entregado', 'pedidoEntregado')->name('pedidos.entregado');
        Route::post('/pedidos/{id}/qr', 'pedidoQr')->name('pedidos.qr');

        Route::get('/qr', 'qrs')->name('qr');
        Route::post('/qr', 'qrStore')->name('qr.store');
        Route::delete('/qr/{id}', 'qrDestroy')->name('qr.destroy');

        Route::get('/auditoria', [\App\Http\Controllers\Admin\AuditoriaController::class, 'index'])->name('auditoria');

        Route::get('/ajustes', 'ajustes')->name('ajustes');
        Route::put('/ajustes', 'ajustesUpdate')->name('ajustes.update');
    });
});

require __DIR__ . '/auth.php';
