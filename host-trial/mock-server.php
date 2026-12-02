<?php
// The sample UniFi controller over TLS for the host trial: the adapter's own MockController behind a self-signed
// certificate. Writes its public key's pin to <shared>/pin, every call to <shared>/calls.log and the WLANs after each
// call to <shared>/wlans.json. School OS never calls a loopback address, so it listens on a private one.
// Usage: php host-trial/mock-server.php <adapter dir> <shared dir> <address> <port>
declare(strict_types=1);

[, $adapter, $shared, $address, $port] = $argv;
require $adapter.'/src/Value.php';
require $adapter.'/src/WlanSchedule.php';
require $adapter.'/tests/Support/MockController.php';

use SchoolOsAdapter\Unifi\Tests\Support\MockController;
use SchoolOsAdapter\Unifi\WlanSchedule;

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'unifi.example.test'], $key), null, $key, 1);
openssl_x509_export_to_file($cert, $shared.'/cert.pem');
openssl_pkey_export_to_file($key, $shared.'/key.pem');
$public = openssl_pkey_get_details($key)['key'];
$der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $public), true);
file_put_contents($shared.'/pin', 'sha256//'.base64_encode(hash('sha256', $der, true)));

$controller = new MockController([
    MockController::wlan('w101', 'Sample-101', false, WlanSchedule::offEntries([])),
    MockController::wlan('w102', 'Sample-102', true, []),
    MockController::wlan('w103', 'Sample-103', true, WlanSchedule::offEntries([[480, 540]])),
    MockController::wlan('wguest', 'Sample-guest', true, [], 'guest-passphrase'),
    MockController::wlan('wstaff', 'Sample-staff', true, [], 'staff-passphrase'),
]);
file_put_contents($shared.'/wlans.json', json_encode($controller->wlans));

$context = stream_context_create(['ssl' => ['local_cert' => $shared.'/cert.pem', 'local_pk' => $shared.'/key.pem']]);
$server = stream_socket_server('ssl://'.$address.':'.$port, $no, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "no server: $error\n");
    exit(1);
}
file_put_contents($shared.'/ready', '1');
while (true) {
    $client = @stream_socket_accept($server, 600);
    if ($client === false) {
        continue;
    }
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && ($line = fgets($client)) !== false) {
        $head .= $line;
    }
    if ($head === '') {
        // no HTTP request: the client gave up after the handshake (a pin it does not accept)
        file_put_contents($shared.'/handshakes.log', "closed before a request\n", FILE_APPEND);
        fclose($client);
        continue;
    }
    preg_match('/^content-length:\s*(\d+)/mi', $head, $m);
    $body = isset($m[1]) && (int) $m[1] > 0 ? (string) stream_get_contents($client, (int) $m[1]) : '';
    [$method, $target] = explode(' ', explode("\r\n", $head)[0]) + ['', ''];
    $apiKey = preg_match('/^x-api-key:\s*(.*)$/mi', $head, $h) === 1 ? trim($h[1]) : '';
    [$status, $answer] = $controller($method, 'https://unifi.example.test'.$target, $method === 'GET' ? null : $body);
    file_put_contents($shared.'/calls.log', "$method $target key=".($apiKey === '' ? '-' : sha1($apiKey))." $status\n", FILE_APPEND);
    file_put_contents($shared.'/wlans.json', json_encode($controller->wlans));
    fwrite($client, "HTTP/1.1 $status X\r\nContent-Type: application/json\r\nContent-Length: ".strlen($answer)."\r\nConnection: close\r\n\r\n".$answer);
    fclose($client);
}
