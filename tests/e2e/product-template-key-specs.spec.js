// 2.4.0 执行单第 05 项：在第 02 项的三语言样板上，用第 04 项的登录态草稿预览验收首屏关键参数。
// 草稿在型号下面加「关键参数与起订量」元素，关键参数取 8 个（没有勾卡片显示的定义 → 按参数排序）：
//   - 参数齐全 / 缺字段 / 值为 0 三个样品 × 中英日：首屏的名称和值是这种语言、与完整参数表逐行一致；
//     缺的参数不出（日文缺「取付穴公差」就只有 5 行），0 照常显示为「0 mm」；
//   - 换样品后型号与参数跟着换；
//   - 桌面与 390 px：关键参数、完整参数表、模板里的询价按钮和常驻询价条都能到达询价表单，页面不横向滚动。
// 翻译规则（原样保留 / 只翻名称 / 翻译值）与数字符号单位变动待审由 ProductSpecTranslationTest 与
// product-spec-translation.spec.js 覆盖；本用例只在样板上验收显示。
//
// 会改样板模板的草稿与 product_key_specs 设置（结束时还原）；CI 里每个规格文件有自己的一次性站点（@ci）。本地单独跑：
//   node tests/e2e/run-local.js tests/e2e/product-template-key-specs.spec.js --project=desktop-1440 --project=mobile-390
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('child_process');
const path = require('path');

const root = path.resolve(__dirname, '../..');
const fixture = (...args) => JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'product-template-sample-fixture.php'), ...args.map(String)], { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }));
let sample = null;
let previous = null;

test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  try { sample = fixture('state'); } catch { fixture('seed'); sample = fixture('state'); }
  previous = fixture('draft-key-specs').previous;
});
test.afterAll(() => {
  if (!sample) return;
  fixture('clear-draft');
  fixture('key-specs-restore', previous === null ? '-' : previous);
});

const MODELS = { complete: 'SB-011.25.0980', missing: 'SB-010.20.0600', zero: 'XR-110.18.0500' };
// 参数定义顺序：外径 内径 总高 齿型 模数 轴向载荷 倾覆力矩 轴向游隙 工作温度 双面密封 安装孔公差
const KEY = {
  'zh-CN': {
    complete: [['外径', '1144 mm'], ['内径', '834 mm'], ['总高', '100 mm'], ['齿型', '外齿'], ['模数', '10 mm'],
      ['额定轴向静载荷', '1590 kN'], ['额定倾覆力矩', '412.5 kN·m'], ['轴向游隙', '0.08 mm']],
    missing: [['外径', '714 mm'], ['内径', '486 mm'], ['总高', '70 mm'], ['齿型', '无齿'], ['额定轴向静载荷', '620 kN'],
      ['安装孔公差', '外圈 h9 / 内圈 H9']],
    zero: [['外径', '602 mm'], ['内径', '398 mm'], ['总高', '75 mm'], ['齿型', '无齿'], ['额定轴向静载荷', '980 kN'],
      ['额定倾覆力矩', '168 kN·m'], ['轴向游隙', '0 mm'], ['工作温度', '-20 – 80 °C']],
    absent: ['模数', '额定倾覆力矩', '轴向游隙', '工作温度', '双面密封'],
  },
  en: {
    complete: [['Outer diameter', '1144 mm'], ['Inner diameter', '834 mm'], ['Overall height', '100 mm'], ['Gear type', 'External gear'],
      ['Module', '10 mm'], ['Static axial load rating', '1590 kN'], ['Tilting moment rating', '412.5 kN·m'], ['Axial clearance', '0.08 mm']],
    missing: [['Outer diameter', '714 mm'], ['Inner diameter', '486 mm'], ['Overall height', '70 mm'], ['Gear type', 'Ungeared'],
      ['Static axial load rating', '620 kN'], ['Mounting hole tolerance', 'Outer ring h9 / inner ring H9']],
    zero: [['Outer diameter', '602 mm'], ['Inner diameter', '398 mm'], ['Overall height', '75 mm'], ['Gear type', 'Ungeared'],
      ['Static axial load rating', '980 kN'], ['Tilting moment rating', '168 kN·m'], ['Axial clearance', '0 mm'], ['Operating temperature', '-20 – 80 °C']],
    absent: ['Module', 'Tilting moment rating', 'Axial clearance', 'Operating temperature', 'Sealed on both sides'],
  },
  ja: {
    complete: [['外径', '1144 mm'], ['内径', '834 mm'], ['全高', '100 mm'], ['歯車形式', '外歯'], ['モジュール', '10 mm'],
      ['基本静アキシアル定格荷重', '1590 kN'], ['定格転倒モーメント', '412.5 kN·m'], ['アキシアルすきま', '0.08 mm']],
    // 日文没填按语言填写的「取付穴公差」，也不借别的语言
    missing: [['外径', '714 mm'], ['内径', '486 mm'], ['全高', '70 mm'], ['歯車形式', '歯なし'], ['基本静アキシアル定格荷重', '620 kN']],
    zero: [['外径', '602 mm'], ['内径', '398 mm'], ['全高', '75 mm'], ['歯車形式', '歯なし'], ['基本静アキシアル定格荷重', '980 kN'],
      ['定格転倒モーメント', '168 kN·m'], ['アキシアルすきま', '0 mm'], ['使用温度範囲', '-20 – 80 °C']],
    absent: ['モジュール', '定格転倒モーメント', 'アキシアルすきま', '使用温度範囲', '両側シール', '取付穴公差'],
  },
};
const LANGS = ['zh-CN', 'en', 'ja'];

