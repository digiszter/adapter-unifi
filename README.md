# adapter-unifi

The UniFi Network adapter of School OS's `core.wifi` function. It runs inside School OS as a module package
(`school-os-module`, module `unifi_network`, provider `unifi_network.wifi`), on the server that reaches the controller over the
institution's network: no agent, no inbound port. It needs a UniFi Network controller with an API key (Network 9 or later).

## What it does

| Capability | How |
|---|---|
| `schedule` | each room network's weekly on-windows, as the WLAN's `schedule_with_duration` (one blocking entry per day) |
| `on_air` | the networks the access points broadcast now (`stat/device`) |
| `passwords` | a room or the guest network's passphrase, for its join code; never another network's |

A report lists every WLAN: a room network (`<prefix><room number>`), the guest network, and the rest as `other`. A
network's windows are when it broadcasts; a switched-off network has none.

Applying a desired state writes only listed room networks that the `writable` setting allows, only while the state is
valid, and only where they differ: no window = switched off, the whole week = on without a schedule, anything else = on
with holes cut into a week-long block. Each write is read back from the controller's answer and acknowledged with the
desired generation (kept in the module's directory, `acks.json`); a change made by hand on the controller drops the
acknowledgement, and the next desired state restores it. A room network it may not write is reported under a durable
local override, so School OS leaves it alone.

The controller reconfigures the access points after every WLAN change: writes are 2 s apart, and a busy answer (429,
502, 503, 504, or no answer) is retried after 5, 15 and 30 s. If it stays busy, the rest of that round is not written.

## Settings

The module's settings (`modules.unifi_network` in the installation's `config.yaml`, next to its `enabled` switch):

| Key | Meaning |
|---|---|
| `controller_url` | the controller's address, `https://` only |
| `site` | the UniFi site (`default`) |
| `guest_ssid` | the guest network's name |
| `room_ssid_prefix` | a room network is `<prefix><room number>`; empty: the guest network's name up to its first hyphen |
| `writable` | the room networks it may switch: `["*"]` all of them, or their names; empty: it only reads |

The binding (`adapters.core.wifi.default`) holds what the adapter never sees: the API key (a secret file), the allowed
address and the controller's certificate pin. The adapter sends `X-API-KEY: {credential}`; School OS puts the key in.

```yaml
adapters:
  core:
    wifi:
      default:
        enabled: true
        transport: in_process
        provider: unifi_network.wifi
        credentials:
          - {secret: unifi_api_key}
        endpoints:
          - url: https://192.0.2.1/proxy/network/
            lan: true
            tls_pin: sha256//<base64 of the controller's public key's SHA-256>
modules:
  unifi_network:
    enabled: true
    controller_url: https://192.0.2.1
    guest_ssid: Example-guest
    writable: []
```

The pin: `openssl s_client -connect 192.0.2.1:443 </dev/null | openssl x509 -pubkey -noout | openssl pkey -pubin -outform der | openssl dgst -sha256 -binary | base64`.

## Install, upgrade, roll back

Install: add the package to the installation's Composer files, run `php bin/modules.php check`, then set the module and
the binding above. Start with `writable: []` (it only reads) and compare its report with the controller; then open the
room networks one by one, or `["*"]`.

Upgrade: a new version of the package; the acknowledgements are kept.

Roll back: remove the binding (or set `writable: []`). The controller keeps the last written schedules; School OS's
own WiFi writer takes over again where it is configured.

## Compatibility

Every release provides `core.wifi` 1.0 (`src/UnifiModule.php`). The module API it needs is the range in
`composer.json`'s `require` (`school-os/module-api`): an installation's Composer checks it against the host's API
before anything is installed, and a release whose range changed says so in its notes. The API it was tested on is the
one in `composer.lock`.

The module API (`school-os/module-api`) and its test kit (`school-os/module-testkit`, a development dependency only) come
from their release repositories (`composer.json`, `repositories`), locked in `composer.lock`. A new release of them is
never a release here by itself: they are raised by hand, and the lock is only what CI tests on (an installation
resolves its own); a changed `require` range is released.

## Development

`./ci.sh` runs the whole check: the Composer install from the lock, PHPUnit, PHPStan at its strictest and the module
boundary. The tests run against a sample controller in memory (`tests/Support/MockController.php`); no real controller
is needed, nor School OS's source.

