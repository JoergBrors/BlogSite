# ADR-AUTHOR-APP-001 – Lokale Autoren-App (PoC-Ergebnis)

Status: umgesetzt als PoC, Annahme durch den Eigentümer offen. Bezug: ADR-GENERAL-USAGE (Editor, Sicherheit, Import/Export), ADR-SEC-001, ADR-Design-IP-and-Legal-Compliance.

## Entscheidung
Die Autoren-App ist eine eigenständige, statische Web-App unter `author-app/`. Sie wird lokal gebaut (`npm run build`) und lokal ausgeliefert (`npm run serve`, nur 127.0.0.1) und lädt keinen Code vom STRATO-Webspace. Das Bundle sendet keine Netzwerkanfragen (CSP `connect-src 'none'`, per e2e geprüft).

- **Editor**: Milkdown (WYSIWYG, commonmark + GFM) und CodeMirror 6 (Quelltext) teilen sich ein Markdown-Dokument. Modi: Visuell, Markdown, Geteilt, Vorschau (schreibgeschützt), Fokus. Der PoC erfüllt Roundtrip WYSIWYG ↔ Quelltext für die unterstützte Teilmenge; Hinweisboxen, Mermaid, Fußnoten und Slash-Kommandos sind noch offen.
- **Metadaten**: YAML-Frontmatter in einer strikten Teilmenge (title, slug, area, summary, topics, sources, ai_generated). Unbekannte Schlüssel bleiben unverändert erhalten.
- **Verschlüsselung**: ausschließlich `age-encryption` (keine eigene Kryptografie). Der private Schlüssel wird lokal erzeugt und liegt nur passphrase-verschlüsselt (age/scrypt) in IndexedDB; im Klartext existiert er nur im Arbeitsspeicher der entsperrten Sitzung. Entwürfe und Metadaten (auch der Titel) werden vor dem Speichern an den eigenen Empfänger verschlüsselt (gleiches Schutzniveau für die lokale Zwischenspeicherung). Die Schlüsseldatei muss vor der ersten Nutzung heruntergeladen und als offline gesichert bestätigt werden.
- **Export/Import**: Verschlüsselter Export (`.md.age`) jederzeit; Klartext-Markdown nur nach ausdrücklicher Bestätigung. Import `.md` und `.md.age`, maximal 5 MB, UTF-8 strikt.
- **Passphrase**: mindestens 12 Zeichen (Vorschlag, braucht Freigabe); Regeln und Empfehlung siehe Abschnitt „Passphrase-Regeln“.

## Upload der Chiffrate (umgesetzt)
Der Upload läuft bewusst über die serverseitige Seite `/workspace/entwuerfe` (Entra-Sitzung, CSRF, Rolle Author oder Editor) und nicht per Aufruf aus der lokalen App. So braucht die App keine Zugangsdaten, keine Cross-Origin-Anfragen und lädt keinen Code vom Webspace. Ablauf: In der App „Chiffrat für Upload“ wählen (Datei `entwurf-<ID>.age`, kein Titel im Namen), dann im Arbeitsbereich hochladen.

- Der Server akzeptiert nur binäre age-Dateien (Header-Prüfung), höchstens 2 MB, höchstens 200 Entwürfe je Autor, 30 Uploads je Minute. Klartext und ASCII-Armor werden abgewiesen.
- Gespeichert wird nur das Chiffrat mit neutraler 26-stelliger ID, SHA-256 und Versionsnummer; der Server kennt weder Titel noch Inhalt und entschlüsselt nie. Ein Upload mit gleicher ID erhöht die Version, solange der Status DRAFT ist.
- Autoren sehen, laden und löschen nur eigene Entwürfe. Fremde und unbekannte IDs sind nicht unterscheidbar (404). Antworten sind `no-store`; der Service Worker schließt `/workspace` aus.
- Audit-Ereignisse `draft.create/update/download/delete` enthalten nur die ID, keine Inhalte.
- Tests: `tests/Unit/DraftRepositoryTest.php` (Datenbank, wird ohne Verbindung übersprungen) und ein manueller HTTP-Durchlauf mit simulierten Sitzungen (Anonym, Rolle User, zwei Autoren). Der Entra-Login selbst ist weiterhin nicht gegen einen echten Tenant getestet.

