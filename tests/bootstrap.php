<?php
// Eigenes Schlüsselpräfix: Tests dürfen die echten Verschlüsselungs-Einstellungen der Entwicklungsdatenbank nie berühren.
require __DIR__ . '/../vendor/autoload.php';
BlogSite\Editorial\EncryptionPolicy::$prefix = 'enctest.';
