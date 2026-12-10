// Blox 首页多语言回归（2026-11-30 交接单）。只在 run-local 的一次性 SQLite 站点上运行，写入由夹具还原。
//   P1 本地恢复副本跟着创建它的编辑语言走；取消切换留在原语言；旧的不带语言的副本不被套到当前语言
//   P2 简体站点的繁体画布与前台一致（繁体文字、lang="zh-TW"），源文不变、画布不做内联改字；原生繁体站不转换
//   P2 关于区块 CTA 在繁体首页上留在 /zh-TW/，点开后的最终页面仍是繁体
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');
const { frame, waitPreviewSettled, expectClean, headingTextField, confirmPublishImpact } = require('./helpers');
const { requestForm } = require('./request-form');

const root = path.resolve(__dirname, '../..');
const fixture = (action) => execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'blox-home-multilingual-fixture.php'), action], { cwd: root, encoding: 'utf8' }).trim();
const editorUrl = (lang) => '/admin/blox_editor.php?home=1' + (lang && lang !== 'zh-CN' ? `&lang=${encodeURIComponent(lang)}` : '');

let pageErrors;
let phpErrors;

test.beforeEach(({ page }, testInfo) => {
  pageErrors = null;
  test.skip(testInfo.project.name !== 'desktop-1440', 'editor language flows are exercised on the desktop baseline');
  pageErrors = [];
  page.on('pageerror', (error) => pageErrors.push(String(error)));
  phpErrors = fixture('errors');
});

test.afterEach(() => {
  // Skipped on tablet/mobile before anything was prepared (same guard as blox-recovery.spec).
  if (pageErrors === null) return;
  try {
    expect(pageErrors, 'browser page errors').toEqual([]);
    expect(fixture('errors'), 'PHP error log grew').toBe(phpErrors);
  } finally {
    fixture('restore');
  }
});

async function openHome(page, lang, defaultLang = 'zh-CN') {
  await page.goto(lang === defaultLang ? '/admin/blox_editor.php?home=1' : editorUrl(lang), { waitUntil: 'domcontentloaded' });
  await waitEditorReady(page);
}

async function waitEditorReady(page) {
  await expect(page.getByTestId('blox-canvas')).toBeVisible();
  await page.waitForFunction(() => {
    const canvas = document.querySelector('[data-testid="blox-canvas"]');
    const app = window.Alpine && document.body._x_dataStack && window.Alpine.$data(document.body);
    return app && app._ready && canvas && canvas.contentDocument && canvas.contentDocument.readyState === 'complete'
      && canvas.contentDocument.querySelectorAll('[data-yk-sec]').length > 0;
  });
  await waitPreviewSettled(page);
}

const recoveryKey = (page) => page.locator('body').getAttribute('data-blox-recovery-key');
const stored = (page, key) => page.evaluate((k) => localStorage.getItem(k), key);
const recoveryOpen = (page) => page.evaluate(() => window.Alpine.$data(document.body).recoveryOpen);

async function aboutHeading(page) {
  return (await frame(page)).locator('[data-yk-el-type="heading"]').first();
}

/** 画布有 CSS zoom，Playwright 坐标会被列遮罩挡住：与 blox-editor.spec 一样先试真实双击，不行就帧内合成事件。 */
async function canvasDoubleClick(locator) {
  const target = (await locator.getAttribute('data-yk-el-type')) === 'heading'
    ? locator.locator('h1, h2, h3, h4, h5, h6').first() : locator;
  try {
    await target.dblclick({ timeout: 1500 });
    return;
  } catch (_) { /* fall through to in-frame events */ }
  await target.evaluate((element) => {
    const rect = element.getBoundingClientRect();
    const View = element.ownerDocument.defaultView;
    const base = { bubbles: true, cancelable: true, composed: true, clientX: rect.x + rect.width / 2, clientY: rect.y + rect.height / 2, view: View };
    for (let i = 0; i < 2; i++) {
      element.dispatchEvent(new View.MouseEvent('mousedown', { ...base, detail: i + 1 }));
      element.dispatchEvent(new View.MouseEvent('mouseup', { ...base, detail: i + 1 }));
      element.dispatchEvent(new View.MouseEvent('click', { ...base, detail: i + 1 }));
    }
    element.dispatchEvent(new View.MouseEvent('dblclick', { ...base, detail: 2 }));
  });
}

