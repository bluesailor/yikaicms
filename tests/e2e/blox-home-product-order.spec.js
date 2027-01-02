// 首页产品手动选择与排序（2.4.0 路线图 4.5 第 7 项，移植自 7840cf88）。只在 run-local 的一次性 SQLite 站点上运行，写入由夹具还原。
//   旧首页（产品区块没有选品、沿用旧的自动配置）打开后仍是自动展示，画布与前台同序；
//   简中编辑器手动选品、拖动与按钮排序、撤销、存草稿不影响前台；重开读回草稿；发布后简中前台按手动顺序；
//   英文编辑器仍是自动（简中的选择不串到英文）、只能搜到英文产品；英文发布自己的选择后简中不变；
//   按语言的行动号召文字与文档其余部分一直不变。
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { frame, observeConsole, observeUnsafeWrites, expectClean, undo, performPreviewUpdate, waitPreviewSettled, confirmPublishImpact } = require('./helpers');
const { requestForm } = require('./request-form');

const fixture = (action) => JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'home-product-order-fixture.php'), action],
  { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8' }).trim() || 'null');

async function openHome(page, lang) {
  await page.goto('/admin/blox_editor.php?home=1' + (lang === 'en' ? '&lang=en' : ''), { waitUntil: 'domcontentloaded' });
  await expect(page.getByTestId('blox-canvas')).toBeVisible();
  await page.waitForFunction(() => {
    const canvas = document.querySelector('[data-testid="blox-canvas"]');
    return canvas && canvas.contentDocument && canvas.contentDocument.readyState === 'complete'
      && canvas.contentDocument.querySelectorAll('[data-yk-sec]').length > 0;
  });
  await waitPreviewSettled(page);
}

// 栏目区块的来源键随编辑语言换成该语言的栏目行（channel:5 在英文里是 channel:31），夹具里只有这一个栏目区块，按前缀找
async function selectProductBlock(page, type) {
  const structure = page.getByTestId('blox-mobile-structure');
  if (await structure.isVisible()) await structure.click();
  const element = page.locator('[data-testid="blox-tree-element"][data-home-block-type^="' + type + '"]').first();
  // 收起的区块不渲染子元素（重开的编辑器、换了编辑语言都会收起）：依次点开区块，直到产品区块出现
  const sections = page.getByTestId('blox-tree-section');
  for (let i = 0, count = await sections.count(); i < count && !await element.isVisible(); i++) {
    await sections.nth(i).locator('[data-section-drag-handle]').first().click({ timeout: 10000 });
    // 展开是异步的，且一次只展开一个区块：等一下再决定要不要点下一个
    await element.waitFor({ state: 'visible', timeout: 3000 }).catch(() => {});
  }
  if (await structure.isVisible()) await structure.click();
  await element.locator('[data-element-drag-handle]').click({ timeout: 10000 });
  await expect(page.getByTestId('blox-home-product-manager')).toBeVisible();
}

test('homepage products are picked and ordered per language through draft, reopen and publish @ci', async ({ page, browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'Desktop drag and drop; the editor language flows run on the desktop baseline');
  test.setTimeout(240000);
  const data = fixture('seed');
  const zh = data.products['zh-CN'], en = data.products.en;
  const seeded = fixture('state');
  expect(seeded.draft.selection, 'older homepage draft has no product selection').toBeNull();
  expect(seeded.published.selection).toBeNull();
  const guest = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  const visitor = await guest.newPage();
  const errors = observeConsole(page), writes = observeUnsafeWrites(page);
  const dialogs = [];
  let passed = false;
  page.on('dialog', dialog => { dialogs.push(dialog.type()); void dialog.accept(); });
  // With an inquiry action the product link and the action share a card wrapper.
  const productLink = ':is(a.product-item, .product-item > a.yk-card-link)';
  const canvasTitles = async () => (await frame(page)).locator(`[data-yk-home^="channel:"] ${productLink} h3`);
  const trimmed = (list) => list.map(text => text.trim());
  const rows = page.getByTestId('blox-home-product-row');
  const choices = page.getByTestId('blox-home-product-add');
  const publicHome = async (lang, shot) => {
    const response = await visitor.goto(lang === 'en' ? '/en/' : '/');
    expect(response.status()).toBe(200);
    await expect(visitor.locator('html')).toHaveAttribute('lang', lang);
    const cards = visitor.locator(`main ${productLink}`);
    if (shot) {
      await cards.first().scrollIntoViewIfNeeded();
      await visitor.screenshot({ path: info.outputPath(shot) });
    }
    return {
      titles: trimmed(await cards.locator('h3').allTextContents()),
      hrefs: await cards.evaluateAll(links => links.map(a => a.getAttribute('href'))),
      text: await visitor.locator('main').innerText(),
    };
  };
  const publish = async () => {
    const published = page.waitForResponse(r => new URL(r.url()).pathname === '/admin/blox_home_api.php'
      && r.request().method() === 'POST' && requestForm(r.request()).get('action') === 'publish', { timeout: 15000 });
    await page.getByTestId('blox-publish').click();
    await confirmPublishImpact(page);
    expect((await (await published).json()).code).toBe(0);
    await expectClean(page);
  };
  try {
    const zhBefore = await publicHome('zh-CN');
    const enBefore = await publicHome('en');
    expect(zhBefore.titles.length).toBeGreaterThan(0);
    expect(enBefore.titles.length).toBeGreaterThan(0);
    expect(zhBefore.text).toContain(data.cta['zh-CN']);
    expect(enBefore.text).toContain(data.cta.en);
    expect(enBefore.text).not.toContain(data.cta['zh-CN']);

    // 简中：旧首页仍是自动展示，画布与前台同序（旧的 home_blocks_config：推荐优先、4 个）
    await openHome(page, 'zh-CN');
    await selectProductBlock(page, 'channel:');
    await expect(page.getByTestId('blox-home-products-auto')).toBeChecked();
    const automaticOrder = trimmed(await (await canvasTitles()).allTextContents());
    expect(automaticOrder).toEqual(zhBefore.titles);
    await performPreviewUpdate(page, () => page.getByTestId('blox-home-products-manual').check());
    await expect(await canvasTitles()).toHaveCount(0);

    const search = page.getByTestId('blox-home-products-search');
    await search.fill('ORDER-');
    await expect(choices).toHaveCount(2);   // 只有简中已发布的两个：草稿、回收站、英文译文都不在
    await expect(choices.filter({ hasText: zh.Draft.title })).toHaveCount(0);
    await expect(choices.filter({ hasText: zh.Deleted.title })).toHaveCount(0);
    await expect(choices.filter({ hasText: en.Alpha.title })).toHaveCount(0);
    await performPreviewUpdate(page, () => choices.filter({ hasText: zh.Alpha.title }).click());
    await expect(choices.filter({ hasText: zh.Alpha.title })).toBeDisabled();
    await performPreviewUpdate(page, () => choices.filter({ hasText: zh.Beta.title }).click());
    await expect(await canvasTitles()).toHaveText([zh.Alpha.title, zh.Beta.title]);

    await performPreviewUpdate(page, () => rows.nth(0).getByTestId('blox-home-product-drag').dragTo(rows.nth(1)));
    await expect(await canvasTitles()).toHaveText([zh.Beta.title, zh.Alpha.title]);
    await performPreviewUpdate(page, () => rows.nth(1).getByTestId('blox-home-product-up').click());
    await expect(await canvasTitles()).toHaveText([zh.Alpha.title, zh.Beta.title]);
    await undo(page);
    await expect(await canvasTitles()).toHaveText([zh.Beta.title, zh.Alpha.title]);
    await performPreviewUpdate(page, () => page.getByTestId('blox-home-products-auto').check());
    await expect(await canvasTitles()).toHaveText(automaticOrder);
    await performPreviewUpdate(page, () => page.getByTestId('blox-home-products-manual').check());
    await expect(await canvasTitles()).toHaveText([zh.Beta.title, zh.Alpha.title]);
    expect(fixture('state'), 'previewing writes nothing').toEqual(seeded);

    // 存草稿：只写草稿里简中的选择，前台不变
    const saved = page.waitForResponse(r => {
      if (new URL(r.url()).pathname !== '/admin/blox_home_api.php' || r.request().method() !== 'POST') return false;
      const body = requestForm(r.request());
      return !body.get('action') && body.has('blocks_data');
    }, { timeout: 15000 });
    await page.getByTestId('blox-save').click();
    expect((await (await saved).json()).code).toBe(0);
    await expectClean(page);
    const draftOnly = fixture('state');
    expect(draftOnly.draft.selection).toEqual({ 'zh-CN': { manual: true, slugs: [zh.Beta.slug, zh.Alpha.slug] } });
    expect(draftOnly.draft.blocks, 'nothing else in the draft changed').toEqual(seeded.draft.blocks);
    expect(draftOnly.published).toEqual(seeded.published);
    expect((await publicHome('zh-CN')).titles).toEqual(zhBefore.titles);
    expect((await publicHome('en')).titles).toEqual(enBefore.titles);

    // 重开读回草稿，再发布
    await openHome(page, 'zh-CN');
    await selectProductBlock(page, 'channel:');
    await expect(page.getByTestId('blox-home-products-manual')).toBeChecked();
    await expect(rows).toHaveCount(2);
    await expect(rows.nth(0)).toContainText(zh.Beta.title);
    await expect(rows.nth(1)).toContainText(zh.Alpha.title);
    await expect(await canvasTitles()).toHaveText([zh.Beta.title, zh.Alpha.title]);
    await (await frame(page)).locator('[data-yk-home^="channel:"]').scrollIntoViewIfNeeded();
    await page.screenshot({ path: info.outputPath('home-product-order-zh-editor.png') });
    await publish();
    const zhPublished = fixture('state');
    expect(zhPublished.published.selection).toEqual(draftOnly.draft.selection);
    expect(zhPublished.published.blocks).toEqual(seeded.published.blocks);
    const zhAfter = await publicHome('zh-CN', 'home-product-order-zh-public.png');
    expect(zhAfter.titles).toEqual([zh.Beta.title, zh.Alpha.title]);
    expect(zhAfter.hrefs[0]).toContain(zh.Beta.slug);
    expect(zhAfter.hrefs[1]).toContain(zh.Alpha.slug);
    expect(zhAfter.text).toContain(data.cta['zh-CN']);
    const enUnchanged = await publicHome('en');
    expect(enUnchanged.titles, 'the English homepage keeps its automatic products').toEqual(enBefore.titles);
    expect(enUnchanged.text).toContain(data.cta.en);

    // 英文编辑器：仍是自动；只能搜到英文产品；英文自己的选择不改简中
    await openHome(page, 'en');
    await selectProductBlock(page, 'channel:');
    await expect(page.getByTestId('blox-home-products-auto')).toBeChecked();
    expect(trimmed(await (await canvasTitles()).allTextContents())).toEqual(enBefore.titles);
    await performPreviewUpdate(page, () => page.getByTestId('blox-home-products-manual').check());
    await search.fill('ORDER-');
    await expect(choices).toHaveCount(2);
    await expect(choices.filter({ hasText: en.Alpha.title })).toHaveCount(1);
    await expect(choices.filter({ hasText: zh.Alpha.title })).toHaveCount(0);
    await performPreviewUpdate(page, () => choices.filter({ hasText: en.Beta.title }).click());
    await performPreviewUpdate(page, () => choices.filter({ hasText: en.Alpha.title }).click());
    await performPreviewUpdate(page, () => rows.nth(1).getByTestId('blox-home-product-remove').click());
    await expect(await canvasTitles()).toHaveText([en.Beta.title]);
    await publish();
    const bothPublished = fixture('state');
    expect(bothPublished.published.selection).toEqual({
      'zh-CN': { manual: true, slugs: [zh.Beta.slug, zh.Alpha.slug] },
      en: { manual: true, slugs: [en.Beta.slug] },
    });
    expect(bothPublished.published.blocks).toEqual(seeded.published.blocks);
    const enAfter = await publicHome('en', 'home-product-order-en-public.png');
    expect(enAfter.titles).toEqual([en.Beta.title]);
    expect(enAfter.hrefs[0]).toContain(en.Beta.slug);
    expect(enAfter.text).toContain(data.cta.en);
    expect(enAfter.text).not.toContain(data.cta['zh-CN']);
    const zhFinal = await publicHome('zh-CN');
    expect(zhFinal.titles).toEqual([zh.Beta.title, zh.Alpha.title]);
    expect(zhFinal.text).toContain(data.cta['zh-CN']);
    expect(zhFinal.text).not.toContain(data.cta.en);

    expect(writes).toEqual(['home:save', 'home:publish', 'home:publish']);
    expect(dialogs.every(type => type === 'confirm')).toBe(true);
    expect(errors.filter(entry => /pageerror:|Alpine Expression Error/.test(entry))).toEqual([]);
    passed = true;
  } finally {
    await guest.close();
    if (!passed || process.env.BLOX_KEEP_HOME_PRODUCT_TEST_DRAFT !== '1') fixture('restore');
  }
});
