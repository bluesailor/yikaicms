// 2.4.0 执行单第 06 项：在第 02 项三语言样板的真实前台页（Blox 共用模板）上验收询盘归因与通知。
//   - 日文样品页实际提交询盘（Blox 询价元素的提交脚本）→ 询盘挂在日文产品行上，页面语言、型号、来源页都记在这条询盘上；
//   - 后台同一条询盘显示产品、型号、来源页、语言与通知失败；本地假 SMTP 改为接收后在同一条上重新发送成功，归因不变；
//   - 2.4.0 之前的询盘没有归因：语言显示未知，型号与来源页不出，照常可以改跟进状态；
//   - 登录态草稿预览（第 04 项）：表单只读，点提交不发请求；用预览页面上的隐藏字段拼一笔提交也被拒，不落询盘。
// 邮件只发到 tests/fixtures/fake-smtp-sink.js 起的本地假 SMTP（127.0.0.1，先拒收、后接收），不连外部服务器。
// 权限与并发重试见 inquiry-attribution.spec.js 与 MySQL 第 12 步（inquiry-attribution-mysql.php）。
//
// 会改样板与邮件设置（结束时还原）；CI 里每个规格文件有自己的一次性站点（@ci）。本地单独跑：
//   node tests/e2e/run-local.js tests/e2e/product-template-inquiry.spec.js --project=desktop-1440
const { test, expect } = require('./site-diagnostics');
const { execFileSync, spawn } = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const accountPassword = 'Inq@' + crypto.randomBytes(9).toString('hex');
const run = (file, ...args) => execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, file), ...args.map(String)],
  { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], env: { ...process.env, E2E_ACCOUNT_PASSWORD: accountPassword } });
const sampleFixture = (action) => JSON.parse(run('product-template-sample-fixture.php', action));
const inquiryFixture = (...args) => run('inquiry-attribution-fixture.php', ...args);
const MODEL = 'SB-011.25.0980';

let sample = null;
let setup = null;
let sink = null;
const marker = `E2E inquiry ${Date.now()}`;
const state = () => JSON.parse(inquiryFixture('state', marker));
const pathOf = (url) => new URL(url, 'http://127.0.0.1').pathname;

/** 本地假 SMTP：模式写在状态目录的 mode 文件里，每次到密码一步现读 */
async function startSink() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'yk-inquiry-smtp-'));
  fs.writeFileSync(path.join(dir, 'mode'), 'reject');
  const child = spawn(process.execPath, [path.join(root, 'tests/fixtures/fake-smtp-sink.js'), dir], { stdio: 'ignore' });
  await expect.poll(() => fs.existsSync(path.join(dir, 'port')), { timeout: 10000 }).toBe(true);
  return {
    dir, child, port: Number(fs.readFileSync(path.join(dir, 'port'), 'utf8')),
    mode: (value) => fs.writeFileSync(path.join(dir, 'mode'), value),
    events: () => (fs.existsSync(path.join(dir, 'events.jsonl')) ? fs.readFileSync(path.join(dir, 'events.jsonl'), 'utf8') : '')
      .split('\n').filter(Boolean).map((line) => JSON.parse(line)),
  };
}

test.describe.configure({ mode: 'serial' });
test.beforeAll(async ({}, info) => {
  if (info.project.name !== 'desktop-1440') return;
  try { sample = sampleFixture('state'); } catch { sampleFixture('seed'); sample = sampleFixture('state'); }
  sink = await startSink();
  setup = JSON.parse(inquiryFixture('setup', sink.port));
});
test.afterAll(() => {
  if (setup) inquiryFixture('restore');
  if (sink) { sink.child.kill(); fs.rmSync(sink.dir, { recursive: true, force: true }); }
});
test.beforeEach(({}, info) => test.skip(info.project.name !== 'desktop-1440', 'one submission is enough'));

const blocked = (page) => page.locator(`[data-template-id="${sample.template}"] form[id^="blox-inquiry"]`);

