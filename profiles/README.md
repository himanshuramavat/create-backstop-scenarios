# Comparison profiles

Site-agnostic staging vs live setup. Each project gets a folder:

```
profiles/<projectId>/
  routes.manifest.json   # canonical path list + classes
  site.profile.json      # selectors, cookies, known diffs
  cookies.json           # optional consent cookies for both hosts
```

Shared presets live in `_presets/`:

- `comparison.regression.json` — frequent visual gate
- `comparison.audit.json` — stricter pre-release thresholds
- `selector-bundles.json` — named CMP selector packs

See README section **Staging vs live workflow**.
