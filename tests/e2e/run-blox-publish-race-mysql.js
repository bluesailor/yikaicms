'use strict';
/**
 * Concurrent component publishing acceptance on a throwaway MySQL instance (test-only).
 *
 * Starts its OWN mysqld from YK_BLOX_RACE_MYSQLD with a fresh temporary datadir on a loopback port, copies the
 * checkout into a disposable site, provisions install/sql/mysql.sql into an empty s104_blox_race_* database and
 * runs tests/fixtures/blox-publish-race-mysql.php. It never connects to an existing server: the port must be
 * free, and the fixture refuses any connection whose @@datadir is not the one created here.
 *
 *   PHP_BINARY=D:/yikai/soft/php/8.2/php.exe \
 *   YK_BLOX_RACE_MYSQLD=D:/phpstudy_pro/Extensions/MySQL5.7.26/bin/mysqld.exe \
 *   YK_BLOX_RACE_OUTPUT=<dir> [YK_BLOX_RACE_PORT=33157] node tests/e2e/run-blox-publish-race-mysql.js
 *
 * Exit code is the fixture's: 0 all invariants held, 1 race invariant violated (confirmed defect),
 * 2 inconclusive (serial baseline failed, overlap not observed, worker crash); 3 = environment failure.
 */
const fs = require('node:fs');
const os = require('node:os');
const net = require('node:net');
const path = require('node:path');
const { spawn, spawnSync } = require('node:child_process');
const { randomBytes } = require('node:crypto');
const { createSite, removeSite } = require('./isolated-site');

const source = path.resolve(__dirname, '../..');
const php = process.env.PHP_BINARY;
const mysqld = process.env.YK_BLOX_RACE_MYSQLD;
const outDir = process.env.YK_BLOX_RACE_OUTPUT;
const port = Number(process.env.YK_BLOX_RACE_PORT || 33157);
if (!php || !mysqld || !outDir || !(port >= 33080 && port < 65536)) {
  throw new Error('PHP_BINARY, YK_BLOX_RACE_MYSQLD, YK_BLOX_RACE_OUTPUT and a loopback port >= 33080 are required');
}
const bin = path.dirname(mysqld);
const mysqlClient = path.join(bin, process.platform === 'win32' ? 'mysql.exe' : 'mysql');
const database = 's104_blox_race_' + randomBytes(4).toString('hex');
const datadir = fs.mkdtempSync(path.join(os.tmpdir(), 'yikai-blox-race-mysql-'));
fs.mkdirSync(outDir, { recursive: true });
const report = { source, commit: null, port, database, datadir, steps: [], exit: 3 };
// Async sleeps so the child-process exit events of the throwaway server are still delivered.
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function portInUse(p) {
  const probe = spawnSync(process.execPath, ['-e',
    `const s=require('net').connect(${p},'127.0.0.1');s.on('connect',()=>{s.destroy();process.exit(1)});s.on('error',()=>process.exit(0));`],
  { timeout: 5000 });
  return probe.status !== 0;
}
function client(sql) {
  return spawnSync(mysqlClient, ['--protocol=TCP', '-h', '127.0.0.1', '-P', String(port), '-u', 'root', '-N', '-B', '-e', sql],
    { encoding: 'utf8', timeout: 15000 });
}
function sameDir(a, b) {
  const norm = (p) => path.resolve(String(p).trim()).replace(/[\\/]+$/, '').toLowerCase();
  return norm(a) === norm(b);
}

