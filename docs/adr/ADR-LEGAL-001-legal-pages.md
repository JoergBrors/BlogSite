# ADR-LEGAL-001 – Rechtliche Seiten und Betreiberkonfiguration
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: teilweise (Phase 7; Details in docs/CONNECT-PLAN.md)

- Footer-Links (dauerhaft, mobil): Impressum, Datenschutz, Disclaimer, Support. Seiten ohne Anmeldung.
- **Betreiberdaten** (Name, Anschrift, Kontakt, ggf. Registerangaben, Verantwortlicher) werden im Admin erfasst und in `config/.env`/DB abgelegt. **Es werden keine Angaben erfunden.** Solange Pflichtfelder fehlen oder die Prüfung nicht bestätigt ist (`LEGAL_REVIEWED`), zeigt die Seite einen neutralen Hinweis „Angaben werden ergänzt“ statt eines Mustertexts, und der Admin zeigt eine Warnung.
- Datenschutz-Gliederung: Hosting, Server-Logs, Entra ID, Cookies/Sessions (inkl. Sprach-Cookie `bs_lang`), technische Verbindungsmetadaten, KI-Anbieter, externe Quellen, eingebettete Medien (Zwei-Klick), GitHub-Downloads, Speicherfristen, Betroffenenrechte, Kontakt. Inhalte und Rechtsgrundlagen müssen vom Betreiber geprüft werden; dies ist **keine Rechtsberatung**.
