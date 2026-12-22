<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

use PDO;

/**
 * Speichert ausschließlich age-Chiffrate unter neutralen IDs (SEC-04). Der Server entschlüsselt nie und kennt weder Titel noch Inhalt.
 */
final class DraftRepository
{
    public const MAX_BYTES = 12 * 1024 * 1024; // Text plus bis zu 8 MB Medien (Base64) im Chiffrat; unter max_allowed_packet (16 MB)
    public const MAX_PER_USER = 200;
    private const MAGIC = "age-encryption.org/v1\n";

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Akzeptiert nur binäre age-Dateien (Header-Prüfung); Klartext und ASCII-Armor werden abgewiesen. */
    public static function isAge(string $bytes): bool
    {
        return strlen($bytes) > strlen(self::MAGIC) + 32 && str_starts_with($bytes, self::MAGIC);
    }

    /** @return array{id:string,version:int,created:bool} @throws DraftRejected */
    public function save(string $authorOid, ?string $id, string $bytes): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new DraftRejected('Datei zu groß (max. 12 MB).');
        }
        if (!self::isAge($bytes)) {
            throw new DraftRejected('Nur mit age verschlüsselte Dateien werden angenommen.');
        }
        $hash = hash('sha256', $bytes);
        $this->pdo->beginTransaction();
        try {
            $row = $id !== null ? $this->find($id, $authorOid, true) : null;
            if ($row) {
                if ($row['status'] !== 'DRAFT') {
                    throw new DraftRejected('Dieser Entwurf ist nicht mehr im Status Entwurf und kann nicht überschrieben werden.');
                }
                $v = (int) $row['version_no'] + 1;
                $this->pdo->prepare('UPDATE drafts SET ciphertext = ?, body_plain = NULL, is_plain = 0, cipher_sha256 = ?, version_no = ? WHERE id = ? AND author_oid = ?')->execute([$bytes, $hash, $v, $id, $authorOid]);
                $this->pdo->commit();
                return ['id' => $id, 'version' => $v, 'created' => false];
            }
            if ($id !== null && $this->exists($id)) {
                throw new DraftRejected('Diese ID gehört nicht zu deinen Entwürfen.'); // keine Auskunft über fremde IDs hinaus
            }
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM drafts WHERE author_oid = ?');
            $count->execute([$authorOid]);
            if ((int) $count->fetchColumn() >= self::MAX_PER_USER) {
                throw new DraftRejected('Maximale Anzahl Entwürfe erreicht.');
            }
            $new = $id ?? self::newId();
            $this->pdo->prepare('INSERT INTO drafts (id, author_oid, ciphertext, cipher_sha256) VALUES (?,?,?,?)')->execute([$new, $authorOid, $bytes, $hash]);
            $this->pdo->commit();
            return ['id' => $new, 'version' => 1, 'created' => true];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Klartext-Entwurf (nur wenn die Richtlinie es erlaubt, ADR-CONNECT-015): Markdown oder Paket (.json) mit Frontmatter.
     * Die Prüfsumme berechnet der Server selbst. @return array{id:string,version:int,created:bool} @throws DraftRejected
     */
    public function savePlain(string $authorOid, ?string $id, string $text): array
    {
        $text = Manifest::canonical($text);
        $hash = Publishing::packageHash($text);
        $this->pdo->beginTransaction();
        try {
            $row = $id !== null ? $this->find($id, $authorOid, true) : null;
            if ($row) {
                if ($row['status'] !== 'DRAFT') {
                    throw new DraftRejected('Dieser Entwurf ist nicht mehr im Status Entwurf und kann nicht überschrieben werden.');
                }
                $v = (int) $row['version_no'] + 1;
                $this->pdo->prepare("UPDATE drafts SET ciphertext = '', body_plain = ?, is_plain = 1, cipher_sha256 = ?, version_no = ? WHERE id = ? AND author_oid = ?")->execute([$text, $hash, $v, $id, $authorOid]);
                $this->pdo->commit();
                return ['id' => $id, 'version' => $v, 'created' => false];
            }
            if ($id !== null && $this->exists($id)) {
                throw new DraftRejected('Diese ID gehört nicht zu deinen Entwürfen.');
            }
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM drafts WHERE author_oid = ?');
            $count->execute([$authorOid]);
            if ((int) $count->fetchColumn() >= self::MAX_PER_USER) {
                throw new DraftRejected('Maximale Anzahl Entwürfe erreicht.');
            }
            $new = $id ?? self::newId();
            $this->pdo->prepare("INSERT INTO drafts (id, author_oid, ciphertext, body_plain, is_plain, cipher_sha256) VALUES (?,?,'',?,1,?)")->execute([$new, $authorOid, $text, $hash]);
            $this->pdo->commit();
            return ['id' => $new, 'version' => 1, 'created' => true];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Bearbeitung eines fremden Klartext-Entwurfs (Administrator/Reviewer oder zugewiesen, Rechte prüft Access). Der Bearbeiter wird
     * als Mitwirkender vermerkt und darf die Fassung danach nicht selbst freigeben (Vier-Augen-Prinzip).
     * @return array{id:string,version:int} @throws DraftRejected
     */
    public function editPlainAs(string $id, string $editorOid, string $text): array
    {
        $text = Manifest::canonical($text);
        $hash = Publishing::packageHash($text);
        $this->pdo->beginTransaction();
        try {
            $s = $this->pdo->prepare('SELECT author_oid, status, version_no, is_plain, editor_oids FROM drafts WHERE id = ? FOR UPDATE');
            $s->execute([$id]);
            $row = $s->fetch();
            if (!$row || (int) $row['is_plain'] !== 1 || $row['status'] !== 'DRAFT') {
                throw new DraftRejected('Entwurf nicht gefunden oder nicht mehr bearbeitbar (nur Klartext im Status Entwurf).');
            }
            $eds = array_values(array_filter(explode(',', (string) $row['editor_oids'])));
            if (!hash_equals((string) $row['author_oid'], $editorOid) && !in_array($editorOid, $eds, true)) {
                $eds[] = $editorOid;
            }
            $v = (int) $row['version_no'] + 1;
            $this->pdo->prepare('UPDATE drafts SET body_plain = ?, cipher_sha256 = ?, version_no = ?, editor_oids = ? WHERE id = ?')->execute([$text, $hash, $v, substr(implode(',', $eds), 0, 1000), $id]);
            $this->pdo->commit();
            return ['id' => $id, 'version' => $v];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string,mixed>|null ein Entwurf unabhängig vom Besitzer (nur nach Rechteprüfung verwenden) */
    public function findAny(string $id): ?array
    {
        if (!self::validId($id)) {
            return null;
        }
        $s = $this->pdo->prepare('SELECT id, author_oid, status, version_no, is_plain, cipher_sha256, body_plain FROM drafts WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /** @return list<array{id:string,status:string,version_no:int,size:int,updated_at:string}> */
    public function listFor(string $authorOid): array
    {
        $s = $this->pdo->prepare('SELECT id, status, version_no, is_plain, LENGTH(COALESCE(body_plain, ciphertext)) AS size, updated_at FROM drafts WHERE author_oid = ? ORDER BY updated_at DESC');
        $s->execute([$authorOid]);
        return $s->fetchAll();
    }

    /** @return array<string,mixed>|null nur eigene Entwürfe */
    public function find(string $id, string $authorOid, bool $lock = false): ?array
    {
        if (!self::validId($id)) {
            return null;
        }
        $s = $this->pdo->prepare('SELECT id, author_oid, status, version_no, is_plain, cipher_sha256' . ($lock ? '' : ', ciphertext, body_plain') . ' FROM drafts WHERE id = ? AND author_oid = ?' . ($lock ? ' FOR UPDATE' : ''));
        $s->execute([$id, $authorOid]);
        return $s->fetch() ?: null;
    }

    public function delete(string $id, string $authorOid): bool
    {
        if (!self::validId($id)) {
            return false;
        }
        $s = $this->pdo->prepare("DELETE FROM drafts WHERE id = ? AND author_oid = ? AND status = 'DRAFT'");
        $s->execute([$id, $authorOid]);
        return $s->rowCount() === 1;
    }

    public static function validId(string $id): bool
    {
        return (bool) preg_match('/^[0-9A-Z]{26}$/', $id);
    }

    public static function newId(): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $out = '';
        foreach (str_split(random_bytes(26)) as $b) {
            $out .= $alphabet[ord($b) & 31];
        }
        return $out;
    }

    private function exists(string $id): bool
    {
        $s = $this->pdo->prepare('SELECT 1 FROM drafts WHERE id = ?');
        $s->execute([$id]);
        return (bool) $s->fetchColumn();
    }
}
