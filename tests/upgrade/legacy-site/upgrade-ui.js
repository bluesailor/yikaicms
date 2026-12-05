'use strict';
// The normal administrator upgrade path, in the browser: 在线升级 (admin/upgrade_online.php, which checks for updates on
// load) → 一键升级到 vX (download in chunks with signature check, back up and unpack, overwrite in batches, finalize) →
// 下一步：升级数据库 / the automatic hand-over to upgrade.php?tab=check → 执行升级 → nothing pending.
// Any confirmation the page asks for (Git checkout, changed core files, database backup) is accepted and recorded.
const fs = require('node:fs');
const path = require('node:path');

const actionOf = (request) => {
  const body = request.postData() || '';
  return new URLSearchParams(body).get('action') || (/name="action"\r?\n\r?\n(\w+)/.exec(body) || [])[1] || '';
};
const fieldOf = (request, name) => {
  const body = request.postData() || '';
  return new URLSearchParams(body).get(name) || (new RegExp(`name="${name}"\\r?\\n\\r?\\n([^\\r\\n]*)`).exec(body) || [])[1] || '';
};

module.exports = async function upgradeUi({ site, label, browser, password, screens, say, from, to, check, note }) {
  const result = { path: [], admin_pages: [], dialogs: [], api: [], steps_text: '', migrations: null, console_errors: [] };
  const shotDir = path.join(screens, label);
  fs.mkdirSync(shotDir, { recursive: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.route((r) => r.origin !== site.url, (r) => r.abort());
  const page = await context.newPage();
  const shot = (name) => page.screenshot({ path: path.join(shotDir, name), fullPage: true }).catch(() => {});
  page.on('pageerror', (e) => result.console_errors.push('pageerror: ' + String(e.message).slice(0, 300)));
  // Every admin page this rehearsal loads; run.js accepts 最近使用 (admin_menu_usage) rows for these pages only.
  page.on('framenavigated', (f) => {
    if (f !== page.mainFrame()) return;
    const u = new URL(f.url());
    if (u.origin === site.url && u.pathname.startsWith('/admin/') && !result.admin_pages.includes(u.pathname)) result.admin_pages.push(u.pathname);
  });
  page.on('dialog', (d) => { result.dialogs.push({ type: d.type(), message: d.message().slice(0, 400) }); say('  [upgrade] dialog accepted: ' + d.message().slice(0, 160)); d.accept(); });
  page.on('response', async (r) => {
    const url = r.url();
    if (r.request().method() !== 'POST' || !/\/admin\/upgrade(_online)?\.php/.test(url)) return;
    const action = actionOf(r.request()) || (url.includes('upgrade_online') ? '?' : 'run_migrations');
    let json = null;
    try { json = JSON.parse(await r.text()); } catch {}
    const entry = { page: url.includes('upgrade_online') ? 'upgrade_online' : 'upgrade', action, status: r.status(), code: json ? json.code : null };
    if (action === 'download_chunk') entry.download_url = fieldOf(r.request(), 'download_url');
    if (json) for (const k of ['msg', 'error_code', 'done', 'size', 'signed', 'mode', 'total', 'backup', 'db_backup', 'pending', 'new_version', 'local_check', 'current_version']) if (json[k] !== undefined) entry[k] = typeof json[k] === 'string' ? json[k].slice(0, 300) : json[k];
    if (json && action === 'check' && json.data) entry.offer = { latest: json.data.latest_version, delta_from: json.data.delta ? json.data.delta.from || true : null, delta_url: json.data.delta ? json.data.delta.download_url : null, full_url: json.data.download_url };
    if (json && action === 'apply_finalize') entry.health = json.health || null;
    if (json && action === 'apply_finalize' && Array.isArray(json.errors)) entry.errors = json.errors.slice(0, 20);
    if (json && entry.page === 'upgrade' && json.data && typeof json.data === 'object') entry.migrations = json.data;
    // download_chunk repeats per chunk: keep the first, the last and failures
    const last = result.api[result.api.length - 1];
    if (action === 'download_chunk' && last && last.action === 'download_chunk' && !json?.done && json?.code === 0) { last.chunks = (last.chunks || 1) + 1; return; }
    result.api.push(entry);
  });

  await page.goto(site.url + '/admin/login.php');
  await page.fill('input[name="username"]', 'admin');
  await page.fill('input[name="password"]', password);
  await Promise.all([page.waitForNavigation(), page.click('button[type="submit"]')]);

  // ── 在线升级: the page checks for updates on load ──
  await page.goto(site.url + '/admin/upgrade_online.php');
  result.path.push('/admin/upgrade_online.php');
  const offered = await page.locator('#uo-upgrade:not(.hidden)').waitFor({ timeout: 90000 }).then(() => true).catch(() => false);
  result.card = {
    current: (await page.locator('#uo-cur').textContent().catch(() => '')) || '',
    latest: (await page.locator('#uo-new').textContent().catch(() => '')) || '',
    level: (await page.locator('#uo-level').textContent().catch(() => '')) || '',
    button: ((await page.locator('#uo-upgrade').innerText().catch(() => '')) || '').trim(),
    changelog_head: ((await page.locator('#uo-changelog-body').textContent().catch(() => '')) || '').slice(0, 600),
  };
  await shot('upgrade-01-online-check.png');
  if (!check(offered && result.card.current === from && result.card.latest === to,
    `在线升级 page offers v${from} → v${to} (${result.card.button || 'no upgrade button'})`, { card: result.card, steps: (await page.locator('#uo-steps').innerText().catch(() => '')).slice(0, 600) })) {
    result.steps_text = await page.locator('#uo-steps').innerText().catch(() => '');
    await context.close();
    throw new Error('the online upgrade page did not offer the target version');
  }

  // ── 一键升级 ──
  await page.locator('#uo-upgrade').click();
  result.path.push('#uo-upgrade');
  const outcome = await page.waitForFunction(() => {
    if (!/upgrade_online\.php/.test(location.pathname)) return 'navigated';
    const migrate = document.getElementById('uo-migrate');
    if (migrate && !migrate.classList.contains('hidden')) return 'files-done';
    const btn = document.getElementById('uo-upgrade');
    const failed = document.querySelectorAll('#uo-steps .ti-circle-x').length;
    if (btn && !btn.disabled && failed) return 'failed';
    return false;
  }, null, { timeout: 15 * 60 * 1000, polling: 500 }).then((h) => h.jsonValue()).catch((e) => 'timeout: ' + e.message.slice(0, 200));
  if (/upgrade_online/.test(page.url())) {
    result.steps_text = await page.locator('#uo-steps').innerText().catch(() => '');
    await shot('upgrade-02-files-applied.png');
  }
  say('  [upgrade] online page: ' + outcome + ' — ' + result.steps_text.replace(/\s+/g, ' ').slice(0, 400));
  const finalize = result.api.find((a) => a.action === 'apply_finalize');
  const prepare = [...result.api].reverse().find((a) => a.action === 'apply_prepare');
  const downloads = result.api.filter((a) => a.action === 'download_chunk');
  const delta = downloads.length > 0 && /\/delta-/.test(downloads[0].download_url || '');
  result.package = { url: downloads[0] && downloads[0].download_url, delta, signed: downloads.some((d) => d.signed), size: (downloads.find((d) => d.done) || {}).size, mode: prepare && prepare.mode, files: prepare && prepare.total };
  check(outcome === 'files-done' || outcome === 'navigated', '一键升级: download, signature check, backup, unpack, overwrite and finalize completed', { outcome, steps: result.steps_text.slice(0, 1200) });
  check(delta && result.package.signed && prepare && prepare.mode === 'delta', `the updater chose the signed delta package ${path.basename(String(result.package.url || ''))} (${result.package.files} files)`, result.package);
  check(finalize && finalize.code === 0 && (!finalize.errors || finalize.errors.length === 0) && (!finalize.health || finalize.health.ok !== false),
    'finalize: no file failed to overwrite; health self-check passed', finalize);
  check(result.dialogs.length === 0, 'no confirmation was needed (official package, untouched core files, database backup taken)', result.dialogs);

  // ── 下一步：升级数据库 ──
  if (/upgrade_online/.test(page.url())) {
    const migrate = page.locator('#uo-migrate:not(.hidden)');
    if (await migrate.count()) {
      await Promise.all([page.waitForURL(/upgrade\.php/, { timeout: 30000 }), migrate.click()]);
      result.path.push('#uo-migrate');
    }
  }
  if (!/tab=check/.test(page.url())) await page.goto(site.url + '/admin/upgrade.php?tab=check');
  result.path.push('/admin/upgrade.php?tab=check');
  await page.waitForLoadState('load');
  await shot('upgrade-03-database-check.png');
  const pendingIds = await page.locator('#upgradeList [data-id]').evaluateAll((n) => n.map((x) => x.getAttribute('data-id')));
  result.migrations = { pending_before: pendingIds };
  if (pendingIds.length) {
    const run = page.waitForResponse((r) => /\/admin\/upgrade\.php/.test(r.url()) && r.request().method() === 'POST', { timeout: 300000 });
    await page.locator('#btnUpgrade').click();
    result.path.push('#btnUpgrade');
    const response = await run;
    let json = null;
    try { json = await response.json(); } catch {}
    result.migrations.response = json ? { code: json.code, msg: json.msg, data: json.data } : { status: response.status() };
    await page.waitForURL(/tab=welcome/, { timeout: 30000 }).catch(() => {});
    await shot('upgrade-04-database-done.png');
  }
  await page.goto(site.url + '/admin/upgrade.php?tab=check');
  const left = await page.locator('#upgradeList [data-id]').count();
  result.migrations.pending_after = left;
  check(left === 0 && (!pendingIds.length || (result.migrations.response && result.migrations.response.code === 0
    && Object.values(result.migrations.response.data || {}).every((m) => m.status === 'success'))),
  `数据库升级: ${pendingIds.length} pending migration(s) applied through the page (${pendingIds.join(', ') || 'none'}); nothing pending`, result.migrations);
  await shot('upgrade-05-up-to-date.png');
  await page.goto(site.url + '/admin/upgrade.php?tab=history');
  await shot('upgrade-06-history.png');
  result.history_text = (await page.locator('main, body').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 1500);
  note(`upgrade path: ${result.path.join(' → ')}; package ${path.basename(String(result.package.url || ''))}`);
  await context.close();
  return result;
};
