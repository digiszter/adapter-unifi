#!/usr/bin/env bash
# This package's host trial on the School OS release that dev/host.lock pins: its public development image, started by
# bin/dev, the same locally and in CI (.github/workflows/host-trial.yml). No School OS source, login or secret.
#
#   1. the image's module API against the one composer.json requires (the image's own check): another one is no
#      compatible host (exit 3), not a failed trial;
#   2. the developer host with this working copy attached (bin/dev up: installed as a Composer path package and switched
#      on), its scheduler off so that only the trial runs the WiFi job; the host's module check lists the module;
#   3. in the host: the sample controller (host-trial/mock-server.php) on the host's own private address, and the
#      adapter's host tests against it (bin/host-integration.sh).
#
#   bin/host-trial.sh
#
# DEV_HOST_IMAGE tries another image than the pin (bin/dev; pulled when missing). The trial changes the developer host's
# database (bin/dev reset starts afresh); the next plain bin/dev up switches the scheduler on again.
# Needs Docker with Compose v2 and Python 3. Exit code: 0 passed, 1 failed, 2 usage, 3 no compatible host.
set -uo pipefail
[ $# = 0 ] || { sed -n '12p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2; }
root="$(cd "$(dirname "$0")/.." && pwd -P)"
module="$(python3 -c 'import json, sys; print(json.load(open(sys.argv[1]))["extra"]["school-os-module"]["name"])' "$root/composer.json")" \
    || { echo 'composer.json: no extra.school-os-module.name' >&2; exit 2; }
step() { printf '\n==== %s ====\n' "$*"; }

step '1. The module API'
image="${DEV_HOST_IMAGE:-$(grep -svE '^[[:space:]]*(#|$)' "$root/dev/host.lock" | head -1 | tr -d '[:space:]')}"
[ -n "$image" ] || { echo 'NO COMPATIBLE HOST: no School OS release is pinned (dev/host.lock: bin/host-pins.sh follow writes it)'; exit 3; }
docker image inspect "$image" > /dev/null 2>&1 || docker pull -q "$image" > /dev/null \
    || { echo "NO COMPATIBLE HOST: the development image cannot be pulled ($image)"; exit 3; }
rc=0
docker run --rm -v "$root:/workspace:ro" --entrypoint php "$image" /usr/share/dev-host/check.php || rc=$?
if [ "$rc" = 1 ]; then
    echo "NO COMPATIBLE HOST: $image has another module API than composer.json requires (bin/host-pins.sh pins a release that has it)"
    exit 3
fi
[ "$rc" = 0 ] || { echo "FAILED: the image's compatibility check did not run (exit $rc)"; exit 1; }

step '2. The developer host, this working copy attached'
DEV_HOST_SCHEDULER=0 "$root/bin/dev" up || { echo 'FAILED: bin/dev up'; exit 1; }
checked="$("$root/bin/dev" check)" || { printf '%s\n' "$checked"; echo 'FAILED: bin/dev check'; exit 1; }
printf '%s\n' "$checked"
grep -q "^$module: " <<< "$checked" || { echo "FAILED: the host's check does not list $module"; exit 1; }

step '3. The sample controller and the host tests, in the host'
# shellcheck disable=SC2016 # expanded in the host
"$root/bin/dev" shell bash -c '
    shared="$(mktemp -d)"
    address="$(hostname -i | tr " " "\n" | grep -m1 -E "^[0-9.]+$" | grep -v "^127\.")"
    [ -n "$address" ] || { echo "FAILED: the host has no private address for the sample controller"; exit 1; }
    php /workspace/host-trial/mock-server.php /workspace "$shared" "$address" 8443 > "$shared/mock.log" 2>&1 &
    mock=$!
    trap "kill $mock 2> /dev/null; rm -rf \"$shared\"" EXIT
    for _ in $(seq 50); do [ -e "$shared/ready" ] && break; sleep 0.2; done
    [ -e "$shared/ready" ] || { cat "$shared/mock.log"; echo "FAILED: the sample controller did not start"; exit 1; }
    MOCK_ADDRESS="$address:8443" MOCK_SHARED="$shared" bash /workspace/bin/host-integration.sh /var/www/html'
rc=$?
if [ "$rc" = 0 ]; then
    printf '\nPASSED: the host trial on %s\n' "$image"
else
    printf '\nFAILED: the host trial on %s\n' "$image"
fi
exit "$rc"
