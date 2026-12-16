// 2.4.x 执行单第 11 项：产品详情模板的发布历史与恢复。
// 发布 A → 发布 B → 在编辑器里把 A 恢复到草稿（匿名访客在中、英、日三种语言的产品页上仍看到 B）→ 再发布（三种语言都看到 A）。
// 恢复之前可用当前样品在真实前台看那一次发布的内容（登录态、询价只读）；匿名访客拿不到历史、也恢复不了。
//
// 用第 02 项的三语言样板（product-template-sample-fixture.php），结束时把样板还原、清掉它的发布历史。本地单独跑：
//   node tests/e2e/run-local.js tests/e2e/product-template-history.spec.js --project=desktop-1440
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('child_process');
const path = require('path');
const { waitPreviewSettled, confirmPublishImpact } = require('./helpers');
const { requestForm } = require('./request-form');

const root = path.resolve(__dirname, '../..');
const fixture = (...args) => JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'product-template-sample-fixture.php'), ...args.map(String)],
  { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }));
const A = 'S11 发布内容 A';
const B = 'S11 发布内容 B';
const LANGS = ['zh-CN', 'en', 'ja'];
let sample = null;

test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  try { sample = fixture('state'); } catch { fixture('seed'); sample = fixture('state'); }
  fixture('history-reset');
  fixture('history-publish', A);
  fixture('history-publish', B);
});
test.afterAll(() => { if (sample) fixture('history-reset'); });
test.beforeEach(({}, info) => test.skip(info.project.name !== 'desktop-1440', 'desktop editor check'));

const templateApi = (page, action) => page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/blox_template_api.php'
  && requestForm(r.request()).get('action') === action);

async function openTemplateEditor(page) {
  await page.goto(`/admin/blox_editor.php?template=${sample.template}&product_lang=zh-CN&sample=${sample.products.complete['zh-CN']}`);
  await waitPreviewSettled(page);
  if (await page.getByTestId('blox-recovery-dialog').isVisible().catch(() => false)) {
    await page.getByTestId('blox-recovery-discard').click();
  }
}

async function openHistory(page) {
  const loaded = templateApi(page, 'history');
  await page.getByTestId('product-template-history-open').click();
  const entries = (await (await loaded).json()).data.entries;
  await expect(page.getByTestId('product-template-history-panel')).toHaveAttribute('data-state', 'ready');
  await expect(page.getByTestId('product-template-history-entry')).toHaveCount(entries.length);
  return entries;
}

/** 匿名访客在三种语言的正式产品页上各看到哪一句标记 */
async function visitorSees(visitor, marker, other) {
  for (const lang of LANGS) {
    const response = await visitor.request.get(sample.urls.complete[lang]);
    expect(response.status(), `${lang} product page`).toBe(200);
    const html = await response.text();
    expect(html, `${lang} visitors see ${marker}`).toContain(marker);
    expect(html, `${lang} visitors do not see ${other}`).not.toContain(other);
  }
}

