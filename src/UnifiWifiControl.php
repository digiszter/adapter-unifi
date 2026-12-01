<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SchoolOs\ModuleApi\Files\FileStore;
use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\OutboundHttp;
use SchoolOs\ModuleApi\Integration\Outcome;
use SchoolOs\ModuleApi\InvalidInput;
use SchoolOs\ModuleApi\Settings\Settings;
use SchoolOs\ModuleApi\Wifi\WifiControl;
use SchoolOs\ModuleApi\Wifi\WifiDesiredNetwork;
use SchoolOs\ModuleApi\Wifi\WifiDesiredState;
use SchoolOs\ModuleApi\Wifi\WifiNetwork;
use SchoolOs\ModuleApi\Wifi\WifiOverride;
use SchoolOs\ModuleApi\Wifi\WifiReport;

/**
 * The `core.wifi` port on a UniFi Network controller (provider `unifi_network.wifi`). The controller keeps each
 * network's weekly schedule ({@see WifiControl::SCHEDULE}), the access points say what they broadcast now
 * ({@see WifiControl::ON_AIR}), and a room or guest network's passphrase is read for its join code
 * ({@see WifiControl::PASSWORDS}).
 *
 * A report lists every WLAN: a room network (`<prefix><room number>`, {@see Networks}) with its room, the guest network,
 * the rest as `other`. A network's `windows` are when it broadcasts (none when it is switched off). A room network the
 * `writable` setting does not allow is reported under a durable local override: School OS leaves it alone.
 *
 * Applying a desired state writes only the listed room networks the settings allow, only while the state is valid,
 * and only those that differ: no window = switched off and blocked all week, the whole week = on without a schedule,
 * otherwise on with the windows cut as holes into the week's block. Each write is read back from the controller's answer;
 * only a network read back as asked is acknowledged. If a write fails after its retries, the rest of the round is not
 * written (a busy controller is not loaded further), the acknowledgements so far are kept and the failure is thrown.
 */
final class UnifiWifiControl implements WifiControl
{
    public function __construct(
        private readonly OutboundHttp $http,
        private readonly Settings $settings,
        private readonly FileStore $files,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $log,
        private readonly Pause $pause,
    ) {
    }

    public function report(): WifiReport
    {
        $controller = $this->controller();
        return $this->build($controller->wlans(), $controller->broadcasting(), (new Acks($this->files))->all());
    }

    public function apply(WifiDesiredState $desired): WifiReport
    {
        if (!$desired->valid($this->clock->now())) {
            return $this->report();
        }
        $controller = $this->controller();
        $networks = Networks::fromSettings($this->settings);
        $store = new Acks($this->files);
        $acks = $store->all();
        $wlans = [];
        foreach ($controller->wlans() as $wlan) {
            $wlans[Value::string($wlan['_id'] ?? '')] = $wlan;
        }
        $failure = null;
        $failed = [];
        foreach ($desired->networks as $network) {
            $wlan = $wlans[$network->id] ?? null;
            $name = is_array($wlan) ? Value::string($wlan['name'] ?? '') : '';
            if ($wlan === null || !$networks->writable($name)) {
                continue;
            }
            [$enabled, $windows] = self::wanted($network);
            if (self::observed($wlan) === [$enabled, $windows]) {
                $acks[$network->id] = ['generation' => $desired->generation, 'state' => Acks::state($enabled, $windows)];
                continue;
            }
            if ($failure !== null) {
                $failed[] = $name;
                continue;
            }
            try {
                $stored = $controller->write($network->id, $enabled, self::schedule($windows));
                $wlans[$network->id] = $stored + $wlan;
                if (self::observed($wlans[$network->id]) !== [$enabled, $windows]) {
                    throw new OutboundFailure(Outcome::permanent('the controller stored another state than written'));
                }
                $acks[$network->id] = ['generation' => $desired->generation, 'state' => Acks::state($enabled, $windows)];
                $this->log->info('UniFi WiFi: written', ['network' => $name, 'generation' => $desired->generation]);
            } catch (OutboundFailure $e) {
                unset($acks[$network->id]);
                $failed[] = $name;
                $this->log->warning('UniFi WiFi: not written', ['network' => $name, 'outcome' => $e->outcome->kind, 'reason' => $e->outcome->reason]);
                // a passing fault after the retries: the controller is not loaded further in this round
                if ($e->outcome->kind !== Outcome::PERMANENT) {
                    $failure = $e;
                }
            }
        }
        try {
            $store->save($acks);
        } catch (\RuntimeException $e) {
            throw new OutboundFailure(Outcome::permanent($e->getMessage()));
        }
        if ($failed !== []) {
            throw new OutboundFailure($failure->outcome ?? Outcome::permanent(count($failed).' network(s) not applied'));
        }
        return $this->build(array_values($wlans), $controller->broadcasting(), $acks);
    }

