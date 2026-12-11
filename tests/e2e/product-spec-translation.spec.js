const { test, expect } = require('./site-diagnostics');
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const net = require('net');
const os = require('os');
const path = require('path');

// 产品结构化参数按定义翻译（2.4.0 路线图 4.5 第 3 项）。在一次性站点上从后台界面走一遍：
// 参数管理页把「扭矩」改成「翻译名称和值」；中文产品编辑页单条生成日文、英文版；
// 型号 / 公差（保持原样）原样复制且不送模型；外径 / 额定载荷（只翻名称）补缺失的名称、不动人工写好的英文名称；
// 模拟服务商把英文扭矩里的 kN·m 改成 kNm、把旧版参数行里的 × 改成 x：这两处不直接写入，留待审阅并标出数字符号单位的变化；
// 只采用扭矩后英文版成为已审；之后再重译已审英文版，只生成待审、不改现有参数值。
// 模型请求打到本地模拟上游（tests/fixtures/ai-mock-router.php 的 /translate/ 路由，词典放在 AI_MOCK_LOG.dict）。
//
// 这个文件会给站点加参数定义与产品；CI 里每个规格文件有自己的一次性站点（@ci）。本地单独跑：
//   node tests/e2e/run-local.js tests/e2e/product-spec-translation.spec.js --project=desktop-1440
const root = path.resolve(__dirname, '../..');
const php = process.env.PHP_BINARY || 'php';
const fixturePath = path.join(__dirname, 'translation-content-fixture.php');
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
  await page.locator('#aiProfileName').fill('Mock spec translate');
  await page.locator('input[name="ai_provider"][value="custom_openai"]').check({ force: true });
  await page.locator('#aiApiKey').fill('key-spec-1');
  await page.locator('#aiModelInput').fill('model-t');
  await page.locator('#aiTranslationModel').fill('');
  await page.locator('#aiBaseUrl').fill(`${mockBase}/translate/v1`);
  await page.getByTestId('ai-profile-save').click();
  await page.waitForURL(/\?profile=\d+/);
}
/** 模拟服务商按这个词典回答；词典里没有的原文回 "Translated <crc32>" */
const writeDict = (dict) => fs.writeFileSync(`${mockLog}.dict`, JSON.stringify(dict));
/** 送给模型的全部原文（每个翻译请求提示里 Input 的各个值） */
const sentTexts = () => fs.readFileSync(mockLog, 'utf8').split('\n').filter(Boolean).map((line) => JSON.parse(line))
  .filter((entry) => entry.path.includes('/translate/v1/chat/completions'))
  .flatMap((entry) => {
    const messages = entry.body.messages || [];
    const prompt = String((messages[messages.length - 1] || {}).content || '');
    const input = prompt.split('Input: ')[1];
    if (input === undefined) return [];
    const parsed = JSON.parse(input);
    return parsed && typeof parsed.translation === 'object' ? [] : Object.values(parsed).map(String);
  });

const dict = {
  en: {
    E2E回转支承: 'E2E Slewing bearing', E2E回转支承摘要: 'E2E slewing bearing summary', 外径: 'Outer diameter', 扭矩: 'Torque',
    // 模拟服务商改动受保护的记号：kN·m → kNm、× → x
    '最大 35 kN·m（静态）': 'Max. 35 kNm (static)', 材质: 'Material', '42CrMo 合金钢': '42CrMo alloy steel',
    安装方式: 'Mounting', '螺栓连接 M20×1.5': 'Bolted M20x1.5', 润滑: 'Lubrication', 锂基润滑脂: 'Lithium grease',
  },
  ja: {
    E2E回转支承: 'E2E旋回ベアリング', E2E回转支承摘要: 'E2E旋回ベアリング概要', 外径: '外径', 额定载荷: '定格荷重', 扭矩: 'トルク',
    '最大 35 kN·m（静态）': '最大 35 kN·m（静的）', 材质: '材質', '42CrMo 合金钢': '42CrMo 合金鋼',
    安装方式: '取付方式', '螺栓连接 M20×1.5': 'ボルト締結 M20×1.5', 润滑: '潤滑', 锂基润滑脂: 'リチウムグリース',
  },
};

