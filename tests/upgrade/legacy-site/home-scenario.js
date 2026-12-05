'use strict';
// Scenario 2 (roadmap 4.10 item 3): Chinese and English homepage edits overwriting each other.
// Company Introduction (the "about" home block), FAQ, Testimonials and a CTA element, edited through the editor's own
// sidebar controls, one language at a time:
//   Round A  English: edit → 保存草稿 → both public pages intact → language menu → 中文 shows only Chinese text →
//            reopen English → front-end preview → 发布 → /en/ updated, / byte-for-byte the same text as before.
//   Round B  Chinese: the same, the other way round; English keeps its draft and its published page.
//   Round C  English saves a draft and leaves it pending; Chinese edits and publishes. The English draft must survive;
//            whether the pending English draft goes live with the Chinese publish is recorded as an observation
//            (the homepage is published as one document — see the v2.3.3 isolation report, scenario E).
// Language fallback: the plain FAQ (no translation) and the CTA element before it has English text show the Chinese
// source on /en/; the CTA that follows the homepage settings shows each language's own settings text.
const fs = require('node:fs');
const path = require('node:path');

const ORIGINAL = {
  'zh-CN': { faq: '问题一', review: '张三的评价', cta: '中文行动标题', about: '设置中文关于标题' },
  en: { faq: 'Question one', review: 'Review by Zhang San', cta: '中文行动标题', about: 'Settings EN about title' },
};
const MARK = {
  en: { faq: 'EN-UI-FAQ-Q1', review: 'EN-UI-REVIEW-ZS', cta: 'EN-UI-CTA-TITLE', about: 'EN-UI-ABOUT-TITLE' },
  'zh-CN': { faq: 'ZH-UI-问题一', review: 'ZH-UI-张三评价', cta: 'ZH-UI-行动标题', about: 'ZH-UI-关于标题' },
};
const PENDING_EN = 'EN-UI-PENDING-Q2';
const ZH_Q2 = 'ZH-UI-问题二';
const norm = (t) => String(t || '').replace(/\s+/g, ' ').trim();
/** The editor posts FormData: read the action field from either encoding. */
const actionOf = (request) => {
  const body = request.postData() || '';
  return new URLSearchParams(body).get('action') || (/name="action"\r?\n\r?\n(\w+)/.exec(body) || [])[1] || '';
};
/** Stored documents re-encoded without \u escapes, so markers can be searched as text. */
const decoded = (raw) => { try { return JSON.stringify(JSON.parse(raw)); } catch { return String(raw || ''); } };
const values = (marks) => Object.values(marks);