test('publish A, publish B, restore A to the draft, publish again @ci', async ({ page, browser }) => {
  test.setTimeout(120000);
  page.on('dialog', (dialog) => dialog.accept());
  const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  try {
    expect(fixture('history')).toMatchObject({ draft: B, published: B });
    await visitorSees(visitor, B, A);

    await openTemplateEditor(page);
    const entries = await openHistory(page);
    // 三条：做历史之前的线上版本（补存）、A、B；新的在前
    expect(entries.map((entry) => [entry.current, entry.draft])).toEqual([[true, true], [false, false], [false, false]]);
    const rows = page.getByTestId('product-template-history-entry');
    await expect(rows.nth(0)).toHaveAttribute('data-current', '1');
    await expect(rows.nth(0).getByTestId('product-template-history-restore'), 'the draft already holds this version').toBeDisabled();
    const entryA = entries[1];

    // 恢复之前先看：真实产品页、登录态、询价只读，内容是 A
    const popup = page.waitForEvent('popup');
    await rows.nth(1).getByTestId('product-template-history-preview').click();
    const front = await popup;
    await front.waitForLoadState('domcontentloaded');
    expect(front.url()).toContain(`history=${entryA.id}`);
    const banner = front.getByTestId('product-template-draft-preview');
    await expect(banner).toHaveAttribute('data-history', String(entryA.id));
    await expect(banner).toHaveAttribute('data-product-id', String(sample.products.complete['zh-CN']));
    const template = front.locator(`[data-template-id="${sample.template}"][data-template-draft="1"]`);
    await expect(template.getByText(A, { exact: true })).toHaveCount(1);
    await expect(template).not.toContainText(B);
    await expect(template.locator('form[id^="blox-inquiry"]')).toHaveAttribute('data-yk-preview', '1');
    await front.close();

    // 恢复 A 到草稿：线上仍是 B
    const restored = templateApi(page, 'restore_history');
    // 恢复成功后编辑器 400 ms 后才 location.reload()；waitForLoadState 会在旧文档上立即返回，
    // 所以点击前先登记：主框架对编辑器文档的那次真实导航，以及新文档的 load（页面 load 事件只属主框架，旧文档已触发过）。
    const reloadRequest = page.waitForRequest((request) => request.isNavigationRequest()
      && request.frame() === page.mainFrame()
      && new URL(request.url()).pathname === '/admin/blox_editor.php');
    const reloadLoaded = page.waitForEvent('load');
    await rows.nth(1).getByTestId('product-template-history-restore').click();
    const restoreResponse = await restored;
    expect(requestForm(restoreResponse.request()).get('entry')).toBe(String(entryA.id));
    expect((await restoreResponse.json()).code).toBe(0);
    await reloadRequest;
    await reloadLoaded;
    expect(new URL(page.url()).pathname).toBe('/admin/blox_editor.php');
    await waitPreviewSettled(page);
    expect(fixture('history')).toMatchObject({ draft: A, published: B });
    expect(fixture('history').entries).toHaveLength(3);
    await visitorSees(visitor, B, A);
    const afterRestore = await openHistory(page);
    expect(afterRestore.map((entry) => [entry.current, entry.draft])).toEqual([[true, false], [false, true], [false, false]]);
    await page.getByTestId('product-template-history-open').click();
    await expect(page.getByTestId('product-template-history-panel')).toBeHidden();

    // 再发布：三种语言的访客都回到 A，历史多一条
    const published = templateApi(page, 'publish');
    await page.getByTestId('blox-publish-template').click();
    await confirmPublishImpact(page);
    expect((await (await published).json()).code).toBe(0);
    const state = fixture('history');
    expect(state).toMatchObject({ draft: A, published: A });
    // 新的一条是线上版本；以前那条 A 不再标（同一份内容只标最新的一条）
    expect(state.entries.map((entry) => [entry.current, entry.draft])).toEqual([[true, true], [false, false], [false, false], [false, false]]);
    await visitorSees(visitor, A, B);
  } finally {
    await visitor.close();
  }
});

test('visitors cannot list, preview or restore the history @ci', async ({ page, browser }) => {
  const entries = fixture('history').entries;
  const before = fixture('history');
  const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  try {
    for (const action of ['history', 'restore_history']) {
      const response = await visitor.request.post('/admin/blox_template_api.php', {
        form: { action, id: String(sample.template), entry: String(entries[1].id) },
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        maxRedirects: 0,
      });
      const body = await response.text();
      expect(body, `${action} gives a visitor no history`).not.toContain('"entries"');
      expect(response.status() === 200 && /"code":0\b/.test(body), `${action} is refused`).toBe(false);
    }
    const preview = await visitor.request.get(
      `/admin/product_template_preview.php?template=${sample.template}&product=${sample.products.complete['zh-CN']}&history=${entries[1].id}`,
      { maxRedirects: 0 });
    expect(preview.status()).not.toBe(200);
    expect(fixture('history')).toEqual(before);

    // 登录的编辑者：不是这份模板的记录、或已不存在的记录，一律 404
    const missing = await page.request.get(
      `/admin/product_template_preview.php?template=${sample.template}&product=${sample.products.complete['zh-CN']}&history=999999`);
    expect(missing.status()).toBe(404);
  } finally {
    await visitor.close();
  }
});
