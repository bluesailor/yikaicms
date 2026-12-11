const { test, expect } = require('./site-diagnostics');
const { request: playwrightRequest } = require('@playwright/test');
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const net = require('net');
const os = require('os');
const path = require('path');
const crypto = require('crypto');
const { waitPreviewSettled, confirmPublishImpact } = require('./helpers');
const { requestForm } = require('./request-form');

// 2.4.0 执行单第 09 项：制造业试点的本地演练（没有客户数据，用合成的脱敏样板）。
// 一次性站点上走：约 100 款产品、3 个分类的导入包 → 导入后马上撤销（回到导入前的快照）→ 再导入 → 同一个包重导（0 新建）
// → 改 10 款再导（只认出这 10 款）→ 撤销改动（回到改之前的快照）；
// 10 篇文章、3 个单页与 3 个产品分类在翻译工作中心建批次，关掉浏览器后由计划任务译成英文、日文草稿。
// 同一批里挑一款有型号与参数的产品（PILOT-SB-013）串到底：产品批次译成英、日 → 日文标为已审并从翻译工作中心发布
// → 用第 02 项三语样板的共用产品模板（作用域全部产品）在这款日文产品上看登录态草稿预览 → 编辑器发布模板 → 匿名访客看日文页
// → 日文询盘（本地假 SMTP 收信）→ 后台同一条询盘认出产品与型号。只发这一封，不给 100 款都发。
// 每一步的机器用时打印成一行 PILOT-TIMING JSON。人员用时（收到表格到第一页可审、返工项数、收到询盘到认出型号）没有真人操作员，这里不测。
//
// 这个文件会给站点加 100 款产品与内容；CI 里每个规格文件有自己的一次性站点（@ci）。本地单独跑：
//   node tests/e2e/run-local.js tests/e2e/manufacturing-pilot.spec.js --project=desktop-1440
const root = path.resolve(__dirname, '../..');
const php = process.env.PHP_BINARY || 'php';
const pilotPath = path.join(__dirname, 'manufacturing-pilot-fixture.php');
const contentPath = path.join(__dirname, 'translation-content-fixture.php');
const tasksUrl = '/admin/translation_tasks.php';
const timings = [];
const accountPassword = 'Pil@' + crypto.randomBytes(9).toString('hex');
const runPhp = (file, ...args) => execFileSync(php, [path.join(__dirname, file), ...args.map(String)],
  { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], env: { ...process.env, E2E_ACCOUNT_PASSWORD: accountPassword } });
const sampleFixture = (action) => JSON.parse(runPhp('product-template-sample-fixture.php', action));
let inquirySetUp = false;
let sink = null;
let mock = null;
let mockBase = '';
let mockLog = '';

test.describe.configure({ mode: 'serial' });

