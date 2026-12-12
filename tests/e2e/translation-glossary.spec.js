const { test, expect } = require('./site-diagnostics');
const { request: playwrightRequest } = require('@playwright/test');
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const net = require('net');
const os = require('os');
const path = require('path');

// 站点术语表（2.4.0 路线图 4.5 第 4 项）。在一次性站点上从后台走一遍：
// 术语表页给英文、日文填术语（首选译法 + 其他可接受译法，外加一个原文里没有的术语）；带型号的错误条目被拒；
// 西语的站点条目让同原文的内置术语显示为「已由站点条目代替」；
// 文章编辑页单条译英文：标题用了其他译法照收，正文一处没用术语只把那一段重译，型号、尺寸、链接原样；
// 翻译任务批量译日文：同一套术语（日文译法夹在假名汉字中间也算）；
// 英文版审过之后再重译：只生成待审，现有文字不动。
// 模型请求打到本地模拟上游（tests/fixtures/ai-mock-router.php 的 /translate/ 路由，词典放在 AI_MOCK_LOG.dict）。
//
// 这个文件会给站点加栏目、文章和设置；CI 里每个规格文件有自己的一次性站点（@ci）。本地单独跑：
//   node tests/e2e/run-local.js tests/e2e/translation-glossary.spec.js --project=desktop-1440
const root = path.resolve(__dirname, '../..');
const php = process.env.PHP_BINARY || 'php';
const fixturePath = path.join(__dirname, 'translation-content-fixture.php');
const tasksUrl = '/admin/translation_tasks.php';
const glossaryUrl = '/admin/translation_glossary.php';
let mock = null;
let mockBase = '';
let mockLog = '';

test.describe.configure({ mode: 'serial' });

const fixture = (args) => JSON.parse(execFileSync(php, [fixturePath, ...args.map(String)], { cwd: root, encoding: 'utf8' }));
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
  await page.locator('#aiProfileName').fill('Mock glossary');
  await page.locator('input[name="ai_provider"][value="custom_openai"]').check({ force: true });
  await page.locator('#aiApiKey').fill('key-glossary-1');
  await page.locator('#aiModelInput').fill('model-t');
  await page.locator('#aiTranslationModel').fill('');
  await page.locator('#aiBaseUrl').fill(`${mockBase}/translate/v1`);
  await page.getByTestId('ai-profile-save').click();
  await page.waitForURL(/\?profile=\d+/);
}
async function cronRun(baseURL) {
  const api = await playwrightRequest.newContext({ baseURL });
  try {
    const response = await api.get('/cron.php', { params: { token: fixture(['cron-token']).token, task: 'translation_batches' } });
    expect(response.status()).toBe(200);
  } finally {
    await api.dispose();
  }
}
const writeDict = (dict) => fs.writeFileSync(`${mockLog}.dict`, JSON.stringify(dict));
/** 翻译请求：系统提示与 Input（重译轮、校对轮各自一条） */
const requests = () => fs.readFileSync(mockLog, 'utf8').split('\n').filter(Boolean).map((line) => JSON.parse(line))
  .filter((entry) => entry.path.includes('/translate/v1/chat/completions'))
  .map((entry) => {
    const messages = entry.body.messages || [];
    const prompt = String((messages[messages.length - 1] || {}).content || '');
    const system = String((messages.find((m) => m.role === 'system') || {}).content || '');
    const input = prompt.includes('Input: ') ? JSON.parse(prompt.split('Input: ')[1]) : null;
    return { prompt, system, input, lang: (prompt.match(/\(language code: ([A-Za-z-]+)\)/) || [])[1] || (system.match(/\(([a-z]{2}(?:-[A-Z]{2})?)\)/) || [])[1] || '' };
  });
/** 在术语表页填一种语言的条目并保存；返回保存请求的回复 */
async function fillGlossary(page, lang, rows) {
  await page.goto(`${glossaryUrl}?lang=${lang}`);
  const form = page.getByTestId('translation-glossary-form');
  for (let i = 0; i < rows.length; i++) {
    if (i >= await form.locator('[data-glossary-row]').count()) await page.locator('#glossaryAdd').click();
    const row = form.locator('[data-glossary-row]').nth(i);
    await row.locator('[data-field="term"]').fill(rows[i][0]);
    await row.locator('[data-field="preferred"]').fill(rows[i][1]);
    await row.locator('[data-field="alternatives"]').fill(rows[i][2] || '');
  }
  const saving = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('translation_glossary.php'));
  await form.locator('button[type="submit"]').click();
  const result = await (await saving).json();
  // 保存成功后页面 0.5 秒后自己重新载入：等它载完，免得与下一步的 goto 撞上（ERR_ABORTED / 导航被打断）
  if (result.code === 0) await page.waitForEvent('load', { timeout: 10000 });
  return result;
}

