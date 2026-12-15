// 2.4.0：新建单页在第一次明确发布之前不对外（includes/PagePublication.php）。
//   1. 编辑在「单页管理 → 新建」建页，进入构建器；匿名访客打不开它，导航和站点地图里都没有；
//   2. 编辑保存草稿后仍不对外，但用草稿预览能看到草稿；
//   3. 第一次发布后，访客能打开页面、导航和站点地图里出现它；
//   4. 之后再改草稿只保存不发布：访客仍看到上一次发布的版本，编辑预览看到新草稿。
//
// 本地单独跑：node tests/e2e/run-local.js tests/e2e/page-first-publication.spec.js --project=desktop-1440
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { addTemporaryHeading, expectClean, headingTextField, performPagePreviewUpdate } = require('./helpers');
const { requestForm } = require('./request-form');

const fixture = (...args) => execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'page-first-publication-fixture.php'), ...args],
  { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8' });

test.beforeEach(() => fixture('prepare'));
test.afterEach(() => fixture('restore'));

test('a new page stays private until its first publication; later drafts keep the published version live @ci', async ({ page, browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one desktop editor flow is enough');
  test.setTimeout(150000);
  const stamp = Date.now().toString(36);
  const name = `First publish probe ${stamp}`;
  const published = `Published body ${stamp}`;
  const later = `Later draft ${stamp}`;
  const visitor = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const anonymous = async (url) => {
      const response = await visitor.request.get(url, { maxRedirects: 0 });
      return { status: response.status(), body: await response.text() };
    };

    // 1. 在单页管理里新建：创建后直接进入构建器
    await page.goto('/admin/page.php');
    await page.locator('button[onclick="showCreateModal()"]').click();
    await page.locator('#createName').fill(name);
    await page.locator('#createModal button[onclick="createPage()"]').click();
    await page.waitForURL(/\/admin\/blox_editor\.php\?id=\d+/);
    const id = Number(new URL(page.url()).searchParams.get('id'));
    await expect(page.getByTestId('blox-canvas')).toBeVisible();
    await expect(page.getByTestId('blox-publish-page')).toBeAttached();

    let row = JSON.parse(fixture('info', String(id)));
    expect(row).toMatchObject({ name, status: 0, is_nav: 1, awaiting: true });
    const url = row.url;
    expect(url).toMatch(/^\//);
    const hrefPattern = new RegExp(`href="${url.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}"`);

    expect((await anonymous(url)).status, 'the new page has no public route yet').toBe(404);
    expect((await anonymous('/')).body, 'the new page is not in the public navigation').not.toMatch(hrefPattern);
    expect((await anonymous('/sitemap.xml')).body).not.toContain(url);

    // 2. 写内容并保存草稿：仍不对外；编辑的草稿预览看得到
    await addTemporaryHeading(page);
    await performPagePreviewUpdate(page, () => headingTextField(page).fill(published));
    const draftSaved = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/blox_page_api.php'
      && requestForm(r.request()).get('action') === 'save_draft');
    await page.getByTestId('blox-save').click();
    expect((await (await draftSaved).json()).code).toBe(0);
    await expectClean(page);
    expect((await anonymous(url)).status, 'saving a draft does not publish the page').toBe(404);
    expect((await anonymous('/')).body).not.toMatch(hrefPattern);
    expect(JSON.parse(fixture('info', String(id)))).toMatchObject({ status: 0, awaiting: true });

    const editorPreview = await page.request.get(`/admin/draft_preview.php?type=channels&id=${id}`);
    expect(editorPreview.status(), 'an authorized editor can preview the unpublished page').toBe(200);
    expect(await editorPreview.text()).toContain(published);
    expect((await anonymous(`/admin/draft_preview.php?type=channels&id=${id}`)).body).not.toContain(published);

    // 3. 第一次发布：页面对外，进导航与站点地图
    const publishing = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/blox_page_api.php'
      && requestForm(r.request()).get('action') === 'publish');
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByTestId('blox-publish-page').click();
    expect((await (await publishing).json()).code).toBe(0);
    await expectClean(page);
    row = JSON.parse(fixture('info', String(id)));
    expect(row).toMatchObject({ status: 1, awaiting: false });

    const live = await anonymous(url);
    expect(live.status, 'the page is public after its first publication').toBe(200);
    expect(live.body).toContain(published);
    expect((await anonymous('/')).body, 'the published page joins the public navigation').toMatch(hrefPattern);
    expect((await anonymous('/sitemap.xml')).body).toContain(url);
    const livePage = await visitor.newPage();
    await livePage.goto(url);
    await expect(livePage.getByText(published, { exact: true })).toBeVisible();
    await livePage.screenshot({ path: info.outputPath('first-publication-visitor.png'), fullPage: true });

    // 4. 发布后再改草稿：访客仍看到已发布版本，编辑预览看到新草稿
    await performPagePreviewUpdate(page, () => headingTextField(page).fill(later));
    const laterSaved = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/blox_page_api.php'
      && requestForm(r.request()).get('action') === 'save_draft');
    await page.getByTestId('blox-save').click();
    expect((await (await laterSaved).json()).code).toBe(0);
    const afterDraft = await anonymous(url);
    expect(afterDraft.status).toBe(200);
    expect(afterDraft.body, 'visitors keep the last published version').toContain(published);
    expect(afterDraft.body).not.toContain(later);
    const laterPreview = await page.request.get(`/admin/draft_preview.php?type=channels&id=${id}`);
    expect(await laterPreview.text()).toContain(later);
    await livePage.reload();
    await expect(livePage.getByText(published, { exact: true })).toBeVisible();
    await expect(livePage.getByText(later, { exact: true })).toHaveCount(0);
  } finally {
    await visitor.close();
  }
});

