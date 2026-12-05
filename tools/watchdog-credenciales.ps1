<#
.SYNOPSIS
    Guarda las credenciales SMTP del watchdog (se ejecuta UNA vez, a mano).

.DESCRIPTION
    El watchdog necesita una cuenta SMTP para mandarte el aviso. La clave no
    se escribe en ningun archivo de texto: se guarda con Export-Clixml, que
    la cifra con DPAPI para el usuario de Windows actual y para esta
    maquina. Nadie mas puede leerla, ni aunque el archivo se copie a otro
    lado (en otra maquina no se puede descifrar).

    La cuenta por defecto es la de Mercurio (smtp.gmail.com:587), que es la
    misma desde la que ya llega todo. Se puede usar otra: la de la campana
    (contacto@tecnoinnsoft.com) o cualquier otra.

.EXAMPLE
    .\tools\watchdog-credenciales.ps1

.EXAMPLE
    .\tools\watchdog-credenciales.ps1 -SmtpHost smtp.hostinger.com -Puerto 465 -Desde "Minerva <alertas@tecnoinnsoft.com>" -Para "novie@example.com" -Usuario "alertas@tecnoinnsoft.com"
#>
[CmdletBinding()]
param(
    [string]$SmtpHost = 'smtp.gmail.com',
    [int]$Puerto = 587,
    [string]$Usuario = 'innovacionydesarrollo.tis@gmail.com',
    [string]$Desde = 'innovacionydesarrollo.tis@gmail.com',
    [string]$Para = 'innovacionydesarrollo.tis@gmail.com'
)

$ErrorActionPreference = 'Stop'

$BaseDir = Join-Path $env:LOCALAPPDATA 'minerva'
$Archivo = Join-Path $BaseDir 'watchdog-credenciales.xml'

New-Item -ItemType Directory -Force -Path $BaseDir | Out-Null

Write-Host 'Credenciales del watchdog de campanas en frio.' -ForegroundColor Cyan
Write-Host "  Servidor SMTP : $SmtpHost`:$Puerto"
Write-Host "  Usuario       : $Usuario"
Write-Host "  Desde         : $Desde"
Write-Host "  Para          : $Para"
Write-Host ''

$claveSegura = Read-Host "Clave de $Usuario" -AsSecureString

$credencial = New-Object System.Management.Automation.PSCredential($Usuario, $claveSegura)

@{
    SmtpHost    = $SmtpHost
    SmtpPort    = $Puerto
    Desde       = $Desde
    Para        = $Para
    Credencial  = $credencial
} | Export-Clixml $Archivo

Write-Host ''
Write-Host "Guardado en $Archivo (cifrado con DPAPI para tu usuario de Windows)." -ForegroundColor Green
Write-Host ''
Write-Host 'Probando el envio...' -ForegroundColor Cyan

try {
    Send-MailMessage `
        -SmtpServer $SmtpHost `
        -Port $Puerto `
        -Credential $credencial `
        -UseSsl `
        -From $Desde `
        -To $Para `
        -Subject '[Minerva] Prueba del watchdog de campanas' `
        -Body "Si lees esto, el watchdog puede avisarte. Es la prueba del $(Get-Date -Format 'yyyy-MM-dd HH:mm')." `
        -Encoding UTF8

    Write-Host 'Correo de prueba enviado.' -ForegroundColor Green
} catch {
    Write-Host "FALLO el envio: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}
