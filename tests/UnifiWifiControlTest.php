<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\Outcome;
use SchoolOs\ModuleApi\Wifi\WifiControl;
use SchoolOs\ModuleApi\Wifi\WifiDesiredNetwork;
use SchoolOs\ModuleApi\Wifi\WifiDesiredState;
use SchoolOs\ModuleApi\Wifi\WifiNetwork;
use SchoolOs\ModuleApi\Wifi\WifiOverride;
use SchoolOs\ModuleApi\Wifi\WifiReport;
use SchoolOs\ModuleTestkit\FakeSettings;
use SchoolOs\ModuleTestkit\FrozenClock;
use SchoolOs\ModuleTestkit\TempFileStore;
use SchoolOsAdapter\Unifi\Controller;
use SchoolOsAdapter\Unifi\Tests\Support\MockController;
use SchoolOsAdapter\Unifi\Tests\Support\MockOutboundHttp;
use SchoolOsAdapter\Unifi\Tests\Support\RecordingPause;
use SchoolOsAdapter\Unifi\UnifiModule;
use SchoolOsAdapter\Unifi\UnifiWifiControl;
use SchoolOsAdapter\Unifi\WlanSchedule;

/**
 * The adapter against a sample controller: the report, the writes of a desired state with their locks, read-back and
 * acknowledgements, the retries of a busy controller, and the join codes.
 */
final class UnifiWifiControlTest extends TestCase
{
    /** Monday 08:00 – 09:00 and Wednesday 10:00 – 11:00. */
    private const WINDOWS = [[480, 540], [2 * 1440 + 600, 2 * 1440 + 660]];

    private MockController $controller;
    private MockOutboundHttp $http;
    private TempFileStore $files;
    private FrozenClock $clock;
    private RecordingPause $pause;

    protected function setUp(): void
    {
        $this->controller = new MockController([
            MockController::wlan('w101', 'Sample-101', false, WlanSchedule::offEntries([])),
            MockController::wlan('w102', 'Sample-102', true, []),
            MockController::wlan('w103', 'Sample-103', true, WlanSchedule::offEntries([[480, 540]])),
            MockController::wlan('wguest', 'Sample-guest', true, [], 'guest-passphrase'),
            MockController::wlan('wstaff', 'Sample-staff', true, [], 'staff-passphrase'),
        ]);
        $this->http = new MockOutboundHttp($this->controller);
        $this->files = new TempFileStore();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-11-30 07:00:00+01:00'));
        $this->pause = new RecordingPause();
    }

    /** @param list<string> $writable */
    private function adapter(array $writable = ['*']): UnifiWifiControl
    {
        $settings = FakeSettings::of(new UnifiModule(), ['controller_url' => 'https://unifi.example.test', 'guest_ssid' => 'Sample-guest', 'writable' => $writable]);
        return new UnifiWifiControl($this->http, $settings, $this->files, $this->clock, new NullLogger(), $this->pause);
    }

    /** @param array<string,list<array{0:int,1:int}>> $windows network id → its windows */
    private function desired(int $generation, array $windows, string $validFor = '+15 minutes'): WifiDesiredState
    {
        $now = $this->clock->now();
        return new WifiDesiredState($generation, $now, $now->modify($validFor), 'Europe/Budapest', array_map(
            static fn (string $id, array $w): WifiDesiredNetwork => new WifiDesiredNetwork($id, false, $w),
            array_keys($windows), array_values($windows)));
    }

    private static function network(WifiReport $report, string $id): WifiNetwork
    {
        foreach ($report->networks as $network) {
            if ($network->id === $id) {
                return $network;
            }
        }
        self::fail("no network $id");
    }

    /** @return list<string> the method and the path's end of each call */
    private function calls(): array
    {
        return array_map(static fn (array $c): string => $c['method'].' '.substr($c['url'], (int) strpos($c['url'], '/api/s/')), $this->http->calls);
    }

