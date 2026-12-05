'use strict';
// Shared helpers for the legacy-site upgrade regression (see README.md).
const fs = require('node:fs');
const path = require('node:path');
const net = require('node:net');
const crypto = require('node:crypto');
const { spawn, spawnSync } = require('node:child_process');

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const sha256File = (file) => crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
const sha256 = (text) => crypto.createHash('sha256').update(String(text)).digest('hex');
const freePort = () => new Promise((resolve, reject) => {
  const s = net.createServer(); s.once('error', reject);
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
});
const portFree = (port) => new Promise((resolve) => {
  const s = net.createServer(); s.once('error', () => resolve(false));
  s.listen(port, '127.0.0.1', () => s.close(() => resolve(true)));
});
async function waitFor(fn, label, timeoutMs = 60000, every = 300) {
  const end = Date.now() + timeoutMs;
  let last;
  while (Date.now() < end) {
    try { last = await fn(); if (last && last.ok) return last.value; } catch (e) { last = { error: String(e) }; }
    await sleep(every);
  }
  throw new Error('timeout: ' + label + (last ? ' ' + JSON.stringify(last).slice(0, 300) : ''));
}

/** Environment without any proxy variables, loopback exempt. */
function cleanEnv(extra = {}) {
  const env = { ...process.env };
  for (const key of Object.keys(env)) if (/^(https?|no|all)_proxy$/i.test(key)) delete env[key];
  return { ...env, NO_PROXY: '127.0.0.1,localhost', no_proxy: '127.0.0.1,localhost', ...extra };
}

function runPhp(php, cwd, args, { env, allowFail = false, label = '' } = {}) {
  const r = spawnSync(php, ['-d', 'display_errors=stderr', ...args], { cwd, env: env || cleanEnv(), encoding: 'utf8', timeout: 900000, maxBuffer: 256 * 1024 * 1024 });
  if (r.status !== 0 && !allowFail) throw new Error(`${label || args.join(' ')} failed (${r.status}): ${(r.stderr || r.stdout || '').slice(-3000)}`);
  return { status: r.status, out: r.stdout || '', err: r.stderr || '' };
}

/** Extract a release ZIP with PHP's ZipArchive (same as the rehearsals) and return the package root. */
function extractZip(php, zip, target) {
  fs.mkdirSync(target, { recursive: true });
  runPhp(php, path.dirname(target), ['-r', '$z=new ZipArchive; if ($z->open($argv[1])!==true || !$z->extractTo($argv[2])) exit(1);', zip, target], { label: 'extract ' + path.basename(zip) });
  if (fs.existsSync(path.join(target, 'index.php'))) return target;
  const kids = fs.readdirSync(target).filter((d) => fs.existsSync(path.join(target, d, 'index.php')));
  if (kids.length !== 1) throw new Error('package root not found in ' + zip);
  return path.join(target, kids[0]);
}