test('a Japanese inquiry from the sample page keeps product, model, source page and language through a failed send and a retry @ci', async ({ page, browser, baseURL }, info) => {
  test.setTimeout(180000);
  const productId = sample.products.complete.ja;
  const sourceUrl = sample.urls.complete.ja;

  // 访客：日文样品页（共用 Blox 模板）提交询盘
  const visitor = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  const front = await visitor.newPage();
  await front.goto(sourceUrl);
  await expect(front.locator('html')).toHaveAttribute('lang', 'ja');
  const form = blocked(front);
  await expect(form).toHaveCount(1);
  await expect(form).not.toHaveAttribute('data-yk-preview', '1');
  await expect(form.locator('[name="page_lang"]')).toHaveValue('ja');
  await expect(form.locator('[name="product_id"]')).toHaveValue(String(productId));
  await form.locator('[name="name"]').fill(marker);
  await form.locator('[name="phone"]').fill('+81 3 1234 5678');
  await form.locator('[name="email"]').fill('buyer@example.invalid');
  await form.locator('[name="content"]').fill(`${MODEL} の見積もりをお願いします`);
  await expect.poll(async () => Date.now() / 1000 - Number(await form.locator('[name="form_ts"]').inputValue())).toBeGreaterThanOrEqual(2);
  const submitting = front.waitForResponse((r) => new URL(r.url()).pathname === '/form_submit.php' && r.request().method() === 'POST');
  await form.locator('[type="submit"]').click();
  expect((await (await submitting).json()).code).toBe(0);
  await visitor.close();

  // 数据库：一条询盘，挂在日文产品行上，归因与通知失败都记在它自己的 extra 里
  let saved = state();
  expect(saved.rows).toHaveLength(1);
  const [row] = saved.rows;
  const meta = row.extra._yk_inquiry;
  expect(row.product_id).toBe(productId);
  expect(row.product.lang).toBe('ja');
  expect(row.product_title).toBe(row.product.title);
  expect(meta).toMatchObject({ lang: 'ja', lang_source: 'page', mail: { status: 'failed' } });
  expect.soft(meta.model, '提交时的型号快照').toBe(MODEL);
  expect.soft(meta.page && pathOf(meta.page), '来源页 = 访客提交时所在的日文产品页').toBe(pathOf(sourceUrl));
  expect(row.log).toMatchObject({ status: 'failed', attempts: 1, to_email: 'sales@example.invalid' });
  expect(sink.events().filter((event) => event.event === 'rejected')).toHaveLength(1);
  const logsAfterSubmit = saved.logs;
  const formsAfterSubmit = saved.forms;
  await info.attach('inquiry-row-after-submit.json', { body: JSON.stringify(row, null, 2), contentType: 'application/json' });

  // 后台：同一条询盘上的产品、型号、来源页、语言、通知失败
  const viewUrl = `/admin/form.php?view=${row.id}`;
  await page.goto(viewUrl);
  const detail = page.locator('#detailContent');
  await expect(detail.getByRole('link', { name: row.product_title, exact: true })).toBeVisible();
  await expect(detail.getByTestId('inquiry-page-lang')).toHaveAttribute('data-lang', 'ja');
  await expect(detail.getByTestId('inquiry-page-lang')).toContainText('日本語 (ja)');
  await expect(detail.getByTestId('inquiry-notify')).toHaveAttribute('data-state', 'failed');
  await expect.soft(detail.getByTestId('inquiry-model'), '后台显示型号').toContainText(MODEL);
  const source = detail.getByTestId('inquiry-source-page').locator('a');
  await expect.soft(source, '后台显示来源页').toHaveCount(1);
  if (await source.count() === 1) {
    const href = await source.getAttribute('href');
    expect(pathOf(href)).toBe(pathOf(sourceUrl));
    const opened = await page.request.get(href);
    expect(opened.status()).toBe(200);
    const html = await opened.text();
    expect(html).toContain('lang="ja"');
    expect(html).toContain(MODEL);
  }
  await info.attach('inquiry-failed', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });

  // 跟进状态与备注
  await page.locator('#statusForm select[name="status"]').selectOption('2');
  await page.locator('#statusForm input[name="note"]').fill('E2E sample follow-up');
  const updating = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/admin/form.php'));
  await page.locator('#statusForm button[type="submit"]').click();
  expect((await (await updating).json()).code).toBe(0);

  // 假 SMTP 改为接收，在同一条询盘上重新发送
  sink.mode('accept');
  await page.goto(viewUrl);
  const retrying = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/admin/form.php'));
  await page.locator('#detailContent').getByTestId('inquiry-notify-retry').click();
  expect((await (await retrying).json()).code).toBe(0);
  await page.waitForURL((url) => url.searchParams.get('view') === String(row.id));
  await expect(page.locator('#detailContent').getByTestId('inquiry-notify')).toHaveAttribute('data-state', 'sent');
  await expect(page.locator('#detailContent').getByTestId('inquiry-page-lang')).toHaveAttribute('data-lang', 'ja');
  await expect.soft(page.locator('#detailContent').getByTestId('inquiry-model')).toContainText(MODEL);
  await info.attach('inquiry-sent', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });

  saved = state();
  expect(saved.rows, '重试不新建询盘').toHaveLength(1);
  expect(saved.forms).toBe(formsAfterSubmit);
  expect(saved.logs, '重试不新建日志行').toBe(logsAfterSubmit);
  expect(saved.rows[0].log).toMatchObject({ id: row.log.id, status: 'sent', attempts: 2, error: '' });
  const after = saved.rows[0];
  expect([after.product_id, after.product_title, after.status, after.follow_note]).toEqual([productId, row.product_title, 2, 'E2E sample follow-up']);
  const { mail: mailAfter, ...attributionAfter } = after.extra._yk_inquiry;
  const { mail: mailBefore, ...attributionBefore } = meta;
  expect(attributionAfter, '重试后原始归因不变').toEqual(attributionBefore);
  expect(mailAfter).toEqual(mailBefore);
  const messages = sink.events().filter((event) => event.event === 'message');
  expect(messages).toHaveLength(1);
  expect(messages[0].rcpt).toBe('sales@example.invalid');
  expect(messages[0].subject).toContain(row.product_title);
  await info.attach('inquiry-row-after-retry.json', { body: JSON.stringify(after, null, 2), contentType: 'application/json' });
});