    public function testTheReportListsEveryNetworkByItsRole(): void
    {
        $report = $this->adapter(['Sample-101', 'Sample-102'])->report();
        $this->assertTrue($report->complete);
        $this->assertSame(['w101', 'w102', 'w103', 'wguest', 'wstaff'], array_map(static fn (WifiNetwork $n): string => $n->id, $report->networks));

        $off = self::network($report, 'w101');
        $this->assertSame([WifiNetwork::ROOM, '101', false, [], false, null, null], [$off->role, $off->room, $off->enabled, $off->windows, $off->onAir, $off->appliedGeneration, $off->override]);
        $always = self::network($report, 'w102');
        $this->assertSame([true, [[0, WlanSchedule::WEEK]], true], [$always->enabled, $always->windows, $always->onAir]);
        $locked = self::network($report, 'w103');
        $this->assertSame([[480, 540]], $locked->windows);
        $this->assertEquals(new WifiOverride(WifiOverride::DURABLE), $locked->override, 'a room network it may not write: a durable local override');
        $this->assertSame([WifiNetwork::GUEST, ''], [self::network($report, 'wguest')->role, self::network($report, 'wguest')->room]);
        $this->assertSame(WifiNetwork::OTHER, self::network($report, 'wstaff')->role);
        $this->assertNull(self::network($report, 'wstaff')->override, 'only a room network has an override');

        $this->assertSame(['GET /api/s/default/rest/wlanconf', 'GET /api/s/default/stat/device'], $this->calls());
        foreach ($this->http->calls as $call) {
            $this->assertSame([WifiControl::FUNCTION, 'default', '{credential}'], [$call['function'], $call['instance'], $call['headers']['X-API-KEY']],
                'the key is the host\'s placeholder');
        }
        $this->assertStringNotContainsString('passphrase', (string) json_encode(array_map(static fn (WifiNetwork $n): array => $n->data(), $report->networks)));
    }

    public function testADesiredStateIsWrittenReadBackAndAcknowledged(): void
    {
        $report = $this->adapter()->apply($this->desired(7, ['w101' => self::WINDOWS, 'w102' => [], 'w103' => [[0, WlanSchedule::WEEK]]]));
        $this->assertSame(['GET /api/s/default/rest/wlanconf', 'PUT /api/s/default/rest/wlanconf/w101', 'PUT /api/s/default/rest/wlanconf/w102',
            'PUT /api/s/default/rest/wlanconf/w103', 'GET /api/s/default/stat/device'], $this->calls());
        $this->assertSame(['enabled' => true, 'schedule_with_duration' => WlanSchedule::offEntries(self::WINDOWS)], json_decode($this->http->calls[1]['body'], true));
        $this->assertSame([true, self::WINDOWS, 7], [self::network($report, 'w101')->enabled, self::network($report, 'w101')->windows, self::network($report, 'w101')->appliedGeneration]);
        $this->assertSame([false, [], 7], [self::network($report, 'w102')->enabled, self::network($report, 'w102')->windows, self::network($report, 'w102')->appliedGeneration],
            'no window: switched off');
        $this->assertSame([], $this->controller->wlans[2]['schedule_with_duration'], 'the whole week: on without a schedule');
        $this->assertSame([[0, WlanSchedule::WEEK]], self::network($report, 'w103')->windows);
        $this->assertSame([Controller::WRITE_GAP, Controller::WRITE_GAP], array_map(static fn (float $w): float => $w >= 1.9 ? Controller::WRITE_GAP : $w, $this->pause->waits),
            'the writes are spaced');

        $again = $this->adapter()->report();
        $this->assertSame(7, self::network($again, 'w101')->appliedGeneration, 'another run still reports the acknowledgement');
        $this->assertNull(self::network($again, 'wguest')->appliedGeneration);
    }

    public function testAnUnchangedNetworkIsAcknowledgedWithoutAWrite(): void
    {
        $report = $this->adapter()->apply($this->desired(8, ['w102' => [[0, WlanSchedule::WEEK]], 'w103' => [[480, 540]]]));
        $this->assertSame(['GET /api/s/default/rest/wlanconf', 'GET /api/s/default/stat/device'], $this->calls());
        $this->assertSame([8, 8], [self::network($report, 'w102')->appliedGeneration, self::network($report, 'w103')->appliedGeneration]);
    }

