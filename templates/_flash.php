<?php
/**
 * Zentrale Statusmeldung (wiederverwendbar in allen Admin-Bereichen). Ohne JavaScript bleibt die Meldung im Seitenfluss sichtbar;
 * toast.js hebt sie in ein fixiertes Overlay. Erwartet $message (string|null), $ok (bool), optional $action = ['label' => …, 'href' => …] (nur interne Pfade).
 * Keine Secrets oder privaten Inhalte übergeben.
 */
use BlogSite\View as V;

$type = ($ok ?? true) ? 'ok' : 'error';
$href = is_array($action ?? null) ? (string) ($action['href'] ?? '') : '';
$label = is_array($action ?? null) ? (string) ($action['label'] ?? '') : '';
if (!empty($message)): ?>
<p class="notice" data-toast="<?= $type ?>" role="<?= $type === 'ok' ? 'status' : 'alert' ?>"<?= $label !== '' && str_starts_with($href, '/') && !str_starts_with($href, '//') ? ' data-toast-href="' . V::e($href) . '" data-toast-label="' . V::e($label) . '"' : '' ?>><?= V::e($message) ?></p>
<?php endif; ?>