const dict = {
  en: {
    回转支承选型指南: 'Slewing ring selection guide', 回转支承选型要点: 'Key points for choosing a slewing bearing',
    '型号 YKS-011.25.500 ': 'Model YKS-011.25.500 ', '，外径 500 mm。': ', outer diameter 500 mm.',
    // 第一次没用术语（模型自作主张），重译时才用对
    回转支承: 'turntable bearing', '@repair': { 回转支承: 'slewing bearing' },
  },
  ja: {
    回转支承选型指南: '旋回輪軸受の選び方ガイド', 回转支承选型要点: '旋回ベアリング選定のポイント',
    '型号 YKS-011.25.500 ': '型番 YKS-011.25.500 ', '，外径 500 mm。': '、外径 500 mm。', 回转支承: '旋回ベアリング',
  },
};

test.beforeAll(async () => {
  const port = await freePort();
  mockLog = path.join(os.tmpdir(), `ai-mock-tg-${process.pid}-${Date.now()}.jsonl`);
  fs.writeFileSync(mockLog, '');
  mock = spawn(php, ['-S', `127.0.0.1:${port}`, path.join(root, 'tests/fixtures/ai-mock-router.php')], { env: { ...process.env, AI_MOCK_LOG: mockLog }, stdio: 'ignore' });
  mockBase = `http://127.0.0.1:${port}`;
  await waitPort(port);
});
test.afterAll(async ({ browser }) => {
  if (mock) mock.kill();
  for (const file of [mockLog, `${mockLog}.dict`, `${mockLog}.control`]) if (file && fs.existsSync(file)) fs.unlinkSync(file);
  const context = await browser.newContext({ baseURL: process.env.BLOX_E2E_BASE_URL, storageState: process.env.BLOX_E2E_STORAGE_STATE });
  try { await saveLanguages(await context.newPage(), ['zh-CN']); } finally { await context.close(); }
});

