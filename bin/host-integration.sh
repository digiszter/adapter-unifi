#!/usr/bin/env bash
# The adapter's host tests, run by bin/host-trial.sh in a School OS host with this package installed and switched on:
# the host's WiFi job and its WiFi screens' reader against the sample controller (host-trial/mock-server.php) over TLS
# with the binding's pin and secret.
#   MOCK_ADDRESS=10.200.0.1:8443 MOCK_SHARED=<the controller's directory> \
#       bin/host-trial.sh <host directory> -- "$PWD/bin/host-integration.sh" .
# DIGISZTER_CONFIG and DIGISZTER_SECRETS_DIR name the host's settings (the secrets directory is written: the API key).
# Exit code 0: every step passed. It changes the host's database.
set -uo pipefail
adapter="$(cd "$(dirname "$0")/.." && pwd)"
host="$(cd "${1:?usage: bin/host-integration.sh <host directory>}" && pwd)"
: "${MOCK_ADDRESS:?}" "${MOCK_SHARED:?}" "${DIGISZTER_CONFIG:?}" "${DIGISZTER_SECRETS_DIR:?}"
export MOCK_ADDRESS MOCK_SHARED
cd "$host"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
status=0
fail() { echo "  FAIL: $*"; status=1; }
step() { printf '\n==== %s ====\n' "$*"; }
check() { php "$adapter/host-trial/check.php" "$@"; }
base="$DIGISZTER_CONFIG"
printf 'sample-unifi-api-key\n' > "$DIGISZTER_SECRETS_DIR/unifi_api_key"
chmod 0600 "$DIGISZTER_SECRETS_DIR/unifi_api_key"

step '1. the binding'
pin="$(cat "$MOCK_SHARED/pin")"
overlay() {   # $1: the binding's pin, $2: writable
    cat > "$work/overlay.yaml" <<YAML
modules:
  unifi_network: {enabled: true, controller_url: 'https://${MOCK_ADDRESS}', guest_ssid: Sample-guest, writable: $2}
adapters:
  core:
    wifi:
      default:
        enabled: true
        transport: in_process
        provider: unifi_network.wifi
        credentials: [{secret: unifi_api_key}]
        endpoints: [{url: 'https://${MOCK_ADDRESS}/proxy/network/', lan: true, tls_pin: '$1'}]
        timeout: 10
YAML
    export DIGISZTER_CONFIG="$base:$work/overlay.yaml"
}
overlay "$pin" "['*']"
php bin/config.php validate > "$work/validate.txt" 2>&1 || { cat "$work/validate.txt"; fail 'the settings with the binding are refused'; }

step '2. sample rooms and requests'
php "$adapter/host-trial/seed.php" || fail 'seed'

step '3. the WiFi job: report, desired state, apply, read back'
: > "$MOCK_SHARED/calls.log"
php bin/utemezo.php --futtat wifi-vezerles; echo "  exit $?"
check applied || fail 'after the first round'

step "4. the WiFi screens' reader: the report, the guest network, the passwords"
check screens || fail 'the screens'

step '5. the job again: everything acknowledged, nothing written'
: > "$MOCK_SHARED/calls.log"
php bin/utemezo.php --futtat wifi-vezerles; echo "  exit $?"
check quiet || fail 'the second round wrote'

step '6. a change by hand on the controller is restored'
check byhand || fail 'by hand'
php bin/utemezo.php --futtat wifi-vezerles; echo "  exit $?"
check restored || fail 'not restored'

step '7. read only: nothing written, the room networks under an override'
overlay "$pin" "[]"
check byhand || fail 'by hand'
php bin/utemezo.php --futtat wifi-vezerles; echo "  exit $?"
check readonly || fail 'read only wrote'

step '8. another certificate pin: refused before any request'
: > "$MOCK_SHARED/handshakes.log"
overlay 'sha256//AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' "['*']"
: > "$MOCK_SHARED/calls.log"
php bin/utemezo.php --futtat wifi-vezerles > "$work/pin.txt" 2>&1; code=$?
echo "  exit $code"
[ "$code" = 1 ] || fail 'the job did not fail'
[ ! -s "$MOCK_SHARED/calls.log" ] || { cat "$MOCK_SHARED/calls.log"; fail 'the controller got a request'; }
[ -s "$MOCK_SHARED/handshakes.log" ] || fail 'no handshake reached the controller (the refusal is not the pin)'
check lastError || fail 'no permanent error recorded'

step '9. clean up'
php "$adapter/host-trial/seed.php" clean || fail 'clean up'
[ "$status" = 0 ] && echo 'host trial: every step passed' || echo 'host trial: FAILED'
exit $status