const previewUrl = (productId) => `/admin/product_template_preview.php?template=${sample.template}&product=${productId}`;
const template = (page) => page.locator(`[data-template-id="${sample.template}"][data-template-draft="1"]`);
const highlights = (page) => template(page).locator('[data-yk-product-highlights]');
const keyRows = (page) => highlights(page).locator('.yk-key-specs > div').evaluateAll((rows) => rows.map((row) => [
  row.querySelector('dt').textContent.replace(/\s+/g, ' ').trim(), row.querySelector('dd').textContent.replace(/\s+/g, ' ').trim()]));
const tableRows = (page) => template(page).locator('table tr').evaluateAll((rows) => Object.fromEntries(rows.map((row) => [
  row.cells[0].textContent.replace(/\s+/g, ' ').trim(), row.cells[1].textContent.replace(/\s+/g, ' ').trim()])));
const noHorizontalOverflow = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const inViewport = (locator) => locator.evaluate((el) => {
  const r = el.getBoundingClientRect();
  return r.top < window.innerHeight && r.bottom > 0;
});

async function openPreview(page, name, lang) {
  const productId = sample.products[name][lang];
  const response = await page.goto(previewUrl(productId));
  expect(response.status()).toBe(200);
  const banner = page.getByTestId('product-template-draft-preview');
  await expect(banner).toHaveAttribute('data-product-id', String(productId));
  await expect(banner).toHaveAttribute('data-lang', lang);
  await expect(page.locator('html')).toHaveAttribute('lang', lang);
  await expect(template(page)).toHaveCount(1);
  // 横幅、询价表单与询价条都是这个样品（模板里的上一个/下一个与相关产品会列出别的样品型号，不能拿整页比）
  await expect(template(page).locator('input[name="product_id"]').first()).toHaveValue(String(productId));
  await expect(page.locator('#ykInquiryBar .yk-inquiry-bar__model')).toHaveText(MODELS[name]);
}

for (const lang of LANGS) {
  test(`${lang}: key specifications follow the sample — complete, missing values hidden, zero shown @ci`, async ({ page }) => {
    for (const name of ['complete', 'missing', 'zero']) {
      await openPreview(page, name, lang);
      await expect(highlights(page)).toHaveCount(1);
      const rows = await keyRows(page);
      expect(rows, `${name} ${lang}`).toEqual(KEY[lang][name]);
      // 首屏与完整参数表是同一份数据：每一行在参数表里名称和值都一样
      const table = await tableRows(page);
      for (const [label, value] of rows) expect(table[label], `${name} ${lang} ${label}`).toBe(value);
      if (name === 'missing') {
        const labels = rows.map(([label]) => label);
        for (const label of KEY[lang].absent) expect(labels, `${lang} ${label} 没填就不出`).not.toContain(label);
      }
      if (name === 'zero') {
        const zero = highlights(page).locator('.yk-key-specs > div').filter({ hasText: KEY[lang].zero[6][0] });
        await expect(zero.locator('dd')).toHaveText('0 mm');
        await expect(zero).toBeVisible();
      }
    }
  });
}

