/**
 * A 轨故障场景补验（R1B/R1C）：真实浏览器中的失败注入。
 *
 * - 草稿保存失败：状态落红、出现就地重试、服务器保存时间不被推进；重试成功后恢复。
 * - 登录过期（302 → 登录页）：区别于一般失败的明确提示，内容不丢。
 * - 本机恢复稿：quota / 不可用 / 超限三种失败可见、旧副本原样保留、恢复可写后回到 saved。
 */
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const { openPageEditor } = require('./helpers');
const { requestForm } = require('./request-form');

const fixtures = JSON.parse(fs.readFileSync(path.join(__dirname, '../smoke/fixtures.json'), 'utf8'));

const app = (page, fn, arg) => page.evaluate(([body, value]) => {
  const alpine = window.Alpine.$data(document.body);
  // eslint-disable-next-line no-new-func
  return new Function('app', 'arg', `return (${body})(app, arg);`)(alpine, value);
}, [fn.toString(), arg === undefined ? null : arg]);

async function editHeadingText(page, text) {
  await page.evaluate((value) => {
    const alpine = window.Alpine.$data(document.body);
    alpine.selectSection(alpine.sections.length - 1, false);
    alpine.addElement(alpine.elementLib.find(element => element.type === 'heading'));
    const section = alpine.sections[alpine.sections.length - 1];
    const column = section.columns[section.columns.length - 1];
    column.elements[column.elements.length - 1].data.text = value;
  }, text);
  await page.waitForTimeout(120);
}

test('save failure keeps the failed state, offers inline retry and never advances the server time @ci', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-1440', 'desktop-only acceptance');
  await openPageEditor(page, fixtures.blox_page);
  await editHeadingText(page, '故障场景一');

  let failNext = true;
  await page.route('**/admin/blox_page_api.php*', async (route) => {
    if (failNext && requestForm(route.request()).get('action') === 'save_draft') {
      failNext = false;
      await route.fulfill({ status: 500, contentType: 'text/plain', body: 'boom' });
      return;
    }
    await route.continue();
  });

  await page.getByTestId('blox-save').click();
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', 'failed', { timeout: 10000 });
  await expect(page.getByTestId('blox-save-retry')).toBeVisible();
  expect(await app(page, a => a.lastServerSaveAt)).toBe(0);
  // 内容仍在编辑器里
  expect(await app(page, a => JSON.stringify(a.sections).includes('故障场景一'))).toBe(true);

  // 就地重试 → 服务器成功 → 状态与时间恢复
  await page.getByTestId('blox-save-retry').click();
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', /saved|published|clean/, { timeout: 10000 });
  expect(await app(page, a => a.lastServerSaveAt)).toBeGreaterThan(0);
  await expect(page.getByTestId('blox-save-retry')).toBeHidden();
  await page.unroute('**/admin/blox_page_api.php*');
});

test('a non-JSON save failure names the HTTP status and copies diagnostics without the token or content @ci', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-1440', 'desktop-only acceptance');
  await openPageEditor(page, fixtures.blox_page);
  await editHeadingText(page, '故障场景一乙');

  // 主机拒收过大请求的真实形状：nginx 的 413 HTML 页（参照 Bricks 2.5.1 的 413、WordPress 7.2 的可复制错误）
  let rejectNext = true;
  await page.route('**/admin/blox_page_api.php*', async (route) => {
    if (rejectNext && requestForm(route.request()).get('action') === 'save_draft') {
      rejectNext = false;
      await route.fulfill({
        status: 413, contentType: 'text/html',
        body: '<html><head><title>413 Request Entity Too Large</title><style>body{color:red}</style></head><body><center><h1>413 Request Entity Too Large</h1></center><hr><center>nginx</center></body></html>',
      });
      return;
    }
    await route.continue();
  });
  await page.evaluate(() => {
    window.__copiedDiagnostics = [];
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: (text) => { window.__copiedDiagnostics.push(text); return Promise.resolve(); } } });
  });

  await page.getByTestId('blox-save').click();
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', 'failed', { timeout: 10000 });
  await expect(page.getByTestId('blox-toast')).toContainText('HTTP 413');
  const copy = page.getByTestId('blox-save-diagnostics');
  await expect(copy).toBeVisible();
  await expect(copy).toHaveText(/复制诊断信息/);
  await copy.click();
  await expect(page.getByTestId('blox-toast')).toHaveText(await app(page, a => a.uiText.copyDone));
  const copied = await page.evaluate(() => window.__copiedDiagnostics);
  expect(copied).toHaveLength(1);
  const report = copied[0];
  expect(report).toContain('Action: save');
  expect(report).toContain('HTTP status: 413');
  expect(report).toContain('Response: 413 Request Entity Too Large 413 Request Entity Too Large nginx');
  expect(report).toMatch(/Request size: \d{3,} bytes/);
  expect(report).toContain('/admin/blox_page_api.php');
  expect(report, '样式表内容不进摘录').not.toContain('color:red');
  const csrf = await app(page, a => a.csrf);
  expect(report, '不含 CSRF 令牌').not.toContain(csrf);
  expect(report, '不含文档内容').not.toContain('故障场景一乙');
  expect(await app(page, a => JSON.stringify(a.sections).includes('故障场景一乙'))).toBe(true);

  await page.getByTestId('blox-save-retry').click();
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', /saved|published|clean/, { timeout: 10000 });
  await expect(copy).toBeHidden();
  expect(await app(page, a => a.saveFailure)).toBe('');
  await page.unroute('**/admin/blox_page_api.php*');
});

