'use strict';
// Scenario 3: the homepage top Slider (the "banner" home block) must keep each language's slide text and button URLs.
// The block has two modes, shown under 轮播内容 in the sidebar:
//   同步轮播图管理  (items_mode inherit)  every language shows its own records from 轮播图管理 (Banner management)
//   本页独立轮播    (items_mode custom)   the homepage document holds one shared list of slides; a non-default language
//                                         shows its saved override, else its banner record of the same translation
//                                         group, else the shared (default-language) value
// Rounds, each: edit in the sidebar → 保存草稿 → switch language → reopen → draft preview → 发布 → anonymous / and /en/.
//   Sync 1     Banner management, Chinese then English record of slide 2.
//   Custom A   English: slide 1 (Chinese and English button URLs identical) and slide 4 (added on this page, no English
//              banner record): title and first button URL.
//   Custom B   Chinese: the same two slides, plus the subtitle of slide 4, which English never saved (fallback).
//   Images     where the desktop and mobile images come from in each mode (observations).
//   Sync 2     back to 同步轮播图管理, then a slide edited from the English editor (which switches the block to 本页独立轮播).
const fs = require('node:fs');
const path = require('node:path');

const DEMO = { zh1: '数字化转型解决方案', en1: 'Digital Transformation Solutions', url1: '/about.html' };
const CUSTOM = { title: 'ZH-自定义幻灯', subtitle: 'ZH-自定义副标题', btn1_text: 'ZH-自定义按钮', btn1_url: '/zh-custom.html' };
const BM = { zh: { title: 'ZH-BM-标题', btn1_url: '/zh-bm.html' }, en: { title: 'EN-BM-TITLE', btn1_url: '/en-bm.html' } };
const EN = { s1: { title: 'EN-S1-TITLE', btn1_url: '/en-s1.html' }, s4: { title: 'EN-S4-TITLE', btn1_url: '/en-s4.html' } };
const ZH = { s1: { title: 'ZH-S1-标题', btn1_url: '/zh-s1.html' }, s4: { title: 'ZH-S4-标题', btn1_url: '/zh-s4.html', subtitle: 'ZH-S4-副标题' } };
const FORK_EN = { title: 'EN-FORK-TITLE', btn1_url: '/en-fork.html' };
const I18N = '_home_banner_i18n';
const LINK_KEYS = ['btn1_text', 'btn1_url', 'btn2_text', 'btn2_url', 'link_url', 'link_target'];
const actionOf = (request) => {
  const body = request.postData() || '';
  return new URLSearchParams(body).get('action') || (/name="action"\r?\n\r?\n(\w+)/.exec(body) || [])[1] || '';
};
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
/** Text and links of the slides, without the images. */
const textOf = (slides) => slides.map((s) => ({ title: s.title, subtitle: s.subtitle, buttons: s.buttons }));
const hrefOf = (slide, i = 0) => ((slide && slide.buttons[i]) || {}).href || '';
/**
 * The page a link points to. The built-in server has no rewrites, so the site writes /about.html as
 * /index.php?yk_route=page&slug=about, and on /en/ as the linked English page (slug=about-en&lang=en).
 */
