#!/bin/sh
# Response status, size and timing for key URLs.
#
# Run INSIDE the WordPress container:
#
#   docker compose exec -T wordpress sh scripts/bench.sh [runs]
#
# Measuring from the Windows host also captures PowerShell's cmdlet overhead and
# Docker Desktop's port forwarding, which together add hundreds of milliseconds
# and swamp the figure you actually want. Running here isolates the time Apache
# and PHP genuinely spend -- and shows the status code the server really
# returned, rather than whatever the host-side client made of it.
set -eu

RUNS=${1:-5}

URLS="
/
/?page_id=14
/staff-directory/
/my-account/
/wp-login.php
/wp-content/plugins/entra-id-sso/assets/directory.css
"

printf '%-52s %6s %9s %9s\n' 'PATH' 'STATUS' 'BYTES' 'AVG (ms)'
printf '%-52s %6s %9s %9s\n' '----------------------------------------------------' '------' '---------' '---------'

for u in $URLS; do
	code=$( curl -s -o /dev/null -w '%{http_code}' "http://localhost$u" )
	size=$( curl -s -o /dev/null -w '%{size_download}' "http://localhost$u" )

	total=0
	i=0
	while [ "$i" -lt "$RUNS" ]; do
		t=$( curl -o /dev/null -s -w '%{time_total}' "http://localhost$u" )
		ms=$( awk -v v="$t" 'BEGIN { printf "%d", v * 1000 }' )
		total=$(( total + ms ))
		i=$(( i + 1 ))
	done

	printf '%-52s %6s %9s %9d\n' "$u" "$code" "$size" "$(( total / RUNS ))"
done
