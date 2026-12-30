<?php use BlogSite\Discovery;
use BlogSite\View as V; ?>
<main class="plain" id="reader" tabindex="-1">
  <h1 data-focus tabindex="-1"><?= V::t('disc.title') ?></h1>
  <p><?= V::t('disc.lead') ?></p>
  <h2><?= V::t('disc.feeds') ?></h2>
  <ul>
    <li><a href="/feed.atom"><?= V::t('disc.feed.all') ?></a></li>
    <li><a href="/feed.xml"><?= V::t('disc.feed.rss') ?></a></li>
    <li><a href="/abonnieren"><?= V::t('sub.link') ?></a></li>
  </ul>
  <h2><?= V::t('disc.api') ?></h2>
  <p><?= V::t('disc.api.text') ?></p>
  <p><code><?= V::e(Discovery::abs('/api/public/posts?area=blog&limit=10')) ?></code></p>
  <p><code><?= V::e(Discovery::abs('/api/public/posts/{area}/{slug}')) ?></code> · <a href="/api/public/openapi.json">OpenAPI</a></p>
  <h2><?= V::t('disc.mcp') ?></h2>
  <?php if (!empty($mcpOn)): ?>
    <p><?= V::t('disc.mcp.on') ?></p>
    <p><code><?= V::e(Discovery::abs('/mcp/public')) ?></code></p>
  <?php else: ?>
    <p><?= V::t('disc.mcp.off') ?></p>
  <?php endif; ?>
</main>
