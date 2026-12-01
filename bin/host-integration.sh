#!/usr/bin/env bash
# The host trial: this package installed by Composer into a School OS host (a disposable checkout of the commit in
# .github/host-commit, its dependencies installed, its database reachable), its WiFi job and the host's WiFi screens'
# reader against the sample controller (host-trial/mock-server.php) over TLS with the binding's pin and secret.
#   MOCK_ADDRESS=10.200.0.1:8443 MOCK_SHARED=<the controller's directory> bin/host-integration.sh <host directory>
# DIGISZTER_CONFIG and DIGISZTER_SECRETS_DIR name the host's settings (the secrets directory is written: the API key).
# Exit code 0: every step passed. It changes the host's Composer files and database.
set -uo pipefail
adapter="$(cd "$(dirname "$0")/.." && pwd)"
host="$(cd "${1:?usage: bin/host-integration.sh <host directory>}" && pwd)"
: "${MOCK_ADDRESS:?}" "${MOCK_SHARED:?}" "${DIGISZTER_CONFIG:?}" "${DIGISZTER_SECRETS_DIR:?}"
export MOCK_ADDRESS MOCK_SHARED
cd "$host"
status=0
fail() { echo "  FAIL: $*"; status=1; }
step() { printf '\n==== %s ====\n' "$*"; }
check() { php "$adapter/host-trial/check.php" "$@"; }
base="$DIGISZTER_CONFIG"
version="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["version"];' "$adapter/composer.json")"
printf 'sample-unifi-api-key\n' > "$DIGISZTER_SECRETS_DIR/unifi_api_key"
chmod 0600 "$DIGISZTER_SECRETS_DIR/unifi_api_key"

step "1. the adapter $version installed from its checkout"
composer config repositories.adapter-unifi "{\"type\": \"path\", \"url\": \"$adapter\", \"options\": {\"symlink\": false}}"
composer require "digiszter/adapter-unifi:$version" --no-interaction --no-progress --quiet || { fail 'composer require'; exit 1; }
php bin/modules.php check > /tmp/modules-check.txt 2>&1 || { cat /tmp/modules-check.txt; fail 'modules.php check'; }
grep -E "^unifi_network: digiszter/adapter-unifi $version" /tmp/modules-check.txt || { cat /tmp/modules-check.txt; fail 'the check does not list the module'; }

pin="$(cat "$MOCK_SHARED/pin")"
overlay() {   # $1: the binding's pin, $2: writable
    cat > /tmp/adapter-unifi-overlay.yaml <<YAML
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
    export DIGISZTER_CONFIG="$base:/tmp/adapter-unifi-overlay.yaml"
}
overlay "$pin" "['*']"
php bin/config.php validate > /tmp/config-validate.txt 2>&1 || { cat /tmp/config-validate.txt; fail 'the settings with the binding are refused'; }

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
php bin/utemezo.php --futtat wifi-vezerles > /tmp/pin.txt 2>&1; code=$?
echo "  exit $code"
[ "$code" = 1 ] || fail 'the job did not fail'
[ ! -s "$MOCK_SHARED/calls.log" ] || { cat "$MOCK_SHARED/calls.log"; fail 'the controller got a request'; }
[ -s "$MOCK_SHARED/handshakes.log" ] || fail 'no handshake reached the controller (the refusal is not the pin)'
check lastError || fail 'no permanent error recorded'

step '9. clean up'
php "$adapter/host-trial/seed.php" clean || fail 'clean up'
[ "$status" = 0 ] && echo 'host trial: every step passed' || echo 'host trial: FAILED'
exit $status
