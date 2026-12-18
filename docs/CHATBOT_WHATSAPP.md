# Asistente de ventas por WhatsApp

El catálogo de joyería atiende el WhatsApp de la tienda con Claude. Todo vive en este mismo sitio Laravel:

- **Webhook** `POST /webhooks/whatsapp`: recibe los mensajes de la WhatsApp Cloud API (Meta).
- **Panel** `Admin > WhatsApp`, solo para administradores:
  - **Chats**: cada conversación con lo que escribió el cliente, lo que respondió el bot y lo que respondió el equipo. Puedes responder a mano (texto o imagen), tomar el control o devolver el chat al bot.
  - **Pedidos**: pedidos hechos por WhatsApp, con el QR enviado y la imagen del comprobante que mandó el cliente. El botón **Pago verificado** marca el pedido como pagado, descuenta el stock y avisa al cliente.
  - **QR de cobro**: los QR que se hacen en la app del banco, cada uno con su monto.
  - **Contactos**: números guardados con nombre y notas.
  - **Información del bot**: envíos, políticas, preguntas frecuentes, horario e indicaciones extra. Aquí también está la URL del webhook para copiarla.

## Cómo funciona una venta

1. El cliente escribe. El bot busca en el catálogo (precios y stock salen siempre de la base de datos) y responde.
2. Cuando el cliente confirma el resumen, el bot crea el pedido (`ventas`, `origen = whatsapp`, estado `pendiente`) con el costo de envío configurado.
3. Si hay un QR **disponible** del **mismo monto exacto**, el sistema se lo envía al cliente. Si no hay, el bot le dice que en un momento le llega, y en **Pedidos** aparece el aviso para subir un QR de ese monto y enviarlo con un clic.
4. El cliente manda la captura del comprobante; queda adjunta al pedido.
5. Una persona revisa en el banco que llegó el pago y presiona **Pago verificado**. Recién ahí baja el stock.

Un QR "para un solo pedido" queda asignado al pedido y pasa a usado al verificar el pago; si el pedido se cancela, vuelve a quedar disponible. Un QR "para varios pedidos" nunca se bloquea.

## Cuándo responde una persona

El chat pasa a modo **Persona** (y el bot deja de responder) cuando:

- el cliente pide hablar con alguien, hay un reclamo, cambio o devolución, un pedido especial o al por mayor, un pedido de descuento, o el bot no tiene la información;
- alguien del equipo responde a mano desde el panel o presiona **Tomar el control**;
- Claude falla o no está configurado (el motivo se ve en el panel; al cliente no se le envía nada).

Para que el bot vuelva a atender, presiona **Devolver al bot**.

El bot habla con naturalidad y no se presenta como bot, pero si un cliente pregunta en serio si habla con una persona, dice que es el asistente virtual de la tienda y ofrece pasarlo con alguien del equipo.

## Ventana de 24 horas de WhatsApp

WhatsApp solo permite mensajes libres hasta 24 horas después del último mensaje del cliente. Pasado ese tiempo, el panel desactiva la caja de respuesta hasta que el cliente vuelva a escribir. (Las plantillas aprobadas por Meta para escribir fuera de esa ventana no están incluidas todavía.)

Si un cliente tiene un pedido pagado sin entregar, el bot le escribe unas horas antes de que se cierre la ventana para que conteste y la ventana siga abierta. Cuando la conversación ya terminó, presiona **Cerrar chat** (arriba del chat, o en el menú ⋮ de la lista): mientras el chat esté cerrado el bot no le escribe por su cuenta. Si el cliente vuelve a escribir, el chat se abre solo; también puedes presionar **Reabrir chat**.

## Editar un producto de un pedido

En **Pedidos**, cada producto tiene su foto con un lápiz (en la computadora aparece al pasar el mouse; en el celular siempre se ve). El lápiz abre ahí mismo el producto para cambiar la foto, quitarla, y cambiar el nombre. La cantidad y el precio solo se cambian mientras el pedido está **por cobrar**: si ya está pagado, el total tiene que seguir cuadrando con lo que pagó la clienta. Un producto sin foto muestra un **+**: tócalo para elegir una imagen, o arrastra una imagen encima. Las fotos se guardan en el pedido; no se le envían a la clienta.

