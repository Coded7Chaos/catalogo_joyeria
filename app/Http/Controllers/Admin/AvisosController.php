<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PushSuscripcion;
use App\Services\Avisos\Avisos;
use App\Services\Avisos\WebPush;
use Illuminate\Http\Request;

/** Turns notifications on and off on each phone or computer of the team (see Components/Admin/AvisosApp). */
class AvisosController extends Controller
{
    /** Push services of Chrome/Android, Firefox, Edge/Windows and Safari/iPhone: nothing else is called. */
    private const SERVICIOS = '/(^|\.)(googleapis\.com|mozilla\.com|mozaws\.net|windows\.com|apple\.com)$/';

    public function clave(WebPush $push)
    {
        return response()->json(['clave' => $push->clavePublica()]);
    }

    public function suscribir(Request $request)
    {
        $datos = $this->validar($request) + $request->validate([
            'keys.p256dh' => 'required|string|max:120',
            'keys.auth' => 'required|string|max:40',
        ]);

        PushSuscripcion::updateOrCreate(['endpoint_hash' => PushSuscripcion::hash($datos['endpoint'])], [
            'id_cliente' => $request->user()->id,
            'endpoint' => $datos['endpoint'],
            'p256dh' => $datos['keys']['p256dh'],
            'auth' => $datos['keys']['auth'],
            'dispositivo' => $this->dispositivo((string) $request->userAgent()),
        ]);

        return response()->json(['ok' => true]);
    }

    public function desuscribir(Request $request)
    {
        $datos = $this->validar($request);
        PushSuscripcion::where('endpoint_hash', PushSuscripcion::hash($datos['endpoint']))->delete();

        return response()->json(['ok' => true]);
    }

    public function probar(Request $request, Avisos $avisos)
    {
        $datos = $this->validar($request);
        $suscripcion = PushSuscripcion::where('endpoint_hash', PushSuscripcion::hash($datos['endpoint']))->get();
        if ($suscripcion->isEmpty()) {
            return response()->json(['error' => 'Este dispositivo no tiene los avisos activados.'], 422);
        }

        $enviados = $avisos->enviar([
            'titulo' => 'Avisos activados ✓',
            'texto' => 'Así te llegará un aviso cuando un chat necesite a una persona o llegue un comprobante.',
            'url' => '/admin/whatsapp',
            'etiqueta' => 'prueba',
        ], $suscripcion);

        return $enviados > 0
            ? response()->json(['ok' => true])
            : response()->json(['error' => 'El servicio de avisos del navegador no lo aceptó. Desactiva y vuelve a activar los avisos.'], 422);
    }

    private function validar(Request $request): array
    {
        $datos = $request->validate(['endpoint' => 'required|url:https|max:1000']);
        $servidor = (string) parse_url($datos['endpoint'], PHP_URL_HOST);
        abort_unless(preg_match(self::SERVICIOS, $servidor) === 1, 422, 'Ese navegador no es compatible con los avisos.');

        return $datos;
    }

    /** A short name to tell devices apart: "Android · Chrome". */
    private function dispositivo(string $agente): string
    {
        $sistema = match (true) {
            str_contains($agente, 'iPhone') || str_contains($agente, 'iPad') => 'iPhone',
            str_contains($agente, 'Android') => 'Android',
            str_contains($agente, 'Windows') => 'Windows',
            str_contains($agente, 'Mac OS') => 'Mac',
            default => 'Otro',
        };
        $navegador = match (true) {
            str_contains($agente, 'Edg/') => 'Edge',
            str_contains($agente, 'Firefox') => 'Firefox',
            str_contains($agente, 'Chrome') => 'Chrome',
            str_contains($agente, 'Safari') => 'Safari',
            default => 'navegador',
        };

        return "{$sistema} · {$navegador}";
    }
}
