<?php
// Brücke Agent -> echter Server-Code (AgentPush::catalogs) für den Production-Replay: Zeilenprotokoll JSON über stdin/stdout.
// Umgeht nur HTTP und Anmeldung (Agent-Token); alle Server-Prüfungen (Allowlist, Identität, Speicherung) laufen im echten Code.
// Sicherheit: arbeitet ausschließlich auf der isolierten Datenbank test_replay.
putenv('DB_NAME=test_replay');
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pdo = BlogSite\Db::pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'test_replay') {
    fwrite(STDERR, "falsche Datenbank\n");
    exit(2);
}
$clock = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
$push = new BlogSite\Connect\AgentPush($pdo, $clock);
$repo = new BlogSite\Catalog\CatalogRepository($pdo, $clock);
while (($line = fgets(STDIN)) !== false) {
    $req = json_decode($line, true);
    try {
        if (($req['op'] ?? '') === '__reset') { // Szenario beginnt mit leerem Catalog (nur in test_replay)
            $repo->delete((string) $req['catalog']);
            $out = ['status' => 200, 'body' => ['reset' => true]];
        } elseif (($req['op'] ?? '') === '__save') { // Test-Override einer Definition (wird im Bericht ausgewiesen)
            $r = $repo->save($req['definition'], 'replay-test');
            $repo->setEnabled((string) $req['definition']['id'], true);
            $out = ['status' => 200, 'body' => $r];
        } else {
            $out = ['status' => 200, 'body' => $push->catalogs(1, $req)];
        }
    } catch (Throwable $e) {
        $out = ['status' => 400, 'body' => ['error' => get_class($e) . ': ' . substr($e->getMessage(), 0, 200)]];
    }
    fwrite(STDOUT, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
}
