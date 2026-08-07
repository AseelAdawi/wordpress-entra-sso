<#
.SYNOPSIS
    Tears the stack down and deletes the database volume, so the next
    scripts/setup.ps1 starts from a clean WordPress install.

.DESCRIPTION
    Files in the working tree (core, theme, plugin) are untouched -- only the
    database and the generated wp-config.php go away. Useful for re-recording
    the demo with a first-time provisioning run.
#>

[CmdletBinding()]
param(
    [switch] $Force
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

if (-not $Force) {
    Write-Host "This deletes the WordPress database, including every user and page." -ForegroundColor Yellow
    Write-Host "Files on disk are not touched." -ForegroundColor Yellow
    $answer = Read-Host "Type 'yes' to continue"
    if ($answer -ne 'yes') {
        Write-Host "Cancelled."
        return
    }
}

$env:COMPOSE_PROJECT_NAME = 'entra-sso-demo'

docker compose down -v
if ($LASTEXITCODE -ne 0) { throw "docker compose down failed." }

if (Test-Path "$root\wp-config.php") {
    Remove-Item "$root\wp-config.php" -Force
    Write-Host "Removed generated wp-config.php." -ForegroundColor Green
}

Write-Host "Clean. Run .\scripts\setup.ps1 to rebuild." -ForegroundColor Green
