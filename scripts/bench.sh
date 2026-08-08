#!/bin/sh
# Server-side response timing.
#
# Run INSIDE the WordPress container:
#
#   docker compose exec -T wordpress sh scripts/bench.sh [runs]
#
# Measuring from the Windows host also captures PowerShell's cmdlet overhead and
# Docker Desktop's port forwarding, which together add hundreds of milliseconds
# and swamp the figure you actually want. Running here isolates the time Apache
# and PHP genuinely spend.
set -eu

RUNS=${1:-5}

URLS="
/wp-content/plugins/entra-id-sso/assets/directory.css
/wp-login.php
/
"

printf '%-54s %9s\n' 'PATH' 'AVG (ms)'
printf '%-54s %9s\n' '------------------------------------------------------' '---------'

for u in $URLS; do
	total=0
	i=0
	while [ "$i" -lt "$RUNS" ]; do
		t=$( curl -o /dev/null -s -w '%{time_total}' "http://localhost$u" )
		ms=$( awk -v v="$t" 'BEGIN { printf "%d", v * 1000 }' )
		total=$(( total + ms ))
		i=$(( i + 1 ))
	done
	printf '%-54s %9d\n' "$u" "$(( total / RUNS ))"
done
