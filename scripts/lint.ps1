<#
.SYNOPSIS
    Runs `php -l` over every plugin file using the PHP inside the WordPress
    container, so no local PHP install is needed.
#>

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

$env:COMPOSE_PROJECT_NAME = 'entra-sso-demo'

$script = @'
status=0
for file in $(find wp-content/plugins/entra-id-sso scripts -name '*.php'); do
    if ! php -l "$file" > /dev/null 2>&1; then
        echo "SYNTAX ERROR: $file"
        php -l "$file"
        status=1
    fi
done
if [ $status -eq 0 ]; then echo "All PHP files parse cleanly."; fi
exit $status
'@

docker compose run --rm --entrypoint sh wpcli -c $script
exit $LASTEXITCODE
