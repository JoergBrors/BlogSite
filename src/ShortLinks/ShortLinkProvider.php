<?php

declare(strict_types=1);

namespace BlogSite\ShortLinks;

/**
 * Austauschbarer Kurz-URL-Dienst (ADR-PUBLIC-005). Interne Aufrufer (Artikel, E-Mail) nutzen nur diese Schnittstelle;
 * die lokale Umsetzung und die HTTP-Umsetzung sprechen denselben Vertrag wie die öffentliche API (docs/API-SHORTLINKS.md).
 */
interface ShortLinkProvider
{
    /**
     * @param array{code?:string,expiresAt?:string} $opts
     * @return array{code:string,short:string,url:string,created:bool}
     * @throws \InvalidArgumentException bei ungültigem Ziel oder Code
     */
    public function create(string $url, array $opts = []): array;

    /** @return ?string Ziel-URL, null wenn unbekannt, abgelaufen oder deaktiviert */
    public function resolve(string $code): ?string;
}
