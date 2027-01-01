<?php
use BlogSite\View as V;

/** Adapter Health Center (ADR-CATALOG-031, M12): strikt lesend auf der Selbstauskunft der Runtimes. Health ist die statische Selbstbewertung, kein Netzabruf und kein Testergebnis. */
$health = $health ?? [];
$list = $list ?? [];
$info = $info ?? [];
$ids = [];
foreach ($list as $r) {
    foreach ($r['adapters'] as $a) {
        $ids[$a['id']] = $a['type'];
    }
}
ksort($ids);
$by = [];
foreach ($list as $r) {
    foreach ($r['adapters'] as $a) {
        $by[$r['runtime']][$a['id']] = $a;
    }
}
$label = ['ready' => 'bereit', 'degraded' => 'eingeschränkt', 'unsupported' => 'nicht unterstützt', 'unknown' => 'unbekannt'];
?>
<h1>Adapter-Gesundheit</h1>
<?= V::render('_admin-nav', ['active' => 'adapter']) ?>
<p class="meta">Versionen, Unterstützung und Selbstbewertung der Adapter je Runtime. „Bereit“ heißt nur: statische Selbstbewertung ohne Netzabruf. „Ohne Testanbindung“ bedeutet nicht getestet. Runtimes ohne aktuelle Meldung zeigen „unbekannt“.</p>

<section aria-labelledby="h-ah-rt"><h2 id="h-ah-rt">Runtimes</h2>
<?php if (!$info): ?><p class="meta">Keine Runtime gemeldet.</p><?php else: ?>
<div class="table-wrap" role="region" aria-label="Runtimes" tabindex="0"><table class="table"><caption class="sr-only">Runtimes mit Agent-Version, Build und Gesundheit</caption>
  <thead><tr><th scope="col">Runtime</th><th scope="col">Agent</th><th scope="col">Build</th><th scope="col">Register / Engine</th><th scope="col">Gesundheit</th><th scope="col">Eingeschränkt</th><th scope="col">Ohne Testanbindung</th><th scope="col">Letzter Kontakt</th></tr></thead>
  <tbody>
  <?php foreach ($info as $r): $h = $health[$r['runtime']] ?? null; ?>
    <tr><th scope="row"><?= V::e((string) $r['name']) ?></th><td><?= V::e((string) ($r['agentVersion'] ?? 'unbekannt')) ?></td><td><?= V::e(substr((string) ($r['buildCommit'] ?? 'unbekannt'), 0, 10)) ?></td>
      <td><?= V::e((string) ($r['registryVersion'] ?? '–')) ?> / <?= V::e((string) ($r['engineRev'] ?? '–')) ?></td>
      <td><strong><?= V::e($label[$h['health'] ?? 'unknown'] ?? 'unbekannt') ?></strong><?= !empty($r['meta']['stale']) ? ' <span class="meta">(Meldung veraltet)</span>' : '' ?></td>
      <td><?= $h && $h['degraded'] ? V::e(implode(', ', $h['degraded'])) : '–' ?></td><td><?= $h && $h['notBound'] ? V::e(implode(', ', $h['notBound'])) : '–' ?></td>
      <td><?= $r['lastContact'] ? V::e(substr((string) $r['lastContact'], 0, 16)) . ' UTC' : '<span class="meta">unbekannt</span>' ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</section>

<section aria-labelledby="h-ah-m"><h2 id="h-ah-m">Adapter je Runtime</h2>
<?php if (!$ids): ?><p class="meta">Keine Adapter gemeldet (ältere Agent-Version oder noch kein Sync).</p><?php else: ?>
<div class="table-wrap" role="region" aria-label="Adapter-Matrix" tabindex="0"><table class="table"><caption class="sr-only">Adapterversion und Zustand je Runtime</caption>
  <thead><tr><th scope="col">Adapter</th><th scope="col">Typ</th><?php foreach ($list as $r): ?><th scope="col"><?= V::e((string) $r['name']) ?></th><?php endforeach; ?></tr></thead>
  <tbody>
  <?php foreach ($ids as $id => $type): ?>
    <tr><th scope="row"><?= V::e($id) ?></th><td><?= V::e($type) ?></td>
      <?php foreach ($list as $r): $a = $by[$r['runtime']][$id] ?? null; ?>
        <td><?= $a ? V::e((string) $a['version']) . ' · ' . V::e($a['supported'] ? ($label[$a['health']] ?? 'unbekannt') : 'nicht unterstützt') : '<span class="meta">nicht gemeldet</span>' ?></td>
      <?php endforeach; ?>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</section>
