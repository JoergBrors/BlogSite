<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

use BlogSite\Auth\Identity;
use BlogSite\Markdown;
use PDO;

/**
 * Freigabe und Veröffentlichung privater Entwürfe (SEC-09, IAM-006).
 * Der Server sieht Chiffrate nur als Bytes. Prüfung und Freigabe beziehen sich auf den Hash des kanonischen Manifests,
 * den Autor und Reviewer lokal berechnen; Klartext erreicht den Host erst mit dem Veröffentlichungspaket des Publishers,
 * dessen Hash exakt dem freigegebenen Hash entsprechen muss. Jede Zustandsänderung ist ein bedingtes UPDATE in einer Transaktion.
 */
final class Publishing
{
    public const MAX_PACKAGE = 12 * 1024 * 1024; // bis zu 8 MB Medien als Base64 plus Text (unter dem MariaDB-Standard max_allowed_packet von 16 MB)

    public function __construct(private readonly PDO $pdo, private readonly Workflow $workflow)
    {
    }

    /** Autor reicht die aktuelle Version zur Prüfung ein und nennt den lokal berechneten Hash. */
    public function submit(Identity $actor, string $id, string $hash): void
    {
        $hash = strtolower(trim($hash));
        $this->transition($id, function (array $row) use ($actor, &$hash) {
            if ((int) $row['is_plain'] === 1) {
                $hash = (string) $row['cipher_sha256']; // Klartext-Entwurf: der Server kennt den Text und berechnet die Prüfsumme selbst
            }
            if (!Manifest::validHash($hash)) {
                throw new DraftRejected('Prüfsumme ungültig (64 Hex-Zeichen aus der Autoren-App).');
            }
            $this->ownerOnly($row, $actor);
            $this->workflow->submitForReview($this->version($row), $actor);
            return ['status' => 'IN_REVIEW', 'manifest_hash' => $hash, 'submitted_version' => $row['version_no'], 'approved_hash' => null, 'approved_by' => null, 'approved_version' => null];
        }, 'DRAFT', 'draft.submit', $actor);
    }

    /** Reviewer bestätigt, dass die von ihm lokal entschlüsselte Fassung denselben Hash hat. */
    public function approve(Identity $actor, string $id, string $claimedHash): void
    {
        $claimed = strtolower(trim($claimedHash));
        $this->transition($id, function (array $row) use ($actor, $claimed) {
            $v = $this->version($row);
            $next = $this->workflow->approve($v, $actor, $this->scopedReviewer($actor, $row)); // Rolle oder Zuweisung, Zustand, Vier-Augen-Prinzip (auch frühere Bearbeiter)
            if (!Manifest::validHash($claimed) || !hash_equals((string) $row['manifest_hash'], $claimed)) {
                throw new WorkflowDenied('Die Prüfsumme stimmt nicht mit der eingereichten Fassung überein.');
            }
            return ['status' => $next->status->value, 'approved_hash' => $next->approvedHash, 'approved_by' => $next->approvedBy, 'approved_version' => $row['version_no']];
        }, 'IN_REVIEW', 'draft.approve', $actor);
    }

    public function reject(Identity $actor, string $id): void
    {
        $this->transition($id, function (array $row) use ($actor) {
            $this->workflow->reject($this->version($row), $actor, $this->scopedReviewer($actor, $row));
            return ['status' => 'DRAFT', 'manifest_hash' => null, 'approved_hash' => null, 'approved_by' => null, 'approved_version' => null];
        }, 'IN_REVIEW', 'draft.reject', $actor);
    }

    /** Autor zieht eine eingereichte oder freigegebene Fassung zurück; die Freigabe erlischt. */
    public function withdraw(Identity $actor, string $id): void
    {
        $this->transition($id, function (array $row) use ($actor) {
            $this->ownerOnly($row, $actor);
            if (!$actor->can('content.edit')) {
                throw new WorkflowDenied('Berechtigung fehlt.');
            }
            return ['status' => 'DRAFT', 'manifest_hash' => null, 'approved_hash' => null, 'approved_by' => null, 'approved_version' => null];
        }, ['IN_REVIEW', 'APPROVED'], 'draft.withdraw', $actor);
    }

