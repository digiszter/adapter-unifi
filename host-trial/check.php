<?php
// The trial's checks: what the controller holds (<shared>/wlans.json), what it was asked (<shared>/calls.log), what
// School OS stored (wifi_control_networks) and what its WiFi screens read through the binding. Run in the host
// directory, with MOCK_SHARED (the sample controller's directory) and MOCK_ADDRESS (its address:port).
// Usage: php <adapter>/host-trial/check.php applied|quiet|byhand|restored|readonly|lastError|screens
declare(strict_types=1);
require getcwd().'/bootstrap.php';
require dirname(__DIR__).'/src/Value.php';
require dirname(__DIR__).'/src/WlanSchedule.php';
use Digiszter\Core\Database\Db;
use Digiszter\Core\Time\Dates;
use Digiszter\Domain\Wifi\PortWifiReader;
use Digiszter\Domain\Wifi\WifiReaders;
use SchoolOsAdapter\Unifi\WlanSchedule;

$shared = (string) getenv('MOCK_SHARED');
$db = Db::fromConfig();
$wlans = [];
foreach (json_decode((string) file_get_contents($shared.'/wlans.json'), true) as $w) {
    $wlans[$w['_id']] = $w;
}
$calls = array_values(array_filter(explode("\n", (string) file_get_contents($shared.'/calls.log'))));
$puts = array_values(array_filter($calls, static fn (string $c): bool => str_starts_with($c, 'PUT')));
$stored = [];
foreach ($db->fetchAll("SELECT network, role, room, enabled, windows, applied_generation, override_kind FROM wifi_control_networks WHERE source = 'default'") as $r) {
    $stored[$r['network']] = $r;
}
$windows = static fn (string $id): array => $wlans[$id]['enabled'] ? WlanSchedule::onWindows($wlans[$id]['schedule_with_duration']) : [];
$ok = true;
$expect = static function (bool $condition, string $what) use (&$ok): void {
    echo ($condition ? '  ok   ' : '  FAIL ').$what."\n";
    $ok = $ok && $condition;
};
$secret = sha1(trim((string) file_get_contents(getenv('DIGISZTER_SECRETS_DIR').'/unifi_api_key')));
$today = (int) (new DateTimeImmutable('now', Dates::zone()))->format('N') - 1;
$oneOff = [[$today * 1440 + 585, $today * 1440 + 675]];   // 10:00-11:00 with the 15-minute margins

switch ($argv[1]) {
    case 'applied':
    case 'restored':
        $expect(array_map(static fn (string $c): string => preg_replace('/ key=\S+/', '', $c), $puts) === ($argv[1] === 'applied'
            ? ['PUT /proxy/network/api/s/default/rest/wlanconf/w101 200', 'PUT /proxy/network/api/s/default/rest/wlanconf/w102 200', 'PUT /proxy/network/api/s/default/rest/wlanconf/w103 200']
            : ['PUT /proxy/network/api/s/default/rest/wlanconf/w101 200']), 'the room networks written: '.count($puts));
        $expect(array_filter($calls, static fn (string $c): bool => !str_contains($c, "key=$secret")) === [], 'every call with the binding\'s secret as X-API-KEY');
        $expect($windows('w101') === [[0, WlanSchedule::WEEK]] && $wlans['w101']['schedule_with_duration'] === [], '101 (always): on, no schedule');
        $expect($windows('w102') === $oneOff, '102 (one-off today): on in its window');
        $expect($wlans['w103']['enabled'] === false, '103 (no request): switched off');
        $expect($wlans['wguest']['enabled'] && $wlans['wstaff']['enabled'] && $wlans['wguest']['schedule_with_duration'] === [], 'guest and other untouched');
        $generations = array_unique(array_map(static fn (array $r): mixed => $r['applied_generation'], array_intersect_key($stored, ['w101' => 1, 'w102' => 1, 'w103' => 1])));
        $expect(count($generations) === 1 && reset($generations) !== null, 'School OS stored one acknowledged generation for the three');
        $expect(($stored['wguest']['role'] ?? '') === 'guest' && ($stored['wstaff']['role'] ?? '') === 'other' && ($stored['w102']['room'] ?? '') === '102', 'roles and rooms');
        break;
    case 'quiet':
        $expect($puts === [], 'no write');
        $expect(count($calls) === 2, 'one report: wlanconf and stat/device ('.count($calls).' calls)');
        break;
    case 'byhand':
        // the mock holds its state in memory: a PUT by hand, as on the controller's own interface
        $body = json_encode(['schedule_with_duration' => WlanSchedule::offEntries([[0, 60]])]);
        $answer = file_get_contents('https://'.getenv('MOCK_ADDRESS').'/proxy/network/api/s/default/rest/wlanconf/w101', false, stream_context_create([
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
            'http' => ['method' => 'PUT', 'header' => "Content-Type: application/json\r\nX-API-KEY: by-hand\r\n", 'content' => $body],
        ]));
        $expect(str_contains((string) $answer, '"rc":"ok"'), 'changed by hand');
        file_put_contents($shared.'/calls.log', '');
        break;
    case 'readonly':
        $expect($puts === [], 'no write');
        $expect(($stored['w101']['override_kind'] ?? '') === 'durable', 'a room network it may not write: durable override');
        $expect($stored['w101']['applied_generation'] === null, 'the change by hand drops the acknowledgement');
        break;
    case 'lastError':
        $row = $db->fetch("SELECT eredmeny, uzenet FROM utemezett_feladatok WHERE nev = 'wifi-vezerles'") ?: [];
        echo '  '.json_encode($row, JSON_UNESCAPED_UNICODE)."\n";
        $expect(str_contains((string) ($row['uzenet'] ?? ''), 'permanent'), 'the job\'s error says permanent');
        break;
    case 'screens':
        // the Tantermi and Vendég WiFi screens' reader: the stored report, the password live through the adapter
        $reader = WifiReaders::configured($db);
        $expect($reader instanceof PortWifiReader, 'the screens read through the binding: '.$reader::class);
        $expect(array_column($reader->networks(true), 'terem', 'nev') === ['Sample-101' => '101', 'Sample-102' => '102', 'Sample-103' => '103'], 'the room networks with their rooms');
        $expect($reader->roomNetwork('102') === 'Sample-102' && WifiReaders::guestNetwork($db) === 'Sample-guest', 'a room\'s network and the guest network');
        $expect($reader->password('Sample-guest') === 'guest-passphrase' && $reader->password('Sample-101') === 'sample-passphrase', 'the passwords for the QR codes');
        $expect($reader->password('Sample-staff') === '', 'no password of another network');
        break;
}
exit($ok ? 0 : 1);
