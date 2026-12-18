<?php

namespace App\Services\Chatbot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The backup model: Ollama running on a computer of the store, reached through a Cloudflare Tunnel
 * protected by Cloudflare Access (see docs/MODELO_LOCAL.md).
 *
 * It speaks Ollama's own chat API and turns the bot's messages and tools, written for Claude,
 * into Ollama's format and back, so the assistant works the same with either model.
 */
class ModeloLocal implements ClienteClaude
{
    public function configurado(): bool
    {
        return filled(config('chatbot.local.url'));
    }

    public function protegido(): bool
    {
        return filled(config('chatbot.local.cf_access_id')) && filled(config('chatbot.local.cf_access_secret'));
    }

    public function modelo(): string
    {
        return trim((string) Ajustes::get('chatbot_local_modelo')) ?: 'gemma4:e4b';
    }

    /** Tools that need to see an image: the local model gets no images, so it never gets them. */
    private const SIN_IMAGENES = ['revisar_comprobante'];

    public function crear(array $sistema, array $mensajes, array $herramientas): array
    {
        $datos = $this->chat([
            'model' => $this->modelo(),
            'messages' => $this->mensajes($sistema, $mensajes),
            'tools' => array_map(fn (array $h) => [
                'type' => 'function',
                'function' => [
                    'name' => $h['name'],
                    'description' => $h['description'] ?? '',
                    'parameters' => $h['inputSchema'] ?? $h['input_schema'] ?? ['type' => 'object', 'properties' => new \stdClass],
                ],
            ], array_values(array_filter($herramientas, fn (array $h) => ! in_array($h['name'], self::SIN_IMAGENES, true)))),
            'options' => [
                'num_ctx' => (int) config('chatbot.local.contexto'),
                'num_predict' => (int) config('chatbot.local.max_tokens'),
                'temperature' => 0.4,
            ],
        ]);

        $mensaje = $datos['message'] ?? null;
        if (! is_array($mensaje)) {
            throw new RuntimeException('El modelo local respondió algo que no se entiende.');
        }

        $bloques = [];
        $texto = $this->limpiar((string) ($mensaje['content'] ?? ''));
        if ($texto !== '') {
            $bloques[] = ['type' => 'text', 'text' => $texto];
        }

        $usaHerramientas = false;
        foreach ((array) ($mensaje['tool_calls'] ?? []) as $llamada) {
            $funcion = (array) ($llamada['function'] ?? []);
            $argumentos = $funcion['arguments'] ?? [];
            if (is_string($argumentos)) {
                $argumentos = json_decode($argumentos, true) ?? [];
            }
            if (blank($funcion['name'] ?? null)) {
                continue;
            }

            $usaHerramientas = true;
            $bloques[] = [
                'type' => 'tool_use',
                'id' => (string) ($llamada['id'] ?? 'local_'.Str::random(12)),
                'name' => (string) $funcion['name'],
                'input' => (array) $argumentos,
            ];
        }

        return [
            'stop_reason' => $usaHerramientas ? 'tool_use' : 'end_turn',
            'bloques' => $bloques,
            'contenido' => $bloques,
            'uso' => [
                'proveedor' => 'local',
                'entrada' => (int) ($datos['prompt_eval_count'] ?? 0),
                'salida' => (int) ($datos['eval_count'] ?? 0),
            ],
        ];
    }

    /**
     * Checks the connection from the panel: which models the computer has, and a short answer
     * from the chosen one (the first answer can take a while: the model loads into memory).
     *
     * @return array{ok: bool, mensaje: string}
     */
    public function probar(): array
    {
        if (! $this->configurado()) {
            return ['ok' => false, 'mensaje' => 'Falta CHATBOT_LOCAL_URL en el .env del servidor.'];
        }

        try {
            try {
                $lista = $this->cliente(20)->get($this->url('/api/tags'));
            } catch (ConnectionException $e) {
                return ['ok' => false, 'mensaje' => 'No se pudo conectar con '.config('chatbot.local.url').': '.Str::limit($e->getMessage(), 120)];
            }
            $modelos = collect($this->validar($lista)['models'] ?? [])->pluck('name');
            if (! $modelos->contains($this->modelo())) {
                return ['ok' => false, 'mensaje' => "La computadora responde, pero no tiene el modelo {$this->modelo()}. Tiene: "
                    .($modelos->implode(', ') ?: 'ninguno').'. Descárgalo con: ollama pull '.$this->modelo()];
            }

            $inicio = microtime(true);
            $datos = $this->chat([
                'model' => $this->modelo(),
                'messages' => [['role' => 'user', 'content' => 'Responde solo con la palabra: listo']],
                'options' => ['num_predict' => 10],
            ]);
            $segundos = round(microtime(true) - $inicio);
            $respuesta = Str::limit($this->limpiar((string) ($datos['message']['content'] ?? '')), 40);

            return ['ok' => true, 'mensaje' => "Conectado con {$this->modelo()}. Respondió «{$respuesta}» en {$segundos} s."];
        } catch (Throwable $e) {
            return ['ok' => false, 'mensaje' => $e->getMessage()];
        }
    }