## Freigabe und Veröffentlichung (umgesetzt)
Grundsatz (SEC-09): Der Server sieht privaten Text nie. Prüfung und Freigabe beziehen sich auf eine **Prüfsumme** (SHA-256 des kanonischen Manifests: UTF-8, LF, ein abschließender Zeilenumbruch, inklusive Frontmatter). Die Autoren-App und `src/Editorial/Manifest.php` berechnen sie identisch (gemeinsamer Testvektor).

1. **Einreichen** (`/workspace/entwuerfe`): Der Autor verschlüsselt in der App für sich und die eingetragenen Prüfer-Schlüssel, lädt das Chiffrat hoch und reicht es mit der in der App angezeigten Prüfsumme ein (DRAFT → IN_REVIEW). Neuer Upload ist nur im Status DRAFT möglich.
2. **Prüfen** (`/workspace/pruefungen`, Rolle Reviewer): Der Reviewer lädt das Chiffrat fremder Entwürfe, entschlüsselt es lokal in seiner App und gibt die dort berechnete Prüfsumme ein. Der Server gibt nur frei, wenn sie mit der eingereichten übereinstimmt (IN_REVIEW → APPROVED). Eigene Entwürfe sind ausgeschlossen (Vier-Augen-Prinzip). Ablehnen führt zurück zu DRAFT.
3. **Veröffentlichen** (`/workspace/veroeffentlichen`, Rolle Publisher): Der Publisher lädt das Veröffentlichungspaket (Klartext, aus der App) hoch. Der Server berechnet dessen Prüfsumme und veröffentlicht nur, wenn sie der freigegebenen entspricht und die freigegebene Version noch die aktuelle ist. Erst jetzt entstehen Artikel (HTML sicher gerendert), Themen, Quellen (nur HTTPS) und ein Eintrag in `article_versions`. Archivieren nimmt den Artikel aus der öffentlichen Ansicht.
4. **Zurückziehen / Neue Fassung**: Der Autor kann IN_REVIEW/APPROVED zurückziehen (Freigabe erlischt) und von PUBLISHED eine neue Fassung beginnen; die öffentliche Fassung bleibt bis zur nächsten Veröffentlichung unverändert.

Alle Übergänge laufen als Transaktion mit Zeilensperre und bedingtem UPDATE (Status und Version); Agenten dürfen weder prüfen noch veröffentlichen. Audit-Ereignisse `workflow.*` und `draft.*` tragen nur Kennungen. Migration `003_publishing.sql`. Die Ein-Personen-Ausnahme existiert als Schalter `SINGLE_PERSON_EXCEPTION=1` und ist standardmäßig aus; sie braucht eine ausdrückliche Genehmigung.

Tests: `tests/Unit/PublishingTest.php` (11 Fälle: Ablauf, Vier-Augen, falsche Prüfsumme, geändertes Paket, Rollen, Agent, Zurückziehen, Slug-Konflikt, neue Fassung, XSS im Paket, Manifest-Stabilität), `author-app/test/core.test.js` (Hash-Vektor, Mehrfach-Empfänger), `tests/e2e/author.mjs` (App-Prüfsumme = SHA-256 des Pakets) sowie ein HTTP-Durchlauf mit simulierten Sitzungen für Autor, Reviewer, Publisher und Selbst-Reviewer.

Grenzen: Die Prüfsumme belegt, dass Reviewer und Publisher dieselbe Fassung gesehen haben, nicht, dass der Reviewer sie sorgfältig geprüft hat. Der Server kann nicht prüfen, ob das hochgeladene Chiffrat zur eingereichten Prüfsumme passt; ein böswilliger Autor könnte ein abweichendes Chiffrat hochladen, der Reviewer würde dann eine andere Prüfsumme errechnen und nicht freigeben können. Medien sind noch nicht Teil des Manifests. Reviewer-Schlüssel werden manuell eingetragen (kein Verzeichnis).

