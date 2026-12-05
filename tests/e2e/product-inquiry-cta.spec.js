// 产品卡片询价按钮与产品详情常驻询价条（2.4.0 路线图 4.5 第 6 项第一片）：
// 日文列表卡片 → 日文详情页询价表单（键盘可达、焦点落在第一个字段），提交的询盘带对的产品与页面语言；
// 询价条在桌面与 390 宽手机上可用、文字随语言、没填联系方式的老站只显示询价按钮；
// Blox 详情模板有 / 没有询价元素；开关与表单模板停用后不出现；Blox 产品目录三种卡片不嵌套链接。
// 询盘邮件通知在夹具里关闭，本用例不发任何邮件。
//   node tests/e2e/run-local.js tests/e2e/product-inquiry-cta.spec.js --project=desktop-1440 --project=mobile-390
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('node:child_process');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const php = process.env.PHP_BINARY || 'php';
const run = (file, ...args) => execFileSync(php, [path.join(__dirname, file), ...args.map(String)], { cwd: root, encoding: 'utf8' });
const fixture = (...args) => run('product-inquiry-cta-fixture.php', ...args);
const routes = (lang) => JSON.parse(run('theme-site-baseline-fixture.php', 'manifest', lang));
const routeOf = (lang, kind) => routes(lang).find((route) => route.kind === kind).url;
const LABELS = { 'zh-CN': '立即询价', en: 'Inquire now', ja: '今すぐ問い合わせ' };

/** 访客上下文（不带后台登录）；手机项目按真机参数：390 宽、触屏、移动端 UA 行为 */
async function visitor(browser, baseURL, info) {
  const mobile = info.project.name === 'mobile-390';
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] },
    ...(mobile ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 3 } : {}) });
  return { context, page: await context.newPage(), mobile };
}

async function withFixture(body) {
  const setup = JSON.parse(fixture('setup'));
  try {
    await body(setup);
  } finally {
    fixture('restore');
  }
}

const noHorizontalOverflow = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

