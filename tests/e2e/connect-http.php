<?php
// HTTP-Test der Connect-API gegen den Dev-Server (APP_URL muss auf ihn zeigen). Synthetische Schlüssel, räumt auf.
// Aufruf: powershell -File tools/php.ps1 tests/e2e/connect-http.php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use BlogSite\{Db, Env};
use BlogSite\Connect\{Certificates, ConnectService, HttpSignature};

Env::load(dirname(__DIR__, 2) . '/config');
$base = rtrim((string) Env::get('APP_URL'), '/');
$fail = 0;
$ok = static function (bool $c, string $m) use (&$fail) { echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) { $fail++; } };
$pdo = Db::pdo();
$svc = new ConnectService($pdo, static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC')));

$cnf = getenv('OPENSSL_CONF') ?: null;
$opt = $cnf ? ['config' => $cnf] : [];
$key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC] + $opt);
openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'e2e'], $key, $opt), null, $key, 30, $opt), $cert);
openssl_pkey_export($key, $priv, null, $opt);
$fp = Certificates::inspect($cert)['fingerprint'];

function call(string $method, string $url, string $body = '', array $headers = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $body === '' ? null : $body,
        CURLOPT_HTTPHEADER => array_map(static fn($k, $v) => "$k: $v", array_keys($headers), $headers), CURLOPT_TIMEOUT => 15]);
    $res = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$code, $res];
}
function signedCall(string $method, string $base, string $path, string $body, string $priv, string $fp): array {
    $h = HttpSignature::sign($method, $base . $path, $body, 'application/json', $priv, $fp, time(), bin2hex(random_bytes(12)));
    return call($method, $base . $path, $body, $h + ['Content-Type' => 'application/json']);
}

$b = $svc->begin('test-e2e-' . bin2hex(random_bytes(2)), 'docker', ['agent.sync', 'agent.result'], 'e2e');
try {
    $created = time();
    $hash = ConnectService::hashCode($b['code']);
    openssl_sign("blogsite-connect-pair-v1\n$hash\n$fp\n$created", $der, $key, OPENSSL_ALGO_SHA256);
    $pairBody = json_encode(['code' => $b['code'], 'certificate' => $cert, 'proof' => base64_encode(HttpSignature::derToRaw($der)), 'created' => $created]);
    [$c, $r] = call('POST', $base . '/api/connect/pair', $pairBody, ['Content-Type' => 'application/json']);
    $ok($c === 200 && str_contains($r, '"pending"'), "Pairing über HTTP: $c");
    [$c] = call('POST', $base . '/api/connect/pair', $pairBody, ['Content-Type' => 'application/json']);
    $ok($c === 400, "zweite Verwendung des Codes abgelehnt: $c");
    [$c, $r] = signedCall('GET', $base, '/api/connect/status', '', $priv, $fp);
    $ok($c === 200 && str_contains($r, 'pending'), "Status im Zustand pending: $c");
    [$c] = signedCall('POST', $base, '/api/connect/agent/sync', '{}', $priv, $fp);
    $ok($c === 401, "Job-API vor Bestätigung abgelehnt: $c");
    $svc->confirm($b['id']);
    [$c] = signedCall('POST', $base, '/api/connect/agent/sync', '{}', $priv, $fp);
    $ok($c !== 401 && $c < 500, "Agent-Route nach Bestätigung erreichbar (Inhalt ungültig, aber nicht 401): $c");
    [$c] = signedCall('POST', $base, '/api/agent/jobs/tick', '{}', $priv, $fp);
    $ok(in_array($c, [404, 405], true), "alter Scheduler-Tick existiert nicht mehr: $c");
    $h = HttpSignature::sign('POST', $base . '/api/connect/agent/sync', '{}', 'application/json', $priv, $fp, time(), 'replaynonce0123456789ab');
    [$c1] = call('POST', $base . '/api/connect/agent/sync', '{}', $h + ['Content-Type' => 'application/json']);
    [$c2] = call('POST', $base . '/api/connect/agent/sync', '{}', $h + ['Content-Type' => 'application/json']);
    $ok($c1 !== 401 && $c2 === 401, "Replay abgelehnt ($c1/$c2)");
    [$c] = call('POST', $base . '/api/connect/agent/sync', '{"x":1}', $h + ['Content-Type' => 'application/json']);
    $ok($c === 401, "manipulierter Inhalt abgelehnt: $c");
    [$c] = call('POST', $base . '/api/connect/agent/sync', '{}', ['Authorization' => 'Bearer abc']);
    $ok($c === 401, "Bearer-Token wird nicht akzeptiert: $c");
    $svc->revoke($b['id']);
    [$c] = signedCall('POST', $base, '/api/connect/agent/sync', '{}', $priv, $fp);
    $ok($c === 401, "Widerruf wirkt sofort: $c");
    $stolen = HttpSignature::sign('GET', $base . '/api/connect/status', '', 'application/json', $priv, $fp, time(), bin2hex(random_bytes(12)));
    [$c, $r] = call('GET', $base . '/api/connect/status', '', $stolen + ['Content-Type' => 'application/json']);
    $ok($c === 401 && !str_contains($r, 'revoked'), 'einheitliche Fehlermeldung (kein Grund nach außen)');
} finally {
    $svc->remove($b['id']);
}
echo $fail ? "\n$fail FEHLER\n" : "\nalle bestanden\n";
exit($fail ? 1 : 0);
