<?php
declare(strict_types=1);

namespace BlogSite\Admin;

use BlogSite\Setup\{CertificateGenerator, ConfigWriter};

/**
 * Zertifikate der Anmelde-App (entra) und der Mailversand-App (mail) erzeugen und erneuern – wie im Setup (RSA 3072, SHA-256).
 * Ablauf bei Erneuerung (kein Aussperren): neues Zertifikat erzeugen (liegt als „neu“ bereit) → öffentliches .cer herunterladen und in Entra
 * hochladen → aktivieren (Pfade wechseln) → altes Zertifikat später entfernen. Der private Schlüssel verlässt den Server nie.
 */
final class CertManager
{
    public const WHICH = ['entra', 'mail', 'azure'];

    public function __construct(private readonly ConfigWriter $writer, private readonly string $configDir, private readonly string $publicDir, private readonly ?string $opensslConf = null)
    {
    }

    private static function k(string $which, string $part, bool $next = false): string
    {
        return strtoupper($which) . '_' . $part . ($next ? '_NEXT' : '');
    }

    /** @return array{active:?string,next:?string} Zertifikatspfade (.crt) aus der Datei-Konfiguration */
    public function state(string $which): array
    {
        $c = $this->writer->read();
        return ['active' => ($c[self::k($which, 'CERT_PATH')] ?? '') ?: null, 'next' => ($c[self::k($which, 'CERT_PATH', true)] ?? '') ?: null];
    }

    /**
     * Erzeugt ein Zertifikat. Gibt es noch keins, wird es sofort aktiv; sonst liegt es als „neu“ bereit (aktivieren nach Upload in Entra).
     * @return array{activated:bool,thumbprint:string,validTo:int}
     * @throws \RuntimeException
     */
    public function generate(string $which, int $days = 365): array
    {
        $this->assert($which);
        $g = new CertificateGenerator();
        $cert = $g->generate('BlogSite ' . ucfirst($which) . ' ' . gmdate('Y-m-d'), $days, 3072, $this->opensslConf);
        $dir = $this->configDir . '/certs';
        $base = 'blogsite-' . $which . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $g->store($cert, $dir, $this->publicDir, $base);
        $st = $this->state($which);
        $vals = [];
        $activated = false;
        $paths = [self::k($which, 'CERT_PATH') => "$dir/$base.crt", self::k($which, 'KEY_PATH') => "$dir/$base.key"];
        if ($st['active'] === null || !is_file($st['active'])) {
            $vals = $paths + ($which === 'entra' ? ['ENTRA_CERT_THUMBPRINT' => $cert['thumbprintSha1']] : []);
            $activated = true;
        } else {
            foreach ($paths as $k => $v) {
                $vals[$k . '_NEXT'] = $v;
            }
        }
        \BlogSite\Setup\ConfigGuard::ensure($this->configDir);
        $this->writer->merge($vals);
        return ['activated' => $activated, 'thumbprint' => $cert['thumbprintSha1'], 'validTo' => $cert['validTo']];
    }

    /** Wechselt auf das bereitliegende neue Zertifikat. @throws \InvalidArgumentException */
    public function activate(string $which): void
    {
        $this->assert($which);
        $c = $this->writer->read();
        $cert = $c[self::k($which, 'CERT_PATH', true)] ?? '';
        $key = $c[self::k($which, 'KEY_PATH', true)] ?? '';
        if ($cert === '' || $key === '' || !is_file($cert) || !is_file($key) || CertFiles::publicInfo($cert) === null) {
            throw new \InvalidArgumentException('Es liegt kein neues Zertifikat bereit.');
        }
        $info = CertFiles::publicInfo($cert);
        $vals = [self::k($which, 'CERT_PATH') => $cert, self::k($which, 'KEY_PATH') => $key, self::k($which, 'CERT_PATH', true) => '', self::k($which, 'KEY_PATH', true) => ''];
        if ($which === 'entra') {
            $vals['ENTRA_CERT_THUMBPRINT'] = $info['sha1'];
        }
        $this->writer->merge($vals);
    }

    /** Verwirft ein bereitliegendes neues Zertifikat (Dateien werden mit bereinigt). */
    public function discardNext(string $which): void
    {
        $this->assert($which);
        $this->writer->merge([self::k($which, 'CERT_PATH', true) => '', self::k($which, 'KEY_PATH', true) => '']);
        $this->cleanup($which);
    }

    /** Löscht alte Zertifikatsdateien dieser App, die weder aktiv noch „neu“ sind. @return int Anzahl gelöschter Dateien */
    public function cleanup(string $which): int
    {
        $this->assert($which);
        $st = $this->writer->read();
        $keep = [];
        foreach (['CERT_PATH', 'KEY_PATH'] as $p) {
            foreach ([false, true] as $n) {
                $v = $st[self::k($which, $p, $n)] ?? '';
                if ($v !== '') {
                    $keep[preg_replace('/\.(crt|key|cer)$/', '', $v)] = true;
                }
            }
        }
        $n = 0;
        foreach (array_merge(...array_map(fn($e) => glob($this->configDir . '/certs/blogsite-' . $which . '-*.' . $e) ?: [], ['crt', 'key', 'cer'])) as $f) {
            if (!isset($keep[preg_replace('/\.(crt|key|cer)$/', '', $f)]) && @unlink($f)) {
                $n++;
            }
        }
        return $n;
    }

    private function assert(string $which): void
    {
        if (!in_array($which, self::WHICH, true)) {
            throw new \InvalidArgumentException('Unbekanntes Zertifikat.');
        }
    }
}
