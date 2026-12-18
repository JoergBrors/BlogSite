<?php
// Erzeugt eine simulierte Test-Sitzung (nur Dev, synthetische Identität). Aufruf: make-session.php <oid> <Rollen,kommagetrennt> [Alter in Sekunden]
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use BlogSite\Auth\{Identity, Session};
Session::start(dirname(__DIR__, 2) . '/config/sessions', false);
Session::login(new Identity('t', $argv[1], 'Test', array_filter(explode(',', $argv[2]))));
if (isset($argv[3])) { $_SESSION['login_at'] = time() - (int) $argv[3]; $_SESSION['last_seen'] = time() - (int) $argv[3]; }
echo session_id(), ' ', $_SESSION['csrf'];
