<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/** Liefert Access-Tokens für ausgehende Aufrufe (App-Token mit Zertifikat oder delegiertes Token per Refresh-Token). */
interface TokenSource
{
    public function token(string $scope): string;
}
