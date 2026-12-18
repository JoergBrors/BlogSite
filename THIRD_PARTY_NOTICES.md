# Third-Party Notices

Stand: P1. Ausgeliefert wird league/commonmark (BSD-3-Clause, Copyright The League of Extraordinary Packages / Colin O'Dell). Keine externen Fonts oder Icons. Dev-Werkzeuge (PHPUnit, playwright-core) werden nicht ausgeliefert.
Jede neue Abhängigkeit trägt Herkunft, Version, Lizenz und Hinweispflicht ein (siehe docs/ASSET-INVENTAR.md).

## Autoren-App (P3, lokal, nicht auf dem Webspace)

Das Bundle `author-app/dist/app.js` enthält direkte Abhängigkeiten in festen Versionen (`author-app/package-lock.json`): @milkdown/kit 7.25.0 (MIT), CodeMirror 6 (`codemirror` 6.0.2, `@codemirror/*`, MIT), age-encryption 0.3.1 (ISC, Filippo Valsorda), jeweils mit transitiven Abhängigkeiten (überwiegend MIT, je einmal BSD-2/BSD-3, ein Paket MPL-2.0 OR Apache-2.0). Build-Werkzeug esbuild 0.28.2 (MIT) wird nicht ausgeliefert. Lizenztexte stehen in `author-app/dist/app.js.LEGAL.txt`; sie sind bei einer Weitergabe des Bundles beizulegen.

Der externe Agenten-Runner (`runner/`) hängt ausschließlich von age-Encryption 0.3.1 (ISC) ab (`runner/package-lock.json`). Er wird nicht auf STRATO ausgeliefert.

Nur für lokale Tests (`tests/e2e`, nicht ausgeliefert): playwright-core (Apache-2.0) und axe-core 4.x (MPL-2.0).