/** Provenance recorded by build.sh inside a package (config/provenance.php), read without extracting. */
function zipProvenance(php, zip) {
  const r = runPhp(php, path.dirname(zip), ['-r', `$z=new ZipArchive; $z->open($argv[1]); $n=null;
    for ($i=0;$i<$z->numFiles;$i++){ $s=$z->getNameIndex($i); if (preg_match('#(^|/)config/provenance\\.php$#',$s)) { $n=$s; break; } }
    $v=null; for ($i=0;$i<$z->numFiles;$i++){ $s=$z->getNameIndex($i); if (preg_match('#(^|/)config/version\\.php$#',$s)) { $v=$z->getFromName($s); break; } }
    echo json_encode(['provenance'=>$n?$z->getFromName($n):null,'version'=>$v,'files'=>$z->numFiles]);`, zip], { label: 'provenance' });
  const data = JSON.parse(r.out);
  const commit = /[0-9a-f]{40}/.exec(data.provenance || '');
  const version = /CMS_VERSION',\s*'([^']+)'/.exec(data.version || '');
  return { commit: commit ? commit[0] : null, version: version ? version[1] : null, files: data.files, provenance_excerpt: (data.provenance || '').slice(0, 600) };
}

const versionOf = (root) => /CMS_VERSION',\s*'([^']+)'/.exec(fs.readFileSync(path.join(root, 'config/version.php'), 'utf8'))[1];

/**
 * PHP built-in server for a disposable site. The site is sealed: allow_url_fopen=0, every curl request goes through
 * update-proxy.js (only update.yikaicms.com is answered, by the isolated endpoint), TLS trusts only the test CA.
 */
class SiteServer {
  constructor({ php, name, root, port, logDir, proxyPort, caFile }) {
    Object.assign(this, { php, name, root, port, logDir, proxyPort, caFile });
    this.url = `http://127.0.0.1:${port}`;
    this.logs = [];
    this.proc = null;
    this.restarts = 0;
  }
  env() {
    const proxy = `http://127.0.0.1:${this.proxyPort}`;
    return cleanEnv({ https_proxy: proxy, HTTPS_PROXY: proxy, http_proxy: proxy, HTTP_PROXY: proxy });
  }
  args() {
    return ['-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'allow_url_fopen=0', '-d', 'curl.cainfo=' + this.caFile, '-d', 'openssl.cafile=' + this.caFile];
  }
  async start(probe = '/robots.txt') {
    const log = path.join(this.logDir, `${this.name}-php-server${this.restarts ? '-r' + this.restarts : ''}.log`);
    this.restarts++;
    this.logs.push(log);
    const fd = fs.openSync(log, 'a');
    this.proc = spawn(this.php, [...this.args(), '-d', 'error_log=' + log, '-S', `127.0.0.1:${this.port}`, '-t', this.root], { cwd: this.root, env: this.env(), stdio: ['ignore', fd, fd] });
    const proc = this.proc;
    await waitFor(async () => {
      if (proc.exitCode !== null) throw new Error(this.name + ' server exited');
      try { return { ok: (await fetch(this.url + probe)).status < 600 }; } catch { return { ok: false }; }
    }, this.name + ' web server', 30000);
  }
  async stop() {
    if (!this.proc) return;
    const proc = this.proc; this.proc = null;
    await new Promise((resolve) => { if (proc.exitCode !== null) return resolve(); proc.once('exit', resolve); proc.kill(); });
  }
  phpProblems() {
    const text = this.logs.filter((f) => fs.existsSync(f)).map((f) => fs.readFileSync(f, 'utf8')).join('\n');
    return text.split('\n').filter((l) => /PHP (Fatal|Warning|Parse|Notice|Deprecated)/.test(l));
  }
}

/** Throwaway MySQL instance owned by this run (own datadir under the run's temp directory, own port). */
class MysqlInstance {
  constructor({ home, workDir, logDir }) {
    this.mysqld = path.join(home, 'bin', 'mysqld.exe');
    this.mysql = path.join(home, 'bin', 'mysql.exe');
    this.mysqldump = path.join(home, 'bin', 'mysqldump.exe');
    this.datadir = path.join(workDir, 'mysql-data');
    this.logDir = logDir;
    this.owned = false;
    this.proc = null;
  }
  async start() {
    for (const f of [this.mysqld, this.mysql, this.mysqldump]) if (!fs.existsSync(f)) throw new Error('missing ' + f);
    this.version = spawnSync(this.mysqld, ['--version'], { encoding: 'utf8' }).stdout.trim();
    const init = spawnSync(this.mysqld, ['--no-defaults', '--initialize-insecure', '--datadir=' + this.datadir, '--console'], { encoding: 'utf8', timeout: 180000 });
    fs.writeFileSync(path.join(this.logDir, 'mysql-initialize.log'), (init.stdout || '') + (init.stderr || ''));
    if (init.status !== 0) throw new Error('mysqld --initialize-insecure failed');
    for (let i = 0; i < 50 && !this.port; i++) {
      const candidate = 33300 + crypto.randomInt(0, 700);
      if (await portFree(candidate)) this.port = candidate;
    }
    if (!this.port) throw new Error('no free port for MySQL');
    const args = ['--no-defaults', '--datadir=' + this.datadir, '--port=' + this.port, '--bind-address=127.0.0.1',
      '--innodb-buffer-pool-size=67108864', '--max-connections=40', '--console'];
    if (!/Ver 5\./.test(this.version)) args.push('--mysqlx=OFF');
    const fd = fs.openSync(path.join(this.logDir, 'mysql-server.log'), 'a');
    this.proc = spawn(this.mysqld, args, { stdio: ['ignore', fd, fd] });
    const expected = path.resolve(this.datadir).toLowerCase().replace(/[\\/]+$/, '');
    await waitFor(async () => {
      if (this.proc.exitCode !== null) throw new Error('mysqld exited');
      const r = this.query('SELECT @@datadir', { allowFail: true });
      if (r.status !== 0) return { ok: false };
      const actual = path.resolve(r.out.trim()).toLowerCase().replace(/[\\/]+$/, '');
      if (actual !== expected) throw new Error('connected server is not the owned instance');
      return { ok: true };
    }, 'mysql start', 90000, 400);
    this.owned = true;
  }
  query(sql, { db = '', allowFail = false } = {}) {
    const r = spawnSync(this.mysql, ['--protocol=TCP', '-h', '127.0.0.1', '-P', String(this.port), '-u', 'root', '-N', '-B', '--default-character-set=utf8mb4', ...(db ? [db] : []), '-e', sql], { encoding: 'utf8' });
    if (r.status !== 0 && !allowFail) throw new Error('mysql: ' + (r.stderr || '').slice(0, 500));
    return { status: r.status, out: r.stdout || '', err: r.stderr || '' };
  }
  dump(db, file) {
    const fd = fs.openSync(file, 'w');
    const r = spawnSync(this.mysqldump, ['--protocol=TCP', '-h', '127.0.0.1', '-P', String(this.port), '-u', 'root', '--default-character-set=utf8mb4',
      '--single-transaction', '--skip-dump-date', '--routines', '--hex-blob', db], { stdio: ['ignore', fd, 'pipe'], encoding: 'utf8' });
    fs.closeSync(fd);
    if (r.status !== 0) throw new Error('mysqldump: ' + (r.stderr || '').slice(0, 500));
  }
  load(db, file) {
    const fd = fs.openSync(file, 'r');
    const r = spawnSync(this.mysql, ['--protocol=TCP', '-h', '127.0.0.1', '-P', String(this.port), '-u', 'root', '--default-character-set=utf8mb4', db], { stdio: [fd, 'pipe', 'pipe'], encoding: 'utf8' });
    fs.closeSync(fd);
    if (r.status !== 0) throw new Error('mysql load: ' + (r.stderr || '').slice(0, 500));
  }
  async stop() {
    const result = { datadirVerified: this.owned, stopped: false };
    if (!this.proc) return result;
    if (this.owned) this.query('SHUTDOWN', { allowFail: true });
    const exited = await Promise.race([new Promise((r) => this.proc.once('exit', () => r(true))), sleep(20000).then(() => false)]);
    if (!exited && this.proc.exitCode === null) this.proc.kill();
    result.stopped = true;
    return result;
  }
}

module.exports = { sleep, sha256File, sha256, freePort, waitFor, cleanEnv, runPhp, extractZip, zipProvenance, versionOf, SiteServer, MysqlInstance };
