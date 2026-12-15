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

    /*
     * Dynamic payment QR from Banco Nacional de Bolivia (Open Banking, "QR Simple" API).
     * Without BNB_ACCOUNT_ID and BNB_AUTHORIZATION_ID the store keeps using the QR images uploaded by hand.
     * The default URLs are BNB's test environment, as given in its documentation; BNB gives the production ones.
     */
    'bnb' => [
        'account_id' => env('BNB_ACCOUNT_ID'),
        'authorization_id' => env('BNB_AUTHORIZATION_ID'),
        'url_autenticacion' => env('BNB_AUTH_URL', 'http://test.bnb.com.bo/ClientAuthentication.API/api/v1/auth'),
        'url_qr' => env('BNB_QR_URL', 'http://test.bnb.com.bo/QRSimple.API/api/v1/main'),
        // 1 = the account in bolivianos, 2 = the account in foreign currency (as BNB numbers them).
        'cuenta_destino' => env('BNB_CUENTA_DESTINO', '1'),
        'moneda' => env('BNB_MONEDA', 'BOB'),
        // Days a QR stays valid; an unpaid order's QR expires after this.
        'dias_vigencia' => (int) env('BNB_DIAS_VIGENCIA', 1),
        // Secret part of the payment notification URL given to BNB. BNB does not sign its notifications,
        // so the URL is kept secret and every notification is checked again against BNB before trusting it.
        'clave_notificacion' => env('BNB_CLAVE_NOTIFICACION'),
        'timeout' => (int) env('BNB_TIMEOUT', 20),
    ],
];
