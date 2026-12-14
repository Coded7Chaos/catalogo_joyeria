<?php

namespace App\Http\Controllers;

use App\Mcp\McpAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Admin page to create and revoke MCP credentials, so connecting an assistant
 * (Antigravity, Codex…) to the published store doesn't need SSH.
 */
class McpCredencialesController extends Controller
{
    public function index(Request $request)
    {
        $credenciales = $request->user()->tokens()
            ->latest('id')
            ->get()
            ->filter(fn ($t) => in_array('mcp:read', $t->abilities ?? [], true))
            ->map(fn ($t) => [
                'id' => $t->id,
                'nombre' => $t->name,
                'permisos' => $t->abilities,
                'creada' => $t->created_at?->toIso8601String(),
                'ultimoUso' => $t->last_used_at?->toIso8601String(),
                'expira' => $t->expires_at?->toIso8601String(),
                'vencida' => (bool) $t->expires_at?->isPast(),
            ])
            ->values();

        return Inertia::render('Admin/Mcp', [
            'credenciales' => $credenciales,
            'urlMcp' => url('/mcp/catalogo'),
        ]);
    }

    public function store(Request $request)
    {
        $datos = $request->validate([
            'nombre' => 'required|string|max:60',
            'dias' => 'required|integer|min:1|max:365',
            'acceso' => 'required|in:lectura,escritura',
            'eliminar' => 'boolean',
            'usuarios' => 'boolean',
        ]);

        $soloLectura = $datos['acceso'] === 'lectura';
        $abilities = McpAccess::abilities($soloLectura, ! $soloLectura && $request->boolean('eliminar'), $request->boolean('usuarios'));
        $token = McpAccess::createToken($request->user(), $datos['nombre'], (int) $datos['dias'], $abilities);

        return back()
            ->with('status', 'Credencial creada. Cópiala ahora: no se volverá a mostrar.')
            ->with('mcp_nueva', ['id' => $token->accessToken->id, 'nombre' => $datos['nombre'], 'token' => $token->plainTextToken]);
    }

    public function destroy(Request $request, string $id)
    {
        $token = $request->user()->tokens()->findOrFail($id);
        abort_unless(in_array('mcp:read', $token->abilities ?? [], true), 404);
        $token->delete();

        return back()->with('status', 'Credencial revocada. Las conexiones que la usaban dejan de funcionar al instante.');
    }
}