    public function password(string $network): ?string
    {
        $networks = Networks::fromSettings($this->settings);
        foreach ($this->controller()->wlans() as $wlan) {
            $name = Value::string($wlan['name'] ?? '');
            if (Value::string($wlan['_id'] ?? '') === $network && ($networks->room($name) !== null || $networks->isGuest($name))) {
                $passphrase = Value::string($wlan['x_passphrase'] ?? '');
                return $passphrase === '' ? null : $passphrase;
            }
        }
        return null;
    }

    /**
     * Whether a network should be on and its on-windows, as the controller will show them once written.
     *
     * @return array{0:bool,1:list<array{0:int,1:int}>}
     */
    private static function wanted(WifiDesiredNetwork $network): array
    {
        $windows = WlanSchedule::merge($network->windows);
        return [$windows !== [], $windows];
    }

    /**
     * A network's schedule for its windows: off all week without a window, none for the whole week, else the holes.
     *
     * @param list<array{0:int,1:int}> $windows
     * @return list<array<string,mixed>>
     */
    private static function schedule(array $windows): array
    {
        return $windows === [[0, WlanSchedule::WEEK]] ? [] : WlanSchedule::offEntries($windows);
    }

    /**
     * Whether a WLAN is on, and when it broadcasts (no window when it is off).
     *
     * @param array<string,mixed> $wlan
     * @return array{0:bool,1:list<array{0:int,1:int}>}
     */
    private static function observed(array $wlan): array
    {
        $enabled = (bool) ($wlan['enabled'] ?? false);
        $schedule = Value::objects($wlan['schedule_with_duration'] ?? []);
        return [$enabled, $enabled ? WlanSchedule::onWindows($schedule) : []];
    }

    /**
     * @param list<array<string,mixed>> $wlans
     * @param array<string,true> $onAir
     * @param array<string,array{generation:int,state:string}> $acks
     */
    private function build(array $wlans, array $onAir, array $acks): WifiReport
    {
        $networks = Networks::fromSettings($this->settings);
        $list = [];
        $dropped = 0;
        foreach ($wlans as $wlan) {
            $id = Value::string($wlan['_id'] ?? '');
            $name = Value::string($wlan['name'] ?? '');
            $room = $networks->room($name);
            [$enabled, $windows] = self::observed($wlan);
            $ack = $acks[$id] ?? null;
            try {
                $list[] = new WifiNetwork(
                    $id,
                    $name,
                    $room !== null ? WifiNetwork::ROOM : ($networks->isGuest($name) ? WifiNetwork::GUEST : WifiNetwork::OTHER),
                    $room ?? '',
                    $enabled,
                    $windows,
                    isset($onAir[$name]),
                    $ack !== null && $ack['state'] === Acks::state($enabled, $windows) ? $ack['generation'] : null,
                    $room !== null && !$networks->writable($name) ? new WifiOverride(WifiOverride::DURABLE) : null,
                );
            } catch (InvalidInput) {
                // a WLAN the contract cannot carry (no id, a name over 32 bytes): not reported, never written, and the
                // report is not complete, so School OS does not take it for a removed network
                $dropped++;
                continue;
            }
        }
        if ($dropped > 0) {
            $this->log->warning('UniFi WiFi: networks left out of the report', ['count' => $dropped]);
        }
        $now = $this->clock->now();
        return new WifiReport('unifi-'.$now->format('Uv'), $now, $dropped === 0, $list);
    }

    private function controller(): Controller
    {
        $url = $this->settings->string('controller_url');
        if ($url === '') {
            throw new OutboundFailure(Outcome::permanent('the controller\'s address (controller_url) is not set'));
        }
        return new Controller($this->http, $url, $this->settings->string('site'), $this->pause);
    }
}
