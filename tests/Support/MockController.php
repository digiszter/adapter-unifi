<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi\Tests\Support;

use SchoolOsAdapter\Unifi\Value;

/**
 * A sample UniFi Network controller in memory: the calls the adapter makes, and 404 for anything else (a new call
 * shows at once). `GET …/rest/wlanconf` the WLANs with their passphrases and schedules, `GET …/stat/device` one access
 * point broadcasting every switched-on WLAN, `PUT …/rest/wlanconf/{id}` stores `enabled` and `schedule_with_duration`
 * and answers with the stored WLAN. A test may queue the statuses of the next writes ({@see $writeStatuses}) or make it
 * store something else than asked ({@see $storeOtherwise}).
 */
final class MockController
{
    /** @var list<array{_id:string,name:string,enabled:bool,x_passphrase:string,schedule_with_duration:list<array<string,mixed>>}> */
    public array $wlans;

    /** @var list<int> */
    public array $writeStatuses = [];

    public bool $storeOtherwise = false;

    /** @var array{0:int,1:string}|null every call's answer instead of the controller's */
    public ?array $answer = null;

    /** @param list<array{_id:string,name:string,enabled:bool,x_passphrase:string,schedule_with_duration:list<array<string,mixed>>}> $wlans */
    public function __construct(array $wlans)
    {
        $this->wlans = $wlans;
    }

    /** @return array{0:int,1:string} status and body */
    public function __invoke(string $method, string $url, ?string $body): array
    {
        if ($this->answer !== null) {
            return $this->answer;
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match('#/proxy/network/api/s/[^/]+/(.+)$#', $path, $match) !== 1) {
            return self::notFound();
        }
        $endpoint = $match[1];
        if ($method === 'GET' && $endpoint === 'rest/wlanconf') {
            return self::ok($this->wlans);
        }
        if ($method === 'GET' && $endpoint === 'stat/device') {
            $vaps = array_map(static fn (array $w): array => ['essid' => $w['name']], array_values(array_filter($this->wlans, static fn (array $w): bool => $w['enabled'])));
            return self::ok([['_id' => 'ap-1', 'name' => 'Sample AP', 'vap_table' => $vaps]]);
        }
        if ($method === 'PUT' && preg_match('#^rest/wlanconf/([^/]+)$#', $endpoint, $id) === 1) {
            $status = array_shift($this->writeStatuses) ?? 200;
            return $status === 200 ? $this->update(rawurldecode($id[1]), (string) $body) : [$status, '{"meta":{"rc":"error"},"data":[]}'];
        }
        return self::notFound();
    }

    /**
     * A WLAN of the sample.
     *
     * @param list<array<string,mixed>> $schedule
     * @return array{_id:string,name:string,enabled:bool,x_passphrase:string,schedule_with_duration:list<array<string,mixed>>}
     */
    public static function wlan(string $id, string $name, bool $enabled, array $schedule = [], string $passphrase = 'sample-passphrase'): array
    {
        return ['_id' => $id, 'name' => $name, 'enabled' => $enabled, 'x_passphrase' => $passphrase, 'schedule_with_duration' => $schedule];
    }

    /** @return array{0:int,1:string} */
    private function update(string $id, string $body): array
    {
        $change = json_decode($body, true);
        if (!is_array($change)) {
            return [400, '{"meta":{"rc":"error","msg":"api.err.InvalidPayload"},"data":[]}'];
        }
        foreach ($this->wlans as $i => $w) {
            if ($w['_id'] !== $id) {
                continue;
            }
            if (array_key_exists('enabled', $change)) {
                $this->wlans[$i]['enabled'] = (bool) $change['enabled'];
            }
            if (array_key_exists('schedule_with_duration', $change)) {
                $this->wlans[$i]['schedule_with_duration'] = $this->storeOtherwise ? [] : Value::objects($change['schedule_with_duration']);
            }
            return self::ok([$this->wlans[$i]]);
        }
        return self::notFound();
    }

    /**
     * @param list<array<string,mixed>> $data
     * @return array{0:int,1:string}
     */
    private static function ok(array $data): array
    {
        return [200, (string) json_encode(['meta' => ['rc' => 'ok'], 'data' => $data])];
    }

    /** @return array{0:int,1:string} */
    private static function notFound(): array
    {
        return [404, '{"meta":{"rc":"error","msg":"api.err.NotFound"},"data":[]}'];
    }
}