const pilot = (...args) => {
  const started = Date.now();
  const out = JSON.parse(execFileSync(php, [pilotPath, ...args.map(String)], { cwd: root, encoding: 'utf8' }).trim().split('\n').pop());
  timings.push({ step: args.join(' '), machine_seconds: out.seconds, wall_seconds: (Date.now() - started) / 1000 });
  return out;
};
const content = (...args) => JSON.parse(execFileSync(php, [contentPath, ...args.map(String)], { cwd: root, encoding: 'utf8' }));
const csrf = (page) => page.locator('meta[name="csrf-token"]').getAttribute('content');
const freePort = () => new Promise((resolve, reject) => {
  const srv = net.createServer();
  srv.once('error', reject);
  srv.listen(0, '127.0.0.1', () => { const { port } = srv.address(); srv.close(() => resolve(port)); });
});
const waitPort = async (port) => {
  for (let i = 0; i < 50; i++) {
    const ok = await new Promise((resolve) => {
      const s = net.connect(port, '127.0.0.1', () => { s.end(); resolve(true); });
      s.once('error', () => resolve(false));
    });
    if (ok) return;
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('mock AI upstream did not start');
};
async function saveLanguages(page, enabled) {
  await page.goto('/admin/setting_lang.php');
  const body = new URLSearchParams({ action: 'save_lang', default_lang: 'zh-CN', admin_lang: 'zh-CN', show_switcher: '0', _token: await csrf(page) });
  enabled.forEach((lang) => body.append('enabled[]', lang));
  const response = await page.request.post('/admin/setting_lang.php', { headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, data: body.toString() });
  expect((await response.json()).code).toBe(0);
}
async function useMockAi(page) {
  await page.goto('/admin/setting_ai.php');
  await page.locator('#aiProfileName').fill('Mock translate');
  await page.locator('input[name="ai_provider"][value="custom_openai"]').check({ force: true });
  await page.locator('#aiApiKey').fill('key-translate-1');
  await page.locator('#aiModelInput').fill('model-t');
  await page.locator('#aiTranslationModel').fill('');
  await page.locator('#aiBaseUrl').fill(`${mockBase}/translate/v1`);
  await page.getByTestId('ai-profile-save').click();
  await page.waitForURL(/\?profile=\d+/);
}
/** 与列表页、翻译工作中心发的是同一个建批请求 */
async function createBatch(page, type, ids, langs) {
  await page.goto(tasksUrl);
  const body = new URLSearchParams({ action: 'create', type, mode: 'missing', _token: await csrf(page) });
  ids.forEach((id) => body.append('ids[]', String(id)));
  langs.forEach((lang) => body.append('langs[]', lang));
  const reply = await (await page.request.post(tasksUrl, { headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, data: body.toString() })).json();
  expect(reply.code, JSON.stringify(reply)).toBe(0);
  return Number(reply.data.id);
}
async function cronRun(baseURL) {
  const api = await playwrightRequest.newContext({ baseURL });
  try {
    const response = await api.get('/cron.php', { params: { token: content('cron-token').token, task: 'translation_batches' } });
    expect(response.status()).toBe(200);
  } finally {
    await api.dispose();
  }
}

test.beforeAll(async () => {
  const port = await freePort();
  mockLog = path.join(os.tmpdir(), `ai-mock-pilot-${process.pid}-${Date.now()}.jsonl`);
  fs.writeFileSync(mockLog, '');
  mock = spawn(php, ['-S', `127.0.0.1:${port}`, path.join(root, 'tests/fixtures/ai-mock-router.php')], { env: { ...process.env, AI_MOCK_LOG: mockLog }, stdio: 'ignore' });
  mockBase = `http://127.0.0.1:${port}`;
  await waitPort(port);
});
test.afterAll(async ({ browser }) => {
  if (mock) mock.kill();
  if (inquirySetUp) runPhp('inquiry-attribution-fixture.php', 'restore');
  if (sink) { sink.child.kill(); fs.rmSync(sink.dir, { recursive: true, force: true }); }
  if (mockLog && fs.existsSync(mockLog + '.dict')) fs.unlinkSync(mockLog + '.dict');
  if (mockLog && fs.existsSync(mockLog)) fs.unlinkSync(mockLog);
  console.log('PILOT-TIMING ' + JSON.stringify(timings));
  pilot('restore');
  const context = await browser.newContext({ baseURL: process.env.BLOX_E2E_BASE_URL, storageState: process.env.BLOX_E2E_STORAGE_STATE });
  try { await saveLanguages(await context.newPage(), ['zh-CN']); } finally { await context.close(); }
});

test('import 100 products in 3 categories, reimport creates nothing, 10 changes are found, undo returns to each snapshot @ci', async ({}, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(300000);
  const empty = pilot('snapshot');
  expect([empty.products, empty.categories]).toEqual([0, 0]);
  expect(pilot('package', 100)).toMatchObject({ products: 100, categories: 3 });

  // 首次导入，马上整批撤销：回到导入前的快照
  let queued = pilot('queue');
  expect(queued.errors).toEqual([]);
  expect(queued.summary).toMatchObject({ products: 100, create: 100, update: 0, error: 0, categories: 3, categories_new: 3 });
  const trial = queued.job;
  expect(pilot('worker', trial)).toMatchObject({ status: 'done', created_products: 100, created_categories: 3, failed: 0 });
  expect(pilot('snapshot')).toMatchObject({ products: 100, categories: 3, models: 100 });
  expect(pilot('undo', trial)).toMatchObject({ result: 'undone', undo_conflicts: 0 });
  const undone = pilot('snapshot');
  expect([undone.products, undone.categories, undone.hash], '撤销首次导入后与导入前相同').toEqual([0, 0, empty.hash]);

  // 再导入一次（正式的那次）
  queued = pilot('queue');
  expect(queued.summary).toMatchObject({ create: 100, categories_new: 3, error: 0 });
  const first = queued.job;
  expect(pilot('worker', first)).toMatchObject({ status: 'done', created_products: 100, created_categories: 3, failed: 0 });
  const imported = pilot('snapshot');
  expect([imported.products, imported.categories, imported.models]).toEqual([100, 3, 100]);

  // 同一个包再导：0 新建，库里一个字不变
  queued = pilot('queue');
  expect(queued.summary).toMatchObject({ create: 0, update: 100, unchanged: 100, error: 0, categories_new: 0 });
  expect(queued.changed_keys).toEqual([]);
  expect(pilot('worker', queued.job)).toMatchObject({ status: 'done', created_products: 0, created_categories: 0, failed: 0 });
  expect(pilot('snapshot').hash, '重导后与导入后的快照相同').toBe(imported.hash);

  // 改 10 款再导：预览只认出这 10 款（标题、摘要）
  pilot('change', 10);
  queued = pilot('queue');
  expect(queued.summary).toMatchObject({ create: 0, update: 100, unchanged: 90, error: 0 });
  expect(queued.changed_keys).toEqual(Array.from({ length: 10 }, (_, i) => `pilot-sb-${i + 1}`));
  expect(queued.changes.sort()).toEqual(['summary', 'title']);
  const change = queued.job;
  expect(pilot('worker', change)).toMatchObject({ status: 'done', created_products: 0, failed: 0 });
  const changed = pilot('snapshot');
  expect(changed.hash).not.toBe(imported.hash);
  expect(changed.products).toBe(100);

  // 撤销改动：回到改之前的快照
  expect(pilot('undo', change)).toMatchObject({ result: 'undone', undo_conflicts: 0 });
  expect(pilot('snapshot').hash, '撤销改动后与改之前的快照相同').toBe(imported.hash);

  await info.attach('pilot-import-timings', { body: JSON.stringify(timings, null, 2), contentType: 'application/json' });
});

test('10 articles, 3 single pages and the 3 categories are translated to English and Japanese drafts by the scheduled worker @ci', async ({ page, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(300000);
  const seeded = pilot('content');
  const categories = pilot('snapshot').category_ids;
  expect([seeded.articles.length, seeded.pages.length, categories.length]).toEqual([10, 3, 3]);
  await saveLanguages(page, ['zh-CN', 'en', 'ja']);
  await useMockAi(page);

  const started = Date.now();
  // 单页的上级是顶层，文章的栏目「试点新闻」先翻（与客户的顺序一致：先栏目、后文章）
  const translated = await (await page.request.post('/admin/channel.php', { form: { action: 'create_translation', src_id: String(seeded.news), to_lang: 'en', _token: await csrf(page) } })).json();
  expect(translated.code, JSON.stringify(translated)).toBe(0);
  const translatedJa = await (await page.request.post('/admin/channel.php', { form: { action: 'create_translation', src_id: String(seeded.news), to_lang: 'ja', _token: await csrf(page) } })).json();
  expect(translatedJa.code, JSON.stringify(translatedJa)).toBe(0);
  const batches = [
    await createBatch(page, 'article', seeded.articles, ['en', 'ja']),
    await createBatch(page, 'page', seeded.pages, ['en', 'ja']),
    await createBatch(page, 'category', categories, ['en', 'ja']),
  ];
  await page.goto('about:blank');
  for (let i = 0; i < 20 && batches.some((batch) => content('state', batch).batch.status !== 'done'); i++) await cronRun(baseURL);
  const states = batches.map((batch) => content('state', batch));
  timings.push({ step: 'translate 10 articles + 3 pages + 3 categories to en/ja (scheduled worker, mock model)', wall_seconds: (Date.now() - started) / 1000 });
  expect(states.map((s) => s.batch.status)).toEqual(['done', 'done', 'done']);
  expect(states.map((s) => s.items.filter((item) => item.status === 'applied').length), '每种都是两种语言的草稿').toEqual([20, 6, 6]);
  expect(states.flatMap((s) => s.items).filter((item) => item.status !== 'applied')).toEqual([]);
  await info.attach('pilot-translation-states', { body: JSON.stringify(states.map((s) => s.batch), null, 2), contentType: 'application/json' });
});

/** 本地假 SMTP（与 product-template-inquiry.spec.js 同一个 tests/fixtures/fake-smtp-sink.js）：这里直接收信 */
async function startSink() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'yk-pilot-smtp-'));
  fs.writeFileSync(path.join(dir, 'mode'), 'accept');
  const child = spawn(process.execPath, [path.join(root, 'tests/fixtures/fake-smtp-sink.js'), dir], { stdio: 'ignore' });
  await expect.poll(() => fs.existsSync(path.join(dir, 'port')), { timeout: 10000 }).toBe(true);
  return { dir, child, port: Number(fs.readFileSync(path.join(dir, 'port'), 'utf8')),
    events: () => (fs.existsSync(path.join(dir, 'events.jsonl')) ? fs.readFileSync(path.join(dir, 'events.jsonl'), 'utf8') : '').split('\n').filter(Boolean).map((line) => JSON.parse(line)) };
}
async function editorApi(page, action, trigger) {
  const response = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/blox_template_api.php' && requestForm(r.request()).get('action') === action);
  await trigger();
  return (await response).json();
}

