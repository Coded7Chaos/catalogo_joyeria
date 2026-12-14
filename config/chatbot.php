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
        // How many earlier messages of the chat the assistant reads each time.
        'historial' => (int) env('CHATBOT_HISTORIAL', 30),
    ],

    'moneda' => env('CHATBOT_MONEDA', 'Bs'),
];
