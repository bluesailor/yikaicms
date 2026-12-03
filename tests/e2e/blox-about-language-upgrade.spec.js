const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');
const { openEditor, frame, waitPreviewSettled, undo, expectClean } = require('./helpers');
const { requestForm } = require('./request-form');

const fixture = (action) => execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'about-language-fixture.php'), action], { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8' }).trim();
const languages = [
  ['zh-CN', '/', '关于企业', '为客户提供专业服务。', '品质与创新', '了解更多'],
  ['en', '/en/', 'About our company', 'Professional services for our customers.', 'Quality and innovation', 'Learn more'],
  ['ja', '/ja/', '私たちについて', 'お客様に専門的なサービスを提供します。', '品質と革新', '詳しく見る'],
];

async function publicLanguages(browser, baseURL, urls, testInfo) {
  const context = await browser.newContext({ baseURL, viewport: testInfo.project.use.viewport, storageState: { cookies: [], origins: [] } });
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', error => errors.push(String(error)));
  page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
  page.on('requestfailed', request => errors.push(`${request.failure().errorText} ${request.url()}`));
  page.on('response', response => { if (response.status() >= 400) errors.push(`${response.status()} ${response.url()}`); });
  const hash = fixture('hash');
  const phpErrors = fixture('errors');
  try {
    for (const [lang, url, title, body, caption, button] of languages) {
      expect((await page.goto(url)).status()).toBe(200);
      await expect(page.locator('html')).toHaveAttribute('lang', lang);
      await expect(page.locator('#ik-adminbar')).toHaveCount(0);
      const heading = page.getByRole('heading', { name: title, exact: true });
      await expect(heading).toBeVisible();
      await expect(page.getByText(body, { exact: true })).toBeVisible();
      await expect(page.getByText(caption, { exact: true })).toBeVisible();
      await expect(page.getByRole('link', { name: button, exact: true }).first()).toHaveAttribute('href', urls[lang].href);
      if (lang !== 'zh-CN') {
        await expect(page.getByText('为客户提供专业服务。', { exact: true })).toHaveCount(0);
      }
      await heading.scrollIntoViewIfNeeded();
      const overlay = page.locator('.yk-div-overlay').first();
      await expect(overlay).toHaveCSS('display', 'grid');
      await page.screenshot({ path: testInfo.outputPath(`about-${lang}.png`) });
      const navigation = page.waitForResponse(response => response.request().isNavigationRequest()
        && response.url() === new URL(urls[lang].destination, baseURL).href);
      await page.getByRole('link', { name: button, exact: true }).first().click();
      expect((await navigation).status()).toBe(200);
      await expect(page).toHaveURL(new URL(urls[lang].destination, baseURL).href);
      await expect(page.locator('html')).toHaveAttribute('lang', lang);
    }
    expect(fixture('hash')).toBe(hash);
    expect(fixture('errors')).toBe(phpErrors);
    expect(errors).toEqual([]);
  } finally { await context.close(); }
}

test.afterEach(() => fixture('restore'));

test('classic conversion publishes one ordinary layout with three localized contents @ci', async ({ page, browser, baseURL }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-1440', 'Conversion toolbar exercised on desktop; anonymous language matrix runs on all viewports.');
  const urls = JSON.parse(fixture('legacy'));
  await openEditor(page);
  const section = page.getByTestId('blox-tree-section').first();
  await section.locator('[data-section-drag-handle]').first().click();
  await section.locator('[data-home-column-tree$=".text"]').click();
  await page.getByTestId('blox-convert-about').click();
  await expect(page.locator('[data-testid="blox-tree-element"][data-home-block-type="about"]')).toHaveCount(0);
  await waitPreviewSettled(page);
  await expect((await frame(page)).getByRole('heading', { name: '关于企业', exact: true })).toBeVisible();
  await undo(page);
  await expect(page.locator('[data-testid="blox-tree-element"][data-home-block-type="about"]')).toHaveCount(1);
  await expectClean(page);
  await section.locator('[data-section-drag-handle]').first().click();
  await section.locator('[data-home-column-tree$=".text"]').click();
  await page.getByTestId('blox-convert-about').click();
  await expect(page.locator('[data-testid="blox-tree-element"][data-home-block-type="about"]')).toHaveCount(0);
  const saved = page.waitForResponse(response => response.url().includes('/blox_home_api.php')
    && response.request().method() === 'POST'
    && !requestForm(response.request()).has('action'));
  await page.getByTestId('blox-save').click();
  expect((await (await saved).json()).code).toBe(0);
  await expectClean(page);
  await openEditor(page);
  await expect((await frame(page)).getByRole('heading', { name: '关于企业', exact: true })).toBeVisible();
  page.on('dialog', dialog => dialog.accept());
  const published = page.waitForResponse(response => response.url().includes('/blox_home_api.php') && requestForm(response.request()).get('action') === 'publish');
  await page.getByTestId('blox-publish').click();
  expect((await (await published).json()).code).toBe(0);
  await openEditor(page);
  await expect((await frame(page)).getByRole('heading', { name: '关于企业', exact: true })).toBeVisible();
  await publicLanguages(browser, baseURL, urls, testInfo);
});

test('pre-fix published snapshot localizes without republishing or changing stored layout @ci', async ({ browser, baseURL }, testInfo) => {
  const urls = JSON.parse(fixture('converted'));
  await publicLanguages(browser, baseURL, urls, testInfo);
});

test('homepage About draft and publish isolate older Chinese and English bodies', async ({ page, browser, baseURL }, testInfo) => {
  // 编辑器的保存按钮在平板/手机上收在「更多操作」菜单里；与同目录其他编辑器语言流程一样只在桌面基线跑。
  test.skip(testInfo.project.name !== 'desktop-1440', 'editor language flows are exercised on the desktop baseline');
  test.setTimeout(90_000);
  fixture('converted');
  const publicContext = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  const visitor = await publicContext.newPage();
  const originalChinese = '为客户提供专业服务。';
  const originalEnglish = 'Professional services for our customers.';
  const newChinese = '客户补丁的中文正文';
  const newEnglish = 'Customer patch English body';
  async function publicShows(url, body, absent) {
    expect((await visitor.goto(url)).status()).toBe(200);
    await expect(visitor.getByText(body, { exact: true })).toBeVisible();
    await expect(visitor.getByText(absent, { exact: true })).toHaveCount(0);
  }
  async function openLanguage(language, body) {
    await page.goto('/admin/blox_editor.php?home=1&lang=' + language);
    await waitPreviewSettled(page);
    await expect((await frame(page)).getByText(body, { exact: true })).toBeVisible();
  }
  async function editAndSave(body) {
    await page.evaluate(value => {
      const editor = window.Alpine.$data(document.body);
      const element = editor.sections[0].columns[0].elements.find(el => el.id.endsWith('_body'));
      element.data.html = '<p class="text-lg leading-relaxed">' + value + '</p>';
    }, body);
    await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', 'dirty');
    const response = page.waitForResponse(res => res.url().includes('/blox_home_api.php')
      && res.request().method() === 'POST' && !requestForm(res.request()).has('action'));
    await page.getByTestId('blox-save').click();
    expect((await (await response).json()).code).toBe(0);
    await expectClean(page);
  }
  async function publish() {
    page.once('dialog', dialog => dialog.accept());
    const response = page.waitForResponse(res => res.url().includes('/blox_home_api.php')
      && requestForm(res.request()).get('action') === 'publish');
    await page.getByTestId('blox-publish').click();
    expect((await (await response).json()).code).toBe(0);
  }
  try {
    await openLanguage('zh-CN', originalChinese);
    await editAndSave(newChinese);
    await publicShows('/', originalChinese, newChinese);
    await publicShows('/en/', originalEnglish, newChinese);
    await openLanguage('en', originalEnglish);
    await openLanguage('zh-CN', newChinese);
    await publish();
    await publicShows('/', newChinese, originalChinese);
    await publicShows('/en/', originalEnglish, newChinese);
    await openLanguage('en', originalEnglish);
    await editAndSave(newEnglish);
    await publicShows('/', newChinese, newEnglish);
    await publicShows('/en/', originalEnglish, newEnglish);
    await openLanguage('zh-CN', newChinese);
    await openLanguage('en', newEnglish);
    await publish();
    await publicShows('/', newChinese, newEnglish);
    await publicShows('/en/', newEnglish, newChinese);
    await openLanguage('en', newEnglish);
    await page.screenshot({ path: testInfo.outputPath('english-reopened.png') });
  } finally {
    await publicContext.close();
  }
});