const target = (href) => {
  const u = new URL(String(href || ''), 'http://x');
  return u.searchParams.get('slug') || u.pathname.split('/').pop().replace(/.html$/, '');
};
const goesTo = (href, url) => target(href) === target(url);
/** /about.html, or on /en/ its linked English page. */
const goesToAbout = (href) => /^about(-en)?$/.test(target(href));
const file = (url) => String(url || '').split(/[?#]/)[0].split('/').pop();

module.exports = async function sliderScenario({ site, label, browser, password, screens, fixture, say }) {
  const result = { scenario: 'home-slider-language-isolation', site: site.url, checks: [], observations: [], steps: {}, console_errors: [], api: [] };
  const check = (ok, name, detail) => {
    result.checks.push({ ok: !!ok, label: name, ...(detail === undefined ? {} : { detail }) });
    say(`  [${label}] ${ok ? 'PASS' : 'FAIL'} ${name}${ok || detail === undefined ? '' : ' ' + JSON.stringify(detail).slice(0, 900)}`);
    return !!ok;
  };
  const observe = (name, value) => { result.observations.push({ label: name, value }); say(`  [${label}] NOTE ${name}: ${JSON.stringify(value).slice(0, 500)}`); };
  const step = async (name, fn) => {
    try { result.steps[name] = (await fn()) || true; } catch (e) { result.steps[name] = { exception: String(e && e.message || e).slice(0, 800) }; check(false, `${name}: step completed`, result.steps[name].exception); }
  };
  const shotDir = path.join(screens, label);
  fs.mkdirSync(shotDir, { recursive: true });
  const stored = (name) => fixture(['slider-state'], name ? 'slider-' + name : undefined);
  const child = (host, i) => (((host || {}).children || [])[i] || {}).data || {};

  // ── anonymous visitors: desktop and phone ──
  const readSlides = (p) => p.evaluate(() => [...document.querySelectorAll('.banner-swiper .swiper-slide:not(.swiper-slide-duplicate)')].map((s) => {
    const text = (sel) => { const n = s.querySelector(sel); return n ? n.textContent.replace(/\s+/g, ' ').trim() : ''; };
    const img = s.querySelector('img');
    const mobile = s.querySelector('source[media="(max-width: 767px)"]:not([type])');
    return {
      title: text('h1, h2'), subtitle: text('[data-blox-banner-box] p'),
      buttons: [...s.querySelectorAll('[data-blox-banner-buttons] a')].map((a) => ({ text: a.textContent.replace(/\s+/g, ' ').trim(), href: a.getAttribute('href') })),
      image: img ? img.getAttribute('src') : '', image_mobile: mobile ? mobile.getAttribute('srcset').split(/[ ,]/)[0] : '', loaded: img ? img.currentSrc : '',
    };
  }));
  const visitor = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, deviceScaleFactor: 2 });
  for (const c of [visitor, phone]) await c.route((r) => r.origin !== site.url, (r) => r.abort());
  const vpage = await visitor.newPage();
  const ppage = await phone.newPage();
  const address = (lang) => site.url + (lang === 'en' ? '/en/' : '/');
  const publicSlides = async (lang, shotName) => {
    const response = await vpage.goto(address(lang), { waitUntil: 'load' });
    if (shotName) await vpage.screenshot({ path: path.join(shotDir, shotName) }).catch(() => {});
    return { status: response.status(), lang: await vpage.locator('html').getAttribute('lang'), slides: await readSlides(vpage) };
  };
  const publicBoth = async (tag) => {
    const zh = await publicSlides('zh-CN', tag && `${tag}-public-zh.png`);
    const en = await publicSlides('en', tag && `${tag}-public-en.png`);
    return { zh: zh.slides, en: en.slides, ok: zh.status === 200 && en.status === 200 && zh.lang === 'zh-CN' && en.lang === 'en' };
  };
  /** First slide: the image files in the markup (desktop / phone source) and the one a desktop and a phone browser load. */
  const images = async (lang, shotName) => {
    await vpage.goto(address(lang), { waitUntil: 'load' });
    await ppage.goto(address(lang), { waitUntil: 'load' });
    if (shotName) await ppage.screenshot({ path: path.join(shotDir, shotName) }).catch(() => {});
    const d = (await readSlides(vpage))[0] || {};
    const m = (await readSlides(ppage))[0] || {};
    return { desktop: file(d.image), mobile: file(d.image_mobile), desktop_loaded: file(d.loaded), phone_loaded: file(m.loaded) };
  };

  // ── administrator ──
  const context = await browser.newContext({ viewport: { width: 1600, height: 1000 } });
  await context.route((r) => r.origin !== site.url, (r) => r.abort());
  const page = await context.newPage();
  page.on('console', (m) => { if (m.type() === 'error') result.console_errors.push(m.text().slice(0, 300)); });
  page.on('pageerror', (e) => result.console_errors.push('pageerror: ' + String(e.message).slice(0, 300)));
  page.on('response', async (r) => {
    if (!r.url().includes('/admin/blox_home_api.php') || r.request().method() !== 'POST') return;
    let json = null;
    try { json = JSON.parse(await r.text()); } catch {}
    result.api.push({ action: actionOf(r.request()) || 'save', status: r.status(), code: json ? json.code : null, msg: json && json.code ? String(json.msg || '').slice(0, 200) : '' });
  });
  const homeResponse = (action) => {
    const p = page.waitForResponse((r) => r.url().includes('/admin/blox_home_api.php') && r.request().method() === 'POST' && actionOf(r.request()) === action, { timeout: 30000 });
    p.catch(() => {});
    return p;
  };
  const shot = (name) => page.screenshot({ path: path.join(shotDir, name) }).catch(() => {});
  await page.goto(site.url + '/admin/login.php');
  await page.fill('input[name="username"]', 'admin');
  await page.fill('input[name="password"]', password);
  await Promise.all([page.waitForNavigation(), page.click('button[type="submit"]')]);

  const settle = async (ms = 15000) => {
    const end = Date.now() + ms;
    while (Date.now() < end) {
      const ok = await page.evaluate(() => {
        const a = window.Alpine && document.body._x_dataStack && window.Alpine.$data(document.body);
        const c = a && a._previewClient;
        const f = document.querySelector('[data-testid="blox-canvas"]');
        return !!a && !!a._ready && !a.previewLoading && (!c || (!c.timer && !c.controller && !c.rebuilding && !c.pending))
          && !!f && !!f.contentDocument && f.contentDocument.readyState === 'complete';
      }).catch(() => false);
      if (ok) { await page.waitForTimeout(250); return true; }
      await page.waitForTimeout(200);
    }
    return false;
  };
  /** Editor state; `slides` are the Slider's slides as the canvas renders them. */
  const editor = () => page.evaluate(() => {
    const a = window.Alpine && window.Alpine.$data(document.body);
    const f = document.querySelector('[data-testid="blox-canvas"]');
    const doc = f && f.contentDocument;
    const slides = doc ? [...doc.querySelectorAll('.banner-swiper .swiper-slide:not(.swiper-slide-duplicate)')].map((s) => ({
      title: ((s.querySelector('h1, h2') || {}).textContent || '').replace(/\s+/g, ' ').trim(),
      href: ((s.querySelector('[data-blox-banner-buttons] a') || { getAttribute: () => '' }).getAttribute('href')) || '',
    })) : [];
    return { ready: !!(a && a._ready), dirty: !!(a && (a.dirty || (typeof a.documentData === 'function' && a.documentData() !== a._savedDocumentSnapshot))), slides };
  });
  const openHome = async (lang) => {
    await page.goto(site.url + '/admin/blox_editor.php?home=1' + (lang === 'en' ? '&lang=en' : ''), { waitUntil: 'domcontentloaded' });
    await page.getByTestId('blox-canvas').waitFor({ timeout: 30000 });
    await settle(30000);
    return editor();
  };
  const manager = page.getByTestId('blox-banner-manager');
  const selectSlider = async () => {
    const row = page.locator('[data-testid=blox-tree-element][data-item-id="qa_hb_banner"] [data-element-drag-handle]').first();
    if (!(await page.getByTestId('blox-tree').isVisible())) await page.getByTestId('blox-right-panel-toggle').click();
    if (!(await row.isVisible())) {
      await page.getByTestId('blox-tree-section').filter({ has: page.locator('[data-item-id="qa_hb_banner"]') }).getByTestId('blox-tree-section-label').first().click();
    }
    await row.scrollIntoViewIfNeeded();
    await row.click();
    await manager.waitFor({ timeout: 10000 });
    return { mode: (await manager.getByTestId('blox-banner-source').innerText()).trim(), titles: await manager.locator('[data-banner-thumb] > button[aria-pressed] > span:last-child').allInnerTexts() };
  };
  /** Click a slide in 轮播内容. In 同步轮播图管理 this is what switches the block to 本页独立轮播. */
  const selectSlide = async (index) => {
    await manager.locator('[data-banner-thumb] > button[aria-pressed]').nth(index).click();
    await page.waitForFunction((i) => { const a = window.Alpine.$data(document.body); return a.selEl && a.selEl.type === 'home-banner-item' && a.selectedSubEi === i; }, index, { timeout: 5000 });
  };
  const field = async (key) => {
    const group = LINK_KEYS.includes(key) ? 'playback' : (key === 'image_mobile' ? 'mobile' : 'common');
    await page.getByTestId('blox-banner-group-' + group).click();
    const box = page.locator(`[data-control-key="${key}"]`).first();
    await box.scrollIntoViewIfNeeded();
    if (key === 'image' || key === 'image_mobile') {
      if (!(await box.locator('details input').isVisible())) await box.locator('details summary').click();
      return box.locator('details input');
    }
    return box.locator('input:visible, textarea:visible').first();
  };
  const readFields = async (index, keys) => {
    await selectSlide(index);
    const out = {};
    for (const key of keys) out[key] = await (await field(key)).inputValue();
    return out;
  };
  const setFields = async (index, values) => {
    await selectSlide(index);
    const before = {};
    for (const [key, value] of Object.entries(values)) {
      const input = await field(key);
      before[key] = await input.inputValue();
      await input.fill(value);
      await input.press('Tab');
    }
    await settle();
    return before;
  };
  const saveDraft = async () => {
    const response = homeResponse('');
    await page.getByTestId('blox-save').click();
    const r = await response;
    const json = await r.json().catch(() => null);
    await settle();
    return { status: r.status(), code: json && json.code, msg: json && String(json.msg || '').slice(0, 300) };
  };
  const publish = async () => {
    const response = homeResponse('publish');
    page.once('dialog', (d) => d.accept());
    await page.getByTestId('blox-publish').click();
    const r = await response;
    const json = await r.json().catch(() => null);
    await page.waitForTimeout(1000);
    return { status: r.status(), code: json && json.code, msg: json && String(json.msg || '').slice(0, 300) };
  };
  const switchTo = async (lang) => {
    await page.getByTestId('blox-home-language-switch-toggle').click();
    await Promise.all([page.waitForURL((u) => (lang === 'en' ? /[?&]lang=en/.test(u.search) : !/[?&]lang=en/.test(u.search)), { timeout: 30000 }),
      page.getByTestId(`blox-home-language-${lang}`).click()]);
    await page.getByTestId('blox-canvas').waitFor({ timeout: 30000 });
    await settle(30000);
    return editor();
  };
  /** The signed-in draft preview of one language (the address behind the admin bar's 预览草稿). */
  const draftPreview = async (lang, shotName) => {
    const tab = await context.newPage();
    await tab.goto(address(lang) + '?preview=draft&blox_draft=home', { waitUntil: 'load' });
    await tab.screenshot({ path: path.join(shotDir, shotName) }).catch(() => {});
    const out = { lang: await tab.locator('html').getAttribute('lang'), slides: await readSlides(tab) };
    await tab.close();
    return out;
  };
  /** 轮播图管理: edit the record in row `index` of one language's list. */
  const editBannerRecord = async (lang, index, values) => {
    await page.goto(site.url + '/admin/banner.php' + (lang === 'en' ? '?lang=en' : ''), { waitUntil: 'load' });
    await page.locator('button[onclick^="openEditModal({"]').nth(index).click();
    await page.locator('#editTitle').fill(values.title);
    await page.locator('#editBtn1Url').fill(values.btn1_url);
    const saved = page.waitForResponse((r) => r.url().includes('/admin/banner.php') && r.request().method() === 'POST', { timeout: 30000 });
    await page.locator('#editForm button[type="submit"]').click();
    const response = await saved;
    const json = await response.json().catch(() => null);
    // The page reloads itself a second after a successful save: wait for that before going anywhere else.
    if (json && json.code === 0) await page.waitForEvent('load', { timeout: 15000 }).catch(() => {});
    return json && json.code === 0 ? response.status() : { status: response.status(), json };
  };

  // ── start: 同步轮播图管理 ──
  await step('seed', async () => {
    const s = fixture(['slider-seed'], `${label}-slider-0-seeded`);
    check(s.draft && s.published && !s.draft.items_mode && s.records.length >= 6, 'Slider seeded: banner home block following Banner management; Chinese and English banner records', { draft: s.draft, records: s.records.length });
  });
  const pub0 = await publicBoth('slider-00-sync');
  check(pub0.ok && pub0.zh.length === 3 && pub0.en.length === 3 && pub0.zh[0].title === DEMO.zh1 && pub0.en[0].title === DEMO.en1
    && goesToAbout(hrefOf(pub0.zh[0])) && goesToAbout(hrefOf(pub0.en[0])),
  '同步轮播图管理: / shows the Chinese banner records, /en/ the English ones; slide 1 has the same button URL in both', { zh: textOf(pub0.zh), en: textOf(pub0.en) });
  const img0 = { zh: await images('zh-CN', 'slider-00-sync-phone-zh.png'), en: await images('en', 'slider-00-sync-phone-en.png') };
  observe('images, 同步轮播图管理: slide 1 of / and of /en/ (desktop file, phone file, file loaded on desktop, file loaded on a phone)', img0);
  check(img0.zh.desktop === 'banner-1.svg' && img0.zh.phone_loaded === 'banner-2.svg' && img0.en.desktop === 'banner-3.svg' && img0.en.phone_loaded === 'banner-1.svg',
    '同步轮播图管理: desktop and mobile images are language-specific (each language shows its own banner record\'s images)', img0);

  // ── Sync 1: Banner management, both directions ──
  let pubSync = null;
  await step('sync_banner_management', async () => {
    const zhStatus = await editBannerRecord('zh-CN', 1, BM.zh);
    const p1 = await publicBoth('slider-s1-zh-record');
    check(zhStatus === 200 && p1.zh[1].title === BM.zh.title && goesTo(hrefOf(p1.zh[1]), BM.zh.btn1_url) && same(p1.en, pub0.en),
      'Sync, Chinese record of slide 2 edited in 轮播图管理: / shows it, /en/ is unchanged', { zh: textOf(p1.zh)[1], en_same: same(p1.en, pub0.en) });
    const enStatus = await editBannerRecord('en', 1, BM.en);
    const p2 = await publicBoth('slider-s1-en-record');
    check(enStatus === 200 && p2.en[1].title === BM.en.title && goesTo(hrefOf(p2.en[1]), BM.en.btn1_url) && same(p2.zh, p1.zh),
      'Sync, English record of slide 2 edited in 轮播图管理: /en/ shows it, / is unchanged', { en: textOf(p2.en)[1], zh_same: same(p2.zh, p1.zh) });
    pubSync = p2;
    await openHome('zh-CN');
    const zh = await selectSlider();
    await shot('slider-s1-zh-editor.png');
    await openHome('en');
    const en = await selectSlider();
    await shot('slider-s1-en-editor.png');
    check(zh.mode === '同步轮播图管理' && zh.titles[0] === DEMO.zh1 && zh.titles[1] === BM.zh.title && en.titles[0] === DEMO.en1 && en.titles[1] === BM.en.title,
      'Sync: the editor lists each language\'s own records under 轮播内容 (同步轮播图管理)', { zh, en });
    return { zh, en };
  });

  // ── 本页独立轮播, set up from the Chinese editor: the three slides plus one added on this page ──
  let pubC = null;
  await step('custom_setup_chinese', async () => {
    await openHome('zh-CN');
    await selectSlider();
    await selectSlide(0);
    const mode = (await manager.getByTestId('blox-banner-source').innerText()).trim();
    await manager.getByTestId('blox-banner-add').click();
    await page.waitForFunction(() => window.Alpine.$data(document.body).selectedSubEi === 3, null, { timeout: 5000 });
    await setFields(3, CUSTOM);
    await shot('slider-c0-zh-custom-slide.png');
    const pr = await publish();
    const s = stored(`${label}-slider-c0-custom-published`);
    const kids = (s.published || {}).children || [];
    check(pr.code === 0 && mode === '本页独立轮播' && s.published.items_mode === 'custom' && kids.length === 4 && child(s.published, 0).translation_group_id > 0
      && !(child(s.published, 3).translation_group_id > 0) && child(s.published, 3).title === CUSTOM.title,
    'Custom setup (Chinese editor): editing a slide switches the block to 本页独立轮播; slide 4 added on this page has no banner record', { mode, pr, slide4: child(s.published, 3) });
    pubC = await publicBoth('slider-c0-custom');
    check(!!pubSync && same(textOf(pubC.zh).slice(0, 3), textOf(pubSync.zh)) && pubC.zh[3].title === CUSTOM.title
      && pubC.en[0].title === DEMO.en1 && pubC.en[1].title === BM.en.title && goesToAbout(hrefOf(pubC.en[0])),
    'Custom: / shows the Chinese slides and the new slide; /en/ still shows the English records for slides 1–3', { zh: textOf(pubC.zh), en: textOf(pubC.en) });
    check(pubC.en[3].title === CUSTOM.title && pubC.en[3].subtitle === CUSTOM.subtitle && goesTo(hrefOf(pubC.en[3]), CUSTOM.btn1_url),
      'Custom, fallback: slide 4 has no English text yet, /en/ shows the Chinese text and URL', textOf(pubC.en)[3]);
    return { mode, published: pr };
  });
  const imgC = { zh: await images('zh-CN', 'slider-c0-custom-phone-zh.png'), en: await images('en', 'slider-c0-custom-phone-en.png') };
  observe('images, 本页独立轮播: slide 1 of / and of /en/', imgC);
  check(same(imgC.zh, imgC.en) && imgC.en.desktop === 'banner-1.svg' && imgC.en.phone_loaded === 'banner-2.svg',
    '本页独立轮播: desktop and mobile images are shared (both languages show the images stored on the slide; here the Chinese record\'s, copied when the block was switched)', imgC);

  // ── Custom A: English ──
  let pubA = null;
  await step('custom_a_english', async () => {
    const before = pubC || await publicBoth();
    const s0 = stored();
    const h0 = s0.history_count;
    await openHome('en');
    await selectSlider();
    const shown1 = await readFields(0, ['title', 'btn1_url']);
    const shown4 = await readFields(3, ['title', 'btn1_url']);
    check(shown1.title === DEMO.en1 && shown1.btn1_url === DEMO.url1 && shown4.title === CUSTOM.title && shown4.btn1_url === CUSTOM.btn1_url,
      'A: English sidebar shows the English record for slide 1 and the Chinese fallback for slide 4', { shown1, shown4 });
    await setFields(0, EN.s1);
    await setFields(3, EN.s4);
    const e1 = await editor();
    await shot('slider-a1-en-edited.png');
    check(e1.dirty && e1.slides[0].title === EN.s1.title && goesTo(e1.slides[0].href, EN.s1.btn1_url) && e1.slides[3].title === EN.s4.title && goesTo(e1.slides[3].href, EN.s4.btn1_url),
      'A: the English canvas shows the edited titles and button URLs', e1.slides);
    const saved = await saveDraft();
    check(saved.status === 200 && saved.code === 0 && !(await editor()).dirty, 'A: 保存草稿 (English) succeeds', saved);
    const s1 = stored(`${label}-slider-a1-en-saved`);
    const d1 = child(s1.draft, 0);
    const d4 = child(s1.draft, 3);
    check(d1.title === child(s0.draft, 0).title && d1.btn1_url === child(s0.draft, 0).btn1_url && d4.title === CUSTOM.title && d4.btn1_url === CUSTOM.btn1_url,
      'A: stored draft keeps the Chinese title and button URL of slides 1 and 4', { slide1: { title: d1.title, btn1_url: d1.btn1_url }, slide4: { title: d4.title, btn1_url: d4.btn1_url } });
    check(same(((d1[I18N] || {}).en || {}), EN.s1) && same(((d4[I18N] || {}).en || {}), EN.s4),
      'A: stored draft holds the English title and button URL as English values of slides 1 and 4, and nothing else', { slide1: d1[I18N], slide4: d4[I18N] });
    check(same(s1.published, s0.published) && s1.history_count === h0, 'A: published document and history unchanged by the draft save');
    const p1 = await publicBoth();
    check(same(p1, before), 'A: draft save leaves both public pages intact');
    const z = await switchTo('zh-CN');
    await selectSlider();
    const zf = { s1: await readFields(0, ['title', 'btn1_url']), s4: await readFields(3, ['title', 'btn1_url']) };
    await shot('slider-a2-zh-after-switch.png');
    check(zf.s1.title === before.zh[0].title && zf.s1.btn1_url === DEMO.url1 && zf.s4.title === CUSTOM.title && zf.s4.btn1_url === CUSTOM.btn1_url && z.slides[0].title === before.zh[0].title && z.slides[3].title === CUSTOM.title,
      'A: language menu → 中文: sidebar and canvas hold the Chinese values, no English edits', { fields: zf, canvas: z.slides });
    const e2 = await switchTo('en');
    await selectSlider();
    const ef = { s1: await readFields(0, ['title', 'btn1_url']), s4: await readFields(3, ['title', 'btn1_url', 'subtitle']) };
    check(same(ef.s1, EN.s1) && ef.s4.title === EN.s4.title && ef.s4.btn1_url === EN.s4.btn1_url && ef.s4.subtitle === CUSTOM.subtitle && !(await editor()).dirty && e2.slides[0].title === EN.s1.title,
      'A: reopen English: the saved English values, the Chinese fallback for the untouched subtitle, editor clean', { fields: ef, canvas: e2.slides });
    const pv = { en: await draftPreview('en', 'slider-a3-en-draft-preview.png'), zh: await draftPreview('zh-CN', 'slider-a3-zh-draft-preview.png') };
    check(pv.en.lang === 'en' && pv.en.slides[0].title === EN.s1.title && goesTo(hrefOf(pv.en.slides[0]), EN.s1.btn1_url) && pv.en.slides[3].title === EN.s4.title && goesTo(hrefOf(pv.en.slides[3]), EN.s4.btn1_url)
      && pv.zh.lang === 'zh-CN' && same(textOf(pv.zh.slides), textOf(before.zh)),
    'A: draft preview: /en/ shows the English edits, / shows the Chinese slides unchanged', { en: textOf(pv.en.slides), zh_same: same(textOf(pv.zh.slides), textOf(before.zh)) });
    const pr = await publish();
    const s2 = stored(`${label}-slider-a2-en-published`);
    check(pr.status === 200 && pr.code === 0 && s2.history_count === h0 + 1 && same(s2.published, s2.draft), 'A: 发布 from the English editor succeeds; one more history entry', pr);
    pubA = await publicBoth('slider-a4');
    check(pubA.en[0].title === EN.s1.title && goesTo(hrefOf(pubA.en[0]), EN.s1.btn1_url) && pubA.en[3].title === EN.s4.title && goesTo(hrefOf(pubA.en[3]), EN.s4.btn1_url),
      'A: anonymous /en/ shows the English title and button URL on slides 1 and 4', textOf(pubA.en));
    check(pubA.en[3].subtitle === CUSTOM.subtitle && pubA.en[3].buttons[0].text === CUSTOM.btn1_text && same(textOf(pubA.en).slice(1, 3), textOf(before.en).slice(1, 3)) && pubA.en[0].buttons[0].text === before.en[0].buttons[0].text,
      'A: /en/ fields that were not edited are unchanged: slide 4 subtitle and button text still fall back to Chinese', textOf(pubA.en)[3]);
    check(same(pubA.zh, before.zh), 'A: anonymous / (Chinese) is exactly as before the English publish', { zh: textOf(pubA.zh), before: textOf(before.zh) });
    return { saved, published: pr };
  });

  // ── Custom B: Chinese ──
  let pubB = null;
  await step('custom_b_chinese', async () => {
    const before = pubA || await publicBoth();
    const s0 = stored();
    const h0 = s0.history_count;
    await openHome('zh-CN');
    await selectSlider();
    await setFields(0, ZH.s1);
    await setFields(3, ZH.s4);
    await shot('slider-b1-zh-edited.png');
    const saved = await saveDraft();
    check(saved.status === 200 && saved.code === 0 && !(await editor()).dirty, 'B: 保存草稿 (Chinese) succeeds', saved);
    const s1 = stored(`${label}-slider-b1-zh-saved`);
    const d1 = child(s1.draft, 0);
    const d4 = child(s1.draft, 3);
    check(d1.title === ZH.s1.title && d1.btn1_url === ZH.s1.btn1_url && d4.title === ZH.s4.title && d4.btn1_url === ZH.s4.btn1_url && d4.subtitle === ZH.s4.subtitle,
      'B: stored draft holds the Chinese edits', { slide1: { title: d1.title, btn1_url: d1.btn1_url }, slide4: { title: d4.title, btn1_url: d4.btn1_url, subtitle: d4.subtitle } });
    check(same(d1[I18N], child(s0.draft, 0)[I18N]) && same(d4[I18N], child(s0.draft, 3)[I18N]) && !!d1[I18N] && !!d4[I18N],
      'B: stored draft still holds the English values of slides 1 and 4', { slide1: d1[I18N], slide4: d4[I18N], before: [child(s0.draft, 0)[I18N], child(s0.draft, 3)[I18N]] });
    check(same(s1.published, s0.published) && s1.history_count === h0 && same(await publicBoth(), before), 'B: published document, history and both public pages unchanged by the draft save');
    const e = await switchTo('en');
    await selectSlider();
    const ef = { s1: await readFields(0, ['title', 'btn1_url']), s4: await readFields(3, ['title', 'btn1_url', 'subtitle']) };
    await shot('slider-b2-en-after-switch.png');
    check(same(ef.s1, EN.s1) && ef.s4.title === EN.s4.title && ef.s4.btn1_url === EN.s4.btn1_url && e.slides[0].title === EN.s1.title && e.slides[3].title === EN.s4.title,
      'B: language menu → English: the English title and button URL of slides 1 and 4 are still there', { fields: ef, canvas: e.slides });
    check(ef.s4.subtitle === ZH.s4.subtitle, 'B, fallback: the subtitle English never saved follows the Chinese edit', ef.s4.subtitle);
    const z = await switchTo('zh-CN');
    await selectSlider();
    const zf = { s1: await readFields(0, ['title', 'btn1_url']), s4: await readFields(3, ['title', 'btn1_url', 'subtitle']) };
    check(same(zf.s1, ZH.s1) && same(zf.s4, ZH.s4) && !(await editor()).dirty && z.slides[0].title === ZH.s1.title, 'B: reopen Chinese: the saved Chinese values, editor clean', zf);
    const pv = { en: await draftPreview('en', 'slider-b3-en-draft-preview.png'), zh: await draftPreview('zh-CN', 'slider-b3-zh-draft-preview.png') };
    check(pv.zh.slides[0].title === ZH.s1.title && goesTo(hrefOf(pv.zh.slides[0]), ZH.s1.btn1_url) && pv.zh.slides[3].title === ZH.s4.title && goesTo(hrefOf(pv.zh.slides[3]), ZH.s4.btn1_url)
      && pv.en.slides[0].title === EN.s1.title && goesTo(hrefOf(pv.en.slides[0]), EN.s1.btn1_url) && pv.en.slides[3].title === EN.s4.title && goesTo(hrefOf(pv.en.slides[3]), EN.s4.btn1_url),
    'B: draft preview: / shows the Chinese edits, /en/ keeps the English values', { zh: textOf(pv.zh.slides), en: textOf(pv.en.slides) });
    const pr = await publish();
    const s2 = stored(`${label}-slider-b2-zh-published`);
    check(pr.status === 200 && pr.code === 0 && s2.history_count === h0 + 1, 'B: 发布 from the Chinese editor succeeds; one more history entry', pr);
    pubB = await publicBoth('slider-b4');
    check(pubB.zh[0].title === ZH.s1.title && goesTo(hrefOf(pubB.zh[0]), ZH.s1.btn1_url) && pubB.zh[3].title === ZH.s4.title && goesTo(hrefOf(pubB.zh[3]), ZH.s4.btn1_url) && pubB.zh[3].subtitle === ZH.s4.subtitle,
      'B: anonymous / shows the Chinese title, button URL and subtitle edits', textOf(pubB.zh));
    const expectEn = JSON.parse(JSON.stringify(before.en));
    expectEn[3].subtitle = ZH.s4.subtitle;
    check(same(pubB.en, expectEn), 'B: anonymous /en/ is exactly as before the Chinese publish, apart from the fallback subtitle of slide 4', { en: textOf(pubB.en), expected: textOf(expectEn) });
    return { saved, published: pr };
  });

  // ── Images in 本页独立轮播: one stored value per slide ──
  await step('custom_images', async () => {
    await openHome('en');
    await selectSlider();
    await setFields(0, { image_mobile: '/assets/images/demo/banner-3.svg' });
    await shot('slider-i1-en-mobile-image.png');
    const pr = await publish();
    const s = stored(`${label}-slider-i1-image-published`);
    const img = { zh: await images('zh-CN', 'slider-i1-phone-zh.png'), en: await images('en', 'slider-i1-phone-en.png') };
    observe('images, 本页独立轮播: after the mobile image of slide 1 was changed from the English editor', { ...img, stored: { image: child(s.published, 0).image, image_mobile: child(s.published, 0).image_mobile, english_values: child(s.published, 0)[I18N] } });
    check(pr.code === 0 && img.zh.phone_loaded === 'banner-3.svg' && img.en.phone_loaded === 'banner-3.svg' && same(img.zh, img.en)
      && !Object.keys((child(s.published, 0)[I18N] || {}).en || {}).some((k) => /image/.test(k)),
    '本页独立轮播: a mobile image changed from the English editor changes both languages (stored once on the slide, not per language)', img);
    const after = await publicBoth();
    check(same(textOf(after.zh), textOf(pubB ? pubB.zh : after.zh)) && same(textOf(after.en), textOf(pubB ? pubB.en : after.en)), 'the image change leaves the text and URLs of both languages as they were');
    return img;
  });

  // ── Sync 2: back to 同步轮播图管理, then a slide edited from the English editor ──
  await step('sync_english_editor', async () => {
    await openHome('zh-CN');
    await selectSlider();
    page.once('dialog', (d) => d.accept());
    await manager.getByTestId('blox-banner-restore').click();
    await settle();
    const mode0 = (await manager.getByTestId('blox-banner-source').innerText()).trim();
    const pr0 = await publish();
    const sync = await publicBoth('slider-s2-sync-restored');
    const img = { zh: await images('zh-CN'), en: await images('en') };
    check(pr0.code === 0 && mode0 === '同步轮播图管理' && sync.zh.length === 3 && sync.zh[0].title === DEMO.zh1 && sync.zh[1].title === BM.zh.title && sync.en[0].title === DEMO.en1 && sync.en[1].title === BM.en.title
      && goesToAbout(hrefOf(sync.zh[0])) && goesToAbout(hrefOf(sync.en[0])) && img.zh.desktop === 'banner-1.svg' && img.en.desktop === 'banner-3.svg',
    'Sync restored (改用轮播图管理 → 发布): both pages show their banner records and their own images again', { mode0, zh: textOf(sync.zh), en: textOf(sync.en), img });
    await openHome('en');
    await selectSlider();
    const shown = await readFields(0, ['title', 'btn1_url']);
    const mode1 = (await manager.getByTestId('blox-banner-source').innerText()).trim();
    await setFields(0, FORK_EN);
    await shot('slider-s2-en-edited.png');
    const saved = await saveDraft();
    const s1 = stored(`${label}-slider-s2-en-saved`);
    check(saved.code === 0 && mode1 === '本页独立轮播' && shown.title === DEMO.en1 && s1.draft.items_mode === 'custom',
      'Sync, English editor: editing a slide switches the block to 本页独立轮播 and saves', { mode1, shown, saved });
    const z = await switchTo('zh-CN');
    await selectSlider();
    const zf = await readFields(0, ['title', 'btn1_url']);
    await shot('slider-s2-zh-after-switch.png');
    check(zf.title === DEMO.zh1 && zf.btn1_url === DEMO.url1 && z.slides[0].title === DEMO.zh1 && z.slides[1].title === BM.zh.title,
      'Sync, English editor: language menu → 中文 still shows the Chinese slide text', { fields: zf, canvas: z.slides });
    const e = await switchTo('en');
    check(e.slides[0].title === FORK_EN.title && goesTo(e.slides[0].href, FORK_EN.btn1_url) && !e.dirty, 'Sync, English editor: reopen English: the saved English edit, editor clean', e.slides);
    const pv = { en: await draftPreview('en', 'slider-s2-en-draft-preview.png'), zh: await draftPreview('zh-CN', 'slider-s2-zh-draft-preview.png') };
    check(pv.en.slides[0].title === FORK_EN.title && same(textOf(pv.zh.slides), textOf(sync.zh)), 'Sync, English editor: draft preview: /en/ shows the edit, / shows the Chinese slides unchanged', { en: textOf(pv.en.slides)[0], zh: textOf(pv.zh.slides) });
    const pr = await publish();
    const after = await publicBoth('slider-s2-en-published');
    stored(`${label}-slider-s2-en-published`);
    check(pr.code === 0 && after.en[0].title === FORK_EN.title && goesTo(hrefOf(after.en[0]), FORK_EN.btn1_url) && same(textOf(after.en).slice(1), textOf(sync.en).slice(1)),
      'Sync, English editor: anonymous /en/ shows the English edit; the other English slides are unchanged', textOf(after.en));
    check(same(textOf(after.zh), textOf(sync.zh)), 'Sync, English editor: anonymous / (Chinese) keeps the Chinese text and URLs of every slide', { zh: textOf(after.zh), before: textOf(sync.zh) });
    observe('images after the block was switched from the English editor: slide 1 of / and of /en/', { zh: await images('zh-CN', 'slider-s2-phone-zh.png'), en: await images('en', 'slider-s2-phone-en.png') });
    return { saved, published: pr };
  });

  check(result.console_errors.length === 0, 'no browser console errors in the editor', result.console_errors.slice(0, 10));
  await context.close();
  await visitor.close();
  await phone.close();
  return result;
};