    public function testOnlyTheAllowedRoomNetworksAreWritten(): void
    {
        $before = $this->controller->wlans;
        $report = $this->adapter(['Sample-101'])->apply($this->desired(9, ['w102' => [], 'wguest' => [], 'wstaff' => [], 'unknown' => [], 'w101' => self::WINDOWS]));
        $this->assertSame(['GET /api/s/default/rest/wlanconf', 'PUT /api/s/default/rest/wlanconf/w101', 'GET /api/s/default/stat/device'], $this->calls());
        $this->assertSame(array_slice($before, 1), array_slice($this->controller->wlans, 1), 'the other networks are untouched');
        $this->assertNull(self::network($report, 'w102')->appliedGeneration);
        $this->assertSame(9, self::network($report, 'w101')->appliedGeneration);

        $this->http->calls = [];
        $this->adapter([])->apply($this->desired(10, ['w101' => []]));
        $this->assertSame(['GET /api/s/default/rest/wlanconf', 'GET /api/s/default/stat/device'], $this->calls(), 'an empty list only reads');
    }

    public function testTouchingWindowsAreAcknowledgedAsTheHostNormalisesThem(): void
    {
        $desired = $this->desired(18, ['w101' => [[480, 540], [540, 600], [570, 590]]]);
        $this->assertSame([[480, 600]], $desired->networks[0]->windows);
        $report = $this->adapter()->apply($desired);
        $this->assertSame([[[480, 600]], 18], [self::network($report, 'w101')->windows, self::network($report, 'w101')->appliedGeneration]);
        $this->http->calls = [];
        $this->adapter()->apply($this->desired(19, ['w101' => [[480, 540], [540, 600]]]));
        $this->assertNotContains('PUT /api/s/default/rest/wlanconf/w101', $this->calls(), 'no write loop');
    }

    public function testANetworkTheContractCannotCarryMakesTheReportIncomplete(): void
    {
        $this->controller->wlans[] = MockController::wlan('wlong', str_repeat('x', 33), true);
        $report = $this->adapter()->report();
        $this->assertFalse($report->complete, 'School OS must not take the left-out network for a removed one');
        $this->assertNotContains('wlong', array_map(static fn (WifiNetwork $n): string => $n->id, $report->networks));
    }

    public function testWithoutTheControllersAddressNothingIsCalled(): void
    {
        $settings = FakeSettings::of(new UnifiModule(), ['guest_ssid' => 'Sample-guest', 'writable' => ['*']]);
        try {
            (new UnifiWifiControl($this->http, $settings, $this->files, $this->clock, new NullLogger(), $this->pause))->report();
            $this->fail('reported');
        } catch (OutboundFailure $e) {
            $this->assertSame([Outcome::PERMANENT, []], [$e->outcome->kind, $this->http->calls]);
        }
    }

    public function testAnExpiredDesiredStateIsNotWritten(): void
    {
        $desired = $this->desired(11, ['w101' => self::WINDOWS]);
        $this->clock->moveTo($this->clock->now()->modify('+15 minutes'));
        $report = $this->adapter()->apply($desired);
        $this->assertSame(['GET /api/s/default/rest/wlanconf', 'GET /api/s/default/stat/device'], $this->calls());
        $this->assertFalse(self::network($report, 'w101')->enabled);
        $this->assertNull(self::network($report, 'w101')->appliedGeneration);
    }

    public function testAChangeByHandDropsTheAcknowledgementAndANewGenerationRestoresIt(): void
    {
        $this->adapter()->apply($this->desired(12, ['w101' => self::WINDOWS]));
        $this->controller->wlans[0]['schedule_with_duration'] = [];
        $this->assertNull(self::network($this->adapter()->report(), 'w101')->appliedGeneration, 'the controller no longer shows the acknowledged state');

        $this->http->calls = [];
        $report = $this->adapter()->apply($this->desired(13, ['w101' => self::WINDOWS]));
        $this->assertContains('PUT /api/s/default/rest/wlanconf/w101', $this->calls());
        $this->assertSame([self::WINDOWS, 13], [self::network($report, 'w101')->windows, self::network($report, 'w101')->appliedGeneration]);
    }

    public function testAnOlderGenerationAfterARestoreIsAppliedAndAcknowledgedAsItsOwn(): void
    {
        $this->adapter()->apply($this->desired(1_700_000_000_000, ['w101' => self::WINDOWS]));
        // a restored host computes the same state under a generation the acknowledgements never held
        $report = $this->adapter()->apply($this->desired(1_800_000_000_000, ['w101' => self::WINDOWS]));
        $this->assertSame(1_800_000_000_000, self::network($report, 'w101')->appliedGeneration);
    }

