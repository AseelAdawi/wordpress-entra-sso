<#
.SYNOPSIS
    Brings up the WordPress + MariaDB stack, installs WordPress, activates the
    Entra ID SSO plugin and creates the demo pages.

.DESCRIPTION
    Idempotent. Re-run it after editing .env and it will reconfigure in place
    without destroying content. Use scripts/reset.ps1 for a clean slate.

.EXAMPLE
    .\scripts\setup.ps1
#>

[CmdletBinding()]
param(
    [switch] $SkipPull
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

function Write-Step  { param($m) Write-Host "`n==> $m" -ForegroundColor Cyan }
function Write-Ok    { param($m) Write-Host "    $m" -ForegroundColor Green }
function Write-Warn2 { param($m) Write-Host "    $m" -ForegroundColor Yellow }

# --------------------------------------------------------------------------
# Prerequisites
# --------------------------------------------------------------------------

Write-Step "Checking prerequisites"

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    throw "Docker was not found. Install Docker Desktop from https://www.docker.com/products/docker-desktop/ and start it, then re-run this script."
}

docker info *> $null
if (-not $?) {
    throw "Docker is installed but not running. Start Docker Desktop, wait for the whale icon to settle, then re-run this script."
}
Write-Ok "Docker is running."

# `docker compose` (v2) is standard now; fall back to the legacy binary.
$composeArgs = @('compose')
docker compose version *> $null
if (-not $?) {
    if (Get-Command docker-compose -ErrorAction SilentlyContinue) {
        $composeArgs = $null
    } else {
        throw "Neither 'docker compose' nor 'docker-compose' is available."
    }
}

# Note the parameter is NOT called $Args -- that shadows PowerShell's automatic
# $args variable and makes the splat behave unpredictably.
function Invoke-Compose {
    param([Parameter(ValueFromRemainingArguments = $true)] [string[]] $CliArgs)
    if ($null -eq $composeArgs) {
        & docker-compose @CliArgs
    } else {
        & docker @composeArgs @CliArgs
    }
    if ($LASTEXITCODE -ne 0) {
        throw "docker compose $($CliArgs -join ' ') failed with exit code $LASTEXITCODE."
    }
}

# --------------------------------------------------------------------------
# Environment
# --------------------------------------------------------------------------

Write-Step "Checking .env"

if (-not (Test-Path "$root\.env")) {
    Copy-Item "$root\.env.example" "$root\.env"
    Write-Warn2 "Created .env from .env.example."
    Write-Warn2 "Fill in ENTRA_SSO_TENANT_ID / CLIENT_ID / CLIENT_SECRET before the SSO button will work."
}

$env:COMPOSE_PROJECT_NAME = 'entra-sso-demo'

# Read .env so this script can use the same values the containers get.
$settings = @{}
Get-Content "$root\.env" | ForEach-Object {
    $line = $_.Trim()
    if ($line -and -not $line.StartsWith('#') -and $line.Contains('=')) {
        $pair = $line.Split('=', 2)
        $settings[$pair[0].Trim()] = $pair[1].Trim()
    }
}

function Get-Setting {
    param($Key, $Default)
    if ($settings.ContainsKey($Key) -and $settings[$Key]) { return $settings[$Key] }
    return $Default
}

$siteUrl   = Get-Setting 'SITE_URL'          'http://localhost:8080'
$adminUser = Get-Setting 'WP_ADMIN_USER'     'admin'
$adminPass = Get-Setting 'WP_ADMIN_PASSWORD' 'change-me-locally'
$adminMail = Get-Setting 'WP_ADMIN_EMAIL'    'admin@example.test'
$siteTitle = Get-Setting 'WP_SITE_TITLE'     'Entra SSO Demo'

Write-Ok "Site URL: $siteUrl"

# --------------------------------------------------------------------------
# Containers
# --------------------------------------------------------------------------