## Medien (umgesetzt)
- **Formate**: JPEG, PNG, WebP. SVG, GIF und AVIF werden bewusst nicht angenommen (SVG braucht eine eigene Sicherheitsprüfung; GIF/AVIF eine eigene Metadatenbereinigung). Das ist eine Einschränkung gegenüber ADR-GENERAL-USAGE und braucht Freigabe oder eine Folgeentscheidung.
- **Lokale Aufbereitung** (`author-app/src/media.js`): Typ per Inhalt, Neu-Kodierung über Canvas (entfernt EXIF/GPS/XMP/ICC/Textchunks), längste Seite höchstens 1920 px, höchstens 2,5 MB je Bild, höchstens 20 Bilder und 8 MB je Artikel. Pflichtangaben: Alternativtext, Urheber, Lizenz; optional Bildunterschrift und Quelle. Einfügen per Schaltfläche, Drag-and-drop oder Zwischenablage; das Bild steht als eigener Absatz mit portablem Verweis `media/<sha256>.<ext>`.
- **Paketformat statt ZIP**: Mit Bildern wird das Chiffrat bzw. das Veröffentlichungspaket ein JSON-Paket (`{"v":1,"markdown","media":[…base64…]}`). Ein Archivparser wäre eine zusätzliche Angriffsfläche (Pfadtraversal, Zip-Bomben) auf Server und Client; ZIP-Import/-Export bleibt als reine Komfortfunktion offen. Grenzen: Chiffrat und Paket höchstens 12 MB (unter dem MariaDB-Standard `max_allowed_packet` von 16 MB; PHP braucht `upload_max_filesize`/`post_max_size` ≥ 12 MB, in der Dev-ini gesetzt, für STRATO zu prüfen).
- **Manifest**: Ohne Bilder unverändert der Hash des kanonischen Markdown. Mit Bildern `BLOGSITE-MANIFEST-1`: Hash des Markdown plus je Bild (sortiert nach Pfad) eine JSON-Zeile mit Pfad, SHA-256, Alt-Text, Unterschrift, Urheber, Lizenz, Quelle. Bild, Alt-Text, Urheber oder Lizenz zu ändern macht die Freigabe ungültig. PHP und App rechnen identisch (gemeinsamer Testvektor; der e2e-Durchlauf bestätigt es mit echter App-Ausgabe).
- **Serverprüfung beim Veröffentlichen** (`Bundle`, `MediaValidator`): Pfad = SHA-256 der Bytes; Typ, Abmessungen (≤ 4096 px), Dekodierbarkeit; Ablehnung von JPEG mit APP1/APP13/COM, PNG mit eXIf/tEXt/zTXt/iTXt/tIME und WebP mit EXIF/XMP/Animation; jedes Bild im Text muss im Paket liegen und umgekehrt; externe Bilder sind verboten (kein Nachladen von Drittseiten, ADR-016); Bilder nur als eigener Absatz auf oberster Ebene.
- **Auslieferung**: Bilder liegen in der Tabelle `media` (kein beschreibbares Webroot, Migration `004_media.sql`) und werden über `/media/<sha256>.<ext>` ausgeliefert, nur solange der Artikel veröffentlicht und das Bild Teil der aktuellen Fassung ist (`Cache-Control: immutable`, `nosniff`, `CSP: default-src 'none'; sandbox`). Das Rendering erzeugt `<figure>` mit Breite/Höhe (kein Layoutsprung), `loading="lazy"`, Unterschrift, Urheber, Lizenz und Quelle. Der Service Worker cached nur diese hashbenannten öffentlichen Bilder.
- **Tests**: `tests/Unit/MediaTest.php` (Validator, Paketregeln, Manifest-Vektor, Renderer inkl. Escaping), `PublishingTest` (Veröffentlichung mit Bild, Austausch/Lizenzänderung wird abgewiesen, Bild entfällt in neuer Fassung), `author-app/test/core.test.js` (Vektor, Paket), `tests/e2e/author.mjs` (Metadaten werden entfernt, Pfad = SHA-256) sowie ein HTTP-Durchlauf mit echter App-Ausgabe (Bild lädt unter CSP, ist offline verfügbar, nach Archivierung 404).
- **Offen**: ZIP-Import/-Export, GIF/AVIF/SVG, Bild nachträglich bearbeiten (Metadaten ändern), Videolinks mit Zwei-Klick-Einbettung, responsive Bildgrößen (`srcset`), Screenreader-Prüfung des Bilddialogs.

