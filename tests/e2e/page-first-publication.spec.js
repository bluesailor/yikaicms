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