test('glossary: site terms for en/ja apply to single and batch translation, defaults yield, reviewed text is kept @ci', async ({ page, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(240000);
  fixture(['seed']);
  await saveLanguages(page, ['zh-CN', 'en', 'ja', 'es']);
  await useMockAi(page);
  writeDict(dict);
  const article = fixture(['glossary-article']);

  // 术语表页：没有任何站点条目时页面正常、内置术语（西语）全部生效
  await page.goto(`${glossaryUrl}?lang=es`);
  await expect(page.getByTestId('translation-glossary-page')).toBeVisible();
  const esDefaults = page.getByTestId('translation-glossary-defaults');
  await expect(esDefaults.locator('tr[data-default-term="精密零部件"]')).toHaveAttribute('data-active', '1');

  // 英文：一个原文里有的术语（带其他译法），一个原文里没有的术语
  expect((await fillGlossary(page, 'en', [['回转支承', 'slewing bearing', 'slewing ring'], ['交叉滚子', 'crossed roller']])).code).toBe(0);
  // 改了型号的条目被拒，存的值不变
  const rejected = await fillGlossary(page, 'en', [['回转支承', 'slewing bearing', 'slewing ring'], ['M20 螺栓', 'M24 bolt']]);
  expect(rejected.code).not.toBe(0);
  expect(rejected.msg).toContain('M24 bolt');
  // 日文、西语（与内置术语同原文）
  expect((await fillGlossary(page, 'ja', [['回转支承', '旋回ベアリング', '旋回輪軸受']])).code).toBe(0);
  expect((await fillGlossary(page, 'es', [['精密零部件', 'piezas mecanizadas']])).code).toBe(0);
  let state = fixture(['glossary-state', article.src]);
  expect(state.settings).toEqual({
    en: [{ term: '回转支承', preferred: 'slewing bearing', alternatives: ['slewing ring'] }, { term: '交叉滚子', preferred: 'crossed roller', alternatives: [] }],
    ja: [{ term: '回转支承', preferred: '旋回ベアリング', alternatives: ['旋回輪軸受'] }],
    es: [{ term: '精密零部件', preferred: 'piezas mecanizadas', alternatives: [] }],
  });
  await page.goto(`${glossaryUrl}?lang=es`);
  await expect(esDefaults.locator('tr[data-default-term="精密零部件"]'), '同原文的内置术语让位').toHaveAttribute('data-active', '0');
  await expect(esDefaults.locator('tr[data-default-term="华东地区"]'), '其余内置术语照旧').toHaveAttribute('data-active', '1');
  await page.goto(`${glossaryUrl}?lang=en`);
  await expect(page.locator('[data-glossary-row] [data-field="alternatives"]').first()).toHaveValue('slewing ring');
  await info.attach('translation-glossary-page', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });

  // 单条：文章编辑页生成英文版
  await page.goto(`/admin/article_edit.php?id=${article.src}`);
  const creating = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('article_edit.php'), { timeout: 60000 });
  await page.locator(`button[onclick^="createTranslation('en'"]`).click();
  const createdEn = await (await creating).json();
  expect(createdEn.code, JSON.stringify(createdEn)).toBe(0);
  await page.waitForURL((url) => url.pathname.endsWith('/admin/article_edit.php') && url.searchParams.get('id') !== String(article.src), { timeout: 30000 });
  state = fixture(['glossary-state', article.src]);
  const en = state.rows.en;
  expect(en.title, '其他可接受译法照收').toBe('Slewing ring selection guide');
  expect(en.summary).toBe('Key points for choosing a slewing bearing');
  expect(en.content, '型号、尺寸、链接原样，没用术语的一段已重译').toBe('<p>Model YKS-011.25.500 <a href="/products/yks.html">slewing bearing</a>, outer diameter 500 mm.</p>');
  const enRequests = requests().filter((r) => r.lang === 'en');
  expect(enRequests[0].system).toContain('"回转支承":["slewing bearing","slewing ring"]');
  expect(enRequests.some((r) => r.system.includes('交叉滚子')), '原文里没有的术语不进提示词').toBe(false);
  const repairs = enRequests.filter((r) => r.prompt.startsWith('Translate every supplied value completely'));
  expect(repairs.map((r) => Object.values(r.input)), '只重译没用术语的那一段').toEqual([['回转支承']]);

  // 批量：翻译任务译日文
  await page.goto(tasksUrl);
  const body = new URLSearchParams({ action: 'create', type: 'article', mode: 'missing', _token: await csrf(page) });
  body.append('ids[]', String(article.src));
  body.append('langs[]', 'ja');
  const created = await (await page.request.post(tasksUrl, { headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, data: body.toString() })).json();
  expect(created.code, JSON.stringify(created)).toBe(0);
  const batch = Number(created.data.id);
  await cronRun(baseURL);
  await expect.poll(() => fixture(['state', batch]).batch.status, { timeout: 90000, intervals: [500] }).toBe('done');
  expect(fixture(['state', batch]).items.map((item) => item.status)).toEqual(['applied']);
  state = fixture(['glossary-state', article.src]);
  expect(state.rows.ja.title, '日文其他译法夹在假名中间也算用到了').toBe('旋回輪軸受の選び方ガイド');
  expect(state.rows.ja.content).toBe('<p>型番 YKS-011.25.500 <a href="/products/yks.html">旋回ベアリング</a>、外径 500 mm。</p>');
  const jaRequests = requests().filter((r) => r.lang === 'ja');
  expect(jaRequests.length).toBeGreaterThan(0);
  expect(jaRequests[0].system).toContain('"回转支承":["旋回ベアリング","旋回輪軸受"]');
  expect(jaRequests.some((r) => r.prompt.startsWith('Translate every supplied value completely')), '日文不需要重译').toBe(false);

  // 英文版标为已审后再重译（模型给了另一种标题）：只生成待审，现有文字不动
  await page.goto(`/admin/article_edit.php?id=${en.id}`);
  const marking = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('article_edit.php'));
  await page.locator('#lseMarkReviewed').click();
  expect((await (await marking).json()).code).toBe(0);
  await expect(page.locator('#lseMarkReviewed')).toHaveCount(0);
  writeDict({ ...dict, en: { ...dict.en, 回转支承选型指南: 'Slewing bearing selection guide (new)' } });
  await page.locator(`button[onclick^="createTranslation('en'"]`).click();
  await expect(page.locator('#lseProposal')).toBeVisible({ timeout: 30000 });
  await expect(page.locator('#lseProposal fieldset[data-field="title"] textarea[data-role="proposed"]')).toHaveValue('Slewing bearing selection guide (new)');
  state = fixture(['glossary-state', article.src]);
  expect(state.rows.en.title, '已审译文不被覆盖').toBe('Slewing ring selection guide');
  expect(state.rows.en.content).toBe(en.content);
  expect([state.rows.en.state, state.rows.en.proposal]).toEqual(['reviewed', true]);
});

