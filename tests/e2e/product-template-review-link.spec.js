// 2.4.x 执行单第 12 项：产品详情模板的客户只读审阅链接。
// 编辑者在模板编辑器里为当前样品（英文产品）建一条链接；没登录的访客凭链接看到建链接那一刻的草稿：
// 固定这份草稿、这一个产品、这种语言；之后改草稿、发布都不改它；访客交不了询价、做不了后台操作；
// 到期、撤销、样品下架之后链接打不开。
//
// 用第 02 项的三语言样板（product-template-sample-fixture.php），结束时还原样板并清掉链接。本地单独跑：
//   node tests/e2e/run-local.js tests/e2e/product-template-review-link.spec.js --project=desktop-1440
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('child_process');
const path = require('path');
const { waitPreviewSettled } = require('./helpers');
const { requestForm } = require('./request-form');

const root = path.resolve(__dirname, '../..');
const fixture = (...args) => JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'product-template-sample-fixture.php'), ...args.map(String)],
  { cwd: root, encoding: 'utf-8', stdio: ['ignore', 'pipe', 'pipe'] }));
const REVIEW = 'S12 待客户确认的设计';
const LATER = 'S12 后来又改的草稿';
const PUBLISHED = 'S12 后来发布的内容';
let sample = null;

test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  try { sample = fixture('state'); } catch { fixture('seed'); sample = fixture('state'); }
  fixture('history-reset');
});
test.afterAll(() => { if (sample) fixture('history-reset'); });
test.beforeEach(({}, info) => test.skip(info.project.name !== 'desktop-1440', 'desktop editor check'));

const templateApi = (page, action) => page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/blox_template_api.php'
  && requestForm(r.request()).get('action') === action);

async function openReviewPanel(page) {
  await page.goto(`/admin/blox_editor.php?template=${sample.template}&product_lang=en&sample=${sample.products.complete.en}`);
  await waitPreviewSettled(page);
  if (await page.getByTestId('blox-recovery-dialog').isVisible().catch(() => false)) {
    await page.getByTestId('blox-recovery-discard').click();
  }
  const listed = templateApi(page, 'review_links');
  await page.getByTestId('product-template-review-open').click();
  expect((await (await listed).json()).code).toBe(0);
  await expect(page.getByTestId('product-template-review-panel')).toHaveAttribute('data-state', 'ready');
}

/** 在面板里建一条链接；返回 { path（/review.php?t=…）, id } */
async function createLink(page, note) {
  await page.getByTestId('product-template-review-days').selectOption('3');
  await page.getByTestId('product-template-review-note').fill(note);
  const created = templateApi(page, 'create_review_link');
  await page.getByTestId('product-template-review-create').click();
  const response = await created;
  expect(requestForm(response.request()).get('product')).toBe(String(sample.products.complete.en));
  const body = await response.json();
  expect(body.code).toBe(0);
  await expect(page.getByTestId('product-template-review-url')).toHaveValue(body.data.url);
  const url = new URL(body.data.url);
  expect(url.pathname).toBe('/review.php');
  expect(url.searchParams.get('t')).toMatch(/^[1-9][0-9]*\.[a-f0-9]{48}$/);
  expect(JSON.stringify(body.data.links), 'the list never carries the token').not.toContain(url.searchParams.get('t').split('.')[1]);
  return { path: url.pathname + url.search, id: Number(url.searchParams.get('t').split('.')[0]) };
}

async function expectClosed(visitor, linkPath, why) {
  const response = await visitor.request.get(linkPath);
  expect(response.status(), why).toBe(404);
  const html = await response.text();
  expect(html, why).toContain('data-testid="template-review-invalid"');
  expect(html, why).not.toContain(REVIEW);
  expect(html, why).not.toContain('yk-blox-product-detail');
}

