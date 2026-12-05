'use strict';
// Scenario 1 (roadmap 4.10 item 2): legacy duplicate IDs and a blank canvas.
// English About editor → language menu → 中文 → canvas and front-end draft preview → edit the nested text of the copied
// section through the structure tree and the rich-text dialog → 保存草稿 → reopen (twice) → anonymous pages unchanged →
// publish the Chinese draft → anonymous Chinese and English pages.
// Every step is recorded; a failing step does not stop the later ones, so the v2.3.3 reproduction shows how far it gets.
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');

const PRESET_BG = 'rgb(254, 243, 199)';
const EDITED = '嵌套说明 B（已修订）';
const sha = (t) => crypto.createHash('sha256').update(String(t)).digest('hex');
/** The editor posts FormData: read the action field from either encoding. */
const actionOf = (request) => {
  const body = request.postData() || '';
  return new URLSearchParams(body).get('action') || (/name="action"\r?\n\r?\n(\w+)/.exec(body) || [])[1] || '';
};

module.exports = async function aboutScenario({ site, label, browser, password, screens, fixture, say }) {
  const result = { scenario: 'about-duplicate-ids', site: site.url, checks: [], steps: {}, console_errors: [], api: [] };
  const check = (ok, name, detail) => {
    result.checks.push({ ok: !!ok, label: name, ...(detail === undefined ? {} : { detail }) });
    say(`  [${label}] ${ok ? 'PASS' : 'FAIL'} ${name}${ok || detail === undefined ? '' : ' ' + JSON.stringify(detail).slice(0, 600)}`);
    return !!ok;
  };
  const step = async (name, fn) => {
    try { result.steps[name] = await fn(); } catch (e) { result.steps[name] = { exception: String(e && e.message || e).slice(0, 800) }; check(false, `${name}: step completed`, result.steps[name].exception); }
    return result.steps[name];
  };
  const shotDir = path.join(screens, label);
  fs.mkdirSync(shotDir, { recursive: true });
  const s0 = fixture(['state'], 'about-0-start');
  const ids = s0.ids;

  // ── anonymous visitor ──
  const visitor = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  await visitor.route((r) => r.origin !== site.url, (r) => r.abort());
  const publicView = async (lang, shot) => {
    const page = await visitor.newPage();
    const res = await page.goto(site.url + s0[lang].public_url + (s0[lang].public_url.includes('?') ? '&' : '?') + 'lur=' + Date.now());
    const view = await page.evaluate(() => ({
      lang: document.documentElement.lang,
      text: (document.querySelector('main') || document.body).innerText.replace(/\s+/g, ' ').trim(),
      presets: [...document.querySelectorAll('.yk-c-preset-qa-card')].map((n) => getComputedStyle(n).backgroundColor),
    }));
    if (shot) await page.screenshot({ path: path.join(shotDir, shot), fullPage: true });
    await page.close();
    return { status: res.status(), ...view };
  };
  const pub0 = { en: await publicView('en', 'about-00-public-en.png'), zh: await publicView('zh', 'about-00-public-zh.png') };
  result.steps.public_before = pub0;
  check(pub0.en.status === 200 && pub0.en.lang === 'en' && pub0.en.text.includes('Published EN note') && pub0.zh.status === 200 && pub0.zh.lang === 'zh-CN' && pub0.zh.text.includes('已发布的嵌套说明'),
    'anonymous: English and Chinese About pages show their published versions', { en: pub0.en.text.slice(0, 160), zh: pub0.zh.text.slice(0, 160) });

  // ── administrator ──
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  await context.route((r) => r.origin !== site.url, (r) => r.abort());
  const page = await context.newPage();
  page.on('console', (m) => { if (m.type() === 'error') result.console_errors.push(m.text().slice(0, 300)); });
  page.on('pageerror', (e) => result.console_errors.push('pageerror: ' + String(e.message).slice(0, 300)));
  page.on('response', async (r) => {
    if (!r.url().includes('/admin/blox_page_api.php') || r.request().method() !== 'POST') return;
    const body = r.request().postData() || '';
    const action = new URLSearchParams(body).get('action') || (/name="action"\r\n\r\n(\w+)/.exec(body) || [])[1] || '';
    let text = '';
    try { text = await r.text(); } catch {}
    let json = null;
    try { json = JSON.parse(text); } catch {}
    result.api.push({ page: new URL(r.url()).searchParams.get('id'), action, status: r.status(), code: json ? json.code : null, msg: json && json.code ? String(json.msg || '').slice(0, 200) : '' });
  });
  const apiResponse = (action) => {
    const p = page.waitForResponse((r) => r.url().includes('/admin/blox_page_api.php') && r.request().method() === 'POST' && actionOf(r.request()) === action, { timeout: 30000 });
    p.catch(() => {});
    return p;
  };
  const shot = (name) => page.screenshot({ path: path.join(shotDir, name) }).catch(() => {});
  await page.goto(site.url + '/admin/login.php');
  await page.fill('input[name="username"]', 'admin');
  await page.fill('input[name="password"]', password);
  await Promise.all([page.waitForNavigation(), page.click('button[type="submit"]')]);

  const app = () => page.evaluate(() => {
    const a = window.Alpine && window.Alpine.$data(document.body);
    if (!a || !Array.isArray(a.sections)) return null;
    const idsList = [];
    const walk = (e) => { idsList.push(String(e.id)); ((e.data || {}).children || []).forEach(walk); };
    a.sections.forEach((s) => { idsList.push(String(s.id)); (s.columns || []).forEach((c) => { idsList.push(String(c.id)); (c.elements || []).forEach(walk); }); });
    const frame = document.querySelector('[data-testid="blox-canvas"]');
    const doc = frame && frame.contentDocument;
    const body = doc && doc.body ? doc.body.innerText : '';
    return {
      ids: idsList,
      duplicate_ids: [...new Set(idsList.filter((v, i) => idsList.indexOf(v) !== i))],
      sections: a.sections.length,
      dirty: !!a.dirty || (typeof a.documentData === 'function' && a.documentData() !== a._savedDocumentSnapshot),
      canvas_sections: doc ? doc.querySelectorAll('[data-yk-sec]').length : 0,
      canvas_text: body.replace(/\s+/g, ' ').slice(0, 600),
      canvas_raw_error: /^\s*\{"code"\s*:\s*[1-9]/.test(body),
      canvas_presets: doc ? [...doc.querySelectorAll('.yk-c-preset-qa-card')].map((n) => getComputedStyle(n).backgroundColor) : [],
    };
  });
  const settle = async (ms = 15000) => {
    const end = Date.now() + ms;
    while (Date.now() < end) {
      const ok = await page.evaluate(() => {
        const a = window.Alpine && document.body._x_dataStack && window.Alpine.$data(document.body);
        const c = a && a._previewClient;
        const f = document.querySelector('[data-testid="blox-canvas"]');
        return !!a && !a.previewLoading && (!c || (!c.timer && !c.controller && !c.rebuilding && !c.pending)) && f && f.contentDocument && f.contentDocument.readyState === 'complete';
      }).catch(() => false);
      if (ok) return true;
      await page.waitForTimeout(250);
    }
    return false;
  };
  const openEditor = async (id) => {
    await page.goto(`${site.url}/admin/blox_editor.php?id=${id}`, { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() => window.Alpine && document.body._x_dataStack && Array.isArray(window.Alpine.$data(document.body).sections), null, { timeout: 30000 });
    await page.waitForTimeout(1500);
    await settle();
  };
  const goodCanvas = (s, texts) => s && !s.canvas_raw_error && s.canvas_sections === s.sections && texts.every((t) => s.canvas_text.includes(t));
  const zhTexts = ['关于我们（旧草稿）', '我们的团队', '中文草稿卡片 A', '中文草稿卡片 B', '嵌套说明 A', '嵌套说明 B'];

  await step('english_editor', async () => {
    await openEditor(ids.en);
    const s = await app();
    await shot('about-01-en-editor.png');
    check(goodCanvas(s, ['About Us (draft)', 'Published EN note (draft)']) && s.canvas_presets.length === 1 && s.canvas_presets[0] === PRESET_BG,
      'English editor: canvas renders the English draft with the protected card style', s);
    return s;
  });

  await step('switch_to_chinese', async () => {
    const menu = page.getByTestId('blox-language-switch');
    await page.getByTestId('blox-language-switch-toggle').click();
    await Promise.all([page.waitForURL(new RegExp(`blox_editor\\.php\\?id=${ids.zh}$`), { timeout: 30000 }), menu.getByTestId('blox-language-zh-CN').click()]);
    await page.waitForFunction(() => window.Alpine && document.body._x_dataStack && Array.isArray(window.Alpine.$data(document.body).sections), null, { timeout: 30000 });
    await page.waitForTimeout(2000);
    await settle();
    const s = await app();
    await shot('about-02-zh-after-switch.png');
    const previews = result.api.filter((a) => a.page === String(ids.zh) && a.action === 'preview');
    check(goodCanvas(s, zhTexts), 'language menu → 中文: the canvas renders both copied sections (not blank, no raw error)', { canvas: s && s.canvas_text.slice(0, 200), raw_error: s && s.canvas_raw_error, previews });
    check(s && s.canvas_presets.length === 2 && s.canvas_presets.every((c) => c === PRESET_BG), 'Chinese canvas: both cards keep the protected preset style', s && s.canvas_presets);
    check(s && s.duplicate_ids.length === 0, 'Chinese editor: node IDs are unique after loading the legacy draft', s && s.duplicate_ids);
    return { ...s, previews };
  });

  await step('front_preview', async () => {
    const link = page.getByTestId('blox-front-preview');
    const href = await link.getAttribute('href').catch(() => null);
    const [popup] = await Promise.all([context.waitForEvent('page', { timeout: 15000 }).catch(() => null), link.click()]);
    const target = popup || page;
    await target.waitForLoadState('load').catch(() => {});
    await target.waitForTimeout(1000);
    const view = await target.evaluate(() => ({
      url: location.pathname + location.search,
      text: document.body.innerText.replace(/\s+/g, ' ').trim().slice(0, 1500),
      raw_error: /^\s*\{"code"\s*:\s*[1-9]/.test(document.body.innerText),
      presets: [...document.querySelectorAll('.yk-c-preset-qa-card')].map((n) => getComputedStyle(n).backgroundColor),
    }));
    await target.screenshot({ path: path.join(shotDir, 'about-03-zh-front-preview.png'), fullPage: true });
    if (popup) await popup.close(); else await openEditor(ids.zh);
    check(!view.raw_error && zhTexts.every((t) => view.text.includes(t)) && view.presets.length === 2 && view.presets.every((c) => c === PRESET_BG),
      'preview (editor header 预览): the Chinese draft with both sections and both styled cards', { href, url: view.url, text: view.text.slice(0, 200), presets: view.presets });
    return { href, ...view, text: view.text.slice(0, 400) };
  });

  const before = fixture(['state'], 'about-1-before-edit');
  await step('edit_nested_text', async () => {
    const section = page.getByTestId('blox-tree-section').nth(1);
    await section.getByTestId('blox-tree-section-label').click();
    const node = section.locator('[data-child-drag-handle]').filter({ hasText: '嵌套说明 B' }).last();
    await node.click();
    const selected = await page.evaluate(() => { const a = window.Alpine.$data(document.body); return a.selEl ? { id: a.selEl.id, type: a.selEl.type, html: a.selEl.data && a.selEl.data.html } : null; });
    await page.getByTestId('blox-richtext-edit').click();
    const dialog = page.locator('[aria-labelledby="blox-rte-dialog-title"]');
    await dialog.waitFor({ state: 'visible', timeout: 15000 });
    const editorFrame = dialog.frameLocator('iframe').first();
    const body = editorFrame.locator('body');
    await body.waitFor({ timeout: 20000 });
    await body.click();
    await page.keyboard.press('Control+A');
    await page.keyboard.type(EDITED);
    await page.waitForTimeout(300);
    await shot('about-04-zh-rte-dialog.png');
    await dialog.getByRole('button', { name: '应用' }).click();
    await dialog.waitFor({ state: 'hidden', timeout: 10000 });
    await page.waitForTimeout(800);
    await settle();
    const s = await app();
    await shot('about-05-zh-nested-edited.png');
    const after = await page.evaluate(() => { const a = window.Alpine.$data(document.body); return a.selEl ? { id: a.selEl.id, html: a.selEl.data && a.selEl.data.html } : null; });
    check(selected && selected.type === 'text' && selected.html.includes('嵌套说明 B') && after && after.html.includes(EDITED),
      'structure tree → nested text of the copied section → 编辑内容 → 应用: the element now holds the revised text', { selected, after });
    check(s && s.canvas_text.includes(EDITED) && !s.canvas_raw_error, 'canvas shows the revised nested text', s && s.canvas_text.slice(-200));
    return { selected, after, state: s };
  });

  await step('save_draft', async () => {
    const response = apiResponse('save_draft');
    await page.getByTestId('blox-save').click();
    const r = await response;
    const json = await r.json().catch(() => null);
    await page.waitForTimeout(1200);
    const s = await app();
    await shot('about-06-zh-saved.png');
    check(r.status() === 200 && json && json.code === 0, '保存草稿 succeeds', { status: r.status(), code: json && json.code, msg: json && json.msg });
    check(s && !s.dirty, 'editor clean after saving', s && s.dirty);
    return { status: r.status(), code: json && json.code, msg: json && String(json.msg || '').slice(0, 300), state: s };
  });

  const saved = fixture(['state'], 'about-2-after-save');
  {
    const texts = (st) => st.zh.draft_nodes.map((n) => n.heading !== undefined ? n.heading : n.html);
    const expected = texts(before).map((t) => (t === '<p>嵌套说明 B</p>' ? `<p>${EDITED}</p>` : t));
    const cards = saved.zh.draft_nodes.filter((n) => n.style !== undefined && n.depth === 0);
    const styled = cards.filter((n) => (n.style._classes || []).includes(s0.ids.class_id) || n.style._global_style === 's_qa_card');
    result.steps.after_save_db = { dup: saved.zh.draft_duplicate_ids, ids: saved.zh.draft_node_ids, texts: texts(saved), cards: cards.map((c) => c.style) };
    check(saved.zh.draft_sha256 !== before.zh.draft_sha256 && saved.zh.draft_duplicate_ids.length === 0, 'database: the stored Chinese draft changed and has no repeated IDs', { dup: saved.zh.draft_duplicate_ids });
    check(JSON.stringify(texts(saved)) === JSON.stringify(expected), 'database: only the nested note of the copied section changed', { expected, actual: texts(saved) });
    check(styled.length === 2, 'database: both cards keep the protected preset (as a global class or the preset reference)', cards.map((c) => c.style));
    check(saved.en.draft_sha256 === s0.en.draft_sha256 && saved.en.published_sha256 === s0.en.published_sha256 && saved.zh.published_sha256 === s0.zh.published_sha256
      && saved.zh.channel_content_sha256 === s0.zh.channel_content_sha256 && saved.en.channel_content_sha256 === s0.en.channel_content_sha256,
    'database: English draft and both published versions unchanged by the save');
  }

  const reopened = [];
  for (const n of [1, 2]) {
    await step('reopen_' + n, async () => {
      await openEditor(ids.zh);
      const s = await app();
      await shot(`about-07-zh-reopen-${n}.png`);
      reopened.push(s);
      const stored = fixture(['state']).zh;
      check(goodCanvas(s, ['关于我们（旧草稿）', '我们的团队', EDITED]) && s.canvas_presets.length === 2 && s.canvas_presets.every((c) => c === PRESET_BG) && !s.dirty,
        `reopen ${n}: canvas renders the saved draft with the revised text and both styled cards; editor clean`, s);
      check(s && JSON.stringify(s.ids) === JSON.stringify(stored.draft_node_ids) && s.duplicate_ids.length === 0 && stored.draft_sha256 === saved.zh.draft_sha256,
        `reopen ${n}: editor IDs equal the stored IDs, all unique; reopening wrote nothing`, { editor: s && s.ids, stored: stored.draft_node_ids });
      return s;
    });
  }
  check(reopened.length === 2 && reopened[0] && reopened[1] && JSON.stringify(reopened[0].ids) === JSON.stringify(reopened[1].ids), 'IDs stable across reopenings');

  const pub1 = { en: await publicView('en'), zh: await publicView('zh', 'about-08-public-zh-after-save.png') };
  result.steps.public_after_save = pub1;
  check(pub1.en.text === pub0.en.text && pub1.zh.text === pub0.zh.text, 'anonymous: both About pages unchanged after the draft save');

  await step('publish_chinese', async () => {
    const button = page.getByTestId('blox-publish-page');
    const ready = await button.isEnabled({ timeout: 5000 }).catch(() => false);
    const caption = (await button.innerText().catch(() => '')).trim();
    if (!check(ready, 'publish button enabled for the Chinese draft', { caption })) {
      await shot('about-09-zh-publish-disabled.png');
      return { publish_button_enabled: false, caption };
    }
    const response = apiResponse('publish');
    page.once('dialog', (d) => d.accept());
    await button.click();
    const r = await response;
    const json = await r.json().catch(() => null);
    await page.waitForTimeout(1500);
    await shot('about-09-zh-published.png');
    check(r.status() === 200 && json && json.code === 0, '发布更新 (Chinese) succeeds', { status: r.status(), code: json && json.code, msg: json && json.msg });
    return { status: r.status(), code: json && json.code, msg: json && String(json.msg || '').slice(0, 300) };
  });
  const published = fixture(['state'], 'about-3-after-publish');
  check(published.zh.published_sha256 !== s0.zh.published_sha256 && published.zh.revisions.length === s0.zh.revisions.length + 1,
    'database: the Chinese page has a new published version and one more revision', { revisions: [s0.zh.revisions.length, published.zh.revisions.length] });
  check(published.en.draft_sha256 === s0.en.draft_sha256 && published.en.published_sha256 === s0.en.published_sha256 && published.en.channel_content_sha256 === s0.en.channel_content_sha256
    && JSON.stringify(published.en.revisions) === JSON.stringify(s0.en.revisions), 'database: English draft, published version and revisions untouched by the Chinese publish');
  const pub2 = { en: await publicView('en', 'about-10-public-en-after-publish.png'), zh: await publicView('zh', 'about-11-public-zh-after-publish.png') };
  result.steps.public_after_publish = pub2;
  check(pub2.zh.status === 200 && pub2.zh.lang === 'zh-CN' && ['关于我们（旧草稿）', '我们的团队', '中文草稿卡片 B', EDITED].every((t) => pub2.zh.text.includes(t))
    && pub2.zh.presets.length === 2 && pub2.zh.presets.every((c) => c === PRESET_BG),
  'anonymous Chinese page: the published draft, both sections, the revised note, both styled cards', { text: pub2.zh.text.slice(0, 300), presets: pub2.zh.presets });
  check(pub2.en.status === 200 && pub2.en.lang === 'en' && pub2.en.text === pub0.en.text, 'anonymous English page unchanged', { before: pub0.en.text.slice(0, 160), after: pub2.en.text.slice(0, 160) });
  check(result.console_errors.length === 0, 'no browser console errors in the editor', result.console_errors.slice(0, 10));
  await context.close();
  await visitor.close();
  result.state_hashes = { start: sha(JSON.stringify(s0)), final_zh_draft: published.zh.draft_sha256 };
  return result;
};