## Offene Punkte (nicht Teil dieses PoC)
- Bearbeiten fremder Entwürfe durch Editor-Rollen, Verzeichnis der Reviewer-Schlüssel, Medien im Manifest.
- ZIP-Import/-Export, HTML-Export, Videolinks mit Zwei-Klick-Einbettung (Medien siehe oben).
- Mobile Bedienung und Screenreader-Prüfung des Editors; Prüfung der Alternativen Tiptap/Toast UI nur bei Bedarf.
- `style-src 'unsafe-inline'` ist nötig, weil ProseMirror und CodeMirror Styles zur Laufzeit einfügen. Das gilt nur für diese lokale App.
- Restrisiko: Der Schlüssel liegt zur Laufzeit im Browser-Speicher. Browser-Erweiterungen und kompromittierte Rechner bleiben außerhalb des Schutzumfangs.

## Tests
`author-app/test/core.test.js` (Frontmatter-Roundtrip, age-Roundtrip, falsche Passphrase, fremder Schlüssel = SEC-T07, kein Klartextschlüssel in der Schlüsseldatei) und `tests/e2e/author.mjs` (Schlüsselanlage, Backup-Zwang, Editor-Roundtrip, kein Klartext in IndexedDB und im verschlüsselten Export, Sperren, Entsperren, keine externen Anfragen).

## Videolinks (Umsetzungsstand)

- **Regel:** Ein Video entsteht nur aus einem Absatz, der ausschließlich einen Link auf YouTube oder Vimeo enthält. Alle anderen HTTPS-Links (auch Microsoft Stream) bleiben normale Links. Externe MP4-Einbettung ist nicht umgesetzt.
- **Erlaubt:** nur `https`, ohne Benutzerinfo und Port; Hosts youtube.com, www/m.youtube.com, youtube-nocookie.com, youtu.be, vimeo.com, player.vimeo.com. Die Embed-URL wird ausschließlich aus Anbieter und validierter ID gebaut (`VideoLink`, `VideoRenderer`, `app.js`).
- **Zwei-Klick:** Vor der Aktivierung gibt es weder iframe noch Vorschaubild noch Anfrage an den Anbieter. Nach Klick oder Enter lädt ein iframe von `youtube-nocookie.com` bzw. `player.vimeo.com` (`dnt=1`), mit `sandbox`, `referrerpolicy=strict-origin-when-cross-origin`. Der Originallink bleibt in der Bildunterschrift; offline erscheint ein Hinweis.
- **CSP:** Öffentliche Seiten erlauben `frame-src` nur für diese beiden Player-Hosts (nötig, weil die progressive Navigation die CSP des Erstdokuments behält). Workspace-Seiten setzen `frame-src 'none'`.
- **Tests:** `tests/Unit/VideoTest.php`, gemeinsame Vektoren in `author-app/test/core.test.js`, `tests/e2e/author.mjs` (Dialog) sowie ein Browserlauf gegen die Dev-Instanz: 0 externe Anfragen vor dem Klick, danach nur `www.youtube-nocookie.com`.
- **Offen:** Screenreader-Prüfung, Startzeit-/Vimeo-Hash-Links, keine dauerhafte Speicherung der Einwilligung.

## Import und Export (Umsetzungsstand)

- **Import:** Markdown mit YAML-Frontmatter (strikte Teilmenge), Medienpaket (`.json`), age-Chiffrat und ZIP. HTML wird bewusst nicht importiert (nicht vertrauenswürdige Eingabe).
- **Export:** Markdown (bzw. Paket mit Bildern), ZIP, eigenständiges HTML, age-Chiffrat, Chiffrat für Upload, Veröffentlichungspaket. Klartextexporte erfordern eine ausdrückliche Bestätigung; es werden nur im Text verwendete Bilder exportiert.
- **ZIP-Format:** `artikel.md`, `media.json` (Metadaten je Bild), `media/<sha256>.<jpg|png|webp>`. Eigener Leser/Schreiber ohne Abhängigkeit (`src/zip.js`). Schreiben nur „stored“, Lesen stored und deflate.
- **Härtung beim Lesen:** kein ZIP64, keine Verschlüsselung, keine Mehrteil-Archive; max. 64 Einträge und 12 MB entpackt; Entpacken bricht ab, sobald ein Eintrag größer ist als angegeben (Zip-Bomben); CRC und Größen müssen stimmen; Namen ohne `..`, absolute Pfade, Backslash, Steuerzeichen; unbekannte Einträge und Bilder ohne Metadaten werden abgelehnt; Bilder durchlaufen dieselbe Validierung wie Pakete (Pfadmuster, SHA-256).
- **HTML-Export:** Allowlist von Elementen und Attributen, `href` nur http(s), Bilder als `data:`-URI, CSP-Meta `default-src 'none'`, keine Skripte.
- **Tests:** `author-app/test/zip.test.js` (Traversal, CRC, deflate, Bomben, Metadaten, href), `tests/e2e/author.mjs` (ZIP/HTML-Export, ZIP-Re-Import mit Bild).
- **Offen:** Import eines Ordners/mehrerer Dateien, Medien-Metadaten nach dem Einfügen bearbeiten, HTML-Export mit Veröffentlichungs-Stylesheet.