if (-not $SkipPull) {
    Write-Step "Pulling images (first run downloads ~700 MB)"
    Invoke-Compose pull --quiet
}

Write-Step "Starting containers"
Invoke-Compose up -d
Write-Ok "db and wordpress are up."

Write-Step "Waiting for WordPress to answer on $siteUrl"
$ready = $false
for ($i = 1; $i -le 60; $i++) {
    try {
        $response = Invoke-WebRequest -Uri $siteUrl -UseBasicParsing -TimeoutSec 5 -MaximumRedirection 0 -ErrorAction Stop
        if ($response.StatusCode -ge 200) { $ready = $true; break }
    } catch {
        # A redirect or a WordPress "needs installing" response both mean the
        # PHP stack is alive, which is all we are waiting for here.
        $status = $null
        if ($_.Exception.Response) { $status = [int]$_.Exception.Response.StatusCode }
        if ($status -and $status -lt 500) { $ready = $true; break }
    }
    Start-Sleep -Seconds 2
}

if (-not $ready) {
    throw "WordPress did not respond at $siteUrl after 2 minutes. Check 'docker compose logs wordpress'."
}
Write-Ok "WordPress is responding."

# --------------------------------------------------------------------------
# WordPress install
# --------------------------------------------------------------------------

# Deliberately returns nothing. Returning $LASTEXITCODE would put the exit code
# on the pipeline *behind* the command's own stdout, so "$code = Invoke-WpCli ..."
# would capture an array of output lines and every "-ne 0" test would misfire.
# Callers check $LASTEXITCODE directly instead.
function Invoke-WpCli {
    param([Parameter(ValueFromRemainingArguments = $true)] [string[]] $CliArgs)
    if ($null -eq $composeArgs) {
        & docker-compose run --rm wpcli @CliArgs
    } else {
        & docker @composeArgs run --rm wpcli @CliArgs
    }
}

Write-Step "Installing WordPress"

Invoke-WpCli wp core is-installed *> $null
if ($LASTEXITCODE -eq 0) {
    Write-Ok "WordPress is already installed; leaving the existing content alone."
} else {
    Invoke-WpCli wp core install `
        "--url=$siteUrl" `
        "--title=$siteTitle" `
        "--admin_user=$adminUser" `
        "--admin_password=$adminPass" `
        "--admin_email=$adminMail" `
        --skip-email
    if ($LASTEXITCODE -ne 0) { throw "wp core install failed." }
    Write-Ok "WordPress installed. Local admin: $adminUser"
}

Write-Step "Activating the SSO plugin"
Invoke-WpCli wp plugin activate entra-id-sso
if ($LASTEXITCODE -ne 0) { throw "Could not activate the entra-id-sso plugin." }
Write-Ok "Plugin active."

Write-Step "Applying site configuration"
Invoke-WpCli wp eval-file scripts/configure.php
if ($LASTEXITCODE -ne 0) { throw "scripts/configure.php failed." }

# --------------------------------------------------------------------------
# Done
# --------------------------------------------------------------------------

Write-Host ""
Write-Host "=============================================================" -ForegroundColor Green
Write-Host " Site         $siteUrl"                                        -ForegroundColor Green
Write-Host " Dashboard    $siteUrl/wp-admin/"                              -ForegroundColor Green
Write-Host " SSO settings $siteUrl/wp-admin/options-general.php?page=entra-id-sso" -ForegroundColor Green
Write-Host " Local admin  $adminUser / $adminPass"                         -ForegroundColor Green
Write-Host "=============================================================" -ForegroundColor Green
Write-Host ""

if (-not (Get-Setting 'ENTRA_SSO_CLIENT_SECRET' '')) {
    Write-Warn2 "ENTRA_SSO_CLIENT_SECRET is still empty in .env."
    Write-Warn2 "Follow docs/01-entra-app-registration.md, fill in .env, then run:"
    Write-Warn2 "    docker compose up -d --force-recreate wordpress"
}