test('Japanese card inquiry opens the localized product form with the right product and page language', async ({ browser, baseURL }, info) => {
  test.skip(!['desktop-1440', 'mobile-390'].includes(info.project.name), 'desktop and phone');
  test.setTimeout(150000);
  await withFixture(async () => {
    const { context, page, mobile } = await visitor(browser, baseURL, info);
    try {
      await page.goto(routeOf('ja', 'product'));
      const action = page.locator('[data-yk-card-inquiry]').first();
      await expect(action).toBeVisible();
      await expect(action).toHaveText('問い合わせ');
      expect(await page.locator('a a').count(), '询价按钮不能嵌在卡片链接里').toBe(0);
      const card = action.locator('xpath=..');
      const cardLink = card.locator('a.yk-card-link');
      const cardHref = await cardLink.getAttribute('href');
      const cardTitle = (await cardLink.locator('h2').innerText()).trim();
      expect(new URL(cardHref, baseURL).pathname, '日文卡片指向日文详情页').toMatch(/^\/ja\//);
      await expect(action).toHaveAttribute('href', `${cardHref}#product-inquiry`);
      await expect(action).toHaveAccessibleName(new RegExp(cardTitle.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
      const box = await action.boundingBox();
      expect(box.height, '触控目标至少 44px').toBeGreaterThanOrEqual(44);
      expect(await noHorizontalOverflow(page)).toBe(true);
      await action.scrollIntoViewIfNeeded();
      await page.screenshot({ path: info.outputPath(`list-${info.project.name}.png`) });
      const productId = Number(await action.getAttribute('data-yk-card-inquiry'));

      // 键盘：卡片链接之后紧跟询价按钮，回车进入详情页并把焦点放进询价表单
      await cardLink.focus();
      await page.keyboard.press('Tab');
      await expect(action).toBeFocused();
      await page.keyboard.press('Enter');
      await page.waitForURL((url) => url.hash === '#product-inquiry' && url.pathname === new URL(cardHref, baseURL).pathname);
      const form = page.locator('#product-inquiry form');
      await expect(form.locator('[name="name"]')).toBeFocused();
      await expect(page.locator('#product-inquiry')).toBeInViewport();
      await expect(form.locator('[name="product_id"]')).toHaveValue(String(productId));
      await expect(form.locator('[name="page_lang"]')).toHaveValue('ja');

      // 询价条：没填联系方式的站只有询价按钮；文字是日文；表单在屏幕上时收起且不能被键盘选中
      const bar = page.locator('#ykInquiryBar');
      await expect(bar).toHaveAttribute('data-yk-inquiry-bar', String(productId));
      await expect(bar).toHaveAttribute('aria-label', '製品のお問い合わせ');
      await expect(bar.locator('[data-yk-inquiry-bar-phone], [data-yk-inquiry-bar-email]')).toHaveCount(0);
      await expect(bar).toHaveAttribute('data-state', 'hidden');
      expect(await bar.evaluate((node) => node.inert)).toBe(true);
      await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
      await expect(bar).toHaveAttribute('data-state', 'shown');
      await expect(bar).toBeInViewport();
      await expect(bar.locator('.yk-inquiry-bar__title')).toHaveText(cardTitle);
      const cta = bar.locator('[data-yk-inquiry-jump]');
      await expect(cta).toHaveText('今すぐ問い合わせ');
      const ctaBox = await cta.boundingBox();
      expect(ctaBox.height).toBeGreaterThanOrEqual(44);
      expect(ctaBox.x + ctaBox.width).toBeLessThanOrEqual(page.viewportSize().width);
      expect(await noHorizontalOverflow(page)).toBe(true);
      await page.screenshot({ path: info.outputPath(`bar-${info.project.name}.png`) });
      await cta.focus();
      await page.keyboard.press('Enter');
      await expect(form.locator('[name="name"]')).toBeFocused();
      await expect(bar).toHaveAttribute('data-state', 'hidden');

      // 从卡片进来的表单照常提交：询盘记到这款日文产品、页面语言 ja
      const marker = `E2E card inquiry ${info.project.name} ${Date.now()}`;
      await form.locator('[name="name"]').fill(marker);
      await form.locator('[name="phone"]').fill('+81 3 1234 5678');
      await form.locator('[name="email"]').fill('buyer@example.invalid');
      await form.locator('[name="content"]').fill('カードから見積もり依頼');
      await expect.poll(async () => Date.now() / 1000 - Number(await form.locator('[name="form_ts"]').inputValue())).toBeGreaterThanOrEqual(2);
      await form.locator('button[type="submit"]').click();
      await expect.poll(() => JSON.parse(fixture('state', marker)).row, { timeout: 20000 }).not.toBeNull();
      const saved = JSON.parse(fixture('state', marker)).row;
      expect(saved.product_id).toBe(productId);
      expect(saved.product_title).toBe(cardTitle);
      expect(saved.attribution).toMatchObject({ lang: 'ja', lang_source: 'page' });

      if (mobile) {
        // 手机：表单在首屏下方，刚打开详情页时询价条就在底部
        await page.goto(cardHref);
        await expect(bar).toHaveAttribute('data-state', 'shown');
        await expect(bar).toBeInViewport();
        expect(await noHorizontalOverflow(page)).toBe(true);
      }
    } finally {
      await context.close();
    }
  });
});

test('the bar shows configured contact methods with accessible names and stays usable on a phone', async ({ browser, baseURL }, info) => {
  test.skip(!['desktop-1440', 'mobile-390'].includes(info.project.name), 'desktop and phone');
  test.setTimeout(90000);
  await withFixture(async (setup) => {
    fixture('contacts');
    const { context, page, mobile } = await visitor(browser, baseURL, info);
    try {
      const product = setup.products[0];
      await page.goto(product.url);
      await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
      const bar = page.locator('#ykInquiryBar');
      await expect(bar).toHaveAttribute('data-state', 'shown');
      await expect(bar.locator('.yk-inquiry-bar__model')).toHaveText('YKS-JA-500');
      const phone = bar.locator('[data-yk-inquiry-bar-phone]');
      const email = bar.locator('[data-yk-inquiry-bar-email]');
      await expect(phone).toHaveAttribute('href', 'tel:+81312345678');
      await expect(phone).toHaveAccessibleName('+81 3-1234-5678 に電話');
      await expect(email).toHaveAttribute('href', 'mailto:sales@example.invalid');
      await expect(email).toHaveAccessibleName('sales@example.invalid にメール');
      for (const link of [phone, email, bar.locator('[data-yk-inquiry-jump]')]) {
        const box = await link.boundingBox();
        expect(box.height).toBeGreaterThanOrEqual(44);
        expect(box.width).toBeGreaterThanOrEqual(44);
        expect(box.x + box.width).toBeLessThanOrEqual(page.viewportSize().width);
      }
      if (mobile) {
        // 窄屏只留图标，文字仍给读屏
        expect((await phone.boundingBox()).width).toBeLessThan(60);
      } else {
        await expect(phone).toContainText('+81 3-1234-5678');
      }
      expect(await noHorizontalOverflow(page)).toBe(true);
      await page.screenshot({ path: info.outputPath(`bar-contacts-${info.project.name}.png`) });
    } finally {
      await context.close();
    }
  });
});

test('Blox product templates: the bar targets the Blox inquiry element and is absent without one', async ({ browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(90000);
  await withFixture(async (setup) => {
    const { context, page } = await visitor(browser, baseURL, info);
    try {
      const [, withInquiry, withoutInquiry] = setup.products;
      await page.setViewportSize({ width: 1440, height: 520 });   // 样板模板很短：矮一点的窗口里页首看不到表单
      await page.goto(withInquiry.url);
      await expect(page.locator('.yk-blox-product-detail')).toHaveCount(1);
      const target = page.locator('#product-inquiry');
      await expect(target).toHaveAttribute('data-yk-product-inquiry', String(withInquiry.id));
      await expect(target.locator('[name="product_id"]')).toHaveValue(String(withInquiry.id));
      await expect(target.locator('[name="page_lang"]')).toHaveValue('ja');
      // 询价元素在模板最后一段：页首看不到表单，询价条应当出现
      const bar = page.locator('#ykInquiryBar');
      await expect(bar).toHaveAttribute('data-yk-inquiry-bar', String(withInquiry.id));
      await page.evaluate(() => window.scrollTo(0, 0));
      await expect(target).not.toBeInViewport({ ratio: 0.15 });
      await expect(bar).toHaveAttribute('data-state', 'shown');
      await bar.locator('[data-yk-inquiry-jump]').click();
      await expect(target.locator('[name="name"]')).toBeFocused();

      await page.goto(withoutInquiry.url);
      await expect(page.locator('.yk-blox-product-detail')).toHaveCount(1);
      await expect(page.locator('#ykInquiryBar')).toHaveCount(0);
      await expect(page.locator('#product-inquiry')).toHaveCount(0);
    } finally {
      await context.close();
    }
  });
});

test('switches and a disabled inquiry form remove the entry points cleanly; the admin toggles save', async ({ page, browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(120000);
  await withFixture(async (setup) => {
    const listUrl = routeOf('ja', 'product');
    const product = setup.products[0];
    const { context, page: front } = await visitor(browser, baseURL, info);
    try {
      // 后台产品设置：两个开关默认开（升级上来的站没有设置行），关掉卡片按钮并保存
      await page.goto('/admin/product_setting.php');
      const cardToggle = page.locator('#product_card_inquiry');
      const barToggle = page.locator('#product_inquiry_bar');
      await expect(cardToggle).toBeChecked();
      await expect(barToggle).toBeChecked();
      await expect(page.locator('label[for="product_card_inquiry"]')).toHaveText('产品卡片显示询价按钮');
      await cardToggle.setChecked(false, { force: true });
      const saved = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname === '/admin/product_setting.php');
      await page.locator('#settingForm button[type="submit"]').click();
      expect((await saved).ok()).toBe(true);

      await front.goto(listUrl);
      await expect(front.locator('[data-yk-card-inquiry]')).toHaveCount(0);
      await expect(front.locator('.yk-card-with-inquiry')).toHaveCount(0);
      await expect(front.locator('a.group').first()).toBeVisible();
      await front.goto(product.url);
      await expect(front.locator('#ykInquiryBar')).toHaveCount(1);

      // 询价条关掉：没有条，但带锚点进来仍把焦点放进表单
      fixture('toggles', 1, 0);
      await front.goto(listUrl);   // 先离开详情页：同一地址只换锚点不会重新加载
      await front.goto(`${product.url}#product-inquiry`);
      await expect(front.locator('#ykInquiryBar')).toHaveCount(0);
      await expect(front.locator('#product-inquiry form [name="name"]')).toBeFocused();

      // 询价表单模板停用：卡片按钮、询价条、锚点都没有，页面照常
      fixture('toggles', 1, 1);
      fixture('form', 0);
      await front.goto(listUrl);
      await expect(front.locator('[data-yk-card-inquiry]')).toHaveCount(0);
      await front.goto(product.url);
      await expect(front.locator('h1')).toBeVisible();
      await expect(front.locator('#ykInquiryBar')).toHaveCount(0);
      await expect(front.locator('#product-inquiry')).toHaveCount(0);
    } finally {
      await context.close();
    }
  });
});

test('labels follow the page language and Blox catalog cards keep the action outside the card link', async ({ browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(90000);
  await withFixture(async () => {
    const { context, page } = await visitor(browser, baseURL, info);
    try {
      for (const lang of ['zh-CN', 'en', 'ja']) {
        await page.goto(routeOf(lang, 'product-detail'));
        await expect(page.locator('#ykInquiryBar [data-yk-inquiry-jump]'), lang).toHaveText(LABELS[lang]);
        await expect(page.locator('#product-inquiry [name="page_lang"]'), lang).toHaveValue(lang);
      }

      const { cards, url } = JSON.parse(fixture('catalog-cards'));
      for (const style of ['card', 'media', 'featured']) {
        await page.setContent(`<main>${cards[style]}</main>`);
        const action = page.locator('[data-yk-card-inquiry]');
        await expect(action, style).toHaveCount(1);
        await expect(action, style).toHaveAttribute('href', `${url}#product-inquiry`);
        expect(await page.locator('a a').count(), style).toBe(0);
        await expect(page.locator('.yk-card-with-inquiry > a.yk-card-link'), style).toHaveAttribute('href', url);
      }
      await page.setContent(`<main>${cards['case-partial']}</main>`);
      await expect(page.locator('[data-yk-card-inquiry]'), '案例卡片不加询价').toHaveCount(0);
      await expect(page.locator('.yk-card-with-inquiry')).toHaveCount(0);
    } finally {
      await context.close();
    }
  });
});