/** 在画布里直接改关于区块标题（未保存），等恢复副本写入。 */
async function editHeadingInCanvas(page, marker) {
  await canvasDoubleClick(await aboutHeading(page));
  const editing = (await frame(page)).locator('[contenteditable].yk-inline-editing');
  await expect(editing).toHaveCount(1);
  await editing.press('Control+A');
  await editing.pressSequentially(marker);
  await editing.press('Enter');
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', 'dirty');
  const key = await recoveryKey(page);
  await expect.poll(async () => String(await stored(page, key) || '')).toContain(marker);
  return key;
}

async function switchLanguage(page, lang, answer) {
  // 取消切换后菜单仍是展开的：只在收起时再点开
  if (!await page.getByTestId('blox-home-language-switch').evaluate((menu) => menu.open)) {
    await page.getByTestId('blox-home-language-switch-toggle').click();
  }
  if (answer) {
    page.once('dialog', (dialog) => (answer === 'accept' ? dialog.accept() : dialog.dismiss()));
  }
  await page.getByTestId(`blox-home-language-${lang}`).click();
}

test('local recovery drafts stay with the editing language that created them @ci', async ({ page }) => {
  fixture('prepare');
  const hash = fixture('hash');

  // zh-CN：未保存的改动写进 zh-CN 自己的键
  await openHome(page, 'zh-CN');
  expect(await recoveryOpen(page)).toBe(false);
  const zhKey = await editHeadingInCanvas(page, 'ZH-MARK-1130');
  expect(zhKey).toMatch(/:home:zh-CN$/);

  // 取消切换：留在 zh-CN，改动还在
  await switchLanguage(page, 'en', 'dismiss');
  await expect(page).toHaveURL(/blox_editor\.php\?home=1$/);
  await expect(await aboutHeading(page)).toContainText('ZH-MARK-1130');
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', 'dirty');

  // 确认离开到 en：不提供 zh-CN 的副本，画布是英文
  await switchLanguage(page, 'en', 'accept');
  await page.waitForURL(/lang=en/);
  await waitEditorReady(page);
  expect(await recoveryOpen(page)).toBe(false);
  await expect(page.getByTestId('blox-recovery-dialog')).toBeHidden();
  await expect(await aboutHeading(page)).toHaveText('About our company');
  expect(await stored(page, zhKey)).toContain('ZH-MARK-1130');

  // en 自己的未保存改动
  const enKey = await editHeadingInCanvas(page, 'EN-MARK-1130');
  expect(enKey).toMatch(/:home:en$/);

  // ja：两份副本都不属于它
  await switchLanguage(page, 'ja', 'accept');
  await page.waitForURL(/lang=ja/);
  await waitEditorReady(page);
  expect(await recoveryOpen(page)).toBe(false);
  await expect(await aboutHeading(page)).toHaveText('私たちについて');

  // 回到 zh-CN：只提供 zh-CN 的副本，恢复出来的是 zh-CN 的标记
  await switchLanguage(page, 'zh-CN', null);
  await page.waitForURL(/blox_editor\.php\?home=1$/);
  await waitEditorReady(page);
  await expect(page.getByTestId('blox-recovery-dialog')).toBeVisible();
  await page.getByTestId('blox-recovery-restore').click();
  await waitPreviewSettled(page);
  await expect(await aboutHeading(page)).toContainText('ZH-MARK-1130');
  await expect((await frame(page)).getByText('EN-MARK-1130')).toHaveCount(0);
  expect(await stored(page, enKey)).toContain('EN-MARK-1130');

  // 去 en 恢复并保存：服务端版本保护照常（不是 409），en 的副本清掉，zh-CN 的副本不受影响
  await switchLanguage(page, 'en', 'accept');
  await page.waitForURL(/lang=en/);
  await waitEditorReady(page);
  await expect(page.getByTestId('blox-recovery-dialog')).toBeVisible();
  await page.getByTestId('blox-recovery-restore').click();
  await waitPreviewSettled(page);
  await expect(await aboutHeading(page)).toContainText('EN-MARK-1130');
  await expect((await frame(page)).getByText('ZH-MARK-1130')).toHaveCount(0);
  const saved = page.waitForResponse((response) => response.url().includes('/blox_home_api.php')
    && response.request().method() === 'POST' && !requestForm(response.request()).has('action'));
  await page.getByTestId('blox-save').click();
  const saveResponse = await saved;
  expect(saveResponse.status()).toBe(200);
  expect((await saveResponse.json()).code).toBe(0);
  await expectClean(page);
  await expect.poll(() => stored(page, enKey)).toBeNull();
  expect(await stored(page, zhKey)).toContain('ZH-MARK-1130');
  expect(fixture('hash')).not.toBe(hash);

  // zh-CN：丢弃自己的副本；en 保存的内容没有串进 zh-CN
  await switchLanguage(page, 'zh-CN', null);
  await page.waitForURL(/blox_editor\.php\?home=1$/);
  await waitEditorReady(page);
  await expect(page.getByTestId('blox-recovery-dialog')).toBeVisible();
  await page.getByTestId('blox-recovery-discard').click();
  await expect(page.getByTestId('blox-recovery-dialog')).toBeHidden();
  expect(await stored(page, zhKey)).toBeNull();
  await expect(await aboutHeading(page)).toHaveText('关于企业');

  // 再开 en：保存的草稿在，没有恢复提示
  await openHome(page, 'en');
  expect(await recoveryOpen(page)).toBe(false);
  await expect(await aboutHeading(page)).toContainText('EN-MARK-1130');
});

