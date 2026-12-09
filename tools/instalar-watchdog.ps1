<#
.SYNOPSIS
    Instala la tarea programada del watchdog de campanas en frio.

.DESCRIPTION
    Crea la tarea de Windows que corre tools\watchdog-envio-frio.ps1 cada 5
    minutos, todos los dias. La tarea corre con el usuario actual y sin
    privilegios de administrador: el watchdog solo necesita hablar con el
    daemon de Docker y enviar correo.

    Ojo con una cosa importante: la tarea NO arranca el stack. Solo avisa.
    Levantar los contenedores es decision de una persona: un watchdog que
    "arregla" cosas en produccion a las 3 de la manana es un problema
    esperando.

.EXAMPLE
    .\tools\instalar-watchdog.ps1
#>
[CmdletBinding()]
param(
    [string]$NombreTarea = 'Minerva - Watchdog campana frio',
    [int]$CadaMinutos = 5
)

$ErrorActionPreference = 'Stop'

$raiz = Split-Path -Parent $PSScriptRoot
$script = Join-Path $PSScriptRoot 'watchdog-envio-frio.ps1'

if (-not (Test-Path $script)) {
    throw "No encuentro el watchdog en $script"
}

Write-Host "Instalando la tarea '$NombreTarea'..." -ForegroundColor Cyan

$accion = New-ScheduledTaskAction `
    -Execute 'powershell.exe' `
    -Argument "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$script`""

$disparo = New-ScheduledTaskTrigger `
    -Once `
    -At (Get-Date).AddMinutes(1) `
    -RepetitionInterval (New-TimeSpan -Minutes $CadaMinutos) `
    -RepetitionDuration (New-TimeSpan -Days 3650)

$principal = New-ScheduledTaskPrincipal `
    -UserId $env:USERNAME `
    -LogonType Interactive `
    -RunLevel Limited

$config = New-ScheduledTaskSettingsSet `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 2) `
    -MultipleInstances IgnoreNew

try {
    Register-ScheduledTask `
        -TaskName $NombreTarea `
        -Action $accion `
        -Trigger $disparo `
        -Principal $principal `
        -Settings $config `
        -Description 'Avisa por correo si el motor de las campanas en frio (crm:frio-enviar) no va a salir: Docker caido, contenedor caido o scheduler muerto.' `
        -Force | Out-Null
} catch {
    Write-Host "No se pudo registrar la tarea: $($_.Exception.Message)" -ForegroundColor Red
    Write-Host 'Correr esto como Administrador.' -ForegroundColor Yellow
    exit 1
}

Write-Host ''
Write-Host 'Tarea instalada.' -ForegroundColor Green

$info = Get-ScheduledTask -TaskName $NombreTarea
$info | Select-Object TaskName, State | Format-Table -AutoSize | Out-String | Write-Host

Write-Host 'Para probarla ahora mismo:' -ForegroundColor Cyan
Write-Host "  Start-ScheduledTask -TaskName '$NombreTarea'"
Write-Host ''
Write-Host 'Para desinstalarla:'
Write-Host "  Unregister-ScheduledTask -TaskName '$NombreTarea' -Confirm:`$false"
Write-Host ''
Write-Host 'El log de lo que va viendo esta en:'
Write-Host "  $env:LOCALAPPDATA\minerva\watchdog.log"