test('an existing page hidden on purpose stays hidden when it is published from the builder @ci', async ({ page, baseURL, browser }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one desktop editor flow is enough');
  test.setTimeout(120000);
  const stamp = Date.now().toString(36);
  const name = `Hidden on purpose ${stamp}`;
  const visitor = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    await page.goto('/admin/page.php');
    await page.locator('button[onclick="showCreateModal()"]').click();
    await page.locator('#createName').fill(name);
    await page.locator('#createModal button[onclick="createPage()"]').click();
    await page.waitForURL(/\/admin\/blox_editor\.php\?id=\d+/);
    const id = Number(new URL(page.url()).searchParams.get('id'));

    // 在单页列表里明确「启用」= 发布；再「停用」= 人为隐藏。之后构建器发布不能把它重新打开
    const toggle = async (expected) => {
      const result = await page.evaluate(async ({ pageId }) => {
        const body = new FormData();
        body.append('action', 'toggle_status');
        body.append('id', String(pageId));
        body.append('_token', document.querySelector('meta[name="csrf-token"]')?.content || window.YK_CSRF || '');
        return (await fetch('/admin/page.php', { method: 'POST', body })).json();
      }, { pageId: id });
      expect(result.code).toBe(0);
      expect(result.data.status).toBe(expected);
    };
    await page.goto('/admin/page.php');
    await toggle(1);
    expect(JSON.parse(fixture('info', String(id)))).toMatchObject({ status: 1, awaiting: false });
    const url = JSON.parse(fixture('info', String(id))).url;
    expect((await visitor.request.get(url)).status(), 'enabling the page in the list publishes it').toBe(200);
    await toggle(0);
    expect((await visitor.request.get(url)).status()).toBe(404);

    await page.goto(`/admin/blox_editor.php?id=${id}`);
    await expect(page.getByTestId('blox-publish-page')).toBeAttached();
    await addTemporaryHeading(page);
    await performPagePreviewUpdate(page, () => headingTextField(page).fill(`Hidden body ${stamp}`));
    const publishing = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/blox_page_api.php'
      && requestForm(r.request()).get('action') === 'publish');
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByTestId('blox-publish-page').click();
    expect((await (await publishing).json()).code).toBe(0);
    expect(JSON.parse(fixture('info', String(id)))).toMatchObject({ status: 0, awaiting: false });
    expect((await visitor.request.get(url)).status(), 'a page hidden on purpose is not reopened by publishing').toBe(404);
  } finally {
    await visitor.close();
  }
});