test('a client opens the fixed draft without signing in; later edits and publishes do not change it @ci', async ({ page, browser }) => {
  test.setTimeout(120000);
  fixture('review-draft', REVIEW);
  const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  try {
    await openReviewPanel(page);
    await expect(page.getByTestId('product-template-review-empty')).toBeVisible();
    const link = await createLink(page, 'For the buyer');
    const row = page.getByTestId('product-template-review-link');
    await expect(row).toHaveCount(1);
    await expect(row).toHaveAttribute('data-link', String(link.id));
    await expect(row).toHaveAttribute('data-active', '1');
    await expect(row).toHaveAttribute('data-current', '1');
    await expect(row).toContainText('For the buyer');

    // 访客：没登录，看到的是那份草稿 + 英文样品；正式页面上没有草稿内容
    const formsBefore = fixture('forms').count;
    const front = await visitor.newPage();
    const opened = await front.goto(link.path);
    expect(opened.status()).toBe(200);
    expect(opened.headers()['cache-control']).toContain('no-store');
    expect(opened.headers()['x-robots-tag']).toContain('noindex');
    expect(opened.headers()['referrer-policy']).toBe('no-referrer');
    const banner = front.getByTestId('product-template-review');
    await expect(banner).toHaveAttribute('data-review-id', String(link.id));
    await expect(banner).toHaveAttribute('data-lang', 'en');
    await expect(banner).toHaveAttribute('data-product-id', String(sample.products.complete.en));
    await expect(front.locator('html')).toHaveAttribute('lang', /^en/);
    const template = front.locator(`.yk-blox-product-detail[data-template-id="${sample.template}"]`);
    await expect(template.getByText(REVIEW, { exact: true })).toHaveCount(1);
    await expect(front.locator('#ik-adminbar, #ik-draft-previewbar, [data-testid="product-template-draft-preview"]')).toHaveCount(0);
    // 询价表单只读：没有提交地址、没有产品签名，字段全部停用；脚本提交也不发请求
    const posts = [];
    front.on('request', (request) => { if (request.method() === 'POST') posts.push(request.url()); });
    const inquiry = template.locator('form[id^="blox-inquiry"]');
    await expect(inquiry).toHaveAttribute('data-yk-preview', '1');
    expect(await inquiry.getAttribute('action')).toBeNull();
    await expect(inquiry.locator('input[name="product_sig"]')).toHaveCount(0);
    expect(await inquiry.locator('fieldset').evaluateAll((sets) => sets.length > 0 && sets.every((set) => set.disabled))).toBe(true);
    await expect(inquiry.locator('button[type="submit"]')).toBeDisabled();
    await inquiry.evaluate((element) => element.requestSubmit());
    await front.waitForTimeout(800);
    expect(posts, 'no request leaves the review page').toEqual([]);
    const official = await visitor.request.get(sample.urls.complete.en);
    expect(await official.text()).not.toContain(REVIEW);

    // 链接只认令牌：另带的产品编号、语言带不偏页面；别的请求方法不接
    const other = await visitor.request.get(`${link.path}&id=${sample.products.zero['zh-CN']}&_lang=ja&slug=x`);
    expect(other.status()).toBe(200);
    const otherHtml = await other.text();
    expect(otherHtml).toContain(`data-product-id="${sample.products.complete.en}"`);
    expect(otherHtml).toContain(REVIEW);
    expect((await visitor.request.post(link.path, { form: { id: '1' } })).status()).toBe(405);
    // 令牌改一位、换成别的记录编号：一律 404
    const token = new URL(link.path, 'http://x').searchParams.get('t');
    const flipped = token.slice(0, -1) + (token.endsWith('0') ? '1' : '0');
    await expectClosed(visitor, `/review.php?t=${flipped}`, 'a changed token');
    await expectClosed(visitor, `/review.php?t=${link.id + 1}.${token.split('.')[1]}`, 'another record id');
    await expectClosed(visitor, '/review.php', 'no token');

    // 之后又改草稿、又发布：链接打开的还是原来那一份
    fixture('review-draft', LATER);
    fixture('history-publish', PUBLISHED);
    await front.reload();
    await expect(template.getByText(REVIEW, { exact: true })).toHaveCount(1);
    await expect(template).not.toContainText(LATER);
    await expect(template).not.toContainText(PUBLISHED);
    expect(await (await visitor.request.get(sample.urls.complete.en)).text()).toContain(PUBLISHED);
    await front.close();
    expect(fixture('forms').count, 'reviewing sends no inquiry').toBe(formsBefore);

    // 面板里标出「模板后来改过」；刷新后不再显示完整地址
    await openReviewPanel(page);
    await expect(page.getByTestId('product-template-review-link')).toHaveAttribute('data-current', '0');
    await expect(page.getByTestId('product-template-review-created')).toBeHidden();
  } finally {
    await visitor.close();
  }
});

test('expired, revoked and unpublished-sample links stop working; visitors cannot manage links @ci', async ({ page, browser }) => {
  test.setTimeout(120000);
  page.on('dialog', (dialog) => dialog.accept());
  const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  try {
    await openReviewPanel(page);
    const expiring = await createLink(page, 'expires');
    const revoked = await createLink(page, 'revoked');
    const kept = await createLink(page, 'kept');
    for (const link of [expiring, revoked, kept]) {
      expect((await visitor.request.get(link.path)).status(), 'fresh links open').toBe(200);
    }

    // 到期
    fixture('review-expire', expiring.id);
    await expectClosed(visitor, expiring.path, 'an expired link');

    // 撤销（编辑器里点）
    const row = page.locator(`[data-testid="product-template-review-link"][data-link="${revoked.id}"]`);
    const done = templateApi(page, 'revoke_review_link');
    await row.getByTestId('product-template-review-revoke').click();
    expect((await (await done).json()).code).toBe(0);
    await expect(row).toHaveAttribute('data-active', '0');
    await expect(row.getByTestId('product-template-review-revoke')).toBeHidden();
    await expectClosed(visitor, revoked.path, 'a revoked link');
    expect((await visitor.request.get(kept.path)).status(), 'other links keep working').toBe(200);

    // 访客管不了链接：列不出、建不了、撤不掉
    for (const action of ['review_links', 'create_review_link', 'revoke_review_link']) {
      const response = await visitor.request.post('/admin/blox_template_api.php', {
        form: { action, id: String(sample.template), product: String(sample.products.complete.en), link: String(kept.id), days: '7' },
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        maxRedirects: 0,
      });
      const body = await response.text();
      expect(response.status() === 200 && /"code":0\b/.test(body), `${action} is refused`).toBe(false);
      expect(body).not.toContain('review.php?t=');
    }
    expect((await visitor.request.get(kept.path)).status(), 'still not revoked').toBe(200);

    // 样品下架：访客本来就看不到的产品，链接也不给看；重新上架后恢复
    fixture('product-status', sample.products.complete.en, 0);
    try {
      await expectClosed(visitor, kept.path, 'an unpublished sample');
      const refused = templateApi(page, 'create_review_link');
      await page.getByTestId('product-template-review-create').click();
      const refusal = await (await refused).json();
      expect(refusal.code, 'no link for an unpublished sample').not.toBe(0);
      expect(JSON.stringify(refusal)).not.toContain('review.php?t=');
    } finally {
      fixture('product-status', sample.products.complete.en, 1);
    }
    expect((await visitor.request.get(kept.path)).status()).toBe(200);
  } finally {
    await visitor.close();
  }
});
