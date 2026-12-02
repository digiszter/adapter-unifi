#!/usr/bin/env bash
# This package's host trial in a School OS host (bin/fetch-host.sh get): installed by Composer from this checkout,
# switched on, its host tests run in the host, then removed. The steps of the host's own module package trial:
#
#   0. the host's dependencies from its lock (composer install);
#   1. without the package: the host's startup check (`php bin/modules.php check`) passes;
#   2. installed from this checkout (a path repository, the version of composer.json or of CHANGELOG.md's first
#      heading): only this package changes in the lock, the check lists the module, its static files are published,
#      vendor/ holds a copy; switched on by its settings block, COMMAND runs in the host (its host tests);
#   3. removed: its published files go, the check passes, a block still switching it on stops the startup with the
#      reason, a block switching it off does not.
#
#   bin/host-trial.sh HOST [-- COMMAND...]
#       HOST: the host's tree; it is CHANGED (composer files, vendor/, public/assets/modules/): only a disposable one.
#       COMMAND: run in HOST with the package switched on, e.g. `php vendor/bin/phpunit --filter …` or this package's
#       own runner of its host tests; HOST_TRIAL_HOST and HOST_TRIAL_PACKAGE name the two directories.
#
# Environment: the host's settings as for its own tests (DIGISZTER_ETC, DIGISZTER_CONFIG, DIGISZTER_SECRETS_DIR) and
# its test database. Needs PHP and Composer. Exit code: 0 passed, 1 a failure, 2 usage.
set -uo pipefail
usage() { sed -n '14p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2; }

[ $# -ge 1 ] || usage
host="$(cd "$1" && pwd -P)" || usage
shift
command=()
if [ $# -gt 0 ]; then
    [ "$1" = -- ] || usage
    shift
    command=("$@")
fi
package_dir="$(cd "$(dirname "$0")/.." && pwd -P)"
: "${DIGISZTER_ETC:?DIGISZTER_ETC: the host settings directory}"

read -r package module version < <(php -r '
    $c = json_decode((string) file_get_contents($argv[1]."/composer.json"), true);
    $version = $c["version"] ?? "";
    if ($version === "" && is_file($argv[1]."/CHANGELOG.md")
        && preg_match("/^## (\d+\.\d+\.\d+)\b/m", (string) file_get_contents($argv[1]."/CHANGELOG.md"), $m) === 1) {
        $version = $m[1];
    }
    echo ($c["name"] ?? "")." ".($c["extra"]["school-os-module"]["name"] ?? "")." ".$version, "\n";' "$package_dir")
[ -n "${package:-}" ] && [ -n "${module:-}" ] && [ -n "${version:-}" ] \
    || { echo 'composer.json: a name, extra.school-os-module.name and a version (or a dated CHANGELOG.md heading) are needed' >&2; exit 2; }

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
status=0
fail() { echo "  FAILED: $*"; status=1; }
step() { printf '\n==== %s ====\n' "$*"; }
# the host's settings with the module's block (or without it): an overlay read after them, nothing else changes
base="${DIGISZTER_CONFIG:-$DIGISZTER_ETC/config.yaml}"
settings() {
    if [ "$1" = none ]; then
        export DIGISZTER_CONFIG="$base"
    else
        printf 'modules:\n  %s: {enabled: %s}\n' "$module" "$1" > "$work/module.yaml"
        export DIGISZTER_CONFIG="$base:$work/module.yaml"
    fi
}
cd "$host" || exit 1

step "0. The host's dependencies ($(php -r 'echo json_decode((string) file_get_contents("composer.json"), true)["name"] ?? "the host";'))"
composer install --no-interaction --no-progress || { fail 'composer install'; exit 1; }

step '1. Without the package'
settings none
php bin/modules.php check || fail 'the check without the package'

step "2. Installed: $package $version from $package_dir"
cp composer.lock "$work/composer.lock.base"
composer config repositories.host-trial-package \
    "{\"type\": \"path\", \"url\": \"$package_dir\", \"options\": {\"symlink\": false, \"versions\": {\"$package\": \"$version\"}}}"
composer require "$package:$version" --no-interaction --no-progress || { fail 'composer require'; exit 1; }
changed="$(php -r '
    $old = json_decode((string) file_get_contents($argv[1]), true); $new = json_decode((string) file_get_contents("composer.lock"), true);
    $v = static fn (array $l): array => array_column([...$l["packages"], ...$l["packages-dev"]], "version", "name");
    echo implode(" ", array_keys(array_diff_assoc($v($new), $v($old))));' "$work/composer.lock.base")"
[ "$changed" = "$package" ] || fail "the lock changed beyond the package: $changed"
php bin/modules.php check | tee "$work/check.txt" || fail 'the check with the package'
grep -q "^$module: $package $version" "$work/check.txt" || fail "the check does not list $module"
if [ -d "$package_dir/public" ] && [ -n "$(ls -A "$package_dir/public")" ]; then
    [ -d "public/assets/modules/$module" ] || fail "its static files are not published (public/assets/modules/$module)"
fi
[ ! -L "vendor/$package" ] || fail 'vendor/ holds a link, not a copy'

settings true
if [ ${#command[@]} -gt 0 ]; then
    echo "  switched on: ${command[*]}"
    HOST_TRIAL_HOST="$host" HOST_TRIAL_PACKAGE="$package_dir" "${command[@]}" || fail "the host tests (${command[*]})"
else
    php -r 'require "bootstrap.php";' || fail 'the host does not start with the package switched on'
fi

step '3. Removed'
composer remove "$package" --no-interaction --no-progress || fail 'composer remove'
composer config --unset repositories.host-trial-package
[ ! -e "public/assets/modules/$module" ] || fail 'its published files are left'
settings none
php bin/modules.php check > /dev/null || fail 'the check after the removal'
settings true
if php -r 'require "bootstrap.php";' > "$work/start.txt" 2>&1; then
    fail 'the host starts with a block switching the removed module on'
fi
grep -q "modules.$module: switched on, but" "$work/start.txt" || { cat "$work/start.txt"; fail 'the startup stopped for another reason'; }
settings false
php -r 'require "bootstrap.php";' || fail 'the host does not start with a block switching it off'

if [ "$status" = 0 ]; then
    printf '\nThe host trial passed.\n'
else
    printf '\nThe host trial FAILED.\n'
fi
exit "$status"