// 执行计划第 07 项：产品分类重译与站点术语。
// 日文分类还没有：直接建成草稿，名称与说明都用日文术语；
// 英文分类是机器译的、有人把名称改成了销售用语（未启用，只因人改过而受保护）：重译只存待审，名称与说明并列，
// 只勾说明采用 → 人改的名称不动、说明换成用了术语的新译文、标为已审；
// 一个字段都不勾就采用：提示并拒绝；
// 日文分类上线后再按同一词典重译：待审结果与现有译文一样，审阅区明说没有差别、不给采用按钮，放弃后什么都没变；
// 模型请求失败：提示失败，分类行与审阅状态都不动。
const categoryDict = {
  en: { ...dict.en, 回转支承的分类说明: 'Product category for slewing rings' },
  ja: { ...dict.ja, 回转支承的分类说明: '旋回輪軸受の製品カテゴリ' },
};

test('glossary: category name and description are reviewed field by field with site terms; no-change and failed runs leave rows alone @ci', async ({ page }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(180000);
  await saveLanguages(page, ['zh-CN', 'en', 'ja']);
  await useMockAi(page);
  writeDict(categoryDict);
  expect((await fillGlossary(page, 'en', [['回转支承', 'slewing bearing', 'slewing ring']])).code).toBe(0);
  expect((await fillGlossary(page, 'ja', [['回转支承', '旋回ベアリング', '旋回輪軸受']])).code).toBe(0);
  const category = fixture(['glossary-category']);
  const rows = () => fixture(['glossary-category-state', category.src]);
  expect(rows().en, '人改过名称的机器译文受保护').toMatchObject({ name: 'Slewing rings for wind turbines', description: 'Old machine description', status: 0,
    state: 'machine', edited: true, protected: true, proposal: false });

  // 直接建成时页面马上跳走，回复正文就取不到了：经 route 转发，在交给页面之前记下回复
  const translate = async (lang) => {
    await page.goto('/admin/product_category.php?lang=zh-CN');
    let reply = null;
    const relay = async (route) => {
      if (route.request().method() !== 'POST') return route.fallback();
      const response = await route.fetch({ timeout: 90000 });
      reply = await response.json();
      await route.fulfill({ response });
    };
    await page.route('**/admin/product_category.php*', relay);
    try {
      await page.locator(`select[data-source="${category.src}"]`).selectOption(lang);
      await expect.poll(() => reply, { timeout: 90000 }).not.toBeNull();
    } finally {
      await page.unroute('**/admin/product_category.php*', relay);
    }
    return reply;
  };
  const panel = page.getByTestId('product-category-review-panel');
  const field = (name) => panel.locator(`fieldset[data-field="${name}"]`);
  const toast = (text) => page.locator('div.fixed.top-4.right-4').filter({ hasText: text });
  // 采用或放弃后页面重新载入那种语言的列表（不带 review）：等它载完再做下一步
  const waitList = (lang) => page.waitForURL((url) => url.pathname.endsWith('/admin/product_category.php') && url.searchParams.get('lang') === lang && !url.searchParams.has('review'), { timeout: 30000 });
  const waitReview = (lang, id) => page.waitForURL((url) => url.pathname.endsWith('/admin/product_category.php') && url.searchParams.get('lang') === lang
    && url.searchParams.get('review') === String(id), { timeout: 30000 });

  // 日文：新建草稿，两个字段都用站点术语（说明用的是其他可接受译法）
  let seen = requests().length;
  const createdJa = await translate('ja');
  expect(createdJa.code, JSON.stringify(createdJa)).toBe(0);
  expect(createdJa.data.proposal).toBeFalsy();
  // 建成后页面立刻跳到日文列表：等它载完，否则下一次 translate 的 goto 会被这次跳转打断
  await waitList('ja');
  const ja = rows().ja;
  expect(ja).toMatchObject({ name: '旋回ベアリング', description: '旋回輪軸受の製品カテゴリ', status: 0, state: 'machine', edited: false, protected: false, proposal: false });
  const jaRequests = requests().slice(seen).filter((r) => r.lang === 'ja');
  expect(jaRequests[0].system).toContain('"回转支承":["旋回ベアリング","旋回輪軸受"]');
  expect(jaRequests.some((r) => r.prompt.startsWith('Translate every supplied value completely')), '日文用对了术语，不重译').toBe(false);

  // 英文：人改过名称 → 只存待审，现有两字段都不动
  seen = requests().length;
  const proposedEn = await translate('en');
  expect(proposedEn.code, JSON.stringify(proposedEn)).toBe(0);
  expect(proposedEn.data.proposal).toBe(true);
  await waitReview('en', category.en);
  expect(rows().en).toMatchObject({ name: 'Slewing rings for wind turbines', description: 'Old machine description', status: 0, proposal: true });
  const enRequests = requests().slice(seen).filter((r) => r.lang === 'en');
  expect(enRequests[0].system).toContain('"回转支承":["slewing bearing","slewing ring"]');
  const repairs = enRequests.filter((r) => r.prompt.startsWith('Translate every supplied value completely'));
  expect(repairs.map((r) => Object.values(r.input)), '名称没用术语，只把名称重译').toEqual([['回转支承']]);
  await expect(panel).toBeVisible();
  await expect(field('title').locator('textarea[data-role="current"]')).toHaveValue('Slewing rings for wind turbines');
  await expect(field('title').locator('textarea[data-role="proposed"]')).toHaveValue('slewing bearing');
  await expect(field('summary').locator('textarea[data-role="current"]')).toHaveValue('Old machine description');
  await expect(field('summary').locator('textarea[data-role="proposed"]')).toHaveValue('Product category for slewing rings');
  await info.attach('category-glossary-review', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
  // 一个都不勾就采用：提示至少勾一个，什么都不写
  for (const box of await panel.locator('input[type=checkbox]').all()) await box.uncheck();
  await page.locator('#pcatReviewAccept').click();
  await expect(toast('请至少勾选一个字段')).toBeVisible();
  expect(rows().en).toMatchObject({ name: 'Slewing rings for wind turbines', description: 'Old machine description', proposal: true });
  await field('summary').locator('input[type=checkbox]').check();
  const accepting = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('product_category.php'));
  await page.locator('#pcatReviewAccept').click();
  expect((await (await accepting).json()).code).toBe(0);
  await waitList('en');
  const reviewedEn = rows().en;
  expect(reviewedEn, '没勾的名称保留人改的文字，说明换成新译文').toMatchObject({ name: 'Slewing rings for wind turbines', description: 'Product category for slewing rings',
    status: 0, state: 'reviewed', protected: true, proposal: false });

  // 日文上线后按同一词典重译：没有差别，明说，只能放弃；放弃后行不变
  fixture(['category-enable', ja.id]);
  const sameJa = await translate('ja');
  expect(sameJa.code, JSON.stringify(sameJa)).toBe(0);
  expect(sameJa.data.proposal, '已上线的日文分类受保护').toBe(true);
  await waitReview('ja', ja.id);
  await expect(panel).toBeVisible();
  await expect(panel).toContainText('新译文与现有译文没有差别。');
  await expect(panel.locator('input[type=checkbox]')).toHaveCount(0);
  await expect(page.locator('#pcatReviewAccept'), '没有可采用的字段，不给采用按钮').toBeHidden();
  await expect(page.locator('#pcatReviewDiscard')).toBeVisible();
  expect(rows().ja).toMatchObject({ name: '旋回ベアリング', description: '旋回輪軸受の製品カテゴリ', status: 1, state: 'machine', proposal: true });
  const discarding = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('product_category.php'));
  await page.locator('#pcatReviewDiscard').click();
  expect((await (await discarding).json()).code).toBe(0);
  await waitList('ja');
  expect(rows().ja).toMatchObject({ name: '旋回ベアリング', description: '旋回輪軸受の製品カテゴリ', status: 1, state: 'machine', proposal: false });

  // 模型请求失败：提示失败，下拉框复位可再选，分类行与审阅状态都不动
  fs.writeFileSync(`${mockLog}.control`, JSON.stringify({ '*': '500' }));
  try {
    const failed = await translate('en');
    expect(failed.code).not.toBe(0);
    expect(failed.msg).toContain('翻译失败');
    await expect(toast('翻译失败')).toBeVisible();
    const select = page.locator(`select[data-source="${category.src}"]`);
    await expect(select).toBeEnabled();
    await expect(select).toHaveValue('');
    expect(rows().en).toEqual(reviewedEn);
  } finally {
    fs.unlinkSync(`${mockLog}.control`);
  }
});
