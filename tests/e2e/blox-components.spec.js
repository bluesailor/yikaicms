// v2.1 组件（RFC-2）验收：组件库插入、实例属性覆盖 / 重置、母版发布后实例跟随（覆盖保持）、脱离、母版里导出属性。
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('child_process');
const path = require('path');
const { openPageEditor, frame, waitPreviewSettled } = require('./helpers');
const { requestForm } = require('./request-form');

const root = path.resolve(__dirname, '../..');
const fixture = (...args) => execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'components-fixture.php'), ...args], { cwd: root, encoding: 'utf8' });

let state;
test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  fixture('restore');
  state = JSON.parse(fixture('seed').trim().split('\n').pop());
});
test.afterAll(() => fixture('restore'));
test.beforeEach(async ({}, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'component authoring baseline');
  test.setTimeout(120000);
});

const app = (page, fn, arg) => page.evaluate(([source, value]) => {
  // eslint-disable-next-line no-new-func
  return new Function('a', 'v', `return (${source})(a, v);`)(window.Alpine.$data(document.body), value);
}, [fn.toString(), arg]);

async function selectNode(page, id, selector) {
  const canvas = await frame(page);
  await expect(async () => {
    await canvas.locator(`[data-yk-el-id="${id}"] ${selector}`).first().dispatchEvent('click');
    expect(await app(page, a => (a.selEl ? a.selEl.id : ''))).toBe(id);
  }).toPass({ timeout: 10000 });
}

async function publishPage(page) {
  page.once('dialog', dialog => dialog.accept());
  await page.getByTestId('blox-publish-page').click();
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', /published|clean|saved/, { timeout: 15000 });
}

test('instance props override, master updates follow, reset and detach @ci', async ({ page }) => {
  await openPageEditor(page, state.page);
  const canvas = await frame(page);
  await expect(canvas.locator(`[data-yk-component="${state.uuid}"]`)).toContainText('Fixture product');

  // 组件库：已发布的母版出现在「组件」标签里，插入后画布多一个实例
  await app(page, a => a.deselectAll());
  await page.getByTestId('blox-lib-tab-components').click();
  const card = page.getByTestId(`blox-insert-component-${state.uuid}`);
  await expect(card).toBeVisible();
  await app(page, a => a.selectSection(0, false));
  await app(page, a => { a.libOpen = true; });
  await card.click();
  await expect.poll(() => app(page, (a, uuid) => a.sections[0].columns[0].elements
    .filter(el => el.type === 'component' && el.data.component === uuid).length, state.uuid)).toBe(2);
  await waitPreviewSettled(page, 10000);
  await expect(canvas.locator(`[data-yk-component="${state.uuid}"]`)).toHaveCount(2);
  // 新插的实例不留下：撤销，回到只有夹具实例
  await app(page, a => a.undo());
  await expect.poll(() => app(page, (a, uuid) => a.sections[0].columns[0].elements
    .filter(el => el.type === 'component' && el.data.component === uuid).length, state.uuid)).toBe(1);

  // 实例属性：覆盖按钮文字，面板出现「重置」
  await selectNode(page, 'cfp-instance', 'h3');
  await expect(page.getByTestId('blox-component-instance')).toBeVisible();
  await expect(page.getByTestId('blox-component-prop-title')).toBeVisible();
  const cta = page.getByTestId('blox-component-input-cta');
  await expect(cta).toHaveValue('Learn more');
  await cta.fill('Ask now');
  await cta.press('Tab');
  await expect(page.getByTestId('blox-component-reset-cta')).toBeVisible();
  expect(await app(page, a => a.selEl.data.props)).toEqual({ cta: 'Ask now' });
  await waitPreviewSettled(page, 10000);
  await expect(canvas.locator(`[data-yk-component="${state.uuid}"]`)).toContainText('Ask now');

  await publishPage(page);
  await page.goto(state.url);
  await expect(page.locator(`[data-yk-component="${state.uuid}"]`)).toContainText('Ask now');

  // 母版改默认标题并发布：没覆盖的标题跟着变，覆盖过的按钮文字保持
  fixture('republish', 'Updated product');
  await page.goto(state.url);
  const front = page.locator(`[data-yk-component="${state.uuid}"]`);
  await expect(front).toContainText('Updated product');
  await expect(front).toContainText('Ask now');

  // 重置：删掉覆盖值，回到母版默认
  await openPageEditor(page, state.page);
  await selectNode(page, 'cfp-instance', 'h3');
  await page.getByTestId('blox-component-reset-cta').click();
  expect(await app(page, a => a.selEl.data.props)).toEqual({});
  await expect(page.getByTestId('blox-component-input-cta')).toHaveValue('Learn more');

  // 脱离：实例原地变成普通容器，内容保留，不再是组件
  page.once('dialog', dialog => dialog.accept());
  await page.getByTestId('blox-component-detach').click();
  await expect.poll(() => app(page, a => a.selEl && a.selEl.type)).toBe('container');
  const detached = await app(page, a => a.selEl.data.children.map(child => child.data.text));
  expect(detached).toEqual(['Updated product', 'Learn more']);
  await expect(page.getByTestId('blox-component-instance')).toHaveCount(0);
});