## Medien-Metadaten nachträglich bearbeiten

- Unter dem Metadatenbereich listet „Bilder (n)“ alle Bilder des Entwurfs mit Alternativtext, Urheber, Lizenz und Verwendung im Text („im Text 2×“ oder „nicht im Text (wird nicht exportiert)“).
- **Bearbeiten** öffnet denselben Dialog wie beim Einfügen, vorbefüllt. Pflichtfelder (Alternativtext, Urheber, Lizenz), Längenlimits, Entfernen von Steuerzeichen und die Quellenregel (`https://…` oder Text, keine anderen URL-Schemata) gelten wie beim Einfügen. Bytes, SHA-256 und Pfad des Bildes bleiben unverändert; der Alternativtext wird an allen Verweisen im Markdown mitgeführt.
- **Entfernen** löscht das Bild und, nach Bestätigung, alle Verweise im Text.
- Folge: Angaben sind Teil des Manifest-Hashs. Jede Änderung ändert die Prüfsumme, eine bereits erteilte Freigabe gilt nicht für die geänderte Fassung (gewollt, ADR-IAM).
- Rein lokal und verschlüsselt gespeichert wie der übrige Entwurf. Tests: `author-app/test/core.test.js` (Logik), `tests/e2e/author.mjs` (Bearbeiten, Validierung, Prüfsumme, Rückänderung). Entfernen (Abbrechen, Bestätigen mit Anzahl der Verweise, Markdown ohne Medienverweis, neue Prüfsumme, nach Entsperren weiterhin entfernt, Export wieder als reines Markdown) ist in Edge, Firefox und WebKit getestet.

### Browserprüfung des Mediendialogs (Edge, Firefox, WebKit)

- `tests/e2e/author.mjs` läuft mit `BROWSER=edge|firefox|webkit` komplett durch, einschließlich Einfügen, Bearbeiten, Validierung und Rückänderung der Bildangaben. Ein echtes Safari, iOS und Android sind weiterhin ungeprüft.
- Gefundener Fehler (Firefox und WebKit, nicht durch den Mediendialog verursacht): Nach dem Entsperren legte die späte Initialisierung den ersten Entwurf an und überschrieb dabei bereits getippte Felder (Titel verschwand). Die Oberfläche ist jetzt bis zum Laden des ersten Entwurfs nicht bedienbar (`inert`).


## Passphrase-Regeln

- **Warum:** Der private age-Schlüssel liegt nur passphrase-verschlüsselt (scrypt). Wer die Schlüsseldatei oder die lokale IndexedDB-Kopie hat, kann offline unbegrenzt raten; die Passphrase ist die einzige Hürde.
- **Untergrenze (erzwungen bei der Schlüsselanlage, `author-app/src/passphrase.js`):** mindestens 12 Zeichen (Unicode-Zeichen, nicht Bytes); mindestens 6 verschiedene Zeichen; kein wiederholtes Muster; nicht nur Ziffern; nach Abzug bekannter Wörter (z. B. „passwort“, „qwertz“, „willkommen“, „blogsite“) und Läufen (aaaa, 1234, dcba) müssen mindestens 8 Zeichen übrig bleiben. Leerzeichen sind erlaubt.
- **Empfehlung (nur Hinweis, live unter dem Feld):** mindestens 20 Zeichen oder 4 zufällige Wörter, nirgends sonst verwendet. Stufen: unzureichend, ausreichend, gut (≥ 16), stark (≥ 20 oder ≥ 4 Wörter bei ≥ 16 Zeichen).
- **Entsperren** erzwingt die Regeln nicht (bestehende Schlüsseldateien bleiben nutzbar).
- **Grenzen:** keine Wörterbuchprüfung gegen große Leaklisten (offline, ohne Abhängigkeit); die Regeln sind eine Untergrenze und kein Stärkenachweis. Die Mindestlänge ist weiterhin ein Vorschlag und braucht Freigabe.
- **Tests:** `author-app/test/core.test.js`, `tests/e2e/author.mjs` (Hinweis live, schwache Passphrase legt keinen Schlüssel an; Edge, Firefox, WebKit).

