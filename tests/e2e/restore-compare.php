<?php
// Vergleicht Livetabellen mit den wiederhergestellten Tabellen <prefix>… (Zeilen-Prüfsummen), prüft FK, Agenten-Sperre, FULLTEXT und liefert das Chiffrat des Test-Entwurfs.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
$pre = $argv[1];
$p = BlogSite\Db::pdo();
$tables = array_filter($p->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), static fn($t) => !str_starts_with($t, $pre) && $t !== 'rate_limits');
$sum = static function (string $t) use ($p): string {
    $cols = array_column($p->query("SHOW COLUMNS FROM `{$t}`")->fetchAll(), 'Field');
    $key = implode(',', array_map(static fn($c) => "`{$c}`", $cols));
    $ctx = hash_init('sha256');
    foreach ($p->query("SELECT {$key} FROM `{$t}` ORDER BY 1", PDO::FETCH_NUM) as $row) {
        hash_update($ctx, serialize(array_map(static fn($v) => $v === null ? null : (string) $v, $row)));
    }
    return hash_final($ctx);
};
$mismatch = [];
foreach ($tables as $t) {
    if ($t === 'audit_events' || $t === 'agents') { continue; } // das Live-Audit wächst während der Übung weiter; Zeilenzahl wird im Backup geprüft
    if ($sum($t) !== $sum($pre . $t)) { $mismatch[] = $t; }
}
$fk = (int) $p->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY' AND TABLE_NAME LIKE '" . $pre . "%'")->fetchColumn() > 0;
$live = (int) $p->query('SELECT COUNT(*) FROM agents WHERE enabled = 1')->fetchColumn();
$dis = $live >= 1 && (int) $p->query("SELECT COUNT(*) FROM `{$pre}agents` WHERE enabled = 1")->fetchColumn() === 0;
$ft = (int) $p->query("SELECT COUNT(*) FROM `{$pre}articles` WHERE MATCH(title, summary, body_text) AGAINST ('backup' IN BOOLEAN MODE)")->fetchColumn();
$c = $p->query("SELECT ciphertext FROM `{$pre}drafts` WHERE author_oid = 'test-restore-author' LIMIT 1")->fetchColumn();
$ta = $p->query("SELECT assigned_to, state FROM `{$pre}review_tasks` WHERE assigned_to = 'test-restore-editor' LIMIT 1")->fetch();
echo json_encode(['taskAssigned' => $ta['assigned_to'] ?? null, 'taskOpen' => ($ta['state'] ?? '') === 'open', 'checked' => count($tables) - 1, 'mismatch' => $mismatch, 'fk' => $fk, 'agentsDisabled' => $dis, 'publicSearch' => $ft, 'draftCipherB64' => base64_encode((string) $c)]);
