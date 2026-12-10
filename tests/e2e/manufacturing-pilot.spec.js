const { test, expect } = require('./site-diagnostics');
const { request: playwrightRequest } = require('@playwright/test');
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const net = require('net');
const os = require('os');
const path = require('path');

// 2.4.0 执行单第 09 项：制造业试点的本地演练（没有客户数据，用合成的脱敏样板）。
// 一次性站点上走：约 100 款产品、3 个分类的导入包 → 导入后马上撤销（回到导入前的快照）→ 再导入 → 同一个包重导（0 新建）
// → 改 10 款再导（只认出这 10 款）→ 撤销改动（回到改之前的快照）；
// 10 篇文章、3 个单页与 3 个产品分类在翻译工作中心建批次，关掉浏览器后由计划任务译成英文、日文草稿。
// 模板预览、发布与日文询盘由 product-template-sample.spec.js 覆盖（同一份三语样板），不在这里重复。
// 每一步的机器用时打印成一行 PILOT-TIMING JSON。人员用时（收到表格到第一页可审、返工项数、收到询盘到认出型号）没有真人操作员，这里不测。
//
// 这个文件会给站点加 100 款产品与内容，所以不带 @ci 标记，单独跑：
//   node tests/e2e/run-local.js tests/e2e/manufacturing-pilot.spec.js --project=desktop-1440
const root = path.resolve(__dirname, '../..');
const php = process.env.PHP_BINARY || 'php';
const pilotPath = path.join(__dirname, 'manufacturing-pilot-fixture.php');
const contentPath = path.join(__dirname, 'translation-content-fixture.php');
const tasksUrl = '/admin/translation_tasks.php';
const timings = [];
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
  if (mockLog && fs.existsSync(mockLog)) fs.unlinkSync(mockLog);
  console.log('PILOT-TIMING ' + JSON.stringify(timings));
  pilot('restore');
  const context = await browser.newContext({ baseURL: process.env.BLOX_E2E_BASE_URL, storageState: process.env.BLOX_E2E_STORAGE_STATE });
  try { await saveLanguages(await context.newPage(), ['zh-CN']); } finally { await context.close(); }
});

test('import 100 products in 3 categories, reimport creates nothing, 10 changes are found, undo returns to each snapshot', async ({}, info) => {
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

test('10 articles, 3 single pages and the 3 categories are translated to English and Japanese drafts by the scheduled worker', async ({ page, baseURL }, info) => {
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