// ── 2.4.x：「栏目管理」里的明确启用 / 停用同样是可见性决定 ─────────────────────────────
// 栏目设置表单（save）和栏目列表的眼睛开关（toggle，field=status）改的是同一个 status。它们必须和单页列表一样
// 清掉「等待首次发布」标记：否则人为停用之后，构建器第一次发布会把页面重新打开。导航 / 首页开关不是可见性决定，
// 不动标记。所有请求都走真实页面（表单或页面自己的 fetch，带 CSRF），不直接写库。

async function createPageInList(page, name) {
  await page.goto('/admin/page.php');
  await page.locator('button[onclick="showCreateModal()"]').click();
  await page.locator('#createName').fill(name);
  await page.locator('#createModal button[onclick="createPage()"]').click();
  await page.waitForURL(/\/admin\/blox_editor\.php\?id=\d+/);
  return Number(new URL(page.url()).searchParams.get('id'));
}

/** 栏目设置表单：只改「状态」单选（其它字段按表单当前值原样提交），点保存 */
async function channelSave(page, id, status, extra = async () => {}) {
  await page.goto(`/admin/channel.php?edit=${id}`);
  const form = page.locator('#channelForm');
  await expect(form).toBeVisible();
  if (status !== null) await form.locator(`label:has(input[name="status"][value="${status}"])`).click();
  await extra(form);
  const saved = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/channel.php'
    && r.request().method() === 'POST' && requestForm(r.request()).get('action') === 'save');
  await form.locator('button[type="submit"]').click();
  const result = await (await saved).json();
  // 保存成功后页面一秒后自己跳回列表：等它跳完，免得打断下一次导航
  if (result.code === 0) await page.waitForURL(/\/admin\/channel\.php\?tab=/);
  return result;
}

/** 栏目列表的开关：与页面上的 toggleField() 同一个请求（页面自己的 fetch 带 CSRF） */
async function channelToggle(page, id, field, value) {
  if (!new URL(page.url()).pathname.endsWith('/admin/channel.php')) await page.goto('/admin/channel.php');
  return page.evaluate(async ({ id, field, value }) => {
    const body = new FormData();
    body.append('action', 'toggle');
    body.append('id', String(id));
    body.append('field', field);
    body.append('value', String(value));
    return (await fetch('/admin/channel.php', { method: 'POST', body })).json();
  }, { id, field, value });
}

/** 构建器里加一段独有文字并发布；返回那段文字 */
async function builderPublish(page, id, text) {
  await page.goto(`/admin/blox_editor.php?id=${id}`);
  await expect(page.getByTestId('blox-publish-page')).toBeAttached();
  await addTemporaryHeading(page);
  await performPagePreviewUpdate(page, () => headingTextField(page).fill(text));
  const publishing = page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/blox_page_api.php'
    && requestForm(r.request()).get('action') === 'publish');
  page.once('dialog', (dialog) => dialog.accept());
  await page.getByTestId('blox-publish-page').click();
  expect((await (await publishing).json()).code, 'the builder publish itself succeeds').toBe(0);
  await expectClean(page);
  return text;
}

/** 一个阶段的实际状态：库里的 status / 标记，访客看到的路由、导航与站点地图 */
async function observe(visitor, id, stage) {
  const row = JSON.parse(fixture('info', String(id)));
  const escaped = row.url.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const route = (await visitor.request.get(row.url, { maxRedirects: 0 })).status();
  const nav = new RegExp(`href="${escaped}"`).test(await (await visitor.request.get('/', { maxRedirects: 0 })).text());
  const sitemap = (await (await visitor.request.get('/sitemap.xml', { maxRedirects: 0 })).text()).includes(row.url);
  return { stage, status: row.status, awaiting: row.awaiting, route, nav, sitemap, published: row.published };
}