test.beforeAll(async () => {
  const port = await freePort();
  mockLog = path.join(os.tmpdir(), `ai-mock-pst-${process.pid}-${Date.now()}.jsonl`);
  fs.writeFileSync(mockLog, '');
  mock = spawn(php, ['-S', `127.0.0.1:${port}`, path.join(root, 'tests/fixtures/ai-mock-router.php')], { env: { ...process.env, AI_MOCK_LOG: mockLog }, stdio: 'ignore' });
  mockBase = `http://127.0.0.1:${port}`;
  await waitPort(port);
});
test.afterAll(async ({ browser }) => {
  if (mock) mock.kill();
  for (const file of [mockLog, `${mockLog}.dict`]) if (file && fs.existsSync(file)) fs.unlinkSync(file);
  const context = await browser.newContext({ baseURL: process.env.BLOX_E2E_BASE_URL, storageState: process.env.BLOX_E2E_STORAGE_STATE });
  try { await saveLanguages(await context.newPage(), ['zh-CN']); } finally { await context.close(); }
});

test('product specs: per-definition rules, protected tokens held for review, reviewed translations kept @ci', async ({ page }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(180000);
  await saveLanguages(page, ['zh-CN', 'en', 'ja']);
  await useMockAi(page);
  writeDict(dict);
  const spec = fixture(['spec-product']);
  const code = (name) => `e2e_${name}_${spec.tag}`;
  const read = () => fixture(['spec-state', spec.src, spec.tag]);
  const before = read();
  expect(before.rules).toEqual({ model_no: 'keep', tolerance: 'keep', outer_dia: 'label', rated_load: 'label', torque: '', material: 'value', note: '', mounting: 'value' });

  // 参数管理页：扭矩改成「翻译名称和值」，列表上出现规则标记
  await page.goto(`/admin/product_specs.php?lang=zh-CN&edit=${spec.defs.torque}`);
  await expect(page.locator('#specTranslateRule')).toHaveValue('');
  await page.locator('#specTranslateRule').selectOption('value');
  // 保存成功后页面立刻跳回本页（回复正文来不及读）：等跳转后的页面载入
  const saving = page.waitForResponse((response) => response.request().method() === 'POST' && response.url().includes('product_specs.php'));
  const reloaded = page.waitForEvent('load');
  await page.getByTestId('product-spec-form').locator('button[type="submit"]').click();
  expect((await saving).status()).toBe(200);
  await reloaded;
  await expect(page.locator('#specTranslateRule')).toHaveValue('value');
  const torqueRow = page.locator('tr').filter({ hasText: code('torque') });
  await expect(torqueRow.getByTestId('product-spec-rule')).toHaveAttribute('data-rule', 'value');
  expect(read().rules.torque).toBe('value');

  // 中文产品编辑页：单条生成日文版（词典忠实保留记号：直接写入）
  await page.goto(`/admin/product_edit.php?id=${spec.src}`);
  await page.locator(`button[onclick^="createTranslation('ja'"]`).click();
  await page.waitForURL((url) => url.pathname.endsWith('/admin/product_edit.php') && url.searchParams.get('id') !== String(spec.src), { timeout: 30000 });
  let now = read();
  expect(now.texts.ja, '日文：保持原样的值逐字复制，按值翻译的写入，不设规则的文本值仍留空').toEqual({
    model_no: 'YKS-011.25.500', tolerance: '±0.05 mm', torque: '最大 35 kN·m（静的）', material: '42CrMo 合金鋼',
  });
  expect(now.shared, '数字、范围这类共用值不动').toEqual(before.shared);
  expect(now.labels.outer_dia.ja).toBe('外径');
  expect(now.labels.rated_load.ja).toBe('定格荷重');
  expect(now.labels.torque.ja).toBe('トルク');
  expect(now.labels.model_no.ja, '保持原样：不翻名称').toBeUndefined();
  expect(now.labels.note.ja, '不设规则：照旧不翻名称').toBeUndefined();
  expect(now.links.ja).toEqual({ state: 'machine', proposal: false });
  expect(now.specs.ja).toEqual([
    { name: '型号', value: '011.25.500' },
    { name: '取付方式', value: 'ボルト締結 M20×1.5' },
    { name: '潤滑', value: 'リチウムグリース' },
  ]);

  // 英文版：扭矩与旧版参数行里的记号被改了，留待审阅；其余照规则写入
  await page.goto(`/admin/product_edit.php?id=${spec.src}`);
  await page.locator(`button[onclick^="createTranslation('en'"]`).click();
  await page.waitForURL((url) => url.pathname.endsWith('/admin/product_edit.php') && url.searchParams.get('id') !== String(spec.src), { timeout: 30000 });
  now = read();
  expect(now.texts.en, '改了记号的扭矩没写入').toEqual({ model_no: 'YKS-011.25.500', tolerance: '±0.05 mm', material: '42CrMo alloy steel' });
  expect(now.shared).toEqual(before.shared);
  expect(now.labels.outer_dia.en).toBe('Outer diameter');
  expect(now.labels.rated_load.en, '人工写好的英文名称不动').toBe('Rated load (reviewed)');
  expect(now.labels.torque.en).toBe('Torque');
  expect(now.specs.en, '旧版参数行：型号不送模型；安装方式改了记号，整行退回原文，模型的版本留在待审里').toEqual([
    { name: '型号', value: '011.25.500' },
    { name: '安装方式', value: '螺栓连接 M20×1.5' },
    { name: 'Lubrication', value: 'Lithium grease' },
  ]);
  expect(now.links.en).toEqual({ state: 'machine', proposal: true });
  const texts = sentTexts();
  for (const kept of ['YKS-011.25.500', '±0.05 mm', '出厂前逐件检测', '011.25.500', '型号', '公差', '检验']) {
    expect(texts.some((text) => text.includes(kept)), `${kept} 不送模型`).toBe(false);
  }
  expect(texts).toContain('最大 35 kN·m（静态）');

  // 审阅区：扭矩与旧版参数各一项，标出变了的数字符号单位
  const panel = page.locator('#lseProposal');
  await expect(panel).toBeVisible();
  const torque = panel.locator(`fieldset[data-field="spec_text:${code('torque')}"]`);
  await expect(torque.locator('textarea[data-role="current"]')).toHaveValue('');
  await expect(torque.locator('textarea[data-role="proposed"]')).toHaveValue('Max. 35 kNm (static)');
  await expect(torque.getByTestId('lse-token-drift')).toBeVisible();
  await expect(torque.locator('mark[data-token="missing"]').filter({ hasText: '·' })).toHaveCount(1);
  const legacy = panel.locator('fieldset[data-field="specs"]');
  await expect(legacy.locator('textarea[data-role="proposed"]')).toHaveValue(/Bolted M20x1\.5/);
  await expect(legacy.locator('mark[data-token="missing"]').filter({ hasText: '×' })).toHaveCount(1);
  await expect(panel.locator(`fieldset[data-field="spec_text:${code('material')}"]`), '已直接写入的不再列出').toHaveCount(0);
  await info.attach('product-spec-review-panel', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });

  // 只采用扭矩
  for (const box of await panel.locator('input[type=checkbox]').all()) {
    if (await box.getAttribute('value') !== `spec_text:${code('torque')}`) await box.uncheck();
  }
  const accepting = page.waitForResponse((response) => response.request().method() === 'POST' && response.url().includes('product_edit.php'));
  await page.locator('#lseAccept').click();
  expect((await (await accepting).json()).code).toBe(0);
  await expect(panel).toBeHidden();
  now = read();
  expect(now.texts.en.torque).toBe('Max. 35 kNm (static)');
  expect(now.specs.en[1], '旧版参数没采用：仍是原文').toEqual({ name: '安装方式', value: '螺栓连接 M20×1.5' });
  expect(now.links.en).toEqual({ state: 'reviewed', proposal: false });

  // 已审英文版再重译：材质换了说法，只生成待审，现有参数值不动
  writeDict({ ...dict, en: { ...dict.en, '42CrMo 合金钢': '42CrMo alloy steel (QT)' } });
  const reviewedTexts = now.texts.en;
  await page.locator(`button[onclick^="createTranslation('en'"]`).click();
  await expect(panel).toBeVisible({ timeout: 30000 });
  now = read();
  expect(now.texts.en, '已审译文的参数值不动').toEqual(reviewedTexts);
  expect(now.links.en).toEqual({ state: 'reviewed', proposal: true });
  const material = panel.locator(`fieldset[data-field="spec_text:${code('material')}"]`);
  await expect(material.locator('textarea[data-role="current"]')).toHaveValue('42CrMo alloy steel');
  await expect(material.locator('textarea[data-role="proposed"]')).toHaveValue('42CrMo alloy steel (QT)');
  await expect(material.getByTestId('lse-token-drift'), '数字符号单位没变：不标').toHaveCount(0);
  await expect(panel.locator(`fieldset[data-field="spec_text:${code('torque')}"]`), '与现有值相同的不列出').toHaveCount(0);
  const discarding = page.waitForResponse((response) => response.request().method() === 'POST' && response.url().includes('product_edit.php'));
  await page.locator('#lseDiscard').click();
  expect((await (await discarding).json()).code).toBe(0);
  await expect(panel).toBeHidden();
  now = read();
  expect(now.texts.en).toEqual(reviewedTexts);
  expect(now.links.en).toEqual({ state: 'reviewed', proposal: false });
  expect(now.shared).toEqual(before.shared);
});