El lápiz junto a **Ver chat** edita el pedido completo (nombre y punto de entrega, y los productos mientras está por cobrar).

## Auditoría

**WhatsApp > Auditoría** muestra quién cambió qué y cuándo: pedidos (pagos, entregas, cancelaciones, productos, notas, QR enviados), chats (tomar el control, aprobar, cerrar, archivar, eliminar), contactos, QR de cobro y la información del bot, con el valor de antes y el de después. También anota lo que el bot hizo por su cuenta: pedidos que registró, comprobantes que guardó, chats que pasó a una persona y avisos de 24 horas. Se filtra por tipo, por persona (o solo el bot), por número de pedido y por texto. Nada de aquí se puede editar ni borrar desde el panel.

## Configuración en el servidor (.env)

Estos valores van en el `.env` del hosting, nunca en el código ni en el panel:

| Variable | De dónde sale |
|---|---|
| `WHATSAPP_TOKEN` | Token de acceso permanente de un usuario del sistema en Meta Business (con permisos `whatsapp_business_messaging` y `whatsapp_business_management`). |
| `WHATSAPP_PHONE_NUMBER_ID` | Meta for Developers > tu app > WhatsApp > Configuración de la API > Identificador del número de teléfono. |
| `WHATSAPP_VERIFY_TOKEN` | Una frase que inventas tú; la misma se pega en Meta al configurar el webhook. |
| `WHATSAPP_APP_SECRET` | Meta for Developers > tu app > Configuración > Básica > Clave secreta de la app. Sin ella el webhook rechaza todo. |
| `ANTHROPIC_API_KEY` | console.anthropic.com > API Keys. |
| `CHATBOT_MODEL` | `claude-opus-5-5` por defecto. `claude-haiku-5-5` cuesta bastante menos por mensaje. |
| `CHATBOT_EFFORT` | `low` por defecto, suficiente para un chat de ventas. |
| `CHATBOT_ACTIVO` | `false` apaga las respuestas automáticas; los mensajes se siguen guardando. |
| `CHATBOT_MONEDA` | `Bs` por defecto. |

Después de cambiar el `.env` en producción hay que correr `php artisan config:cache`.

Las llamadas a Claude usan el respaldo del lado del servidor de Anthropic (`fallbacks: "default"`): si el modelo declina un mensaje por política, Anthropic lo reintenta con otro modelo. Si aun así no responde, el chat pasa a una persona.

## Conectar el webhook en Meta

1. Despliega la rama y corre las migraciones (`php artisan migrate`).
2. Copia la URL de **Admin > WhatsApp > Información del bot** (`https://<tu-dominio>/webhooks/whatsapp`).
3. En Meta for Developers > tu app > WhatsApp > Configuración > Webhook, pega la URL y el `WHATSAPP_VERIFY_TOKEN`, verifica y suscríbete al campo **messages**.
4. Escribe al número desde otro teléfono y mira el chat en el panel.

## Notas técnicas

- El bot responde después de contestar 200 a Meta (`dispatch()->afterResponse()`), así que no necesita un worker de colas en Hostinger.
- Las imágenes de los QR se guardan en PNG/JPG en `storage/app/public/qr` con nombres aleatorios, porque WhatsApp no envía WebP y necesita una URL pública para descargarlas. Requiere `php artisan storage:link` (ya está en el deploy).
- El código está en `app/Services/Chatbot`, `app/Http/Controllers/WhatsappWebhookController.php`, `app/Http/Controllers/Admin/WhatsappAdminController.php` y `resources/js/Pages/Admin/Whatsapp`. Las pruebas en `tests/Feature/ChatbotWhatsappTest.php` no llaman a Meta ni a Claude.