module.exports = async function homeScenario({ site, label, browser, password, screens, fixture, say }) {
  const result = { scenario: 'home-language-isolation', site: site.url, checks: [], observations: [], steps: {}, console_errors: [], api: [] };
  const check = (ok, name, detail) => {
    result.checks.push({ ok: !!ok, label: name, ...(detail === undefined ? {} : { detail }) });
    say(`  [${label}] ${ok ? 'PASS' : 'FAIL'} ${name}${ok || detail === undefined ? '' : ' ' + JSON.stringify(detail).slice(0, 600)}`);
    return !!ok;
  };
  const observe = (name, value) => { result.observations.push({ label: name, value }); say(`  [${label}] NOTE ${name}: ${JSON.stringify(value).slice(0, 300)}`); };
  const step = async (name, fn) => {
    try { result.steps[name] = await fn(); } catch (e) { result.steps[name] = { exception: String(e && e.message || e).slice(0, 800) }; check(false, `${name}: step completed`, result.steps[name].exception); }
    return result.steps[name];
  };
  const shotDir = path.join(screens, label);
  fs.mkdirSync(shotDir, { recursive: true });
  const raw = (l) => {
    const r = fixture(['home-raw']);
    if (l) fixture(['state'], 'home-' + l);
    return { draft: decoded(r.draft), published: decoded(r.published), draft_sha256: r.draft_sha256, published_sha256: r.published_sha256 };
  };
  const historyCount = () => fixture(['state']).home.history_count;

  // ── anonymous visitor ──
  const visitor = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  await visitor.route((r) => r.origin !== site.url, (r) => r.abort());
  const vpage = await visitor.newPage();
  const publicView = async (lang, shotName) => {
    const response = await vpage.goto(site.url + (lang === 'en' ? '/en/' : '/'), { waitUntil: 'load' });
    if (shotName) await vpage.screenshot({ path: path.join(shotDir, shotName), fullPage: true }).catch(() => {});
    return { status: response.status(), lang: await vpage.locator('html').getAttribute('lang'), text: norm(await vpage.locator('body').innerText()) };
  };
  const publicBoth = async (tag) => ({ zh: await publicView('zh-CN', tag && `${tag}-public-zh.png`), en: await publicView('en', tag && `${tag}-public-en.png`) });
  const has = (text, list) => list.filter((t) => text.includes(t));
  const lacks = (text, list) => list.filter((t) => !text.includes(t));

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
  const editor = () => page.evaluate(() => {
    const a = window.Alpine && window.Alpine.$data(document.body);
    const f = document.querySelector('[data-testid="blox-canvas"]');
    const doc = f && f.contentDocument;
    const body = doc && doc.body ? doc.body.innerText : '';
    return {
      ready: !!(a && a._ready),
      lang: a ? (a.homeEditorLanguage || a.editorLanguage || a.contentLang || null) : null,
      dirty: !!(a && (a.dirty || (typeof a.documentData === 'function' && a.documentData() !== a._savedDocumentSnapshot))),
      canvas_sections: doc ? doc.querySelectorAll('[data-yk-sec]').length : 0,
      canvas_text: body.replace(/\s+/g, ' ').trim(),
      canvas_raw_error: /^\s*\{"code"\s*:\s*[1-9]/.test(body),
    };
  });
  const openHome = async (lang) => {
    await page.goto(site.url + '/admin/blox_editor.php?home=1' + (lang === 'en' ? '&lang=en' : ''), { waitUntil: 'domcontentloaded' });
    await page.getByTestId('blox-canvas').waitFor({ timeout: 30000 });
    await settle(30000);
    return editor();
  };
  const select = async (id) => {
    const row = page.locator(`[data-testid=blox-tree-element][data-item-id="${id}"] [data-element-drag-handle]`).first();
    // The structure panel can come back collapsed after a language switch: expand it like a user would.
    if (!(await page.getByTestId('blox-tree').isVisible())) await page.getByTestId('blox-right-panel-toggle').click();
    if (!(await row.isVisible())) {
      await page.getByTestId('blox-tree-section').filter({ has: page.locator(`[data-item-id="${id}"]`) }).getByTestId('blox-tree-section-label').first().click();
    }
    await row.scrollIntoViewIfNeeded();
    await row.click();
    await page.waitForFunction((want) => { const a = window.Alpine.$data(document.body); return a.selEl && a.selEl.id === want; }, id, { timeout: 5000 });
  };
  const typeInto = async (locator, value) => {
    await locator.scrollIntoViewIfNeeded();
    await locator.fill(value);
    await locator.press('Tab');
  };
  /**
   * The input or textarea in a sidebar block that holds one of `candidates` (the language's own text first; on a
   * build that leaks, the field may hold the other language's edit instead — recorded in `found`).
   */
  const found = [];
  const fieldHolding = async (scope, candidates) => {
    const list = [].concat(candidates);
    const fields = scope.locator('input:visible, textarea:visible');
    const n = await fields.count();
    const vals = [];
    for (let i = 0; i < n; i++) vals.push(await fields.nth(i).inputValue());
    for (const want of list) {
      const i = vals.indexOf(want);
      if (i !== -1) { found.push({ expected: list[0], found: want }); return fields.nth(i); }
    }
    throw new Error(`no sidebar field holds "${list[0]}" (fields: ${JSON.stringify(vals).slice(0, 300)})`);
  };
  const other = (lang) => (lang === 'en' ? 'zh-CN' : 'en');
  /** Company Introduction, FAQ, Testimonials and the CTA element, through the sidebar of the selected element. */
  const editFour = async (lang, marks) => {
    const done = {};
    await select('qa_faq_b');
    await typeInto(await fieldHolding(page.locator('[data-testid="blox-accordion-item"]').first(), [ORIGINAL[lang].faq, MARK[other(lang)].faq, ORIGINAL[other(lang)].faq]), marks.faq);
    done.faq = true;
    await select('qa_t_b');
    await typeInto(await fieldHolding(page.getByTestId('blox-items-item').first(), [ORIGINAL[lang].review, MARK[other(lang)].review, ORIGINAL[other(lang)].review]), marks.review);
    done.review = true;
    await select('qa_cta_el');
    await typeInto(page.getByTestId('blox-cta-title'), marks.cta);
    done.cta = true;
    await select('qa_hb_about');
    await typeInto(page.locator('[data-control-key="override_title"] input').first(), marks.about);
    done.about = true;
    await settle();
    const leaked = found.splice(0).filter((x) => x.found !== x.expected);
    check(leaked.length === 0, `${lang}: sidebar fields hold this language's own text before editing`, leaked);
    return done;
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
  const preview = async (lang, shotName) => {
    const [popup] = await Promise.all([context.waitForEvent('page', { timeout: 30000 }), page.getByTestId('blox-front-preview').click()]);
    await popup.waitForLoadState('load');
    await popup.screenshot({ path: path.join(shotDir, shotName), fullPage: true }).catch(() => {});
    const href = await page.getByTestId('blox-front-preview').getAttribute('href');
    const opened = new URL(popup.url());
    const out = { href, url: popup.url().replace(site.url, ''), lang: await popup.locator('html').getAttribute('lang'), text: norm(await popup.locator('body').innerText()) };
    // One query string that keeps the editor language and adds the clean-preview flag.
    out.params = {
      single_query: (href || '').split('?').length <= 2 && popup.url().split('?').length <= 2,
      preview: opened.searchParams.has('preview'),
      lang_kept: lang === 'en' ? (opened.searchParams.get('lang') === 'en' || opened.pathname.startsWith('/en/')) : !opened.searchParams.has('lang') || opened.searchParams.get('lang') === 'zh-CN',
      no_admin_bar: (await popup.getByTestId('admin-unpublished-changes').count()) === 0,
    };
    out.shows_published = !!pubNow[lang] && out.text === pubNow[lang];
    await popup.close();
    // The preview page has no admin bar; the draft is previewed from the signed-in front end:
    // homepage of the language → admin bar 未发布的更改 → 首页 → 预览草稿
    const tab = await context.newPage();
    await tab.goto(site.url + (lang === 'en' ? '/en/' : '/'), { waitUntil: 'load' });
    const menu = tab.getByTestId('admin-unpublished-changes');
    out.admin_bar_drafts = await menu.count();
    if (out.admin_bar_drafts) {
      await menu.locator('summary').click();
      const link = menu.locator('.ik-ab-draft-item[data-draft-kind="home"] .ik-ab-draft-actions a').nth(1);
      if (await link.count()) {
        await Promise.all([tab.waitForNavigation({ waitUntil: 'load' }), link.click()]);
        await tab.screenshot({ path: path.join(shotDir, shotName.replace(/.png$/, '-draft.png')), fullPage: true }).catch(() => {});
        out.draft = { url: tab.url().replace(site.url, ''), lang: await tab.locator('html').getAttribute('lang'), text: norm(await tab.locator('body').innerText()) };
      }
    }
    await tab.close();
    return out;
  };
  const directPreview = async (lang, shotName) => {
    const tab = await context.newPage();
    await tab.goto(site.url + (lang === 'en' ? '/en/' : '/') + '?preview=draft&blox_draft=home', { waitUntil: 'load' });
    await tab.screenshot({ path: path.join(shotDir, shotName), fullPage: true }).catch(() => {});
    const out = { url: tab.url().replace(site.url, ''), lang: await tab.locator('html').getAttribute('lang'), text: norm(await tab.locator('body').innerText()) };
    await tab.close();
    return out;
  };
  let pubNow = {};
  const canvasOk = (e) => e && e.ready && e.canvas_sections > 0 && !e.canvas_raw_error;

  // ── baseline ──
  const h0 = historyCount();
  const raw0 = raw('0-start');
  const pub0 = await publicBoth('home-00');
  result.steps.public_start = { zh: pub0.zh.text.slice(0, 400), en: pub0.en.text.slice(0, 400) };
  check(pub0.zh.status === 200 && pub0.zh.lang === 'zh-CN' && pub0.en.status === 200 && pub0.en.lang === 'en'
    && lacks(pub0.zh.text, ['问题一', '张三的评价', '中文行动标题', '设置中文关于标题', '普通问题', '设置中文CTA标题']).length === 0
    && lacks(pub0.en.text, ['Question one', 'Review by Zhang San', 'Settings EN about title', 'Settings EN CTA title']).length === 0,
  'anonymous: / and /en/ show their own published homepage', { zh_missing: lacks(pub0.zh.text, ['问题一', '张三的评价', '中文行动标题', '设置中文关于标题', '普通问题']), en_missing: lacks(pub0.en.text, ['Question one', 'Review by Zhang San', 'Settings EN about title', 'Settings EN CTA title']) });
  const fallback = { plain_faq_falls_back: pub0.en.text.includes('普通问题'), cta_element_falls_back: pub0.en.text.includes('中文行动标题'),
    no_zh_about_settings: !pub0.en.text.includes('设置中文关于标题'), no_zh_cta_settings: !pub0.en.text.includes('设置中文CTA标题'), no_zh_settings_testimonial: !pub0.en.text.includes('设置里的中文评价') };
  check(Object.values(fallback).every(Boolean), 'language fallback on /en/: untranslated FAQ and CTA element show the Chinese source; settings-based and converted blocks show English', fallback);

  // ── Round A: English ──
  let pubA = null;
  await step('round_a_english', async () => {
    const e0 = await openHome('en');
    await shot('home-a1-en-editor.png');
    check(canvasOk(e0) && has(e0.canvas_text, values(ORIGINAL.en)).length === 4 && e0.canvas_text.includes('普通问题'),
      'A: English editor canvas renders English text, with the Chinese fallback for the untranslated FAQ', { canvas: e0.canvas_text.slice(0, 400) });
    await editFour('en', MARK.en);
    const e1 = await editor();
    check(lacks(e1.canvas_text, values(MARK.en)).length === 0 && e1.dirty, 'A: four English edits through the sidebar show on the canvas', { missing: lacks(e1.canvas_text, values(MARK.en)) });
    const saved = await saveDraft();
    await shot('home-a2-en-saved.png');
    check(saved.status === 200 && saved.code === 0 && !(await editor()).dirty, 'A: 保存草稿 (English) succeeds', saved);
    const r1 = raw('a1-en-saved');
    check(lacks(r1.draft, values(MARK.en)).length === 0 && has(r1.published, values(MARK.en)).length === 0 && r1.published_sha256 === raw0.published_sha256 && historyCount() === h0,
      'A: stored draft holds the English edits; published document and history unchanged', { draft_missing: lacks(r1.draft, values(MARK.en)), published_has: has(r1.published, values(MARK.en)) });
    const p1 = await publicBoth('home-a2');
    check(p1.zh.text === pub0.zh.text && p1.en.text === pub0.en.text, 'A: draft save leaves both public pages intact',
      { zh_same: p1.zh.text === pub0.zh.text, en_same: p1.en.text === pub0.en.text, en_has_marks: has(p1.en.text, values(MARK.en)) });
    const z = await switchTo('zh-CN');
    await shot('home-a3-zh-after-switch.png');
    check(canvasOk(z) && has(z.canvas_text, values(ORIGINAL['zh-CN'])).length === 4 && has(z.canvas_text, values(MARK.en)).length === 0,
      'A: language menu → 中文: Chinese text only, no English edits', { leaked: has(z.canvas_text, values(MARK.en)), missing: lacks(z.canvas_text, values(ORIGINAL['zh-CN'])) });
    const e2 = await switchTo('en');
    check(canvasOk(e2) && lacks(e2.canvas_text, values(MARK.en)).length === 0 && !e2.dirty, 'A: reopen English: the saved English draft, editor clean', { missing: lacks(e2.canvas_text, values(MARK.en)), dirty: e2.dirty });
    pubNow = { en: (await publicView('en')).text, 'zh-CN': (await publicView('zh-CN')).text };
    const pv = await preview('en', 'home-a4-en-preview.png');
    check(pv.lang === 'en', 'A: editor 前台预览 opens the English homepage', { url: pv.url, lang: pv.lang });
    check(Object.values(pv.params).every(Boolean), 'A: 前台预览 link has one query string with the English language and the preview flag; no admin bar', { href: pv.href, url: pv.url, ...pv.params });
    observe('A: editor 前台预览 shows the published English homepage rather than the draft', pv.shows_published);
    check(!!pv.draft && pv.draft.lang === 'en' && lacks(pv.draft.text, values(MARK.en)).length === 0 && pv.draft.text.includes('普通问题'),
      'A: /en/ signed in → admin bar 未发布的更改 → 预览草稿 shows the English draft with the fallback', pv.draft ? { url: pv.draft.url, lang: pv.draft.lang, missing: lacks(pv.draft.text, values(MARK.en)) } : 'no 预览草稿 link');
    const dv = await directPreview('en', 'home-a4b-en-preview-direct.png');
    check(dv.lang === 'en' && lacks(dv.text, values(MARK.en)).length === 0, 'A: draft preview address for English (/en/?preview=draft&blox_draft=home) shows the English draft', { url: dv.url, lang: dv.lang, missing: lacks(dv.text, values(MARK.en)) });
    const pr = await publish();
    check(pr.status === 200 && pr.code === 0, 'A: 发布 from the English editor succeeds', pr);
    const r2 = raw('a2-en-published');
    check(lacks(r2.published, values(MARK.en)).length === 0 && historyCount() === h0 + 1, 'A: published document holds the English edits; one more history entry', { history: [h0, historyCount()] });
    pubA = await publicBoth('home-a5');
    check(lacks(pubA.en.text, values(MARK.en)).length === 0 && pubA.en.text.includes('普通问题') && pubA.en.text.includes('Settings EN CTA title'),
      'A: /en/ shows the English edits; untranslated FAQ still falls back; settings CTA still English', { missing: lacks(pubA.en.text, values(MARK.en)) });
    check(pubA.zh.text === pub0.zh.text, 'A: / (Chinese) is exactly as before the English publish', { leaked: has(pubA.zh.text, values(MARK.en)) });
    return { saved, published: pr, preview_url: pv.url };
  });

  // ── Round B: Chinese ──
  let pubB = null;
  await step('round_b_chinese', async () => {
    const before = pubA || await publicBoth();
    const hB = historyCount();
    const rB = raw();
    const z0 = await openHome('zh-CN');
    await shot('home-b1-zh-editor.png');
    check(canvasOk(z0) && has(z0.canvas_text, values(ORIGINAL['zh-CN'])).length === 4, 'B: Chinese editor canvas renders the Chinese text', { canvas: z0.canvas_text.slice(0, 400) });
    await editFour('zh-CN', MARK['zh-CN']);
    const saved = await saveDraft();
    await shot('home-b2-zh-saved.png');
    check(saved.status === 200 && saved.code === 0 && !(await editor()).dirty, 'B: 保存草稿 (Chinese) succeeds', saved);
    const r1 = raw('b1-zh-saved');
    check(lacks(r1.draft, values(MARK['zh-CN'])).length === 0 && lacks(r1.draft, values(MARK.en)).length === 0,
      'B: stored draft holds the Chinese edits and still the English ones', { zh_missing: lacks(r1.draft, values(MARK['zh-CN'])), en_missing: lacks(r1.draft, values(MARK.en)) });
    check(r1.published_sha256 === rB.published_sha256 && historyCount() === hB, 'B: published document and history unchanged by the Chinese draft save');
    const p1 = await publicBoth('home-b2');
    check(p1.zh.text === before.zh.text && p1.en.text === before.en.text, 'B: draft save leaves both public pages intact',
      { zh_same: p1.zh.text === before.zh.text, en_same: p1.en.text === before.en.text });
    const e = await switchTo('en');
    await shot('home-b3-en-after-switch.png');
    check(canvasOk(e) && lacks(e.canvas_text, values(MARK.en)).length === 0 && has(e.canvas_text, values(MARK['zh-CN'])).length === 0,
      'B: language menu → English: the English edits, none of the Chinese ones', { leaked: has(e.canvas_text, values(MARK['zh-CN'])), missing: lacks(e.canvas_text, values(MARK.en)) });
    const z1 = await switchTo('zh-CN');
    check(canvasOk(z1) && lacks(z1.canvas_text, values(MARK['zh-CN'])).length === 0 && !z1.dirty, 'B: reopen Chinese: the saved Chinese draft, editor clean', { missing: lacks(z1.canvas_text, values(MARK['zh-CN'])) });
    pubNow = { en: (await publicView('en')).text, 'zh-CN': (await publicView('zh-CN')).text };
    const pv = await preview('zh-CN', 'home-b4-zh-preview.png');
    check(pv.lang === 'zh-CN', 'B: editor 前台预览 opens the Chinese homepage', { url: pv.url, lang: pv.lang });
    check(Object.values(pv.params).every(Boolean), 'B: 前台预览 link has one query string with the preview flag and no English language; no admin bar', { href: pv.href, url: pv.url, ...pv.params });
    observe('B: editor 前台预览 shows the published Chinese homepage rather than the draft', pv.shows_published);
    check(!!pv.draft && pv.draft.lang === 'zh-CN' && lacks(pv.draft.text, values(MARK['zh-CN'])).length === 0 && has(pv.draft.text, values(MARK.en)).length === 0,
      'B: / signed in → admin bar 未发布的更改 → 预览草稿 shows the Chinese draft only', pv.draft ? { url: pv.draft.url, lang: pv.draft.lang, missing: lacks(pv.draft.text, values(MARK['zh-CN'])), leaked: has(pv.draft.text, values(MARK.en)) } : 'no 预览草稿 link');
    const pr = await publish();
    check(pr.status === 200 && pr.code === 0, 'B: 发布 from the Chinese editor succeeds', pr);
    const r2 = raw('b2-zh-published');
    check(lacks(r2.published, values(MARK['zh-CN'])).length === 0 && lacks(r2.published, values(MARK.en)).length === 0 && historyCount() === hB + 1,
      'B: published document holds the Chinese edits and keeps the English ones; one more history entry', { history: [hB, historyCount()] });
    pubB = await publicBoth('home-b5');
    check(lacks(pubB.zh.text, values(MARK['zh-CN'])).length === 0 && pubB.zh.text.includes('设置中文CTA标题') && pubB.zh.text.includes('普通问题'),
      'B: / shows the Chinese edits', { missing: lacks(pubB.zh.text, values(MARK['zh-CN'])) });
    check(pubB.en.text === before.en.text, 'B: /en/ (English) is exactly as before the Chinese publish', { leaked: has(pubB.en.text, values(MARK['zh-CN'])) });
    return { saved, published: pr, preview_url: pv.url };
  });

  // ── Round C: an English draft left pending while Chinese publishes ──
  await step('round_c_pending_english_draft', async () => {
    const before = pubB || await publicBoth();
    await openHome('en');
    await select('qa_faq_b');
    await typeInto((await fieldHolding(page.locator('[data-testid="blox-accordion-item"]').nth(1), 'Question two')), PENDING_EN);
    await settle();
    const saved = await saveDraft();
    check(saved.code === 0, 'C: English draft (second FAQ question) saved', saved);
    const p1 = await publicBoth();
    check(p1.zh.text === before.zh.text && p1.en.text === before.en.text, 'C: the pending English draft is not public');
    await switchTo('zh-CN');
    await select('qa_faq_b');
    await typeInto((await fieldHolding(page.locator('[data-testid="blox-accordion-item"]').nth(1), '问题二')), ZH_Q2);
    await settle();
    const pr = await publish();
    check(pr.code === 0, 'C: 发布 from the Chinese editor succeeds', pr);
    const r = raw('c-zh-published');
    check(r.draft.includes(PENDING_EN) && r.draft.includes(ZH_Q2), 'C: stored draft keeps the pending English edit next to the Chinese one');
    const e = await switchTo('en');
    check(e.canvas_text.includes(PENDING_EN) && !e.canvas_text.includes(ZH_Q2), 'C: reopen English: the pending English edit is still there, no Chinese text', { canvas: e.canvas_text.slice(0, 300) });
    const p2 = await publicBoth('home-c');
    check(p2.zh.text.includes(ZH_Q2) && !p2.zh.text.includes(PENDING_EN), 'C: / shows the Chinese edit only');
    check(!p2.en.text.includes(ZH_Q2) && lacks(p2.en.text, values(MARK.en)).length === 0, 'C: /en/ has no Chinese text and keeps the published English edits');
    observe('C: the pending English draft went live with the Chinese publish (whole-document publish)', p2.en.text.includes(PENDING_EN));
    return { saved, published: pr };
  });

  check(result.console_errors.length === 0, 'no browser console errors in the editor', result.console_errors.slice(0, 10));
  await context.close();
  await visitor.close();
  return result;
};
