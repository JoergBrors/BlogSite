<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

/**
 * Prüft Bilder vor der Veröffentlichung: Typ per Inhalt (nicht per Dateiname), Größe, Abmessungen, Dekodierbarkeit
 * und Freiheit von Metadaten (EXIF, XMP, IPTC, Textchunks). Die Autoren-App bereinigt lokal; dies ist die serverseitige Gegenprobe.
 * SVG und animierte Formate werden bewusst nicht angenommen.
 */
final class MediaValidator
{
    public const MAX_BYTES = 3 * 1024 * 1024;
    public const MAX_DIM = 4096;
    private const TYPES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    /** @return array{ext:string,mime:string,width:int,height:int} @throws DraftRejected */
    public static function inspect(string $b): array
    {
        $n = strlen($b);
        if ($n < 24 || $n > self::MAX_BYTES) {
            throw new DraftRejected('Bild ungültig oder zu groß (max. 3 MB).');
        }
        if (str_starts_with($b, "\xFF\xD8\xFF")) {
            $ext = 'jpg';
            self::scanJpeg($b);
        } elseif (str_starts_with($b, "\x89PNG\r\n\x1A\n")) {
            $ext = 'png';
            self::scanPng($b);
        } elseif (str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP') {
            $ext = 'webp';
            self::scanWebp($b);
        } else {
            throw new DraftRejected('Bildformat nicht erlaubt (nur JPEG, PNG, WebP).');
        }
        $info = @getimagesizefromstring($b);
        if (!$info || ($info['mime'] ?? '') !== self::TYPES[$ext]) {
            throw new DraftRejected('Bild beschädigt oder Typ passt nicht zum Inhalt.');
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w < 1 || $h < 1 || $w > self::MAX_DIM || $h > self::MAX_DIM) {
            throw new DraftRejected('Bildabmessungen ungültig (max. ' . self::MAX_DIM . ' px).');
        }
        if (function_exists('imagecreatefromstring') && @imagecreatefromstring($b) === false) {
            throw new DraftRejected('Bild lässt sich nicht dekodieren.');
        }
        return ['ext' => $ext, 'mime' => self::TYPES[$ext], 'width' => $w, 'height' => $h];
    }

    private static function scanJpeg(string $b): void
    {
        $i = 2;
        $n = strlen($b);
        while ($i + 4 <= $n) {
            if ($b[$i] !== "\xFF") {
                throw new DraftRejected('JPEG-Struktur ungültig.');
            }
            $m = ord($b[$i + 1]);
            if ($m === 0xFF) {
                $i++;
                continue;
            }
            if ($m === 0xDA) {
                return; // ab hier nur noch Bilddaten
            }
            if ($m === 0xE1 || $m === 0xED || $m === 0xFE || ($m >= 0xEB && $m <= 0xEF && $m !== 0xEE)) {
                throw new DraftRejected('Das Bild enthält Metadaten (EXIF/XMP/IPTC/Kommentar). Bitte in der Autoren-App bereinigen.');
            }
            $len = (ord($b[$i + 2]) << 8) | ord($b[$i + 3]);
            if ($len < 2) {
                throw new DraftRejected('JPEG-Struktur ungültig.');
            }
            $i += 2 + $len;
        }
        throw new DraftRejected('JPEG-Struktur ungültig.');
    }

    private static function scanPng(string $b): void
    {
        $i = 8;
        $n = strlen($b);
        $iend = false;
        while ($i + 12 <= $n) {
            $len = unpack('N', substr($b, $i, 4))[1];
            $type = substr($b, $i + 4, 4);
            if (in_array($type, ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'], true)) {
                throw new DraftRejected('Das Bild enthält Metadaten. Bitte in der Autoren-App bereinigen.');
            }
            if ($type === 'IEND') {
                $iend = true;
                break;
            }
            $i += 12 + $len;
        }
        if (!$iend) {
            throw new DraftRejected('PNG-Struktur ungültig.');
        }
    }

    private static function scanWebp(string $b): void
    {
        $n = strlen($b);
        if (unpack('V', substr($b, 4, 4))[1] + 8 > $n) {
            throw new DraftRejected('WebP-Struktur ungültig.');
        }
        $i = 12;
        while ($i + 8 <= $n) {
            $type = substr($b, $i, 4);
            $len = unpack('V', substr($b, $i + 4, 4))[1];
            if ($type === 'EXIF' || $type === 'XMP ') {
                throw new DraftRejected('Das Bild enthält Metadaten. Bitte in der Autoren-App bereinigen.');
            }
            if ($type === 'ANIM' || $type === 'ANMF') {
                throw new DraftRejected('Animierte Bilder werden nicht angenommen.');
            }
            $i += 8 + $len + ($len & 1);
        }
    }
}