## Passphrase ändern
- Schaltfläche „Passphrase ändern“ (nur entsperrt). Ablauf: aktuelle Passphrase prüfen, neue nach denselben Regeln erzwingen (muss sich von der alten unterscheiden), Schlüssel mit der neuen Passphrase neu verpacken (`changePassphrase` in `vault.js`), vor dem Speichern gegenprüfen (Entsperren mit neuer Passphrase, gleicher öffentlicher Schlüssel), danach lokal ersetzen und die neue Schlüsseldatei zum Sichern herunterladen.
- Der Schlüssel selbst ändert sich nicht: bestehende Chiffrate, Prüfer-Empfänger und Server-Seite bleiben unberührt. Das ist **keine Schlüsselrotation** (siehe Abschnitt „Schlüsselrotation“).
- **Grenze:** Ältere Sicherungen der Schlüsseldatei bleiben mit der alten Passphrase entsperrbar. War die alte Passphrase kompromittiert, genügt das Ändern nicht; dann ist ein neuer Schlüssel nötig (siehe „Schlüsselrotation“).
- Tests: `core.test.js` (gleicher Schlüssel, alte Chiffrate lesbar, alte Passphrase ungültig, Fehlerfälle), `tests/e2e/author.mjs`.

## Schlüsselrotation
- Schaltfläche „Schlüssel rotieren“ (nur entsperrt). Erzeugt einen **neuen** age-Schlüssel mit neuer Passphrase (muss sich von der alten unterscheiden, gleiche Regeln) und verschlüsselt alle lokalen Entwürfe neu (`rotateVault` in `vault.js`).
- **Sicherheitsnetz:** Rotieren ist erst möglich, nachdem die alte Schlüsseldatei (`blogsite-schluessel-alt.age`) geladen und als gesichert bestätigt wurde. Jedes neue Chiffrat wird vor dem Schreiben entschlüsselt und mit dem Klartext verglichen. Schlüsseldatei und alle Entwürfe werden in **einer** IndexedDB-Transaktion ersetzt (alles oder nichts); bei jedem Fehler bleibt der alte Zustand erhalten. Nicht entschlüsselbare Einträge (anderer Schlüssel) bleiben unverändert und werden gemeldet. Danach wird die neue Schlüsseldatei zum Sichern geladen und der neue öffentliche Schlüssel angezeigt.
- **Was nicht mitrotiert (Pflichtschritte danach):** Bereits exportierte oder hochgeladene Chiffrate bleiben an den alten Schlüssel gebunden; sie sind nur mit der alten Schlüsseldatei lesbar. Entwürfe daher neu exportieren und neu hochladen. Wo der alte öffentliche Schlüssel hinterlegt ist (Prüfer-Empfängerlisten, Setup/Agenten-Ergebnisse), muss der neue eingetragen werden. Die alte Schlüsseldatei erst vernichten, wenn keine alten Chiffrate mehr gebraucht werden. Ist die alte Passphrase oder Schlüsseldatei kompromittiert, bleiben alle zuvor übertragenen Chiffrate angreifbar; die Rotation schützt nur künftige Daten und die lokale Kopie.
- Ein Import alter `.age`-Dateien nach der Rotation schlägt fehl, bis die alte Schlüsseldatei über „Schlüsseldatei wiederherstellen“ verwendet wird.
- Tests: `core.test.js` (neuer Schlüssel, Neuverschlüsselung, alter Schlüssel liest nicht mehr, Fremdeinträge, Fehlerfälle), `tests/e2e/author.mjs` (Sicherungszwang, gleiche Passphrase abgelehnt, neuer Schlüssel, Entsperren nur mit neuer Passphrase; Edge, Firefox, WebKit).

