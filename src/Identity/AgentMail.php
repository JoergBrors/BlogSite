<?php
declare(strict_types=1);

namespace BlogSite\Identity;

/** Sicherheitsnachrichten für Agent-Benutzer (ADR-INFRA-007), deutsch und englisch. Enthalten nie Passwörter. */
final class AgentMail
{
    public const TYPES = ['invite', 'login_code', 'reset', 'password_changed', 'locked', 'security_alert'];

    /** @param array<string,string> $v @return array{subject:string,body:string} */
    public static function render(string $type, string $lang, array $v): array
    {
        $de = $lang !== 'en';
        $name = $v['name'] ?? '';
        $link = $v['link'] ?? '';
        $code = $v['code'] ?? '';
        $minutes = $v['minutes'] ?? '5';
        $sig = $de ? "\n\nWenn du das nicht warst, ignoriere diese Nachricht und informiere die Administration.\nBlogSite" : "\n\nIf this was not you, ignore this message and tell your administrator.\nBlogSite";
        $t = match ($type) {
            'invite' => $de
                ? ['BlogSite Agent: Einladung', "Hallo $name,\n\nDu wurdest für die BlogSite-Agent-Oberfläche eingeladen. Vergib dein Passwort (mindestens 12 Zeichen) über diesen Link:\n$link\n\nDer Link gilt 72 Stunden und nur einmal."]
                : ['BlogSite Agent: invitation', "Hello $name,\n\nYou have been invited to the BlogSite agent interface. Set your password (at least 12 characters) with this link:\n$link\n\nThe link is valid for 72 hours and works once."],
            'login_code' => $de
                ? ['BlogSite Agent: Sicherheitscode', "Dein Sicherheitscode: $code\n\nEr gilt $minutes Minuten und nur einmal. Gib ihn niemandem weiter."]
                : ['BlogSite Agent: security code', "Your security code: $code\n\nIt is valid for $minutes minutes and works once. Do not share it."],
            'reset' => $de
                ? ['BlogSite Agent: Passwort zurücksetzen', "Hallo $name,\n\nüber diesen Link kannst du ein neues Passwort vergeben:\n$link\n\nDer Link gilt 60 Minuten und nur einmal."]
                : ['BlogSite Agent: reset password', "Hello $name,\n\nuse this link to choose a new password:\n$link\n\nThe link is valid for 60 minutes and works once."],
            'password_changed' => $de
                ? ['BlogSite Agent: Passwort geändert', "Hallo $name,\n\ndein Passwort wurde geändert. Alle bestehenden Sitzungen wurden beendet."]
                : ['BlogSite Agent: password changed', "Hello $name,\n\nyour password was changed. All existing sessions were ended."],
            'locked' => $de
                ? ['BlogSite Agent: Konto gesperrt', "Hallo $name,\n\ndein Konto wurde gesperrt. Wende dich an die Administration."]
                : ['BlogSite Agent: account locked', "Hello $name,\n\nyour account was locked. Contact your administrator."],
            default => $de
                ? ['BlogSite Agent: Sicherheitswarnung', "Hallo $name,\n\nauf deinem Konto gab es ein sicherheitsrelevantes Ereignis."]
                : ['BlogSite Agent: security alert', "Hello $name,\n\nthere was a security-relevant event on your account."],
        };
        return ['subject' => $t[0], 'body' => $t[1] . ($type === 'login_code' || $type === 'invite' || $type === 'reset' ? '' : '') . $sig];
    }
}
