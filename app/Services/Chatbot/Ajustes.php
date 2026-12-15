<?php

namespace App\Services\Chatbot;

use App\Models\Ajuste;

/**
 * Store information the assistant uses, edited from the admin panel (WhatsApp > Información del bot).
 */
class Ajustes
{
    public const CLAVES = [
        'chatbot_nombre_tienda' => '',
        'chatbot_presentacion' => '',
        'chatbot_horario' => '',
        'chatbot_envios' => '',
        'chatbot_costo_envio' => '0',
        'chatbot_envio_gratis_desde' => '',
        'chatbot_recojo' => '',
        'chatbot_politicas' => '',
        'chatbot_preguntas' => '',
        'chatbot_instrucciones' => '',
        'chatbot_mensaje_pago_confirmado' => '¡Recibimos tu pago! Tu pedido #{pedido} ya está confirmado. Te avisamos cuando salga. 💛',
        'chatbot_mensaje_traspaso' => '',
    ];

    public static function todos(): array
    {
        $guardados = Ajuste::todos();
        $valores = [];
        foreach (self::CLAVES as $clave => $porDefecto) {
            $valores[$clave] = $guardados[$clave] ?? $porDefecto;
        }

        return $valores;
    }

    public static function get(string $clave): string
    {
        return (string) (self::todos()[$clave] ?? '');
    }

    public static function costoEnvio(float $subtotal): float
    {
        $gratisDesde = (float) str_replace(',', '.', self::get('chatbot_envio_gratis_desde'));
        if ($gratisDesde > 0 && $subtotal >= $gratisDesde) {
            return 0.0;
        }

        return max(0.0, (float) str_replace(',', '.', self::get('chatbot_costo_envio')));
    }
}