const visibility = (rows) => rows.map(({ stage, status, awaiting, route, nav, sitemap }) => ({ stage, status, awaiting, route, nav, sitemap }));
const HIDDEN_SETTLED = { status: 0, awaiting: false, route: 404, nav: false, sitemap: false };
const LIVE_SETTLED = { status: 1, awaiting: false, route: 200, nav: true, sitemap: true };

for (const [enableBy, disableBy] of [['save', 'save'], ['toggle', 'toggle'], ['save', 'toggle'], ['toggle', 'save']]) {
  test(`channel ${enableBy} enables, channel ${disableBy} disables; a later first builder publish keeps the page hidden @ci`, async ({ page, browser, baseURL }, info) => {
    test.skip(info.project.name !== 'desktop-1440', 'one desktop editor flow is enough');
    test.setTimeout(150000);
    const stamp = `${enableBy}-${disableBy}-${Date.now().toString(36)}`;
    const visitor = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
    const seen = [];
    try {
      const id = await createPageInList(page, `Channel decision ${stamp}`);
      seen.push(await observe(visitor, id, 'create'));
      const decide = async (by, status) => {
        const result = by === 'save' ? await channelSave(page, id, status) : await channelToggle(page, id, 'status', status);
        expect(result.code, `channel ${by} status=${status} succeeds`).toBe(0);
      };
      await decide(enableBy, 1);
      seen.push(await observe(visitor, id, `channel ${enableBy} enable`));
      await decide(disableBy, 0);
      seen.push(await observe(visitor, id, `channel ${disableBy} disable`));
      const text = await builderPublish(page, id, `Hidden body ${stamp}`);
      const last = await observe(visitor, id, 'builder publish');
      seen.push(last);
      expect(last.published, 'the builder wrote the content').toContain(text);
    } finally {
      // 先把整串观察记下来：修复前第一处标记断言就会失败，诊断需要完整序列
      await info.attach('transitions', { body: JSON.stringify(visibility(seen), null, 1), contentType: 'application/json' });
      await visitor.close();
    }
    expect(visibility(seen)).toEqual([
      { stage: 'create', status: 0, awaiting: true, route: 404, nav: false, sitemap: false },
      { stage: `channel ${enableBy} enable`, ...LIVE_SETTLED },
      { stage: `channel ${disableBy} disable`, ...HIDDEN_SETTLED },
      { stage: 'builder publish', ...HIDDEN_SETTLED },
    ]);
  });
}

test('explicitly disabling a still-pending page from the channel list settles it; a later builder publish keeps it hidden @ci', async ({ page, browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one desktop editor flow is enough');
  test.setTimeout(120000);
  const stamp = Date.now().toString(36);
  const visitor = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const id = await createPageInList(page, `Disable while pending ${stamp}`);
    const result = await channelToggle(page, id, 'status', 0);
    expect(result.code).toBe(0);
    expect(await observe(visitor, id, 'toggle off')).toMatchObject({ stage: 'toggle off', ...HIDDEN_SETTLED });
    const text = await builderPublish(page, id, `Still hidden ${stamp}`);
    const last = await observe(visitor, id, 'builder publish');
    expect(last).toMatchObject({ ...HIDDEN_SETTLED });
    expect(last.published).toContain(text);
  } finally {
    await visitor.close();
  }
});