// 2.1.0 锁定版本：固定后母版再发布前台不变，点「更新」才跟到新版本；取消固定恢复跟随
test('pinned instance keeps its version until updated @ci', async ({ page }) => {
  await openPageEditor(page, state.page);
  await selectNode(page, 'cfp-instance', 'h3');
  const pinState = page.getByTestId('blox-component-pin-state');
  await expect(pinState).toBeVisible();
  const latest = await app(page, (a) => a.componentPinState().latest);
  await page.getByTestId('blox-component-pin-action').click();
  expect(await app(page, (a) => a.selEl.data.pin)).toBe(latest);
  await expect(pinState).toContainText(`v${latest}`);
  await expect(page.getByTestId('blox-component-pin-shallow')).toBeVisible();   // 2.1.1：写明只固定这一层
  await publishPage(page);

  fixture('republish', 'Pinned check title');
  await page.goto(state.url);
  await expect(page.locator(`[data-yk-component="${state.uuid}"]`)).not.toContainText('Pinned check title');

  await openPageEditor(page, state.page);
  await selectNode(page, 'cfp-instance', 'h3');
  const update = page.getByTestId('blox-component-update-pin');
  await expect(update).toBeVisible();
  await update.click();
  expect(await app(page, (a) => a.selEl.data.pin)).toBe(latest + 1);
  await page.getByTestId('blox-component-unpin').click();
  expect(await app(page, (a) => a.selEl.data.pin)).toBeUndefined();
  await publishPage(page);
  await page.goto(state.url);
  await expect(page.locator(`[data-yk-component="${state.uuid}"]`)).toContainText('Pinned check title');
});

