// 产品详情首屏要点（2.4.0 路线图 4.5 第 6 项第二片）：关键参数（结构化参数）、最小起订量、价格区间。
// 原生详情页（中、英）与 Blox 模板（日）各语言的文字与值；卡片参数排前、截到 6 个、0 照常显示、缺值不出、完整参数表不变；
// 升级上来的老产品与已发布的老式 Blox 模板输出不变；价格显示开关与关键参数个数；询价条照常；
// 后台编辑：存草稿 → 线上不变 → 重新打开 → 私有预览 → 发布 → 历史恢复，不合法的起订量被拒。
// 询盘邮件通知在夹具里关闭，本用例不发任何邮件。
//   node tests/e2e/run-local.js tests/e2e/product-highlights.spec.js --project=desktop-1440 --project=mobile-390
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('node:child_process');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const php = process.env.PHP_BINARY || 'php';
const fixture = (...args) => execFileSync(php, [path.join(__dirname, 'product-highlights-fixture.php'), ...args.map(String)], { cwd: root, encoding: 'utf8' });
const setup = () => JSON.parse(fixture('setup'));

const KEY_ROWS = {
  'zh-CN': [['额定轴向静载荷', '1960 kN'], ['外径', '1250 mm'], ['轴向游隙', '0 mm'], ['齿型', '外齿'], ['安装孔公差', 'H8（±0.05 mm）'], ['额定倾覆力矩', '185 kN·m']],
  en: [['Static axial load rating', '1960 kN'], ['Outer diameter', '1250 mm'], ['Axial clearance', '0 mm'], ['Gear type', 'External gear'], ['Mounting hole tolerance', 'H8 (±0.05 mm)'], ['Tilting moment rating', '185 kN·m']],
  ja: [['基本静アキシアル定格荷重', '1960 kN'], ['外径', '1250 mm'], ['アキシアルすきま', '0 mm'], ['歯車形式', '外歯'], ['取付穴公差', 'H8（±0.05 mm）'], ['定格転倒モーメント', '185 kN·m']],
};
const LABELS = {
  'zh-CN': { moq: '最小起订量', range: '价格区间', key: '关键参数' },
  en: { moq: 'Minimum order', range: 'Price range', key: 'Key specifications' },
  ja: { moq: '最小発注数量', range: '価格帯', key: '主な仕様' },
};

async function visitor(browser, baseURL, info) {
  const mobile = info.project.name === 'mobile-390';
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] },
    ...(mobile ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 3 } : {}) });
  return { context, page: await context.newPage(), mobile };
}

const noHorizontalOverflow = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const keyRows = (page) => page.locator('[data-yk-product-highlights] .yk-key-specs > div').evaluateAll((rows) => rows.map((row) =>
  [row.querySelector('dt').textContent.trim(), row.querySelector('dd').textContent.trim()]));

