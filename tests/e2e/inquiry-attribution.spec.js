// 询盘来源与通知结果（2.4.0 路线图 4.5 第 5 项）：
// 日文产品页提交询盘 → 后台同一条询盘上看到产品、页面语言、通知邮件失败 → 重新发送后同一条显示成功；
// 历史询盘显示未知且照常可处理；无关邮件、无询盘权限的账号都碰不到。
// 邮件只发到本用例自己起的本地假 SMTP（127.0.0.1，先拒收、后接收），不连任何外部服务器。
const { test, expect } = require('./site-diagnostics');
const { execFileSync } = require('node:child_process');
const crypto = require('node:crypto');
const net = require('node:net');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const php = process.env.PHP_BINARY || 'php';
const accountPassword = 'Inq@' + crypto.randomBytes(9).toString('hex');
const run = (file, ...args) => execFileSync(php, [path.join(__dirname, file), ...args.map(String)],
  { cwd: root, encoding: 'utf8', env: { ...process.env, E2E_ACCOUNT_PASSWORD: accountPassword } });
const fixture = (...args) => run('inquiry-attribution-fixture.php', ...args);
const csrf = (page) => page.locator('meta[name="csrf-token"]').getAttribute('content');

/** 本地假 SMTP：mode = reject 时在密码一步回 535；accept 时收下并记下收件人与解码后的标题。 */
function smtpSink() {
  const sink = { mode: 'reject', rejected: 0, messages: [] };
  sink.server = net.createServer((socket) => {
    let buffer = '';
    let state = 'command';
    let rcpt = '';
    let data = [];
    socket.setEncoding('latin1');
    socket.on('error', () => {});
    socket.write('220 e2e-local-sink ESMTP\r\n');
    socket.on('data', (chunk) => {
      buffer += chunk;
      for (let index = buffer.indexOf('\r\n'); index >= 0; index = buffer.indexOf('\r\n')) {
        const line = buffer.slice(0, index);
        buffer = buffer.slice(index + 2);
        if (state === 'data') {
          if (line === '.') {
            state = 'command';
            const encoded = (data.join('\n').match(/^Subject: =\?UTF-8\?B\?([^?]*)\?=/m) || [])[1] || '';
            sink.messages.push({ rcpt, subject: Buffer.from(encoded, 'base64').toString('utf8') });
            data = [];
            socket.write('250 2.0.0 queued\r\n');
          } else {
            data.push(line);
          }
          continue;
        }
        if (state === 'user') { state = 'pass'; socket.write('334 UGFzc3dvcmQ6\r\n'); continue; }
        if (state === 'pass') {
          state = 'command';
          if (sink.mode === 'reject') { sink.rejected++; socket.end('535 5.7.8 e2e sink rejects this attempt\r\n'); }
          else socket.write('235 2.7.0 accepted\r\n');
          continue;
        }
        const verb = line.slice(0, 4).toUpperCase();
        if (verb === 'EHLO' || verb === 'HELO') socket.write('250-e2e-local-sink\r\n250 AUTH LOGIN\r\n');
        else if (line.toUpperCase() === 'AUTH LOGIN') { state = 'user'; socket.write('334 VXNlcm5hbWU6\r\n'); }
        else if (verb === 'MAIL') socket.write('250 ok\r\n');
        else if (verb === 'RCPT') { rcpt = (line.match(/<([^>]*)>/) || [])[1] || ''; socket.write('250 ok\r\n'); }
        else if (verb === 'DATA') { state = 'data'; socket.write('354 go ahead\r\n'); }
        else if (verb === 'QUIT') socket.end('221 bye\r\n');
        else socket.write('500 unknown\r\n');
      }
    });
  });
  return new Promise((resolve) => sink.server.listen(0, '127.0.0.1', () => { sink.port = sink.server.address().port; resolve(sink); }));
}

async function login(browser, baseURL, username) {
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  const page = await context.newPage();
  await page.goto('/admin/login.php');
  await page.locator('input[name="username"]').fill(username);
  await page.locator('input[name="password"]').fill(accountPassword);
  await page.locator('button[type="submit"]').click();
  await page.waitForURL((url) => !url.pathname.endsWith('/admin/login.php'), { waitUntil: 'domcontentloaded', timeout: 15000 });
  return { context, page };
}

