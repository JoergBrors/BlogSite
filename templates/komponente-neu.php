<?php
use BlogSite\Connect\ComponentPresets as P;
use BlogSite\Connect\ConfigService as CS;
use BlogSite\View as V;

/** @var string $modus @var string $typ @var array<string,string> $old */
$modus = $modus ?? 'assistent';
$typ = $typ ?? '';
$old = $old ?? [];
$presets = P::all();
$pre = $typ !== '' ? $presets[$typ] : null;
$q = static fn(string $m, string $t = ''): string => '/admin/komponenten/neu?modus=' . $m . ($t !== '' ? '&typ=' . rawurlencode($t) : '');
?>
<h1>Neue Komponente</h1>
<?= V::render('_admin-nav', ['active' => 'komponenten']) ?>
<p><a href="/admin/komponenten">← Alle Komponenten</a></p>
<p class="lead">Eine Komponente wird nur angelegt, wenn sie auch laufen kann: Empfänger, Providerprofil und Werkzeuge werden vorher geprüft. Zugewiesen wird sie danach an einer Runtime; bis dahin entstehen keine Kosten.</p>
<nav class="wiz-modes" aria-label="Modus">
  <a class="btn<?= $modus === 'assistent' ? ' btn-primary' : '' ?>" href="<?= V::e($q('assistent', $typ)) ?>"<?= $modus === 'assistent' ? ' aria-current="page"' : '' ?>>Assistent</a>
  <a class="btn<?= $modus === 'experte' ? ' btn-primary' : '' ?>" href="<?= V::e($q('experte', $typ)) ?>"<?= $modus === 'experte' ? ' aria-current="page"' : '' ?>>Expertenmodus</a>
</nav>
<details class="help"><summary>Hilfe: Assistent oder Expertenmodus?</summary>
  <p class="meta">Der Assistent fragt nur, was für den gewählten Typ nötig ist, und schlägt Aufgabe, Anweisungen, Zeitplan und Empfänger vor. Der Expertenmodus zeigt alle Einstellungen, übernimmt denselben Vorschlag als Ausgangspunkt und erlaubt es, ihn frei zu verändern. In beiden Modi wird vor dem Anlegen geprüft, ob die Komponente laufen kann.</p></details>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>

<?php if ($typ === ''): ?>
<h2>Was soll die Komponente tun?</h2>
<div class="wiz-grid">
  <?php foreach ($presets as $ck => $pr): ?>
  <a class="wiz-card" href="<?= V::e($q($modus, $ck)) ?>"><strong><?= V::e(CS::COMPONENTS[$ck] ?? $ck) ?></strong><span><?= V::e($pr['text']) ?></span></a>
  <?php endforeach; ?>
</div>
<?php elseif ($modus === 'assistent'): ?>
<?= V::render('_komponente-assistent', [ 'modus' => $modus, 'preview' => $preview ?? null, 'catalogChoices' => $catalogChoices ?? [],'plainDefault' => $plainDefault ?? false, 'typ' => $typ, 'pre' => $pre, 'old' => $old, 'csrf' => $csrf, 'providers' => $providers, 'recipientList' => $recipientList, 'mcpChoices' => $mcpChoices ?? [], 'mcpReported' => $mcpReported ?? [],  'modelChecks' => $modelChecks ?? [], 'feeds' => $knownFeeds ?? []]) ?>
<?php else:
    $sp = P::schedulePreset($pre['schedule']);
    $def = ['provider' => 'mock', 'component' => $typ, 'name' => $old['name'] ?? '', 'task' => $old['task'] ?? $pre['task'], 'instructions' => $old['instructions'] ?? $pre['instructions'],
        'schedule' => ['kind' => $sp['skind'], 'minutes' => (int) ($sp['sminutes'] ?? 0), 'time' => $sp['stime'] ?? '', 'weekday' => 1], 'monitor' => ['url' => $old['monitor_url'] ?? '']]; ?>
<p class="meta">Vorschlag für <strong><?= V::e(CS::COMPONENTS[$typ] ?? $typ) ?></strong> – <a href="<?= V::e($q('experte')) ?>">anderen Typ wählen</a>. Alles darunter ist frei änderbar.</p>
<form method="post" action="/admin/komponenten" class="stack" data-dirty>
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="modus" value="experte">
  <section class="mc-panel" data-panel="name" data-title="1 · Name">
    <p><label>Name <input class="field" name="name" maxlength="80" required value="<?= V::e($old['name'] ?? '') ?>"></label></p>
    <p><label>Kennung (leer = aus dem Namen) <input class="field" name="key" maxlength="27" pattern="[a-z0-9][a-z0-9\-]{1,26}"></label></p>
  </section>
  <?= V::render('_workload-fields', [ 'modus' => $modus, 'preview' => $preview ?? null, 'old' => $old ?? [], 'catalogChoices' => $catalogChoices ?? [],'plainDefault' => $plainDefault ?? false, 'def' => $def, 'providers' => $providers, 'recipientList' => $recipientList, 'mcpChoices' => $mcpChoices ?? [], 'mcpReported' => $mcpReported ?? [],  'modelChecks' => $modelChecks ?? []]) ?>
  <p class="mc-sticky"><button class="btn btn-primary" type="submit">Komponente anlegen</button> <a class="btn" href="/admin/komponenten">Abbrechen</a></p>
</form>
<?php endif; ?>
