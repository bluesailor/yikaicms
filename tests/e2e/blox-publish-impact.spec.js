// 2.4.0 执行单第 03 项：首页发布确认框。首页各语言共用一份文档；有中文、日文各自的待发布改动和一处共享改动时，
// 确认框同时列出中文、日文（英文没改，不列）与共享字段。取消（按钮或 Esc）不写任何东西：匿名访客看到的
// 三种语言首页逐字节不变，首页文档存储的摘要也不变。
//
// 会改首页设置（结束时还原），不带 @ci，单独跑：
//   node tests/e2e/run-local.js tests/e2e/blox-publish-impact.spec.js --project=desktop-1440
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('child_process');
const path = require('path');
const { openEditor } = require('./helpers');
const { requestForm } = require('./request-form');

const run = (action) => execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'blox-home-multilingual-fixture.php'), action],
  { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8' });
const HOMES = { 'zh-CN': '/', en: '/en/', ja: '/ja/' };

test('home publish confirmation lists Chinese and Japanese changes with shared fields; cancelling writes nothing', async ({ page, browser }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'desktop editor check');
  test.setTimeout(90000);
  const seeded = JSON.parse(run('impact'));
  expect(seeded.summary.languages.map((row) => row.code), 'the stored draft really holds zh-CN and ja changes only').toEqual(['zh-CN', 'ja']);
  const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  try {
    const snapshot = async () => {
      const pages = {};
      for (const [lang, url] of Object.entries(HOMES)) {
        const response = await visitor.request.get(url);
        expect(response.status()).toBe(200);
        pages[lang] = await response.text();
      }
      return pages;
    };
    const before = await snapshot();
    expect(before['zh-CN']).toContain(seeded.published['zh-CN']);
    expect(before.ja).toContain(seeded.published.ja);
    expect(before['zh-CN']).not.toContain(seeded.draft['zh-CN']);
    expect(before['zh-CN']).toContain('S03 共享标题 A');
    const storedBefore = run('hash');

    const writes = [];
    page.on('request', (request) => {
      if (request.method() !== 'POST' || new URL(request.url()).pathname !== '/admin/blox_home_api.php') return;
      const action = requestForm(request).get('action') || 'save';
      if (!['preview', 'product_picker', 'publish_summary'].includes(action)) writes.push(action);
    });
    await openEditor(page);
    if (await page.getByTestId('blox-recovery-dialog').isVisible().catch(() => false)) {
      await page.getByTestId('blox-recovery-discard').click();
    }

    const openDialog = async () => {
      const summary = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/blox_home_api.php'
        && requestForm(r.request()).get('action') === 'publish_summary');
      await page.getByTestId('blox-publish').click();
      expect((await (await summary).json()).code).toBe(0);
      const dialog = page.getByTestId('blox-publish-impact-dialog');
      await expect(dialog).toHaveAttribute('data-state', 'ready');
      await expect(dialog).toHaveAttribute('data-kind', 'home');
      return dialog;
    };

    const dialog = await openDialog();
    const languages = page.getByTestId('blox-publish-impact-languages').locator('li');
    await expect(languages).toHaveCount(2);
    expect(await languages.evaluateAll((rows) => rows.map((row) => row.dataset.lang))).toEqual(['zh-CN', 'ja']);
    const shared = page.getByTestId('blox-publish-impact-shared').locator('li');
    await expect(shared).toHaveCount(1);
    await expect(shared.first()).toContainText('(text)');
    await expect(page.getByTestId('blox-publish-impact-confirm')).toBeFocused();

    await page.getByTestId('blox-publish-impact-cancel').click();
    await expect(dialog).toHaveCount(0);
    await openDialog();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('blox-publish-impact-dialog')).toHaveCount(0);
    await page.waitForTimeout(800);

    expect(writes, 'cancelling sends no publish or save request').toEqual([]);
    expect(run('hash'), 'the stored homepage documents are untouched').toBe(storedBefore);
    expect(await snapshot(), 'anonymous homepages are identical in every language').toEqual(before);
  } finally {
    await visitor.close();
    run('restore');
  }
});
