<?php
declare(strict_types=1);
// Benachrichtigung (Cron, täglich empfohlen): neue Prüfaufgaben nachholen, überfällige melden, ablaufende Zertifikate melden.
// Aufruf: notify-tasks.php [--days=3] [--dry]. Ohne Konfiguration (NOTIFY_MAIL_TO, NOTIFY_MAIL_FROM, https APP_URL) passiert nichts.
// Ohne --dry wird eine echte E-Mail an die konfigurierten Empfänger gesendet.
require __DIR__ . '/../vendor/autoload.php';
use BlogSite\Agents\{Mailer, Notifier};

BlogSite\Env::load(__DIR__ . '/../config');
$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) { $opt[$m[1]] = $m[2] ?? true; } else { fwrite(STDERR, "Unbekanntes Argument\n"); exit(2); }
}
$days = isset($opt['days']) && ctype_digit((string) $opt['days']) && (int) $opt['days'] >= 1 && (int) $opt['days'] <= 30 ? (int) $opt['days'] : 3;
$now = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
$dry = new class implements Mailer {
    public function send(array $to, string $from, string $subject, string $body): bool { echo "[Trockenlauf] {$subject}: " . strtok($body, "\n") . ' an ' . count($to) . " Empfänger\n"; return false; } // false: Aufgaben bleiben unbenachrichtigt
};
/** Ablaufende Verbindungszertifikate (60/30/7 Tage); fehlt die Tabelle (Migration 013), gibt es nichts zu melden. */
function connectExpiry(Closure $now): array
{
    try { return (new BlogSite\Connect\ConnectService(BlogSite\Db::pdo(), $now))->expiryItems(); } catch (Throwable) { return []; }
}
$n = Notifier::fromEnv(BlogSite\Db::pdo(), $now, empty($opt['dry']) ? null : $dry);
if (!$n) { echo "Benachrichtigung nicht konfiguriert. Nichts gesendet.\n"; exit(0); }
$inv = new BlogSite\Security\SecretInventory(static fn(string $k) => BlogSite\Env::get($k), dirname(__DIR__) . '/public', $now);
echo 'Neu: ' . $n->notifyNew() . ', überfällig: ' . $n->notifyOverdue($days) . ', Zertifikate: ' . $n->notifySecrets(array_merge($inv->check(), connectExpiry($now))) . "\n";
