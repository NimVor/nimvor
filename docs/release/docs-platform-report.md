# Documentation platform — final report (P1–P6)

## What exists

| Part | State |
|---|---|
| Design system (dark blue/violet glass, light and dark) | done, used by every page |
| Guide engine (Markdown extensions, 3-column layout, tabs, callouts, copy buttons, search) | done |
| Guides for services, features, apps and add-ons | 102 guides under `website/content/guides/`, each with `status`, `updated`, `applies` and a `review` line naming what was not re-checked on a live server |
| Real panel screenshots | 19 (captured from the test VM) |
| Questions and answers | 14 categories, searchable, with feedback |
| Per-item PNG icons | every service, app and add-on |
| Sitemap | `/sitemap.xml` lists the product pages, guides (they share the product URL), blog, videos, releases, API reference and documentation; `robots.txt` points to it |

## Checks that run on every build (`website/tests`)

- `SeoQualityTest`: the sitemap is well-formed XML, has no duplicate address and stays under 50,000; every listed page answers 200, has its own title and description (40–320 characters), a canonical address, exactly one `h1`, the page language, an `alt` on every image, and is not `noindex`.
- `GuideLinksTest`: every internal link on every product page resolves.
- `CatalogPagesTest`, `ProductPagesTest`, `CatalogIconsTest`, `QaTest`: structure, metadata, icons and the Q&A engine.

P6 found two real gaps and fixed them: the Support and Resources pages shared the default description and the Contact page's description was a stub.

## Not done / needs a person

- Pages read from GitHub (documentation, API reference, releases) are not covered by the SEO test, which cannot reach GitHub in the test environment; they have their own tests.
- Guides marked `status: partial` still carry a `review` line listing what was not re-checked on a live server.
- A real-browser accessibility audit (contrast, keyboard order, screen reader) was not run in this environment.

## Customer sitemaps (panel)

See *Sitemap* in `docs/administration/README.md`. Built from files by the agent, so no traffic limit or firewall rule can block generation.