test('navigation and home toggles and unrelated settings edits keep a new page pending; its first builder publish still opens it @ci', async ({ page, browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one desktop editor flow is enough');
  test.setTimeout(150000);
  const stamp = Date.now().toString(36);
  const visitor = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const id = await createPageInList(page, `Pending edits ${stamp}`);
    for (const [field, value] of [['is_nav', 0], ['is_nav', 1], ['is_home', 1], ['is_home', 0]]) {
      expect((await channelToggle(page, id, field, value)).code, `${field}=${value}`).toBe(0);
      expect(JSON.parse(fixture('info', String(id))), `${field}=${value} is not a visibility decision`)
        .toMatchObject({ status: 0, awaiting: true, is_nav: field === 'is_nav' ? value : 1 });
    }
    // 设置表单里改名、不动「状态」（表单如实提交当前的「停用」）：不是可见性决定，仍等第一次发布
    const renamed = `Pending edits renamed ${stamp}`;
    const saved = await channelSave(page, id, null, async (form) => form.locator('input[name="name"]').fill(renamed));
    expect(saved.code).toBe(0);
    expect(JSON.parse(fixture('info', String(id)))).toMatchObject({ name: renamed, status: 0, awaiting: true, is_nav: 1, is_home: 0 });
    expect(await observe(visitor, id, 'renamed')).toMatchObject({ route: 404, nav: false, sitemap: false });

    const text = await builderPublish(page, id, `First publication ${stamp}`);
    const live = await observe(visitor, id, 'builder publish');
    expect(live).toMatchObject({ ...LIVE_SETTLED });
    expect(live.published).toContain(text);
  } finally {
    await visitor.close();
  }
});

test('refused requests change nothing; non-page channels toggle as before; converting a pending page away from page settles it @ci', async ({ page, browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one desktop editor flow is enough');
  test.setTimeout(150000);
  const stamp = Date.now().toString(36);
  const visitor = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const id = await createPageInList(page, `Refused ${stamp}`);
    const pending = { status: 0, awaiting: true };

    // 不合法的值、没登录的请求：拒绝，状态与标记都不变
    for (const value of [2, -1]) {
      const refused = await channelToggle(page, id, 'status', value);
      expect(refused.code, `status=${value} is refused`).not.toBe(0);
      expect(JSON.parse(fixture('info', String(id)))).toMatchObject(pending);
    }
    expect((await channelToggle(page, id, 'sort_order', 1)).code, 'unknown fields stay refused').not.toBe(0);
    const anonymous = await visitor.request.post('/admin/channel.php', {
      form: { action: 'toggle', id: String(id), field: 'status', value: '1' }, maxRedirects: 0,
    });
    const anonymousBody = await anonymous.text();
    expect(anonymous.status() === 200 && /"code":0\b/.test(anonymousBody), 'a visitor cannot toggle').toBe(false);
    expect(JSON.parse(fixture('info', String(id)))).toMatchObject(pending);
    const badSave = await page.evaluate(async ({ id }) => {
      const body = new FormData();
      for (const [key, value] of Object.entries({ action: 'save', id: String(id), name: 'x', slug: '', type: 'page', status: '7' })) body.append(key, value);
      return (await fetch('/admin/channel.php', { method: 'POST', body })).json();
    }, { id });
    expect(badSave.code, 'an invalid status in the settings form is refused').not.toBe(0);
    expect(JSON.parse(fixture('info', String(id)))).toMatchObject({ ...pending, name: `Refused ${stamp}` });

    // 非单页栏目：开关照旧，且不会凭空多出标记
    const list = JSON.parse(fixture('list-channel'));
    expect((await channelToggle(page, list.id, 'status', 0)).code).toBe(0);
    expect((await channelToggle(page, list.id, 'status', 1)).code).toBe(0);
    expect(JSON.parse(fixture('list-channel'))).toMatchObject({ id: list.id, status: 1, awaiting: false });

    // 把还在等第一次发布的单页改成别的类型：标记随之清掉，改回单页后不会残留（仍保持停用）
    const toList = await channelSave(page, id, null, async (form) => form.locator('select[name="type"]').selectOption('list'));
    expect(toList.code).toBe(0);
    expect(JSON.parse(fixture('info', String(id)))).toMatchObject({ type: 'list', status: 0, awaiting: false });
    const backToPage = await channelSave(page, id, null, async (form) => form.locator('select[name="type"]').selectOption('page'));
    expect(backToPage.code).toBe(0);
    expect(JSON.parse(fixture('info', String(id)))).toMatchObject({ type: 'page', status: 0, awaiting: false });
    const text = await builderPublish(page, id, `Converted ${stamp}`);
    const last = await observe(visitor, id, 'builder publish');
    expect(last).toMatchObject({ ...HIDDEN_SETTLED });
    expect(last.published).toContain(text);
  } finally {
    await visitor.close();
  }
});