    public function testABusyControllerIsRetriedAndThenLeftAloneForTheRound(): void
    {
        $this->controller->writeStatuses = [503, 503];
        $report = $this->adapter()->apply($this->desired(14, ['w101' => self::WINDOWS]));
        $this->assertSame(14, self::network($report, 'w101')->appliedGeneration, 'the third try is written');
        $this->assertSame([5.0, 15.0], $this->pause->waits);

        $this->http->calls = [];
        $this->pause->waits = [];
        $this->controller->writeStatuses = [503, 503, 503, 503];
        try {
            $this->adapter()->apply($this->desired(15, ['w101' => [[0, 60]], 'w102' => []]));
            $this->fail('applied');
        } catch (OutboundFailure $e) {
            $this->assertSame(Outcome::TRANSIENT, $e->outcome->kind);
        }
        $this->assertSame(4, count(array_filter($this->calls(), static fn (string $c): bool => str_starts_with($c, 'PUT'))), 'one write, its three retries, and no other write');
        $this->assertSame(Controller::RETRY_WAITS, $this->pause->waits, 'a new round: no gap before its first write');
        $this->assertTrue($this->controller->wlans[1]['enabled'], 'the next network is not written in this round');
        $this->assertNull(self::network($this->adapter()->report(), 'w101')->appliedGeneration, 'the failed network\'s acknowledgement is gone');
    }

    public function testNoAnswerIsRetriedAndAnotherAnswerIsNotAcknowledged(): void
    {
        $this->http->writeFailures = [Outcome::transient('no answer', 60)];
        $this->adapter()->apply($this->desired(16, ['w101' => self::WINDOWS]));
        $this->assertSame(2, count(array_filter($this->calls(), static fn (string $c): bool => str_starts_with($c, 'PUT'))));

        $this->http->calls = [];
        $this->controller->storeOtherwise = true;
        try {
            $this->adapter()->apply($this->desired(17, ['w101' => [[0, 60]], 'w103' => [[0, 60]]]));
            $this->fail('applied');
        } catch (OutboundFailure $e) {
            $this->assertSame(Outcome::PERMANENT, $e->outcome->kind);
        }
        $this->assertSame(2, count(array_filter($this->calls(), static fn (string $c): bool => str_starts_with($c, 'PUT'))), 'a refusal does not stop the others');
        $this->assertNull(self::network($this->adapter()->report(), 'w101')->appliedGeneration);
    }

    public function testARefusedKeyAnUnexpectedAnswerAndAnOutageAreReported(): void
    {
        foreach ([[401, '{}', Outcome::PERMANENT], [200, '{"meta":{"rc":"error"}}', Outcome::PERMANENT], [200, '<html>', Outcome::PERMANENT],
            [502, '', Outcome::TRANSIENT]] as [$status, $body, $kind]) {
            $this->controller->answer = [$status, $body];
            try {
                $this->adapter()->report();
                $this->fail("reported on HTTP $status");
            } catch (OutboundFailure $e) {
                $this->assertSame($kind, $e->outcome->kind, "HTTP $status");
                $this->assertStringNotContainsString('passphrase', (string) $e->outcome->reason);
            }
        }
    }

    public function testAnAddressOutsideTheBindingIsRefusedByThePort(): void
    {
        $settings = FakeSettings::of(new UnifiModule(), ['controller_url' => 'https://elsewhere.example.test', 'guest_ssid' => 'Sample-guest', 'writable' => ['*']]);
        $this->expectException(OutboundFailure::class);
        (new UnifiWifiControl($this->http, $settings, $this->files, $this->clock, new NullLogger(), $this->pause))->report();
    }

    public function testThePasswordOfARoomOrTheGuestNetworkOnly(): void
    {
        $adapter = $this->adapter([]);
        $this->assertSame('guest-passphrase', $adapter->password('wguest'));
        $this->assertSame('sample-passphrase', $adapter->password('w101'), 'a room network it may not write too');
        $this->assertNull($adapter->password('wstaff'), 'never another network\'s');
        $this->assertNull($adapter->password('unknown'));
    }
}
