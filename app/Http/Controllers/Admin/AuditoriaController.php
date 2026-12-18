<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Auditoria as Registro;
use App\Services\Auditoria;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Admin panel > WhatsApp > Auditoría: who changed what in the panel, and what the bot did by itself. */
class AuditoriaController extends Controller
{
    public function index(Request $request)
    {
        $filtros = [
            'tipo' => array_key_exists($request->string('tipo')->toString(), Auditoria::TIPOS) ? $request->string('tipo')->toString() : '',
            'quien' => $request->string('quien')->toString(),
            'pedido' => preg_replace('/\D/', '', $request->string('pedido')->toString()),
            'q' => trim($request->string('q')->toString()),
        ];

        $registros = Registro::query()
            ->when($filtros['tipo'] !== '', fn ($q) => $q->where('tipo', $filtros['tipo']))
            ->when($filtros['quien'] === 'bot', fn ($q) => $q->whereNull('id_admin'))
            ->when(ctype_digit($filtros['quien']), fn ($q) => $q->where('id_admin', (int) $filtros['quien']))
            ->when($filtros['pedido'] !== '', fn ($q) => $q->where('tipo', 'pedido')->where('id_objeto', (int) $filtros['pedido']))
            ->when($filtros['q'] !== '', fn ($q) => $q->where('descripcion', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $filtros['q']).'%'))
            ->latest('id')
            ->paginate(50)->withQueryString()
            ->through(fn (Registro $r) => [
                'id' => $r->id,
                'fecha' => $r->created_at?->toIso8601String(),
                'autor' => $r->autor,
                'es_bot' => $r->id_admin === null,
                'tipo' => $r->tipo,
                'tipo_texto' => Auditoria::TIPOS[$r->tipo] ?? $r->tipo,
                'descripcion' => $r->descripcion,
                'cambios' => $r->cambios ?? [],
                'enlace' => $this->enlace($r),
            ]);

        return Inertia::render('Admin/Whatsapp/Auditoria', [
            'registros' => $registros,
            'filtros' => $filtros,
            'tipos' => Auditoria::TIPOS,
            // People who appear in the log, the deleted ones too (their name is kept in each row).
            'personas' => Registro::query()->whereNotNull('id_admin')->selectRaw('id_admin, MAX(autor) AS autor')
                ->groupBy('id_admin')->orderBy('autor')->get()->map(fn ($p) => ['id' => $p->id_admin, 'nombre' => $p->autor])->all(),
        ]);
    }

    /** Where to see what the row is about. */
    private function enlace(Registro $r): ?string
    {
        return match ($r->tipo) {
            'pedido' => $r->id_objeto ? "/admin/whatsapp/pedidos?pedido={$r->id_objeto}" : null,
            'chat', 'contacto' => $r->id_objeto && ! in_array($r->accion, ['chat.eliminado', 'contacto.eliminado'], true) ? "/admin/whatsapp?c={$r->id_objeto}" : null,
            'qr' => '/admin/whatsapp/qr',
            'ajustes' => '/admin/whatsapp/ajustes',
            default => null,
        };
    }
}
