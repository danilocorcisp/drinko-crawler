# Drinko Crawler

A WordPress plugin that crawls wine retailer websites without official APIs, extracts structured product data, and imports it as WooCommerce products with AI-assisted descriptions and affiliate deeplinks — built for a wine content/affiliate site importing from 5 retailers with completely different front-end architectures.

## The problem

None of the target retailers (Wine, Evino, Carrefour, Decanter, Descorcha) expose a public product API. Each one needed a different extraction strategy:

- **Wine** — server-rendered HTML with one `<script type="application/ld+json">` block per product
- **Evino** — server-rendered HTML, but data lives in an inline `window.dataLayer` object, with two more fallback strategies (`var TC = {...}`, `window.__PRELOADED_STATE__`) for when the primary one breaks
- **Carrefour** — a headless SPA requiring the VTEX API (currently disabled in this codebase, kept as a documented stub)
- **Decanter** — generic HTML scraping with custom selectors
- **Descorcha** — the one retailer that *is* straightforward: a Shopify store, so it just hits `/collections/{handle}/products.json`

On top of extraction, each retailer needed its own pagination scheme (query param, path segment, or `-pN.html` suffix), and affiliate links needed to route through different networks (AWIN, CJ, Admitad, Lomadee, or none) with different URL templates.

## What it does

- **Pluggable parser per store** — `Drinko_Parser::listing()` and `::detail()` dispatch to a `listing_{store}` / `detail_{store}` method by naming convention, falling back to a generic HTML parser when no store-specific one exists.
- **Resilient fetching** — retry with linear backoff, browser-like headers, automatic `Accept: application/json` for `.json` endpoints.
- **Affiliate link engine** — `Drinko_Stores` holds per-network URL templates (`{MID}`, `{AFFID}`, `{URL}`, `{CLICKREF}` placeholders) and a global affid, so a new store on an existing network is just a config entry away.
- **AWIN feed importer** — as an alternative to live scraping (useful when a retailer starts blocking the crawler's IP), `Drinko_Feed_Importer` parses AWIN's product feed CSV directly, mapping ~20 feed columns to the same internal schema the live crawler produces.
- **Staging table before publish** — crawl results land in a dedicated `drinko_crawl_results` table (not directly into WooCommerce), with a status column, so a human reviews/approves before anything goes live. Includes a self-healing schema upgrade (`maybe_upgrade()`) for older installs missing newer columns.
- **AI-assisted descriptions with formula fallback** — if an Anthropic API key is configured and the source page had a usable description, it's rewritten into editorial Brazilian Portuguese via Claude. Otherwise, a rule-based formula assembles a description from structured attributes (grape, region, winery, type). The AI call never blocks the pipeline — any failure or missing key falls straight through to the formula.
- **Image sideloading with verification** — HEAD-checks an image URL before downloading, to avoid sideloading broken links into the media library.

## Structure

```
drinko-crawler/
├── drinko-crawler.php          Plugin bootstrap, AJAX action registration
├── includes/
│   ├── class-stores.php         Store registry + affiliate network templates/deeplink builder
│   ├── class-fetcher.php        HTTP layer: retry, backoff, headers
│   ├── class-parser.php         Per-store HTML/JSON parsing → normalized row
│   ├── class-importer.php       Staging table, AI/formula description, image sideload, WooCommerce product creation
│   ├── class-feed-importer.php  AWIN CSV feed → same normalized schema
│   └── class-admin.php          Admin UI: settings, crawl trigger, results review/approve
└── assets/
    ├── css/admin.css
    └── js/admin.js
```

## Requirements

- WordPress with WooCommerce active
- PHP 8.0+
- (Optional) an Anthropic API key, for AI-rewritten descriptions — without it, the plugin falls back to formula-based descriptions automatically

## Notes

This is a real plugin extracted from a production site, shared as a code sample. Affiliate IDs and one network's tracking domain in `class-stores.php` have been replaced with placeholders — set your own `drinko_affid` option and network templates before use.

## License

MIT
