<?php

namespace App\Services\Chatbot;

use Anthropic\Client;
use RuntimeException;

/**
 * Calls Claude through the official Anthropic PHP SDK.
 */
class ClaudeSdk implements ClienteClaude
{
    private ?Client $cliente = null;

    public function crear(array $sistema, array $mensajes, array $herramientas): array
    {
        $respuesta = $this->cliente()->beta->messages->create(
            model: config('chatbot.claude.modelo'),
            maxTokens: config('chatbot.claude.max_tokens'),
            system: array_map(
                fn (string $texto, int $i) => ['type' => 'text', 'text' => $texto] + ($i === 0 ? ['cacheControl' => ['type' => 'ephemeral']] : []),
                $sistema,
                array_keys($sistema),
            ),
            messages: $mensajes,
            tools: $herramientas,
            // Also caches the chat history, so the extra requests of a reply (after a product search) read it at a tenth of the price.
            cacheControl: ['type' => 'ephemeral'],
            outputConfig: ['effort' => config('chatbot.claude.esfuerzo')],
            // If the model declines a message for policy reasons, Anthropic retries it on a substitute model.
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );

        $bloques = [];
        foreach ($respuesta->content as $bloque) {
            if ($bloque->type === 'text') {
                $bloques[] = ['type' => 'text', 'text' => $bloque->text];
            } elseif ($bloque->type === 'tool_use') {
                $bloques[] = ['type' => 'tool_use', 'id' => $bloque->id, 'name' => $bloque->name, 'input' => (array) $bloque->input];
            }
        }

        $uso = $respuesta->usage;

        return [
            'stop_reason' => $respuesta->stopReason,
            'bloques' => $bloques,
            'contenido' => $respuesta->content,
            'uso' => [
                'entrada' => $uso->inputTokens,
                'salida' => $uso->outputTokens,
                'cache_lectura' => $uso->cacheReadInputTokens ?? 0,
                'cache_escritura' => $uso->cacheCreationInputTokens ?? 0,
            ],
        ];
    }

    private function cliente(): Client
    {
        if ($this->cliente) {
            return $this->cliente;
        }

        $clave = config('chatbot.claude.api_key');
        if (blank($clave)) {
            throw new RuntimeException('Falta ANTHROPIC_API_KEY en el .env del servidor.');
        }

        return $this->cliente = new Client(apiKey: $clave);
    }
}
