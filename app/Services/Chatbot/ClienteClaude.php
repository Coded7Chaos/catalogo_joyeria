<?php

namespace App\Services\Chatbot;

/**
 * One call to Claude's Messages API. An interface so tests can answer without the network.
 */
interface ClienteClaude
{
    /**
     * @param  array<int, string>  $sistema  system prompt blocks; the first one is cached
     * @return array{
     *     stop_reason: ?string,
     *     bloques: array<int, array{type: string, text?: string, id?: string, name?: string, input?: array}>,
     *     contenido: mixed
     * } `contenido` is the assistant turn exactly as returned, to send back on the next call.
     */
    public function crear(array $sistema, array $mensajes, array $herramientas): array;
}
