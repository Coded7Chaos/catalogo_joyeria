<?php

namespace App\Http\Controllers;

use App\Services\Chatbot\Pedidos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Receives BNB's "ReceiveNotification" call when a QR is paid.
 *
 * BNB sends QRId, Gloss, sourceBankId, originName, VoucherId, TransactionDateTime, additionalData,
 * amount and currencyId, and expects {"success": true, "message": "OK"}.
 * Nothing in the body is trusted: the order is confirmed only after asking BNB for the QR's state.
 */
class BnbWebhookController extends Controller
{
    public function __construct(private Pedidos $pedidos)
    {
    }

    public function recibir(Request $request, string $clave): JsonResponse
    {
        $esperada = (string) config('chatbot.bnb.clave_notificacion');
        if ($esperada === '' || ! hash_equals($esperada, $clave)) {
            return response()->json(['success' => false, 'message' => 'No autorizado'], 404);
        }

        $qrId = $request->input('QRId', $request->input('qrId'));
        if (! is_scalar($qrId) || (string) $qrId === '') {
            return response()->json(['success' => false, 'message' => 'Falta QRId']);
        }

        try {
            $resultado = $this->pedidos->confirmarPagoBnb((string) $qrId);
        } catch (Throwable $e) {
            Log::warning("Aviso de BNB para el QR {$qrId} sin confirmar: ".$e->getMessage());

            return response()->json(['success' => false, 'message' => 'No se pudo confirmar el pago con BNB']);
        }

        return match ($resultado) {
            'pagado', 'ya_pagado' => response()->json(['success' => true, 'message' => 'OK']),
            'desconocido' => response()->json(['success' => false, 'message' => 'QR desconocido']),
            default => response()->json(['success' => false, 'message' => 'BNB no registra el pago de este QR']),
        };
    }
}
