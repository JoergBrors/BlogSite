<?php
declare(strict_types=1);

namespace BlogSite;

/** Öffentliche Anwendung: SSR-Seiten, kleine JSON-API, Service Worker. Geschützte Bereiche folgen in P2. */
final class App
{
    public const AREAS = ['blog' => 'blog', 'recherche' => 'research', 'outside' => 'outside'];

    private ArticleRepository $repo;
    /** @var list<array{name:string,n:int}> */
    private array $topics = [];

    public static function run(): void
    {
        // Deploy-Sperre: config/deploy.lock wird vom Deploy-Workflow gesetzt und nach Erfolg entfernt.
        // Während der Übertragung ist der Dateistand gemischt, daher 503. Eine Sperre älter als 45 Minuten gilt als verwaist.
        $lock = dirname(__DIR__) . '/config/deploy.lock';
        if (is_file($lock) && time() - (int) @filemtime($lock) < 2700) {
            http_response_code(503);
            header('Retry-After: 120');
            header('Cache-Control: no-store');
            header('Content-Type: text/plain; charset=utf-8');
            echo "Wartung: Es wird gerade eine neue Version eingespielt. Bitte in wenigen Minuten erneut versuchen.\nMaintenance: a new version is being deployed. Please retry in a few minutes.\n";
            return;
        }
        Env::load(dirname(__DIR__) . '/config');
        (new self())->handle();
    }

    /** Öffentliche Schreibwege (ohne Anmeldung, jeweils mit eigener Prüfung/Begrenzung): Abo-Formulare, Kurz-URL-API, Kurzlink fürs Teilen. */
    public static function publicWrite(string $method, string $path): bool
    {
        return ($method === 'POST' && preg_match('#^/(abonnieren|abo/(bestaetigen|abmelden|verwalten)|api/shortlinks|api/teilen/kurzlink)$#', $path) === 1)
            || ($method === 'DELETE' && preg_match('#^/api/shortlinks/[a-z0-9]{4,16}$#', $path) === 1);
    }

