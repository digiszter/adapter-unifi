# adapter-unifi

The UniFi Network adapter of School OS's `core.wifi` function: room network schedules, broadcast state and join codes.

It is a School OS module package (type `school-os-module`, module `unifi_network`, in-process provider
`unifi_network.wifi`). It runs on the School OS server and calls the controller over the local network: no agent, no
inbound port. It needs a UniFi Network controller (Network 9 or later) with an API key.

## What it does

| Capability | How |
|---|---|
| `schedule` | each room network's weekly on-windows, as the WLAN's `schedule_with_duration` (one blocking entry per day) |
| `on_air` | the networks the access points broadcast now (`stat/device`) |
| `passwords` | a room or guest network's passphrase, for its join code; never another network's |

- **Report:** every WLAN, as a room network (`<prefix><room number>`), the guest network or `other`. A network's
  windows are when it broadcasts; a switched-off network has none.
- **Apply:** only room networks that `writable` allows, only when the desired state is valid, and only where it
  differs. No window = off; the whole week = on without a schedule; otherwise on, with the windows cut as holes into a
  week-long block. Each write is read back and acknowledged with the desired generation (`acks.json` in the module's
  directory). A change made on the controller by hand drops the acknowledgement, and the next desired state restores
  it. A room network it may not write is reported under a durable local override.
- **Pacing:** writes are at least 2 s apart; a busy answer (429, 502, 503, 504, or none) is retried after 5, 15 and
  30 s. If the controller stays busy, the rest of the round is not written.

## Configuration

