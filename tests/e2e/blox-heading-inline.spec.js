// 标题在画布上内联编辑：面板文本框里的换行在画布上是 <br>，内联改字不能把两行粘成一个词（参照 Bricks 2.5.1
// 「从面板切到内联时保留标题文字」）。单行标题的行为不变：多余空白照旧折叠，没改字不发修改。
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('child_process');
const path = require('path');
const { openPageEditor, frame } = require('./helpers');
const { requestForm } = require('./request-form');

const root = path.resolve(__dirname, '../..');
const fixture = (...args) => execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'heading-inline-fixture.php'), ...args], { cwd: root, encoding: 'utf8' }).trim().split('\n').pop();

let state;
test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  fixture('restore');
  state = JSON.parse(fixture('seed'));
});
test.afterAll(() => fixture('restore'));
test.beforeEach(async ({}, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'canvas inline editing baseline');
  test.setTimeout(120000);
});

const elementData = (page, id) => page.evaluate((target) => {
  const app = window.Alpine.$data(document.body);
  let found = null;
  const visit = (elements) => (elements || []).forEach((el) => {
    if (el.id === target) found = el.data;
    visit(el.data && el.data.children);
  });
  app.sections.forEach((section) => (section.columns || []).forEach((column) => visit(column.elements)));
  return JSON.parse(JSON.stringify(found));
}, id);

// 画布 iframe 用 CSS zoom 适配宽度，坐标双击会被误判遮挡：直接派发 dblclick，再在可编辑节点里打字。
async function editInline(page, id, typed, commit = 'Enter') {
  const canvas = await frame(page);
  const node = canvas.locator(`[data-yk-el-id="${id}"] :is(h2, h3)`).first();
  await expect(async () => {
    await node.dispatchEvent('dblclick');
    await expect(node).toHaveAttribute('contenteditable', 'plaintext-only', { timeout: 1000 });
  }).toPass({ timeout: 10000 });
  if (typed) {
    await node.press('Control+End');
    await page.keyboard.type(typed);
  }
  await node.press(commit);
  await expect(node).not.toHaveAttribute('contenteditable', /.+/);
}

test('inline edits keep the line breaks of multi-line headings and save them @ci', async ({ page }) => {
  await openPageEditor(page, state.page);
  const canvas = await frame(page);
  await expect(canvas.locator('[data-yk-el-id="hil-multi"] h2 br')).toHaveCount(1);

  await editInline(page, 'hil-multi', ' edited');
  expect((await elementData(page, 'hil-multi')).text).toBe('First line\nSecond line edited');
  await editInline(page, 'hil-blank', ' edited');
  expect((await elementData(page, 'hil-blank')).text).toBe('Top line\n\nBottom line edited');
  await editInline(page, 'hil-link', ' edited');
  expect((await elementData(page, 'hil-link')).text).toBe('Linked first\nLinked second edited');
  // 重绘后画布仍是两行
  await expect(canvas.locator('[data-yk-el-id="hil-multi"] h2 br')).toHaveCount(1);
  await expect(canvas.locator('[data-yk-el-id="hil-multi"] h2')).toContainText('Second line edited');

  // 单行标题：多余空白照旧折叠
  await editInline(page, 'hil-single', ' edited');
  expect((await elementData(page, 'hil-single')).text).toBe('Single spaced heading edited');

  const saved = page.waitForResponse((response) => new URL(response.url()).pathname.endsWith('/admin/blox_page_api.php')
    && requestForm(response.request()).get('action') === 'save_draft');
  await page.getByTestId('blox-save').click();
  expect((await (await saved).json()).code).toBe(0);
  expect(JSON.parse(fixture('draft', 'hil-multi')).text).toBe('First line\nSecond line edited');
  expect(JSON.parse(fixture('draft', 'hil-blank')).text).toBe('Top line\n\nBottom line edited');
  expect(JSON.parse(fixture('draft', 'hil-link'))).toMatchObject({ text: 'Linked first\nLinked second edited', url: '/contact.html' });
});

// 画布空闲：没有排队、在途或整页重建中的预览，之后的画布更新只可能来自下一次改动。
const canvasIdle = (page) => page.waitForFunction(() => {
  const client = window.Alpine.$data(document.body)._previewClient;
  return !client || (!client.timer && !client.controller && !client.rebuilding && !client.pending);
});

// 参照 Bricks 2.5.1「从面板切到内联编辑时保留标题文字」：侧栏改完立刻双击画布继续打字，两次修改都要留下。
// 不加人为等待——侧栏改动的画布重绘还没落地时就进入内联，正是会丢字的时机。
test('a sidebar edit followed at once by inline typing on the canvas keeps both edits @ci', async ({ page }) => {
  await openPageEditor(page, state.page);
  const canvas = await frame(page);
  const node = canvas.locator('[data-yk-el-id="hil-panel"] h2');
  await expect(async () => {
    await node.dispatchEvent('click');
    expect(await page.evaluate(() => (window.Alpine.$data(document.body).selEl || {}).id)).toBe('hil-panel');
  }).toPass({ timeout: 10000 });
  if (await page.getByTestId('blox-content-tab').count()) await page.getByTestId('blox-content-tab').click();
  await expect(page.getByTestId('blox-heading-text')).toHaveValue('Panel heading');
  await canvasIdle(page);

  await page.getByTestId('blox-heading-text').fill('Panel edit');
  await node.dispatchEvent('dblclick');
  await expect(node).toHaveAttribute('contenteditable', 'plaintext-only');
  await node.press('End');
  await page.keyboard.type(' plus inline');
  await node.press('Enter');
  await expect(node).not.toHaveAttribute('contenteditable', /.+/);

  await expect.poll(async () => (await elementData(page, 'hil-panel')).text).toBe('Panel edit plus inline');
  await expect(page.getByTestId('blox-heading-text')).toHaveValue('Panel edit plus inline');
  await canvasIdle(page);
  await expect(canvas.locator('[data-yk-el-id="hil-panel"] h2')).toHaveText('Panel edit plus inline');

  const saved = page.waitForResponse((response) => new URL(response.url()).pathname.endsWith('/admin/blox_page_api.php')
    && requestForm(response.request()).get('action') === 'save_draft');
  await page.getByTestId('blox-save').click();
  expect((await (await saved).json()).code).toBe(0);
  expect(JSON.parse(fixture('draft', 'hil-panel')).text).toBe('Panel edit plus inline');

  await openPageEditor(page, state.page);
  expect((await elementData(page, 'hil-panel')).text).toBe('Panel edit plus inline');
  await expect((await frame(page)).locator('[data-yk-el-id="hil-panel"] h2')).toHaveText('Panel edit plus inline');
});

