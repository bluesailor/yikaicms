// 2.4.0 执行单第 03 项：首页发布确认框。首页各语言共用一份文档，确认框列出受影响的已启用语言与共享改动：
//   - 首次发布、或共享部分（版式、源语言文字…）有改动：中文、英文、日文全部列出，没改自己文字的语言也列；
//   - 只改了某种语言自己的文字：只列那种语言，共享部分显示「没有改动」。
// 取消（按钮或 Esc）不写任何东西：匿名访客看到的三种语言首页逐字节不变，首页文档存储的摘要也不变。
// 共享改动那一例最后确认发布，再以匿名访客核对三种语言首页。
//
// 每个规格文件在 CI 里有自己的一次性站点；本地单独跑：
//   node tests/e2e/run-local.js tests/e2e/blox-publish-impact.spec.js --project=desktop-1440
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('child_process');
const path = require('path');
const { openEditor } = require('./helpers');
const { requestForm } = require('./request-form');

const run = (...args) => execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'blox-home-multilingual-fixture.php'), ...args],
  { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8' });
const HOMES = { 'zh-CN': '/', en: '/en/', ja: '/ja/' };
const ALL = ['zh-CN', 'en', 'ja'];

async function snapshot(visitor) {
  const pages = {};
  for (const [lang, url] of Object.entries(HOMES)) {
    const response = await visitor.request.get(url);
    expect(response.status()).toBe(200);
    pages[lang] = await response.text();
  }
  return pages;
}

async function openDialog(page) {
  const summary = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/blox_home_api.php'
    && requestForm(r.request()).get('action') === 'publish_summary');
  await page.getByTestId('blox-publish').click();
  expect((await (await summary).json()).code).toBe(0);
  const dialog = page.getByTestId('blox-publish-impact-dialog');
  await expect(dialog).toHaveAttribute('data-state', 'ready');
  await expect(dialog).toHaveAttribute('data-kind', 'home');
  return dialog;
}

async function listedLanguages(page) {
  return page.getByTestId('blox-publish-impact-languages').locator('li')
    .evaluateAll((rows) => rows.map((row) => row.dataset.lang));
}

// 打开编辑器 → 确认框 → 按钮取消 → 再开 → Esc 取消；返回编辑器页面上的写请求记录
async function checkAndCancel(page, expectLanguages, checkShared) {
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
  const dialog = await openDialog(page);
  await expect(page.getByTestId('blox-publish-impact-languages').locator('li')).toHaveCount(expectLanguages.length);
  expect(await listedLanguages(page)).toEqual(expectLanguages);
  await checkShared();
  await expect(page.getByTestId('blox-publish-impact-confirm')).toBeFocused();

  await page.getByTestId('blox-publish-impact-cancel').click();
  await expect(dialog).toHaveCount(0);
  await openDialog(page);
  await page.keyboard.press('Escape');
  await expect(page.getByTestId('blox-publish-impact-dialog')).toHaveCount(0);
  await page.waitForTimeout(800);
  return writes;
}

test.describe.configure({ mode: 'serial' });

test('shared change lists every enabled language; cancelling writes nothing; confirming publishes all three @ci', async ({ page, browser }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'desktop editor check');
  test.setTimeout(120000);
  const seeded = JSON.parse(run('impact', 'shared'));
  expect(seeded.summary.scope).toBe('all');
  expect(seeded.summary.languages.map((row) => row.code)).toEqual(ALL);
  expect(seeded.summary.languages.filter((row) => row.own).map((row) => row.code), 'the stored draft really holds zh-CN and ja text changes only').toEqual(['zh-CN', 'ja']);
  const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  try {
    const before = await snapshot(visitor);
    expect(before['zh-CN']).toContain(seeded.published['zh-CN']);
    expect(before.ja).toContain(seeded.published.ja);
    expect(before['zh-CN']).not.toContain(seeded.draft['zh-CN']);
    for (const lang of ALL) expect(before[lang]).toContain('S03 共享标题 A');
    const storedBefore = run('hash');

    const writes = await checkAndCancel(page, ALL, async () => {
      const shared = page.getByTestId('blox-publish-impact-shared').locator('li');
      await expect(shared).toHaveCount(1);
      await expect(shared.first()).toContainText('(text)');
    });
    expect(writes, 'cancelling sends no publish or save request').toEqual([]);
    expect(run('hash'), 'the stored homepage documents are untouched').toBe(storedBefore);
    expect(await snapshot(visitor), 'anonymous homepages are identical in every language').toEqual(before);

    // 确认发布：三种语言的访客都看到新的共享标题，中文、日文看到自己的新号召，英文不变
    await openDialog(page);
    const published = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/blox_home_api.php'
      && requestForm(r.request()).get('action') === 'publish');
    await page.getByTestId('blox-publish-impact-confirm').click();
    expect((await (await published).json()).code).toBe(0);
    await expect(page.getByTestId('blox-publish-impact-dialog')).toHaveCount(0);
    const after = await snapshot(visitor);
    for (const lang of ALL) {
      expect(after[lang], `${lang} visitors see the shared heading`).toContain(seeded.heading);
      expect(after[lang]).not.toContain('S03 共享标题 A');
    }
    expect(after['zh-CN']).toContain(seeded.draft['zh-CN']);
    expect(after.ja).toContain(seeded.draft.ja);
    expect(after.en).toContain(seeded.draft.en);
  } finally {
    await visitor.close();
    run('restore');
  }
});

test('a Japanese-only change lists only Japanese and no shared change; cancelling writes nothing @ci', async ({ page, browser }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'desktop editor check');
  test.setTimeout(90000);
  const seeded = JSON.parse(run('impact', 'language'));
  expect(seeded.summary.scope).toBe('languages');
  expect(seeded.summary.languages.map((row) => row.code)).toEqual(['ja']);
  const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  try {
    const before = await snapshot(visitor);
    expect(before.ja).toContain(seeded.published.ja);
    const storedBefore = run('hash');
    const writes = await checkAndCancel(page, ['ja'], async () => {
      await expect(page.getByTestId('blox-publish-impact-shared').locator('li')).toHaveCount(0);
      await expect(page.getByTestId('blox-publish-impact-no-shared')).toBeVisible();
    });
    expect(writes).toEqual([]);
    expect(run('hash')).toBe(storedBefore);
    expect(await snapshot(visitor)).toEqual(before);
  } finally {
    await visitor.close();
    run('restore');
  }
});

test('first publication lists Chinese, English and Japanese; cancelling keeps the native homepage @ci', async ({ page, browser }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'desktop editor check');
  test.setTimeout(90000);
  const seeded = JSON.parse(run('impact', 'first'));
  expect(seeded.summary.first_publish).toBe(true);
  expect(seeded.summary.languages.map((row) => row.code)).toEqual(ALL);
  const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  try {
    const before = await snapshot(visitor);
    for (const lang of ALL) expect(before[lang], 'visitors still get the native homepage').not.toContain('S03 共享标题');
    const storedBefore = run('hash');
    const writes = await checkAndCancel(page, ALL, async () => {
      await expect(page.getByTestId('blox-publish-impact-shared').locator('li')).toHaveCount(1);
    });
    expect(writes).toEqual([]);
    expect(run('hash')).toBe(storedBefore);
    expect(await snapshot(visitor)).toEqual(before);
  } finally {
    await visitor.close();
    run('restore');
  }
});