test('master editor exposes and removes a prop from a control @ci', async ({ page }) => {
  await page.goto(`/admin/blox_editor.php?template=${state.template}`, { waitUntil: 'domcontentloaded' });
  await expect(page.getByTestId('blox-canvas')).toBeVisible();
  await expect(page.getByTestId('blox-component-props')).toBeVisible();
  // 2.1.0：母版里可以放别的组件——有「组件」标签，但不列这个母版自己
  await page.getByTestId('blox-lib-tab-components').click();
  await expect(page.getByTestId('blox-component-library')).toBeVisible();
  await expect.poll(() => app(page, a => a.componentLoaded)).toBe(true);
  await expect(page.getByTestId(`blox-insert-component-${state.uuid}`)).toHaveCount(0);
  await page.getByTestId('blox-lib-tab-elements').click();
  expect(await app(page, a => a.masterProps().map(p => p.key))).toEqual(['title', 'cta']);

  // 标题的文字已导出为 title 属性：图标按下；链接字段还没导出
  await selectNode(page, 'cf-title', 'h3');
  await expect(page.getByTestId('blox-component-expose-text')).toHaveAttribute('aria-pressed', 'true');
  const expose = page.getByTestId('blox-component-expose-url');
  await expect(expose).toHaveAttribute('aria-pressed', 'false');
  await expose.click();
  await expect(expose).toHaveAttribute('aria-pressed', 'true');
  const added = await app(page, a => a.masterProps()[2]);
  expect(added).toMatchObject({ key: 'url', type: 'url', targets: [{ node: 'cf-title', field: 'url' }] });
  expect(await app(page, a => a.dirty)).toBe(true);

  await expose.click();
  expect(await app(page, a => a.masterProps().map(p => p.key))).toEqual(['title', 'cta']);

  // 2.1.0 变体：在属性弹层里加一个变体、填一个值，再删掉（不保存）
  await page.getByTestId('blox-component-props').locator('summary').click();
  await page.getByTestId('blox-master-variant-add').click();
  const variant = await app(page, a => a.masterVariants()[0]);
  expect(variant.key).toMatch(/^v1/);
  const value = page.getByTestId(`blox-master-variant-value-${variant.key}-title`);
  await value.fill('Dark title');
  await value.press('Tab');
  expect(await app(page, a => a.masterVariants()[0].values)).toEqual({ title: 'Dark title' });
  // 2.1.1：开关属性在变体里是下拉框——选「否」存 '0'（关），选回「默认」就删掉这一项
  await app(page, a => { a.masterProps().push({ key: 'featured', type: 'boolean', label: 'Featured', default: '1', targets: [] }); });
  const toggle = page.getByTestId(`blox-master-variant-value-${variant.key}-featured`);
  await toggle.selectOption('0');
  expect(await app(page, a => a.masterVariants()[0].values)).toEqual({ title: 'Dark title', featured: '0' });
  await toggle.selectOption('');
  expect(await app(page, a => a.masterVariants()[0].values)).toEqual({ title: 'Dark title' });
  await page.getByTestId(`blox-master-variant-${variant.key}`).getByRole('button').click();
  expect(await app(page, a => a.masterVariants().length)).toBe(0);
});

test('component manager lists usage places and archives without breaking instances @ci', async ({ page }) => {
  await page.goto('/admin/blox_templates.php?type=component');
  const row = page.getByTestId(`blox-component-row-${state.uuid}`);
  await expect(row).toBeVisible();
  await row.getByRole('button', { name: /\d/ }).first().click();
  await expect(row.getByRole('link', { name: /Components fixture/ })).toBeVisible();

  await page.getByTestId(`blox-component-archive-${state.uuid}`).click();
  await expect(row).toHaveCount(0);
  // 归档只是从组件库隐藏：已有实例前台照常显示
  await page.goto(state.url);
  await expect(page.locator(`[data-yk-component="${state.uuid}"]`)).toBeVisible();

  await page.goto('/admin/blox_templates.php?type=component');
  await page.getByText(/显示已归档|Show archived/).click();
  await page.getByTestId(`blox-component-archive-${state.uuid}`).click();
  await page.getByText(/显示已归档|Show archived/).click();
  await expect(page.getByTestId(`blox-component-row-${state.uuid}`)).toBeVisible();
});

test('master props can carry defaults per language @ci', async ({ page }) => {
  fixture('languages', 'on');
  try {
    await page.goto(`/admin/blox_editor.php?template=${state.template}`, { waitUntil: 'domcontentloaded' });
    await expect(page.getByTestId('blox-canvas')).toBeVisible();
    await page.getByTestId('blox-component-props').locator('summary').click();
    const toggle = page.getByTestId('blox-master-prop-i18n-title');
    await expect(toggle).toBeVisible();
    await toggle.check();
    const input = page.getByTestId('blox-master-prop-title').getByPlaceholder(/默认值|default/i);
    await input.fill('Our product');
    await input.press('Tab');
    expect(await app(page, a => a.masterProps()[0])).toMatchObject({ key: 'title', localizable: true, default_i18n: { en: 'Our product' } });
    // 数字属性之类不出现按语言开关
    expect(await app(page, a => a.masterPropLocalizable({ type: 'number' }))).toBe(false);
  } finally {
    fixture('languages', 'off');
  }
});

