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

1. Add the package to the installation's Composer files:

   ```json
   {
       "repositories": [
           {"type": "vcs", "url": "https://github.com/digiszter/adapter-unifi"},
           {"type": "vcs", "url": "https://github.com/digiszter/module-api"}
       ],
       "require": {"digiszter/adapter-unifi": "^0.1"}
   }
   ```

   A release zip also works as an `artifact` repository (check it first: `sha256sum -c SHA256SUMS`).
2. Run `php bin/modules.php check` in the School OS installation.
3. Add the module settings and the binding above, with `writable: []`. Compare the report with the controller, then
   allow room networks by name, or `["*"]`.

Upgrade: install the new version; the acknowledgements are kept. Roll back: remove the binding (or set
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

The module API and its test kit are locked in `composer.lock` and raised by hand. `bin/release.php`,
`bin/phpstan-release.neon` and `tests/ReleaseTest.php` come from the module template and are kept unchanged.

### Host trial

`.github/workflows/host-trial.yml` installs the package into a real School OS host and runs the host's WiFi job and
WiFi screens against a sample controller over TLS (`host-trial/mock-server.php`). The host is the archive pinned in
`.github/host-artifact`, downloaded and checked against the pin by `bin/fetch-host.sh`. It needs a read-only GitHub App
(variable `SOS_READ_APP_ID`, secret `SOS_READ_APP_PRIVATE_KEY`); without it, or without the pinned artifact, the trial
is reported as not available. It is not a required check. `bin/fetch-host.sh pin` prints the newest host artifact's pin
line.

By hand, with the host's settings and database set up as in the workflow:

```sh
bin/fetch-host.sh get .github/host-artifact "$TMPDIR/host"   # needs SCHOOL_OS_HOST_REPOSITORY and GH_TOKEN
php host-trial/mock-server.php . "$TMPDIR/mock" <private address> 8443 &   # not a loopback address
MOCK_ADDRESS=<private address>:8443 MOCK_SHARED="$TMPDIR/mock" \
  bin/host-trial.sh "$TMPDIR/host" -- "$PWD/bin/host-integration.sh" .
```

## Releases

`.github/workflows/release.yml` releases main's newest commit that passed CI when the package content (what
`git archive` includes by `.gitattributes`, plus `.gitattributes` and `bin/release.php`) differs from the last
release. The version follows Semantic Versioning from the Conventional Commits subjects since that release: `type!:`
or `BREAKING CHANGE:` breaks, `feat:` adds, anything else fixes; a changed `require` adds at least. On 0.x a break
raises the minor and everything else the patch. The workflow builds `adapter-unifi-X.Y.Z.zip` and `SHA256SUMS`, test
installs them, publishes the release with the tag `vX.Y.Z` and verifies it. A manual run can raise at least the minor
or major version (`raise`).

Preview the next release:

```sh
php bin/release.php plan --releases <(gh release list --json tagName,isDraft,isPrerelease)
```

## License

Apache-2.0, see `LICENSE`.
