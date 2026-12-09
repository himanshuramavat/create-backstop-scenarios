---
name: "Precision QA Console"
description: "Light-mode precision lab design system for BackstopJS Merge Report visual QA triage."
---

## Overview

A calm, high-density **Precision Lab / QA Console** designed for frontend developers and web integrators diagnosing visual regressions between staging and production. The interface prioritizes scannability, tabular precision, and unambiguous status signaling over decorative flourishes.

- **Audience:** Frontend engineers and QA integrators performing visual diff triage.
- **Personality:** Clinical, calm, high-signal, zero marketing fluff.
- **Style:** Clean white cards over cool slate neutrals (`#f1f5f9`), anchored by deep slate ink (`#0f172a`) and a focused teal accent (`#0f766e`).

## Colors

Cool slate neutrals form a quiet canvas so semantic status colors carry immediate diagnostic weight. Status hues are reserved strictly for test outcomes (`fail`, `warn`, `pass`, `review`) and preflight state.

- **Primary (Teal Accent):** `#0f766e` for active filter outlines, primary links, and focus rings.
- **Neutrals:** `#f1f5f9` page ground, `#ffffff` elevated card surfaces, `#0f172a` primary ink, `#475569` muted metadata, `#cbd5e1` hairline borders.
- **Semantic Status:** Fail (`#dc2626`), Warn (`#d97706`), Pass (`#16a34a`), Review (`#6366f1`), paired with soft tinted containers for high-contrast pills and callouts.

```yaml
colors:
  primary: "#0f766e"
  on-primary: "#ffffff"
  primary-container: "#ccfbf1"
  on-primary-container: "#115e59"
  surface: "#f1f5f9"
  surface-container-lowest: "#ffffff"
  surface-container-low: "#f8fafc"
  surface-container: "#e2e8f0"
  surface-container-high: "#cbd5e1"
  on-surface: "#0f172a"
  on-surface-variant: "#475569"
  outline: "#94a3b8"
  outline-variant: "#cbd5e1"
  fail: "#dc2626"
  on-fail: "#ffffff"
  fail-container: "#fef2f2"
  on-fail-container: "#991b1b"
  warn: "#d97706"
  on-warn: "#0f172a"
  warn-container: "#fffbeb"
  on-warn-container: "#92400e"
  pass: "#16a34a"
  on-pass: "#0f172a"
  pass-container: "#f0fdf4"
  on-pass-container: "#166534"
  review: "#6366f1"
  on-review: "#05070E"
  review-container: "#eef2ff"
  on-review-container: "#3730a3"
  row-selected: "#f0fdfa"
  scrim: "#0f172a"
```

## Typography

A technical superfamily pairing: **IBM Plex Sans** for crisp headings, table headers, and UI controls, paired with **IBM Plex Mono** for URLs, paths, diff percentages, thresholds, dimension deltas, and HTTP status codes. Every numeric cell uses `tabular-nums` for vertical alignment.

```yaml
typography:
  headline-lg:
    fontFamily: "IBM Plex Sans"
    fontSize: 24px
    fontWeight: 600
    lineHeight: 32px
    letterSpacing: -0.02em
  headline-md:
    fontFamily: "IBM Plex Sans"
    fontSize: 18px
    fontWeight: 600
    lineHeight: 24px
    letterSpacing: -0.01em
  title-sm:
    fontFamily: "IBM Plex Sans"
    fontSize: 14px
    fontWeight: 600
    lineHeight: 20px
    letterSpacing: 0em
  body-md:
    fontFamily: "IBM Plex Sans"
    fontSize: 14px
    fontWeight: 400
    lineHeight: 20px
    letterSpacing: 0em
  body-sm:
    fontFamily: "IBM Plex Sans"
    fontSize: 13px
    fontWeight: 400
    lineHeight: 18px
    letterSpacing: 0em
  label-lg:
    fontFamily: "IBM Plex Sans"
    fontSize: 13px
    fontWeight: 500
    lineHeight: 18px
    letterSpacing: 0em
  label-sm:
    fontFamily: "IBM Plex Sans"
    fontSize: 11px
    fontWeight: 600
    lineHeight: 16px
    letterSpacing: 0.04em
  mono-md:
    fontFamily: "IBM Plex Mono"
    fontSize: 13px
    fontWeight: 500
    lineHeight: 18px
    letterSpacing: 0em
  mono-sm:
    fontFamily: "IBM Plex Mono"
    fontSize: 12px
    fontWeight: 500
    lineHeight: 16px
    letterSpacing: 0em
```

## Layout & Spacing

Desktop-first fluid container (`max-w-[1440px]`) with `24px` page margins on desktop and `16px` on tablet. Information-dense tables use compact row padding (`10px` vertical, `12px` horizontal) while headers, meta banners, and expanded screenshot triage panels maintain generous `16px`–`24px` breathing room.

```yaml
spacing:
  gutter-xs: 4px
  gutter-sm: 8px
  gutter-md: 12px
  gutter-lg: 16px
  gutter-xl: 24px
  section: 20px
  page-margin: 24px
```

## Elevation & Depth

Flat, tactile lab surfaces separated by crisp `1px` borders (`outline-variant`) rather than heavy drop shadows. Subtle grid texture is restricted to the top page header only; content cards sit on clean white (`surface-container-lowest`) with minimal `0 1px 2px rgba(15, 23, 42, 0.04)` depth. Lightbox overlays use a dimmed slate scrim (`#0f172a` at 85% opacity) without backdrop blur.

## Shapes

Soft, technical corners (`8px`–`12px`) for cards and screenshot frames, `6px` for action pills and badges, and `9999px` for status summary chips.

```yaml
rounded:
  sm: 4px
  DEFAULT: 8px
  md: 10px
  lg: 12px
  full: 9999px
```

## Motion & Micro-interaction

Motion is subtle and functional—never playful. Row expansion, active chip outlines, and lightbox fades complete quickly without shifting surrounding layout geometry.

```yaml
motion:
  state-change:
    duration: 120ms
    delay: 0ms
    timingFunction: ease-out
  panel-expand:
    duration: 160ms
    delay: 0ms
    timingFunction: cubic-bezier(0.2, 0, 0, 1)
  lightbox-fade:
    duration: 150ms
    delay: 0ms
    timingFunction: ease-out
```

## Voice & Content Strategy

- **Tone:** Direct, diagnostic, factual.
- **Capitalisation:** Sentence case for UI labels, titles, and cause hints; uppercase (`FAIL`, `WARN`, `PASS`, `REVIEW`) for status badges only.
- **Numbers & Deltas:** Always monospace with `tabular-nums`, explicit sign on height deltas (`h+92`, `h-323`), and `–` for missing preflight values.
- **Negative Constraints:** No purple gradients, no Inter/Roboto/Arial fonts, no emoji clutter, no marketing hero sections, no backdrop blur on overlays.

## Components

Component implementations live as individual HTML sticker sheet files in
`components/`. Each file contains the canonical, styled HTML components with
`<!-- COMPONENT: name -->` comment markers. Read each file before use.

- **Button** → `@components/button.html` — `button-primary`, `button-icon`, `button-with-icon`
- **Card** → `@components/card.html` — `card-elevated`, `card-action`, `card-interactive`, `card-interactive-2`
- **Chip** → `@components/chip.html` — `chip-action`, `chip-input`, `chip-with-icon`
- **Table** → `@components/table.html` — `table-standard`, `table-interactive`, `table-selectable`
