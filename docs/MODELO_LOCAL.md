# Modelo local de respaldo (Windows + Ollama + Cloudflare)

El bot de WhatsApp puede responder con dos modelos:

- **Claude**, por la API de Anthropic. Es el más capaz y cuesta centavos por mensaje.
- **Modelo local**: Gemma 4 corriendo en una computadora de la tienda. Es gratis, pero más lento y menos capaz.

En el panel se elige cuál responde, con el selector **Responde: Claude / Modelo local** de la página de Chats o en **Información del bot → Modelo que responde**. Si activas **"Si el modelo elegido falla, que responda el otro"**, cada uno es el respaldo del otro. Si los dos fallan, el chat pasa a una persona.

```
WhatsApp → servidor (Hostinger) ──HTTPS + clave de Cloudflare Access──→ ia.tudominio.com
                                                                          │ (túnel de Cloudflare)
                                                                          ▼
                                                    computadora Windows: cloudflared → Ollama → Gemma 4
```

Sin tarjeta de video, cada respuesta tarda entre 30 segundos y un par de minutos. La computadora tiene que estar **prendida y sin suspenderse** mientras deba responder.

## Qué necesitas

- La computadora Windows, con 12 GB de RAM o más y unos 15 GB libres en el disco.
- Un dominio administrado en Cloudflare. En esta guía se llama `tudominio.com`.
- Este repositorio en la Windows. En GitHub: **Code → Download ZIP**, y descomprímelo.

## 1. Instalar Ollama, el modelo y cloudflared

1. Abre **PowerShell** (menú Inicio → escribe "PowerShell").
2. Entra a la carpeta del script. Por ejemplo, si descomprimiste en Descargas:
   ```powershell
   cd "$HOME\Downloads\catalogo_joyeria-master\scripts\modelo-local"
   ```
3. Ejecuta el script:
   ```powershell
   powershell -ExecutionPolicy Bypass -File .\instalar.ps1
   ```

El script hace todo esto:

- Elige el modelo según la RAM: `gemma4:e4b` con 16 GB, `gemma4:e2b` con menos. Para elegirlo tú: `.\instalar.ps1 -Modelo gemma4:e2b`.
- Instala Ollama y descarga el modelo (varios GB).
- Prueba el modelo y muestra cuánto tardó en responder.
- Instala cloudflared.
- Te pregunta si desactiva la suspensión cuando la computadora está enchufada.

Si sale un error de `winget`, instala Ollama a mano desde https://ollama.com/download y cloudflared desde https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/downloads/, y vuelve a ejecutar el script.

Ollama ya arranca solo cuando prendes la computadora. Anota el nombre del modelo que eligió el script.

## 2. Crear el túnel de Cloudflare

El túnel publica Ollama en `https://ia.tudominio.com` sin abrir puertos en tu router.

1. Entra a https://one.dash.cloudflare.com (Cloudflare Zero Trust). Si es la primera vez, elige el plan **Free**: te pide un nombre de equipo y puede pedir una tarjeta, pero no cobra.
2. Ve a **Networks → Tunnels** (en algunas cuentas se llama **Connectors**) → **Create a tunnel** → **Cloudflared**.
3. Nombre: `ia-tienda`. Guarda.
4. En "Install and run a connector" elige **Windows**. Copia el comando que empieza con `cloudflared.exe service install` y una clave larga.
5. En la Windows, abre **PowerShell como administrador** (clic derecho → Ejecutar como administrador), pega el comando y presiona Enter. Así cloudflared queda como servicio y arranca solo con Windows.
6. De vuelta en Cloudflare, el conector debe aparecer como **Connected**. Presiona **Next**.
7. En **Public hostname** (o **Published application routes**):
   - Subdomain: `ia`
   - Domain: `tudominio.com`
   - Service: tipo **HTTP**, URL `localhost:11434`
   - Abre **Additional application settings → HTTP Settings** y en **HTTP Host Header** escribe `localhost:11434`. Sin esto, Ollama rechaza las peticiones.
8. Guarda.

## 3. Protegerlo con Cloudflare Access (obligatorio)

Ollama no tiene contraseña. Sin este paso, cualquiera que encuentre la URL podría usar tu computadora.

**Crear la clave del servidor:**

1. En Zero Trust: **Access → Service auth → Service Tokens → Create Service Token**.
2. Nombre: `servidor-tienda`. Duración: **Non-expiring**.
3. Copia el **Client ID** y el **Client Secret**. El secreto se muestra una sola vez: guárdalo en un lugar seguro.

**Crear la aplicación protegida:**

1. **Access → Applications → Add an application → Self-hosted**.
2. Nombre: `IA tienda`. Dominio: subdominio `ia`, dominio `tudominio.com`.
3. Agrega una política:
   - Nombre: `Solo el servidor`
   - Action: **Service Auth**
   - Include → **Service Token** → `servidor-tienda`
4. Guarda.

**Comprobar:** abre `https://ia.tudominio.com` en el navegador. Debe aparecer la pantalla de Cloudflare que no te deja entrar. Eso es lo correcto: solo el servidor, con la clave, puede pasar.

## 4. Conectar el servidor

En el `.env` del servidor (Hostinger), agrega:

```
CHATBOT_LOCAL_URL=https://ia.tudominio.com
CHATBOT_LOCAL_CF_ID=el Client ID
CHATBOT_LOCAL_CF_SECRET=el Client Secret
```

Luego, por SSH en la carpeta del proyecto, ejecuta `php artisan config:cache`.

Estos datos van solo en el `.env`: nunca en el repositorio ni en un chat.

## 5. Probar y elegir el modelo

1. En el panel: **WhatsApp → Información del bot → Control del bot → Modelo que responde**.
2. En **Modelo local (nombre en Ollama)** escribe el modelo que eligió el script (por ejemplo `gemma4:e4b`) y guarda.
3. Presiona **Probar modelo local**. Debe decir "Conectado con … Respondió «listo» en N s". La primera vez tarda más, porque el modelo se carga en memoria.
4. Para usarlo, elige **Modelo local** con el selector **Responde** de la página de Chats. Para volver, elige **Claude**.

## Si algo falla

| Mensaje en el panel | Qué hacer |
|---|---|
| Cloudflare Access no dejó pasar al servidor | Revisa `CHATBOT_LOCAL_CF_ID` y `CHATBOT_LOCAL_CF_SECRET`, que la política use **Service Auth** y que hayas ejecutado `config:cache`. |
| El túnel no llega a la computadora | La Windows está apagada o suspendida, o no corre cloudflared u Ollama. En Cloudflare, el túnel debe decir **Healthy**. |
| No tiene el modelo … | En la Windows: `ollama pull gemma4:e4b`, o el nombre que escribiste en el panel. |
| No respondió a tiempo | La computadora va lenta. Prueba con `gemma4:e2b`, cierra otros programas o sube `CHATBOT_LOCAL_TIMEOUT` (segundos) en el `.env`. |
| El modelo local respondió 403 | Falta el **HTTP Host Header** `localhost:11434` en el túnel (paso 2.7). |

## Ajustes opcionales del `.env`

| Variable | Por defecto | Para qué |
|---|---|---|
| `CHATBOT_LOCAL_TIMEOUT` | 180 | Segundos que el servidor espera una respuesta. |
| `CHATBOT_LOCAL_CONTEXTO` | 8192 | Memoria de conversación del modelo, en tokens. |
| `CHATBOT_LOCAL_MAX_TOKENS` | 700 | Largo máximo de cada respuesta. |
