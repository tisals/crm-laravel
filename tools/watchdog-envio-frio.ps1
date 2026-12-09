<#
.SYNOPSIS
    Avisa por correo si el motor de las campanas en frio no va a salir.

.DESCRIPTION
    El motor de las campanas (crm:frio-enviar) corre DENTRO del contenedor
    minerva-backend, en un loop de "php artisan schedule:run" cada 60 s que
    arranca el entrypoint del contenedor.

    Por eso este watchdog NO puede correr dentro de Docker: si el daemon o
    los contenedores estan caidos, el watchdog estaria caido con ellos y no
    avisaria de nada. Este script corre en Windows, como tarea programada, y
    habla con el DAEMON de Docker (que sobrevive a los contenedores caidos).

    Tres chequeos, en orden de gravedad:

      1. El daemon de Docker responde.
      2. El contenedor minerva-backend esta corriendo.
      3. El motor corrio en los ultimos minutos (esta en el log del
         contenedor: "Running ['artisan' 'crm:frio-enviar']").

    Solo avisa dentro de la ventana de envio (7:00-17:00, hora de Bogota):
    antes de las 7 no importa (el motor arranca solo cuando vuelve Docker) y
    despues de las 17 ya no sale nada ese dia. Ademas tiene un enfriamiento
    (CooldownMinutos): si el problema sigue, no vuelve a escribir cada 5
    minutos.

    Lo que se prviene es real: hoy (2026-12-02) Docker Desktop se cayo y los
    contenedores con el motor adentro estuvieron caidos hasta las 08:41. Los
    50 correos salieron con 40 min de retraso. Un dia con la caida en plena
    ventana, ese dia se pierde.

.EXAMPLE
    .\tools\watchdog-envio-frio.ps1 -Simular

.EXAMPLE
    .\tools\watchdog-envio-frio.ps1 -Forzar
#>
[CmdletBinding()]
param(
    # Avisa aunque este fuera de la ventana de envio (para probar).
    [switch]$Forzar,

    # No manda correo: solo dice que pasaria (para probar).
    [switch]$Simular,

    # Manda un correo DE VERDAD pero marcado como PRUEBA, para saber que el
    # camino del correo funciona. Sin esto, una prueba se confunde con una
    # alerta real (ya paso: parecio que el backend estaba caido).
    [switch]$Prueba,

    # El contenedor que se chequea. Se puede cambiar para probar la
    # deteccion sin tocar el contenedor real (con un nombre que no exista).
    [string]$Contenedor = 'minerva-backend'
)

$ErrorActionPreference = 'Stop'

$Comando             = 'crm:frio-enviar'
$MinutosTolerancia   = 10
$VentanaDesde        = 7
$VentanaHasta        = 17
$CooldownMinutos     = 30
$BaseDir             = Join-Path $env:LOCALAPPDATA 'minerva'
$EstadoArchivo       = Join-Path $BaseDir 'watchdog-estado.json'
$CredencialesArchivo = Join-Path $BaseDir 'watchdog-credenciales.xml'
$LogArchivo          = Join-Path $BaseDir 'watchdog.log'

New-Item -ItemType Directory -Force -Path $BaseDir | Out-Null

function Write-Log([string]$Mensaje) {
    $linea = '{0} {1}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Mensaje
    Add-Content -Path $LogArchivo -Value $linea -Encoding UTF8
    Write-Host $linea
}

function Get-HoraBogota {
    # La maquina esta en -05:00, pero la conversion explicita evita que el
    # reloj de la maquina (o el horario de verano) se lleve el calculo.
    try {
        $zona = [System.TimeZoneInfo]::FindSystemTimeZoneById('SA Pacific Standard Time')
        return [System.TimeZoneInfo]::ConvertTimeFromUtc([DateTime]::UtcNow, $zona)
    } catch {
        return Get-Date
    }
}

function Invoke-Docker {
    param([string[]]$Argumentos)

    <#
      Corre docker y devuelve SOLO su salida de texto.

      Cualquier cosa que docker escriba en stderr (los access log de nginx
      en "docker logs", el "error: no such object" de un contenedor que no
      existe) llega a PowerShell 5.1 como ErrorRecord. Con
      $ErrorActionPreference='Stop' eso ABORTA el script, y el watchdog
      moria justo cuando hay algo raro que avisar. Redirigir con 2>$null no
      alcanza: el ErrorRecord sigue siendo un error terminante.

      Asi que el helper baja la preferencia mientras corre docker, descarta
      stderr, y la vuelve a subir.
    #>
    $preferenciaAnterior = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'

    try {
        $salida = & docker @Argumentos 2>$null

        return @($salida | ForEach-Object { [string]$_ })
    } finally {
        $ErrorActionPreference = $preferenciaAnterior
    }
}