test('legacy unscoped homepage recovery is kept but never offered on a multilingual site @ci', async ({ page }) => {
  fixture('prepare');
  const html = await (await page.request.get('/admin/blox_editor.php?home=1')).text();
  const scopedKey = (html.match(/data-blox-recovery-key="([^"]+)"/) || [])[1] || '';
  expect(scopedKey).toMatch(/:home:zh-CN$/);
  const legacyKey = scopedKey.replace(/:zh-CN$/, '');
  const legacy = JSON.stringify({ version: 1, savedAt: Date.now() + 60000, baseRevision: '',
    data: JSON.stringify({ schema: 1, settings: {}, sections: [] }) });
  await page.addInitScript(({ key, value }) => {
    if (window === window.top && !sessionStorage.getItem('legacy-installed')) {
      localStorage.setItem(key, value);
      sessionStorage.setItem('legacy-installed', '1');
    }
  }, { key: legacyKey, value: legacy });

  for (const lang of ['zh-CN', 'en', 'ja']) {
    await openHome(page, lang);
    expect(await recoveryOpen(page), lang).toBe(false);
    expect(await stored(page, legacyKey), lang).toBe(legacy);
    await expectClean(page);
  }
});

test('Traditional canvas matches the frontend preview and keeps the Simplified source @ci', async ({ page, browser, baseURL }) => {
  const prepared = JSON.parse(fixture('prepare'));
  test.skip(!prepared.converts, 'Traditional Chinese conversion maps are not installed');
  const hash = fixture('hash');

  // zh-CN 画布照旧
  await openHome(page, 'zh-CN');
  await expect((await frame(page)).locator('html')).toHaveAttribute('lang', 'zh-CN');
  await expect(await aboutHeading(page)).toHaveText(prepared.source.title);

  // zh-TW 画布：繁体文字 + lang="zh-TW"
  await switchLanguage(page, 'zh-TW', null);
  await page.waitForURL(/lang=zh-TW/);
  await waitEditorReady(page);
  const canvas = await frame(page);
  await expect(canvas.locator('html')).toHaveAttribute('lang', 'zh-TW');
  await expect(canvas.locator('html')).not.toHaveAttribute('dir', 'rtl');
  await expect(await aboutHeading(page)).toHaveText(prepared.tw.title);
  expect(prepared.tw.title).not.toBe(prepared.source.title);
  await expect(canvas.getByText(prepared.source.title, { exact: true })).toHaveCount(0);
  await expect(canvas.getByRole('link', { name: prepared.tw.button }).first()).toHaveAttribute('href', prepared.urls['zh-TW'].href);

  // 双击不进入画布内联改字；面板显示并编辑简体源文
  await canvasDoubleClick(await aboutHeading(page));
  await expect(canvas.locator('[contenteditable]')).toHaveCount(0);
  await expect(headingTextField(page)).toHaveValue(prepared.source.title);
  await expectClean(page);
  expect(fixture('hash')).toBe(hash);

  // 前台预览：同样的文字与语言标记；CTA 留在繁体，点开后仍是繁体页面
  await page.goto('/zh-TW/?preview');
  await expect(page.locator('html')).toHaveAttribute('lang', 'zh-TW');
  await expect(page.getByRole('heading', { name: prepared.tw.title, exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: prepared.tw.button, exact: true }).first()).toHaveAttribute('href', prepared.urls['zh-TW'].href);

  // 匿名访客：已发布首页的 CTA
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const visitor = await context.newPage();
    expect((await visitor.goto('/zh-TW/')).status()).toBe(200);
    await expect(visitor.locator('html')).toHaveAttribute('lang', 'zh-TW');
    const cta = visitor.getByRole('link', { name: prepared.tw.button, exact: true }).first();
    await expect(cta).toHaveAttribute('href', prepared.urls['zh-TW'].href);
    const destination = new URL(prepared.urls['zh-TW'].destination, baseURL).href;
    const navigation = visitor.waitForResponse((response) => response.request().isNavigationRequest() && response.url() === destination);
    await cta.click();
    expect((await navigation).status()).toBe(200);
    await expect(visitor).toHaveURL(destination);
    expect(new URL(visitor.url()).pathname.startsWith('/zh-TW/')).toBe(true);
    await expect(visitor.locator('html')).toHaveAttribute('lang', 'zh-TW');

    // 简体首页的 CTA 不变
    expect((await visitor.goto('/')).status()).toBe(200);
    await expect(visitor.getByRole('link', { name: prepared.source.button, exact: true }).first()).toHaveAttribute('href', prepared.urls['zh-CN'].href);
  } finally {
    await context.close();
  }
  expect(fixture('hash')).toBe(hash);
});

