// Blox 首页多语言回归（2026-11-30 交接单）。只在 run-local 的一次性 SQLite 站点上运行，写入由夹具还原。
//   P1 本地恢复副本跟着创建它的编辑语言走；取消切换留在原语言；旧的不带语言的副本不被套到当前语言
//   P2 简体站点的繁体画布与前台一致（繁体文字、lang="zh-TW"），源文不变、画布不做内联改字；原生繁体站不转换
//   P2 关于区块 CTA 在繁体首页上留在 /zh-TW/，点开后的最终页面仍是繁体
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');
const { frame, waitPreviewSettled, expectClean, headingTextField } = require('./helpers');
const { requestForm } = require('./request-form');

const root = path.resolve(__dirname, '../..');
const fixture = (action) => execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'blox-home-multilingual-fixture.php'), action], { cwd: root, encoding: 'utf8' }).trim();
const editorUrl = (lang) => '/admin/blox_editor.php?home=1' + (lang && lang !== 'zh-CN' ? `&lang=${encodeURIComponent(lang)}` : '');

let pageErrors;
let phpErrors;

test.beforeEach(({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-1440', 'editor language flows are exercised on the desktop baseline');
  pageErrors = [];
  page.on('pageerror', (error) => pageErrors.push(String(error)));
  phpErrors = fixture('errors');
});

test.afterEach(() => {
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
  const target = locator.locator('h1, h2, h3, h4, h5, h6').first();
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