## Layout der Arbeitsfläche (Korrektur)
- **Befund:** Bei 1440×900 begann der Editor erst bei y = 901 und lag damit unterhalb des sichtbaren Bereichs: Die Kopfzeile brach auf drei Zeilen um (durch die Schlüsselfunktionen und eine lange Statusmeldung), und die neun Metadatenfelder standen einspaltig untereinander. WebKit lieferte für den nicht sichtbaren Editor ein leeres `innerText`, daher fiel es dort auf.
- **Änderung:** Schlüsselfunktionen (Passphrase ändern, Schlüssel rotieren) liegen im Menü „Schlüssel“ (`<details>`, deckend, schließt bei Auswahl und Esc). Das Rotationsergebnis ist ein schließbarer Hinweis unter der Kopfzeile statt Text in der Kopfzeile. Ab 1100 px stehen die Metadatenfelder zweispaltig (je Label und Feld).
- **Ergebnis:** Editor-Oberkante bei 1440×900 jetzt bei ca. 724 px; E2E-Prüfung verlangt mindestens 150 px sichtbare Editorfläche (Edge, Firefox, WebKit). Unter 768 px bleibt das einspaltige Layout.
- **Einklappbare Metadatenleiste:** Die Schaltfläche „Metadaten einklappen/ausklappen“ (`aria-expanded`, `aria-controls`) blendet die Felder aus; eingeklappt zeigt die Zeile Titel und Bereich. Bei 1440×900 rückt die Editor-Oberkante dadurch von ca. 727 auf ca. 395 px. Ohne gespeicherte Einstellung ist die Leiste bei Fensterhöhen unter 800 px standardmäßig eingeklappt. Lokal wird nur ein Ein/Aus-Wert (`localStorage`, Schlüssel `blogsite-author-meta-collapsed`) gespeichert, nie Titel oder Inhalte (E2E prüft das). Die Arbeitsfläche ist dafür eine Flex-Spalte, in der nur die Editorfläche wächst (vorher ein Raster, dessen Zeilen sich beim Ausblenden streckten).
- **Tests:** `tests/e2e/author.mjs` (Einklappen, Kurzinfo, Platzgewinn, keine Inhalte im lokalen Speicher, Zustand nach Neuladen, Ausklappen; Edge, Firefox, WebKit). Nicht getestet: Touch-Bedienung und echte Mobilgeräte.

## Mobil-Layout
- **Befund (390×844):** Die Kopfzeile belegte sieben Zeilen (ca. 370 px), die Formatierleiste hatte 36 px hohe Ziele, und der Editor begann bei y = 830, also praktisch außerhalb des Bildschirms.
- **Änderung (< 768 px Breite oder ≤ 520 px Höhe):**
  - Datei-Aktionen (Import, Exporte, Upload) liegen hinter der Schaltfläche „Datei“ (`aria-expanded`, `aria-controls`, schließt nach Auswahl und mit Esc). Ab 768 px stehen sie wie bisher direkt in der Leiste.
  - Die Arbeitsfläche scrollt als Ganzes; die Formatierleiste haftet oben (`position: sticky`), einzeilig mit horizontalem Scrollen und 44-px-Zielen; Ansichtswahl ebenfalls einzeilig. Entwürfe stehen als horizontale Leiste. Der Editor hat mindestens 65 % der Fensterhöhe.
  - Metadaten sind ohne gespeicherte Einstellung eingeklappt (Breite < 768 px oder Höhe < 800 px).
  - Querformat auf Telefonen (Höhe ≤ 520 px): die ganze Seite scrollt, damit die Kopfzeile keinen festen Platz belegt; nur die Formatierleiste bleibt sichtbar.
- **Ergebnis:** Hochformat 390 px: kein horizontales Scrollen, alle Bedienelemente ≥ 44 px, Editor-Oberkante bei ca. 386 px; auch bei 320 px Breite kein Überlauf; Querformat 844×390: nach dem Scrollen bleiben ≥ 200 px Editorfläche.
- **Tests:** `tests/e2e/author-mobile.mjs` (Edge, Firefox, WebKit mit Touch-Emulation; Desktop-Test `author.mjs` unverändert grün). **Nicht getestet:** echte Telefone, Bedienung per Screenreader (Bildschirmtastatur und Safe Areas siehe unten).

