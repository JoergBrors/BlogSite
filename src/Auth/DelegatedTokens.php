<?php
declare(strict_types=1);

namespace BlogSite\Auth;

/** Access-Token per gespeichertem Refresh-Token. Ein rotiertes Refresh-Token wird sofort über $persist gespeichert (wie die Datenbankzugangsdaten in config/.env). */
final class DelegatedTokens implements TokenSource
{
    private ?array $cache = null;

    /** @param \Closure():string $refreshToken @param \Closure(string):void $persist */
    public function __construct(private readonly DelegatedMailAuth $auth, private readonly \Closure $refreshToken, private readonly \Closure $persist)
    {
    }

    public function token(string $scope): string
    {
        if ($this->cache && $this->cache['until'] > time() + 60) {
            return $this->cache['token'];
        }
        $rt = ($this->refreshToken)();
        if ($rt === '') {
            throw new OidcException('Kein Refresh-Token gespeichert – bitte unter Einstellungen mit Microsoft anmelden');
        }
        $r = $this->auth->refresh($rt);
        if ($r['refresh_token'] !== null && $r['refresh_token'] !== $rt) {
            ($this->persist)($r['refresh_token']);
        }
        $this->cache = ['token' => $r['access_token'], 'until' => time() + $r['expires_in']];
        return $r['access_token'];
    }
}