    /** Autor beginnt eine neue Fassung eines veröffentlichten Artikels; die öffentliche Fassung bleibt bis zur nächsten Veröffentlichung unverändert. */
    public function newVersion(Identity $actor, string $id): void
    {
        $this->transition($id, function (array $row) use ($actor) {
            $this->ownerOnly($row, $actor);
            if (!$actor->can('content.edit')) {
                throw new WorkflowDenied('Berechtigung fehlt.');
            }
            return ['status' => 'DRAFT', 'manifest_hash' => null, 'approved_hash' => null, 'approved_by' => null, 'approved_version' => null];
        }, 'PUBLISHED', 'draft.newversion', $actor);
    }

    /** Prüfsumme eines Pakets (Markdown oder Bundle) – identisch zu publish(). @throws DraftRejected */
    public static function packageHash(string $package): string
    {
        if ($package === '' || strlen($package) > self::MAX_PACKAGE || !mb_check_encoding($package, 'UTF-8')) {
            throw new DraftRejected('Text ungültig (UTF-8, höchstens 12 MB).');
        }
        $markdown = $package;
        $media = [];
        if (Bundle::isBundle($package)) {
            $b = Bundle::parse($package);
            $markdown = $b['markdown'];
            $media = $b['media'];
        } elseif (Bundle::imagePaths($package) !== []) {
            throw new DraftRejected('Bilder sind nur in einem Paket mit Medien erlaubt (keine externen Bilder).');
        }
        Frontmatter::validatePublic(Frontmatter::parse($markdown)['meta']);
        return Manifest::hashWithMedia($markdown, $media);
    }

    /** Klartext-Entwurf (Richtlinie 'publish' = Klartext): veröffentlicht den gespeicherten Text, kein Paket-Upload nötig. @return array{slug:string,kind:string} */
    public function publishStored(Identity $actor, string $id): array
    {
        if (!DraftRepository::validId($id)) {
            throw new DraftRejected('Entwurf nicht gefunden.');
        }
        $s = $this->pdo->prepare('SELECT body_plain FROM drafts WHERE id = ? AND is_plain = 1');
        $s->execute([$id]);
        $body = $s->fetchColumn();
        if ($body === false || $body === null) {
            throw new DraftRejected('Dieser Entwurf ist verschlüsselt: bitte das Veröffentlichungspaket hochladen.');
        }
        return $this->publish($actor, $id, (string) $body);
    }

    /** Klartext zur Prüfung im Browser (nur Reviewer, nur eingereichte Klartext-Entwürfe anderer Autoren). @return array{id:string,version_no:int,manifest_hash:string,text:string}|null */
    public function reviewPlain(Identity $actor, string $id): ?array
    {
        if (!DraftRepository::validId($id) || !(new Access($this->pdo))->canReviewDraft($actor, $id)) {
            return null;
        }
        $s = $this->pdo->prepare("SELECT id, version_no, manifest_hash, body_plain FROM drafts WHERE id = ? AND status = 'IN_REVIEW' AND is_plain = 1 AND (author_oid <> ? OR 1 = ?)");
        $s->execute([$id, $actor->oid, $this->workflow->singlePerson() ? 1 : 0]);
        $r = $s->fetch();
        return $r ? ['id' => (string) $r['id'], 'version_no' => (int) $r['version_no'], 'manifest_hash' => (string) $r['manifest_hash'], 'text' => DraftMedia::split((string) $r['body_plain'])['markdown'], 'images' => array_keys(DraftMedia::split((string) $r['body_plain'])['media'])] : null;
    }

