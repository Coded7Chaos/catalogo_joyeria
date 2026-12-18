<?php

namespace App\Services;

use App\Models\Auditoria as Registro;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Writes down who changed what and when. A change made with a person signed in is theirs;
 * otherwise it was the bot (or a scheduled task). Writing it never stops the change itself.
 */
class Auditoria
{
    public const TIPOS = [
        'pedido' => 'Pedidos',
        'chat' => 'Chats',
        'contacto' => 'Contactos',
        'qr' => 'QR de cobro',
        'ajustes' => 'Ajustes del bot',
    ];

    /**
     * @param  string  $tipo  pedido, chat, contacto, qr or ajustes
     * @param  array<int, array{campo: string, antes: mixed, despues: mixed, formato?: string}>  $cambios
     */
    public static function registrar(string $accion, string $tipo, ?int $idObjeto, string $descripcion, array $cambios = [], bool $porBot = false): void
    {
        try {
            // The bot can act while a person is signed in (the "answer now" button): it is still the bot.
            $usuario = $porBot ? null : auth()->user();
            Registro::create([
                'id_admin' => $usuario?->getKey(),
                'autor' => $usuario ? mb_substr((string) ($usuario->nombre ?: $usuario->email), 0, 150) : 'Bot',
                'accion' => mb_substr($accion, 0, 60),
                'tipo' => $tipo,
                'id_objeto' => $idObjeto,
                'descripcion' => mb_strimwidth($descripcion, 0, 500, '…'),
                'cambios' => $cambios === [] ? null : array_values($cambios),
                'ip' => $usuario && ! app()->runningInConsole() ? request()->ip() : null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar en la auditoría: '.$e->getMessage(), compact('accion', 'tipo', 'idObjeto'));
        }
    }

    public static function deModelo(string $accion, string $tipo, Model $objeto, string $descripcion, array $cambios = []): void
    {
        self::registrar($accion, $tipo, (int) $objeto->getKey(), $descripcion, $cambios);
    }

    /** Something the bot did by itself. */
    public static function delBot(string $accion, string $tipo, Model $objeto, string $descripcion, array $cambios = []): void
    {
        self::registrar($accion, $tipo, (int) $objeto->getKey(), $descripcion, $cambios, porBot: true);
    }

    /**
     * The fields whose value changed between two snapshots, labelled for people.
     *
     * @param  array<string, string>  $etiquetas  field => label; only these fields are compared
     * @param  array<string, string>  $formatos  field => dinero | imagen | texto
     */
    public static function diferencias(array $antes, array $despues, array $etiquetas, array $formatos = []): array
    {
        $cambios = [];
        foreach ($etiquetas as $campo => $etiqueta) {
            $a = $antes[$campo] ?? null;
            $d = $despues[$campo] ?? null;
            if (self::normal($a) !== self::normal($d)) {
                $cambios[] = ['campo' => $etiqueta, 'antes' => $a, 'despues' => $d, 'formato' => $formatos[$campo] ?? 'texto'];
            }
        }

        return $cambios;
    }

    private static function normal(mixed $valor): string
    {
        return match (true) {
            $valor === null, $valor === '' => '',
            is_bool($valor) => $valor ? '1' : '0',
            is_numeric($valor) => (string) round((float) $valor, 2),
            is_array($valor) => json_encode($valor),
            default => trim((string) $valor),
        };
    }
}
