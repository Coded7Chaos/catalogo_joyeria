<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Chooses the model that answers: Claude or the store's local model, as set in the panel.
 * With the backup option on, if the chosen one fails the other one answers; if both fail,
 * the error goes up and the chat is handed to a person, as before.
 */
class ClienteConRespaldo implements ClienteClaude
{
    public function __construct(
        private ClienteClaude $claude,
        private ModeloLocal $local,
    ) {}

    public static function proveedor(): string
    {
        return Ajustes::get('chatbot_proveedor') === 'local' ? 'local' : 'claude';
    }

    public function crear(array $sistema, array $mensajes, array $herramientas): array
    {
        $principal = self::proveedor();
        $orden = [$principal];
        if (Ajustes::get('chatbot_respaldo') === '1') {
            $orden[] = $principal === 'local' ? 'claude' : 'local';
        }

        $primerError = null;
        foreach ($orden as $nombre) {
            // A backup that was never set up is skipped without noise.
            if ($nombre !== $principal && (($nombre === 'local' && ! $this->local->configurado()) || ($nombre === 'claude' && blank(config('chatbot.claude.api_key'))))) {
                continue;
            }

            try {
                $respuesta = $nombre === 'local'
                    ? $this->local->crear($sistema, $mensajes, $herramientas)
                    : $this->claude->crear($sistema, $mensajes, $herramientas);
                $respuesta['uso'] = ['proveedor' => $nombre] + ($respuesta['uso'] ?? []);

                return $respuesta;
            } catch (Throwable $e) {
                Log::warning("Chatbot: el modelo {$nombre} falló".(count($orden) > 1 && $nombre === $principal ? ', se usa el respaldo' : ''), ['error' => $e->getMessage()]);
                $primerError ??= $e;
            }
        }

        throw $primerError;
    }
}