// 2.4.3：带文档的请求改用 multipart（urlencoded 会把 JSON 编码成两倍以上大）；发布失败与保存失败一样留下可复制的诊断
test('a rejected publish explains itself, and document requests are not percent-encoded @ci', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-1440', 'desktop-only acceptance');
  await openPageEditor(page, fixtures.blox_page);
  await editHeadingText(page, '故障场景发布 "引号" & 100%');
  page.on('dialog', (dialog) => dialog.accept());

  let rejectNext = true;
  const sent = [];
  await page.route('**/admin/blox_page_api.php*', async (route) => {
    const request = route.request();
    const form = requestForm(request);
    if (form.has('blocks_data')) {
      sent.push({ action: form.get('action'), type: request.headers()['content-type'] || '', bytes: request.postDataBuffer().length,
        document: form.get('blocks_data') });
    }
    if (rejectNext && form.get('action') === 'publish') {
      rejectNext = false;
      await route.fulfill({ status: 413, contentType: 'text/html', body: '<html><body><h1>413 Request Entity Too Large</h1></body></html>' });
      return;
    }
    await route.continue();
  });

  const expected = await app(page, a => a.documentData());
  await page.getByTestId('blox-publish-page').click();
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', 'failed', { timeout: 10000 });
  await expect(page.getByTestId('blox-toast')).toContainText('413');
  await expect(page.getByTestId('blox-save-diagnostics')).toBeVisible();
  const report = await app(page, a => a.saveFailure);
  expect(report).toContain('Action: publish');
  expect(report).toContain('HTTP status: 413');
  expect(report).not.toContain('故障场景发布');
  expect(report).not.toContain(await app(page, a => a.csrf));

  expect(sent).toHaveLength(1);
  expect(sent[0].type).toContain('multipart/form-data');
  expect(sent[0].document, '内容逐字节不变').toBe(expected);
  expect(sent[0].bytes).toBeLessThan(Buffer.byteLength(expected, 'utf8') + 2048);

  await page.getByTestId('blox-publish-page').click();
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', /saved|published|clean/, { timeout: 15000 });
  await expect(page.getByTestId('blox-save-diagnostics')).toBeHidden();
  expect(await app(page, a => a.saveFailure)).toBe('');
  await page.unroute('**/admin/blox_page_api.php*');
});

test('session expiry (real cleared session → login redirect) is reported distinctly and the content stays put @ci', async ({ page, context }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-1440', 'desktop-only acceptance');
  await openPageEditor(page, fixtures.blox_page);
  await editHeadingText(page, '故障场景二');

  // 真实过期：清掉会话 cookie，让后台 checkLogin 自己 302 到真登录页。
  // 不再用 route.fulfill 伪造 302——Playwright 不拦截重定向的后续请求，
  // 伪造的 302 会落到真 login.php，而"仍在登录态"的会话又被弹回 index，判定必然失真。
  const cookies = await context.cookies();
  await context.clearCookies();

  await page.getByTestId('blox-save').click();
  await expect.poll(() => app(page, a => a.sessionExpired), { timeout: 10000 }).toBe(true);
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', 'failed');
  // 明确的过期提示（zh 站点文案），不是一般"保存失败"。只看保存提示（toast）：
  // 清掉会话后画布预览也会报「登录已过期」（预览横幅与错误面板），按文字找会同时命中三处。
  const expiredText = await app(page, a => a.uiText.sessionExpired);
  expect(expiredText).toContain('登录已过期');
  await expect(page.getByTestId('blox-toast')).toHaveText(expiredText);
  expect(await app(page, a => a.lastServerSaveAt)).toBe(0);
  expect(await app(page, a => JSON.stringify(a.sections).includes('故障场景二'))).toBe(true);

  // 会话恢复（放回 cookie，服务器会话仍在）后重试成功，过期标记清除
  await context.addCookies(cookies);
  await page.getByTestId('blox-save-retry').click();
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', /saved|published|clean/, { timeout: 10000 });
  expect(await app(page, a => a.sessionExpired)).toBe(false);
});