test('key specifications, minimum order and price range on native and Blox product pages in three languages', async ({ browser, baseURL }, info) => {
  test.skip(!['desktop-1440', 'mobile-390'].includes(info.project.name), 'desktop and phone');
  test.setTimeout(150000);
  const { products } = setup();
  const { context, page, mobile } = await visitor(browser, baseURL, info);
  try {
    // 中文原生页：价格、价格区间、起订量、6 个关键参数（卡片参数排第一，0 照常显示，没有值的「重量」不出）
    await page.goto(products.zh.url);
    const block = page.locator('[data-yk-product-highlights]');
    await expect(block).toHaveCount(1);
    await expect(block.locator('[data-yk-price-range] dt')).toHaveText(LABELS['zh-CN'].range);
    await expect(block.locator('[data-yk-price-range] dd')).toHaveText('USD 120–150 / 套（FOB 上海）');
    await expect(block.locator('[data-yk-moq] dt')).toHaveText(LABELS['zh-CN'].moq);
    await expect(block.locator('[data-yk-moq] dd')).toHaveText('50套');
    await expect(block.locator('.yk-key-specs')).toHaveAttribute('aria-label', LABELS['zh-CN'].key);
    expect(await keyRows(page)).toEqual(KEY_ROWS['zh-CN']);
    await expect(page.locator('h1').locator('xpath=..').locator('.text-3xl.text-primary')).toBeVisible();   // 原有价格照常
    await expect(page.locator('text=型号').first()).toBeVisible();
    // 完整参数表不变：8 个有值的参数 + 旧规格行，包括首屏没放下的两项
    const table = page.locator('#tab-specs');
    for (const text of ['工作温度', '-20 – 70 °C', '双面密封', '额定轴向静载荷', '包装', '木箱']) await expect(table).toContainText(text);
    await expect(table).not.toContainText('重量');
    // 首屏位置：在简介与询价表单之前；桌面两列、手机一列；不横向滚动
    const order = await page.evaluate(() => {
      const block = document.querySelector('[data-yk-product-highlights]');
      const summary = [...document.querySelectorAll('div')].find((el) => el.textContent.trim() === '摘要：外齿型。');
      const form = document.getElementById('product-inquiry');
      return { beforeSummary: !!(block.compareDocumentPosition(summary) & Node.DOCUMENT_POSITION_FOLLOWING),
        beforeForm: !!(block.compareDocumentPosition(form) & Node.DOCUMENT_POSITION_FOLLOWING),
        columns: getComputedStyle(block.querySelector('.yk-key-specs')).gridTemplateColumns.split(' ').length };
    });
    expect(order).toEqual({ beforeSummary: true, beforeForm: true, columns: mobile ? 1 : 2 });
    if (!mobile) {
      const box = await block.boundingBox();
      expect(box.y + box.height, '桌面首屏能看到完整的要点').toBeLessThanOrEqual(900);
    }
    expect(await noHorizontalOverflow(page)).toBe(true);
    await block.scrollIntoViewIfNeeded();
    await page.screenshot({ path: info.outputPath(`highlights-zh-${info.project.name}.png`) });
    // 询价条照常（第一片的入口没受影响）
    await expect(page.locator('#ykInquiryBar')).toHaveCount(1);

    // 英文原生页：价格为 0 不显示价格，价格区间照出；英文标签与选项名称
    await page.goto(products.en.url);
    await expect(block.locator('[data-yk-price-range] dt')).toHaveText(LABELS.en.range);
    await expect(block.locator('[data-yk-price-range] dd')).toHaveText('USD 120–150 per set (FOB Shanghai)');
    await expect(block.locator('[data-yk-moq] dt')).toHaveText(LABELS.en.moq);
    await expect(block.locator('[data-yk-moq] dd')).toHaveText('50 sets');
    expect(await keyRows(page)).toEqual(KEY_ROWS.en);
    await expect(page.locator('h1').locator('xpath=..').locator('.text-3xl.text-primary')).toHaveCount(0);

    // 日文 Blox 模板 A：同一份输出，日文标签；没填价格区间就不出；询价条指向模板里的询价元素
    await page.goto(products.ja.url);
    await expect(page.locator('[data-yk-product-inquiry]')).toHaveCount(1);
    await expect(block).toHaveCount(1);
    await expect(block.locator('[data-yk-price-range]')).toHaveCount(0);
    await expect(block.locator('[data-yk-moq] dt')).toHaveText(LABELS.ja.moq);
    await expect(block.locator('[data-yk-moq] dd')).toHaveText('50セット');
    await expect(block.locator('.yk-key-specs')).toHaveAttribute('aria-label', LABELS.ja.key);
    expect(await keyRows(page)).toEqual(KEY_ROWS.ja);
    await expect(page.locator('#ykInquiryBar [data-yk-inquiry-jump]')).toHaveAttribute('href', '#product-inquiry');
    await expect(page.locator('#product-inquiry [name="page_lang"]')).toHaveValue('ja');
    for (const text of ['使用温度範囲', '両側シール', '梱包']) await expect(page.locator('body')).toContainText(text);
    expect(await noHorizontalOverflow(page)).toBe(true);
    await block.scrollIntoViewIfNeeded();
    await page.screenshot({ path: info.outputPath(`highlights-ja-blox-${info.project.name}.png`) });
  } finally {
    await context.close();
  }
});