    /** POST /api/chat without streaming; keeps the model loaded and without "thinking", which is slow on a CPU. */
    private function chat(array $cuerpo): array
    {
        $cuerpo += ['stream' => false, 'keep_alive' => '24h', 'think' => false];
        $respuesta = $this->enviar('/api/chat', $cuerpo);

        // A model without a thinking mode refuses the "think" option: ask again without it.
        if ($respuesta->failed() && str_contains((string) $respuesta->json('error'), 'think')) {
            unset($cuerpo['think']);
            $respuesta = $this->enviar('/api/chat', $cuerpo);
        }

        return $this->validar($respuesta);
    }

    private function enviar(string $ruta, array $cuerpo): Response
    {
        $segundos = (int) config('chatbot.local.timeout');
        try {
            return $this->cliente($segundos)->post($this->url($ruta), $cuerpo);
        } catch (ConnectionException $e) {
            throw new RuntimeException("El modelo local no respondió a tiempo ({$segundos} s) o no se pudo conectar: ".Str::limit($e->getMessage(), 120), 0, $e);
        }
    }

    private function validar(Response $respuesta): array
    {
        if ($respuesta->redirect() || $respuesta->status() === 403) {
            throw new RuntimeException('Cloudflare Access no dejó pasar al servidor: revisa CHATBOT_LOCAL_CF_ID y CHATBOT_LOCAL_CF_SECRET.');
        }
        if (in_array($respuesta->status(), [502, 503, 530], true)) {
            throw new RuntimeException('El túnel no llega a la computadora: ¿está prendida, con Ollama y cloudflared abiertos?');
        }
        if ($respuesta->failed()) {
            throw new RuntimeException("El modelo local respondió {$respuesta->status()}: ".Str::limit((string) ($respuesta->json('error') ?? $respuesta->body()), 200));
        }

        $datos = $respuesta->json();
        if (! is_array($datos)) {
            throw new RuntimeException('La URL del modelo local no devolvió datos de Ollama. Revisa CHATBOT_LOCAL_URL.');
        }

        return $datos;
    }

    private function cliente(int $segundos): PendingRequest
    {
        $cabeceras = $this->protegido() ? [
            'CF-Access-Client-Id' => config('chatbot.local.cf_access_id'),
            'CF-Access-Client-Secret' => config('chatbot.local.cf_access_secret'),
        ] : [];

        return Http::withHeaders($cabeceras)->acceptJson()->withoutRedirecting()->connectTimeout(10)->timeout($segundos);
    }

    private function url(string $ruta): string
    {
        return rtrim((string) config('chatbot.local.url'), '/').$ruta;
    }

    /** Some models write their reasoning between <think> tags: the customer never sees it. */
    private function limpiar(string $texto): string
    {
        return trim(preg_replace('/<think>.*?(<\/think>|$)/s', '', $texto));
    }

    /**
     * The bot's conversation (Claude's format: blocks of text, tool_use and tool_result) in Ollama's
     * format: one system message, then user / assistant (with tool_calls) / tool messages.
     */
    private function mensajes(array $sistema, array $mensajes): array
    {
        $salida = [['role' => 'system', 'content' => implode("\n\n", $sistema)]];
        $herramientaDe = [];

        foreach ($mensajes as $mensaje) {
            $bloques = $this->bloques($mensaje['content'] ?? '');

            if (($mensaje['role'] ?? '') === 'assistant') {
                $textos = [];
                $llamadas = [];
                foreach ($bloques as $b) {
                    if (($b['type'] ?? '') === 'text') {
                        $textos[] = (string) $b['text'];
                    } elseif (($b['type'] ?? '') === 'tool_use') {
                        $herramientaDe[$b['id'] ?? ''] = $b['name'] ?? '';
                        $llamadas[] = ['function' => ['name' => $b['name'] ?? '', 'arguments' => (object) ($b['input'] ?? [])]];
                    }
                }
                $salida[] = ['role' => 'assistant', 'content' => implode("\n", $textos)] + ($llamadas ? ['tool_calls' => $llamadas] : []);

                continue;
            }

            $textos = [];
            foreach ($bloques as $b) {
                if (($b['type'] ?? '') === 'tool_result') {
                    $id = $b['toolUseID'] ?? $b['tool_use_id'] ?? '';
                    $contenido = $b['content'] ?? '';
                    $salida[] = [
                        'role' => 'tool',
                        'tool_name' => $herramientaDe[$id] ?? '',
                        'content' => is_string($contenido) ? $contenido : json_encode($contenido, JSON_UNESCAPED_UNICODE),
                    ];
                } elseif (($b['type'] ?? '') === 'text') {
                    $textos[] = (string) $b['text'];
                }
            }
            if ($textos !== []) {
                $salida[] = ['role' => 'user', 'content' => implode("\n", $textos)];
            }
        }

        return $salida;
    }

    /** Message content as arrays: a string, our own block arrays, or Claude SDK objects (when Claude answered earlier in the same reply). */
    private function bloques(mixed $contenido): array
    {
        if (is_string($contenido)) {
            return [['type' => 'text', 'text' => $contenido]];
        }

        return array_map(function ($bloque) {
            if (is_array($bloque)) {
                return $bloque;
            }

            $arreglo = json_decode(json_encode($bloque), true);
            if (is_array($arreglo) && isset($arreglo['type'])) {
                return $arreglo;
            }

            return [
                'type' => $bloque->type ?? '',
                'text' => $bloque->text ?? '',
                'id' => $bloque->id ?? '',
                'name' => $bloque->name ?? '',
                'input' => (array) ($bloque->input ?? []),
            ];
        }, (array) $contenido);
    }
}
