const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

// 2.4.0 执行单第 02 项的样板：一套「全部语言」的产品详情模板，中、英、日三种语言的前台各看一遍。
// 数据由 product-template-sample-fixture.php 写入（三个虚构的回转支承：参数齐全 / 缺字段 / 有一项参数是 0）。
// 这里只看访客看到的页面：用的是哪套模板、产品字段、参数表、按语言的固定文案、询价入口。
//
// 会给站点加分类、产品、组件和一套已发布的模板；CI 里每个规格文件有自己的一次性站点（@ci）。本地单独跑：
//   node tests/e2e/run-local.js tests/e2e/product-template-sample.spec.js --project=desktop-1440
// 设了 S02_EVIDENCE_DIR 时，把每个页面的整页截图存到那个目录。
const root = path.resolve(__dirname, '../..');
const fixture = (action) => JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, 'product-template-sample-fixture.php'), action],
  { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }));
const LANGS = ['zh-CN', 'en', 'ja'];
let sample = null;

test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  // 同一次运行里多个视口共用一个站点：已经写过就直接读
  try { sample = fixture('state'); } catch { fixture('seed'); sample = fixture('state'); }
});

const TEXT = {
  'zh-CN': {
    complete: '四点接触球式回转支承 SB-011.25.0980', missing: '四点接触球式回转支承 SB-010.20.0600', zero: '交叉滚子回转支承 XR-110.18.0500',
    summary: '单排四点接触球结构，可同时承受轴向力、径向力和倾覆力矩。',
    specsHeading: '技术参数', detailsHeading: '产品详情', quote: '获取报价', inquiryHeading: '产品询盘', submit: '提交询盘',
    body: '内外圈采用 42CrMo 调质钢', related: '相关产品',
    specs: {
      外径: '1144 mm', 内径: '834 mm', 总高: '100 mm', 齿型: '外齿', 模数: '10 mm', 额定轴向静载荷: '1590 kN',
      额定倾覆力矩: '412.5 kN·m', 轴向游隙: '0.08 mm', 工作温度: '-30 – 70 °C', 双面密封: '是',
      安装孔公差: '外圈 h9 / 内圈 H9', 包装: '防锈油 + 木箱',
    },
    missingSpecs: ['外径', '内径', '总高', '齿型', '额定轴向静载荷', '安装孔公差'],
    zeroSpecs: { 轴向游隙: '0 mm', 双面密封: '否' },
  },
  en: {
    complete: 'Four-Point Contact Ball Slewing Bearing SB-011.25.0980', missing: 'Four-Point Contact Ball Slewing Bearing SB-010.20.0600',
    zero: 'Crossed Roller Slewing Bearing XR-110.18.0500',
    summary: 'Single-row four-point contact ball design that carries axial load, radial load and tilting moment at the same time.',
    specsHeading: 'Specifications', detailsHeading: 'Product details', quote: 'Request a quote', inquiryHeading: 'Product Inquiry', submit: 'Submit Inquiry',
    body: 'Both rings are made of quenched and tempered 42CrMo steel', related: 'Related Products',
    specs: {
      'Outer diameter': '1144 mm', 'Inner diameter': '834 mm', 'Overall height': '100 mm', 'Gear type': 'External gear', Module: '10 mm',
      'Static axial load rating': '1590 kN', 'Tilting moment rating': '412.5 kN·m', 'Axial clearance': '0.08 mm',
      'Operating temperature': '-30 – 70 °C', 'Sealed on both sides': 'Yes', 'Mounting hole tolerance': 'Outer ring h9 / inner ring H9',
      Packing: 'Anti-rust oil + wooden case',
    },
    missingSpecs: ['Outer diameter', 'Inner diameter', 'Overall height', 'Gear type', 'Static axial load rating', 'Mounting hole tolerance'],
    zeroSpecs: { 'Axial clearance': '0 mm', 'Sealed on both sides': 'No' },
  },
  ja: {
    complete: '4点接触玉旋回ベアリング SB-011.25.0980', missing: '4点接触玉旋回ベアリング SB-010.20.0600', zero: 'クロスローラー旋回ベアリング XR-110.18.0500',
    summary: '単列4点接触玉構造で、アキシアル荷重・ラジアル荷重・転倒モーメントを同時に受けられます。',
    specsHeading: '仕様', detailsHeading: '製品詳細', quote: 'お見積り依頼', inquiryHeading: '商品お問合せ', submit: '送信',
    body: '内外輪は調質した42CrMo鋼製で', related: '関連製品',
    specs: {
      外径: '1144 mm', 内径: '834 mm', 全高: '100 mm', 歯車形式: '外歯', モジュール: '10 mm', 基本静アキシアル定格荷重: '1590 kN',
      定格転倒モーメント: '412.5 kN·m', アキシアルすきま: '0.08 mm', 使用温度範囲: '-30 – 70 °C', 両側シール: 'はい',
      取付穴公差: '外輪 h9／内輪 H9', 梱包: '防錆油＋木箱',
    },
    // 日文那一行没填「取付穴公差」（按语言填写的文字参数），其余语言填了也不会借过来
    missingSpecs: ['外径', '内径', '全高', '歯車形式', '基本静アキシアル定格荷重'],
    zeroSpecs: { アキシアルすきま: '0 mm', 両側シール: 'いいえ' },
  },
};

