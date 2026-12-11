// 2.4.0 执行单第 03、04 项：产品详情模板的预览语言 / 样品 / 作用域一眼可见；从编辑器用选定样品与语言
// 在真实产品页打开已保存的草稿（登录态）。对照：匿名访客与没有产品编辑权限的账号都看不到草稿，正式地址
// 仍是已发布版本；预览里的询价表单只读，不会写入任何表单提交。
//
// 用第 02 项的三语言样板（product-template-sample-fixture.php），会改样板模板的草稿（结束时还原），
// CI 里每个规格文件有自己的一次性站点（@ci）。本地单独跑：
//   node tests/e2e/run-local.js tests/e2e/product-template-draft-preview.spec.js --project=desktop-1440
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('child_process');
const path = require('path');
const { waitPreviewSettled } = require('./helpers');

const root = path.resolve(__dirname, '../..');
const php = (script, ...args) => JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
  [path.join(__dirname, script), ...args.map(String)], { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }));
const fixture = (action) => php('product-template-sample-fixture.php', action);
let sample = null;
let draft = null;

test.describe.configure({ mode: 'serial' });
test.beforeAll(() => {
  try { sample = fixture('state'); } catch { fixture('seed'); sample = fixture('state'); }
  draft = fixture('draft');
});
test.afterAll(() => { if (sample) fixture('clear-draft'); });
test.beforeEach(({}, info) => test.skip(info.project.name !== 'desktop-1440', 'desktop editor check'));

const editorUrl = (lang, productId) => `/admin/blox_editor.php?template=${sample.template}&product_lang=${lang}&sample=${productId}`;
const previewUrl = (productId) => `/admin/product_template_preview.php?template=${sample.template}&product=${productId}`;

async function openTemplateEditor(page, lang, productId) {
  await page.goto(editorUrl(lang, productId));
  await waitPreviewSettled(page);
  if (await page.getByTestId('blox-recovery-dialog').isVisible().catch(() => false)) {
    await page.getByTestId('blox-recovery-discard').click();
  }
}

/** 同一页上的横幅、草稿正文（型号）与草稿标记必须指向同一个产品 */
async function expectDraftOf(front, productId, model, otherModel, lang) {
  const banner = front.getByTestId('product-template-draft-preview');
  await expect(banner).toHaveAttribute('data-product-id', String(productId));
  await expect(banner).toHaveAttribute('data-lang', lang);
  await expect(front.locator('html')).toHaveAttribute('lang', lang);
  const template = front.locator(`[data-template-id="${sample.template}"][data-template-draft="1"]`);
  await expect(template).toHaveCount(1);
  await expect(template.getByText(draft.marker, { exact: true }), 'draft marker').toHaveCount(1);
  await expect(template).toContainText(model);
  await expect(template).not.toContainText(otherModel);
  return template;
}

async function openFrontPreview(page) {
  const popup = page.waitForEvent('popup');
  await page.getByTestId('product-template-front-preview').click();
  const front = await popup;
  await front.waitForURL(/\/admin\/product_template_preview\.php\?/);
  await front.waitForLoadState('domcontentloaded');
  return front;
}

test('the toolbar shows the preview language, the sample and the template scope; switching language keeps the sample @ci', async ({ page }) => {
  await openTemplateEditor(page, 'en', sample.products.complete['zh-CN']);
  await expect(page.getByTestId('product-template-preview-language')).toHaveValue('en');
  await expect(page.getByTestId('product-template-preview'), 'the same product in English').toHaveValue(String(sample.products.complete.en));
  const scope = page.getByTestId('product-template-scope-summary');
  await expect(scope).toHaveAttribute('data-scope-lang', '');
  await expect(scope).toHaveAttribute('data-in-scope', '1');
  await expect(scope).toContainText('全部产品');
  await expect(page.getByTestId('product-template-preview-out-of-scope')).toBeHidden();
  await expect(page.getByTestId('product-template-front-preview')).toBeEnabled();

  await page.getByTestId('product-template-preview-language').selectOption('ja');
  await page.waitForURL(/product_lang=ja/);
  await waitPreviewSettled(page);
  await expect(page.getByTestId('product-template-preview-language')).toHaveValue('ja');
  await expect(page.getByTestId('product-template-preview')).toHaveValue(String(sample.products.complete.ja));

  // 示例样本没有前台页面：按钮不可用
  await page.getByTestId('product-template-preview').selectOption({ index: (await page.getByTestId('product-template-preview').locator('option').count()) - 1 });
  await expect(page.getByTestId('product-template-front-preview')).toBeDisabled();
});