// 2.4.x 执行单第 10 项：母版发布前列出使用位置（跟随 / 固定版本），改显示名称与顺序不动实例已填的值，
// 会让已填的值失效的变化要先勾选确认；固定版本的实例不受影响。已发布的属性键在母版编辑器里不能改。
test('master publish shows where it is used, keeps filled-in values and asks before invalidating them @ci', async ({ page, browser }) => {
  fixture('republish', 'Impact title');
  const seeded = JSON.parse(fixture('impact').trim().split('\n').pop());
  const form = requestForm;
  const apiCall = (action) => page.waitForResponse((r) => new URL(r.url()).pathname.endsWith('/admin/blox_template_api.php')
    && form(r.request()).get('action') === action);
  const master = () => JSON.parse(fixture('master').trim().split('\n').pop());
  const places = (summary) => Object.fromEntries(summary.documents.map((place) => [place.doc_key, [place.following, place.pinned]]));
  const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  const front = async (url) => {
    const tab = await visitor.newPage();
    try {
      await tab.goto(url);
      return await tab.locator(`[data-yk-component="${state.uuid}"]`).innerText();
    } finally {
      await tab.close();
    }
  };
  try {
    expect(await front(state.url)).toContain('First button');
    expect(await front(seeded.second_url)).toContain('Second button');

    await page.goto(`/admin/blox_editor.php?template=${state.template}`, { waitUntil: 'domcontentloaded' });
    await expect(page.getByTestId('blox-canvas')).toBeVisible();
    await page.getByTestId('blox-component-props').locator('summary').click();
    // 线上已有的键锁住，显示名称照常可改
    const keyInput = page.getByTestId('blox-master-prop-key-cta');
    await expect(keyInput).toHaveAttribute('data-locked', '1');
    await expect(keyInput).not.toBeEditable();
    await app(page, (a) => a.renameMasterProp(a.masterProps()[1], 'key', 'button_text'));
    expect(await app(page, (a) => a.masterProps().map((p) => p.key))).toEqual(['title', 'cta']);
    const label = page.getByTestId('blox-master-prop-cta').locator('input').first();
    await label.fill('Button text');
    await label.press('Tab');
    await app(page, (a) => a.moveMasterProp(1, -1));
    expect(await app(page, (a) => a.masterProps().map((p) => [p.key, p.label]))).toEqual([['cta', 'Button text'], ['title', 'Title']]);

    // 发布确认框：两处使用位置，一处跟随、一处固定；没有会失效的值，不用勾选
    let summarized = apiCall('publish_summary');
    await page.getByTestId('blox-publish-template').click();
    let summary = (await (await summarized).json()).data.summary;
    expect(places(summary)).toEqual({ [`page:${state.page}`]: [1, 0], [`page:${seeded.second}`]: [0, 1] });
    expect(summary.overrides).toEqual([]);
    expect(summary.ack).toBe('');
    const dialog = page.getByTestId('blox-publish-impact-dialog');
    await expect(dialog).toHaveAttribute('data-kind', 'component');
    await expect(dialog).toHaveAttribute('data-state', 'ready');
    await expect(page.getByTestId('blox-publish-impact-places').locator('li')).toHaveCount(2);
    await expect(page.getByTestId('blox-publish-impact-overrides-kept')).toBeVisible();
    await expect(page.getByTestId('blox-publish-impact-ack')).toBeHidden();
    // 取消：什么都不写
    await page.getByTestId('blox-publish-impact-cancel').click();
    await expect(dialog).toHaveCount(0);
    expect(master()).toEqual({ version: seeded.version, keys: ['title', 'cta'], labels: ['Title', 'Button'] });

    summarized = apiCall('publish_summary');
    await page.getByTestId('blox-publish-template').click();
    await summarized;
    let published = apiCall('publish');
    await page.getByTestId('blox-publish-impact-confirm').click();
    expect((await (await published).json()).code).toBe(0);
    await expect(dialog).toHaveCount(0);
    expect(master()).toEqual({ version: seeded.version + 1, keys: ['cta', 'title'], labels: ['Button text', 'Title'] });
    expect(await front(state.url), '改显示名称、调顺序后第一页填的值还在').toContain('First button');
    expect(await front(seeded.second_url)).toContain('Second button');

    // 删掉 cta：第一页（跟随）填的值会失效，第二页（固定版本）不算
    await app(page, (a) => a.removeMasterProp(a.masterProps().findIndex((p) => p.key === 'cta')));
    // 不经确认框直接发请求（从测试进程发，页面控制台不记这次预期中的 409）
    const editorState = await app(page, (a) => ({ blocks_data: a.documentData(), base_revision: a.baseRevision, _token: a.csrf }));
    const refused = await page.request.post('/admin/blox_template_api.php', {
      form: { action: 'publish', id: String(state.template), ...editorState },
    });
    expect(refused.status()).toBe(409);
    const direct = await refused.json();
    expect(direct.code, '不带确认的发布请求被拒绝').toBe(409);
    expect(direct.data.component_impact.overrides).toEqual([{ key: 'cta', label: 'Button text', change: 'removed', instances: 1, documents: 1 }]);
    expect(master().version, '被拒绝的发布什么都没写').toBe(seeded.version + 1);

    summarized = apiCall('publish_summary');
    await page.getByTestId('blox-publish-template').click();
    summary = (await (await summarized).json()).data.summary;
    expect(summary.ack).toMatch(/^[a-f0-9]{64}$/);
    fixture('impact', 'Edited button');
    const stale = await page.request.post('/admin/blox_template_api.php', {
      form: { action: 'publish', id: String(state.template), ...editorState, override_ack: summary.ack },
    });
    expect(stale.status()).toBe(409);
    const refreshed = (await stale.json()).data.component_impact;
    expect(refreshed.overrides).toEqual(summary.overrides);
    expect(refreshed.ack).not.toBe(summary.ack);
    expect(master().version).toBe(seeded.version + 1);
    expect(await front(state.url)).toContain('Edited button');

    // 只改母版草稿、风险清单不变：旧确认同样失效，被拒绝的请求不留下这份草稿（下面重新确认的 ack 仍等于 refreshed.ack）
    expect(editorState.blocks_data).toContain('Learn more');
    const redrafted = await page.request.post('/admin/blox_template_api.php', {
      form: {
        action: 'publish', id: String(state.template), ...editorState,
        blocks_data: editorState.blocks_data.replace('Learn more', 'Learn more today'), override_ack: refreshed.ack,
      },
    });
    expect(redrafted.status()).toBe(409);
    const redraftedImpact = (await redrafted.json()).data.component_impact;
    expect(redraftedImpact.overrides).toEqual(refreshed.overrides);
    expect(redraftedImpact.ack).not.toBe(refreshed.ack);
    expect(master().version).toBe(seeded.version + 1);

    await page.getByTestId('blox-publish-impact-cancel').click();
    summarized = apiCall('publish_summary');
    await page.getByTestId('blox-publish-template').click();
    summary = (await (await summarized).json()).data.summary;
    expect(summary.ack).toBe(refreshed.ack);
    const risk = page.getByTestId('blox-publish-impact-overrides').locator('li');
    await expect(risk).toHaveCount(1);
    await expect(risk.first()).toHaveAttribute('data-prop', 'cta');
    await expect(risk.first()).toHaveAttribute('data-change', 'removed');
    await expect(risk.first()).toContainText('Button text');
    const confirm = page.getByTestId('blox-publish-impact-confirm');
    await expect(confirm).toBeDisabled();
    await page.getByTestId('blox-publish-impact-ack').check();
    await expect(confirm).toBeEnabled();
    published = apiCall('publish');
    await confirm.click();
    const response = await published;
    expect(form(response.request()).get('override_ack')).toBe(summary.ack);
    expect((await response.json()).code).toBe(0);
    expect(master()).toEqual({ version: seeded.version + 2, keys: ['title'], labels: ['Title'] });
    const first = await front(state.url);
    expect(first, '确认发布后被删属性的值不再生效').not.toContain('Edited button');
    expect(first).toContain('Learn more');
    const second = await front(seeded.second_url);
    expect(second, '固定版本的实例保持原样').toContain('Second button');
    expect(second).toContain('Impact title');
  } finally {
    await visitor.close();
  }
});
