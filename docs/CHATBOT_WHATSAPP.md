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

## Cobro automático con QR de BNB

Si el `.env` tiene las credenciales de BNB (Open Banking, API "QR Simple"), el cobro cambia así:

1. Al crear el pedido, el sitio le pide a BNB un QR **de un solo uso** con el total exacto. Vale `BNB_DIAS_VIGENCIA` días (1 por defecto). No hace falta subir QR por monto.
2. El cliente paga desde la app de cualquier banco. BNB llama a la URL de aviso de pago del sitio.
3. El aviso de BNB no viene firmado, así que el sitio **no confía en lo que dice**: vuelve a preguntar a BNB el estado del QR y solo si BNB responde "usado" marca el pedido como pagado, baja el stock y avisa al cliente. El panel muestra "Confirmado por BNB" con el código del comprobante.
4. Cada 5 minutos el sitio revisa en BNB los pedidos pendientes con QR de BNB, por si algún aviso se perdió (`php artisan bnb:revisar-pagos`). En **Pedidos** también está el botón **Revisar en BNB**.
5. Si se cancela el pedido, el QR se anula en BNB. Si BNB no responde al crear el QR, se usa un QR subido a mano del mismo monto, como antes.

El botón **Pago verificado** sigue funcionando como respaldo.

### Pasos para activarlo

1. BNB te da un `accountId` y un `authorizationId`. Ponlos en `BNB_ACCOUNT_ID` y `BNB_AUTHORIZATION_ID`.
2. BNB pide cambiar el `authorizationId` antes del primer uso. En el servidor corre `php artisan bnb:cambiar-clave`; pide la clave nueva sin mostrarla (15 caracteres o más, con letra, número y símbolo). Luego pon la clave nueva en `BNB_AUTHORIZATION_ID` y corre `php artisan config:cache`.
3. Inventa una frase larga y difícil de adivinar para `BNB_CLAVE_NOTIFICACION`. La URL de aviso queda así y también aparece en **Información del bot**: `https://<tu-dominio>/webhooks/bnb/<BNB_CLAVE_NOTIFICACION>/ReceiveNotification`. Dásela a BNB y a nadie más.
4. En Hostinger, agrega un cron que corra cada minuto `php artisan schedule:run` (para la revisión cada 5 minutos).
5. Las direcciones por defecto son las del **ambiente de pruebas** de BNB. Para producción, BNB te dará las suyas: ponlas en `BNB_AUTH_URL` y `BNB_QR_URL`.

| Variable | De dónde sale |
|---|---|
| `BNB_ACCOUNT_ID` | Lo da BNB. |
| `BNB_AUTHORIZATION_ID` | Lo da BNB; luego la clave nueva de `bnb:cambiar-clave`. |
| `BNB_CLAVE_NOTIFICACION` | Una frase que inventas tú; va dentro de la URL de aviso. |
| `BNB_AUTH_URL`, `BNB_QR_URL` | Ambiente de pruebas por defecto; BNB da las de producción. |
| `BNB_CUENTA_DESTINO` | `1` = cuenta en bolivianos (por defecto), `2` = cuenta en moneda extranjera. |
| `BNB_MONEDA` | `BOB` por defecto. |
| `BNB_DIAS_VIGENCIA` | Días que vale cada QR, `1` por defecto. |

Hay dos cosas que el documento de BNB no deja claras y conviene confirmar con ellos al recibir las credenciales: si el token se pide con `accountId`/`authorizationId` (la tabla) o con `username`/`password` (el ejemplo curl), y cuánto dura el token. El sitio usa la tabla y renueva el token cada 20 minutos o cuando BNB lo rechaza.

## Cuándo responde una persona

El chat pasa a modo **Persona** (y el bot deja de responder) cuando:

- el cliente pide hablar con alguien, hay un reclamo, cambio o devolución, un pedido especial o al por mayor, un pedido de descuento, o el bot no tiene la información;
- alguien del equipo responde a mano desde el panel o presiona **Tomar el control**;
- Claude falla o no está configurado (el motivo se ve en el panel; al cliente no se le envía nada).

Para que el bot vuelva a atender, presiona **Devolver al bot**.

El bot habla con naturalidad y no se presenta como bot, pero si un cliente pregunta en serio si habla con una persona, dice que es el asistente virtual de la tienda y ofrece pasarlo con alguien del equipo.

## Ventana de 24 horas de WhatsApp

WhatsApp solo permite mensajes libres hasta 24 horas después del último mensaje del cliente. Pasado ese tiempo, el panel desactiva la caja de respuesta hasta que el cliente vuelva a escribir. (Las plantillas aprobadas por Meta para escribir fuera de esa ventana no están incluidas todavía.)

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
- El código está en `app/Services/Chatbot` (BNB en `BnbCliente.php` y `Pedidos.php`), `app/Http/Controllers/WhatsappWebhookController.php`, `app/Http/Controllers/BnbWebhookController.php`, `app/Http/Controllers/Admin/WhatsappAdminController.php` y `resources/js/Pages/Admin/Whatsapp`. Las pruebas en `tests/Feature/ChatbotWhatsappTest.php` y `tests/Feature/CobroBnbTest.php` no llaman a Meta, a Claude ni a BNB.
