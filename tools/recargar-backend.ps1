<#
.SYNOPSIS
    Recarga el backend (Laravel) para que los cambios de codigo se vean.

.DESCRIPTION
    El backend corre en Docker con OPcache en modo "calido"
    (opcache.validate_timestamps=0), que es lo que hace que las peticiones
    no paguen el stat() de ~850 archivos a travers del bind mount de
    Windows (900 ms por request en vez de 20 s).

    El costo de esa decision es que el PHP-FPM que esta corriendo NO vuelve
    a leer los archivos que cambiaron: el codigo nuevo sigue sin verse, sin
    error en ninguna parte. Por eso este script reinicia el contenedor y
    espera a que la API responda.

    El reinicio del contenedor tarda ~30 s (el entrypoint levanta Laravel
    un par de veces para el key:generate y el package:discover). No hace
    falta reconstruir la imagen.

.EXAMPLE
    .\tools\recargar-backend.ps1
#>
[CmdletBinding()]
param(
    [int]$TimeoutSegundos = 120
)

$ErrorActionPreference = 'Stop'

$contenedor = 'minerva-backend'

Write-Host "Reiniciando $contenedor..." -ForegroundColor Cyan

docker restart $contenedor | Out-Null

$inicio = Get-Date

while (((Get-Date) - $inicio).TotalSeconds -lt $TimeoutSegundos) {
    Start-Sleep -Seconds 3

    $salud = docker exec $contenedor sh -lc "wget -qO- --timeout=5 http://127.0.0.1/api/v1/health 2>/dev/null" 2>$null

    if ($salud -match 'ok') {
        $segundos = [math]::Round(((Get-Date) - $inicio).TotalSeconds, 1)
        Write-Host "Listo en $segundos s. El codigo nuevo ya esta en pie." -ForegroundColor Green
        return
    }
}

Write-Host "La API no respondio en $TimeoutSegundos s. Revisa: docker logs $contenedor" -ForegroundColor Red
exit 1
