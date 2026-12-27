# Catalogs: managing information sources

A **catalog** bundles information sources (RSS, Atom, JSON, CSV) and defines how entries are derived from them. Components can use catalogs instead of maintaining sources one by one. Find them under **Administration → Catalogs**.

## Getting started
1. **Adopt a template** (12 standard templates with verified sources) or **import** a catalog (JSON, bundle, OPML, CSV).
2. After creation, the catalog and its sources are **disabled**. Check them on the **Check** tab (health check run by your agent) and enable them deliberately.
3. On the **Rules** tab, define which fields provide title, URL and date and what is filtered out. “Detect fields” shows the source’s fields; “Request preview” shows what the rules produce.
4. Attach the catalog to a component (**combine** with its own sources or **replace** them).

## Where is it processed?
The **agent** fetches the sources, not the web server. The web server only stores definitions (versioned, with rollback) and, for **public** catalogs, results with history. **Private** catalogs never store plain text on the web server.

## Results, history, retention
The results tab lists entries with filters and revision history (a new revision is created when content changes). Retention (1–730 days, default 90) is set per catalog; before shortening it you see how many entries would be removed.

## Security
- Catalogs contain no credentials and no code; rules are plain field paths and fixed filters.
- Import never enables anything. Sources must use https; internal addresses are blocked.
- Source content is untrusted and is never published automatically.
- New agent features (catalog fetch, health check, rule preview) need a current agent package.

## Export
Per catalog as JSON, OPML or CSV; all catalogs as a bundle.