const KEY = 'pilot-sb-13';
const MODEL = 'PILOT-SB-013';
const SRC = { title: '试点 单排球式回转支承 PILOT-SB-013', summary: '外径 530 mm，适用于工程机械与回转平台（脱敏样板）', body: '试点产品 13 的详情（脱敏样板，不含真实企业数据）。' };
// 模拟模型的词典：型号与数值原样保留，才过得了译文自检
const DICT = {
  ja: { [SRC.title]: '試験用 単列ボール式旋回ベアリング PILOT-SB-013', [SRC.summary]: '外径 530 mm、建設機械および旋回台向け（匿名化サンプル）',
    [SRC.body]: '試験用製品 13 の詳細（匿名化サンプル、実在企業のデータは含みません）。', '外径 (mm)': '外径 (mm)', '材料': '材質', '42CrMo': '42CrMo' },
  en: { [SRC.title]: 'Pilot single-row ball slewing bearing PILOT-SB-013', [SRC.summary]: 'Outer diameter 530 mm, for construction machinery and slewing platforms (sanitized sample)',
    [SRC.body]: 'Details of pilot product 13 (sanitized sample, no real company data).', '外径 (mm)': 'Outer diameter (mm)', '材料': 'Material', '42CrMo': '42CrMo' },
};

test('one imported product end to end: product batch to en/ja, review and publish, ja draft preview, template publish, anonymous view, Japanese inquiry and the model in admin @ci', async ({ page, browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(300000);
  const imported = pilot('snapshot');
  expect([imported.products, imported.categories], '仍是这批导入的 100 款、3 个分类').toEqual([100, 3]);
  let item = pilot('product', KEY);
  expect([item.src.model, item.src.title, item.src.specs]).toEqual([MODEL, SRC.title, { '外径 (mm)': '530', '材料': '42CrMo' }]);
  expect(Object.keys(item.translations), '批次之前没有译文').toEqual([]);
  fs.writeFileSync(`${mockLog}.dict`, JSON.stringify(DICT));
  await saveLanguages(page, ['zh-CN', 'en', 'ja']);

  // 1. 现有产品批次：英、日，由计划任务跑完
  let started = Date.now();
  const batch = await createBatch(page, 'product', [item.src.id], ['en', 'ja']);
  await page.goto('about:blank');
  for (let i = 0; i < 10 && content('state', batch).batch.status !== 'done'; i++) await cronRun(baseURL);
  expect(content('state', batch).items.map((row) => `${row.lang}:${row.status}`)).toEqual(['en:applied', 'ja:applied']);
  timings.push({ step: `product batch ${KEY} to en/ja`, wall_seconds: (Date.now() - started) / 1000 });
  item = pilot('product', KEY);
  const ja = item.translations.ja;
  expect([ja.status, ja.title, ja.model, ja.specs, ja.category_lang]).toEqual([0, DICT.ja[SRC.title], MODEL, { '外径 (mm)': '530', '材質': '42CrMo' }, 'ja']);
  expect([item.translations.en.title, item.translations.en.model]).toEqual([DICT.en[SRC.title], MODEL]);

  // 2. 审核与发布：日文译文编辑页「标为已审」，翻译工作中心勾这款产品、只选日文、点两次「发布已审译文」
  started = Date.now();
  await page.goto(`/admin/product_edit.php?id=${ja.id}`);
  const marking = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('product_edit.php'));
  let reloaded = page.waitForEvent('load');
  await page.locator('#lseMarkReviewed').click();
  expect((await (await marking).json()).code).toBe(0);
  await reloaded;
  await page.goto(`/admin/translation_status.php?kind=products&q=${encodeURIComponent(MODEL)}`);
  await page.locator(`tr[data-source="${item.src.id}"] input[type=checkbox]`).check();
  for (const box of await page.locator('input[name="tss_langs[]"]').all()) {
    if (await box.getAttribute('value') !== 'ja') await box.uncheck();
  }
  const publishing = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('translation_status.php'));
  await page.locator('#tssPublish').click();
  reloaded = page.waitForEvent('load');
  await page.locator('#tssPublish').click();
  expect((await (await publishing).json()).code).toBe(0);
  await reloaded;
  // 日文分类是上一步分类批次建的草稿：启用它（分类的审阅与发布另见 translation-batches-content）
  pilot('category-enable', ja.category_id);
  item = pilot('product', KEY);
  expect([item.translations.ja.status, item.translations.ja.category_status, item.translations.en.status]).toEqual([1, 1, 0]);
  timings.push({ step: 'review + publish the ja translation', wall_seconds: (Date.now() - started) / 1000 });

  // 3. 三语样板的共用产品模板（作用域全部产品）：在这款日文产品上看登录态草稿预览
  sampleFixture('seed');
  const sample = sampleFixture('state');
  const draft = sampleFixture('draft');
  const jaUrl = item.urls.ja;
  await page.goto(`/admin/product_template_preview.php?template=${sample.template}&product=${ja.id}`);
  await expect(page.getByTestId('product-template-draft-preview')).toHaveAttribute('data-lang', 'ja');
  await expect(page.locator(`[data-template-id="${sample.template}"][data-template-draft="1"]`)).toHaveCount(1);
  await expect(page.getByText(draft.marker)).toBeVisible();
  await expect(page.locator('body')).toContainText(MODEL);
  await expect(page.locator('body')).toContainText(DICT.ja[SRC.title]);
  await info.attach('pilot-ja-draft-preview', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
  const visitor = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  const anon = await visitor.newPage();
  try {
    await anon.goto(jaUrl);
    await expect(anon.locator('html')).toHaveAttribute('lang', 'ja');
    await expect(anon.locator(`[data-template-id="${sample.template}"]`)).toHaveCount(1);
    await expect(anon.getByText(draft.marker), '发布前访客看不到草稿').toHaveCount(0);

    // 4. 编辑器里发布模板（确认影响范围），匿名访客再看
    await page.goto(`/admin/blox_editor.php?template=${sample.template}`);
    await waitPreviewSettled(page);
    if (await page.getByTestId('blox-recovery-dialog').isVisible().catch(() => false)) await page.getByTestId('blox-recovery-discard').click();
    expect((await editorApi(page, 'publish', async () => { await page.getByTestId('blox-publish-template').click(); await confirmPublishImpact(page); })).code).toBe(0);
    await anon.goto(jaUrl);
    await expect(anon.locator(`[data-template-id="${sample.template}"]`)).toHaveCount(1);
    await expect(anon.getByText(draft.marker), '发布后访客看到').toBeVisible();
    await expect(anon.locator('body')).toContainText(MODEL);
    await expect(anon.locator('body')).toContainText(DICT.ja[SRC.title]);
    await info.attach('pilot-ja-public', { body: await anon.screenshot({ fullPage: true }), contentType: 'image/png' });

    // 5. 日文询盘：本地假 SMTP 收信；同一条询盘挂在这款日文产品上，记着型号与页面语言
    sink = await startSink();
    runPhp('inquiry-attribution-fixture.php', 'setup', sink.port);
    inquirySetUp = true;
    const marker = `E2E inquiry ${Date.now()}`;
    const form = anon.locator(`[data-template-id="${sample.template}"] form[id^="blox-inquiry"]`);
    await expect(form).toHaveCount(1);
    await expect(form.locator('[name=page_lang]')).toHaveValue('ja');
    await expect(form.locator('[name=product_id]')).toHaveValue(String(ja.id));
    await form.locator('[name=name]').fill(marker);
    await form.locator('[name=phone]').fill('+81 3 1234 5678');
    await form.locator('[name=email]').fill('buyer@example.invalid');
    await form.locator('[name=content]').fill(`${MODEL} の見積もりをお願いします`);
    await expect.poll(async () => Date.now() / 1000 - Number(await form.locator('[name=form_ts]').inputValue())).toBeGreaterThanOrEqual(2);
    const submitting = anon.waitForResponse((r) => new URL(r.url()).pathname === '/form_submit.php' && r.request().method() === 'POST');
    await form.locator('[type=submit]').click();
    expect((await (await submitting).json()).code).toBe(0);
    const saved = JSON.parse(runPhp('inquiry-attribution-fixture.php', 'state', marker));
    expect(saved.rows).toHaveLength(1);
    const [inquiry] = saved.rows;
    expect([inquiry.product_id, inquiry.product.lang, inquiry.extra._yk_inquiry.lang, inquiry.extra._yk_inquiry.model]).toEqual([ja.id, 'ja', 'ja', MODEL]);
    expect(inquiry.log).toMatchObject({ status: 'sent', to_email: 'sales@example.invalid' });
    expect(sink.events().filter((event) => event.event === 'message')).toHaveLength(1);

    // 6. 后台同一条询盘：产品、型号、页面语言
    started = Date.now();
    await page.goto(`/admin/form.php?view=${inquiry.id}`);
    const detail = page.locator('#detailContent');
    await expect(detail.getByRole('link', { name: inquiry.product_title, exact: true })).toBeVisible();
    await expect(detail.getByTestId('inquiry-model')).toContainText(MODEL);
    await expect(detail.getByTestId('inquiry-page-lang')).toHaveAttribute('data-lang', 'ja');
    timings.push({ step: 'open the inquiry in admin and read the model', wall_seconds: (Date.now() - started) / 1000 });
    await info.attach('pilot-inquiry-admin', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
    const chain = { import_key: KEY, source_product: item.src.id, ja_product: ja.id, en_product: item.translations.en.id, template: sample.template, inquiry: inquiry.id, model: MODEL };
    console.log('PILOT-CHAIN ' + JSON.stringify(chain));
    await info.attach('pilot-chain', { body: JSON.stringify(chain, null, 2), contentType: 'application/json' });
  } finally {
    await visitor.close();
  }
});
