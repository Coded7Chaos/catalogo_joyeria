<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Mcp\McpAccess;
use App\Mcp\Tools\PrepararSubidaTool;
use App\Support\ImagenOptimizada;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Receives photo files sent with curl to the temporary link from imagenes_preparar_subida.
 * The link is signed and tied to an MCP credential, which is checked again here.
 */
class SubirImagenesController extends Controller
{
    public function __invoke(Request $request)
    {
        if (! $request->hasValidSignature(absolute: false)) {
            return response()->json(['message' => 'El enlace de subida no es válido o ya expiró. Pide uno nuevo con imagenes_preparar_subida.'], 403);
        }

        try {
            $token = PersonalAccessToken::find($request->query('credencial'));
            $admin = app(McpAccess::class)->authorizeToken($token, 'mcp:write');
        } catch (AuthorizationException) {
            return response()->json(['message' => 'La credencial MCP de este enlace fue revocada, venció o no permite escribir.'], 403);
        }

        // One photo can also come as "imagen" or "imagenes" without brackets.
        $archivos = $request->file('imagenes') ?? $request->file('imagen');
        $archivos = array_values(array_filter(is_array($archivos) ? $archivos : [$archivos]));

        $validador = Validator::make(['imagenes' => $archivos], [
            'imagenes' => 'required|array|min:1|max:'.PrepararSubidaTool::MAX_ARCHIVOS,
            'imagenes.*' => 'file|image|mimes:jpg,jpeg,png,webp,gif|max:10240',
        ], [
            'imagenes.required' => 'No llegó ninguna foto. Envía los archivos en el campo imagenes[] (curl -F "imagenes[]=@ruta").',
            'imagenes.max' => 'Envía hasta :max fotos por vez.',
            'imagenes.*.image' => 'El archivo :position no es una imagen.',
            'imagenes.*.mimes' => 'El archivo :position debe ser JPG, PNG, WebP o GIF.',
            'imagenes.*.max' => 'El archivo :position pesa más de 10 MiB.',
        ]);
        if ($validador->fails()) {
            return response()->json(['message' => 'No se subió ninguna foto.', 'errores' => $validador->errors()->all()], 422);
        }

        $subidas = [];
        try {
            foreach ($archivos as $archivo) {
                $subidas[] = [
                    'archivo' => $archivo->getClientOriginalName(),
                    'url' => ImagenOptimizada::guardar($archivo->getRealPath(), $archivo->extension()),
                ];
            }
            DB::table('mcp_audit_logs')->insert(array_map(fn () => [
                'cliente_id' => $admin->id, 'token_id' => $token->id,
                'herramienta' => 'imagenes_subir', 'registro_id' => null, 'created_at' => now(),
            ], $subidas));
        } catch (\Throwable $e) {
            foreach ($subidas as $s) {
                Storage::disk('public')->delete(substr($s['url'], strlen('/storage/')));
            }
            report($e);

            return response()->json(['message' => 'No se pudieron guardar las fotos. Revisa los registros del servidor.'], 500);
        }

        return response()->json([
            'imagenes' => $subidas,
            'siguiente_paso' => 'Usa cada url en imagenes: [{"url": "...", "alt": "..."}] de la variante o en la imagen de la categoría.',
        ]);
    }
}