// §9.6 复核：译文产品上打开着的私有草稿（ProductEditDraft）不会把之后写入的参数值写回旧值。
// 草稿的基准指纹含参数值（specv）：草稿之后采用了新的译文参数值、中文编辑又改了共用值，
// 旧标签页保存被拒（409）；重新打开后草稿还在、可以再存草稿，但不能发布（按钮禁用，强行提交 409）；
// 新的本语言参数值与共用值都没被覆盖，草稿保留。
test('product specs: a stale target draft cannot publish over newer translated or shared values @ci', async ({ page, context }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(180000);
  await saveLanguages(page, ['zh-CN', 'en', 'ja']);
  await useMockAi(page);
  writeDict(dict);
  const spec = fixture(['spec-product', 'value']);
  const code = (name) => `e2e_${name}_${spec.tag}`;
  const read = () => fixture(['spec-state', spec.src, spec.tag]);
  const draftOf = (id) => fixture(['product-draft', id]);
  const outerDia = (state) => state.shared.find((row) => row[0] === 'outer_dia')[3];

  // 英文版：扭矩改了单位，留在待审，没写入
  await page.goto(`/admin/product_edit.php?id=${spec.src}`);
  await page.locator(`button[onclick^="createTranslation('en'"]`).click();
  await page.waitForURL((url) => url.pathname.endsWith('/admin/product_edit.php') && url.searchParams.get('id') !== String(spec.src), { timeout: 30000 });
  const en = read().targets.en;
  expect(read().texts.en.torque).toBeUndefined();
  expect(Number(outerDia(read()))).toBe(500);

  // 旧标签页：打开英文编辑页，改标题存草稿（草稿里的参数值：没有英文扭矩、外径 500）
  const stale = await context.newPage();
  await stale.goto(`/admin/product_edit.php?id=${en}`);
  await stale.locator('[name="title"]').fill('E2E Slewing bearing (draft)');
  const drafted = stale.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('product_edit.php'));
  const staleReloaded = stale.waitForNavigation({ waitUntil: 'domcontentloaded' });
  await stale.locator('button[name="product_save"][value="draft"]').click();
  expect((await (await drafted).json()).code).toBe(0);
  await staleReloaded;
  await expect(stale.locator('[name="product_editing_draft"]')).toHaveValue('1');
  const saved = draftOf(en);
  expect(saved.draft).toBe(true);
  expect(saved.title).toBe('E2E Slewing bearing (draft)');
  expect(saved.specv.torque, '草稿里没有英文扭矩').toBeUndefined();
  expect(Number(saved.specv.outer_dia)).toBe(500);
  // 另一个只看现行版本的旧标签页（?live=1）
  const liveTab = await context.newPage();
  await liveTab.goto(`/admin/product_edit.php?id=${en}&live=1`);

  // 草稿之后：审阅区采用新的英文扭矩；中文编辑把共用的外径改成 520
  await page.goto(`/admin/product_edit.php?id=${en}`);
  const panel = page.locator('#lseProposal');
  for (const box of await panel.locator('input[type=checkbox]').all()) {
    if (await box.getAttribute('value') !== `spec_text:${code('torque')}`) await box.uncheck();
  }
  const accepting = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('product_edit.php'));
  await page.locator('#lseAccept').click();
  expect((await (await accepting).json()).code).toBe(0);
  await expect(panel.locator(`fieldset[data-field="spec_text:${code('torque')}"]`)).toHaveCount(0);   // 采用后本页重新载入
  expect(fixture(['spec-shared', spec.src, spec.tag, '520']).changed).toBe(true);
  const newer = read();
  expect(newer.texts.en.torque).toBe('Max. 35 kNm (static)');
  expect(Number(outerDia(newer))).toBe(520);

  // 旧标签页再存草稿、只看现行版本的旧标签页发布：都 409
  const savingStale = stale.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('product_edit.php'));
  await stale.locator('button[name="product_save"][value="draft"]').click();
  expect((await savingStale).status()).toBe(409);
  const publishingLive = liveTab.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('product_edit.php'));
  await liveTab.locator('button[name="product_save"][value="apply"]').click();
  expect((await publishingLive).status()).toBe(409);
  await stale.close();
  await liveTab.close();

  // 重新打开：草稿还在、提示现行版本已更新，发布按钮禁用；再存一次草稿可以，但发布仍被拒
  await page.goto(`/admin/product_edit.php?id=${en}`);
  await expect(page.locator('[name="product_editing_draft"]')).toHaveValue('1');
  await expect(page.locator('[name="title"]')).toHaveValue('E2E Slewing bearing (draft)');
  await expect(page.locator('button[name="product_save"][value="apply"]')).toBeDisabled();
  const resaving = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('product_edit.php'));
  const reopened = page.waitForNavigation({ waitUntil: 'domcontentloaded' });
  await page.locator('button[name="product_save"][value="draft"]').click();
  expect((await (await resaving).json()).code).toBe(0);
  await reopened;
  await expect(page.locator('button[name="product_save"][value="apply"]')).toBeDisabled();
  const form = await page.locator('#editForm').evaluate((el) => Object.fromEntries(new FormData(el)));
  const forced = await page.request.post(`/admin/product_edit.php?id=${en}`, { form: { ...form, _token: await csrf(page), product_save: 'apply' } });
  expect(forced.status()).toBe(409);
  expect((await forced.json()).msg).toBe('当前产品已更新。请先查看当前版本，再决定如何合并草稿。');

  const after = read();
  expect(after.texts.en, '新的英文参数值没被草稿覆盖').toEqual(newer.texts.en);
  expect(after.shared, '共用值没被草稿覆盖').toEqual(newer.shared);
  expect(after.titles.en, '现行标题也没变').toBe(newer.titles.en);
  const kept = draftOf(en);
  expect(kept.draft, '冲突时草稿保留').toBe(true);
  expect(kept.title).toBe('E2E Slewing bearing (draft)');
  expect(kept.specv.torque).toBeUndefined();
});