(async () => {
let server = null;
let site = null;
let ownsServer = false;
try {
  report.commit = spawnSync('git', ['rev-parse', 'HEAD'], { cwd: source, encoding: 'utf8' }).stdout.trim();
  report.dirty = spawnSync('git', ['status', '--porcelain'], { cwd: source, encoding: 'utf8' }).stdout.trim() !== '';
  if (portInUse(port)) throw new Error('Port ' + port + ' is already in use; refusing to touch another server');

  // 1) Throwaway server: own datadir, loopback only.
  const init = spawnSync(mysqld, ['--no-defaults', '--initialize-insecure', '--datadir=' + datadir, '--console'], { encoding: 'utf8', timeout: 180000 });
  fs.writeFileSync(path.join(outDir, 'mysqld-init.log'), (init.stdout || '') + (init.stderr || ''));
  if (init.status !== 0) throw new Error('mysqld --initialize-insecure failed; see mysqld-init.log');
  const args = ['--no-defaults', '--datadir=' + datadir, '--port=' + port, '--bind-address=127.0.0.1',
    '--innodb-lock-wait-timeout=30', '--character-set-server=utf8mb4', '--collation-server=utf8mb4_general_ci', '--console'];
  const version = spawnSync(mysqld, ['--version'], { encoding: 'utf8' }).stdout.trim();
  report.mysqld = version;
  if (!/Ver 5\./.test(version)) args.push('--mysqlx=OFF');
  const serverLog = fs.openSync(path.join(outDir, 'mysqld.err'), 'w');
  server = spawn(mysqld, args, { stdio: ['ignore', serverLog, serverLog], windowsHide: true });
  let ready = false;
  for (let i = 0; i < 90 && !ready; i++) {
    if (server.exitCode !== null) throw new Error('Throwaway mysqld exited early; see mysqld.err');
    const probe = client('SELECT @@datadir');
    if (probe.status === 0) {
      if (!sameDir(probe.stdout, datadir)) throw new Error('Port answered with another datadir; refusing to continue');
      ownsServer = true;
      ready = true;
    } else {
      await sleep(1000);   // server start-up only; unrelated to the race observation
    }
  }
  if (!ready) throw new Error('Throwaway mysqld did not become ready; see mysqld.err');
  const created = client('CREATE DATABASE `' + database + '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
  if (created.status !== 0) throw new Error('CREATE DATABASE failed: ' + created.stderr);

  // 2) Disposable site with its own config.
  site = createSite(source);
  report.site = site;
  let config = fs.readFileSync(path.join(site, 'config/config.php.example'), 'utf8');
  for (const [key, value] of Object.entries({ DB_HOST: '127.0.0.1', DB_PORT: String(port), DB_NAME: database, DB_USER: 'root', DB_PASS: '' })) {
    config = config.replace(new RegExp("define\\('" + key + "',\\s*'[^']*'\\)"), "define('" + key + "', '" + value + "')");
  }
  config += `\nif (!defined('ENCRYPT_KEY')) define('ENCRYPT_KEY', '${randomBytes(32).toString('hex')}');\n`;
  fs.writeFileSync(path.join(site, 'config/config.php'), config);

  const env = { ...process.env, YK_BLOX_RACE_DATADIR: datadir };
  const run = (step, file) => {
    const result = spawnSync(php, ['tests/fixtures/blox-publish-race-mysql.php', step], { cwd: site, env, encoding: 'utf8', timeout: 600000, maxBuffer: 64 * 1024 * 1024 });
    fs.writeFileSync(path.join(outDir, file), result.stdout || '');
    if (result.stderr) fs.writeFileSync(path.join(outDir, file.replace(/\.json$/, '.stderr.log')), result.stderr);
    report.steps.push({ step, exit: result.status, output: file });
    return result;
  };
  const provision = run('provision', '01-provision.json');
  if (provision.status !== 0) throw new Error('provision failed: ' + (provision.stderr || provision.stdout).slice(-2000));
  const scenarios = run('run', '02-scenarios.json');
  if (![0, 1, 2].includes(scenarios.status)) throw new Error('scenario run failed: ' + (scenarios.stderr || scenarios.stdout).slice(-2000));
  report.exit = scenarios.status;
  const parsed = JSON.parse(scenarios.stdout);
  report.verdict = parsed.verdict;
  report.server = parsed.server;
  // Checkouts that carry the unique-revision migration also replay it on this server (after the scenarios).
  if (fs.existsSync(path.join(site, 'migrations/20261212_blox_component_revision_unique.php'))) {
    const migration = run('migration', '03-migration.json');
    if (![0, 1].includes(migration.status)) throw new Error('migration replay failed: ' + (migration.stderr || migration.stdout).slice(-2000));
    report.migration = { exit: migration.status, checks: JSON.parse(migration.stdout).checks };
    if (report.exit === 0 && migration.status !== 0) report.exit = 1;
  }
} catch (error) {
  report.error = error.message;
  report.exit = 3;
  console.error(error.message);
} finally {
  if (site) { removeSite(site); report.siteRemoved = !fs.existsSync(site); }
  if (server && server.exitCode === null) {
    if (ownsServer) spawnSync(path.join(bin, process.platform === 'win32' ? 'mysqladmin.exe' : 'mysqladmin'),
      ['--protocol=TCP', '-h', '127.0.0.1', '-P', String(port), '-u', 'root', 'shutdown'], { timeout: 60000 });
    for (let i = 0; i < 60 && server.exitCode === null; i++) await sleep(500);
    if (server.exitCode === null) server.kill();
  }
  if (process.env.YK_BLOX_RACE_KEEP_DATADIR !== '1') {
    for (let i = 0; i < 10; i++) {
      try { fs.rmSync(datadir, { recursive: true, force: true }); break; } catch { await sleep(500); }
    }
    report.datadirRemoved = !fs.existsSync(datadir);
  }
  fs.writeFileSync(path.join(outDir, 'summary.json'), JSON.stringify(report, null, 2));
  console.log(JSON.stringify({ exit: report.exit, verdict: report.verdict || null, error: report.error || null, output: outDir }, null, 2));
  process.exitCode = report.exit;
}
})();
