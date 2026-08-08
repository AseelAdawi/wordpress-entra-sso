<#
.SYNOPSIS
    Controls the mock Graph API during a demo or recording.

.DESCRIPTION
    Switches the stand-in API between healthy and various failure modes so the
    sync's error handling can be shown on cue. You cannot take Microsoft Graph
    offline to prove your retry logic works.

    Requires the demo profile to be running:
        docker compose --profile demo up -d

.PARAMETER Mode
    ok        Normal responses.
    down      503 on both the token and users endpoints -- a full outage.
    throttle  429 with Retry-After for the next few requests, then recovers.
              Shows exponential backoff working rather than just failing.
    empty     200 with zero users. Exercises the guard that treats an empty
              directory as a failure rather than deleting everyone.
    slow      Adds latency.
    status    Prints the current state without changing it.

.PARAMETER Users
    How many people the directory should contain. Default 57.

.PARAMETER Budget
    throttle mode only: how many requests to reject before recovering.

.EXAMPLE
    .\scripts\demo-api.ps1 ok
    .\scripts\demo-api.ps1 ok -Users 120
    .\scripts\demo-api.ps1 down
    .\scripts\demo-api.ps1 throttle -Budget 2
    .\scripts\demo-api.ps1 status
#>

[CmdletBinding()]
param(
    [Parameter(Position = 0)]
    [ValidateSet('ok', 'down', 'throttle', 'empty', 'slow', 'status')]
    [string] $Mode = 'status',

    [int] $Users = 0,
    [int] $Budget = 0,
    [int] $LatencyMs = 0
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

# Port comes from .env if set.
$port = 8081
if (Test-Path "$root\.env") {
    $line = Get-Content "$root\.env" | Select-String '^MOCK_API_PORT='
    if ($line) { $port = [int]($line.Line.Split('=', 2)[1].Trim()) }
}

$base = "http://localhost:$port"

function Test-MockUp {
    try {
        Invoke-RestMethod "$base/_health" -TimeoutSec 3 | Out-Null
        return $true
    } catch {
        return $false
    }
}

if (-not (Test-MockUp)) {
    Write-Host "The mock Graph API is not responding on $base" -ForegroundColor Red
    Write-Host ""
    Write-Host "Start it with:" -ForegroundColor Yellow
    Write-Host "    docker compose --profile demo up -d" -ForegroundColor Yellow
    exit 1
}

if ($Mode -eq 'status') {
    $state = Invoke-RestMethod "$base/_state" -TimeoutSec 5
    Write-Host ""
    Write-Host "Mock Graph API  $base" -ForegroundColor Cyan
    Write-Host "  mode        : $($state.mode)"
    Write-Host "  users       : $($state.user_count)"
    Write-Host "  throttle    : $($state.throttle_budget) request(s) left to reject"
    Write-Host "  latency     : $($state.latency_ms) ms"
    Write-Host ""
    return
}

$url = "$base/_control?mode=$Mode"
if ($Users -gt 0)     { $url += "&users=$Users" }
if ($Budget -gt 0)    { $url += "&budget=$Budget" }
if ($LatencyMs -gt 0) { $url += "&ms=$LatencyMs" }

$result = Invoke-RestMethod $url -TimeoutSec 5

$colour = if ($Mode -eq 'ok') { 'Green' } else { 'Yellow' }

Write-Host ""
Write-Host "Mock Graph API is now: $($result.state.mode)" -ForegroundColor $colour

switch ($Mode) {
    'ok'       { Write-Host "  Serving $($result.state.user_count) users normally." }
    'down'     { Write-Host "  Returning 503 on both token and users endpoints." }
    'throttle' { Write-Host "  Returning 429 with Retry-After for the next $($result.state.throttle_budget) request(s), then recovering." }
    'empty'    { Write-Host "  Returning 200 with zero users." }
    'slow'     { Write-Host "  Adding $($result.state.latency_ms) ms of latency." }
}

Write-Host ""