test('specifications and the inquiry form are reachable on desktop and at 390 px @ci', async ({ page }, info) => {
  const mobile = info.project.name === 'mobile-390';
  if (mobile) expect(page.viewportSize().width).toBe(390);
  for (const lang of LANGS) {
    await openPreview(page, 'zero', lang);
    expect(await noHorizontalOverflow(page), `${lang} 不横向滚动`).toBe(true);

    // 关键参数在型号下面、询价表单前面；桌面两列、手机一列
    const layout = await page.evaluate((id) => {
      const root = document.querySelector(`[data-template-id="${id}"][data-template-draft="1"]`);
      const block = root.querySelector('[data-yk-product-highlights]');
      const form = document.getElementById('product-inquiry');
      const first = block.querySelector('.yk-key-specs > div');
      const cols = getComputedStyle(block.querySelector('.yk-key-specs')).gridTemplateColumns.split(' ').length;
      return { beforeForm: !!(block.compareDocumentPosition(form) & Node.DOCUMENT_POSITION_FOLLOWING),
        fits: first.getBoundingClientRect().right <= window.innerWidth + 1, cols };
    }, sample.template);
    expect(layout, lang).toEqual({ beforeForm: true, fits: true, cols: mobile ? 1 : 2 });
    await highlights(page).scrollIntoViewIfNeeded();
    await expect(highlights(page)).toBeVisible();
    const table = template(page).locator('table').first();
    await table.scrollIntoViewIfNeeded();
    await expect(table).toBeVisible();

    // 模板里的询价按钮跳到询价区（预览里表单只读）
    await page.evaluate(() => window.scrollTo(0, 0));
    await template(page).locator(`a[href="#${sample.anchor}"]`).first().click();
    await expect(page).toHaveURL(new RegExp(`#${sample.anchor}$`));
    await expect.poll(() => inViewport(page.locator('#product-inquiry')), `${lang} 询价表单进入视口`).toBe(true);
    await expect(page.locator('#product-inquiry form[data-yk-preview="1"]')).toHaveCount(1);

    // 常驻询价条：带当前产品，点了也到询价表单
    await page.evaluate(() => window.scrollTo(0, 0));
    const bar = page.locator('#ykInquiryBar');
    await expect(bar).toHaveAttribute('data-yk-inquiry-bar', String(sample.products.zero[lang]));
    await expect(bar.locator('.yk-inquiry-bar__model')).toHaveText(MODELS.zero);
    const jump = bar.locator('[data-yk-inquiry-jump]');
    await expect(jump).toBeVisible();
    const box = await jump.boundingBox();
    expect(box.x + box.width, `${lang} 询价按钮在屏幕内`).toBeLessThanOrEqual(page.viewportSize().width + 1);
    expect(box.height, `${lang} 触控高度`).toBeGreaterThanOrEqual(44);
    await jump.click();
    await expect.poll(() => inViewport(page.locator('#product-inquiry')), `${lang} 询价条到询价表单`).toBe(true);
  }
});

test('the public product page keeps the published template without the draft key specifications @ci', async ({ browser, baseURL }) => {
  const guest = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const page = await guest.newPage();
    for (const lang of LANGS) {
      await page.goto(sample.urls.zero[lang]);
      const published = page.locator(`[data-template-id="${sample.template}"]`);
      await expect(published).toHaveCount(1);
      await expect(published).not.toHaveAttribute('data-template-draft', '1');
      await expect(published.locator('[data-yk-product-highlights]'), `${lang} 草稿里的关键参数不上线`).toHaveCount(0);
      await expect(page.getByTestId('product-template-draft-preview')).toHaveCount(0);
    }
  } finally {
    await guest.close();
  }
});
