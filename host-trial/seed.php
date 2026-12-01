<?php
// The trial's sample data in the host's disposable database: rooms 101-103 and their requests (101 always, 102 a
// one-off today 10:00-11:00, 103 none). With `clean`, only the removal. Usage: php host-trial/seed.php [clean]
// (run in the host directory)
declare(strict_types=1);
require getcwd().'/bootstrap.php';

use Digiszter\Core\Database\Db;
use Digiszter\Core\Time\Dates;

$db = Db::fromConfig();
$db->execute("DELETE k FROM wifi_kerelmek k JOIN termek t ON t.teremid = k.teremid WHERE t.nev LIKE 'Sample room %'");
$db->execute("DELETE FROM termek WHERE nev LIKE 'Sample room %'");
$db->execute("DELETE FROM wifi_control_networks WHERE source = 'default'");
$db->execute("DELETE FROM wifi_control_sources WHERE source = 'default'");
$db->execute("DELETE FROM utemezett_feladatok WHERE nev = 'wifi-vezerles'");
if (($argv[1] ?? '') === 'clean') {
    echo "  cleaned\n";
    exit(0);
}
foreach (['101', '102', '103'] as $n) {
    $db->execute("INSERT INTO termek (nev, szam, aktiv, tipus) VALUES (?, ?, 1, 'terem')", ["Sample room $n", $n]);
}
$id = static fn (string $n): int => (int) $db->fetch('SELECT teremid FROM termek WHERE szam = ?', [$n])['teremid'];
// today in the school's time zone, as the host plans it (the database's clock may be on UTC)
$today = (new DateTimeImmutable('now', Dates::zone()))->format('Y-m-d');
$db->execute("INSERT INTO wifi_kerelmek (teremid, tipus, felhasznaloid, letrehozva) VALUES (?, 'mindig', 1, UNIX_TIMESTAMP())", [$id('101')]);
$db->execute("INSERT INTO wifi_kerelmek (teremid, tipus, datum, kezdes, vege, felhasznaloid, letrehozva) VALUES (?, 'eseti', ?, 600, 660, 1, UNIX_TIMESTAMP())", [$id('102'), $today]);
echo "  3 rooms, 2 requests\n";