    /**
     * Publisher lädt das Veröffentlichungspaket (Klartext) hoch. Erst jetzt entsteht eine öffentliche Fassung.
     * @return array{slug:string,kind:string}
     */
    public function publish(Identity $actor, string $id, string $package): array
    {
        if (strlen($package) > self::MAX_PACKAGE || $package === '' || !mb_check_encoding($package, 'UTF-8')) {
            throw new DraftRejected('Paket ungültig (UTF-8, höchstens 12 MB).');
        }
        $media = [];
        $markdown = $package;
        if (Bundle::isBundle($package)) {
            $b = Bundle::parse($package);
            $markdown = $b['markdown'];
            $media = $b['media'];
        } elseif (Bundle::imagePaths($package) !== []) {
            throw new DraftRejected('Bilder sind nur in einem Paket mit Medien erlaubt (keine externen Bilder).');
        }
        $parsed = Frontmatter::parse($markdown);
        $pub = Frontmatter::validatePublic($parsed['meta']);
        $manifestHash = Manifest::hashWithMedia($markdown, $media);
        $result = ['slug' => $pub['slug'], 'kind' => $pub['kind']];
        $this->transition($id, function (array $row) use ($actor, $markdown, $media, $manifestHash, $pub, $parsed) {
            $v = $this->version($row);
            $this->workflow->publish($v, $actor); // Rolle Publisher, Zustand APPROVED, Freigabe == Inhalt
            if (!hash_equals((string) $row['approved_hash'], $manifestHash)) {
                throw new WorkflowDenied('Das Paket entspricht nicht der freigegebenen Fassung (Prüfsumme weicht ab).');
            }
            if ((int) $row['approved_version'] !== (int) $row['version_no']) {
                throw new WorkflowDenied('Die Freigabe gilt nicht für die aktuelle Version.');
            }
            $articleId = $this->upsertArticle($row, $pub, $parsed['body'], $media);
            $this->storeMedia($articleId, $media);
            $this->pdo->prepare('UPDATE article_versions SET is_current = 0 WHERE article_id = ?')->execute([$articleId]);
            $this->pdo->prepare('INSERT INTO article_versions (article_id, version_no, manifest_hash, body_md, approved_hash, approved_by, published_by, published_at, is_current) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(),1)')
                ->execute([$articleId, $this->nextVersionNo($articleId), $row['approved_hash'], Manifest::canonical($markdown), $row['approved_hash'], $row['approved_by'], $actor->oid]);
            return ['status' => 'PUBLISHED', 'published_article_id' => $articleId, 'published_by' => $actor->oid];
        }, 'APPROVED', 'draft.publish', $actor);
        return $result;
    }