test('an inquiry from before 2.4.0 without attribution still opens and can be followed up @ci', async ({ page }) => {
  await page.goto(`/admin/form.php?view=${setup.historical}`);
  const old = page.locator('#detailContent');
  await expect(old).toContainText('E2E historical buyer');
  await expect(old.getByTestId('inquiry-page-lang')).toHaveAttribute('data-lang', '');
  await expect(old.getByTestId('inquiry-page-lang')).toContainText(/未知|Unknown/);
  await expect(old.getByTestId('inquiry-notify')).toHaveAttribute('data-state', 'unknown');
  await expect(old.getByTestId('inquiry-notify-retry')).toHaveCount(0);
  await expect(old.getByTestId('inquiry-model')).toHaveCount(0);
  await expect(old.getByTestId('inquiry-source-page')).toHaveCount(0);
  await page.locator('#statusForm select[name="status"]').selectOption('3');
  const updating = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/admin/form.php'));
  await page.locator('#statusForm button[type="submit"]').click();
  expect((await (await updating).json()).code).toBe(0);
  const saved = state();
  expect(Number(saved.historical.status)).toBe(3);
  expect(JSON.parse(saved.historical.extra), '历史询盘的数据格式不被改写').toEqual({ name: 'E2E historical buyer', content: 'Inquiry from before 2.4.0' });
});

test('the signed-in draft preview cannot submit an inquiry, not even with its hidden fields replayed @ci', async ({ page }) => {
  const before = state().forms;
  const mailsBefore = sink.events().length;
  const posts = [];
  page.on('request', (request) => { if (request.method() === 'POST' && new URL(request.url()).pathname === '/form_submit.php') posts.push(request.url()); });
  await page.goto(`/admin/product_template_preview.php?template=${sample.template}&product=${sample.products.complete.ja}`);
  await expect(page.getByTestId('product-template-draft-preview')).toHaveAttribute('data-lang', 'ja');
  const form = blocked(page);
  await expect(form).toHaveAttribute('data-yk-preview', '1');
  await expect(form).not.toHaveAttribute('action', /.+/);
  await form.locator('[type="submit"]').evaluate((button) => button.form.requestSubmit(button));
  await page.waitForTimeout(500);
  expect(posts, '预览里点提交不发请求').toEqual([]);

  // 预览页上没被禁用的隐藏字段 + 刚领的 nonce + 访客字段：拼出来的提交也不能落询盘
  const hidden = await form.evaluate((node) => Object.fromEntries(new FormData(node)));
  await expect.poll(() => Date.now() / 1000 - Number(hidden.form_ts || 0)).toBeGreaterThanOrEqual(2);
  const nonce = await page.request.post('/form_nonce.php', { form: { form_slug: 'product-inquiry' } });
  const nonceBody = await nonce.json();
  const replay = await page.request.post('/form_submit.php?_lang=ja', {
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
    form: { ...hidden, form_nonce: String(nonceBody.nonce || nonceBody.data?.nonce || ''),
      name: marker.replace('E2E inquiry', 'E2E inquiry 9'), phone: '+81 3 0000 1111', email: 'preview@example.invalid', content: 'preview replay' },
  });
  let replayCode = null;
  let replayMsg = '';
  try { const body = await replay.json(); replayCode = body.code; replayMsg = String(body.msg || ''); } catch { replayCode = `HTTP ${replay.status()}`; }
  test.info().annotations.push({ type: 'preview-replay', description: `status=${replay.status()} code=${replayCode} msg=${replayMsg} nonce=${nonceBody.code} hidden=${Object.keys(hidden).sort().join(',')}` });
  expect.soft(replayCode, '预览页隐藏字段拼出的提交被拒').not.toBe(0);
  expect(state().forms, '没有新询盘').toBe(before);
  expect(sink.events().length, '没有发信').toBe(mailsBefore);
});