test('upgraded products, published Blox layouts and the price and count settings', async ({ browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(120000);
  const { products } = setup();
  const { context, page } = await visitor(browser, baseURL, info);
  try {
    // 升级上来的老产品：只有文字规格、没有起订量 → 首屏没有新东西，型号、价格、旧规格表照旧
    await page.goto(products.legacy.url);
    await expect(page.locator('h1')).toHaveText(products.legacy.title);
    await expect(page.locator('[data-yk-product-highlights]')).toHaveCount(0);
    await expect(page.locator('body')).toContainText('HL-OLD-9');
    await expect(page.locator('h1').locator('xpath=..').locator('.text-3xl.text-primary')).toBeVisible();
    for (const text of ['外径', '600 mm', '材质', '42CrMo']) await expect(page.locator('#tab-specs')).toContainText(text);

    // 已发布的老式 Blox 模板：产品有参数与起订量，但模板里没有新元素 → 不出要点，参数元素照旧列全部参数
    await page.goto(products.old_blox.url);
    await expect(page.locator('h1')).toHaveText(products.old_blox.title);
    await expect(page.locator('[data-yk-product-highlights]')).toHaveCount(0);
    await expect(page.locator('[data-spec="e2e_outer"]')).toContainText('800 mm');
    await expect(page.locator('[data-spec="e2e_load"]')).toContainText('900 kN');

    // 关掉价格显示：价格区间跟着不出，起订量与关键参数照常
    fixture('set', 'show_price', '0');
    await page.goto(products.zh.url);
    await expect(page.locator('[data-yk-price-range]')).toHaveCount(0);
    await expect(page.locator('[data-yk-moq] dd')).toHaveText('50套');
    fixture('set', 'show_price', '1');

    // 关键参数个数：4 个；0 = 不显示（起订量仍在）；删掉设置行回到默认 6 个
    fixture('set', 'product_key_specs', '4');
    await page.goto(products.zh.url);
    expect(await keyRows(page)).toEqual(KEY_ROWS['zh-CN'].slice(0, 4));
    fixture('set', 'product_key_specs', '0');
    await page.goto(products.zh.url);
    await expect(page.locator('.yk-key-specs')).toHaveCount(0);
    await expect(page.locator('[data-yk-moq]')).toHaveCount(1);
    fixture('set', 'product_key_specs', '-');
    await page.goto(products.zh.url);
    expect(await keyRows(page)).toHaveLength(6);
  } finally {
    fixture('set', 'show_price', '1');
    fixture('set', 'product_key_specs', '-');
    await context.close();
  }
});

async function submit(page, mode) {
  const response = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/admin/product_edit.php');
  const navigation = page.waitForNavigation({ waitUntil: 'domcontentloaded' });
  await page.locator(`button[name="product_save"][value="${mode}"]`).click();
  const result = await response;
  expect((await result.json()).code).toBe(0);
  await navigation;
  if (mode === 'apply') await page.waitForURL(/\/admin\/product\.php$/);
}

test('admin edits the minimum order and price range through draft, reopen, preview, apply and restore', async ({ page, browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(150000);
  const { products } = setup();
  const id = products.zh.id;
  const { context, page: front } = await visitor(browser, baseURL, info);
  page.on('dialog', (dialog) => dialog.dismiss());
  try {
    // 产品设置：关键参数个数默认 6（没有设置行）
    await page.goto('/admin/product_setting.php');
    await expect(page.locator('label[for="product_key_specs"]')).toHaveText('产品页首屏关键参数');
    await expect(page.locator('#product_key_specs')).toHaveValue('6');

    // 编辑页显示已发布的值
    await page.goto(`/admin/product_edit.php?id=${id}`);
    const panel = page.locator('[data-testid="product-offer-panel"]');
    await expect(panel.locator('h2')).toHaveText('起订量与价格区间');
    await expect(page.locator('#offerMoq')).toHaveValue('50');
    await expect(page.locator('#offerMoqUnit')).toHaveValue('套');
    await expect(page.locator('#offerPriceRange')).toHaveValue('USD 120–150 / 套（FOB 上海）');

    // 存草稿：线上不变
    await page.locator('#offerMoq').fill('0080');
    await page.locator('#offerMoqUnit').fill('件');
    await page.locator('#offerPriceRange').fill('');
    await submit(page, 'draft');
    expect(JSON.parse(fixture('offer', id))).toEqual({ moq: '50', moq_unit: '套', price_range: 'USD 120–150 / 套（FOB 上海）' });
    await front.goto(products.zh.url);
    await expect(front.locator('[data-yk-moq] dd')).toHaveText('50套');

    // 重新打开：草稿里的值；私有预览显示草稿（价格区间清空了也不显示）
    await page.goto('/admin/product.php');
    await page.goto(`/admin/product_edit.php?id=${id}`);
    await expect(page.locator('#offerMoq')).toHaveValue('80');
    await expect(page.locator('#offerMoqUnit')).toHaveValue('件');
    await expect(page.locator('#offerPriceRange')).toHaveValue('');
    const popup = page.waitForEvent('popup');
    await page.locator('#editForm a[href*="edit_draft=1"]').click();
    const preview = await popup;
    await expect(preview.locator('[data-yk-moq] dd')).toHaveText('80件');
    await expect(preview.locator('[data-yk-price-range]')).toHaveCount(0);
    await preview.close();

    // 不合法的起订量：拒绝，什么都不改
    await page.locator('#offerMoq').fill('1,000');
    const rejected = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/admin/product_edit.php');
    await page.locator('button[name="product_save"][value="apply"]').click();
    const body = await (await rejected).json();
    expect(body.code).not.toBe(0);
    expect(body.msg).toContain('最小起订量要填大于 0 的数字');
    expect(JSON.parse(fixture('offer', id)).moq).toBe('50');

    // 发布：线上变成草稿的值；清空的价格区间被删除
    await page.locator('#offerMoq').fill('80');
    await submit(page, 'apply');
    expect(JSON.parse(fixture('offer', id))).toEqual({ moq: '80', moq_unit: '件', price_range: '' });
    await front.goto(products.zh.url);
    await expect(front.locator('[data-yk-moq] dd')).toHaveText('80件');
    await expect(front.locator('[data-yk-price-range]')).toHaveCount(0);

    // 恢复发布前的历史版本 → 草稿里是旧值 → 发布后线上回到 50 套 + 价格区间
    // 最近一条历史 = 发布前的线上版本（50 套 + 价格区间）
    const before = JSON.parse(fixture('history', id))[0];
    await page.goto(`/admin/product_edit.php?id=${id}`);
    await page.locator('details').filter({ has: page.locator('button[name="restore_revision"]') }).locator('summary').click();
    const restored = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('product_edit.php'));
    await page.locator(`button[name="restore_revision"][value="${before.id}"]`).click();
    expect((await (await restored).json()).code).toBe(0);
    await page.goto(`/admin/product_edit.php?id=${id}`);
    await expect(page.locator('#offerMoq')).toHaveValue('50');
    await expect(page.locator('#offerPriceRange')).toHaveValue('USD 120–150 / 套（FOB 上海）');
    await submit(page, 'apply');
    expect(JSON.parse(fixture('offer', id))).toEqual({ moq: '50', moq_unit: '套', price_range: 'USD 120–150 / 套（FOB 上海）' });

    // 关掉价格显示：编辑页没有价格区间输入框，保存不会清掉它
    fixture('set', 'show_price', '0');
    await page.goto(`/admin/product_edit.php?id=${id}`);
    await expect(page.locator('#offerPriceRange')).toHaveCount(0);
    await expect(page.locator('#offerMoq')).toBeVisible();
    await submit(page, 'apply');
    expect(JSON.parse(fixture('offer', id)).price_range).toBe('USD 120–150 / 套（FOB 上海）');
  } finally {
    fixture('set', 'show_price', '1');
    await context.close();
  }
});