    /**
     * Veröffentlicht den Klartext eines öffentlichen MCP-Ergebnisses nach ausdrücklicher menschlicher Freigabe (ADR-CONNECT-014).
     * Nur die Rolle Publisher; der Text wurde nie als privater Entwurf geführt. Der Artikel wird als KI-gestützt gekennzeichnet.
     * @param ?int $existingArticleId bei einer Überarbeitung der veröffentlichte Artikel, sonst null (neuer Artikel)
     * @return array{slug:string,article_id:int,version:int}
     */
    /** @param list<array<string,mixed>> $media geprüfte Bilder im Paketformat (Bundle::parse), z. B. aus MCP-Uploads */
    public function publishPlain(Identity $actor, string $markdown, ?int $existingArticleId, array $media = [], bool $takeover = false): array
    {
        if (!$actor->can('publish') || in_array(\BlogSite\Auth\Authorization::AGENT, $actor->roles, true)) {
            throw new WorkflowDenied('Veröffentlichen darf nur die Rolle Publisher.');
        }
        if (strlen($markdown) > self::MAX_PACKAGE || $markdown === '' || !mb_check_encoding($markdown, 'UTF-8') || array_diff(Bundle::imagePaths($markdown), array_column($media, 'path')) !== [] || array_diff(array_column($media, 'path'), Bundle::imagePaths($markdown)) !== []) {
            throw new DraftRejected('Text ungültig (UTF-8, Bilder nur aus freigegebenen Uploads, höchstens 12 MB).');
        }
        $parsed = Frontmatter::parse($markdown);
        $pub = Frontmatter::validatePublic($parsed['meta']);
        $pub['ai'] = true; // KI-Texte sind immer gekennzeichnet
        $hash = Manifest::hashWithMedia($markdown, $media);
        $this->pdo->beginTransaction();
        try {
            if ($existingArticleId !== null) {
                $a = $this->pdo->prepare('SELECT status FROM articles WHERE id = ? FOR UPDATE');
                $a->execute([$existingArticleId]);
                $st = $a->fetchColumn();
                if ($st === false || ($st !== 'published' && !$takeover)) { // $takeover: bewusste Übernahme/Überschreiben (archivierter oder vorhandener Artikel), Historie bleibt in article_versions
                    throw new DraftRejected('Der zu überarbeitende Artikel ist nicht (mehr) veröffentlicht.');
                }
            }
            $articleId = $this->upsertArticle(['published_article_id' => $existingArticleId, 'author_oid' => $actor->oid], $pub, $parsed['body'], $media);
            $this->storeMedia($articleId, $media);
            $n = $this->pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM article_versions WHERE article_id = ?');
            $n->execute([$articleId]);
            $version = (int) $n->fetchColumn();
            $this->pdo->prepare('UPDATE article_versions SET is_current = 0 WHERE article_id = ?')->execute([$articleId]);
            $this->pdo->prepare('INSERT INTO article_versions (article_id, version_no, manifest_hash, body_md, approved_hash, approved_by, published_by, published_at, is_current) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(),1)')
                ->execute([$articleId, $version, $hash, Manifest::canonical($markdown), $hash, $actor->oid, $actor->oid]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return ['slug' => $pub['slug'], 'article_id' => $articleId, 'version' => $version];
    }

    /** @return list<array<string,mixed>> veröffentlichte Artikel mit ihren Versionen (neueste zuerst) */
    public function articleVersions(Identity $actor): array
    {
        if (!$actor->can('publish')) {
            throw new WorkflowDenied('Berechtigung fehlt.');
        }
        return $this->pdo->query("SELECT a.id AS article_id, a.slug, a.title, a.status, v.version_no, v.restored_from, v.published_at, v.is_current FROM articles a JOIN article_versions v ON v.article_id = a.id WHERE a.status = 'published' ORDER BY a.id, v.id DESC")->fetchAll();
    }

    /**
     * Stellt eine frühere, bereits geprüfte und veröffentlichte Fassung wieder her (USG-007, SEC-T16). Der Inhalt ist exakt der damals freigegebene
     * (gleicher Manifest-Hash), deshalb braucht es keine neue Freigabe – aber die Publisher-Rolle. Archivierte Artikel bleiben archiviert.
     */
    /** Nächste Versionsnummer des Artikels (Verlauf wächst auch durch Wiederherstellungen; die Entwurfsnummer kann kollidieren). */
    private function nextVersionNo(int $articleId): int
    {
        $n = $this->pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM article_versions WHERE article_id = ?');
        $n->execute([$articleId]);
        return (int) $n->fetchColumn();
    }

    /** @return int Nummer der neu angelegten Version (die Wiederherstellung ersetzt nichts, sie ergänzt den Verlauf) */
    public function restoreVersion(Identity $actor, int $articleId, int $versionNo): int
    {
        if (!$actor->can('publish') || in_array(\BlogSite\Auth\Authorization::AGENT, $actor->roles, true)) {
            throw new WorkflowDenied('Berechtigung fehlt.');
        }
        $this->pdo->beginTransaction();
        try {
            $a = $this->pdo->prepare('SELECT id, status FROM articles WHERE id = ? FOR UPDATE');
            $a->execute([$articleId]);
            $art = $a->fetch();
            if (!$art || $art['status'] !== 'published') {
                throw new DraftRejected('Nur veröffentlichte Artikel können wiederhergestellt werden.');
            }
            $v = $this->pdo->prepare('SELECT id, body_md, manifest_hash, approved_hash, approved_by, is_current FROM article_versions WHERE article_id = ? AND version_no = ?');
            $v->execute([$articleId, $versionNo]);
            $ver = $v->fetch();
            if (!$ver) {
                throw new DraftRejected('Version nicht gefunden.');
            }
            $cur = $this->pdo->prepare('SELECT manifest_hash FROM article_versions WHERE article_id = ? AND is_current = 1');
            $cur->execute([$articleId]);
            if ((int) $ver['is_current'] === 1 || hash_equals((string) $cur->fetchColumn(), (string) $ver['manifest_hash'])) {
                throw new DraftRejected('Der aktuelle Stand entspricht bereits dieser Version.');
            }
            $parsed = Frontmatter::parse($ver['body_md']);
            $pub = Frontmatter::validatePublic($parsed['meta']);
            $k = $this->pdo->prepare('SELECT kind FROM articles WHERE id = ?');
            $k->execute([$articleId]);
            $pub['kind'] = (string) $k->fetchColumn(); // ein verschobener Artikel bleibt im aktuellen Bereich
            $paths = Bundle::imagePaths($ver['body_md']);
            $media = [];
            foreach ($paths as $path) {
                $m = $this->pdo->prepare('SELECT sha256, ext, mime, width, height, alt, caption, creator, license, source FROM media WHERE article_id = ? AND sha256 = ? AND ext = ?');
                preg_match('#^media/([0-9a-f]{64})\.(jpg|png|webp)$#', $path, $x);
                $m->execute([$articleId, $x[1] ?? '', $x[2] ?? '']);
                $row = $m->fetch();
                if (!$row) {
                    throw new DraftRejected('Ein Bild dieser Version ist nicht mehr gespeichert.');
                }
                $media[] = ['path' => $path] + $row;
            }
            $this->upsertArticle(['published_article_id' => $articleId], $pub, $parsed['body'], $media);
            $this->pdo->prepare('UPDATE media SET is_current = 0 WHERE article_id = ?')->execute([$articleId]);
            foreach ($media as $m) {
                $this->pdo->prepare('UPDATE media SET is_current = 1 WHERE article_id = ? AND sha256 = ?')->execute([$articleId, $m['sha256']]);
            }
            $n = $this->pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM article_versions WHERE article_id = ?');
            $n->execute([$articleId]);
            $new = (int) $n->fetchColumn();
            $this->pdo->prepare('UPDATE article_versions SET is_current = 0 WHERE article_id = ?')->execute([$articleId]);
            // Neue Version mit dem damals freigegebenen Inhalt (gleiche Prüfsumme); restored_from macht die Wiederherstellung kenntlich
            $this->pdo->prepare('INSERT INTO article_versions (article_id, version_no, manifest_hash, body_md, approved_hash, approved_by, published_by, published_at, is_current, restored_from) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(),1,?)')
                ->execute([$articleId, $new, $ver['manifest_hash'], $ver['body_md'], $ver['approved_hash'], $ver['approved_by'], $actor->oid, $versionNo]);
            $this->pdo->commit();
            return $new;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Verschiebt einen veröffentlichten Artikel zwischen technischem Blog, Recherche und persönlichem Blog (Outside). Versionen bleiben unverändert. */
    public function moveArticle(Identity $actor, int $articleId, string $area): void
    {
        if (!$actor->can('publish') || in_array(\BlogSite\Auth\Authorization::AGENT, $actor->roles, true)) {
            throw new WorkflowDenied('Berechtigung fehlt.');
        }
        if (!Areas::valid($area)) {
            throw new DraftRejected('Bereich unbekannt.');
        }
        $u = $this->pdo->prepare("UPDATE articles SET kind = ? WHERE id = ? AND status = 'published' AND kind <> ?");
        $u->execute([Areas::kind($area), $articleId, Areas::kind($area)]);
        if ($u->rowCount() !== 1) {
            throw new DraftRejected('Der Artikel ist nicht veröffentlicht oder liegt bereits in diesem Bereich.');
        }
    }

    /** Artikel archivieren (aus der öffentlichen Seite nehmen) oder aus dem Archiv zurückholen; Versionen bleiben erhalten. */
    public function setArticleArchived(Identity $actor, int $articleId, bool $archived): void
    {
        if (!$actor->can('publish') || in_array(\BlogSite\Auth\Authorization::AGENT, $actor->roles, true)) {
            throw new WorkflowDenied('Berechtigung fehlt.');
        }
        $this->pdo->beginTransaction();
        try {
            $u = $this->pdo->prepare('UPDATE articles SET status = ? WHERE id = ? AND status = ?');
            $u->execute([$archived ? 'archived' : 'published', $articleId, $archived ? 'published' : 'archived']);
            if ($u->rowCount() !== 1) {
                throw new DraftRejected($archived ? 'Nur veröffentlichte Artikel können archiviert werden.' : 'Der Artikel ist nicht archiviert.');
            }
            $arch = new Archive($this->pdo);
            $archived ? $arch->archiveArticle($articleId, $actor->oid) : $arch->restoreArticle($articleId);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function archive(Identity $actor, string $id): void
    {
        $this->transition($id, function (array $row) use ($actor) {
            $this->workflow->archive($this->version($row), $actor);
            $arch = new Archive($this->pdo);
            if ($row['published_article_id'] !== null) {
                $this->pdo->prepare("UPDATE articles SET status = 'archived' WHERE id = ? AND status = 'published'")->execute([$row['published_article_id']]);
                $arch->archiveArticle((int) $row['published_article_id'], $actor->oid);
            }
            $d = $this->pdo->prepare('SELECT body_plain, ciphertext FROM drafts WHERE id = ?');
            $d->execute([$row['id']]);
            $dr = $d->fetch();
            $arch->archiveDraft((string) $row['id'], $actor->oid, $dr['body_plain'] ?? null, (string) ($dr['ciphertext'] ?? ''));
            return ['status' => 'ARCHIVED', 'body_plain' => null, 'ciphertext' => ''];
        }, 'PUBLISHED', 'draft.archive', $actor);
    }

    /** @return list<array<string,mixed>> eingereichte Entwürfe anderer Autoren (ohne Chiffrat) */
    public function reviewQueue(Identity $actor): array
    {
        if (in_array(\BlogSite\Auth\Authorization::AGENT, $actor->roles, true)) {
            throw new WorkflowDenied('Berechtigung fehlt.');
        }
        // Mit Prüfrecht (Reviewer, Administrator): alle eingereichten Entwürfe anderer; sonst nur die, bei denen man als Prüfer zugewiesen ist.
        if ($actor->can('review.perform')) {
            $s = $this->pdo->prepare("SELECT id, author_oid, version_no, manifest_hash, is_plain, LENGTH(COALESCE(body_plain, ciphertext)) AS size, updated_at FROM drafts WHERE status = 'IN_REVIEW' AND (author_oid <> ? OR 1 = ?) ORDER BY updated_at");
            $s->execute([$actor->oid, $this->workflow->singlePerson() ? 1 : 0]);
        } else {
            $s = $this->pdo->prepare("SELECT id, author_oid, version_no, manifest_hash, is_plain, LENGTH(COALESCE(body_plain, ciphertext)) AS size, updated_at FROM drafts WHERE status = 'IN_REVIEW' AND (author_oid <> ? OR 1 = ?) AND id IN (SELECT ref FROM editorial_assignments WHERE kind = 'draft' AND user_oid = ? AND role = 'review') ORDER BY updated_at");
            $s->execute([$actor->oid, $this->workflow->singlePerson() ? 1 : 0, $actor->oid]);
        }
        return $s->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function publishQueue(Identity $actor): array
    {
        if (!$actor->can('publish')) {
            throw new WorkflowDenied('Berechtigung fehlt.');
        }
        return $this->pdo->query("SELECT id, version_no, approved_hash, status, is_plain, published_article_id, updated_at FROM drafts WHERE status IN ('APPROVED','PUBLISHED') ORDER BY updated_at")->fetchAll();
    }

    /** Chiffrat zur lokalen Prüfung: nur für Reviewer, nur eingereichte Entwürfe anderer Autoren. */
    public function reviewCiphertext(Identity $actor, string $id): ?string
    {
        if (!DraftRepository::validId($id) || !(new Access($this->pdo))->canReviewDraft($actor, $id)) {
            return null;
        }
        $s = $this->pdo->prepare("SELECT ciphertext FROM drafts WHERE id = ? AND status = 'IN_REVIEW' AND is_plain = 0 AND (author_oid <> ? OR 1 = ?)");
        $s->execute([$id, $actor->oid, $this->workflow->singlePerson() ? 1 : 0]);
        $c = $s->fetchColumn();
        return $c === false ? null : (string) $c;
    }

    /* ---------------- intern ---------------- */

    /**
     * @param callable(array<string,mixed>):array<string,mixed> $apply liefert die zu setzenden Spalten oder wirft
     * @param string|list<string> $from erlaubte Ausgangszustände
     */
    private function transition(string $id, callable $apply, string|array $from, string $auditType, Identity $actor): void
    {
        if (!DraftRepository::validId($id)) {
            throw new DraftRejected('Entwurf nicht gefunden.');
        }
        $from = (array) $from;
        $this->pdo->beginTransaction();
        try {
            $s = $this->pdo->prepare('SELECT id, author_oid, status, version_no, is_plain, editor_oids, cipher_sha256, manifest_hash, approved_hash, approved_by, approved_version, published_article_id FROM drafts WHERE id = ? FOR UPDATE');
            $s->execute([$id]);
            $row = $s->fetch();
            if (!$row) {
                throw new DraftRejected('Entwurf nicht gefunden.');
            }
            if (!in_array($row['status'], $from, true)) {
                throw new WorkflowDenied('Ungültiger Zustand: ' . $row['status'] . '.');
            }
            $set = $apply($row);
            $cols = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($set)));
            $u = $this->pdo->prepare("UPDATE drafts SET $cols WHERE id = ? AND status = ? AND version_no = ?");
            $u->execute([...array_values($set), $id, $row['status'], $row['version_no']]);
            if ($u->rowCount() !== 1) {
                throw new WorkflowDenied('Der Entwurf wurde zwischenzeitlich geändert.');
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string,mixed> $row */
    private function version(array $row): Version
    {
        return new Version(Status::from((string) $row['status']), (string) ($row['manifest_hash'] ?? ''), array_values(array_filter(array_merge([(string) $row['author_oid']], explode(',', (string) ($row['editor_oids'] ?? ''))))), $row['approved_hash'] ?? null, $row['approved_by'] ?? null);
    }

    /** @param array<string,mixed> $row */
    private function ownerOnly(array $row, Identity $actor): void
    {
        if (!hash_equals((string) $row['author_oid'], $actor->oid) && !Access::global($actor)) {
            throw new DraftRejected('Entwurf nicht gefunden.'); // keine Auskunft über fremde Entwürfe
        }
    }

    /** Prüft der Akteur nur dank Zuweisung (ohne globales Prüfrecht)? @param array<string,mixed> $row */
    private function scopedReviewer(Identity $actor, array $row): bool
    {
        return !$actor->can('review.perform') && (new Access($this->pdo))->assigned('draft', (string) $row['id'], $actor->oid, 'review');
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $pub */
    /** @param list<array<string,mixed>> $media Nur Bilder der aktuellen Fassung werden ausgeliefert. */
    private function storeMedia(int $articleId, array $media): void
    {
        $this->pdo->prepare('UPDATE media SET is_current = 0 WHERE article_id = ?')->execute([$articleId]);
        $ins = $this->pdo->prepare('INSERT INTO media (article_id, sha256, ext, mime, width, height, size_bytes, data, alt, caption, creator, license, source, is_current) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1)
            ON DUPLICATE KEY UPDATE alt = VALUES(alt), caption = VALUES(caption), creator = VALUES(creator), license = VALUES(license), source = VALUES(source), is_current = 1');
        foreach ($media as $m) {
            $ins->execute([$articleId, $m['sha256'], $m['ext'], $m['mime'], $m['width'], $m['height'], strlen($m['bytes']), $m['bytes'], $m['alt'], $m['caption'], $m['creator'], $m['license'], $m['source']]);
        }
    }

    private function upsertArticle(array $row, array $pub, string $body, array $media = []): int
    {
        $html = VideoRenderer::apply(MediaRenderer::apply(Markdown::toHtml($body), $media));
        $text = Markdown::toText($html);
        $existing = $row['published_article_id'] !== null ? (int) $row['published_article_id'] : null;
        $clash = $this->pdo->prepare('SELECT id FROM articles WHERE lang = ? AND slug = ?');
        $clash->execute([$pub['lang'], $pub['slug']]);
        $other = $clash->fetchColumn();
        if ($other !== false && (int) $other !== $existing) {
            throw new DraftRejected('Dieser Slug wird in dieser Sprache bereits von einem anderen Artikel verwendet.');
        }
        $category = $pub['topics'][0] ?? '';
        $args = [$pub['slug'], $pub['lang'], $pub['translation'] !== '' ? $pub['translation'] : null, $pub['kind'], $pub['title'], $pub['summary'], $category, $body, $html, $text, $pub['ai'] ? 1 : 0];
        if ($existing !== null) {
            $this->pdo->prepare("UPDATE articles SET slug=?, lang=?, translation_group=?, kind=?, title=?, summary=?, category=?, body_md=?, body_html=?, body_text=?, ai_assisted=?, checked_at=UTC_DATE(), published_at=UTC_TIMESTAMP(), status='published', is_test_data=0 WHERE id=?")->execute([...$args, $existing]);
            $id = $existing;
        } else {
            $this->pdo->prepare("INSERT INTO articles (slug, lang, translation_group, kind, title, summary, category, body_md, body_html, body_text, ai_assisted, checked_at, published_at, status, is_test_data, owner_oid) VALUES (?,?,?,?,?,?,?,?,?,?,?,UTC_DATE(),UTC_TIMESTAMP(),'published',0,?)")->execute([...$args, $row['author_oid'] ?? null]);
            $id = (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare('DELETE FROM article_topics WHERE article_id = ?')->execute([$id]);
        foreach ($pub['topics'] as $t) {
            $this->pdo->prepare('INSERT IGNORE INTO topics (name) VALUES (?)')->execute([$t]);
            $this->pdo->prepare('INSERT INTO article_topics (article_id, topic_id) SELECT ?, id FROM topics WHERE name = ?')->execute([$id, $t]);
        }
        $this->pdo->prepare('DELETE FROM article_sources WHERE article_id = ?')->execute([$id]);
        foreach ($pub['sources'] as $i => $src) {
            $this->pdo->prepare('INSERT INTO article_sources (article_id, position, title, url) VALUES (?,?,?,?)')->execute([$id, $i, $src['title'], $src['url']]);
        }
        return $id;
    }
}
