#!/usr/bin/env node
/**
 * Offline assert for triage content diff (no network).
 *   node scripts/fixtures/content-diff-selfcheck.mjs
 */
import crypto from 'crypto';
// ponytail: mirrors triage-compare.mjs diff rules offline (no ESM export yet).

function sha256(t) {
  return crypto.createHash('sha256').update(t, 'utf8').digest('hex');
}

function assetKey(url) {
  let raw = String(url || '');
  try {
    raw = new URL(raw).pathname;
  } catch (_) {
    raw = raw.split('?')[0];
  }
  let base = raw.split('/').pop() || raw;
  base = base.replace(/\.(jpe?g|png|gif|svg|webp|pdf)\.pagespeed\.[a-z0-9]+\.[a-zA-Z0-9]+\.\1$/i, '.$1');
  base = base.replace(/\.pagespeed\.[a-z0-9.]+$/i, '');
  base = base.replace(/^csm_/i, '').replace(/_[a-f0-9]{8,}(?=\.[a-z0-9]+$)/i, '');
  return base.toLowerCase();
}

const SIZE_TOLERANCE_PX = 10;

function diffContent(liveContent, stagingContent) {
  const flags = [];
  const liveText = liveContent?.textNorm || '';
  const stageText = stagingContent?.textNorm || '';
  const liveHash = liveContent?.textHash || sha256(liveText);
  const stageHash = stagingContent?.textHash || sha256(stageText);
  if (liveHash !== stageHash) flags.push('text_mismatch');

  const liveA11y = liveContent?.a11ySkipLabels || [];
  const stageA11y = stagingContent?.a11ySkipLabels || [];
  if (liveA11y.join('\n') !== stageA11y.join('\n')) flags.push('a11y_mismatch');

  const liveAssets = new Set((liveContent?.assets || []).map(assetKey));
  const stageAssets = new Set((stagingContent?.assets || []).map(assetKey));
  const missing = [...liveAssets].filter((a) => !stageAssets.has(a));
  const extra = [...stageAssets].filter((a) => !liveAssets.has(a));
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
      break;
    }
  }

  const stype = (fp) => {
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
  };
  const typeSet = (list) => {
    const s = new Set();
    for (const fp of list || []) {
      const t = stype(fp);
      if (t) s.add(t);
    }
    return [...s].sort();
  };
  const liveT = typeSet(liveContent?.structure);
  const stageT = typeSet(stagingContent?.structure);
  if (liveT.some((t) => !stageT.includes(t)) || stageT.some((t) => !liveT.includes(t))) {
    flags.push('structure_mismatch');
  }
  return [...new Set(flags)];
}

let failed = 0;
function assert(name, cond) {
  if (!cond) {
    console.log('FAIL', name);
    failed++;
  } else {
    console.log('OK  ', name);
  }
}

assert(
  'text mismatch',
  diffContent(
    { textNorm: 'Hallo auf Deutsch', assets: [], images: [], structure: [] },
    { textNorm: 'Hello in English', assets: [], images: [], structure: [] }
  ).includes('text_mismatch')
);

assert(
  'pdf missing',
  diffContent(
    { textNorm: 'same', textHash: sha256('same'), assets: ['https://a.example/doc.pdf'], images: [], structure: [] },
    { textNorm: 'same', textHash: sha256('same'), assets: [], images: [], structure: [] }
  ).includes('asset_missing')
);

assert(
  'pagespeed host-agnostic match',
  !diffContent(
    {
      textNorm: 'same',
      textHash: sha256('same'),
      assets: ['https://live.example/typo3conf/ext/wblb/Resources/Public/Images/logo.png'],
      images: [],
      structure: [],
    },
    {
      textNorm: 'same',
      textHash: sha256('same'),
      assets: ['https://stage.example/_assets/abc/Images/logo.png.pagespeed.ce.XxXx.png'],
      images: [],
      structure: [],
    }
  ).includes('asset_missing')
);

assert(
  'image size >10px',
  diffContent(
    {
      textNorm: 'same',
      textHash: sha256('same'),
      assets: [],
      images: [{ src: 'https://a.example/fileadmin/g.jpg', w: 400, h: 300 }],
      structure: [],
    },
    {
      textNorm: 'same',
      textHash: sha256('same'),
      assets: [],
      images: [{ src: 'https://b.example/fileadmin/g.jpg', w: 400, h: 200 }],
      structure: [],
    }
  ).includes('image_size_mismatch')
);

assert(
  'image size ≤10px ok',
  !diffContent(
    {
      textNorm: 'same',
      textHash: sha256('same'),
      assets: [],
      images: [{ src: 'https://a.example/fileadmin/g.jpg', w: 400, h: 300 }],
      structure: [],
    },
    {
      textNorm: 'same',
      textHash: sha256('same'),
      assets: [],
      images: [{ src: 'https://b.example/fileadmin/g.jpg', w: 400, h: 305 }],
      structure: [],
    }
  ).includes('image_size_mismatch')
);

assert(
  'structure missing carousel',
  diffContent(
    { textNorm: 'same', textHash: sha256('same'), assets: [], images: [], structure: ['div|#carousel-1|carousel', 'div|#c11|frame-default'] },
    { textNorm: 'same', textHash: sha256('same'), assets: [], images: [], structure: ['div|#c11|frame-default'] }
  ).includes('structure_mismatch')
);

assert(
  'structure uid noise ignored',
  !diffContent(
    { textNorm: 'same', textHash: sha256('same'), assets: [], images: [], structure: ['div|#c19|frame-default'] },
    { textNorm: 'same', textHash: sha256('same'), assets: [], images: [], structure: ['div|#c999|frame-default'] }
  ).includes('structure_mismatch')
);

assert(
  'a11y skip labels differ',
  diffContent(
    {
      textNorm: 'same',
      textHash: sha256('same'),
      a11ySkipLabels: ['Zum Hauptinhalt springen'],
      assets: [],
      images: [],
      structure: [],
    },
    {
      textNorm: 'same',
      textHash: sha256('same'),
      a11ySkipLabels: ['Skip to main content'],
      assets: [],
      images: [],
      structure: [],
    }
  ).includes('a11y_mismatch')
);

assert(
  'a11y same labels ok',
  !diffContent(
    {
      textNorm: 'same',
      textHash: sha256('same'),
      a11ySkipLabels: ['Skip to main content'],
      assets: [],
      images: [],
      structure: [],
    },
    {
      textNorm: 'same',
      textHash: sha256('same'),
      a11ySkipLabels: ['Skip to main content'],
      assets: [],
      images: [],
      structure: [],
    }
  ).includes('a11y_mismatch')
);

process.exit(failed ? 1 : 0);
