<?php

/*
 * WhatsApp sales assistant. Every secret is read from .env on the server; none is stored in the database.
 */
return [
    'activo' => env('CHATBOT_ACTIVO', true),

    'whatsapp' => [
        'token' => env('WHATSAPP_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'api_version' => env('WHATSAPP_API_VERSION', 'v23.0'),
        'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
    ],

    'claude' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        // claude-opus-5-5 is the default. claude-haiku-5-5 costs much less per message.
        'modelo' => env('CHATBOT_MODEL', 'claude-opus-5-5'),
        'esfuerzo' => env('CHATBOT_EFFORT', 'low'),
        'max_tokens' => (int) env('CHATBOT_MAX_TOKENS', 4096),
        // How many earlier messages of the chat the assistant reads each time. Fewer messages, cheaper replies.
        'historial' => (int) env('CHATBOT_HISTORIAL', 30),
        // How many of the customer's latest screenshots Claude sees (when "lee las capturas" is on).
        'imagenes' => (int) env('CHATBOT_IMAGENES', 4),
        // A customer message longer than this is cut before it reaches Claude.
        'max_caracteres_mensaje' => (int) env('CHATBOT_MAX_CARACTERES', 800),
    ],

    // Backup model on a computer of the store: Ollama behind a Cloudflare Tunnel protected by
    // Cloudflare Access (see docs/MODELO_LOCAL.md). Which model answers is chosen in the panel.
    'local' => [
        'url' => env('CHATBOT_LOCAL_URL'),                    // e.g. https://ia.tudominio.com
        'cf_access_id' => env('CHATBOT_LOCAL_CF_ID'),         // Cloudflare Access service token
        'cf_access_secret' => env('CHATBOT_LOCAL_CF_SECRET'),
        // Without a graphics card the computer is slow: one answer can take a minute or more.
        'timeout' => (int) env('CHATBOT_LOCAL_TIMEOUT', 180),
        'contexto' => (int) env('CHATBOT_LOCAL_CONTEXTO', 8192),
        'max_tokens' => (int) env('CHATBOT_LOCAL_MAX_TOKENS', 700),
    ],

    // Notice to customers with a paid order not delivered yet, before the 24-hour WhatsApp window closes
    // (see App\Services\Chatbot\AvisoVentana). Hours are La Paz time; no messages outside them.
    'aviso_ventana' => [
        'horas_antes' => (int) env('CHATBOT_AVISO_HORAS_ANTES', 4),
        'maximo' => (int) env('CHATBOT_AVISO_MAXIMO', 2), // notices per order at most
        'desde' => 8,
        'hasta' => 21,
    ],

    // Sales from the TikTok lives: more units than this of one product go to a person to check.
    // (The usual top price is set in the panel: Información del bot > Control del bot.)
    'live' => [
        'cantidad_maxima' => (int) env('CHATBOT_CANTIDAD_MAXIMA', 10),
    ],

    // The bot answers a waiting chat only if the customer's last message is newer than this.
    'responder_hasta_horas' => (int) env('CHATBOT_RESPONDER_HASTA_HORAS', 12),

    // Opening hours in the admin panel are read in this time zone.
    'zona_horaria' => env('CHATBOT_ZONA_HORARIA', 'America/La_Paz'),

    // US$ per million tokens, only to estimate the cost in the panel (Anthropic bills the real amount).
    'precios' => [
        'claude-haiku-5-5' => ['entrada' => 0.10, 'salida' => 0.50, 'cache_lectura' => 0.01, 'cache_escritura' => 0.125],
        'claude-sonnet-5-5' => ['entrada' => 2.00, 'salida' => 10.00, 'cache_lectura' => 0.10, 'cache_escritura' => 2.50],
        'claude-opus-5-5' => ['entrada' => 4.00, 'salida' => 20.00, 'cache_lectura' => 0.20, 'cache_escritura' => 5.00],
    ],

    'moneda' => env('CHATBOT_MONEDA', 'Bs'),
];
