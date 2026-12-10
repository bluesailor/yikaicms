// 2.4.0 执行单第 03 项：面板与结构树按当前预览设备显示列的实际宽度与来源，并与画布（真实渲染）一致。
//   390 px 两列：都显示整行（来源：未设手机宽度，默认堆叠），桌面显示自己的 6/12；
//   平板堆叠：平板下整行；显式手机跨度：手机下 1/2；五列平分：1/5（不是 1/4、1/6）。
// 只在画布里加临时区块，不保存。
const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { openPageEditor, performPagePreviewUpdate, frame } = require('./helpers');

const fixtures = JSON.parse(fs.readFileSync(path.join(__dirname, '../smoke/fixtures.json'), 'utf8'));
const text = (id) => ({ id, type: 'text', data: { html: `<p>${id} 列内容</p>` } });
const columns = (prefix, spans) => spans.map((span, ci) => Object.assign(
  { id: `${prefix}_c${ci}`, elements: [text(`${prefix}_e${ci}`)] }, span === null ? {} : { span }));
const CASES = {
  halves: { id: 's03_halves', settings: {}, columns: columns('s03h', [6, 6]) },
  five: { id: 's03_five', settings: {}, columns: columns('s03f', [null, null, null, null, null]) },
  tabletStack: { id: 's03_tstack', settings: { tablet_stack: true }, columns: columns('s03t', [6, 6]) },
  mobileHalf: { id: 's03_mhalf', settings: {}, columns: columns('s03m', [{ d: 6, m: 6 }, { d: 6, m: 6 }]) },
};

test('column widths in the panel and tree follow the preview device and match the canvas @ci', async ({ page }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'desktop editor check');
  page.on('dialog', (dialog) => dialog.accept());
  await openPageEditor(page, fixtures.blox_page);
  const index = await page.evaluate((cases) => {
    const app = window.Alpine.$data(document.body);
    const base = app.sections.length;
    Object.values(cases).forEach((section) => app.sections.push(Object.assign({ type: 'section' }, JSON.parse(JSON.stringify(section)))));
    return Object.fromEntries(Object.keys(cases).map((key, offset) => [key, base + offset]));
  }, CASES);
  await performPagePreviewUpdate(page, () => page.evaluate(() => window.Alpine.$data(document.body).refreshPreview()));

  const device = async (key) => {
    await page.getByTestId(`blox-device-${key}`).click();
    await expect.poll(() => page.evaluate(() => window.Alpine.$data(document.body).previewDevice)).toBe(key);
  };
  const select = (si, ci) => page.evaluate(([s, c]) => {
    const app = window.Alpine.$data(document.body);
    app.selectSection(s, false);
    app.selectColumn(s, c, false);
  }, [si, ci]);
  const panel = page.getByTestId('blox-column-span-effective');
  const expectPanel = async (si, ci, span, source) => {
    await select(si, ci);
    await expect(panel).toHaveAttribute('data-span', String(span));
    await expect(panel).toHaveAttribute('data-source', source);
  };
  const treeSpan = (si, ci) => page.getByTestId('blox-tree-section').nth(si).getByTestId('blox-tree-column').nth(ci).getByTestId('blox-tree-column-span');
  /** 画布里这一列占所在网格的比例（真实渲染） */
  const canvasRatio = async (si, ci) => (await frame(page)).locator(`[data-yk-col="${si}.${ci}"]`).evaluate((col) => {
    const grid = col.parentElement.getBoundingClientRect();
    return col.getBoundingClientRect().width / grid.width;
  });

  // 390 px：两列都是整行，来源是「未设手机宽度，默认堆叠」
  await device('mobile');
  for (const ci of [0, 1]) {
    await expectPanel(index.halves, ci, 12, 'stack');
    await expect(treeSpan(index.halves, ci)).toHaveAttribute('data-source', 'stack');
    await expect.poll(() => canvasRatio(index.halves, ci), 'the canvas really stacks at 390 px').toBeGreaterThan(0.97);
  }
  await expect(panel).toContainText('整行');
  // 显式手机跨度：手机下各占一半
  await expectPanel(index.mobileHalf, 0, 6, 'own');
  await expect.poll(() => canvasRatio(index.mobileHalf, 0)).toBeLessThan(0.55);
  // 五列平分在手机下也是整行
  await expectPanel(index.five, 2, 12, 'stack');

  // 平板：区块设了平板堆叠 → 整行；没设的两列继承桌面 6/12
  await device('tablet');
  await expectPanel(index.tabletStack, 0, 12, 'tablet_stack');
  await expect.poll(() => canvasRatio(index.tabletStack, 0)).toBeGreaterThan(0.97);
  await expectPanel(index.halves, 0, 6, 'desktop');
  await expect.poll(() => canvasRatio(index.halves, 0)).toBeLessThan(0.55);

  // 桌面：两列显示自己的 6/12；五列平分显示 1/5，画布也确实是五等分
  await device('desktop');
  await expectPanel(index.halves, 1, 6, 'own');
  await expect(treeSpan(index.halves, 1)).toHaveText('1/2');
  for (let ci = 0; ci < 5; ci++) {
    await expectPanel(index.five, ci, 2.4, 'equal');
    await expect(treeSpan(index.five, ci)).toHaveText('1/5');
  }
  const ratios = [];
  for (let ci = 0; ci < 5; ci++) ratios.push(await canvasRatio(index.five, ci));
  for (const ratio of ratios) {
    expect(ratio).toBeGreaterThan(0.17);
    expect(ratio).toBeLessThan(0.205);
    expect(Math.abs(ratio - ratios[0])).toBeLessThan(0.005);
  }
});
