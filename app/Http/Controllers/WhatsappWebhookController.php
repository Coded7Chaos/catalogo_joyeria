<?php

namespace App\Http\Controllers;

use App\Jobs\ResponderWhatsapp;
use App\Services\Chatbot\Control;
use App\Services\Chatbot\Mensajeria;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Webhook URL to paste in Meta's app dashboard: https://<dominio>/webhooks/whatsapp
 */
class WhatsappWebhookController extends Controller
{
    /** Meta calls this once to check the URL, with the verify token chosen in .env. */
    public function verificar(Request $request)
    {
        $token = (string) config('chatbot.whatsapp.verify_token');

        if ($request->query('hub_mode') === 'subscribe'
            && $token !== ''
            && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    public function recibir(Request $request, Mensajeria $mensajeria, Control $control)
    {
        if (! $this->firmaValida($request)) {
            Log::warning('WhatsApp webhook con firma inválida', ['ip' => $request->ip()]);

            return response('Invalid signature', 401);
        }

        try {
            $contactos = $mensajeria->procesarWebhook($request->json()->all());
        } catch (Throwable $e) {
            // Always answer 200 so Meta does not retry forever; the error stays in the log.
            Log::error('WhatsApp webhook: error al guardar', ['error' => $e->getMessage()]);

            return response('OK', 200);
        }

        foreach ($contactos as $contacto) {
            $control->aprobarSiEsDelLive($contacto->refresh());

            // Usually the cron runner answers, a few seconds after the customer stops writing.
            // Without the cron, this request waits that time itself after answering Meta.
            if (config('chatbot.activo') && $contacto->atiendeBot() && ! $control->cronFunciona()) {
                $ultimo = (int) $contacto->mensajes()->where('direccion', 'entrante')->max('id');
                ResponderWhatsapp::dispatch($contacto->id, false, $ultimo)->afterResponse();
            }
        }

        return response('OK', 200);
    }

    private function firmaValida(Request $request): bool
    {
        $secreto = (string) config('chatbot.whatsapp.app_secret');
        if ($secreto === '') {
            // Without the app secret anyone could post fake messages, so refuse everything.
            return false;
        }

        $firma = (string) $request->header('X-Hub-Signature-256');
        $esperada = 'sha256='.hash_hmac('sha256', $request->getContent(), $secreto);

        return $firma !== '' && hash_equals($esperada, $firma);
    }
}