test('native Traditional site keeps its stored text and adopts a legacy single-language recovery draft @ci', async ({ page }) => {
  const prepared = JSON.parse(fixture('native-tw'));
  const html = await (await page.request.get('/admin/blox_editor.php?home=1')).text();
  const scopedKey = (html.match(/data-blox-recovery-key="([^"]+)"/) || [])[1] || '';
  expect(scopedKey).toMatch(/:home:zh-TW$/);
  const legacyKey = scopedKey.replace(/:zh-TW$/, '');
  const legacyData = JSON.stringify({ schema: 1, settings: {}, sections: [{
    id: 'legacy-section', type: 'section', settings: { title: 'Legacy recovery' },
    columns: [{ id: 'legacy-column', span: 12, elements: [] }],
  }] });
  await page.addInitScript(({ key, value }) => {
    if (window === window.top && !sessionStorage.getItem('legacy-installed')) {
      localStorage.setItem(key, value);
      sessionStorage.setItem('legacy-installed', '1');
    }
  }, { key: legacyKey, value: JSON.stringify({ version: 1, savedAt: Date.now() + 60000, baseRevision: '', data: legacyData }) });

  await openHome(page, 'zh-TW', 'zh-TW');
  const canvas = await frame(page);
  await expect(canvas.locator('html')).toHaveAttribute('lang', 'zh-TW');
  // 原生繁体数据原样显示（简体字形的标题没有被再转换）
  await expect(await aboutHeading(page)).toHaveText(prepared.tw.title);
  // 单语言站点：旧副本的来源确定，迁到 zh-TW 的键并提供恢复
  await expect(page.getByTestId('blox-recovery-dialog')).toBeVisible();
  expect(await stored(page, legacyKey)).toBeNull();
  expect(JSON.parse(await stored(page, scopedKey)).scope).toBe('home:zh-TW');
  await page.getByTestId('blox-recovery-discard').click();
  expect(await stored(page, scopedKey)).toBeNull();
  // 原生繁体画布仍可直接改字（不是转换视图）
  await canvasDoubleClick(await aboutHeading(page));
  await expect(canvas.locator('[contenteditable].yk-inline-editing')).toHaveCount(1);
  await canvas.locator('[contenteditable].yk-inline-editing').press('Escape');
  await expectClean(page);
});

