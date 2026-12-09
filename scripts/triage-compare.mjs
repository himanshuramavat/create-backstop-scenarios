#!/usr/bin/env node
/**
 * Full-page staging vs live triage (Puppeteer) + DOM content compare.
 * Emits triage.json compatible with merge-report.php / Manus importer shape.
 *
 *   PUPPETEER_EXECUTABLE_PATH=/usr/bin/chromium node scripts/triage-compare.mjs \
 *     --manifest=profiles/example-project/routes.manifest.json \
 *     --reference=https://www.example.com \
 *     --test=https://staging.example.com \
 *     --out=backstop_data/triage.json \
 *     [--viewport=desktop|mobile] [--limit=N]
 */
import fs from 'fs';
import path from 'path';
import crypto from 'crypto';
import { fileURLToPath } from 'url';
import { createRequire } from 'module';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(__dirname, '..');
const require = createRequire(import.meta.url);
const SIZE_TOLERANCE_PX = 10;
const FILE_EXT_RE = /\.(pdf|docx?|xlsx?|pptx?|zip|rar|7z|mp4|webm|mov|mp3|wav|csv|rtf)(\?|#|$)/i;

function parseArgs(argv) {
  const opts = {};
  for (const a of argv.slice(2)) {
    if (a.startsWith('--') && a.includes('=')) {
      const [k, v] = a.slice(2).split('=', 2);
      opts[k] = v;
    }
  }
  return opts;
}

function normalizePath(p) {
  try {
    if (/^https?:\/\//i.test(p)) {
      const u = new URL(p);
      p = u.pathname || '/';
    }
  } catch (_) {}
  if (!p.startsWith('/')) p = '/' + p;
  if (p.length > 1 && p.endsWith('/')) p = p.replace(/\/+$/, '');
  return p || '/';
}

function joinUrl(base, p) {
  base = base.replace(/\/+$/, '');
  p = normalizePath(p);
  return p === '/' ? base + '/' : base + p;
}

async function loadPuppeteer() {
  const candidates = [
    path.join(ROOT, 'node_modules/puppeteer'),
    '/usr/local/n/lib/node_modules/backstopjs/node_modules/puppeteer',
    '/usr/local/n/lib/node_modules/puppeteer',
  ];
  for (const c of candidates) {
    try {
      return require(c);
    } catch (_) {}
  }
  try {
    return (await import('puppeteer')).default;
  } catch (e) {
    throw new Error('Cannot load puppeteer. Run inside DDEV with Backstop installed. ' + e.message);
  }
}

function sha256(text) {
  return crypto.createHash('sha256').update(text, 'utf8').digest('hex');
}

/** Host-agnostic key; strips PageSpeed + TYPO3 _processed_/csm_ noise */
function assetKey(url) {
  let raw = String(url || '');
  try {
    raw = new URL(raw).pathname;
  } catch (_) {
    raw = raw.split('?')[0];
  }
  let base = raw.split('/').pop() || raw;
  // file.jpg.pagespeed.ce.HASH.jpg → file.jpg
  base = base.replace(/\.(jpe?g|png|gif|svg|webp|pdf)\.pagespeed\.[a-z0-9]+\.[a-zA-Z0-9]+\.\1$/i, '.$1');
  base = base.replace(/\.pagespeed\.[a-z0-9.]+$/i, '');
  base = base.replace(/^csm_/i, '').replace(/_[a-f0-9]{8,}(?=\.[a-z0-9]+$)/i, '');
  return base.toLowerCase();
}

function structureType(fp) {
  const s = String(fp);
  if (!/#c\d+/i.test(s) && !/carousel/i.test(s) && !/gallery/i.test(s)) return null;
  let m = s.match(/\b(ce-[\w-]+)/i);
  if (m) return m[1].toLowerCase();
  if (/gallery/i.test(s)) return 'gallery';
  if (/carousel/i.test(s)) return 'carousel';
  m = s.match(/frame-layout-([\w-]+)/i);
  if (m) return 'layout-' + m[1].toLowerCase();
  if (/\bframe-default\b/i.test(s) || /#c\d+/i.test(s)) return 'frame';
  return null;
}

function structureTypeSet(list) {
  const set = new Set();
  for (const fp of list || []) {
    const t = structureType(fp);
    if (t) set.add(t);
  }
  return [...set].sort();
}

/** Strip a11y skip links (DE/EN) that pollute body/main text compares. */
function stripChromeText(s) {
  return String(s || '')
    .replace(
      /(Zum Hauptinhalt springen|Skip to main navigation|Skip to main content|Skip to page footer)/gi,
      ' '
    )
    .replace(/\s+/g, ' ')
    .trim();
}

function wordCount(s) {
  const t = String(s || '').trim();
  if (!t) return 0;
  return t.split(/\s+/).filter(Boolean).length;
}

/**
 * Diff two content snapshots from captureMeta().data.content
 * @returns {{ flags: string[], contentDiff: object }}
 */
function diffContent(liveContent, stagingContent) {
  const flags = [];
  const contentDiff = {
    text: null,
    a11y: null,
    assets: { missing: [], extra: [], liveCount: 0, stagingCount: 0 },
    images: { sizeMismatches: [] },
    structure: { missing: [], extra: [], liveCount: 0, stagingCount: 0 },
  };

  const liveText = liveContent?.textNorm || '';
  const stageText = stagingContent?.textNorm || '';
  const liveHash = liveContent?.textHash || sha256(liveText);
  const stageHash = stagingContent?.textHash || sha256(stageText);
  const liveWords = liveContent?.textWords ?? wordCount(liveText);
  const stageWords = stagingContent?.textWords ?? wordCount(stageText);
  contentDiff.text = {
    liveHash,
    stagingHash: stageHash,
    liveLength: liveText.length,
    stagingLength: stageText.length,
    liveWords,
    stagingWords: stageWords,
  };
  if (liveHash !== stageHash) {
    flags.push('text_mismatch');
    // first differing window for reviewers (not full page)
    let i = 0;
    const lim = Math.min(liveText.length, stageText.length);
    while (i < lim && liveText[i] === stageText[i]) i++;
    contentDiff.text.snippetLive = liveText.slice(Math.max(0, i - 20), i + 80);
    contentDiff.text.snippetStaging = stageText.slice(Math.max(0, i - 20), i + 80);
  }

  const liveA11y = liveContent?.a11ySkipLabels || [];
  const stageA11y = stagingContent?.a11ySkipLabels || [];
  contentDiff.a11y = { live: liveA11y, staging: stageA11y };
  if (liveA11y.join('\n') !== stageA11y.join('\n')) {
    flags.push('a11y_mismatch');
  }

  const liveAssets = new Set((liveContent?.assets || []).map(assetKey));
  const stageAssets = new Set((stagingContent?.assets || []).map(assetKey));
  contentDiff.assets.liveCount = liveAssets.size;
  contentDiff.assets.stagingCount = stageAssets.size;
  const missing = [...liveAssets].filter((a) => !stageAssets.has(a));
  const extra = [...stageAssets].filter((a) => !liveAssets.has(a));
  contentDiff.assets.missing = missing.slice(0, 5);
  contentDiff.assets.extra = extra.slice(0, 5);
  if (liveAssets.size !== stageAssets.size) flags.push('asset_count_mismatch');
  if (missing.length) flags.push('asset_missing');
  if (extra.length) flags.push('asset_extra');

  const isContentImage = (im) => {
    const src = im?.src || '';
    if (!src || /\.svg(\?|$)/i.test(src)) return false;
    return /\/fileadmin\/|\/user_upload\/|\/media\//i.test(src);
  };
  const liveImgs = (liveContent?.images || []).filter(isContentImage);
  const stageImgs = (stagingContent?.images || []).filter(isContentImage);
  const stageByKey = new Map();
  for (const im of stageImgs) {
    const k = assetKey(im.src);
    if (!stageByKey.has(k)) stageByKey.set(k, []);
    stageByKey.get(k).push(im);
  }
  for (const im of liveImgs) {
    const k = assetKey(im.src);
    const bucket = stageByKey.get(k);
    const other = bucket && bucket.length ? bucket.shift() : null;
    if (!other) continue;
    const dw = Math.abs((im.w || 0) - (other.w || 0));
    const dh = Math.abs((im.h || 0) - (other.h || 0));
    if (dw > SIZE_TOLERANCE_PX || dh > SIZE_TOLERANCE_PX) {
      flags.push('image_size_mismatch');
      if (contentDiff.images.sizeMismatches.length < 5) {
        contentDiff.images.sizeMismatches.push({
          src: k,
          live: { w: im.w, h: im.h },
          staging: { w: other.w, h: other.h },
          delta: { w: other.w - im.w, h: other.h - im.h },
        });
      }
    }
  }

  const liveTypes = structureTypeSet(liveContent?.structure);
  const stageTypes = structureTypeSet(stagingContent?.structure);
  contentDiff.structure.liveCount = liveTypes.length;
  contentDiff.structure.stagingCount = stageTypes.length;
  contentDiff.structure.liveTypes = liveTypes;
  contentDiff.structure.stagingTypes = stageTypes;
  const structMissing = liveTypes.filter((t) => !stageTypes.includes(t));
  const structExtra = stageTypes.filter((t) => !liveTypes.includes(t));
  contentDiff.structure.missing = structMissing.slice(0, 5);
  contentDiff.structure.extra = structExtra.slice(0, 5);
  if (structMissing.length || structExtra.length) {
    flags.push('structure_mismatch');
  }

  return { flags: [...new Set(flags)], contentDiff };
}

async function captureMeta(page, url) {
  let resp = await page.goto(url, { waitUntil: 'networkidle2', timeout: 90000 }).catch(() => null);
  if (!resp) {
    resp = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 90000 }).catch((e) => ({
      ok: () => false,
      status: () => 0,
      _err: e,
    }));
  }
  await page
    .addStyleTag({
      content: '*,*::before,*::after{animation:none!important;transition:none!important;caret-color:transparent!important;}',
    })
    .catch(() => {});
  await new Promise((r) => setTimeout(r, 2000));
  // scroll to trigger lazy images
  await page
    .evaluate(async () => {
      const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
      const h = Math.max(document.body?.scrollHeight || 0, document.documentElement?.scrollHeight || 0);
      for (let y = 0; y < h; y += Math.max(400, window.innerHeight)) {
        window.scrollTo(0, y);
        await sleep(80);
      }
      window.scrollTo(0, 0);
      await sleep(200);
    })
    .catch(() => {});
  await page
    .evaluate(() => {
      document.body?.classList.remove('modal-open');
      document.querySelectorAll('.modal-backdrop,#cookieman-modal').forEach((el) => el.remove());
    })
    .catch(() => {});

  const status = typeof resp.status === 'function' ? resp.status() : 0;
  const data = await page.evaluate((fileExtSource) => {
    const FILE_EXT = new RegExp(fileExtSource, 'i');
    const abs = (raw) => {
      if (!raw) return null;
      try {
        return new URL(raw, location.href).href;
      } catch (_) {
        return null;
      }
    };
    const root =
      document.querySelector('#page-content, main, .bp-page-content, [role="main"]') || document.body;
    // Keep a11y skip links as their own signal; strip them from main content text only
    const SKIP_RE =
      /skip to|hauptinhalt springen|zum hauptinhalt|skip navigation|zum inhalt|skip to page footer/i;
    const stripChrome = (s) =>
      String(s || '')
        .replace(
          /(Zum Hauptinhalt springen|Skip to main navigation|Skip to main content|Skip to page footer)/gi,
          ' '
        )
        .replace(/\s+/g, ' ')
        .trim();
    let textNorm = stripChrome(root?.innerText || '');
    const a11ySkipLabels = [];
    document.querySelectorAll('a').forEach((a) => {
      const t = ((a.innerText || a.getAttribute('aria-label') || '') + '').replace(/\s+/g, ' ').trim();
      if (t && SKIP_RE.test(t) && !a11ySkipLabels.includes(t)) a11ySkipLabels.push(t);
    });

    const assets = [];
    const pushAsset = (u) => {
      if (u && !assets.includes(u)) assets.push(u);
    };
    const scope = root || document;
    scope.querySelectorAll('img[src]').forEach((el) => pushAsset(abs(el.getAttribute('src'))));
    scope.querySelectorAll('source[src]').forEach((el) => pushAsset(abs(el.getAttribute('src'))));
    scope.querySelectorAll('source[srcset],img[srcset]').forEach((el) => {
      const ss = el.getAttribute('srcset') || '';
      const first = ss.split(',')[0]?.trim().split(/\s+/)[0];
      pushAsset(abs(first));
    });
    scope.querySelectorAll('video[src]').forEach((el) => pushAsset(abs(el.getAttribute('src'))));
    scope.querySelectorAll('a[href]').forEach((el) => {
      const href = el.getAttribute('href') || '';
      if (FILE_EXT.test(href)) pushAsset(abs(href));
    });
    scope.querySelectorAll('embed[src],object[data],iframe[src]').forEach((el) => {
      const u = abs(el.getAttribute('src') || el.getAttribute('data') || '');
      if (u && FILE_EXT.test(u)) pushAsset(u);
    });

    const images = [...scope.querySelectorAll('img')]
      .map((el) => {
        const r = el.getBoundingClientRect();
        return {
          src: abs(el.currentSrc || el.getAttribute('src') || '') || '',
          w: Math.round(r.width),
          h: Math.round(r.height),
        };
      })
      .filter((im) => im.src && (im.w > 0 || im.h > 0));

    const structure = [];
    const seen = new Set();
    const walk = (el, depth) => {
      if (!el || depth > 8) return;
      for (const child of el.children) {
        const tag = child.tagName.toLowerCase();
        if (['script', 'style', 'noscript', 'svg', 'path'].includes(tag)) continue;
        const id = child.id || '';
        const classes = [...child.classList]
          .filter((c) => /^(ce-|frame-|gallery|carousel)/i.test(c))
          .sort()
          .slice(0, 6);
        const isContent =
          classes.length > 0 ||
          /^(page-content|carousel)/i.test(id) ||
          /frame-|ce-|gallery|carousel/i.test(child.className || '');
        if (isContent) {
          const fp = [tag, id ? '#' + id : '', classes.join('.')].filter(Boolean).join('|');
          if (!seen.has(fp) && /frame-|ce-|gallery|carousel|page-content/i.test(fp)) {
            seen.add(fp);
            structure.push(fp);
          }
        }
        walk(child, depth + 1);
      }
    };
    walk(root, 0);

    return {
      title: document.title || '',
      lang: document.documentElement.lang || '',
      h1: [...document.querySelectorAll('h1')].map((el) => el.innerText.trim()).filter(Boolean),
      textLength: textNorm.length,
      content: {
        textNorm,
        a11ySkipLabels,
        assets,
        images,
        structure,
      },
    };
  }, FILE_EXT_RE.source);

  // Hash in Node; drop full text from persisted data
  const textNorm = stripChromeText(data.content?.textNorm || '');
  const textHash = sha256(textNorm);
  const textWords = wordCount(textNorm);
  const a11ySkipLabels = data.content?.a11ySkipLabels || [];
  data.content = {
    textHash,
    textLength: textNorm.length,
    textWords,
    textScope: 'main',
    textNorm, // temporary for diff; stripped before write
    a11ySkipLabels,
    assets: data.content?.assets || [],
    images: data.content?.images || [],
    structure: data.content?.structure || [],
  };
  data.textLength = textNorm.length;
  data.textWords = textWords;

  const shot = await page.screenshot({ fullPage: true, type: 'png' });
  return { status, data, shot, _textNorm: textNorm };
}

function persistableData(data) {
  const content = data.content || {};
  return {
    title: data.title,
    lang: data.lang,
    h1: data.h1,
    textLength: data.textLength,
    textWords: data.textWords ?? content.textWords,
    content: {
      textHash: content.textHash,
      textLength: content.textLength,
      textWords: content.textWords,
      textScope: content.textScope || 'main',
      a11ySkipLabels: content.a11ySkipLabels || [],
      assets: content.assets,
      images: content.images,
      structure: content.structure,
    },
  };
}

async function main() {
  const opts = parseArgs(process.argv);
  if (!opts.manifest || !opts.reference || !opts.test) {
    console.error('Required: --manifest= --reference= --test= [--out=] [--viewport=desktop|mobile] [--limit=N]');
    process.exit(1);
  }
  const manifestPath = path.isAbsolute(opts.manifest) ? opts.manifest : path.join(ROOT, opts.manifest);
  const manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
  const paths = (manifest.paths || []).map(normalizePath);
  const limit = opts.limit ? parseInt(opts.limit, 10) : paths.length;
  const allViewports = [
    { label: 'mobile', width: 390, height: 844 },
    { label: 'desktop', width: 1440, height: 1000 },
  ];
  const vpFilter = (opts.viewport || '').toLowerCase().trim();
  const viewports = vpFilter
    ? allViewports.filter((v) => v.label === vpFilter || (vpFilter === 'phone' && v.label === 'mobile'))
    : allViewports;
  if (!viewports.length) {
    console.error('Unknown --viewport= (use desktop or mobile)');
    process.exit(1);
  }
  const outFile = opts.out
    ? path.isAbsolute(opts.out)
      ? opts.out
      : path.join(ROOT, opts.out)
    : path.join(ROOT, 'backstop_data/triage.json');
  const shotDir = path.join(path.dirname(outFile), 'triage_shots');
  fs.mkdirSync(shotDir, { recursive: true });

  const puppeteer = await loadPuppeteer();
  const browser = await puppeteer.launch({
    executablePath: process.env.PUPPETEER_EXECUTABLE_PATH || '/usr/bin/chromium',
    headless: 'new',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage'],
  });

  let cookieList = [];
  if (opts.cookies) {
    const cPath = path.isAbsolute(opts.cookies) ? opts.cookies : path.join(ROOT, opts.cookies);
    if (fs.existsSync(cPath)) {
      cookieList = JSON.parse(fs.readFileSync(cPath, 'utf8'));
    }
  } else {
    // Auto-load profile cookies next to manifest if present
    const sibling = path.join(path.dirname(manifestPath), 'cookies.json');
    if (fs.existsSync(sibling)) {
      cookieList = JSON.parse(fs.readFileSync(sibling, 'utf8'));
    }
  }

  const routes = [];
  try {
    for (const p of paths.slice(0, limit)) {
      for (const vp of viewports) {
        const page = await browser.newPage();
        await page.setViewport({ width: vp.width, height: vp.height });
        if (cookieList.length) {
          const mapped = cookieList.map((c) => ({
            name: c.name,
            value: String(c.value),
            domain: c.domain,
            path: c.path || '/',
            expires: c.expirationDate ? Math.floor(c.expirationDate) : undefined,
            httpOnly: !!c.httpOnly,
            secure: !!c.secure,
            sameSite: c.sameSite === 'Strict' || c.sameSite === 'Lax' || c.sameSite === 'None' ? c.sameSite : undefined,
          }));
          await page.setCookie(...mapped).catch(() => {});
        }
        const liveUrl = joinUrl(opts.reference, p);
        const stagingUrl = joinUrl(opts.test, p);
        console.log(`${vp.label} ${p}`);
        const live = await captureMeta(page, liveUrl);
        const staging = await captureMeta(page, stagingUrl);

        const { flags, contentDiff } = diffContent(live.data.content, staging.data.content);

        const slug = (vp.label + '__' + (p === '/' ? 'home' : p.replace(/\//g, '_').replace(/^_/, ''))).replace(
          /_+/g,
          '_'
        );
        const livePng = path.join(shotDir, `${slug}__live.png`);
        const stagingPng = path.join(shotDir, `${slug}__staging.png`);
        fs.writeFileSync(livePng, live.shot);
        fs.writeFileSync(stagingPng, staging.shot);

        let diffPercent = 0;
        const ratio =
          Math.min(live.shot.length, staging.shot.length) / Math.max(live.shot.length, staging.shot.length || 1);
        diffPercent = Math.round((1 - ratio) * 10000) / 100;
        try {
          const PNG = require('pngjs').PNG;
          const imgL = PNG.sync.read(live.shot);
          const imgS = PNG.sync.read(staging.shot);
          const w = Math.min(imgL.width, imgS.width);
          const h = Math.min(imgL.height, imgS.height);
          let changed = 0;
          let total = 0;
          for (let y = 0; y < h; y++) {
            for (let x = 0; x < w; x++) {
              const iL = (imgL.width * y + x) << 2;
              const iS = (imgS.width * y + x) << 2;
              total++;
              if (
                Math.abs(imgL.data[iL] - imgS.data[iS]) > 16 ||
                Math.abs(imgL.data[iL + 1] - imgS.data[iS + 1]) > 16 ||
                Math.abs(imgL.data[iL + 2] - imgS.data[iS + 2]) > 16
              ) {
                changed++;
              }
            }
          }
          diffPercent = total ? Math.round((10000 * changed) / total) / 100 : 0;
        } catch (_) {
          // keep heuristic
        }

        routes.push({
          path: p,
          viewport: vp.label,
          staging: { url: stagingUrl, status: staging.status, data: persistableData(staging.data) },
          live: { url: liveUrl, status: live.status, data: persistableData(live.data) },
          visual: {
            width: vp.width,
            height: vp.height,
            diff_percent: diffPercent,
          },
          screenshots: { live: livePng, staging: stagingPng },
          flags,
          contentDiff,
        });
        await page.close();
      }
    }
  } finally {
    await browser.close();
  }

  // When filtering viewport, keep other viewports already in triage.json
  let merged = routes;
  if (vpFilter && fs.existsSync(outFile)) {
    try {
      const prev = JSON.parse(fs.readFileSync(outFile, 'utf8'));
      const labels = new Set(viewports.map((v) => v.label));
      const kept = (prev.routes || []).filter((r) => !labels.has(String(r.viewport || '').toLowerCase()));
      merged = [...kept, ...routes];
    } catch (_) {
      merged = routes;
    }
  }

  const out = {
    generatedAt: new Date().toISOString(),
    source: 'triage-compare',
    referenceBase: opts.reference,
    testBase: opts.test,
    viewportFilter: vpFilter || null,
    routes: merged,
  };
  fs.mkdirSync(path.dirname(outFile), { recursive: true });
  fs.writeFileSync(outFile, JSON.stringify(out, null, 2) + '\n');
  console.log(`Wrote ${outFile} (${routes.length} new, ${merged.length} total comparisons)`);
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
