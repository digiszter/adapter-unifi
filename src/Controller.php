<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi;

use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\OutboundHttp;
use SchoolOs\ModuleApi\Integration\Outcome;
use SchoolOs\ModuleApi\Wifi\WifiControl;

/**
 * The UniFi Network controller's API, only through the host's outbound port: the binding's allowlist, its timeout and its
 * certificate pin are the host's, and so is the API key (`X-API-KEY: {credential}`, the binding's secret: the adapter never
 * holds it). Calls: the WLANs (`rest/wlanconf`, with their passphrases: never passed on), the access points' broadcast
 * networks (`stat/device`) and one WLAN's `enabled` and schedule (`PUT rest/wlanconf/{id}`, a partial body).
 *
 * The controller reconfigures the access points after every WLAN change and answers quick successive writes with HTTP
 * 503, so writes are at least {@see WRITE_GAP} seconds apart and a passing fault (429, 502, 503, 504, or nothing sent)
 * is retried after {@see RETRY_WAITS}. A write sends the whole state, so it can be repeated; a call that may have reached
 * the controller without an answer is not repeated here: nothing counts as written until it is read back.
 *
 * The calls go under the binding instance `default` of `core.wifi`, the one the host's WiFi job drives.
 */
final class Controller
{
    /** Seconds between two writes at least. */
    public const WRITE_GAP = 2.0;
    /** The waits before a retry of a passing fault (their number: the retries). */
    public const RETRY_WAITS = [5.0, 15.0, 30.0];
    private const TRANSIENT = [429, 502, 503, 504];

    private ?float $lastWrite = null;

    public function __construct(
        private readonly OutboundHttp $http,
        private readonly string $baseUrl,
        private readonly string $site,
        private readonly Pause $pause = new Pause(),
        private readonly string $instance = 'default',
    ) {
    }

    /**
     * The WLANs as the controller holds them (with their passphrases: do not pass them on).
     *
     * @return list<array<string,mixed>>
     */
    public function wlans(): array
    {
        return $this->fetch('rest/wlanconf');
    }

    /**
     * The network names an access point broadcasts now.
     *
     * @return array<string,true>
     */
    public function broadcasting(): array
    {
        $result = [];
        foreach ($this->fetch('stat/device') as $device) {
            foreach (Value::objects($device['vap_table'] ?? []) as $vap) {
                $name = Value::string($vap['essid'] ?? '');
                if ($name !== '') {
                    $result[$name] = true;
                }
            }
        }
        return $result;
    }

    /**
     * Writes one WLAN's `enabled` and schedule, and returns the WLAN as the controller stored it (the caller compares).
     *
     * @param list<array<string,mixed>> $schedule `schedule_with_duration`
     * @return array<string,mixed>
     * @throws OutboundFailure refused, not stored, or the faults did not pass
     */
    public function write(string $id, bool $enabled, array $schedule): array
    {
        $body = (string) json_encode(['enabled' => $enabled, 'schedule_with_duration' => $schedule]);
        if ($this->lastWrite !== null && ($elapsed = microtime(true) - $this->lastWrite) < self::WRITE_GAP) {
            $this->pause->seconds(self::WRITE_GAP - $elapsed);
        }
        $status = 0;
        $answer = '';
        foreach ([0.0, ...self::RETRY_WAITS] as $i => $delay) {
            $this->pause->seconds($delay);
            $last = $i === count(self::RETRY_WAITS);
            try {
                $response = $this->http->send(WifiControl::FUNCTION, $this->instance, 'PUT', $this->url('rest/wlanconf/'.rawurlencode($id)),
                    ['X-API-KEY' => '{credential}', 'Accept' => 'application/json', 'Content-Type' => 'application/json'], $body);
            } catch (OutboundFailure $e) {
                $this->lastWrite = microtime(true);
                if ($e->outcome->kind !== Outcome::TRANSIENT || $last) {
                    throw $e;
                }
                continue;
            }
            $this->lastWrite = microtime(true);
            [$status, $answer] = [$response->getStatusCode(), (string) $response->getBody()];
            if (!in_array($status, self::TRANSIENT, true)) {
                break;
            }
        }
        $data = self::data($status, $answer);
        $stored = $data[0] ?? null;
        if (!is_array($stored)) {
            throw new OutboundFailure(Outcome::permanent('the controller answered the write without the network'));
        }
        return $stored;
    }

    /** @return list<array<string,mixed>> */
    private function fetch(string $path): array
    {
        $response = $this->http->send(WifiControl::FUNCTION, $this->instance, 'GET', $this->url($path), ['X-API-KEY' => '{credential}', 'Accept' => 'application/json']);
        return self::data($response->getStatusCode(), (string) $response->getBody());
    }

    /** @return list<array<string,mixed>> the answer's `data`, or the failure its status means */
    private static function data(int $status, string $answer): array
    {
        if ($status === 401 || $status === 403) {
            throw new OutboundFailure(Outcome::permanent('the controller refused the API key (HTTP '.$status.')'));
        }
        if (in_array($status, self::TRANSIENT, true) || $status >= 500) {
            throw new OutboundFailure(Outcome::transient('the controller is busy or unavailable (HTTP '.$status.')', 60));
        }
        $decoded = json_decode($answer, true);
        $meta = is_array($decoded) ? $decoded['meta'] ?? null : null;
        if ($status !== 200 || !is_array($meta) || ($meta['rc'] ?? '') !== 'ok' || !is_array($decoded['data'] ?? null)) {
            throw new OutboundFailure(Outcome::permanent('the controller gave an unexpected answer (HTTP '.$status.')'));
        }
        return Value::objects($decoded['data']);
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/proxy/network/api/s/'.rawurlencode($this->site).'/'.$path;
    }
}