// ---- 数据统计：在一种语言里改一条文案，只影响这一条、这一种语言 ----

const statLabelSelector = '[data-yk-home-field^="stats_items."][data-yk-home-field$=".label"]';
const statNumberSelector = '[data-yk-home-field^="stats_items."][data-yk-home-field$=".number"]';

async function canvasStats(page) {
  const canvas = await frame(page);
  await expect(canvas.locator(statLabelSelector)).toHaveCount(4);
  return {
    labels: (await canvas.locator(statLabelSelector).allTextContents()).map((text) => text.trim()),
    numbers: await canvas.locator(statNumberSelector).evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-count') || node.textContent.trim())),
  };
}

/** 匿名访客看到的已发布首页统计（各语言）。 */
async function publicStats(browser, baseURL, languages) {
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  const result = {};
  try {
    const visitor = await context.newPage();
    for (const lang of languages) {
      expect((await visitor.goto(lang === 'zh-CN' ? '/' : `/${lang}/`)).status()).toBe(200);
      await expect(visitor.locator('html')).toHaveAttribute('lang', lang);
      await expect(visitor.locator('.yk-stats .stat-label')).toHaveCount(4);
      result[lang] = {
        labels: (await visitor.locator('.yk-stats .stat-label').allTextContents()).map((text) => text.trim()),
        numbers: await visitor.locator('.yk-stats .stat-number').evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-count') || node.textContent.trim())),
      };
    }
  } finally {
    await context.close();
  }
  return result;
}

async function editStatLabel(page, index, value) {
  await canvasDoubleClick((await frame(page)).locator(`[data-yk-home-field="stats_items.${index}.label"]`));
  const editing = (await frame(page)).locator('[contenteditable].yk-inline-editing');
  await expect(editing).toHaveCount(1);
  await editing.press('Control+A');
  await editing.pressSequentially(value);
  await editing.press('Enter');
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', 'dirty');
}

async function saveDraft(page) {
  const saved = page.waitForResponse((response) => response.url().includes('/blox_home_api.php')
    && response.request().method() === 'POST' && !requestForm(response.request()).has('action'));
  await page.getByTestId('blox-save').click();
  const response = await saved;
  expect(response.status()).toBe(200);
  expect((await response.json()).code).toBe(0);
  await expectClean(page);
}

async function publishFromEditor(page) {
  const published = page.waitForResponse((response) => response.url().includes('/blox_home_api.php')
    && requestForm(response.request()).get('action') === 'publish');
  await page.getByTestId('blox-publish').click();
  await confirmPublishImpact(page);
  const response = await published;
  expect(response.status()).toBe(200);
  expect((await response.json()).code).toBe(0);
}