The host trial (`.github/workflows/host-trial.yml`, apart from the check) checks what the unit tests cannot: the package
installed by Composer into a real School OS host, the host's WiFi job and its WiFi screens' reader through the binding,
with the host's outbound port, its endpoint allowlist, the certificate pin and the secret. The host is a pinned host
artifact (`.github/host-artifact`: the archive's sha256 and the host commit), downloaded from the host repository's
Actions artifacts and checked against the pin before anything in it runs (`bin/fetch-host.sh get`); a newer host never
turns this repository red unnoticed. It is read with short-lived tokens of a read-only GitHub App (variable
`SOS_READ_APP_ID`, secret `SOS_READ_APP_PRIVATE_KEY`): the host repository is the one among the App's installations that
holds the pinned artifact. It is never a gate: without these, without a pin, or once the pinned artifact is gone (they are kept for 90 days), it
is skipped with a notice, and neither a merge nor a release waits for it. Pin a tested host that has the WiFi control
function (`bin/fetch-host.sh pin` prints the newest one; check its `host.json`), on purpose. `bin/host-trial.sh` installs
the package from the checkout (as 0.0.0, `CHANGELOG.md`'s working-copy heading), switches it on, runs the host tests
(`bin/host-integration.sh`) and removes it again. The sample controller
(`host-trial/mock-server.php`, the same `MockController` over TLS with a self-signed certificate) listens on a private
address, as School OS never calls a loopback one. The steps: the binding accepted, the first round (three room networks
written, the guest and other networks untouched, the secret on every call), the screens' reader (room networks, the
guest network, the passwords), a quiet second round, a change by hand restored, read only (`writable: []`: a durable
override, no write), and a foreign pin (refused after the handshake, before any request). By hand, with the host's
settings and database as in the workflow:

```sh
bin/fetch-host.sh get .github/host-artifact /tmp/host      # SCHOOL_OS_HOST_REPOSITORY: owner/name; GH_TOKEN: may read its Actions artifacts
php host-trial/mock-server.php . /tmp/mock <private address> 8443 &   # an address of the machine, not a loopback one
MOCK_ADDRESS=<private address>:8443 MOCK_SHARED=/tmp/mock bin/host-trial.sh /tmp/host -- "$PWD/bin/host-integration.sh" .
```

## Releases

A release is made by the repository's own workflow (`.github/workflows/release.yml`) from what is merged: nobody
writes a version, a changelog entry, a tag or a hash. What a person decides is in the commits: the change, and its
Conventional Commits type, which the review checks like the rest of the change.

**What is released.** The package is what `git archive` puts in by `.gitattributes`: what an installation runs. The
workflow compares its content at main's newest commit that passed CI with the last published release's (every file's
content, `composer.json` without what Composer ignores in an installed package, and the build's own inputs,
`.gitattributes` and `bin/release.php`); file names, versions and changelog lines play no part.

| Released | Not released |
|---|---|
| the code (`src/`), `LICENSE` | the tests, `README.md`, `CHANGELOG.md` |
| `composer.json`: the name, the type, `require` (the API's range, PHP), `autoload`, `extra` (the module), the description | `composer.lock` (Renovate's updates too), `require-dev`, `autoload-dev`, `config`, `repositories` |
| how it is built: `.gitattributes`, `bin/release.php` | CI (`.github/`), `ci.sh`, the rest of `bin/`, `host-trial/`, the PHPStan and PHPUnit configuration, `renovate.json` |

**The version.** Semantic Versioning on what an installation sees. Each commit since the last release that changes the
package counts by its subject (a merge by its own subject, or by the pull request's title under GitHub's "Merge pull
request #N from …"): `type!:` or a `BREAKING CHANGE:` footer breaks, `feat:` adds, anything else fixes (a subject
without a type is taken as a fix, with a warning). A changed `require` adds at least. From 1.0.0: breaks → major, adds →
minor, fixes → patch. On 0.x only a break moves the minor (`0.Y.Z` → `0.(Y+1).0`), everything else is the next patch, as
Composer's `^0.Y` stops at the next minor. 1.0.0 is a decision: run the workflow by hand (Actions → release → Run
workflow) with `raise: major`; `raise: minor` makes the next 0.Y on purpose. What a merge will release, before it:

```sh
php bin/release.php plan --releases <(gh release list --json tagName,isDraft,isPrerelease)
```

**The run.** After CI passes on a push to main (and daily at 04:23 UTC and by hand, for a merge whose CI never ran or
whose release run stopped: then `./ci.sh` runs in it), the chosen commit's own `bin/release.php` plans it: the same
package as the last release, nothing to release (a green run that says so); a different one, the version as above and
the notes (the subjects of the commits that changed the package). It builds the zip (`adapter-unifi-X.Y.Z.zip`, the
version written into its `composer.json` only) and `SHA256SUMS`, the same bytes for the same commit; installs it into an
empty Composer project from the zip and from the tag of a git repository; makes a draft release with both, reads them
back, and only then publishes it, which makes the tag `vX.Y.Z` on the commit; then verifies the published release (its
tag on the commit, its files against `SHA256SUMS` and GitHub's digests). One run releases at a time; each releases what
has gathered on main since the last release, so a joint release is several merges before the run, or one pull request.

**When a run stops,** a rerun, the next merge's run or the daily run completes it: a draft left behind is made again, a
published release is verified again, a commit already released releases nothing. A published version is never made
again or replaced; a tag `vX.Y.Z` without a release on another commit is passed (the next patch, with a warning). The
repository's immutable releases and its tag ruleset (`refs/tags/v*`: no update, no deletion) keep a published release's
tag and files as they are.

`bin/release.php`, `bin/phpstan-release.neon` and `tests/ReleaseTest.php` are the module template's, unchanged: its
check runs their tests (`vendor/bin/phpunit --testsuite release`, `vendor/bin/phpstan analyse -c
bin/phpstan-release.neon`), this repository's CI does not. After every change of `composer.json`, run `composer update
--lock` and commit the lock with it (`composer validate`, the first step of `./ci.sh`, fails while its hash is out of
date).

Install a release with Composer, from the tag:

```json
{
    "repositories": [
        {"type": "vcs", "url": "https://github.com/digiszter/adapter-unifi"},
        {"type": "vcs", "url": "https://github.com/digiszter/module-api"}
    ],
    "require": {"digiszter/adapter-unifi": "^0.1"}
}
```

or from the release's zip, checked first (`sha256sum -c SHA256SUMS`), as an `artifact` repository.

## License

Apache-2.0, see `LICENSE`.
