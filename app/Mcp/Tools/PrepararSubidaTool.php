<?php

namespace App\Mcp\Tools;

use App\Mcp\CatalogoSchema;
use App\Mcp\McpAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\URL;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * Gives the assistant a temporary link to upload photo files from the computer it runs on
 * (curl, multipart), so photos don't have to travel through the conversation as base64.
 */
class PrepararSubidaTool extends Tool
{
    public const MINUTOS = 30;

    public const MAX_ARCHIVOS = 10;

    protected string $name = 'imagenes_preparar_subida';

    protected string $title = 'Preparar subida de imágenes';

    protected string $description = 'Devuelve un enlace temporal para subir fotos desde archivos del equipo con un comando curl '
        .'(varias a la vez). Úsalo en lugar de imagenes_crear para fotos reales: no hace falta convertirlas a base64. '
        .'La respuesta del enlace trae la URL /storage/... de cada foto para usarla en imagenes de variantes o en categorías.';

    public function shouldRegister(): bool
    {
        try {
            app(McpAccess::class)->authorize('mcp:write');

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    public function toArray(): array
    {
        return [...parent::toArray(), 'inputSchema' => CatalogoSchema::object([]), 'annotations' => [
            'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false,
        ]];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        try {
            app(McpAccess::class)->authorize('mcp:write');
        } catch (AuthorizationException) {
            return Response::error('Acceso denegado: credencial vencida, revocada o sin permiso.');
        }

        $token = app(McpAccess::class)->token();
        $expira = now()->addMinutes(self::MINUTOS);
        $url = url(URL::temporarySignedRoute('mcp.imagenes.subir', $expira, ['credencial' => $token->id], absolute: false));

        return Response::structured([
            'url_subida' => $url,
            'expira' => $expira->toIso8601String(),
            'campo' => 'imagenes[]',
            'max_archivos_por_envio' => self::MAX_ARCHIVOS,
            'formatos' => 'JPG, PNG, WebP o GIF; hasta 10 MiB por foto',
            'comando_windows' => 'curl.exe -sS -F "imagenes[]=@C:\\ruta\\foto1.png" -F "imagenes[]=@C:\\ruta\\foto2.png" "'.$url.'"',
            'comando_mac_linux' => "curl -sS -F 'imagenes[]=@/ruta/foto1.png' -F 'imagenes[]=@/ruta/foto2.png' '".$url."'",
            'instrucciones' => 'Ejecuta el comando con las rutas reales (en PowerShell usa curl.exe, no curl). '
                .'La respuesta JSON trae imagenes[].url; úsalas en productos_crear, productos_actualizar o variantes_actualizar '
                .'dentro de imagenes: [{"url": "...", "alt": "..."}]. Recuerda que enviar imagenes reemplaza la galería: '
                .'incluye también las URL que ya tenía la variante si quieres conservarlas. El enlace sirve varias veces hasta que expire.',
        ]);
    }
}