Module settings (`modules.unifi_network` in the installation's `config.yaml`):

| Key | Meaning |
|---|---|
| `controller_url` | the controller's address, `https://` only |
| `site` | the UniFi site (default `default`) |
| `guest_ssid` | the guest network's name |
| `room_ssid_prefix` | room networks are `<prefix><room number>`; empty: the guest network's name up to and including its first hyphen |
| `writable` | room networks it may switch: `["*"]` for all, or a list of names; empty: read only |

The binding (`adapters.core.wifi.default`) holds the API key (a secret), the allowed endpoint and the controller's
certificate pin. The adapter sends `X-API-KEY: {credential}`; School OS fills in the key.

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

The pin:

```sh
openssl s_client -connect 192.0.2.1:443 </dev/null | openssl x509 -pubkey -noout \
  | openssl pkey -pubin -outform der | openssl dgst -sha256 -binary | base64
```

## Installation

On a School OS instance managed by `sosctl` (the organisation's Operations guide, „Modulok”):

```sh
sosctl /srv/school-os/iskola module add digiszter/adapter-unifi --repository https://github.com/digiszter/adapter-unifi.git
```

1. Under `modules:` in the instance's `config.yaml` add `unifi_network: {enabled: false}`, then
   `sosctl /srv/school-os/iskola update plan` and `update apply --plan <the plan's id>`.
2. Add the module settings and the binding above, with `enabled: true` and `writable: []`, then
   `sosctl /srv/school-os/iskola validate` and, in the instance's directory,
   `docker compose up -d --force-recreate web scheduler`.
3. Compare the report with the controller, then allow room networks by name, or `["*"]`.

Upgrade: `sosctl … module update digiszter/adapter-unifi`, then `update plan` and `update apply`; the acknowledgements are kept. Roll back: remove the binding (or set
`writable: []`); the controller keeps the last written schedules.

It provides `core.wifi` 1.0 (`src/UnifiModule.php`). The module API range it needs is `school-os/module-api` in
`composer.json`'s `require`; Composer checks it against the host.

## Development

```sh
./ci.sh
```

runs the whole check: `composer validate`, the Composer install from the lock, PHPUnit, PHPStan (level max) and the
module boundary. The tests use an in-memory controller (`tests/Support/MockController.php`); neither a real controller
nor the School OS source is needed. It needs PHP 8.3 or later and Composer 2. After a change of `composer.json`, run
`composer update --lock` and commit the lock with it.

The module API and its test kit are locked in `composer.lock` and raised by hand.

### From the module template

These files are the module template's (the repository `digiszter/module-template`), kept unchanged (take its fixes by
copying them; `docs/guide/` in their comments is the template's guide, and `template.yml` its own check):
`renovate.json`, `.github/workflows/ci.yml`, `release.yml` and `school-os.yml`, `bin/release.php`,
`bin/phpstan-release.neon`, `tests/ReleaseTest.php`, `bin/host-pins.sh`, `bin/host-trial-plan.sh` and `bin/dev`.

This repository's own difference is the host trial: in `.github/workflows/host-trial.yml` one step runs
`bin/host-trial.sh` (the adapter against a sample controller) in place of the template's `bin/dev up`, `check` and
`test-host`, and a failed trial prints the host's log.

The release tool's tests do not run in this repository's CI. After taking a new `bin/release.php`:
`vendor/bin/phpunit --testsuite release` and `vendor/bin/phpstan analyse -c bin/phpstan-release.neon`.

### Developer host

`bin/dev` runs a local School OS with a synthetic sample school and this working copy attached live (a Composer path
package with a symlink: an edit is live): the public School OS development image that `dev/host.lock` pins by digest.
It needs Docker with Compose v2; the image is pulled anonymously (no login, secret or access to School OS's source).

```sh
bin/dev up        # start; prints the addresses and the sample users (DEV user switcher in the header)
bin/dev check     # the module API of the image against composer.json's, and the host's module check
bin/dev shell     # a shell in the host
bin/dev down      # stop (bin/dev reset: a fresh database)
```

`bin/dev help` lists the rest. `.dev/env` sets other ports or another project name (`DEV_HOST_PORT_WEB=…`,
`DEV_HOST_PROJECT=…`).

The School OS release: `bin/host-pins.sh` (Bash, curl, jq) reads the registry anonymously and writes `dev/host.lock`.
`follow` pins the newest release of the lock's channel when it is newer than the pinned one (here `fast`: every
release; `follow --channel stable` takes the stable ones only), `pin VERSION` pins that one. `.github/workflows/school-os.yml`
runs `follow` after every School OS release (or by hand): a newer release comes in a pull request, merged by itself when CI and the host
trial pass on it, and left open for a person otherwise. When School OS's source repository moves to another owner, its image moves with it: follow it once
(`SCHOOL_OS_DEV_IMAGE=ghcr.io/<owner>/school-os-dev bin/host-pins.sh follow`).

### Host trial

`bin/host-trial.sh` attaches this working copy to the developer host (`bin/dev up`, its scheduler off) and runs the
host's WiFi job and WiFi screens' reader against a sample controller over TLS in the host (`host-trial/mock-server.php`
on the host's private address, `bin/host-integration.sh`): report, apply, read back, a change by hand, read only and a
wrong certificate pin. Exit code 0 passed, 1 failed, 3 no compatible host (the image has another module API than
`composer.json` requires). It changes the developer host's database: `bin/dev reset` starts afresh.

`.github/workflows/host-trial.yml` runs it on the pin, on a pull request that changes more than the documentation or the
other workflows (not again after the merge), and on the pull request that moves the pin. Its result is the check run
„Host trial result”: passed, failed, skipped (the same content passed before on the same pin: that run is named) or not
available (no compatible School OS release yet, with the reason). It is not a required check and needs no secret; only
the pin's own pull request waits for it. The unit tests (`./ci.sh`) need no host.

## Releases

`.github/workflows/release.yml` releases main's newest commit that passed CI when the package content (what
`git archive` includes by `.gitattributes`, plus `.gitattributes` and `bin/release.php`) differs from the last
release. The version follows Semantic Versioning from the Conventional Commits subjects since that release: `type!:`
or `BREAKING CHANGE:` breaks, `feat:` adds, anything else fixes; a changed `require` adds at least. On 0.x a break
raises the minor and everything else the patch. The workflow builds `adapter-unifi-X.Y.Z.zip` and `SHA256SUMS`, test
installs them, publishes the release with the tag `X.Y.Z` and verifies it. The earlier releases keep their tags
`vX.Y.Z`; they count the same (the last release, a version never made again). It runs after CI on main, and by hand (Run
workflow) for a run that stopped or never started; every run verifies the last release, also one with nothing to release. A manual
run can raise at least the minor or major version (`raise`).

Preview the next release:

```sh
php bin/release.php plan --releases <(gh release list --json tagName,isDraft,isPrerelease)
```

## License

Apache-2.0, see `LICENSE`.