const template = (page) => page.locator(`[data-template-id="${sample.template}"]`);
/** 参数表：名称 => 值（含单位），按页面上的顺序 */
const specs = (page) => template(page).locator('table tr').evaluateAll((rows) => Object.fromEntries(rows.map((row) => [
  row.cells[0].textContent.replace(/\s+/g, ' ').trim(), row.cells[1].textContent.replace(/\s+/g, ' ').trim(),
])));
const inquiry = (page) => template(page).locator('form[id^="blox-inquiry"]');

async function open(page, name, lang, info) {
  await page.goto(sample.urls[name][lang]);
  await expect(template(page), '用的是那一套共用模板').toHaveCount(1);
  await expect(page.locator('html')).toHaveAttribute('lang', lang);
  if (process.env.S02_EVIDENCE_DIR) {
    fs.mkdirSync(process.env.S02_EVIDENCE_DIR, { recursive: true });
    await page.screenshot({ path: path.join(process.env.S02_EVIDENCE_DIR, `${info.project.name}-${name}-${lang}.png`), fullPage: true });
  }
}

test('模板的作用域是全部语言、全部产品 @ci', () => {
  expect(sample.scope).toMatchObject({ content_type: 'product', lang: '', include: [{ kind: 'all' }], exclude: [] });
});

for (const lang of LANGS) {
  test(`参数齐全的产品：${lang} 页面的字段、参数和固定文案都是这种语言 @ci`, async ({ page, baseURL }, info) => {
    const t = TEXT[lang];
    await open(page, 'complete', lang, info);
    const tpl = template(page);

    await expect(tpl.locator('h1')).toHaveText(t.complete);
    await expect(tpl).toContainText('SB-011.25.0980');
    await expect(tpl).toContainText(t.summary);
    await expect(tpl).toContainText(t.body);
    await expect(tpl.locator('img').first()).toBeVisible();
    expect(await specs(page)).toEqual(t.specs);
    await expect(page.locator('link[rel="canonical"]')).toHaveAttribute('href', baseURL + sample.urls.complete[lang]);

    // 固定文案：母版按语言的默认值（参数标题、询价按钮）与实例上按语言的覆盖（详情标题）
    await expect(tpl.getByRole('heading', { name: t.specsHeading, exact: true })).toHaveCount(1);
    await expect(tpl.getByRole('heading', { name: t.detailsHeading, exact: true })).toHaveCount(1);
    await expect(tpl.locator(`a[href="#${sample.anchor}"]`)).toHaveText(t.quote);
    // 例外：直接写死在模板里的那一句不随语言变化，三种语言的页面上都是中文
    await expect(tpl).toContainText(sample.static_note);

    // 同分类的另一个产品：链接指向同一语言、同一分类下的那一行
    await expect(tpl).toContainText(t.related);
    await expect(tpl.locator(`a[href="${sample.urls.missing[lang]}"]`).filter({ hasText: t.missing }).first()).toBeVisible();

    // 询价入口：按钮跳到本页的询盘表单，表单带的是这一语言这一行产品
    const form = inquiry(page);
    await expect(tpl).toContainText(t.inquiryHeading);
    await expect(form.locator('button[type="submit"]')).toHaveText(t.submit);
    await expect(form.locator('input[name="_lang"]')).toHaveValue(lang);
    await expect(form.locator('input[name="product_id"]')).toHaveValue(String(sample.products.complete[lang]));
    await expect(form.locator('input[name="product_title"]')).toHaveValue(t.complete);
    await expect(form.locator('textarea[name="content"]')).toHaveValue(new RegExp(t.complete.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
    await tpl.locator(`a[href="#${sample.anchor}"]`).click();
    await expect(page).toHaveURL(new RegExp(`#${sample.anchor}$`));
    await expect(form.locator('input[name="name"]')).toBeInViewport();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), '没有横向溢出').toBe(true);
  });

  test(`缺字段的产品：${lang} 页面不留空行，只少没填的那几项 @ci`, async ({ page }, info) => {
    const t = TEXT[lang];
    await open(page, 'missing', lang, info);
    const tpl = template(page);
    await expect(tpl.locator('h1')).toHaveText(t.missing);
    await expect(tpl).not.toContainText(t.summary);
    await expect(tpl.locator('img'), '没有图片时不输出相册').toHaveCount(0);
    expect(Object.keys(await specs(page))).toEqual(t.missingSpecs);
    await expect(inquiry(page).locator('input[name="product_id"]')).toHaveValue(String(sample.products.missing[lang]));
    await expect(tpl.locator(`a[href="#${sample.anchor}"]`)).toHaveText(t.quote);
  });

  test(`参数值是 0 的产品：${lang} 页面照常显示 0 和「否」 @ci`, async ({ page }, info) => {
    const t = TEXT[lang];
    await open(page, 'zero', lang, info);
    await expect(template(page).locator('h1')).toHaveText(t.zero);
    expect(await specs(page)).toMatchObject(t.zeroSpecs);
    await expect(inquiry(page).locator('input[name="product_id"]')).toHaveValue(String(sample.products.zero[lang]));
  });
}
