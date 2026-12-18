<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ANTERIOR = 'Buenas noches caserita, gracias por tu interés. Te adjunto el QR para el pago de tu producto. ¿Solo quieres una unidad, verdad? Si es así, puedes realizar el pago con el QR que te estoy enviando y adjuntarnos el comprobante para que lo revisemos e inmediatamente nos pongamos a preparar tu pedido. Si quieres más productos, avísame cuántos quieres por favor y te enviaremos otro QR.';

    private const NUEVO = 'Buenas noches caserita, gracias por tu interés. Ya anoté tu producto: el total es Bs 40. Paga con este QR, por favor, y después mándanos la captura del comprobante para que lo revisemos y preparemos tu pedido. Si quieres algo más, avísame y lo sumamos a tu pedido.';

    /**
     * The old example message promised "otro QR" for more products, but the open-amount QR works for any
     * total. Saving the settings form stores the example as is, so it is replaced only when nobody changed it.
     */
    public function up(): void
    {
        DB::table('ajustes')->where('clave', 'chatbot_mensaje_qr')->where('valor', self::ANTERIOR)->update(['valor' => self::NUEVO]);
        Cache::forget('ajustes');
    }

    public function down(): void
    {
        DB::table('ajustes')->where('clave', 'chatbot_mensaje_qr')->where('valor', self::NUEVO)->update(['valor' => self::ANTERIOR]);
        Cache::forget('ajustes');
    }
};