test('a Japanese product inquiry keeps its page language and notification outcome; retry updates the same inquiry', async ({ page, browser, baseURL }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');
  test.setTimeout(180000);
  const sink = await smtpSink();
  const setup = JSON.parse(fixture('setup', sink.port));
  const marker = `E2E inquiry ${Date.now()}`;
  const state = () => JSON.parse(fixture('state', marker));
  try {
    // 访客：打开日文产品页，提交询盘
    const routes = JSON.parse(run('theme-site-baseline-fixture.php', 'manifest', 'ja'));
    const productUrl = routes.find((route) => route.kind === 'product-detail').url;
    const visitor = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
    const front = await visitor.newPage();
    await front.goto(productUrl);
    const form = front.locator('#inquiryForm');
    await expect(form.locator('[name="page_lang"]'), '页面语言随表单签发').toHaveValue('ja');
    await form.locator('[name="name"]').fill(marker);
    await form.locator('[name="phone"]').fill('+81 3 1234 5678');
    await form.locator('[name="email"]').fill('buyer@example.invalid');
    await form.locator('[name="content"]').fill('YKS-011.25.500 の見積もりをお願いします');
    await expect.poll(async () => Date.now() / 1000 - Number(await form.locator('[name="form_ts"]').inputValue())).toBeGreaterThanOrEqual(2);
    const payload = await form.evaluate((node) => Object.fromEntries(new FormData(node)));
    // 篡改页面语言：签名对不上，整笔拒收
    const tampered = await visitor.request.post('/form_submit.php?_lang=ja', { form: { ...payload, page_lang: 'en' } });
    expect((await tampered.json()).code).toBe(1);
    const submitting = front.waitForResponse((r) => new URL(r.url()).pathname === '/form_submit.php');
    await form.locator('[type="submit"]').click();
    expect((await (await submitting).json()).code).toBe(0);
    await visitor.close();

    let saved = state();
    expect(saved.rows).toHaveLength(1);
    const [row] = saved.rows;
    expect(row.product_id).toBe(Number(payload.product_id));
    expect(row.product.lang, '询盘挂在日文产品行上').toBe('ja');
    expect(row.product_title).toBe(row.product.title);
    expect(row.extra._yk_inquiry.lang).toBe('ja');
    expect(row.extra._yk_inquiry.lang_source).toBe('page');
    expect(row.extra._yk_inquiry.mail.status).toBe('failed');
    expect(row.log).toMatchObject({ status: 'failed', attempts: 1, to_email: 'sales@example.invalid' });
    expect(row.log.error).toContain('535');
    expect(sink.rejected).toBe(1);
    expect(sink.messages).toEqual([]);
    const logsAfterSubmit = saved.logs;

    // 后台（超级管理员）：同一条询盘上看到产品、语言、失败与原因
    const viewUrl = `/admin/form.php?view=${row.id}`;
    await page.goto(viewUrl);
    const detail = page.locator('#detailContent');
    await expect(detail.getByRole('link', { name: row.product_title, exact: true })).toBeVisible();
    await expect(detail.getByTestId('inquiry-page-lang')).toHaveAttribute('data-lang', 'ja');
    await expect(detail.getByTestId('inquiry-page-lang')).toContainText('日本語 (ja)');
    await expect(detail.getByTestId('inquiry-notify')).toHaveAttribute('data-state', 'failed');
    await expect(detail.getByTestId('inquiry-notify')).toContainText('535');
    await expect(page.locator(`tr:has(input[name="ids[]"][value="${row.id}"]) [data-testid="inquiry-lang-badge"]`)).toHaveText('ja');
    await info.attach('inquiry-failed', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });

    // 跟进：改状态与备注
    await page.locator('#statusForm select[name="status"]').selectOption('2');
    await page.locator('#statusForm input[name="note"]').fill('E2E called the buyer');
    const updating = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/admin/form.php'));
    await page.locator('#statusForm button[type="submit"]').click();
    expect((await (await updating).json()).code).toBe(0);

    // 只有询盘权限的销售：看得到失败与「重新发送」，看不到 SMTP 报错
    const sales = await login(browser, baseURL, setup.accounts.sales);
    await sales.page.goto(viewUrl);
    const salesNotify = sales.page.locator('#detailContent').getByTestId('inquiry-notify');
    await expect(salesNotify).toHaveAttribute('data-state', 'failed');
    await expect(salesNotify.getByTestId('inquiry-notify-retry')).toBeVisible();
    await expect(salesNotify).not.toContainText('535');
    await sales.context.close();

    // 没有询盘权限的账号：页面与重试都被拒，日志不动
    const editor = await login(browser, baseURL, setup.accounts.editor);
    await editor.page.goto('/admin/form.php');
    await expect(editor.page.locator('#detailModal')).toHaveCount(0);
    await editor.page.goto('/admin/index.php');
    const denied = await editor.page.request.post('/admin/form.php', {
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      form: { action: 'retry_notify', id: String(row.id), _token: await csrf(editor.page) },
    });
    expect(denied.status()).toBe(403);
    await editor.context.close();
    saved = state();
    expect(saved.rows[0].log).toMatchObject({ status: 'failed', attempts: 1 });
    expect(sink.rejected).toBe(1);

    // 假 SMTP 改为接收；超级管理员在同一条询盘上重新发送
    sink.mode = 'accept';
    await page.goto(viewUrl);
    const retrying = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/admin/form.php'));
    await page.locator('#detailContent').getByTestId('inquiry-notify-retry').click();
    expect((await (await retrying).json()).code).toBe(0);
    await page.waitForURL((url) => url.searchParams.get('view') === String(row.id));
    await expect(page.locator('#detailContent').getByTestId('inquiry-notify')).toHaveAttribute('data-state', 'sent');
    await expect(page.locator('#detailContent').getByTestId('inquiry-notify-retry')).toHaveCount(0);
    await expect(page.locator('#detailContent').getByTestId('inquiry-page-lang')).toHaveAttribute('data-lang', 'ja');
    await info.attach('inquiry-sent', { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });

    saved = state();
    expect(saved.rows, '重试不新建询盘').toHaveLength(1);
    expect(saved.rows[0].log).toMatchObject({ id: row.log.id, status: 'sent', attempts: 2, error: '' });
    expect(saved.logs, '重试不新建日志行').toBe(logsAfterSubmit);
    expect([saved.rows[0].status, saved.rows[0].follow_note], '跟进状态与备注不受重试影响').toEqual([2, 'E2E called the buyer']);
    expect([saved.rows[0].product_id, saved.rows[0].product_title]).toEqual([row.product_id, row.product_title]);
    expect(sink.messages).toHaveLength(1);
    expect(sink.messages[0].rcpt).toBe('sales@example.invalid');
    expect(sink.messages[0].subject).toContain(row.product_title);
    // 无关的失败邮件没被带上
    expect(saved.unrelated).toMatchObject({ status: 'failed', attempts: 1 });

    // 再次重试：已经发出，拒绝，不再发信
    await page.goto('/admin/form.php');
    const again = await page.request.post('/admin/form.php', {
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      form: { action: 'retry_notify', id: String(row.id), _token: await csrf(page) },
    });
    expect((await again.json()).code).not.toBe(0);
    expect(sink.messages).toHaveLength(1);

    // 历史询盘：语言与通知显示未知，仍能看、能改跟进
    await page.goto(`/admin/form.php?view=${setup.historical}`);
    const old = page.locator('#detailContent');
    await expect(old.getByTestId('inquiry-page-lang')).toHaveAttribute('data-lang', '');
    await expect(old.getByTestId('inquiry-page-lang')).toContainText(/未知|Unknown/);
    await expect(old.getByTestId('inquiry-notify')).toHaveAttribute('data-state', 'unknown');
    await expect(old.getByTestId('inquiry-notify-retry')).toHaveCount(0);
    await expect(page.locator(`tr:has(input[name="ids[]"][value="${setup.historical}"]) [data-testid="inquiry-lang-badge"]`)).toHaveCount(0);
    await page.locator('#statusForm select[name="status"]').selectOption('3');
    const oldUpdate = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/admin/form.php'));
    await page.locator('#statusForm button[type="submit"]').click();
    expect((await (await oldUpdate).json()).code).toBe(0);
    saved = state();
    expect(Number(saved.historical.status)).toBe(3);
    expect(JSON.parse(saved.historical.extra), '历史询盘的数据格式不被改写').toEqual({ name: 'E2E historical buyer', content: 'Inquiry from before 2.4.0' });
  } finally {
    fixture('restore');
    await new Promise((resolve) => sink.server.close(resolve));
  }
});