test('an authorized editor sees the saved draft on the real product page in the chosen language and sample @ci', async ({ page }) => {
  const formsBefore = fixture('forms').count;
  await openTemplateEditor(page, 'ja', sample.products.complete.ja);
  const front = await openFrontPreview(page);
  const posts = [];
  front.on('request', (request) => { if (request.method() === 'POST') posts.push(request.url()); });

  expect(front.url(), 'the editor opens the sample it shows').toContain(`product=${sample.products.complete.ja}`);
  const template = await expectDraftOf(front, sample.products.complete.ja, 'SB-011.25.0980', 'XR-110.18.0500', 'ja');
  await expect(front.getByTestId('product-template-draft-preview')).toHaveAttribute('data-verdict', 'won');
  await expect(template).toContainText('1144 mm');
  await expect(template).toContainText('仕様');

  // 询价表单只读：字段禁用、表单没有提交地址；连脚本提交也只显示预览提示，不发请求、不写库
  const form = template.locator('form[id^="blox-inquiry"]');
  await expect(form).toHaveAttribute('data-yk-preview', '1');
  expect(await form.getAttribute('action')).toBeNull();
  // 模板表单自带一层 fieldset disabled，产品页的预览外层又包一层：每一层都必须是禁用的
  expect(await form.locator('fieldset').evaluateAll((sets) => sets.length > 0 && sets.every((set) => set.disabled))).toBe(true);
  await expect(form.locator('button[type="submit"]')).toBeDisabled();
  await form.evaluate((element) => element.requestSubmit());
  await front.waitForTimeout(800);
  expect(posts, 'no inquiry request leaves the preview').toEqual([]);
  expect(fixture('forms').count, 'no form submission is stored').toBe(formsBefore);

  // 换样品：型号与参数随之改变
  await page.getByTestId('product-template-preview').selectOption(String(sample.products.zero.ja));
  await waitPreviewSettled(page);
  const second = await openFrontPreview(page);
  expect(second.url()).toContain(`product=${sample.products.zero.ja}`);
  const secondTemplate = await expectDraftOf(second, sample.products.zero.ja, 'XR-110.18.0500', 'SB-011.25.0980', 'ja');
  await expect(secondTemplate.locator('table')).toContainText('0 mm');
  await second.close();

  // 地址里另带 id / slug 也带不偏：正文、草稿标记与横幅仍是校验过的样品
  const conflicting = await page.context().newPage();
  const response = await conflicting.goto(previewUrl(sample.products.complete.en) + `&id=${sample.products.zero.ja}&slug=not-the-sample`);
  expect(response.status()).toBe(200);
  await expectDraftOf(conflicting, sample.products.complete.en, 'SB-011.25.0980', 'XR-110.18.0500', 'en');
  await conflicting.close();
  await front.close();
});

test('the public page keeps the published template; visitors and accounts without product access cannot open the draft @ci', async ({ page, browser }) => {
  // 同一会话里先开过草稿预览：正式地址照样是已发布版本（预览不进整页缓存，也不改模板状态）
  const own = await page.goto(previewUrl(sample.products.complete.en));
  expect(own.status()).toBe(200);
  expect(own.headers()['cache-control']).toContain('no-store');
  await expect(page.getByText(draft.marker, { exact: true })).toHaveCount(1);

  const visitor = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  const limitedContext = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  const account = php('product-template-fixture.php', 'limited-user');
  try {
    const anon = await visitor.newPage();
    for (const lang of ['zh-CN', 'en', 'ja']) {
      const response = await anon.goto(sample.urls.complete[lang]);
      expect(response.status()).toBe(200);
      await expect(anon.locator(`[data-template-id="${sample.template}"]`), `${lang}: published template`).toHaveCount(1);
      await expect(anon.getByText(draft.marker)).toHaveCount(0);
      await expect(anon.getByTestId('product-template-draft-preview')).toHaveCount(0);
    }
    await anon.goto(previewUrl(sample.products.complete.en));
    await expect(anon, 'visitors are sent to the login page').toHaveURL(/\/admin\/login\.php/);
    await expect(anon.getByText(draft.marker)).toHaveCount(0);

    const limited = await limitedContext.newPage();
    await limited.goto('/admin/login.php');
    await limited.locator('input[name="username"]').fill(account.username);
    await limited.locator('input[name="password"]').fill(account.password);
    await Promise.all([
      limited.waitForURL((url) => !url.pathname.endsWith('/admin/login.php'), { waitUntil: 'domcontentloaded' }),
      limited.locator('button[type="submit"]').click(),
    ]);
    const refused = await limited.goto(previewUrl(sample.products.complete.en));
    expect(refused.status(), 'no product edit permission: refused').toBe(403);
    await expect(limited.getByText(draft.marker)).toHaveCount(0);
    await expect(limited.getByTestId('product-template-draft-preview')).toHaveCount(0);
    // 编辑器里也没有可用的样品，前台预览按钮不可用
    await openTemplateEditor(limited, 'en', sample.products.complete.en);
    await expect(limited.getByTestId('product-template-front-preview')).toBeDisabled();
  } finally {
    await visitor.close();
    await limitedContext.close();
    execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'product-template-fixture.php'), 'limited-user', 'remove'], { cwd: root });
  }
});
