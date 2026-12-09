# BackstopJS Scenario Generator & Staging vs Live QA

**Version 1.4.0** · [Deutsch](README.de.md)

Compare a **staging or local site** against a **live website** page by page — combining BackstopJS screenshots, HTTP status checks, and DOM content checks (text, images, PDFs, page structure, and accessibility labels) into one reviewer-friendly HTML report.

---

## How It Works (The Big Picture)

```
1. Profile & Manifest   → Define which pages to check + route classes (control / hub / content)
2. Preflight            → Check HTTP status codes on Live vs Staging (catch 404/500 early)
3. BackstopJS           → Take full-page screenshots of Live (reference) and Staging (test)
4. Triage (DOM check)   → Compare visible main text, images, PDFs, structure & a11y skip links
5. Merge Report         → Combine everything into ONE row per page in an easy-to-read HTML report
6. Archive (optional)   → Package bitmaps, report, and profile snapshot into a ZIP
```

Everything runs inside **DDEV** (Node.js 20, BackstopJS, and Chromium are pre-installed automatically on `ddev start`).

---

## Prerequisites & Quick Start

You only need **[DDEV](https://ddev.com/)**.

```bash
git clone https://github.com/wwagner-net/create-backstop-scenarios.git
cd create-backstop-scenarios

# First start installs BackstopJS + Chromium inside DDEV (~2 min)
ddev start

# Initialize backstop_data/
ddev exec backstop init

# Open the browser GUI (5-step wizard, EN / DE)
ddev launch
```

- **GUI:** Step 1 (Profile + preset), Step 2 (Collect URLs or load manifest), Step 3 (Review URLs), Step 4 (Generate scenarios), Step 5 (Preflight / Backstop / Triage / Merge / Archive).
- **Merge report in GUI:** `/gui/merge-report.php`
- **Language:** Switch **EN | DE** in the GUI header, set `"locale"` in `config.json`, or pass `--lang=en|de` on CLI.

---

## Staging vs Live Workflow (CLI)

### 1. Create a Project Profile

Profiles keep customer domains, cookie selectors, and route lists out of shared code:

```
profiles/<projectId>/
  routes.manifest.json   # Canonical paths + classes (control | hub | content | ignore)
  site.profile.json      # removeSelectors, cookiesFile, knownDifferences
  cookies.json           # Optional consent cookies for both hosts

profiles/_presets/
  comparison.regression.json   # Everyday QA gate (requireSameDimensions: false)
  comparison.audit.json        # Stricter thresholds
  selector-bundles.json        # Reusable cookie-banner selector packs
```

Copy `profiles/example-project/` for a new site, then apply it to `config.json`:

```bash
# Build routes.manifest.json from a sitemap
ddev exec php scripts/manifest.php from-sitemap \
  --url=https://staging.example.com/sitemap.xml \
  --out=profiles/my-project/routes.manifest.json

# Apply profile + preset → writes config.json
ddev exec php scripts/apply-profile.php \
  --profile=profiles/my-project \
  --preset=regression
```

### 2. Run Preflight (HTTP Check)

```bash
ddev exec php scripts/preflight.php \
  --manifest=profiles/my-project/routes.manifest.json \
  --reference=https://www.example.com \
  --test=https://staging.example.com
```

### 3. Generate Scenarios & Run BackstopJS

```bash
# Generate BackstopJS batches directly from the manifest
ddev exec php create-backstop-scenarios.php \
  --manifest=profiles/my-project/routes.manifest.json \
  --reference=https://www.example.com \
  --test=https://staging.example.com

# Activate next batch, capture reference (Live), then test (Staging)
ddev exec php manage-scenarios.php next
ddev exec backstop reference --config ./backstop.js
ddev exec backstop test --config ./backstop.js
```

> **Important:** `--reference` is always **Live** (the baseline). `--test` is always **Staging / Local**.

### 4. Run DOM Content Triage

Triage visits Live and Staging in headless Chromium to check main-content text (with word counts), images, PDFs, page structure, image box sizes, and accessibility skip-link labels:

```bash
# Desktop only (fastest for review)
ddev exec php scripts/triage.php run \
  --manifest=profiles/my-project/routes.manifest.json \
  --reference=https://www.example.com \
  --test=https://staging.example.com \
  --viewport=desktop

# Or all viewports (mobile + desktop), optionally with --limit=N
ddev exec php scripts/triage.php run \
  --manifest=profiles/my-project/routes.manifest.json \
  --reference=https://www.example.com \
  --test=https://staging.example.com
```

### 5. Generate the Merge Report

```bash
# Desktop-only report (one combined row per page)
ddev exec php scripts/merge-report.php \
  --manifest=profiles/my-project/routes.manifest.json \
  --viewport=desktop

# All viewports
ddev exec php scripts/merge-report.php \
  --manifest=profiles/my-project/routes.manifest.json
```

Outputs `backstop_data/merge-report.html` and `backstop_data/merge-report.json`. If preflight or triage JSON is missing, `merge-report.php` can run them automatically (pass `--skip-preflight` or `--skip-triage` to skip).

### 6. Archive a Run (Optional)

```bash
ddev exec php scripts/archive-run.php --zip
```

---

## How to Read the Merge Report

The report combines BackstopJS screenshots and DOM triage checks into **one row per page and screen size** (no duplicate triage rows when Backstop covers the page).

### Results

| Result | Meaning |
|--------|---------|
| **Fail** | Something important differs: missing content/images/PDFs, real word mismatch, image size change (>10px), or visual diff above threshold. |
| **Warn** | Smaller difference (e.g. layout height drift or accessibility skip-link label mismatch) — worth a look, not always a bug. |
| **Review** | Page is in the `ignore` / review-only class (e.g. dynamic content). |
| **Pass** | Close enough to ignore. |

### Fail Reasons & Built-in Noise Filters

When you click **Fail**, reason chips appear inline so you can filter by issue type:

- **Content Missing** — A page section/structure is missing or HTTP status differs.
- **Image Missing** — An image on Live is missing on Staging (host & PageSpeed URLs are normalized).
- **PDF Missing** — A PDF linked on Live is missing on Staging.
- **Extra on staging** — Staging has extra files or sections that Live does not.
- **Image size** — Same image renders at a different size (**gaps ≤ 10px are ignored**).
- **Per page missing Image count / Image/PDF** — File counts or mixed image/PDF sets differ.
- **Word mismatch** — Visible main-content text differs (shows Live vs Staging **word counts**; skip-link chrome is separated).
- **Accessibility labels** — Skip links or a11y labels differ (e.g. German vs English). Shown as its own card and triggers **Warn** rather than a false Word mismatch.
- **Page height** — Staging is taller or shorter (**gaps ≤ 15px height / ≤ 10px width are ignored** as layout noise).
- **Visual difference** — Pixel diff above threshold without a specific content/file flag.

### Reviewer Features

- **Table & Browse views** — Click any row in Table view (or switch to Browse) to see the Reason badge, status pills, finding cards, and Live / Staging / Difference screenshots side by side.
- **Accept / Reject** — Mark decisions per page (stored locally in your browser via `localStorage`) and toggle **Hide accepted** or **Hide pass**.
- **Built-in Help** — Click **How to read this report** at the top of the report for a plain-language guide.

---

## Classic Crawler / Sitemap Mode (Without Profiles)

You can still run the original 3-step CLI flow without a profile:

```bash
# 1. Collect URLs from sitemap (or --url=https://www.example.com to crawl)
ddev exec php crawler.php --sitemap https://www.example.com/sitemap.xml

# 2. Generate batched scenarios (40 URLs per batch by default)
ddev exec php create-backstop-scenarios.php \
  --reference=https://www.example.com \
  --test=https://example.ddev.site

# 3. Run batches interactively
ddev exec php manage-scenarios.php auto
```

---

## Configuration (`config.json`)

Copy `config.example.json` to `config.json` (or run `ddev exec php setup.php` / `scripts/apply-profile.php`).

| Option | Default | Description |
|--------|---------|-------------|
| `projectId` | `"example-project"` | Project identifier |
| `comparisonPreset` | `"regression"` | Preset name (`regression` or `audit`) |
| `thresholdsByClass` | `control: 10, hub: 20, content: 40` | Visual diff % threshold per route class |
| `chunkSize` | `40` | URLs per BackstopJS scenario batch |
| `scenarios.removeSelectors` | `["#CybotCookiebotDialog"]` | Elements removed before screenshots (cookie banners, modals) |
| `scenarios.hideSelectors` | `[]` | Elements hidden before screenshots (timestamps, live widgets) |
| `scenarios.delay` | `5000` | Wait time (ms) before screenshot |
| `scenarios.requireSameDimensions` | `false` | Keep `false` so minor height drift does not fail every page |
| `viewports` | phone / tablet / desktop | Screen sizes for BackstopJS |

---

## Self-Checks (Offline, No Network)

Verify merge classification and content-diff logic after any code change:

```bash
ddev exec php scripts/fixtures/merge-selfcheck.php
node scripts/fixtures/content-diff-selfcheck.mjs
```

---

## Directory Structure

```
.
├── gui/                          # 5-step browser GUI + SSE API + /gui/merge-report.php
├── lang/                         # English (en.json) & German (de.json) translations
├── profiles/                     # Presets (_presets/) + example-project/ template
├── scripts/
│   ├── apply-profile.php         # Apply profile + preset to config.json
│   ├── manifest.php              # Build routes.manifest.json from sitemap / export URLs
│   ├── preflight.php             # HTTP status matrix (Live vs Staging)
│   ├── triage.php                # CLI wrapper for triage-compare.mjs & Manus import
│   ├── triage-compare.mjs        # Puppeteer DOM content, asset, image-size & a11y compare
│   ├── merge-report.php          # Combines Backstop + preflight + triage → HTML/JSON report
│   ├── archive-run.php           # Packages a run into a ZIP
│   ├── templates/                # Merge report HTML template & design system doc
│   └── fixtures/                 # Offline self-check tests
├── src/Profile.php               # Shared profile, manifest & threshold helpers
├── backstop.js                   # BackstopJS config (reads config.json)
├── crawler.php                   # Sitemap parser & recursive crawler
├── create-backstop-scenarios.php # Scenario batch generator
├── manage-scenarios.php          # Pending / active / done batch queue manager
└── setup.php                     # Interactive CLI config wizard
```

---

## Troubleshooting

- **"No scenarios found in active directory"** → Run `ddev exec php manage-scenarios.php next`.
- **"No reference images found"** → Run `ddev exec backstop reference --config ./backstop.js` before `backstop test`.
- **Cookie banners cause false diffs** → Add their CSS selectors to `removeSelectors` in `site.profile.json` or `config.json`.
- **Need to start fresh** → In GUI Step 5 click cleanup/reset, or run `ddev exec php manage-scenarios.php reset`.

---

## License

MIT License — see [LICENSE](LICENSE).
