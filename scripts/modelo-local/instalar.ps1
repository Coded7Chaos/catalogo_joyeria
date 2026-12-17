# Instala el modelo de respaldo del chatbot en esta computadora Windows:
# Ollama, el modelo Gemma 4 y cloudflared (para el tunel de Cloudflare).
# Guia completa: docs/MODELO_LOCAL.md
#
# Uso, en PowerShell (no hace falta como administrador):
#   powershell -ExecutionPolicy Bypass -File .\instalar.ps1
#   powershell -ExecutionPolicy Bypass -File .\instalar.ps1 -Modelo gemma4:e2b

param(
    [string]$Modelo = ''
)

$ErrorActionPreference = 'Stop'

function Paso($texto) { Write-Host "`n==> $texto" -ForegroundColor Cyan }
function Listo($texto) { Write-Host "    $texto" -ForegroundColor Green }
function Aviso($texto) { Write-Host "    $texto" -ForegroundColor Yellow }

function Actualizar-Path {
    $env:Path = [Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' + [Environment]::GetEnvironmentVariable('Path', 'User')
}

# 1. Elegir el modelo segun la memoria RAM
Paso 'Revisando la memoria de esta computadora'
$ram = [math]::Round((Get-CimInstance Win32_ComputerSystem).TotalPhysicalMemory / 1GB, 1)
if (-not $Modelo) {
    $Modelo = if ($ram -ge 15) { 'gemma4:e4b' } else { 'gemma4:e2b' }
}
Listo "RAM: $ram GB. Modelo elegido: $Modelo"
if ($ram -lt 15 -and $Modelo -eq 'gemma4:e4b') {
    Aviso 'Con menos de 16 GB de RAM, gemma4:e4b puede ir muy lento. Si pasa, usa gemma4:e2b.'
}

# 2. Instalar Ollama
Paso 'Instalando Ollama'
Actualizar-Path
if (Get-Command ollama -ErrorAction SilentlyContinue) {
    Listo 'Ollama ya estaba instalado.'
} else {
    winget install --id Ollama.Ollama -e --accept-source-agreements --accept-package-agreements
    Actualizar-Path
    Listo 'Ollama instalado.'
}

# 3. Ajustes de Ollama para una computadora sin tarjeta de video
Paso 'Configurando Ollama'
[Environment]::SetEnvironmentVariable('OLLAMA_CONTEXT_LENGTH', '8192', 'User')   # memoria de conversacion
[Environment]::SetEnvironmentVariable('OLLAMA_KEEP_ALIVE', '24h', 'User')        # no descargar el modelo de la RAM
[Environment]::SetEnvironmentVariable('OLLAMA_NUM_PARALLEL', '1', 'User')        # un chat a la vez: menos RAM
[Environment]::SetEnvironmentVariable('OLLAMA_MAX_LOADED_MODELS', '1', 'User')
Listo 'Listo. Reiniciando Ollama para que tome los ajustes...'
Get-Process -Name 'ollama*' -ErrorAction SilentlyContinue | Stop-Process -Force
Start-Sleep -Seconds 2
$app = Join-Path $env:LOCALAPPDATA 'Programs\Ollama\ollama app.exe'
if (Test-Path $app) {
    Start-Process $app
} else {
    Start-Process ollama -ArgumentList 'serve' -WindowStyle Hidden
}
$listo = $false
foreach ($i in 1..30) {
    try { Invoke-RestMethod http://localhost:11434/api/version -TimeoutSec 2 | Out-Null; $listo = $true; break } catch { Start-Sleep -Seconds 1 }
}
if (-not $listo) { throw 'Ollama no arranco. Abre "Ollama" desde el menu Inicio y vuelve a ejecutar este script.' }
Listo 'Ollama esta funcionando en http://localhost:11434'

# 4. Descargar el modelo
Paso "Descargando $Modelo (varios GB, puede tardar)"
ollama pull $Modelo
Listo 'Modelo descargado.'

# 5. Probarlo
Paso 'Probando el modelo (la primera respuesta tarda mas: lo carga en memoria)'
$cuerpo = @{
    model    = $Modelo
    stream   = $false
    think    = $false
    messages = @(@{ role = 'user'; content = 'Saluda en una frase corta a una clienta de una tienda de joyas en Bolivia.' })
} | ConvertTo-Json -Depth 5
$inicio = Get-Date
try {
    $r = Invoke-RestMethod http://localhost:11434/api/chat -Method Post -Body ([Text.Encoding]::UTF8.GetBytes($cuerpo)) -ContentType 'application/json; charset=utf-8' -TimeoutSec 300
} catch {
    $cuerpo = $cuerpo -replace '"think":\s*false,?', ''
    $r = Invoke-RestMethod http://localhost:11434/api/chat -Method Post -Body ([Text.Encoding]::UTF8.GetBytes($cuerpo)) -ContentType 'application/json; charset=utf-8' -TimeoutSec 300
}
$segundos = [math]::Round(((Get-Date) - $inicio).TotalSeconds)
Listo "Respondio en $segundos s: $($r.message.content)"

# 6. Instalar cloudflared (el tunel)
Paso 'Instalando cloudflared'
Actualizar-Path
if (Get-Command cloudflared -ErrorAction SilentlyContinue) {
    Listo 'cloudflared ya estaba instalado.'
} else {
    winget install --id Cloudflare.cloudflared -e --accept-source-agreements --accept-package-agreements
    Listo 'cloudflared instalado.'
}

# 7. Que la computadora no se suspenda
Paso 'Suspension'
$respuesta = Read-Host '    Para que el bot pueda usarla, la computadora no debe suspenderse cuando esta enchufada. Desactivar la suspension? (s/n)'
if ($respuesta -match '^[sS]') {
    powercfg /change standby-timeout-ac 0
    powercfg /change hibernate-timeout-ac 0
    Listo 'Enchufada, la computadora ya no se suspende (la pantalla si se puede apagar).'
} else {
    Aviso 'No se cambio. Si se suspende, el modelo local no responde y el chat pasa a Claude o a una persona.'
}

Write-Host "`nListo. Sigue con el paso 2 de docs/MODELO_LOCAL.md: crear el tunel de Cloudflare." -ForegroundColor Cyan
Write-Host "En el panel, en 'Modelo local (nombre en Ollama)', escribe: $Modelo`n" -ForegroundColor Cyan