test('one English statistics label stays in its item and language through save, reopen and publish @ci', async ({ page, browser, baseURL }) => {
  const prepared = JSON.parse(fixture('stats'));
  const { labels } = prepared;
  const languages = ['zh-CN', 'en', 'ja'];
  const marker = 'EN-STATS-QA-1130';
  const english = [labels.en[0], marker, labels.en[2], labels.en[3]];

  const before = await publicStats(browser, baseURL, languages);
  for (const lang of languages) expect(before[lang].labels, lang).toEqual(labels[lang]);
  const numbers = before['zh-CN'].numbers;

  // English: change only item 2 and save the draft
  await openHome(page, 'en');
  expect((await canvasStats(page)).labels).toEqual(labels.en);
  await editStatLabel(page, 1, marker);
  expect((await canvasStats(page)).labels).toEqual(english);
  await saveDraft(page);

  // Reopen each language from the server draft (no local recovery involved)
  for (const [lang, expected] of [['ja', labels.ja], ['zh-CN', labels['zh-CN']], ['en', english]]) {
    await page.evaluate(() => localStorage.clear());
    await openHome(page, lang);
    expect(await recoveryOpen(page), lang).toBe(false);
    const stats = await canvasStats(page);
    expect(stats.labels, lang).toEqual(expected);
    expect(stats.numbers, lang).toEqual(numbers);
  }
  if (prepared.converts) {
    await openHome(page, 'zh-TW');
    await expect((await frame(page)).locator('html')).toHaveAttribute('lang', 'zh-TW');
    expect((await canvasStats(page)).labels, 'zh-TW canvas').toEqual(labels['zh-TW']);
  }

  // The draft is not public yet
  expect(await publicStats(browser, baseURL, languages)).toEqual(before);

  // Publish from the English editor; each published language keeps its own labels
  await openHome(page, 'en');
  await publishFromEditor(page);
  const after = await publicStats(browser, baseURL, prepared.converts ? [...languages, 'zh-TW'] : languages);
  expect(after.en.labels).toEqual(english);
  expect(after.ja.labels).toEqual(labels.ja);
  expect(after['zh-CN'].labels).toEqual(labels['zh-CN']);
  if (prepared.converts) expect(after['zh-TW'].labels).toEqual(labels['zh-TW']);
  for (const lang of Object.keys(after)) expect(after[lang].numbers, lang).toEqual(numbers);
});

test('legacy shared statistics: custom labels and numbers survive, old inherited copies follow each language @ci', async ({ page, browser, baseURL }) => {
  const { labels } = JSON.parse(fixture('stats-legacy'));
  const languages = ['zh-CN', 'en', 'ja'];
  const custom = 'Custom for all languages';
  const expected = (lang, fourth = custom, second = labels[lang][1]) => [labels[lang][0], second, labels[lang][2], fourth];

  // Upgraded published document: item 3's old English copy follows each language; item 4's custom label is shared
  const before = await publicStats(browser, baseURL, languages);
  for (const lang of languages) {
    expect(before[lang].labels, lang).toEqual(expected(lang));
    expect(before[lang].numbers[0], lang).toBe('25+');
  }

  await openHome(page, 'en');
  expect((await canvasStats(page)).labels).toEqual(expected('en'));
  await editStatLabel(page, 3, 'EN custom 4');
  await saveDraft(page);
  // Item 2 is stored as an empty item, which PHP returns to the editor as []. A field set on it must survive saving.
  await editStatLabel(page, 1, 'EN item 2 edit');
  await saveDraft(page);

  for (const [lang, fourth, second] of [['ja', custom, undefined], ['zh-CN', custom, undefined], ['en', 'EN custom 4', 'EN item 2 edit']]) {
    await page.evaluate(() => localStorage.clear());
    await openHome(page, lang);
    const stats = await canvasStats(page);
    expect(stats.labels, lang).toEqual(expected(lang, fourth, second));
    expect(stats.numbers[0], lang).toBe('25+');
  }

  await publishFromEditor(page);
  const after = await publicStats(browser, baseURL, languages);
  expect(after.en.labels).toEqual(expected('en', 'EN custom 4', 'EN item 2 edit'));
  expect(after.ja.labels).toEqual(expected('ja'));
  expect(after['zh-CN'].labels).toEqual(expected('zh-CN'));
  for (const lang of languages) expect(after[lang].numbers, lang).toEqual(before[lang].numbers);
});

