const { test, expect } = require('./site-diagnostics');
const { request: playwrightRequest } = require('@playwright/test');
const { spawn, execFileSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const net = require('net');
const os = require('os');
const path = require('path');

// 批量翻译扩到文章与单页（2.4.0 路线图 4.5 第 1 项）。在一次性站点上从后台界面走一遍：
// 中文 → 英文 / 日文、关掉浏览器后接着跑、暂停 / 继续 / 重试、缺上级栏目后的恢复、
// 执行器中途被杀后不重复不覆盖、各种类的权限，以及同一站点上的产品批次。
// 模型请求打到本地模拟上游（tests/fixtures/ai-mock-router.php 的 /translate/ 路由）。
//
// 这个文件会给站点加栏目、文章、单页和账号，所以不带 @ci 标记（@ci 的用例共用一个站点），单独跑：
//   node tests/e2e/run-local.js tests/e2e/translation-batches-content.spec.js --project=desktop-1440
const root = path.resolve(__dirname, '../..');
const php = process.env.PHP_BINARY || 'php';
const fixturePath = path.join(__dirname, 'translation-content-fixture.php');
const tasksUrl = '/admin/translation_tasks.php';
let mock = null;
let mockBase = '';
let mockLog = '';
let seed = null;
let pageBatch = 0;

test.describe.configure({ mode: 'serial' });

const fixture = (args, env = {}) => JSON.parse(execFileSync(php, [fixturePath, ...args.map(String)], { cwd: root, encoding: 'utf8', env: { ...process.env, ...env } }));
const state = (batch) => fixture(['state', batch]);
const statuses = (batch) => state(batch).items.map((item) => `${item.lang}:${item.status}`);
const mockCount = () => fs.readFileSync(mockLog, 'utf8').split('\n').filter((line) => line.includes('/translate/v1/chat/completions')).length;
const setControl = (control) => fs.writeFileSync(`${mockLog}.control`, JSON.stringify(control));
const clearControl = () => { if (fs.existsSync(`${mockLog}.control`)) fs.unlinkSync(`${mockLog}.control`); };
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
const csrf = (page) => page.locator('meta[name="csrf-token"]').getAttribute('content');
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
async function createBatch(page, type, ids, langs, mode = 'missing') {
  await page.goto(tasksUrl);
  const body = new URLSearchParams({ action: 'create', type, mode, _token: await csrf(page) });
  ids.forEach((id) => body.append('ids[]', String(id)));
  langs.forEach((lang) => body.append('langs[]', lang));
  const reply = await (await page.request.post(tasksUrl, { headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, data: body.toString() })).json();
  expect(reply.code, JSON.stringify(reply)).toBe(0);
  return Number(reply.data.id);
}
async function batchAction(page, action, batch) {
  await page.goto(tasksUrl);
  const reply = await (await page.request.post(tasksUrl, { form: { action, batch_id: String(batch), _token: await csrf(page) } })).json();
  expect(reply.code, JSON.stringify(reply)).toBe(0);
}
/** 关掉浏览器：这个站点上不留任何打开的页面 */
const closeBrowser = (page) => page.goto('about:blank');
/** 服务器计划任务对定时任务地址的一次请求：不带登录状态。令牌只在内存里 */
async function cronRun(baseURL) {
  const api = await playwrightRequest.newContext({ baseURL });
  try {
    const response = await api.get('/cron.php', { params: { token: fixture(['cron-token']).token, task: 'translation_batches' } });
    expect(response.status()).toBe(200);
    return await response.text();
  } finally {
    await api.dispose();
  }
}
/** 一个可以被杀掉的后台执行器进程（与定时任务同一段代码） */
const startWorker = () => {
  const child = spawn(php, [fixturePath, 'worker'], { cwd: root, stdio: 'ignore' });
  child.done = new Promise((resolve) => child.once('exit', resolve));
  return child;
};
const waitDone = (batch, timeout = 90000) => expect.poll(() => state(batch).batch.status, { timeout, intervals: [500] }).toBe('done');

test.beforeAll(async () => {
  const port = await freePort();
  mockLog = path.join(os.tmpdir(), `ai-mock-tbc-${process.pid}-${Date.now()}.jsonl`);
  fs.writeFileSync(mockLog, '');
  mock = spawn(php, ['-S', `127.0.0.1:${port}`, path.join(root, 'tests/fixtures/ai-mock-router.php')], { env: { ...process.env, AI_MOCK_LOG: mockLog }, stdio: 'ignore' });
  mockBase = `http://127.0.0.1:${port}`;
  await waitPort(port);
});
test.afterAll(async ({ browser }) => {
  if (mock) mock.kill();
  clearControl();
  if (mockLog && fs.existsSync(mockLog)) fs.unlinkSync(mockLog);
  // 语言设置还原（前面的用例失败时也要还原）
  const context = await browser.newContext({ baseURL: process.env.BLOX_E2E_BASE_URL, storageState: process.env.BLOX_E2E_STORAGE_STATE });
  try { await saveLanguages(await context.newPage(), ['zh-CN']); } finally { await context.close(); }
});

test('articles: zh → en + ja from the article list, finished after the browser is closed', async ({ page }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(180000);
  seed = fixture(['seed']);
  await saveLanguages(page, ['zh-CN', 'en', 'ja']);
  await useMockAi(page);

  // 另开一个标签页建批：建批请求一返回就关掉它
  const tab = await page.context().newPage();
  await tab.goto('/admin/article.php?lang=zh-CN&per_page=100');
  for (const id of seed.articles) await tab.locator(`input.row-check[value="${id}"]`).check();
  await tab.locator('#bulkAction').selectOption('batch_translate');
  await tab.getByRole('button', { name: /^(应用|Apply)$/ }).click();
  const dialog = tab.locator('#tbtDialog');
  await expect(dialog).toBeVisible();
  await expect(dialog).toHaveAttribute('data-type', 'article');
  await dialog.locator('input[name="langs[]"][value="en"]').check();
  await dialog.locator('input[name="langs[]"][value="ja"]').check();
  await info.attach('article-list-batch-dialog', { body: await tab.screenshot(), contentType: 'image/png' });
  await dialog.locator('button[type="submit"]').click();
  // 建批成功后页面转去任务页：地址一出来（任务页的脚本还没跑）就把标签页关掉
  await tab.waitForURL(/translation_tasks\.php\?id=\d+/, { waitUntil: 'commit' });
  const batch = Number(new URL(tab.url()).searchParams.get('id'));
  await tab.close();
  await closeBrowser(page);

  // 没有任何页面开着：只有后台执行器在跑
  await waitDone(batch);
  const done = state(batch);
  expect(done.batch.content_type).toBe('article');
  expect(done.items.map((item) => item.status)).toEqual(Array(6).fill('applied'));
  expect(done.items.every((item) => item.attempts === 1)).toBeTruthy();
  expect(done.batch.requests).toBe(mockCount());
  expect(done.events).toEqual(expect.arrayContaining(['created', 'done']));
  const rows = fixture(['translations', 'article', ...seed.articles]);
  expect(rows.map((row) => `${row.source}:${row.lang}`).sort()).toEqual(seed.articles.flatMap((id) => [`${id}:en`, `${id}:ja`]).sort());
  for (const row of rows) {
    expect(row.channel_id, '译文挂在目标语言的栏目下').toBe(row.lang === 'en' ? seed.newsEn : seed.newsJa);
    expect(row.status, '机器译文是草稿').toBe(0);
    expect(row.title).toMatch(/^Translated \d+/);
  }

  // 回到任务页：6 项都已存为草稿，能打开译文
  await page.goto(`${tasksUrl}?id=${batch}`);
  await expect(page.locator('#tbtBatch')).toHaveAttribute('data-type', 'article');
  const taskRows = page.locator('#tbtRows tr');
  await expect(taskRows).toHaveCount(6);
  await expect(taskRows.filter({ hasText: /已存为草稿/ })).toHaveCount(6);
  await expect(page.locator('#tbtRun')).toBeDisabled();
  await info.attach('article-batch-done', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
  await taskRows.first().getByRole('link', { name: /打开译文/ }).click();
  await expect(page).toHaveURL(/article_edit\.php\?id=\d+/);
  await expect(page.locator('input[name="title"]')).toHaveValue(/^Translated \d+/);

  // 同样的文章再建一批：都已有译文，不再发请求
  const sent = mockCount();
  const again = await createBatch(page, 'article', seed.articles, ['en', 'ja']);
  expect(statuses(again)).toEqual(seed.articles.flatMap(() => ['en:exists', 'ja:exists']));
  expect(mockCount()).toBe(sent);
});

test('pages: from the translation center; a sub-page waits for its parent channel and recovers after Retry', async ({ page }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(180000);
  const before = mockCount();
  await page.goto('/admin/translation_status.php?kind=pages&q=E2E');
  for (const id of [seed.contact, seed.history]) await page.locator(`tr[data-source="${id}"] input[type=checkbox]`).check();
  await page.locator('#tssMissing').click();
  await page.waitForURL(/translation_tasks\.php\?id=\d+/);
  pageBatch = Number(new URL(page.url()).searchParams.get('id'));
  await expect(page.locator('#tbtBatch')).toHaveAttribute('data-type', 'page');

  const rows = page.locator('#tbtRows tr');
  await expect(rows).toHaveCount(4);
  await expect(page.locator('#tbtRows')).not.toContainText(/等待|翻译中/, { timeout: 60000 });
  // 顶层单页两种语言都建好；子单页两种语言都在等上级栏目，说明里写着是哪个栏目
  await expect(rows.filter({ hasText: /已存为草稿/ })).toHaveCount(2);
  const waiting = rows.filter({ hasText: /等上级栏目/ });
  await expect(waiting).toHaveCount(2);
  await expect(waiting.first()).toContainText('E2E关于');
  await info.attach('page-batch-waiting-for-parent', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
  let current = state(pageBatch);
  const held = current.items.filter((item) => item.source_id === seed.history);
  expect(held.map((item) => [item.status, item.attempts, item.target_id, item.has_result])).toEqual([['blocked', 0, 0, false], ['blocked', 0, 0, false]]);
  expect(mockCount() - before, '等上级栏目的项没有发模型请求').toBe(current.batch.requests);
  let pages = fixture(['translations', 'page', seed.contact, seed.history]);
  expect(pages.map((row) => `${row.source}:${row.lang}:${row.parent_id}:${row.bodies}:${row.status}`).sort()).toEqual([`${seed.contact}:en:0:1:0`, `${seed.contact}:ja:0:1:0`]);

  // 有了译文的原文单页，编辑页里还是它自己的名称（语言版本条曾把编辑页的页面数据换成译文的正文行）
  await page.goto(`/admin/page_edit.php?id=${seed.contact}`);
  await expect(page.locator('input[name="name"]')).toHaveValue('E2E联系我们');

  // 保存也是保存它自己：只改描述后存盘，名称、别名、正文还是这一页的，两份译文一个字都不变
  const pageRows = () => fixture(['page-rows', seed.contact, ...fixture(['translations', 'page', seed.contact]).map((row) => row.id)]);
  const beforeSave = pageRows();
  expect(beforeSave).toHaveLength(3);
  await page.locator('textarea[name="description"]').fill('E2E联系我们（改过的描述）');
  const saving = page.waitForResponse((response) => response.request().method() === 'POST' && response.url().includes('page_edit.php'));
  await page.locator('#editForm button[type="submit"]').click();
  expect((await (await saving).json()).code).toBe(0);
  const afterSave = pageRows();
  expect([afterSave[0].name, afterSave[0].slug, afterSave[0].lang, afterSave[0].body_title]).toEqual([beforeSave[0].name, beforeSave[0].slug, 'zh-CN', beforeSave[0].body_title]);
  expect(afterSave[0].description).toBe('E2E联系我们（改过的描述）');
  expect(afterSave[0].body, '存下的正文是这一页自己的').toContain('E2E联系我们页面正文');
  expect(afterSave[0].content).toBe(afterSave[0].body);
  expect(afterSave.slice(1), '译文的栏目行和正文行原样').toEqual(beforeSave.slice(1));

  await page.goto(`${tasksUrl}?id=${pageBatch}`);
  await expect(rows).toHaveCount(4);

  // 上级栏目还没翻就点重试：照样等，不发请求
  const sent = mockCount();
  await page.getByRole('button', { name: '重试失败项' }).click();
  await expect(page.locator('#tbtRun')).toBeEnabled();
  await page.locator('#tbtRun').click();
  await expect(waiting).toHaveCount(2, { timeout: 30000 });
  await expect(page.locator('#tbtRun')).toBeDisabled();
  expect(mockCount()).toBe(sent);

  // 用单条翻译把上级栏目「E2E关于」翻成英文（日文不翻），再点重试
  const translated = await (await page.request.post('/admin/channel.php', { form: { action: 'create_translation', src_id: String(seed.about), to_lang: 'en', _token: await csrf(page) } })).json();
  expect(translated.code, JSON.stringify(translated)).toBe(0);
  const afterParent = mockCount();
  await page.getByRole('button', { name: '重试失败项' }).click();
  await expect(page.locator('#tbtRun')).toBeEnabled();
  await page.locator('#tbtRun').click();
  await expect(rows.filter({ hasText: /已存为草稿/ })).toHaveCount(3, { timeout: 60000 });
  await expect(waiting).toHaveCount(1);
  await info.attach('page-batch-after-retry', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });

  current = state(pageBatch);
  expect(statuses(pageBatch).sort()).toEqual(['en:applied', 'en:applied', 'ja:applied', 'ja:blocked']);
  expect(mockCount() - afterParent, '只有英文子单页这一项发了请求').toBeGreaterThan(0);
  pages = fixture(['translations', 'page', seed.contact, seed.history]);
  const child = pages.filter((row) => row.source === seed.history);
  expect(child).toHaveLength(1);
  expect([child[0].lang, child[0].parent_group, child[0].parent_lang, child[0].bodies, child[0].status]).toEqual(['en', seed.about, 'en', 1, 0]);
  expect(pages.filter((row) => row.source === seed.contact)).toHaveLength(2);

  // 打开译文：进的是单页编辑页
  await rows.filter({ hasText: 'E2E公司历史' }).filter({ hasText: /已存为草稿/ }).getByRole('link', { name: /打开译文/ }).click();
  await expect(page).toHaveURL(/page_edit\.php\?id=\d+/);
  await expect(page.locator('input[name="name"]')).toHaveValue(/^Translated \d+/);
});

test('pause, resume and retry are carried by the scheduled worker while no browser is open', async ({ page, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(240000);

  // 服务商故障：建批后后台执行器试了一次，两项都回到等待（带退避时间）
  setControl({ '*': '500' });
  const batch = await createBatch(page, 'article', seed.more.slice(0, 2), ['en']);
  await closeBrowser(page);
  await expect.poll(() => state(batch).items.map((item) => `${item.status}:${item.attempts}`), { timeout: 60000, intervals: [500] }).toEqual(['pending:1', 'pending:1']);
  expect(state(batch).items.every((item) => item.error !== '')).toBeTruthy();

  // 在任务页点「暂停」，关掉浏览器；服务商恢复、退避时间也过了，定时任务来了也不动
  await page.goto(`${tasksUrl}?id=${batch}`);
  await page.locator('#tbtPause').click();
  await expect.poll(() => state(batch).batch.status).toBe('paused');
  await info.attach('article-batch-paused', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
  await closeBrowser(page);
  clearControl();
  fixture(['expire', batch]);
  let sent = mockCount();
  await cronRun(baseURL);
  expect(mockCount(), '暂停期间不发模型请求').toBe(sent);
  expect(statuses(batch)).toEqual(['en:pending', 'en:pending']);

  // 继续（任务页的同一个请求），浏览器关着；定时任务把它做完
  await batchAction(page, 'resume', batch);
  await closeBrowser(page);
  await cronRun(baseURL);
  await waitDone(batch);
  expect(state(batch).items.map((item) => `${item.status}:${item.attempts}`)).toEqual(['applied:2', 'applied:2']);
  let rows = fixture(['translations', 'article', ...seed.more.slice(0, 2)]);
  expect(rows.map((row) => `${row.source}:${row.lang}`)).toEqual(seed.more.slice(0, 2).map((id) => `${id}:en`));

  // 一直失败到用完三次：记为失败；服务商恢复后点「重试失败项」，关掉浏览器，定时任务做完
  setControl({ '*': '500' });
  const failing = await createBatch(page, 'article', [seed.more[2]], ['ja']);
  await closeBrowser(page);
  for (let attempt = 1; attempt <= 3; attempt++) {
    await expect.poll(() => state(failing).items[0].attempts, { timeout: 60000, intervals: [500] }).toBe(attempt);
    await expect.poll(() => state(failing).items[0].status, { timeout: 60000, intervals: [500] }).toBe(attempt < 3 ? 'pending' : 'failed');
    if (attempt < 3) {
      fixture(['expire', failing]);
      await cronRun(baseURL);
    }
  }
  expect(fixture(['translations', 'article', seed.more[2]])).toEqual([]);
  clearControl();
  await page.goto(`${tasksUrl}?id=${failing}`);
  await expect(page.locator('#tbtRows tr').filter({ hasText: /失败/ })).toHaveCount(1);
  await info.attach('article-batch-failed', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
  sent = mockCount();
  await page.getByRole('button', { name: '重试失败项' }).click();
  await expect.poll(() => state(failing).batch.status).toBe('running');
  await closeBrowser(page);
  await cronRun(baseURL);
  await waitDone(failing);
  expect(statuses(failing)).toEqual(['ja:applied']);
  expect(mockCount()).toBeGreaterThan(sent);
  rows = fixture(['translations', 'article', seed.more[2]]);
  expect(rows.map((row) => [row.lang, row.channel_id, row.status])).toEqual([['ja', seed.newsJa, 0]]);
});

test('a worker killed mid-request: nothing is duplicated and reviewed published translations stay live', async ({ page, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(240000);
  const front = async (url, text) => {
    const response = await page.request.get(url);
    expect(response.status(), url).toBe(200);
    expect(await response.text(), url).toContain(text);
  };
  const before = fixture(['reviewed']);
  expect(before.status).toEqual([1, 1, 1]);
  await front(before.article_url, 'E2E reviewed article body, checked by a person.');
  await front(before.page_url, 'E2E reviewed page body, checked by a person.');

  // 原文改了：已审已发布的英文文章与英文单页过期。建三批，不触发后台执行（留给下面会被杀掉的执行器）
  fixture(['touch']);
  const articleBatch = fixture(['create', 'article', 'update', 'en', seed.reviewedSrc]).batch_id;
  const pageUpdate = fixture(['create', 'page', 'update', 'en', seed.policy]).batch_id;
  const fresh = fixture(['create', 'article', 'missing', 'en,ja', seed.fresh]).batch_id;
  expect([state(articleBatch).batch.total, state(pageUpdate).batch.total, state(fresh).batch.total]).toEqual([1, 1, 2]);

  // 执行器发出第一个请求、回复还没到时被杀
  const sent = mockCount();
  setControl({ [String(sent + 1)]: 'slow:8' });
  const killed = startWorker();
  await expect.poll(() => mockCount(), { timeout: 30000, intervals: [100] }).toBe(sent + 1);
  killed.kill('SIGKILL');
  await killed.done;
  clearControl();
  const held = state(articleBatch).items[0];
  expect([held.status, held.leased, held.has_result]).toEqual(['generating', true, false]);
  expect(fixture(['reviewed']).hash, '执行器被杀后，线上译文一个字没动').toBe(before.hash);
  await front(before.article_url, 'E2E reviewed article body, checked by a person.');

  // 租约还没到：这时在任务页点「开始」，被领走的那一项谁也不碰、不重发请求
  await page.goto(`${tasksUrl}?id=${articleBatch}`);
  const stepped = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === tasksUrl && (r.request().postData() || '').includes('step'));
  await page.locator('#tbtRun').click();
  await stepped;
  await expect(page.locator('#tbtRows')).toContainText('翻译中');
  expect(state(articleBatch).items[0].status).toBe('generating');
  expect(mockCount()).toBe(sent + 1);
  await closeBrowser(page);

  // 租约到期：两个执行器进程和定时任务同时接手
  fixture(['expire', articleBatch]);
  const workers = [startWorker(), startWorker()];
  await Promise.all([cronRun(baseURL), ...workers.map((worker) => worker.done)]);
  await cronRun(baseURL);
  for (const batch of [articleBatch, pageUpdate, fresh]) await waitDone(batch);
  expect(statuses(articleBatch)).toEqual(['en:proposed']);
  expect(statuses(pageUpdate)).toEqual(['en:proposed']);
  expect(statuses(fresh)).toEqual(['en:applied', 'ja:applied']);
  expect(state(articleBatch).items[0].attempts, '被杀的执行器领过一次，接手的领过一次').toBe(2);

  const after = fixture(['reviewed']);
  expect(after.hash, '已审已发布的文章、单页（栏目行与正文行）逐字节没变').toBe(before.hash);
  expect(after.status).toEqual([1, 1, 1]);
  expect([after.article_rows, after.page_rows, after.page_bodies, after.proposals]).toEqual([1, 1, 1, 2]);
  await front(before.article_url, 'E2E reviewed article body, checked by a person.');
  await front(before.page_url, 'E2E reviewed page body, checked by a person.');
  const rows = fixture(['translations', 'article', seed.fresh]);
  expect(rows.map((row) => `${row.lang}:${row.status}`), '新文章每种语言正好一份草稿').toEqual(['en:0', 'ja:0']);

  // 任务页：新译文存为待审，进编辑页逐字段审阅
  await page.goto(`${tasksUrl}?id=${articleBatch}`);
  await expect(page.locator('#tbtRows')).toContainText('已存为待审');
  await page.locator('#tbtRows a', { hasText: '去审阅' }).click();
  await expect(page).toHaveURL(/article_edit\.php/);
  await expect(page.locator('#lseProposal')).toBeVisible();
  await expect(page.locator('input[name="title"]')).toHaveValue('E2E Reviewed annual report');
  await info.attach('article-proposal-panel', { body: await page.locator('#lseProposal').screenshot(), contentType: 'image/png' });
  await page.goto(`${tasksUrl}?id=${pageUpdate}`);
  await expect(page.locator('#tbtRows')).toContainText('已存为待审');
  await page.locator('#tbtRows a', { hasText: '去审阅' }).click();
  await expect(page).toHaveURL(/page_edit\.php/);
  await expect(page.locator('#lseProposal')).toBeVisible();
  await info.attach('page-proposal-panel', { body: await page.locator('#lseProposal').screenshot(), contentType: 'image/png' });
});

test('each account sees and starts only the kinds it may edit; product batches still run on the same site', async ({ page, browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(180000);

  // 产品批次：同一站点、同一套流程
  await page.goto('/admin/product.php?lang=zh-CN');
  const firstId = await page.locator('input[name="ids[]"]').first().getAttribute('value');
  const copy = String((await (await page.request.post('/admin/product.php', { multipart: { action: 'duplicate', id: firstId, _token: await csrf(page) } })).json()).data.id);
  await page.goto('/admin/product.php?lang=zh-CN&per_page=100');
  await page.locator(`input[name="ids[]"][value="${copy}"]`).check();
  await page.locator('#bulkAction').selectOption('batch_translate');
  await page.getByRole('button', { name: /^(应用|Apply)$/ }).click();
  await page.locator('#tbtDialog input[name="langs[]"][value="en"]').check();
  await page.locator('#tbtDialog button[type="submit"]').click();
  await page.waitForURL(/translation_tasks\.php\?id=\d+/);
  const productBatch = Number(new URL(page.url()).searchParams.get('id'));
  await expect(page.locator('#tbtBatch')).toHaveAttribute('data-type', 'product');
  await waitDone(productBatch);
  expect(state(productBatch).batch.content_type).toBe('product');
  expect(statuses(productBatch)).toEqual(['en:applied']);

  // 任务列表：三种批次各带自己的种类
  await page.goto(tasksUrl);
  for (const type of ['product', 'article', 'page']) await expect(page.locator(`[data-tbt-type="${type}"]`).first()).toBeVisible();
  await info.attach('task-list-all-kinds', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });

  // 两个受限账号（密码随机，只存在于这次运行）
  const password = `E2e!${crypto.randomBytes(12).toString('hex')}`;
  const { users } = fixture(['accounts'], { E2E_ACCOUNT_PASSWORD: password });
  const signIn = async (username) => {
    const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
    const tab = await context.newPage();
    await tab.goto('/admin/login.php');
    await tab.locator('input[name="username"]').fill(username);
    await tab.locator('input[name="password"]').fill(password);
    await Promise.all([tab.waitForURL((url) => !url.pathname.endsWith('/admin/login.php')), tab.locator('button[type="submit"]').click()]);
    return { context, tab };
  };
  const post = async (tab, form) => {
    const response = await tab.request.post(tasksUrl, { form: { ...form, _token: await csrf(tab) } });
    const text = await response.text();
    let json = null;
    try { json = JSON.parse(text); } catch (e) { /* 拒绝页不是 JSON */ }
    return { text, json };
  };
  const denied = (reply) => { expect(reply.json?.code ?? -1, reply.text.slice(0, 200)).not.toBe(0); expect(reply.text).toContain('没有操作权限'); };

  // 只管文章的账号：文章列表有批量翻译；能建文章批次；产品、单页批次建不了、看不了
  const article = await signIn(users.article);
  try {
    await article.tab.goto('/admin/article.php?lang=zh-CN&per_page=100');
    await expect(article.tab.locator('#bulkAction option[value="batch_translate"]')).toHaveCount(1);
    const own = await post(article.tab, { action: 'create', type: 'article', 'ids[]': String(seed.articles[0]), 'langs[]': 'en' });
    expect(own.json?.code, own.text.slice(0, 200)).toBe(0);
    denied(await post(article.tab, { action: 'create', type: 'page', 'ids[]': String(seed.contact), 'langs[]': 'en' }));
    denied(await post(article.tab, { action: 'create', 'ids[]': copy, 'langs[]': 'en' }));
    denied(await post(article.tab, { action: 'status', batch_id: String(pageBatch) }));
    denied(await post(article.tab, { action: 'retry', batch_id: String(productBatch) }));
    denied(await post(article.tab, { action: 'status', batch_id: '999999' }));
    await article.tab.goto(tasksUrl);
    await expect(article.tab.locator('[data-tbt-type="article"]').first()).toBeVisible();
    await expect(article.tab.locator('[data-tbt-type="page"], [data-tbt-type="product"]')).toHaveCount(0);
    expect(await (await article.tab.request.get(`${tasksUrl}?id=${pageBatch}`)).text()).toContain('没有操作权限');
    // 翻译工作中心：没有「单页」「产品」页签（要单页也只落到自己的文章页签），文章页签可以建批
    await article.tab.goto('/admin/translation_status.php?kind=pages');
    await expect(article.tab.locator('a[data-kind="contents"]')).toHaveCount(1);
    await expect(article.tab.locator('a[data-kind="pages"], a[data-kind="products"]')).toHaveCount(0);
    await expect(article.tab.locator('#tssMissing')).toHaveCount(1);
  } finally {
    await article.context.close();
  }

  // 只有单页编辑权限、不是超级管理员：与单条翻译单页的规则一样，批量也不行
  const pageOnly = await signIn(users.page);
  try {
    denied(await post(pageOnly.tab, { action: 'create', type: 'page', 'ids[]': String(seed.contact), 'langs[]': 'ja' }));
    denied(await post(pageOnly.tab, { action: 'create', type: 'article', 'ids[]': String(seed.articles[0]), 'langs[]': 'en' }));
    denied(await post(pageOnly.tab, { action: 'cancel', batch_id: String(pageBatch) }));
    // 能看单页的翻译情况，但没有建批的按钮
    await pageOnly.tab.goto('/admin/translation_status.php?kind=pages');
    await expect(pageOnly.tab.locator('a[data-kind="pages"]')).toHaveCount(1);
    await expect(pageOnly.tab.locator('#tssTable')).toBeVisible();
    await expect(pageOnly.tab.locator('#tssMissing, #tssUpdate')).toHaveCount(0);
  } finally {
    await pageOnly.context.close();
  }
  expect(state(pageBatch).batch.status, '被拒绝的取消请求没有生效').not.toBe('cancelled');
});