test('permission/CSRF style 403 is a plain failure with the server message, never "session expired" @ci', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-1440', 'desktop-only acceptance');
  await openPageEditor(page, fixtures.blox_page);
  await editHeadingText(page, '故障场景二乙');

  // 后台权限/CSRF 拒绝的真实形状：HTTP 403 + JSON msg（见 BloxAuthExpiredContractTest）
  let denyNext = true;
  await page.route('**/admin/blox_page_api.php*', async (route) => {
    if (denyNext && requestForm(route.request()).get('action') === 'save_draft') {
      denyNext = false;
      await route.fulfill({ status: 403, contentType: 'application/json', body: JSON.stringify({ code: 403, msg: '临时权限拒绝', data: null }) });
      return;
    }
    await route.continue();
  });

  await page.getByTestId('blox-save').click();
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', 'failed', { timeout: 10000 });
  // 服务器 msg 报出来了，且没有被误报成登录过期
  await expect(page.locator('text=临时权限拒绝')).toBeVisible();
  expect(await app(page, a => a.sessionExpired)).toBe(false);
  await expect(page.getByTestId('blox-toast')).not.toContainText('登录已过期');
  expect(await app(page, a => JSON.stringify(a.sections).includes('故障场景二乙'))).toBe(true);

  // 放行后就地重试成功
  await page.getByTestId('blox-save-retry').click();
  await expect(page.getByTestId('blox-dirty')).toHaveAttribute('data-state', /saved|published|clean/, { timeout: 10000 });
  await page.unroute('**/admin/blox_page_api.php*');
});

test('recovery quota/unavailable/toolarge are visible once and never destroy the previous copy @ci', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop-1440', 'desktop-only acceptance');
  await openPageEditor(page, fixtures.blox_page);

  // 先产生一份有效恢复稿
  await editHeadingText(page, '恢复稿基线');
  await app(page, (a) => { a.queueDraftRecovery(); a.draftRecovery().flush(); });
  const key = await app(page, a => a.recoveryKey);
  const baseline = await page.evaluate(k => window.localStorage.getItem(k), key);
  expect(baseline).toBeTruthy();
  await expect.poll(() => app(page, a => a.recoveryState)).toBe('saved');
  await expect(page.getByTestId('blox-recovery-state')).toBeHidden();

  // quota：写失败 → 指示可见、旧副本原样、待写内容保留
  await app(page, (a) => {
    const recovery = a.draftRecovery();
    recovery.storage = {
      getItem: k => window.localStorage.getItem(k),
      setItem: () => { const error = new Error('full'); error.name = 'QuotaExceededError'; throw error; },
      removeItem: k => window.localStorage.removeItem(k),
    };
  });
  await editHeadingText(page, '恢复稿失败甲');
  await app(page, (a) => { a.queueDraftRecovery(); a.draftRecovery().flush(); });
  await expect.poll(() => app(page, a => a.recoveryState)).toBe('quota');
  await expect(page.getByTestId('blox-recovery-state')).toBeVisible();
  await expect(page.getByTestId('blox-recovery-state')).toHaveAttribute('data-state', 'quota');
  expect(await page.evaluate(k => window.localStorage.getItem(k), key)).toBe(baseline);

  // 不可用：非 quota 异常
  await app(page, (a) => {
    a.draftRecovery().storage.setItem = () => { throw new Error('SecurityError'); };
  });
  await editHeadingText(page, '恢复稿失败乙');
  await app(page, (a) => { a.queueDraftRecovery(); a.draftRecovery().flush(); });
  await expect.poll(() => app(page, a => a.recoveryState)).toBe('unavailable');
  expect(await page.evaluate(k => window.localStorage.getItem(k), key)).toBe(baseline);

  // 恢复可写：同一份待写内容重试成功，指示消失
  await app(page, (a) => {
    a.draftRecovery().storage = window.localStorage;
    a.queueDraftRecovery();
    a.draftRecovery().flush();
  });
  await expect.poll(() => app(page, a => a.recoveryState)).toBe('saved');
  await expect(page.getByTestId('blox-recovery-state')).toBeHidden();
  const updated = await page.evaluate(k => window.localStorage.getItem(k), key);
  expect(updated).not.toBe(baseline);
  expect(updated).toContain('恢复稿失败乙');

  // 超限：不更新副本但可见
  await app(page, (a) => {
    a.draftRecovery().maxBytes = 1024;
    a.queueDraftRecovery();
  });
  await expect.poll(() => app(page, a => a.recoveryState)).toBe('toolarge');
  await expect(page.getByTestId('blox-recovery-state')).toHaveAttribute('data-state', 'toolarge');
  expect(await page.evaluate(k => window.localStorage.getItem(k), key)).toBe(updated);
});