// ---- 优势条目：标题与描述同样只改这一条、这一种语言 ----

async function advantageTexts(scope) {
  const titles = scope.locator('[data-yk-home-field^="advantage_items."][data-yk-home-field$=".title"], .u-feature h3');
  const descriptions = scope.locator('[data-yk-home-field^="advantage_items."][data-yk-home-field$=".description"], .u-feature p');
  await expect(titles).toHaveCount(4);
  const t = (await titles.allTextContents()).map((text) => text.trim());
  const d = (await descriptions.allTextContents()).map((text) => text.trim());
  return t.map((title, index) => [title, d[index]]);
}

async function editCanvasField(page, field, value) {
  await canvasDoubleClick((await frame(page)).locator(`[data-yk-home-field="${field}"]`));
  const editing = (await frame(page)).locator('[contenteditable].yk-inline-editing');
  await expect(editing).toHaveCount(1);
  await editing.press('Control+A');
  await editing.pressSequentially(value);
  await editing.press('Enter');
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', 'dirty');
}

test('one English advantage title and description stay in their item and language through save, reopen and publish @ci', async ({ page, browser, baseURL }) => {
  const prepared = JSON.parse(fixture('advantage'));
  const { texts } = prepared;
  const languages = ['zh-CN', 'en', 'ja'];
  const english = texts.en.map((pair, index) => (index === 2 ? ['EN-ADV-TITLE-1130', 'EN-ADV-DESC-1130'] : pair));
  const publicTexts = async (langs) => {
    const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
    const result = {};
    try {
      const visitor = await context.newPage();
      for (const lang of langs) {
        expect((await visitor.goto(lang === 'zh-CN' ? '/' : `/${lang}/`)).status()).toBe(200);
        result[lang] = await advantageTexts(visitor);
      }
    } finally { await context.close(); }
    return result;
  };

  const before = await publicTexts(languages);
  for (const lang of languages) expect(before[lang], lang).toEqual(texts[lang]);

  await openHome(page, 'en');
  expect(await advantageTexts(await frame(page))).toEqual(texts.en);
  await editCanvasField(page, 'advantage_items.2.title', 'EN-ADV-TITLE-1130');
  await editCanvasField(page, 'advantage_items.2.description', 'EN-ADV-DESC-1130');
  await saveDraft(page);

  for (const [lang, expected] of [['ja', texts.ja], ['zh-CN', texts['zh-CN']], ['en', english]]) {
    await page.evaluate(() => localStorage.clear());
    await openHome(page, lang);
    expect(await advantageTexts(await frame(page)), lang).toEqual(expected);
  }
  if (prepared.converts) {
    await openHome(page, 'zh-TW');
    expect(await advantageTexts(await frame(page)), 'zh-TW canvas').toEqual(texts['zh-TW']);
  }
  expect(await publicTexts(languages)).toEqual(before);

  await openHome(page, 'en');
  await publishFromEditor(page);
  const after = await publicTexts(prepared.converts ? [...languages, 'zh-TW'] : languages);
  expect(after.en).toEqual(english);
  expect(after.ja).toEqual(texts.ja);
  expect(after['zh-CN']).toEqual(texts['zh-CN']);
  if (prepared.converts) expect(after['zh-TW']).toEqual(texts['zh-TW']);
});
