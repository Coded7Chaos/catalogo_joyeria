<?php

use App\Http\Controllers\Mcp\SubirImagenesController;
use App\Http\Middleware\AuthenticateMcp;
use App\Mcp\Servers\CatalogoServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// El paquete aplica validación de Origin y del protocolo. Sin cookies ni CSRF.
Route::middleware([AuthenticateMcp::class, 'throttle:60,1'])->group(function () {
    Mcp::web('/mcp/catalogo', CatalogoServer::class);
});

// Fotos enviadas con curl al enlace firmado de imagenes_preparar_subida (sin Bearer ni cookies).
Route::post('/mcp/catalogo/imagenes', SubirImagenesController::class)
    ->middleware('throttle:30,1')
    ->name('mcp.imagenes.subir');

Mcp::local('catalogo', CatalogoServer::class);