## Bildschirmtastatur (Mobil)
- **Problem:** `100dvh` berücksichtigt die Tastatur nicht in allen Browsern (iOS Safari lässt den Layout-Viewport unverändert). Formatierleiste und Cursor konnten hinter der Tastatur liegen, Kopfzeile und Entwurfsleiste verbrauchten den Rest.
- **Lösung:** `src/keyboard.js` misst die verdeckte Höhe über `visualViewport` (`--kb`); verkleinert ein Browser den Layout-Viewport selbst, ist der Wert 0 und nichts ist zu tun. Das Meta-Attribut `interactive-widget` wird bewusst nicht verwendet: WebKit meldet es als unbekannt (Konsolenfehler), und die Visual-Viewport-Messung deckt die Fälle ab. Bei offener Tastatur (≥ 120 px) und fokussiertem Editor (`body.kb-edit`) werden Kopfzeile, Entwurfsleiste, Metadaten und Bilderliste ausgeblendet, die Formatierleiste sitzt fest direkt über der Tastatur (Safe Area berücksichtigt), und die Cursorzeile wird beim Schreiben per `scrollIntoView` mit Rand für die Leiste sichtbar gehalten. Beim Schließen der Tastatur kehrt alles zurück. Nur im Mobil-Layout.
- **Tests:** Unit (`keyboardInset`), `author-mobile.mjs` mit simuliertem Visual Viewport (300 px Tastatur, Edge/Firefox/WebKit): Modus aktiv, Leiste exakt über der Tastatur, Cursor sichtbar auch beim Weiterschreiben, Rückkehr nach dem Schließen.
- **Nicht getestet:** echte Bildschirmtastaturen (iOS, Android: Tastaturhöhe, Vorschlagsleiste, Animation, Verhalten von `interactive-widget`), Hardware-Tastatur am Tablet, Splitscreen. Die Simulation ersetzt den Gerätetest nicht.

## Safe Areas (Mobil)
- **Problem:** Mit `viewport-fit=cover` reicht die Seite unter Notch, abgerundete Ecken und Home-Indikator.
- **Umsetzung:** `:root` führt `--sa-t/-r/-b/-l` (`env(safe-area-inset-*)`, Rückfall 0). Der `body` hat diese Innenabstände, die Arbeitsfläche ist entsprechend niedriger (`100dvh` minus oben und unten), damit die Seite nicht zusätzlich scrollt. Die feste Formatierleiste über der Tastatur nimmt links/rechts die Seitenränder, aber **keine** untere Safe Area (die Tastatur verdeckt den Home-Indikator). Dialoge sind auf die sichtbare Fläche begrenzt (`max-height`, Bildlauf).
- **Tests:** `author-mobile.mjs` simuliert Werte über die Variablen (Hochformat 47 px oben/34 px unten; Querformat 47 px links und rechts, 21 px unten): Kopfzeile unter der Notch, Arbeitsfläche endet über dem Home-Indikator, kein zusätzliches Scrollen, Leisten und Kopfzeilenelemente innerhalb der Ecken, Tastaturleiste ohne untere Safe Area (Edge, Firefox, WebKit).
- **Nicht getestet:** echte Geräte mit Notch/Dynamic Island, `env()`-Werte realer Browser (die Simulation setzt die Variablen direkt), iPad mit Stage Manager.

## Metadatenleiste im Querformat
- **Befund (844×390):** Aufgeklappt war die Leiste 726 px hoch (fast zwei Bildschirmhöhen), weil die Felder wie im Hochformat einspaltig mit Label darüber standen.
- **Änderung (Breite ≥ 600 px und Höhe ≤ 520 px):** Zweispaltig mit Label links (wie am Desktop), kompaktere Abstände, Textfelder einzeilig hoch (44 px). Aufgeklappt jetzt 308 px, also unter der Bildschirmhöhe. Standardmäßig bleibt die Leiste eingeklappt (Höhe < 800 px) und zeigt Titel und Bereich.
- **Tests:** `author-mobile.mjs` (Edge, Firefox, WebKit): eingeklappt als Standard, Label neben dem Feld in zwei Spalten, Höhe unter dem Bildschirm, kein horizontales Scrollen, Felder bedienbar, Kurzinfo nach dem Einklappen; `author.mjs` unverändert grün. Nicht getestet: echte Geräte.