function Get-Problema {
    <#
      Devuelve el texto del problema, o $null si todo esta bien.
    #>

    # 1) el daemon de Docker
    $version = (Invoke-Docker @('version', '--format', '{{.Server.Version}}')) -join ''
    if ([string]::IsNullOrWhiteSpace($version)) {
        return 'Docker Desktop no responde: el daemon esta caido.'
    }

    # 2) el contenedor del backend (el que tiene el motor adentro)
    $corriendo = (Invoke-Docker @('inspect', '-f', '{{.State.Running}}', $Contenedor)) -join ''
    if ($corriendo -ne 'true') {
        return "El contenedor $Contenedor esta caido: el motor de la campana no corre."
    }

    # 3) el motor: cuando corrio por ultima vez?
    #
    # OJO: no se usa "docker logs --since". El log del contenedor tiene 235 MB
    # y --since sobre un log tan grande no devuelve lo que uno espera (se
    # midio: devolvio CERO lineas con el motor corriendo). "--tail" si es
    # confiable. Asi que se leen las ultimas lineas y se mira la MARCA DE
    # TIEMPO de la ultima corrida.
    $log = Invoke-Docker @('logs', '--tail', '400', '--timestamps', $Contenedor)

    $ultima = $null
    foreach ($linea in $log) {
        if ($linea -match '^(?<marca>\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})' -and $linea -like "*$Comando*") {
            $ultima = $Matches['marca']
        }
    }

    if ($null -eq $ultima) {
        return "El contenedor esta arriba pero no aparece ninguna corrida de $Comando en el log: el scheduler esta muerto."
    }

    # La marca de tiempo del log de Docker es UTC.
    $momento = [datetime]::Parse(
        $ultima,
        [cultureinfo]::InvariantCulture,
        [System.Globalization.DateTimeStyles]::AdjustToUniversal -bor
        [System.Globalization.DateTimeStyles]::AssumeUniversal
    )

    $minutos = ((Get-Date).ToUniversalTime() - $momento).TotalMinutes

    if ($minutos -gt $MinutosTolerancia) {
        return "El contenedor esta arriba pero el motor ($Comando) no corre hace $([math]::Round($minutos)) min (tolerancia: $MinutosTolerancia min): el scheduler esta muerto."
    }

    return $null
}

function Get-Estado {
    if (-not (Test-Path $EstadoArchivo)) {
        return @{ ultimoAviso = $null; ultimoProblema = $null }
    }

    try {
        return Get-Content $EstadoArchivo -Raw -Encoding UTF8 | ConvertFrom-Json
    } catch {
        return @{ ultimoAviso = $null; ultimoProblema = $null }
    }
}

function Save-Estado($Problema) {
    @{ ultimoAviso = (Get-Date).ToString('o'); ultimoProblema = $Problema } |
        ConvertTo-Json | Set-Content -Path $EstadoArchivo -Encoding UTF8
}

function Send-Alerta([string]$Problema) {
    $cred = Import-Clixml $CredencialesArchivo

    $prueba = $Prueba.IsPresent
    $marca = if ($prueba) { '[PRUEBA - NO ES UNA ALERTA REAL] ' } else { '' }

    $cuerpo = @"
$marca
El watchdog de las campanas en frio detecto un problema.

  Problema : $Problema
  Detectado: $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') (hora de Bogota)
  Contenedor: $Contenedor
  Motor     : $Comando

Que hacer:

  1) Levantar Docker Desktop y esperar ~45 s.
  2) Si el contenedor sigue caido:
       docker start mercurio-mariadb-dev
       Start-Sleep -Seconds 25
       docker start minerva-backend
  3) Mirar que el motor corra:
       docker logs minerva-backend | Select-String '$Comando'

La ventana de envio es de 8:00 a 16:00 (hora de Bogota).
"@

    if ($Simular) {
        Write-Host "--- SIMULACION: no se mando el correo ---" -ForegroundColor Yellow
        Write-Host $cuerpo
        return
    }

    Send-MailMessage `
        -SmtpServer $cred.SmtpHost `
        -Port $cred.SmtpPort `
        -Credential $cred.Credencial `
        -UseSsl `
        -From $cred.Desde `
        -To $cred.Para `
        -Subject "$marca[Minerva] La campana en frio NO va a salir: $Problema" `
        -Body $cuerpo `
        -Encoding UTF8
}

try {
    $problema = Get-Problema

    if ($null -eq $problema) {
        Write-Log 'OK: el motor esta corriendo.'
        exit 0
    }

    $ahora = Get-HoraBogota
    $enVentana = ($ahora.Hour -ge $VentanaDesde -and $ahora.Hour -lt $VentanaHasta)

    if (-not ($Forzar -or $enVentana)) {
        Write-Log "FUERA DE VENTANA ($($ahora.ToString('HH:mm'))) - problema detectado pero no se avisa: $problema"
        exit 0
    }

    $estado = Get-Estado

    if ($estado.ultimoProblema -eq $problema) {
        $ultimo = $null
        if ($estado.ultimoAviso) {
            $ultimo = [datetime]::Parse($estado.ultimoAviso)
        }

        if ($ultimo -and ((Get-Date) - $ultimo).TotalMinutes -lt $CooldownMinutos) {
            Write-Log "Sin novedad: el mismo problema hace menos de $CooldownMinutos min. $problema"
            exit 0
        }
    }

    Write-Log "PROBLEMA: $problema"

    if (-not (Test-Path $CredencialesArchivo)) {
        Write-Log "No hay credenciales SMTP en $CredencialesArchivo. Corre una vez: tools\watchdog-credenciales.ps1"
        exit 2
    }

    Send-Alerta $problema
    Save-Estado $problema

    Write-Log 'Alerta enviada por correo.' -ForegroundColor Red
    exit 1
} catch {
    Write-Log "ERROR del watchdog: $($_.Exception.Message)"
    exit 3
}
