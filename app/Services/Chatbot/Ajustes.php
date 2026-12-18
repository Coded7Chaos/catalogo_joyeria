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
        'chatbot_mensaje_pago_confirmado' => '¡Ya verificamos tu pago! 🎉 Tu pedido #{pedido} está confirmado. {entrega}',
        'chatbot_mensaje_traspaso' => '',
        'chatbot_mensaje_aviso_ventana' => '¡Hola caserita! 💛 Tu pedido #{pedido} ya está listo y en las próximas 24 horas lo enviamos. {confirmacion}',
        'chatbot_mensaje_qr' => 'Buenas noches caserita, gracias por tu interés. Te adjunto el QR para el pago de tu producto. ¿Solo quieres una unidad, verdad? Si es así, puedes realizar el pago con el QR que te estoy enviando y adjuntarnos el comprobante para que lo revisemos e inmediatamente nos pongamos a preparar tu pedido. Si quieres más productos, avísame cuántos quieres por favor y te enviaremos otro QR.',

        // Control del bot: switch, approval of new chats, opening hours and daily limits.
        'chatbot_respuestas_activas' => '1',
        'chatbot_requiere_aprobacion' => '1',
        'chatbot_horario_activo' => '0',
        'chatbot_horario_desde' => '09:00',
        'chatbot_horario_hasta' => '21:00',
        'chatbot_horario_dias' => '1,2,3,4,5,6,7',
        'chatbot_max_respuestas_chat_dia' => '20',
        'chatbot_max_respuestas_dia' => '200',
        'chatbot_aprobar_live' => '1',
        'chatbot_espera_segundos' => '25',
        'chatbot_precio_minimo' => '10',
        'chatbot_precio_maximo' => '300',
        'chatbot_aviso_ventana' => '1',
        // Claude sees the customer's latest screenshots (to read "mio" and the price).
        'chatbot_leer_imagenes' => '1',
        // Claude reads the payment receipt and the sale goes on; a person still verifies the payment.
        'chatbot_leer_comprobantes' => '1',
        // Which model answers (claude | local), and whether the other one answers when it fails.
        'chatbot_proveedor' => 'claude',
        'chatbot_respaldo' => '1',
        'chatbot_local_modelo' => 'gemma4:e4b',
    ];

    /** Keys of the "Control del bot" box; the rest is store information for the prompt. */
    public const CONTROL = [
        'chatbot_respuestas_activas', 'chatbot_requiere_aprobacion', 'chatbot_horario_activo',
        'chatbot_horario_desde', 'chatbot_horario_hasta', 'chatbot_horario_dias',
        'chatbot_max_respuestas_chat_dia', 'chatbot_max_respuestas_dia',
        'chatbot_aprobar_live', 'chatbot_espera_segundos', 'chatbot_precio_minimo', 'chatbot_precio_maximo',
        'chatbot_aviso_ventana', 'chatbot_leer_imagenes', 'chatbot_leer_comprobantes', 'chatbot_proveedor', 'chatbot_respaldo', 'chatbot_local_modelo',
    ];

    public static function todos(): array
    {
        $guardados = Ajuste::todos();
        $valores = [];
        foreach (self::CLAVES as $clave => $porDefecto) {
            $valores[$clave] = (string) ($guardados[$clave] ?? $porDefecto);
        }

        return $valores;
    }

    public static function get(string $clave): string
    {
        return (string) (self::todos()[$clave] ?? '');
    }
}