// 同一时机的另一种丢字：按正常速度打字时，侧栏改动的画布重绘在内联中途落地，换掉正在编辑的节点，
// 之后打的字没有落点。内联期间画布不重绘，结束后才按最新数据补画。
test('the sidebar redraw does not replace a heading while it is being typed into on the canvas @ci', async ({ page }) => {
  await openPageEditor(page, state.page);
  const canvas = await frame(page);
  const node = canvas.locator('[data-yk-el-id="hil-single"] h2');
  await expect(async () => {
    await node.dispatchEvent('click');
    expect(await page.evaluate(() => (window.Alpine.$data(document.body).selEl || {}).id)).toBe('hil-single');
  }).toPass({ timeout: 10000 });
  if (await page.getByTestId('blox-content-tab').count()) await page.getByTestId('blox-content-tab').click();
  await canvasIdle(page);

  await page.getByTestId('blox-heading-text').fill('Typed panel heading');
  await node.dispatchEvent('dblclick');
  await expect(node).toHaveAttribute('contenteditable', 'plaintext-only');
  await node.press('End');
  await page.keyboard.type(' and more', { delay: 90 });
  await node.press('Enter');

  await expect.poll(async () => (await elementData(page, 'hil-single')).text).toBe('Typed panel heading and more');
  await canvasIdle(page);
  await expect(canvas.locator('[data-yk-el-id="hil-single"] h2')).toHaveText('Typed panel heading and more');
  const saved = page.waitForResponse((response) => new URL(response.url()).pathname.endsWith('/admin/blox_page_api.php')
    && requestForm(response.request()).get('action') === 'save_draft');
  await page.getByTestId('blox-save').click();
  expect((await (await saved).json()).code).toBe(0);
  expect(JSON.parse(fixture('draft', 'hil-single')).text).toBe('Typed panel heading and more');
});

test('entering and leaving a multi-line heading without typing changes nothing @ci', async ({ page }) => {
  await openPageEditor(page, state.page);
  const before = await elementData(page, 'hil-multi');
  const inlineEdits = [];
  await page.exposeFunction('__ykInlineEditSeen', (value) => inlineEdits.push(value));
  await page.evaluate(() => window.addEventListener('message', (event) => {
    if (event.data && event.data.ykInlineEdit) window.__ykInlineEditSeen(JSON.stringify(event.data.ykInlineEdit));
  }));
  await editInline(page, 'hil-multi', '', 'Enter');
  await editInline(page, 'hil-multi', '', 'Escape');
  expect(await elementData(page, 'hil-multi')).toEqual(before);
  expect(inlineEdits).toEqual([]);
  expect(await page.evaluate(() => window.Alpine.$data(document.body).dirty)).toBe(false);
});

// 绑定了站点字段的标题显示的是站点数据：画布上改字只会写进被绑定盖住的静态文字，所以双击改为打开设置面板。
// 只绑定链接的标题文字仍是静态的，照旧可以内联改字。
test('a heading bound to a site field opens its settings instead of inline editing @ci', async ({ page }) => {
  await openPageEditor(page, state.page);
  const canvas = await frame(page);
  const bound = canvas.locator('[data-yk-el-id="hil-bound"] h2');
  await expect(bound).toHaveText(state.siteName);
  const before = await elementData(page, 'hil-bound');
  const inlineEdits = [];
  await page.exposeFunction('__ykBoundInlineEditSeen', (value) => inlineEdits.push(value));
  await page.evaluate(() => window.addEventListener('message', (event) => {
    if (event.data && (event.data.ykInlineEdit || event.data.ykInlineSession)) {
      window.__ykBoundInlineEditSeen(JSON.stringify(event.data));
    }
  }));

  await bound.dispatchEvent('dblclick');
  await page.waitForFunction(() => window.Alpine.$data(document.body).selectedElementId() === 'hil-bound', null, { timeout: 10000 });
  await expect(bound).not.toHaveAttribute('contenteditable', /.+/);
  await expect(bound).not.toHaveClass(/yk-inline-editing/);
  await expect(bound).toHaveText(state.siteName);
  expect(await elementData(page, 'hil-bound')).toEqual(before);
  expect(inlineEdits).toEqual([]);
  expect(await page.evaluate(() => window.Alpine.$data(document.body).dirty)).toBe(false);

  await editInline(page, 'hil-urlbound', ' edited');
  expect((await elementData(page, 'hil-urlbound')).text).toBe('Link bound heading edited');
});
