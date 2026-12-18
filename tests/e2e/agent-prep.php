<?php
// Erzeugt Schlüssel, JWKS und ein Maschinen-Token (Datei out/agent-token.txt) sowie Agent + manuellen Job. Argument: age-Empfänger.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
use Firebase\JWT\JWT;

$rcpt = $argv[1] ?? '';
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$d = openssl_pkey_get_details($key)['rsa'];
$b = static fn($x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
@mkdir(__DIR__ . '/out', 0777, true);
file_put_contents(__DIR__ . '/out/agent-jwks.json', json_encode(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b($d['n']), 'e' => $b($d['e'])]]]));
file_put_contents(__DIR__ . '/out/agent-token.txt', JWT::encode(['iss' => 'https://login.microsoftonline.com/tenant-contract/v2.0', 'tid' => 'tenant-contract', 'aud' => 'api://contract', 'oid' => 'test-contract-worker', 'roles' => ['BlogSite.Agent'], 'iat' => time(), 'exp' => time() + 900], $key, 'RS256', 'k1'));
$pdo = BlogSite\Db::pdo();
$now = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
$def = json_encode(['provider' => 'mock', 'model' => 'mock-1', 'instructions_ref' => 'agents/vertrag.md', 'recipients' => [$rcpt], 'schedule' => ['kind' => 'manual']]);
$r = (new BlogSite\Agents\Registry($pdo, $now))->save('test-contract', $def, 'test-contract-admin');
echo (new BlogSite\Agents\Scheduler($pdo, $now, new DateTimeZone('UTC')))->trigger($r['id']);