    /**
     * Verwaltungsseite aus der Mail (Token): alle Abonnements der Adresse, einzeln oder alle beenden, Vorschläge zum Folgen.
     * @param array<string,mixed> $vars
     */
    private function manageSubscriptions(?Subscriptions\Subscriptions $subs, array $vars, string $method): void
    {
        header('Cache-Control: no-store');
        // Der Link aus der Mail gilt nur einmal: Er öffnet (per Klick, damit Mail-Scanner ihn nicht verbrauchen) eine kurze Sitzung per Cookie.
        $mailT = (string) ($method === 'POST' ? ($_POST['t'] ?? '') : ($_GET['t'] ?? ''));
        $mailT = preg_match('/^\d{1,9}\.[0-9a-f]{48}$/', $mailT) === 1 ? $mailT : '';
        $sid = (string) ($_COOKIE['abo_s'] ?? '');
        $secure = str_starts_with(Discovery::base(), 'https://') || !empty($_SERVER['HTTPS']);
        $cookie = static fn(string $v, int $exp) => setcookie('abo_s', $v, ['expires' => $exp, 'path' => '/abo/verwalten', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict']);
        if ($subs && $method === 'POST' && ($_POST['do'] ?? '') === 'open' && $mailT !== '') {
            if (!$this->publicLimit('subact', 30)) {
                $vars['state'] = 'limit';
                $this->page('abonnieren', $vars);
                return;
            }
            $new = $subs->openLink($mailT);
            if ($new !== null) {
                $cookie($new, time() + Subscriptions\Subscriptions::SESSION_MINUTES * 60);
                header('Location: /abo/verwalten', true, 303);
                return;
            }
            $vars['state'] = 'used';
            $this->page('abonnieren', $vars);
            return;
        }
        if ($subs && $mailT !== '' && $method === 'GET') { // ein Link mit Token zeigt nie die Verwaltung selbst, auch nicht mit offener Sitzung: nur "öffnen" (unbenutzt) oder "schon benutzt"
            header('Referrer-Policy: no-referrer');
            $vars['state'] = $subs->byToken($mailT) === null ? 'invalid' : ($subs->linkUsed($mailT) ? 'used' : 'open');
            $vars['linkToken'] = $mailT;
            $this->page('abonnieren', $vars);
            return;
        }
        $t = $subs && $sid !== '' ? (string) $subs->tokenOfSession($sid) : '';
        $info = $subs && $t !== '' ? $subs->manage($t) : null;
        $vars['state'] = $info ? 'ready' : ($mailT === '' && $sid === '' ? 'none' : 'invalid');
        if ($info && $method === 'POST') {
            if (!$this->publicLimit('subact', 30)) {
                $vars['state'] = 'limit';
            } else {
                $de = I18n::lang() !== 'en';
                if (preg_match('/^(recherche|blog|outside)\|(.{0,100})$/su', (string) ($_POST['follow'] ?? ''), $m) === 1) {
                    try {
                        $subs->follow($t, $m[1], $m[2]);
                        $vars['notice'] = $de ? 'Du folgst jetzt „' . Subscriptions\Subscriptions::label($m[1], $m[2], true) . '“.' : 'You now follow “' . Subscriptions\Subscriptions::label($m[1], $m[2], false) . '”.';
                    } catch (\InvalidArgumentException) {
                        $vars['notice'] = $de ? 'Dieses Thema gibt es nicht.' : 'This topic does not exist.';
                    }
                } elseif (($_POST['do'] ?? '') === 'all' || ($_POST['do'] ?? '') === 'remove') {
                    $res = ($_POST['do'] ?? '') === 'all' ? $subs->removeAll($t) : $subs->removeSelected($t, array_map('intval', (array) ($_POST['ids'] ?? [])));
                    $vars['notice'] = $res['removed'] === 0 ? ($de ? 'Nichts ausgewählt.' : 'Nothing selected.') : ($de ? $res['removed'] . ' Abonnement(s) beendet.' : $res['removed'] . ' subscription(s) ended.');
                    if ($res['removed'] > 0 && $res['token'] === null) {
                        $vars['state'] = 'gone';
                        $info = null;
                    } elseif ($res['removed'] > 0) {
                        $t = (string) $res['token'];
                    }
                }
                $info = $info ? $subs->manage($t) : null;
                $vars['state'] = $info ? 'ready' : ($vars['state'] === 'gone' ? 'gone' : 'invalid');
            }
        }
        if ($info) {
            $followed = array_map(static fn($x) => $x['area'] . '|' . $x['topic'], $info['subs']);
            $sugg = [];
            foreach ([['blog', $this->repo->topics(I18n::lang(), '')], ['outside', $this->repo->topics(I18n::lang(), 'outside')]] as [$ak, $list]) {
                usort($list, static fn($a, $b) => (int) $b['n'] <=> (int) $a['n']);
                foreach ($list as $tp) {
                    if (!in_array($ak . '|' . $tp['name'], $followed, true)) {
                        $sugg[] = [$ak, (string) $tp['name'], Subscriptions\Subscriptions::label($ak, (string) $tp['name'], I18n::lang() !== 'en')];
                    }
                }
            }
            foreach (Subscriptions\Subscriptions::AREAS as $ak) {
                if (!in_array($ak . '|', $followed, true)) {
                    $sugg[] = [$ak, '', Subscriptions\Subscriptions::label($ak, '', I18n::lang() !== 'en')];
                }
            }
            $arts = [];
            foreach (array_slice($info['subs'], 0, 20) as $x) {
                $kind = match ($x['area']) {
                    'recherche' => 'research',
                    'outside' => 'outside',
                    default => $x['topic'] === '' ? 'blog' : '', // Themen im technischen Blog umfassen auch KI-Recherchen
                };
                if ($x['area'] === Subscriptions\Subscriptions::ARTICLE) {
                    foreach (self::AREAS as $section => $kd) {
                        $one = $this->repo->find($kd, $x['topic'], I18n::lang());
                        if ($one) {
                            $arts[$x['id']] = [['title' => (string) $one['title'], 'date' => substr((string) ($one['published_at'] ?? ''), 0, 10), 'href' => '/' . $section . '/' . $x['topic']]];
                            break;
                        }
                    }
                    continue;
                }
                $arts[$x['id']] = array_map(static fn($r) => ['title' => (string) $r['title'], 'date' => substr((string) $r['published_at'], 0, 10), 'href' => '/' . ((string) $r['kind'] === 'research' ? 'recherche' : ((string) $r['kind'] === 'outside' ? 'outside' : 'blog')) . '/' . $r['slug']], $this->repo->search(['lang' => I18n::lang(), 'kind' => $kind, 'thema' => $x['topic'], 'all' => $x['area'] === 'outside'], 5));
            }
            $vars['manage'] = $info;
            $vars['arts'] = $arts;
            $vars['token'] = '';
            $vars['suggest'] = array_slice($sugg, 0, 8);
        }
        $this->page('abonnieren', $vars);
    }

    /** Same-Origin für öffentliche Formulare: leer (kein Browser-Aufruf), die Basis-URL oder die Adresse, unter der die Seite gerade aufgerufen wird. */
    public static function sameOrigin(string $origin, ?string $host = null, ?string $fetchSite = null): bool
    {
        $fetchSite ??= (string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
        if ($fetchSite === 'same-origin' || $origin === '' || $origin === Discovery::base()) { // Sec-Fetch-Site setzt der Browser selbst, Seiten können es nicht fälschen
            return true;
        }
        $host ??= (string) ($_SERVER['HTTP_HOST'] ?? '');
        $p = parse_url($origin);
        if ($p === false || !isset($p['host']) || $host === '' || preg_match('#^[A-Za-z0-9.-]+(:\d{1,5})?$#', $host) !== 1) {
            return false; // z. B. "null" (fremde Herkunft oder Referrer-Policy no-referrer) ohne Sec-Fetch-Site
        }
        return strcasecmp($p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''), $host) === 0;
    }

    private function handle(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/') ?: '/';
        $this->securityHeaders();
        I18n::init();
        $routes = new ProtectedRoutes(dirname(__DIR__));
        if (!in_array($method, ['GET', 'HEAD'], true) && !($method === 'POST' && ProtectedRoutes::allowsPost($path)) && !self::publicWrite($method, $path) && !($method === 'OPTIONS' && str_starts_with($path, '/api/connect/'))) {
            http_response_code(405);
            header('Allow: GET, HEAD');
            return;
        }
        // Installationsmarker liegt außerhalb des Webroots (ADR Bootstrap & Setup-Wizard, Abschnitt 8).
        // Entscheidend ist der Marker, nicht die Datenbank: ein DB-Ausfall öffnet das Setup nie erneut.
        $installed = is_file(dirname(__DIR__) . '/config/installed.lock');
        if ($installed) {
            $this->autoMigrate();
        }
        try {
            if ($routes->isProtectedPath($path) && $path !== '/mcp/public') {
                $routes->dispatch($path, $method, $installed);
                return;
            }
        } catch (\Throwable $e) {
            error_log('BlogSite protected: ' . $e::class . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            http_response_code(500);
            header('Cache-Control: no-store');
            echo 'Fehler';
            return;
        }
        if (!$installed) {
            $this->noStore();
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'BlogSite ist noch nicht eingerichtet.';
            return;
        }

        try {
            $this->repo = new ArticleRepository(Db::pdo());
            $this->topics = $this->repo->topics(I18n::lang(), preg_match('#^/outside(/|$)#', $path) === 1 || ($_GET['context'] ?? $_GET['bereich'] ?? '') === 'outside' && $path === '/suche' ? 'outside' : '');
            match (true) {
                $path === '/' => $this->home(),
                $path === '/suche' => $this->home(true),
                in_array(ltrim($path, '/'), Legal::PAGES, true) => $this->legal(ltrim($path, '/')),
                $path === '/support' => $this->support('index'),
                $path === '/support/downloads' => $this->support('downloads'),
                (bool) preg_match('#^/support/([a-z0-9][a-z0-9-]{0,60})$#', $path, $m) => $this->support('page', $m[1]),
                $path === '/vorlagen' || $path === '/vorlagen/einreichen' || str_starts_with($path, '/vorlagen/') => $this->templates($path, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
                $path === '/offline' => $this->page('offline', ['title' => I18n::t('offline.title'), 'area' => '', 'type' => 'plain']),
                $path === '/sw.js' => $this->serviceWorker(),
                $path === '/api/public/search' => $this->apiSearch(),
                $path === '/api/public/index.json' => $this->apiIndex(),
                $path === '/api/public/ping' => $this->apiPing(),
                $path === '/api/public/posts' => $this->apiPosts(),
                (bool) preg_match('#^/api/public/posts/(blog|recherche|outside)/([a-z0-9][a-z0-9-]{0,118})$#', $path, $m) => $this->apiPost($m[1], $m[2]),
                (bool) preg_match('#^/api/public/posts/(blog|recherche|outside)/([a-z0-9][a-z0-9-]{0,118})/(content|outline|sources|media|version|section/[^/]{1,400})$#', $path, $m) => $this->apiPostContent($m[1], $m[2], $m[3]),
                $path === '/api/public/catalogs' || (bool) preg_match('#^/api/public/catalogs/([a-z0-9][a-z0-9._-]{0,59})/items(?:/([0-9]{1,12}))?$#', $path, $m) => $this->apiCatalogs($path, $m[1] ?? '', $m[2] ?? ''),
                $path === '/api/public/openapi.json' => $this->apiOpenApi(),
                $path === '/api/shortlinks' || (bool) preg_match('#^/api/shortlinks/[a-z0-9]{4,16}$#', $path) => $this->apiShortLinks($path, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
                $path === '/api/teilen/kurzlink' => $this->apiShareLink((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
                (bool) preg_match('#^/([a-z0-9]{8})$#', $path, $m) && ShortLinks\LocalShortLinks::routable($m[1]) => $this->shortRedirect($m[1]),
                $path === '/favoriten' => $this->page('favoriten', ['title' => I18n::t('fav.title'), 'area' => '', 'type' => 'plain', 'ctx' => []]),
                $path === '/abonnieren' || $path === '/abo/bestaetigen' || $path === '/abo/abmelden' || $path === '/abo/verwalten' => $this->subscribe($path, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
                $path === '/mcp/public' => $this->publicMcp((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
                $path === '/llms.txt' => $this->llms(),
                $path === '/entdecken' => $this->page('discover', ['title' => I18n::t('disc.title'), 'area' => '', 'type' => 'plain', 'ctx' => [], 'mcpOn' => Env::get('PUBLIC_MCP', '') === '1']),
                $path === '/robots.txt' || $path === '/sitemap.xml' || (bool) preg_match('#^(?:/(blog|recherche|outside))?/feed\.(atom|xml)$#', $path) => $this->discovery($path),
                (bool) preg_match('#^/media/([0-9a-f]{64})\.(jpg|png|webp)$#', $path, $m) => $this->media($m[1], $m[2]),
                isset(self::AREAS[ltrim($path, '/')]) => $this->list(ltrim($path, '/')),
                (bool) preg_match('#^/(blog|recherche|outside)/([a-z0-9][a-z0-9-]{0,118})$#', $path, $m) => $this->article($m[1], $m[2]),
                default => $this->notFound(),
            };
        } catch (\Throwable $e) {
            error_log('BlogSite: ' . $e::class . ' ' . $e->getMessage()); // keine Inhalte/Secrets loggen
            http_response_code(500);
            header('Cache-Control: no-store');
            echo View::render('layout', ['title' => I18n::t('err.title'), 'type' => 'plain', 'area' => '', 'ctx' => [], 'content' => '<main class="plain" id="reader"><h1 data-focus tabindex="-1">' . View::e(I18n::t('err.text')) . '</h1></main>', 'topics' => [], 'searchOpen' => false, 'searchItems' => []]);
        }
    }

    /** Fehlende Datenbankmigrationen werden nach einem Deploy automatisch eingespielt (Fehler werden nur protokolliert). */
    private function autoMigrate(): void
    {
        try {
            $n = Setup\Migrator::runIfPending(Db::pdo(), dirname(__DIR__) . '/migrations');
            if ($n) {
                error_log('BlogSite: Migrationen angewendet: ' . implode(', ', $n));
            }
        } catch (\Throwable $e) {
            error_log('BlogSite migrate: ' . $e::class);
        }
    }

    private function securityHeaders(): void
    {
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; frame-src https://www.youtube-nocookie.com https://player.vimeo.com; manifest-src 'self'; worker-src 'self'; base-uri 'none'; form-action 'self'; object-src 'none'; frame-ancestors 'none'");
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    }

    /** @param array<string,string> $f */
    private function searchL(array $f, int $limit = 100): array
    {
        return $this->repo->search($f + ['lang' => I18n::lang()], $limit);
    }

    private function noStore(): void
    {
        header('Cache-Control: no-store');
    }

    /** @return array{q:string,thema:string,bereich:string,in:string} */
    private function ctx(): array
    {
        $q = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 120));
        $thema = (string) ($_GET['thema'] ?? '');
        $known = array_column($this->topics, 'name');
        $bereich = (string) ($_GET['context'] ?? $_GET['bereich'] ?? ''); // expliziter URL-Kontext, kein Cookie/Referer (ADR-PUBLIC-001)
        $in = ($_GET['in'] ?? '') === 'suche' || isset(self::AREAS[(string) ($_GET['context'] ?? '')]) ? 'suche' : '';
        return [
            'q' => $q,
            'thema' => in_array($thema, $known, true) ? $thema : '',
            'bereich' => $in === 'suche' && isset(self::AREAS[$bereich]) ? $bereich : '', // nur im Suchkontext relevant
            'in' => $in,
        ];
    }

    /** @param array<string,string> $ctx */
    public static function query(array $ctx): string
    {
        $parts = array_filter($ctx, static fn($v) => $v !== '');
        return $parts ? '?' . http_build_query($parts) : '';
    }

    /** @param array<string,string> $ctx */
    private function items(array $rows, array $ctx): array
    {
        $out = [];
        foreach ($rows as $r) {
            $section = View::section((string) $r['kind']);
            $out[] = [
                'url' => '/' . $section . '/' . $r['slug'] . self::query($ctx),
                'path' => '/' . $section . '/' . $r['slug'],
                'title' => $r['title'],
                'summary' => $r['summary'],
                'kind' => $r['kind'],
                'lang' => $r['lang'] ?? 'de',
                'kindLabel' => View::kindLabel($r['kind']) . ($r['category'] ? ' · ' . $r['category'] : '') . (($r['lang'] ?? I18n::lang()) !== I18n::lang() ? ' · ' . strtoupper($r['lang']) : ''),
                'meta' => $r['kind'] === 'research'
                    ? ($r['checked_at'] ? I18n::t('doc.checked', ['d' => View::date($r['checked_at'] . ' 00:00:00')]) : I18n::t('doc.unchecked'))
                    : ($r['published_at'] ? I18n::t('doc.published', ['d' => View::date($r['published_at'])]) : ''),
                'test' => (bool) $r['is_test_data'],
            ];
        }
        return $out;
    }

    private function home(bool $searchOpen = false): void
    {
        $ctx = $this->ctx();
        $searchItems = [];
        if ($searchOpen) {
            $searchItems = $this->items($this->searchL(['q' => $ctx['q'], 'thema' => $ctx['thema'], 'kind' => self::AREAS[$ctx['bereich']] ?? '']), ['in' => 'suche'] + $ctx);
        }
        $shelves = [
            'blog' => $this->items($this->searchL(['kind' => 'blog'], 3), []),
            'research' => $this->items($this->searchL(['kind' => 'research'], 3), []),
        ];
        $this->page('home', ['title' => $searchOpen ? I18n::t('nav.search') : I18n::t('home.seo_title'), 'type' => 'home', 'area' => $searchOpen ? 'suche' : 'home', 'ctx' => $ctx, 'shelves' => $shelves, 'searchOpen' => $searchOpen, 'searchItems' => $searchItems, 'topics' => $this->repo->topics(I18n::lang(), '')]);
    }

    private function list(string $area): void
    {
        $ctx = $this->ctx();
        $items = $this->items($this->searchL(['q' => $ctx['q'], 'thema' => $ctx['thema'], 'kind' => self::AREAS[$area]]), $ctx);
        $this->shell(['title' => I18n::t(['blog' => 'area.blog', 'recherche' => 'area.research', 'outside' => 'area.outside'][$area]), 'area' => $area, 'ctx' => $ctx, 'items' => $items, 'article' => null]);
    }

    /** Öffentliche Bilder: nur Bilder der aktuellen Fassung veröffentlichter Artikel, unveränderlich cachebar (Inhalt ist hashbenannt). */
    private function media(string $sha, string $ext): void
    {
        $st = Db::pdo()->prepare("SELECT m.mime, m.data FROM media m JOIN articles a ON a.id = m.article_id WHERE m.sha256 = ? AND m.ext = ? AND m.is_current = 1 AND a.status = 'published' LIMIT 1");
        $st->execute([$sha, $ext]);
        $row = $st->fetch();
        if (!$row) {
            $this->notFound();
            return;
        }
        header('Content-Type: ' . $row['mime']);
        header('Cache-Control: public, max-age=86400'); // höchstens ein Tag: nach Rücknahme eines Artikels verschwindet das Bild aus Browser- und Geräte-Caches
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Content-Length: ' . strlen($row['data']));
        echo $row['data'];
    }

    private function article(string $section, string $slug): void
    {
        $ctx = $this->ctx();
        $a = $this->repo->find(self::AREAS[$section], $slug, I18n::lang());
        if (!$a) {
            foreach (self::AREAS as $other => $kind) { // verschobener Artikel: alte Adresse leitet dauerhaft zum neuen Bereich weiter
                if ($other !== $section && $this->repo->find($kind, $slug, I18n::lang())) {
                    header('Location: /' . $other . '/' . $slug, true, 301);
                    return;
                }
            }
            $this->notFound();
            return;
        }
        Usage::record('article', $section);
        $inSearch = $ctx['in'] === 'suche';
        $kind = $inSearch ? (self::AREAS[$ctx['bereich']] ?? '') : self::AREAS[$section];
        $items = $this->items($this->searchL(['q' => $ctx['q'], 'thema' => $ctx['thema'], 'kind' => $kind]), $ctx);
        $short = empty($a['is_test_data']) ? ShortLinks\ShortLinks::shorten(Db::pdo(), Discovery::abs('/' . $section . '/' . $a['slug'])) : ''; // Kurzadresse zum Teilen (ADR-PUBLIC-006); bei Problemen leer
        $this->shell(['shortUrl' => $short, 'title' => $a['title'], 'area' => $inSearch ? 'suche' : $section, 'section' => $section, 'ctx' => $ctx, 'items' => $items, 'article' => $a, 'alternates' => $a['alternates'] ?? [], 'current' => '/' . $section . '/' . $slug]);
    }

    private function legal(string $pageName): void
    {
        $this->page('legal', ['title' => View::t('footer.' . match ($pageName) { 'impressum' => 'imprint', 'datenschutz' => 'privacy', default => 'disclaimer' }), 'type' => 'plain', 'area' => '', 'ctx' => [], 'legalPage' => $pageName]);
    }

    private function support(string $mode, string $slug = ''): void
    {
        $lang = I18n::lang();
        $vars = ['title' => I18n::t('support.title'), 'type' => 'plain', 'area' => '', 'ctx' => [], 'mode' => $mode, 'entries' => Support::index($lang), 'doc' => null, 'dl' => null, 'q' => '', 'results' => null];
        if ($mode === 'page') {
            $doc = Support::page($lang, $slug);
            if ($doc === null) {
                $this->notFound();
                return;
            }
            $vars['doc'] = $doc;
            $vars['title'] = $doc['title'] . ' · ' . I18n::t('support.title');
        } elseif ($mode === 'downloads') {
            $vars['dl'] = Support::downloads();
            $vars['title'] = I18n::t('support.downloads');
        } else {
            $q = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 80));
            if ($q !== '') {
                $vars['q'] = $q;
                $vars['results'] = Support::search($lang, $q);
            }
        }
        $this->page('support', $vars);
    }

    /** Öffentliche Vorlagen (ADR-RESEARCH-008): Downloads und Einreichen ohne Anmeldung; nichts wird aktiviert oder veröffentlicht. */
    private function templates(string $path, string $method): void
    {
        $pub = new Connect\PublicTemplates(dirname(__DIR__), (string) Env::get('APP_SECRET', ''));
        $subs = new Connect\TemplateSubmissions(Db::pdo(), static fn() => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $file = static function (string $name, string $type, string $body): void {
            header('Content-Type: ' . $type);
            header('Content-Disposition: attachment; filename="' . $name . '"');
            header('Cache-Control: no-cache');
            header('X-Robots-Tag: noindex');
            echo $body;
        };
        $json = static fn(array $d): string => (string) json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $message = '';
        $ok = false;
        if ($method === 'POST') {
            $rl = new Security\RateLimiter(Db::pdo(), (string) Env::get('APP_SECRET', ''));
            $visitor = $rl->subject();
            if (!$rl->allow('templates-submit', $visitor, 5, 3600)) {
                http_response_code(429);
                $message = I18n::lang() === 'en' ? 'Too many submissions from your connection. Please try again later.' : 'Zu viele Einreichungen von deiner Verbindung. Bitte später erneut versuchen.';
            } else {
                $raw = (string) ($_POST['raw'] ?? '');
                if (isset($_FILES['datei']['tmp_name']) && is_uploaded_file((string) $_FILES['datei']['tmp_name']) && (int) ($_FILES['datei']['size'] ?? 0) <= Connect\PublicTemplates::MAX_BYTES) {
                    $raw = (string) file_get_contents((string) $_FILES['datei']['tmp_name']);
                }
                try {
                    $id = $pub->submit($subs, $raw, (string) ($_POST['t'] ?? ''), (string) ($_POST['website'] ?? ''), $visitor);
                    $ok = true;
                    $message = (I18n::lang() === 'en' ? 'Thank you. Your submission is stored and waits for review (nothing is activated or published automatically). Reference: ' : 'Danke. Deine Einreichung ist abgelegt und wartet auf Prüfung (nichts wird automatisch aktiviert oder veröffentlicht). Referenz: ') . $id;
                } catch (\InvalidArgumentException $e) {
                    http_response_code(422);
                    $message = $e->getMessage();
                }
            }
        } elseif ($path === '/vorlagen/hilfe-paket.zip') {
            $file('blogsite-llm-hilfe-paket.zip', 'application/zip', Connect\LlmKit::zip(Connect\LlmKit::files(Connect\LlmKit::live(null))));
            return;
        } elseif ($path === '/vorlagen/recherche-leer.json') {
            $file('recherche-vorlage-leer.json', 'application/json; charset=utf-8', $json(Connect\ComponentTemplate::blank()));
            return;
        } elseif ($path === '/vorlagen/catalog-leer.json') {
            $file('catalog-leer.json', 'application/json; charset=utf-8', $json(Connect\LlmKit::blankCatalog()));
            return;
        } elseif (preg_match('#^/vorlagen/catalog/([a-z0-9][a-z0-9.-]{2,59})\.json$#', $path, $m)) {
            $b = $pub->bundledJson($m[1]);
            if ($b === null) {
                $this->notFound();
                return;
            }
            $file($m[1] . '.catalog.json', 'application/json; charset=utf-8', $b);
            return;
        } elseif (preg_match('#^/vorlagen/geteilt/(\d{1,9})\.json$#', $path, $m)) {
            $r = $subs->publicGet((int) $m[1]);
            if ($r === null) {
                $this->notFound();
                return;
            }
            $file(($r['kind'] === 'catalog' ? 'catalog-' : 'recherche-') . preg_replace('/[^a-z0-9.-]/', '', (string) $r['template_id']) . '.json', 'application/json; charset=utf-8', (string) $r['payload']);
            return;
        } elseif ($path !== '/vorlagen') {
            $this->notFound();
            return;
        }
        header('Cache-Control: no-store');
        $this->page('vorlagen', ['title' => I18n::lang() === 'en' ? 'Templates' : 'Vorlagen', 'type' => 'plain', 'area' => '', 'ctx' => [], 'bundled' => $pub->bundled(), 'shared' => $subs->publicList(), 'token' => $pub->token(), 'message' => $message, 'ok' => $ok]);
    }

    /** robots.txt, Sitemap und Feeds (ADR-PUBLIC-002): aus einer gemeinsamen Projektion, mit ETag/304; keine Sprach-/Cookie-Abhängigkeit. */
    private function discovery(string $path): void
    {
        $d = new Discovery(Db::pdo());
        if ($path !== '/robots.txt' && $path !== '/sitemap.xml') {
            Usage::record('feed');
        }
        if ($path === '/robots.txt') {
            [$type, $body] = ['text/plain; charset=utf-8', $d->robots()];
        } elseif ($path === '/sitemap.xml') {
            [$type, $body] = ['application/xml; charset=utf-8', $d->sitemap()];
        } else {
            preg_match('#^(?:/(blog|recherche|outside))?/feed\.(atom|xml)$#', $path, $m);
            $area = $m[1] ?? '';
            $title = 'BlogSite' . ($area !== '' ? ' – ' . I18n::t(['blog' => 'area.blog', 'recherche' => 'area.research', 'outside' => 'area.outside'][$area]) : '');
            $rss = $m[2] === 'xml';
            [$type, $body] = [($rss ? 'application/rss+xml' : 'application/atom+xml') . '; charset=utf-8', $d->feed($area === '' ? '' : self::AREAS[$area], $rss ? 'rss' : 'atom', $path, $title)];
        }
        $etag = '"' . md5($body) . '"';
        header('Content-Type: ' . $type);
        header('Cache-Control: public, max-age=300, must-revalidate');
        header('ETag: ' . $etag);
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            return;
        }
        echo $body;
    }

    private function notFound(): void
    {
        http_response_code(404);
        $this->page('notfound', ['title' => I18n::t('nf.title'), 'type' => 'plain', 'area' => '', 'ctx' => []]);
    }

    /** @param array<string,mixed> $vars */
    private function shell(array $vars): void
    {
        $vars['type'] = 'shell';
        $vars += ['section' => $vars['area'], 'current' => ''];
        $vars['listKey'] = implode('|', [$vars['area'], $vars['ctx']['thema'], $vars['ctx']['q'], $vars['ctx']['bereich']]);
        $this->page('shell', $vars);
    }

    /** @param array<string,mixed> $vars */
    private function page(string $template, array $vars): void
    {
        // Ohne ausdrückliche Wahl (?lang= oder Cookie) erscheint die Oberfläche eines Artikels in dessen Sprache; Suchmaschinen und Erstbesucher sehen so nie fremdsprachige Oberfläche zum Text.
        $al = is_array($vars['article'] ?? null) ? (string) ($vars['article']['lang'] ?? '') : '';
        if ($al !== '' && in_array($al, I18n::enabled(), true) && !isset($_GET['lang']) && !isset($_COOKIE[I18n::COOKIE])) {
            I18n::set($al);
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-cache'); // öffentlich cachebar, aber immer revalidieren
        header('Vary: Accept-Language, Cookie');
        header('Content-Language: ' . I18n::lang());
        $vars += ['lang' => I18n::lang(), 'uri' => (string) ($_SERVER['REQUEST_URI'] ?? '/')];
        $rp = (string) (parse_url((string) $vars['uri'], PHP_URL_PATH) ?? '/');
        $searchLike = $rp === '/suche' || isset($_GET['q']) || isset($_GET['in']) || isset($_GET['context']) || isset($_GET['bereich']) || http_response_code() >= 400 || in_array($template, ['offline', 'notfound'], true);
        $vars['seo'] ??= Discovery::meta(rtrim($rp, '/') === '' ? '/' : rtrim($rp, '/'), is_array($vars['article'] ?? null) ? $vars['article'] : null, (string) ($vars['section'] ?? ''), (array) ($vars['alternates'] ?? []), $searchLike, (string) ($vars['title'] ?? 'BlogSite'));
        $vars += ['topics' => $this->topics, 'ctx' => [], 'searchOpen' => false, 'searchItems' => []];
        $vars['content'] = View::render($template, $vars);
        echo View::render('layout', $vars);
    }

    private function apiSearch(): void
    {
        $rl = new Security\RateLimiter(Db::pdo(), (string) Env::get('APP_SECRET', ''));
        if (!$rl->allow('search', $rl->subject(), 120, 60)) {
            http_response_code(429);
            header('Cache-Control: no-store');
            header('Content-Type: application/json');
            echo '{"count":0,"html":"<li class=\\"empty\\">' . View::e(I18n::t('list.rate')) . '</li>"}';
            return;
        }
        $ctx = $this->ctx();
        $bereich = (string) ($_GET['context'] ?? $_GET['bereich'] ?? '');
        $kind = isset(self::AREAS[$bereich]) ? self::AREAS[$bereich] : '';
        // Im Abschnitts-Kontext (kein in=suche) ist der Bereich durch den Abschnitt gegeben und kein Teil der Links.
        $rows = $this->searchL(['q' => $ctx['q'], 'thema' => $ctx['thema'], 'kind' => $kind]);
        $html = '';
        foreach ($this->items($rows, $ctx) as $it) {
            $html .= View::render('_hit', ['it' => $it, 'current' => '']);
        }
        if ($html === '') {
            $html = '<li class="empty">' . View::e(I18n::t('list.none')) . '</li>';
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store'); // Suchanfragen werden nie gecacht (ADR-016)
        echo json_encode(['count' => count($rows), 'html' => $html], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Kleine öffentliche Liste für die Offline-Anzeige (nur Titel und Pfade veröffentlichter Artikel). */
    /** Erreichbarkeitsprobe für den Offline-Hinweis: leer, nie gecacht (der Service Worker lässt /api unberührt). */
    /** Rate-Limit je Aufrufer; true = erlaubt, sonst ist 429 gesetzt. */
    private function publicLimit(string $name, int $limit): bool
    {
        $rl = new Security\RateLimiter(Db::pdo(), (string) Env::get('APP_SECRET', ''));
        if ($rl->allow($name, $rl->subject(), $limit, 60)) {
            return true;
        }
        http_response_code(429);
        header('Retry-After: 60');
        header('Cache-Control: no-store');
        return false;
    }

    /** Öffentliche, lesende Artikel-API (ADR-PUBLIC-003): Allowlist-Felder, begrenzte Mengen. */
    private function apiPosts(): void
    {
        if (!$this->publicLimit('pubapi', 60)) {
            return;
        }
        Usage::record('api');
        $g = static fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
        $r = (new PublicApi(Db::pdo()))->posts($g('area'), $g('lang'), $g('q'), (int) ($g('limit') ?: 20), (int) $g('offset'), $g('updated_since'), $g('cursor'));
        $this->apiJson($r + ['site' => Discovery::base()]);
    }

    /** Einheitliche JSON-Antwort der öffentlichen Lese-API: öffentlich cachebar, CORS offen, nie Cookies. */
    private function apiJson(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: ' . ($status === 200 ? 'public, max-age=60' : 'no-store'));
        header('Access-Control-Allow-Origin: *');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /** Ein Artikel der öffentlichen API mit Quellen, Themen, Autor, Version und Volltext (ADR-PUBLIC-007). */
    private function apiPost(string $area, string $slug): void
    {
        if (!$this->publicLimit('pubapi', 60)) {
            return;
        }
        Usage::record('api');
        $g = static fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
        $p = (new PublicApi(Db::pdo()))->post($area, $slug, $g('lang'), true);
        $p === null ? $this->apiJson(['error' => 'not_found'], 404) : $this->apiJson($p);
    }

    /**
     * Verlustfreier Artikelabruf per REST (ADR-PUBLIC-013): gleiche Implementierung wie Public MCP. ETag/If-None-Match (304), nur veröffentlichte Artikel.
     * content/section: ?format=markdown|text|html&cursor=&limit=&lang=
     */
    private function apiPostContent(string $area, string $slug, string $what): void
    {
        if (!$this->publicLimit('pubapi', 60)) {
            return;
        }
        Usage::record('api');
        $g = static fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
        $svc = (new PublicApi(Db::pdo()))->content();
        $r = $svc->resolve(self::AREAS[$area] ?? '', $slug, $g('lang'));
        if ($r === null) {
            $this->apiJson(['error' => 'not_found'], 404);
            return;
        }
        $sectionId = '';
        if (str_starts_with($what, 'section/')) { // Kennungen können Umlaute enthalten (Unicode-Buchstaben/Ziffern, „-“, „_“); der Pfad kommt prozentkodiert
            $sectionId = rawurldecode(substr($what, 8));
            if (preg_match('/^[\p{L}\p{N}_-]{1,80}$/u', $sectionId) !== 1) {
                $this->apiJson(['error' => 'section_not_found'], 404);
                return;
            }
        }
        $ver = $svc->version($r);
        $etag = $ver['etag'];
        if ($what === 'version' || $what === 'outline' || $what === 'sources' || $what === 'media' || ($g('cursor') === '' && in_array($what, ['content'], true))) {
            $tag = '"' . substr(hash('sha256', $etag . '|' . $what . '|' . $g('format') . '|' . $g('limit')), 0, 32) . '"';
            header('ETag: ' . $tag);
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int) strtotime((string) ($r['updated_at'] ?? 'now'))) . ' GMT');
            header('Vary: Accept-Encoding');
            if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $tag) {
                http_response_code(304);
                header('Cache-Control: public, max-age=60');
                header('Access-Control-Allow-Origin: *');
                return;
            }
        }
        try {
            $out = match (true) {
                $what === 'version' => $ver,
                $what === 'outline' => $svc->outline($r),
                $what === 'sources' => ['slug' => $r['slug'], 'sources' => $svc->sources($r)],
                $what === 'media' => ['slug' => $r['slug'], 'media' => $svc->media($r)],
                $what === 'content' => $svc->content($r, $g('format') ?: 'markdown', $g('cursor'), (int) ($g('limit') ?: Content\ArticleContentService::DEFAULT_LIMIT)),
                default => $svc->content($r, 'markdown', $g('cursor'), (int) ($g('limit') ?: Content\ArticleContentService::DEFAULT_LIMIT), $sectionId),
            };
        } catch (\InvalidArgumentException $e) {
            $this->apiJson(['error' => $e->getMessage()], $e->getMessage() === 'section_not_found' ? 404 : ($e->getMessage() === 'cursor_stale' ? 409 : 400));
            return;
        }
        $this->apiJson($out);
    }

    /** Öffentliche Catalog-Ergebnisse (ADR-PUBLIC-007): nur mit PUBLIC_CATALOGS=1, nur Ergebnisse, keine Quellen oder Verfahren. */
    private function apiCatalogs(string $path, string $key, string $id): void
    {
        if (Env::get('PUBLIC_CATALOGS', '') !== '1') {
            $this->apiJson(['error' => 'not_found'], 404);
            return;
        }
        if (!$this->publicLimit('pubapi', 60)) {
            return;
        }
        Usage::record('api');
        $c = new PublicCatalog(Db::pdo());
        $g = static fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
        if ($key === '') {
            $this->apiJson(['catalogs' => $c->catalogs()]);
            return;
        }
        $r = $id !== '' ? $c->get($key, (int) $id) : $c->items($key, $g('q'), $g('classification'), $g('updated_since'), $g('cursor'), (int) ($g('limit') ?: 20));
        $r === null ? $this->apiJson(['error' => 'not_found'], 404) : $this->apiJson($r);
    }

    /** OpenAPI-Beschreibung der öffentlichen Lese-API (handgepflegt, ohne Abhängigkeiten). */
    private function apiOpenApi(): void
    {
        $f = dirname(__DIR__) . '/src/schemas/public-api.openapi.json';
        $doc = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        if (!is_array($doc)) {
            $this->apiJson(['error' => 'not_found'], 404);
            return;
        }
        $doc['servers'] = [['url' => Discovery::base()]];
        $this->apiJson($doc);
    }

    /**
     * Kurzlink für geteilte Abschnitte und Zitate (ADR-PUBLIC-006): nur Adressen veröffentlichter Artikel dieser Seite, optional mit Textfragment (#:~:text=…).
     * Gespeichert wird nur diese Adresse (inklusive des ausgewählten Textfragments), keine IP und kein Nutzerbezug.
     */
    private function apiShareLink(string $method): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        $fail = static function (int $st, string $e): void {
            http_response_code($st);
            echo json_encode(['error' => $e]);
        };
        if ($method !== 'POST' || !self::sameOrigin((string) ($_SERVER['HTTP_ORIGIN'] ?? ''))) {
            $fail($method !== 'POST' ? 405 : 403, 'not_allowed');
            return;
        }
        if (!$this->publicLimit('sharelink', 30) || !(new Security\RateLimiter(Db::pdo(), (string) Env::get('APP_SECRET', '')))->allow('sharelink-all', 'all', 600, 60)) { // je Aufrufer und insgesamt (schützt die Tabelle vor Massenanlage)
            echo json_encode(['error' => 'rate_limited']);
            return;
        }
        $j = json_decode((string) file_get_contents('php://input', false, null, 0, 4000), true);
        $url = is_array($j) && is_string($j['url'] ?? null) ? $j['url'] : '';
        $base = Discovery::base();
        $frag = '[A-Za-z0-9%._~!*()\'-]{1,900}';
        if ($base === '' || !str_starts_with($url, $base . '/')
            || preg_match('#^/(blog|outside|recherche)/([a-z0-9][a-z0-9-]{0,120})(\#:~:text=' . $frag . '(,' . $frag . ')?)?$#', substr($url, strlen($base)), $m) !== 1) {
            $fail(422, 'invalid_url');
            return;
        }
        $this->repo = new ArticleRepository(Db::pdo());
        $a = $this->repo->find(self::AREAS[$m[1]], $m[2], I18n::lang()) ?: $this->repo->find(self::AREAS[$m[1]], $m[2], 'de');
        $svc = $a && empty($a['is_test_data']) ? ShortLinks\ShortLinks::provider(Db::pdo()) : null;
        if (!$a || $svc === null) {
            $fail($a ? 503 : 404, $a ? 'unavailable' : 'not_found');
            return;
        }
        try {
            echo json_encode(['short' => $svc->create($url)['short']]);
        } catch (\Throwable) {
            $fail(503, 'unavailable');
        }
    }

    /** Kurz-URL-API (ADR-PUBLIC-006, docs/API-SHORTLINKS.md): nur mit Bearer-Schlüssel, nie mit Cookies, ohne CORS. */
    private function apiShortLinks(string $path, string $method): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        if (!$this->publicLimit('shortapi', 120)) {
            echo json_encode(['error' => 'rate_limited', 'message' => 'Zu viele Anfragen.']);
            return;
        }
        $base = rtrim((string) (Env::get('SHORTLINK_BASE_URL', '') ?: Discovery::base()), '/');
        [$st, $out] = (new ShortLinks\ShortLinkApi(Db::pdo(), $base))->handle($method, $path, (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), (string) file_get_contents('php://input', false, null, 0, ShortLinks\ShortLinkApi::MAX_BODY + 1));
        http_response_code($st);
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Weiterleitung einer Kurzadresse (302, nicht zwischenspeichern, kein Referrer an das Ziel). */
    private function shortRedirect(string $code): void
    {
        if (!$this->publicLimit('shortgo', 300)) {
            return;
        }
        $target = (new ShortLinks\LocalShortLinks(Db::pdo(), Discovery::base()))->resolve($code);
        if ($target === null) {
            $this->notFound();
            return;
        }
        header('Location: ' . $target, true, 302);
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
    }

    /** Abonnieren per E-Mail (ADR-PUBLIC-007): Double-Opt-in, Abmeldung per Link; Feeds ohne personenbezogene Daten. */
    /** @return list<string> gültige Abo-Bereiche; ohne Angabe (Formular) alle vorgewählt */
    private static function pickAreas(mixed $v, bool $all = true): array
    {
        $l = array_values(array_intersect(Subscriptions\Subscriptions::AREAS, array_map('strval', (array) $v)));
        return $l === [] && $all ? Subscriptions\Subscriptions::AREAS : $l;
    }

    /** @return list<array{0:string,1:string}> Themen aus "blog|Cloud"-Werten (Prüfung gegen die Themenliste erfolgt beim Speichern) */
    private static function pickTopics(mixed $v): array
    {
        $out = [];
        foreach (array_slice((array) $v, 0, 20) as $t) {
            if (is_string($t) && preg_match('/^(blog|outside)\|(.{1,100})$/su', $t, $m) === 1) {
                $out[] = [$m[1], $m[2]];
            }
        }
        return $out;
    }

    private function subscribe(string $path, string $method): void
    {
        $subs = Subscriptions\Subscriptions::fromEnv(Db::pdo());
        $vars = ['title' => I18n::t('sub.title'), 'area' => '', 'type' => 'plain', 'ctx' => [], 'mailOn' => $subs !== null, 'state' => '', 'email' => $method === 'POST' ? mb_substr((string) ($_POST['email'] ?? ''), 0, 190) : '', 'subAreas' => isset($_GET['thema']) && $method === 'GET' ? [] : self::pickAreas($_POST['areas'] ?? ($_POST['area'] ?? ($_GET['area'] ?? null))), 'subTopics' => $method === 'GET' ? (isset($_GET['thema']) ? [(($_GET['area'] ?? '') === 'outside' ? 'outside' : 'blog') . '|' . mb_substr((string) $_GET['thema'], 0, 100)] : []) : array_map(static fn($t) => $t[0] . '|' . $t[1], self::pickTopics($_POST['topics'] ?? null)), 'topicsTech' => array_column($this->repo->topics(I18n::lang(), ''), 'name'), 'topicsOut' => array_column($this->repo->topics(I18n::lang(), 'outside'), 'name'), 'token' => '', 'mode' => in_array($path, ['/abo/abmelden', '/abo/verwalten'], true) ? 'manage' : ($path === '/abo/bestaetigen' ? 'confirm' : 'form'), 'manage' => null, 'suggest' => [], 'notice' => ''];
        $slug = (string) ($_GET['artikel'] ?? '');
        if ($method === 'GET' && preg_match('/^[a-z0-9][a-z0-9-]{0,120}$/', $slug) === 1) { // vom Artikel aus: dessen Bereich/Themen vorwählen
            foreach (self::AREAS as $section => $kind) {
                $art = $this->repo->find($kind, $slug, I18n::lang());
                if ($art) {
                    $vars['subTopics'] = []; // vom Artikel aus ist nur dieser Artikel vorgewählt, nie Bereich oder Thema
                    $vars['subAreas'] = [];
                    $vars['fromArticle'] = ['title' => (string) $art['title'], 'slug' => $slug, 'area' => Subscriptions\Subscriptions::areaName($section, I18n::lang() !== 'en')];
                    break;
                }
            }
        }
        header('Referrer-Policy: ' . ($vars['mode'] === 'form' ? 'same-origin' : 'no-referrer')); // Formularseite: Origin bleibt für den Same-Origin-Test erhalten; Token-Seiten geben nie einen Referrer ab
        $mode = $vars['mode'];
        if ($mode === 'manage') {
            $this->manageSubscriptions($subs, $vars, $method);
            return;
        }
        if ($mode !== 'form') {
            $t = (string) ($method === 'POST' ? ($_POST['t'] ?? '') : ($_GET['t'] ?? ''));
            $vars['token'] = preg_match('/^\d{1,9}\.[0-9a-f]{48}$/', $t) ? $t : '';
            $info = $subs && $vars['token'] !== '' ? $subs->byToken($vars['token']) : null;
            $vars['state'] = $info ? 'ready' : 'invalid';
            if ($method === 'POST' && $info && $this->publicLimit('subact', 20)) {
                $ok = $subs->confirm($vars['token']);
                $vars['state'] = $ok ? 'done' : 'invalid';
            }
        } elseif ($method === 'POST' && ($_POST['do'] ?? '') === 'unsub') {
            if (!$subs || !$this->publicLimit('subunsub', 6)) {
                $vars['state'] = $subs ? 'limit' : 'off';
            } else {
                try {
                    $subs->requestUnsubscribe((string) ($_POST['email'] ?? ''), I18n::lang());
                    $vars['state'] = 'unsub-sent';
                } catch (\InvalidArgumentException) {
                    http_response_code(422);
                    $vars['state'] = 'invalid';
                }
            }
        } elseif ($method === 'POST') {
            if (!self::sameOrigin((string) ($_SERVER['HTTP_ORIGIN'] ?? ''))) {
                http_response_code(403);
                $vars['state'] = 'origin';
            } elseif (!$this->publicLimit('subnew', 6)) {
                $vars['state'] = 'limit'; // publicLimit setzt 429
            } elseif (!$subs || trim((string) ($_POST['website'] ?? '')) !== '') {
                $vars['state'] = !$subs ? 'off' : 'sent'; // Honeypot: Bots bekommen dieselbe Antwort
            } else {
                try {
                    $from = (string) ($_POST['from'] ?? ''); // Artikel, von dem aus abonniert wurde: nur der Titel erscheint als Zusammenfassung in der Bestätigungsmail
                    $fromTitle = null;
                    $fromArea = null;
                    if (preg_match('/^[a-z0-9][a-z0-9-]{0,120}$/', $from) === 1) {
                        foreach (self::AREAS as $section => $kind) {
                            $fa = $this->repo->find($kind, $from, I18n::lang());
                            if ($fa) {
                                $fromTitle = (string) $fa['title'];
                                $fromArea = $section;
                                break;
                            }
                        }
                    }
                    if ($fromArea !== null) {
                        $vars['fromArticle'] = ['title' => (string) $fromTitle, 'slug' => $from, 'area' => ''];
                    }
                    $pickedAreas = self::pickAreas($_POST['areas'] ?? ($_POST['area'] ?? null), false);
                    $pickedTopics = self::pickTopics($_POST['topics'] ?? null);
                    $onlyArticle = $fromArea !== null && (isset($_POST['only_article']) || ($pickedAreas === [] && $pickedTopics === [])); // vom Artikel aus genügt die Adresse: ohne weitere Auswahl gilt nur dieser Artikel
                    $subs->subscribeSelection((string) ($_POST['email'] ?? ''), $pickedAreas, $pickedTopics, I18n::lang(), $fromTitle, $onlyArticle ? $from : null);
                    $vars['state'] = 'sent';
                } catch (\InvalidArgumentException $e) {
                    http_response_code(422);
                    $vars['state'] = $e->getCode() === Subscriptions\Subscriptions::E_NONE ? 'invalid-none' : 'invalid-email';
                    error_log('BlogSite subscribe: ' . $vars['state']);
                }
            }
        }
        header('Cache-Control: no-store');
        $this->page('abonnieren', $vars);
    }

    private function llms(): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: public, max-age=300');
        $b = Discovery::base();
        echo "# " . (Env::get('SITE_TITLE', '') ?: 'BlogSite') . "\n\n> Öffentliche Artikel (Blog, Recherche, Outside). Nur veröffentlichte Inhalte.\n\n- Feed: $b/feed.atom\n- Sitemap: $b/sitemap.xml\n- API: $b/api/public/posts\n- Einzelartikel: $b/api/public/posts/{area}/{slug}\n- OpenAPI: $b/api/public/openapi.json\n- MCP (read-only, POST, JSON-RPC): $b/mcp/public\n- Limit: 60 Aufrufe pro Minute\n- Hinweise: $b/entdecken\n";
    }

    /** Öffentlicher read-only MCP (ADR-PUBLIC-003): standardmäßig aus, stateless, kein Login, nur POST. */
    private function publicMcp(string $method): void
    {
        header('Cache-Control: no-store');
        if (Env::get('PUBLIC_MCP', '') !== '1') {
            http_response_code(404);
            return;
        }
        if ($method !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            return;
        }
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && $origin !== Discovery::base()) {
            http_response_code(403); // Browser-Seiten fremder Herkunft (DNS-Rebinding) nicht bedienen
            return;
        }
        if (!$this->publicLimit('pubmcp', max(1, min(600, (int) Env::get('PUBLIC_MCP_RATE', '') ?: 60)))) {
            return;
        }
        Usage::record('mcp');
        [$status, $out] = (new PublicMcp(new PublicApi(Db::pdo()), Env::get('PUBLIC_CATALOGS', '') === '1' ? new PublicCatalog(Db::pdo()) : null, ['tools' => Env::get('PUBLIC_MCP_TOOLS', ''), 'areas' => Env::get('PUBLIC_MCP_AREAS', ''), 'max_limit' => Env::get('PUBLIC_MCP_MAX_LIMIT', '')]))->handle((string) file_get_contents('php://input', false, null, 0, PublicMcp::MAX_BODY + 1));
        http_response_code($status);
        if ($out !== null) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
    }

    private function apiPing(): void
    {
        http_response_code(204);
        header('Cache-Control: no-store');
    }

    private function apiIndex(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-cache');
        echo json_encode(['items' => array_map(static fn($i) => ['path' => $i['path'], 'title' => $i['title'], 'kind' => $i['kind']], $this->items($this->searchL([], 500), []))], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function serviceWorker(): void
    {
        $root = dirname(__DIR__);
        $assets = [];
        foreach (glob($root . '/public/assets/{css,js,icons}/*', GLOB_BRACE) ?: [] as $f) {
            $assets[] = substr($f, strlen($root . '/public'));
        }
        sort($assets);
        $precache = array_merge(['/offline', '/manifest.webmanifest'], array_map(static fn($p) => str_replace('\\', '/', $p), $assets));
        $version = substr(md5(implode('|', array_map(static fn($p) => $p . filemtime($root . '/public' . $p) . filesize($root . '/public' . $p), $assets)) . filemtime($root . '/templates/sw.js')), 0, 12);
        $js = str_replace(['__VERSION__', '__PRECACHE__'], [$version, json_encode($precache, JSON_UNESCAPED_SLASHES)], (string) file_get_contents($root . '/templates/sw.js'));
        header('Content-Type: text/javascript; charset=utf-8');
        header('Cache-Control: no-cache');
        header('Service-Worker-Allowed: /');
        echo $js;
    }
}
