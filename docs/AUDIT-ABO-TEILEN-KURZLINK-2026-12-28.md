# Audit: Abonnieren, Teilen, Kurzlinks (2026-12-28)

Geprüft: `Subscriptions`, `App::subscribe`/`manageSubscriptions`/`apiShareLink`, Kurzlink-Dienst und -Verwaltung, Rate-Limiter, Mail-Versand. Ende-zu-Ende gegen eine lokale Kopie mit MariaDB 12.3 und Mail-Fänger (Anmelden, Bestätigen, Verwaltungsmail, Folgen, Entfolgen, Alles beenden).

## Behoben
| # | Befund | Wirkung | Behebung |
|---|--------|---------|----------|
| 1 | Formularseite sendete `Referrer-Policy: no-referrer`; der Browser schickt dann `Origin: null`, der Same-Origin-Test lehnte jede Anmeldung ab | Abo-Formular ging nie | Same-Origin akzeptiert `Sec-Fetch-Site: same-origin` und die aufgerufene Adresse (jedes Schema); Formularseite nutzt `same-origin`, Token-Seiten bleiben `no-referrer`; eigene Meldung statt „Too many requests“ |
| 2 | Abmelde-Anforderung schickte eine Mail je Abonnement (bis 20) | Mailflut, unübersichtlich | eine Mail mit der Liste und einem Knopf „Abonnements verwalten“ |
| 3 | Abmeldelink löschte nur ein Abonnement | Nutzer musste mehrfach abmelden | `/abo/verwalten`: alle Abonnements der Adresse, Auswahl oder alles beenden, Vorschläge zum Folgen (sofort aktiv, Adresse ist durch den Mail-Link bestätigt); `/abo/abmelden` bleibt als alter Link gültig |
| 4 | Artikeltitel flossen ungeprüft in den Betreff | Header-Injektion über Zeilenumbrüche möglich | Zeilenumbrüche werden vor dem Versand entfernt |
| 5 | Öffentliche POST/DELETE-Wege lieferten 405 | Formulare und Kurz-URL-API unbenutzbar | `App::publicWrite()` (PR #12) |
| 6 | Rate-Limit zählte hinter Tunnel/Proxy alle Besucher gemeinsam | „Too many requests“ nach einem Klick | `RateLimiter::clientIp()` (PR #15) |
| 7 | Teilen-Endpunkt nur je Aufrufer begrenzt | Massenanlage über viele Adressen denkbar | zusätzlich globale Obergrenze 600/Minute |
| 8 | Datenschutzerklärung nannte nur „Bereich“ und einen Abmeldelink | unvollständig | Themen, Verwaltungsseite, Folgen ergänzt (de/en) |

## Bewusst so belassen
- Verwaltungslinks haben kein Ablaufdatum (wie jeder Abmeldelink); sie zeigen keine Adresse an. Wer einen alten Link besitzt, kann Abonnements dieser Adresse beenden und weitere Themen folgen. Folgen ohne neue Bestätigung ist beabsichtigt, weil der Link aus einer Mail an die Adresse stammt.
- Die Bereinigung offener Anfragen läuft bei jeder Anmeldung (`DELETE … status = pending AND created_at < …`) ohne eigenen Index. Bei sehr vielen Abonnenten (> 100 000) einen Index auf `(status, created_at)` ergänzen.
- Neutrale Antworten verbergen, ob eine Adresse bekannt ist; Laufzeitunterschiede werden nicht ausgeglichen.

## Nicht geprüft
- Zustellung und Darstellung der Mails in echten Postfächern; Verhalten auf STRATO hinter dem dortigen Proxy (Annahme: `X-Forwarded-For`/`CF-Connecting-IP` kommt von einer privaten Adresse).
