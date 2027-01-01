'use strict';
// AI proposals on strict MySQL (create, apply, undo over the real admin pages and /mcp/). Started by
// run-ai-proposals-mysql.ps1, which owns a throwaway MySQL server; this file owns a throwaway site and its PHP server.
//
// YK_AIPROP_SOURCE_REF=<git ref> builds the site from that commit instead of this working tree (for example v2.4.1, to
// show the release that shipped varchar(10) operation columns failing); only this tree's fixture is laid on top.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const crypto = require('node:crypto');
const { spawn, spawnSync, execFileSync } = require('node:child_process');
const { createSite, removeSite } = require('./isolated-site');

const source = path.resolve(__dirname, '../..');
const php = process.env.PHP_BINARY;
const outDir = process.env.YK_AIPROP_MYSQL_OUTPUT;
const database = process.env.YK_AIPROP_MYSQL_DATABASE;
const mysqlPort = process.env.YK_AIPROP_MYSQL_PORT;
const ref = process.env.YK_AIPROP_SOURCE_REF || '';
if (!php || !outDir || !process.env.YK_AIPROP_MYSQL_DATADIR || !/^s103_aiprop_[a-z0-9_]+$/.test(database || '') || Number(mysqlPort) < 33080) {
  throw new Error('Owned MySQL environment required');
}
const fixturePath = 'tests/fixtures/ai-proposals-mysql.php';

function siteFromRef(gitRef) {
  const commit = execFileSync('git', ['rev-parse', '--verify', gitRef + '^{commit}'], { cwd: source, encoding: 'utf8' }).trim();
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'yikai-e2e-'));
  const index = path.join(root, '.ref-index');
  try {
    // A private index file: the repository's own index, worktrees and refs are never touched.
    const env = { ...process.env, GIT_INDEX_FILE: index };
    execFileSync('git', ['read-tree', commit], { cwd: source, env });
    execFileSync('git', ['checkout-index', '--all', '--prefix=' + root.replace(/\\/g, '/') + '/'], { cwd: source, env });
    fs.rmSync(index);
    fs.copyFileSync(path.join(source, fixturePath), path.join(root, fixturePath));
    for (const dependency of ['node_modules', 'vendor']) {
      const target = path.join(source, dependency);
      if (fs.existsSync(target)) fs.symlinkSync(target, path.join(root, dependency), process.platform === 'win32' ? 'junction' : 'dir');
    }
    return { root, commit };
  } catch (error) {
    removeSite(root);
    throw error;
  }
}

const freePort = () => new Promise((resolve, reject) => {
  const probe = net.createServer();
  probe.once('error', reject);
  probe.listen(0, '127.0.0.1', () => { const { port } = probe.address(); probe.close(() => resolve(port)); });
});
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const built = ref ? siteFromRef(ref) : { root: createSite(source), commit: execFileSync('git', ['rev-parse', 'HEAD'], { cwd: source, encoding: 'utf8' }).trim() };
const site = built.root;
const report = { source: ref || 'working tree', commit: built.commit, site, database, steps: [], passed: false };
const env = { ...process.env, YK_AIPROP_ADMIN_PASSWORD: 'Aiprop-' + crypto.randomBytes(12).toString('hex') };
fs.mkdirSync(outDir, { recursive: true });

function fixture(name, ...args) {
  const result = spawnSync(php, ['-d', 'display_errors=stderr', '-d', 'error_reporting=-1', fixturePath, ...args], { cwd: site, env, encoding: 'utf8', timeout: 300000 });
  fs.writeFileSync(path.join(outDir, name + '.json'), result.stdout || '');
  if (result.stderr) fs.writeFileSync(path.join(outDir, name + '.stderr.log'), result.stderr);
  const last = (result.stdout || '').trim().split('\n').pop() || '';
  let parsed = null;
  try { parsed = JSON.parse(last); } catch { /* reported below */ }
  report.steps.push({ name, exit: result.status, ...(parsed ? { result: parsed } : { stderr: (result.stderr || '').slice(-2000) }) });
  return { status: result.status, parsed };
}

let server = null;
(async () => {
  try {
    const webPort = await freePort();
    const baseURL = `http://127.0.0.1:${webPort}`;
    let config = fs.readFileSync(path.join(site, 'config/config.php.example'), 'utf8');
    for (const [key, value] of Object.entries({ DB_HOST: '127.0.0.1', DB_PORT: mysqlPort, DB_NAME: database, DB_USER: 'root', DB_PASS: '', SITE_URL: baseURL })) {
      config = config.replace(new RegExp("define\\('" + key + "',\\s*'[^']*'\\)"), "define('" + key + "', '" + value + "')");
    }
    config += `\nif (!defined('ENCRYPT_KEY')) define('ENCRYPT_KEY', '${crypto.randomBytes(32).toString('hex')}');\n`;
    fs.writeFileSync(path.join(site, 'config/config.php'), config);
    fs.writeFileSync(path.join(site, 'installed.lock'), new Date().toISOString());
    for (const dir of ['storage/logs', 'storage/cache', 'storage/login_throttle', 'storage/security', 'storage/upgrade']) fs.mkdirSync(path.join(site, dir), { recursive: true });

    const provision = fixture('01-provision', 'provision');
    if (provision.status !== 0) throw new Error('provision failed');
    const serverLog = fs.openSync(path.join(outDir, 'php-server.log'), 'w');
    server = spawn(php, ['-S', `127.0.0.1:${webPort}`, '-t', '.', 'tests/e2e/router.php'], { cwd: site, env, stdio: ['ignore', serverLog, serverLog] });
    const deadline = Date.now() + 30000;
    for (;;) {
      try { if ((await fetch(baseURL + '/admin/login.php')).status === 200) break; } catch { /* not up yet */ }
      if (Date.now() > deadline) throw new Error('web server did not start');
      await sleep(300);
    }
    const check = fixture('02-check', 'check', baseURL);
    report.passed = check.status === 0 && check.parsed !== null && check.parsed.failed === 0;
    if (!report.passed) {
      process.exitCode = 1;
      for (const c of (check.parsed && check.parsed.cases) || []) if (!c.ok) console.error('FAIL ' + c.case + ' ' + JSON.stringify(c.observed));
    }
  } catch (error) {
    report.error = error.message;
    console.error(error.message);
    process.exitCode = 1;
  } finally {
    if (server) {
      server.kill();
      await new Promise((resolve) => (server.exitCode !== null ? resolve() : server.once('exit', resolve)));
    }
    const errorLogs = path.join(site, 'storage/logs');
    if (fs.existsSync(errorLogs)) for (const name of fs.readdirSync(errorLogs)) if (/^error-\d{6}\.log$/.test(name)) fs.copyFileSync(path.join(errorLogs, name), path.join(outDir, 'site-' + name));
    removeSite(site);
    report.siteRemoved = !fs.existsSync(site);
    fs.writeFileSync(path.join(outDir, 'summary.json'), JSON.stringify(report, null, 2));
    const check = report.steps.find((step) => step.name === '02-check');
    console.log(JSON.stringify({ source: report.source, commit: report.commit, passed: report.passed, cases: check && check.result ? { passed: check.result.passed, failed: check.result.failed } : null,
      database_errors: check && check.result ? check.result.database_errors : null, siteRemoved: report.siteRemoved, output: outDir }));
  }
})();
