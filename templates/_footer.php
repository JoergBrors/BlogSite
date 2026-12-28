<?php use BlogSite\View as V; ?>
<footer class="site-footer">
  <?php if (!empty($footerNote)): ?><p><?= V::t('home.footer') ?></p><?php endif; ?>
  <nav class="footer-links" aria-label="<?= V::t('footer.nav') ?>">
    <a href="/impressum"><?= V::t('footer.imprint') ?></a>
    <a href="/datenschutz"><?= V::t('footer.privacy') ?></a>
    <a href="/disclaimer"><?= V::t('footer.disclaimer') ?></a>
    <a href="/support"><?= V::t('footer.support') ?></a>
    <a href="/entdecken"><?= V::t('disc.title') ?></a>
    <a href="/outside" class="footer-outside"><?= V::t('footer.outside') ?></a>
  </nav>
</footer>
