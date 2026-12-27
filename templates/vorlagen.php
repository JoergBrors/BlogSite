<?php
declare(strict_types=1);

use BlogSite\View as V;

/** Öffentliche Seite ohne Anmeldung (ADR-RESEARCH-008). @var list<array<string,mixed>> $bundled @var list<array<string,mixed>> $shared @var string $token @var string $message @var bool $ok */
$en = ($lang ?? 'de') === 'en';
$t = static fn(string $de, string $e) => $en ? $e : $de;
?>
<main class="plain" id="reader" tabindex="-1">
  <p><a href="/" data-nav>← <?= V::t('home.go') ?></a></p>
  <h1 data-focus tabindex="-1"><?= V::e($t('Vorlagen für KI-Recherchen und Catalogs', 'Templates for AI research and catalogs')) ?></h1>
  <p><?= V::e($t('Hier findest du leere, dokumentierte Vorlagen und ein Hilfe-Paket, mit dem ein KI-Assistent (LLM) eine passende Import-Datei erzeugen kann. Alles ist ohne Anmeldung abrufbar; die Dateien enthalten keine Zugangsdaten.', 'Empty, documented templates and a help kit that lets an AI assistant (LLM) create a matching import file. Everything is available without signing in; the files contain no credentials.')) ?></p>
<?php if ($message !== ''): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>

  <h2><?= V::e($t('Downloads', 'Downloads')) ?></h2>
  <ul>
    <li><a href="/vorlagen/hilfe-paket.zip" download><?= V::e($t('Hilfe-Paket für ein LLM (ZIP mit Markdown-Hilfetexten, leeren Vorlagen, Beispielen und JSON-Schema)', 'Help kit for an LLM (ZIP with Markdown guides, empty templates, examples and JSON schema)')) ?></a></li>
    <li><a href="/vorlagen/recherche-leer.json" download><?= V::e($t('Leere Recherche-Vorlage (JSON)', 'Empty research template (JSON)')) ?></a></li>
    <li><a href="/vorlagen/catalog-leer.json" download><?= V::e($t('Leerer Catalog (JSON)', 'Empty catalog (JSON)')) ?></a></li>
  </ul>

<?php if ($bundled): ?>
  <h2><?= V::e($t('Mitgelieferte Catalog-Vorlagen', 'Bundled catalog templates')) ?></h2>
  <ul>
<?php foreach ($bundled as $b): ?>
    <li><a href="/vorlagen/catalog/<?= V::e($b['id']) ?>.json" download><?= V::e($b['name']) ?></a> <span class="meta"><code><?= V::e($b['id']) ?></code> · <?= (int) $b['sources'] ?> <?= V::e($t('Quellen', 'sources')) ?></span></li>
<?php endforeach; ?>
  </ul>
<?php endif; ?>

<?php if ($shared): ?>
  <h2><?= V::e($t('Bereitgestellt von der Redaktion', 'Provided by the editors')) ?></h2>
  <ul>
<?php foreach ($shared as $r): ?>
    <li><a href="/vorlagen/geteilt/<?= (int) $r['id'] ?>.json" download><?= V::e($r['name']) ?></a> <span class="meta"><?= $r['kind'] === 'catalog' ? 'Catalog' : V::e($t('Recherche', 'Research')) ?> · <code><?= V::e($r['template_id']) ?></code> · v<?= V::e($r['version']) ?></span></li>
<?php endforeach; ?>
  </ul>
<?php endif; ?>

  <h2><?= V::e($t('Eigene Vorlage einreichen', 'Submit your own template')) ?></h2>
  <p><?= V::e($t('Du kannst eine Recherche-Vorlage oder einen einzelnen Catalog einreichen. Die Datei wird streng geprüft (nur https-Adressen, keine Zugangsdaten, keine Skripte) und landet in einer Warteschlange. Ein Administrator prüft sie; nichts wird automatisch aktiviert oder veröffentlicht, alle Quellen starten deaktiviert.', 'You can submit a research template or a single catalog. The file is strictly validated (https addresses only, no credentials, no scripts) and put in a queue. An administrator reviews it; nothing is activated or published automatically and all sources start disabled.')) ?></p>
  <form method="post" action="/vorlagen/einreichen" enctype="multipart/form-data" class="stack">
    <input type="hidden" name="t" value="<?= V::e($token) ?>">
    <p class="hp" hidden><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></p>
    <p><label for="v-datei"><?= V::e($t('JSON-Datei (höchstens 300 KB)', 'JSON file (max. 300 KB)')) ?></label><br><input id="v-datei" type="file" name="datei" accept=".json,application/json"></p>
    <p><label for="v-raw"><?= V::e($t('oder JSON einfügen', 'or paste JSON')) ?></label><br><textarea id="v-raw" class="field" name="raw" rows="8" maxlength="300000" spellcheck="false"></textarea></p>
    <p><button class="btn btn-primary" type="submit"><?= V::e($t('Einreichen', 'Submit')) ?></button></p>
  </form>
</main>
