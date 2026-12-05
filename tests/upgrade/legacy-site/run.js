'use strict';
// Legacy-site upgrade regression (roadmap 4.10): official v2.3.3 ZIP → representative legacy bilingual data →
// browser reproduction on a clone of that site (still v2.3.3) → the same site upgraded through the admin's online
// upgrade page to the target candidate → the same browser scenarios on the upgraded site. See README.md.
//
//   node tests/upgrade/legacy-site/run.js --out <evidence-dir> [--skip-repro] [--keep=prepare|upgrade] [--keep-files]
//
// Environment (defaults in brackets):
//   PHP_BINARY [php]  OPENSSL_CONF (required by make-keys.php on Windows)
//   LUR_MYSQL_HOME       MySQL installation (bin/mysqld, mysql, mysqldump); only its binaries are used
//   LUR_OLD_ZIP          official v2.3.3 package                LUR_EXPECT_OLD   its SHA-256
//   LUR_RELEASES         directory with yikaicms-v<target>.zip, delta-<old>-to-<target>.zip, deltas-v<target>.json
//   LUR_TARGET_VERSION [2.3.6]  LUR_EXPECT_FULL / LUR_EXPECT_DELTA   SHA-256 of the target full package / delta
//   LUR_UPDATE_SERVER    local copy of the update server (api/update code + data/*.json)
//   LUR_SOURCE_COMMIT / LUR_TARGET_COMMIT  commits the packages must have been built from (checked against config/provenance.php)
//
// Everything runs on 127.0.0.1: a throwaway MySQL instance with its own datadir, PHP built-in servers, an isolated copy of
// the update API, and update-proxy.js. The temporary directory (sites, datadir, keys) is removed at the end unless --keep-files.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { spawn } = require('node:child_process');
const lib = require('./lib');
const { startUpdateProxy, DOWNLOAD_HOST, LANG_INDEX_PATH } = require('./update-proxy');

const here = __dirname;
const repo = path.resolve(here, '../../..');
const { chromium } = require(require.resolve('playwright', { paths: [repo] }));
const argv = {};
for (let i = 2, a = process.argv; i < a.length; i++) {
  const m = /^--([^=]+)(?:=(.*))?$/.exec(a[i]);
  if (!m) throw new Error('unexpected argument ' + a[i]);
  argv[m[1]] = m[2] !== undefined ? m[2] : (a[i + 1] !== undefined && !a[i + 1].startsWith('--') ? a[++i] : true);
}
const out = path.resolve(String(argv.out || ''));
if (!argv.out) throw new Error('--out <evidence-dir> required');
const php = process.env.PHP_BINARY || 'php';
const cfg = {
  mysqlHome: process.env.LUR_MYSQL_HOME,
  oldZip: process.env.LUR_OLD_ZIP, releases: process.env.LUR_RELEASES, updateServer: process.env.LUR_UPDATE_SERVER,
  target: process.env.LUR_TARGET_VERSION || '2.3.6', oldVersion: '2.3.3',
  expect: { old: process.env.LUR_EXPECT_OLD, full: process.env.LUR_EXPECT_FULL, delta: process.env.LUR_EXPECT_DELTA },
  commits: { source: process.env.LUR_SOURCE_COMMIT, target: process.env.LUR_TARGET_COMMIT },
};
for (const [k, v] of Object.entries({ LUR_MYSQL_HOME: cfg.mysqlHome, LUR_OLD_ZIP: cfg.oldZip, LUR_RELEASES: cfg.releases, LUR_UPDATE_SERVER: cfg.updateServer, LUR_EXPECT_OLD: cfg.expect.old,
  LUR_EXPECT_FULL: cfg.expect.full, LUR_EXPECT_DELTA: cfg.expect.delta, LUR_SOURCE_COMMIT: cfg.commits.source, LUR_TARGET_COMMIT: cfg.commits.target, OPENSSL_CONF: process.env.OPENSSL_CONF })) {
  if (!v) throw new Error('missing environment ' + k);
}

fs.mkdirSync(out, { recursive: true });
const logs = path.join(out, 'logs');
const screens = path.join(out, 'screens');
const states = path.join(out, 'states');
for (const d of [logs, screens, states]) fs.mkdirSync(d, { recursive: true });
const work = fs.mkdtempSync(path.join(os.tmpdir(), 'yk-lur-'));
const stamp = crypto.randomBytes(4).toString('hex');
const adminPassword = 'Lur-' + crypto.randomBytes(12).toString('hex');
const report = { started: new Date().toISOString(), work, packages: {}, environment: {}, phases: {}, checks: [], notes: [] };
const consoleLog = fs.createWriteStream(path.join(out, 'console.log'), { flags: 'a' });
const say = (line) => { console.log(line); consoleLog.write(line + '\n'); };
/** Harness checks (setup, upgrade, data preservation). Scenario results are kept per site in report.phases. */
const check = (ok, label, detail) => {
  report.checks.push({ ok: !!ok, label, ...(detail === undefined ? {} : { detail }) });
  say((ok ? 'PASS ' : 'FAIL ') + label + (ok || detail === undefined ? '' : ' ' + JSON.stringify(detail).slice(0, 1500)));
  return !!ok;
};
const note = (text, detail) => { report.notes.push({ text, ...(detail === undefined ? {} : { detail }) }); say('NOTE ' + text); };
const writeJson = (file, data) => fs.writeFileSync(file, JSON.stringify(data, null, 2));
const servers = [];
let mysql = null;
let browser = null;

function fixture(site, args, label) {
  const r = lib.runPhp(php, site.root, [path.join(here, 'fixture.php'), ...args.map(String)], { env: lib.cleanEnv({ LUR_MYSQL_DATADIR: mysql.datadir }), label: 'fixture ' + args[0] });
  const data = JSON.parse(r.out);
  if (label) writeJson(path.join(states, label + '.json'), data);
  return data;
}

async function install(site, dbName) {
  const body = new URLSearchParams({
    action: 'install', db_prefix: 'yikai_', admin_user: 'admin', admin_pass: adminPassword, admin_email: 'lur@example.test',
    site_name: 'Legacy bilingual site', site_url: site.url, site_lang: 'zh-CN', admin_lang: 'zh-CN', install_demo: '1',
    db_driver: 'mysql', db_host: '127.0.0.1', db_port: String(mysql.port), db_name: dbName, db_user: 'root', db_pass: '',
  });
  const data = await (await fetch(site.url + '/install/index.php', { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } })).json().catch(() => null);
  if (!data || !data.success) throw new Error(site.name + ' install failed: ' + JSON.stringify(data).slice(0, 500));
}

async function main() {
  // ── packages ──
  const full = path.join(cfg.releases, `yikaicms-v${cfg.target}.zip`);
  const delta = path.join(cfg.releases, `delta-${cfg.oldVersion}-to-${cfg.target}.zip`);
  for (const [k, f] of Object.entries({ old: cfg.oldZip, full, delta })) {
    report.packages[k] = { file: f, sha256: lib.sha256File(f), bytes: fs.statSync(f).size };
    check(report.packages[k].sha256 === cfg.expect[k], `package ${k}: ${path.basename(f)} sha256 ${cfg.expect[k].slice(0, 12)}…`, report.packages[k].sha256);
  }
  report.packages.old.provenance = lib.zipProvenance(php, cfg.oldZip);
  report.packages.full.provenance = lib.zipProvenance(php, full);
  check(report.packages.old.provenance.commit === cfg.commits.source && report.packages.old.provenance.version === cfg.oldVersion,
    `old package provenance: v${cfg.oldVersion} built from ${cfg.commits.source.slice(0, 8)}`, report.packages.old.provenance);
  check(report.packages.full.provenance.commit === cfg.commits.target && report.packages.full.provenance.version === cfg.target,
    `target package provenance: v${cfg.target} built from ${cfg.commits.target.slice(0, 8)}`, report.packages.full.provenance);
  report.environment = { php: lib.runPhp(php, here, ['-r', 'echo PHP_VERSION;']).out.trim(), node: process.version, os: `${os.type()} ${os.release()}` };

  // ── keys, MySQL, isolated update endpoint, sealed proxy ──
  const keys = path.join(work, 'keys');
  fs.mkdirSync(keys);
  lib.runPhp(php, here, [path.join(here, 'make-keys.php'), keys], { label: 'make-keys' });
  mysql = new lib.MysqlInstance({ home: cfg.mysqlHome, workDir: work, logDir: logs });
  await mysql.start();
  report.environment.mysql = mysql.version;
  report.environment.mysql_port = mysql.port;
  const dbLegacy = `lur_${stamp}_site`;
  const dbRepro = `lur_${stamp}_repro`;
  for (const name of [dbLegacy, dbRepro]) mysql.query(`CREATE DATABASE ${name} CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci`);

  const endpointRoot = path.join(work, 'update-endpoint');
  const ep = JSON.parse(lib.runPhp(php, here, [path.join(here, 'endpoint-fixture.php'), cfg.updateServer, endpointRoot, cfg.releases,
    path.join(keys, 'sign-public.b64'), path.join(keys, 'sign-private.pem'), cfg.target], { label: 'endpoint fixture' }).out.trim().split('\n').pop());
  report.endpoint = ep;
  const builtDeltas = JSON.parse('{' + fs.readFileSync(path.join(cfg.releases, `deltas-v${cfg.target}.json`), 'utf8') + '}').deltas.map((d) => d.from);
  check(ep.latest === cfg.target && ep.artifact_errors.length === 0 && builtDeltas.includes(cfg.oldVersion) && JSON.stringify(ep.delta_from) === JSON.stringify(builtDeltas),
    `update endpoint: copy of the update API with the local catalog (latest ${ep.previous_latest}) takes a v${cfg.target} entry; full package and ${builtDeltas.length} deltas test-signed and re-verified`, { previous: ep.previous_latest, latest: ep.latest, deltas: ep.delta_from, errors: ep.artifact_errors });
  const endpointPort = await lib.freePort();
  const endpointLog = path.join(logs, 'endpoint-requests.jsonl');
  fs.writeFileSync(endpointLog, '');
  const epFd = fs.openSync(path.join(logs, 'endpoint-php-server.log'), 'a');
  servers.push(spawn(php, ['-d', 'display_errors=0', '-d', 'log_errors=1', '-S', `127.0.0.1:${endpointPort}`, path.join(here, 'endpoint-router.php')],
    { cwd: endpointRoot, env: lib.cleanEnv({ ENDPOINT_ROOT: endpointRoot, ENDPOINT_LOG: endpointLog }), stdio: ['ignore', epFd, epFd] }));
  await lib.waitFor(async () => ({ ok: (await fetch(`http://127.0.0.1:${endpointPort}/nope`)).status === 404 }), 'endpoint');
  const proxyLog = path.join(logs, 'proxy-requests.jsonl');
  fs.writeFileSync(proxyLog, '');
  // Every successful update check also refreshes the language-pack index on down.yikai.cn (LanguagePackSite::refreshIndex).
  // Serve the index this release would publish (tools/sign-lang-packs.php writes the same shape) from the local summary.
  const langSummary = JSON.parse(fs.readFileSync(path.join(cfg.releases, 'lang', cfg.target, `lang-packs-v${cfg.target}.json`), 'utf8'));
  const langPacks = Object.fromEntries(Object.keys(langSummary.packs).sort().map((code) => [code, cfg.target]));
  const langIndex = JSON.stringify({ schema: 1, packs: langPacks }, null, 2) + '\n';
  fs.writeFileSync(path.join(logs, 'lang-index.json'), langIndex);
  const proxy = await startUpdateProxy({ key: fs.readFileSync(path.join(keys, 'update.key')), cert: fs.readFileSync(path.join(keys, 'update.crt')), endpointPort, log: proxyLog, langIndex });
  const caFile = path.join(keys, 'ca.pem');
  const newSite = async (name, root) => {
    const s = new lib.SiteServer({ php, name, root, port: await lib.freePort(), logDir: logs, proxyPort: proxy.port, caFile });
    servers.push({ kill: () => s.stop() });
    return s;
  };

  // ── v2.3.3 site from the official ZIP, legacy data ──
  const legacy = await newSite('legacy', lib.extractZip(php, cfg.oldZip, path.join(work, 'legacy-zip')));
  fs.writeFileSync(path.join(legacy.root, '.lur-qa'), 'disposable\n', { flag: 'wx' });
  await legacy.start('/install/index.php');
  await install(legacy, dbLegacy);
  // The isolated endpoint signs with a one-off key: the site trusts it the same way the rehearsals did (config constant).
  fs.appendFileSync(path.join(legacy.root, 'config/config.php'), `\nif (!defined('LICENSE_PUBKEY_B64')) define('LICENSE_PUBKEY_B64', '${fs.readFileSync(path.join(keys, 'sign-public.b64'), 'utf8').trim()}');\n`);
  check(lib.versionOf(legacy.root) === cfg.oldVersion, `legacy site runs the official v${cfg.oldVersion} package (MySQL ${mysql.version.replace(/^.*Ver /, '').split(' ')[0]}, database ${dbLegacy})`, lib.versionOf(legacy.root));
  const seeded = fixture(legacy, ['seed'], 'legacy-1-seeded-v233');
  check(seeded.zh.draft_duplicate_ids.length === 7 && seeded.en.draft_duplicate_ids.length === 0 && seeded.zh.channel.translation_group_id === seeded.en.id
      && seeded.en.revisions.length >= 2 && seeded.zh.revisions.length >= 2 && seeded.home.history_count >= 1 && seeded.denied.includes('style_presets') && seeded.pending.length === 0,
    'legacy data on v2.3.3: zh-CN default + en; About pages linked, both published with history, Chinese draft repeats 7 IDs; homepage published with history; style presets denied (free site); nothing pending',
    { dup: seeded.zh.draft_duplicate_ids, revisions: [seeded.en.revisions.length, seeded.zh.revisions.length], home_history: seeded.home.history_count, denied: seeded.denied });
  const snapshotFile = path.join(states, 'legacy-snapshot-seeded-v233.json');
  fixture(legacy, ['snapshot', snapshotFile]);
  const dumpFile = path.join(work, 'legacy-seeded.sql');
  mysql.dump(dbLegacy, dumpFile);
  report.seed = { database: dbLegacy, dump_sha256: lib.sha256File(dumpFile), dump_bytes: fs.statSync(dumpFile).size, state: 'states/legacy-1-seeded-v233.json', snapshot: 'states/legacy-snapshot-seeded-v233.json' };

  // ── reproduction on a byte-for-byte clone of the seeded site (files + database), still v2.3.3 ──
  let repro = null;
  if (!argv['skip-repro']) {
    mysql.load(dbRepro, dumpFile);
    const reproRoot = path.join(work, 'repro-site');
    fs.cpSync(legacy.root, reproRoot, { recursive: true });
    repro = await newSite('repro', reproRoot);
    const configFile = path.join(reproRoot, 'config/config.php');
    fs.writeFileSync(configFile, fs.readFileSync(configFile, 'utf8').replace(`'${dbLegacy}'`, `'${dbRepro}'`));
    mysql.query(`UPDATE yikai_settings SET value='${repro.url}' WHERE \`key\`='site_url'`, { db: dbRepro });
    fs.rmSync(path.join(reproRoot, 'storage/cache'), { recursive: true, force: true });
    await repro.start();
    const reproState = fixture(repro, ['state'], 'repro-1-cloned-v233');
    check(reproState.zh.draft_sha256 === seeded.zh.draft_sha256 && reproState.home.draft_sha256 === seeded.home.draft_sha256 && lib.versionOf(reproRoot) === cfg.oldVersion,
      `reproduction clone: same files and data as the seeded legacy site (database ${dbRepro}), v${cfg.oldVersion}`);
  }

  browser = await chromium.launch();
  const ctx = (site, label) => ({ site, label, browser, password: adminPassword, out, screens, fixture: (args, l) => fixture(site, args, l ? `${label}-${l}` : undefined), say });
  if (argv.keep === 'prepare') return keepAlive({ legacy, repro, proxy });

  if (repro) {
    report.phases.repro = { version: cfg.oldVersion, about: await require('./about-scenario')(ctx(repro, 'repro-v233')), home: await require('./home-scenario')(ctx(repro, 'repro-v233')),
      slider: await require('./slider-scenario')(ctx(repro, 'repro-v233')) };
    report.phases.repro.php_problems = repro.phpProblems().slice(0, 40);
    await repro.stop();
  }

  // ── upgrade the seeded legacy site through the admin online upgrade page ──
  const before = fixture(legacy, ['state'], 'legacy-2-before-upgrade-v233');
  check(before.zh.draft_sha256 === seeded.zh.draft_sha256 && before.home.published_sha256 === seeded.home.published_sha256, 'legacy site untouched since seeding (the reproduction ran on the clone)');
  report.phases.upgrade = await require('./upgrade-ui')({ ...ctx(legacy, 'upgrade'), from: cfg.oldVersion, to: cfg.target, check, note, proxy });
  const after = fixture(legacy, ['state'], 'legacy-3-after-upgrade-v236');
  check(lib.versionOf(legacy.root) === cfg.target && after.version === cfg.target && after.pending.length === 0, `legacy site now runs v${cfg.target}; nothing pending`, { version: after.version, pending: after.pending });
  for (const lang of ['en', 'zh']) {
    const a = seeded[lang]; const b = after[lang];
    check(a.draft_sha256 === b.draft_sha256 && a.published_sha256 === b.published_sha256 && a.draft_table_published_sha256 === b.draft_table_published_sha256
      && a.channel_content_sha256 === b.channel_content_sha256 && JSON.stringify(a.revisions) === JSON.stringify(b.revisions) && JSON.stringify(a.channel) === JSON.stringify(b.channel),
      `upgrade kept the ${lang === 'en' ? 'English' : 'Chinese'} About page byte for byte: draft${lang === 'zh' ? ' (7 repeated IDs still stored)' : ''}, published snapshot, rendered page, ${a.revisions.length} revisions, translation link`,
      { draft: [a.draft_sha256, b.draft_sha256], published: [a.published_sha256, b.published_sha256], revisions: [a.revisions.length, b.revisions.length] });
  }
  check(JSON.stringify(seeded.home) === JSON.stringify({ ...after.home }), 'upgrade kept the homepage draft, published document, history and homepage settings byte for byte', { before: seeded.home, after: after.home });
  const cmp = fixture(legacy, ['compare', snapshotFile], 'legacy-4-compare-after-upgrade');
  const upgradeKey = /^(auto_upgrade_|update_|upgrade_|last_upgrade|cms_version$|migrat|mig_|install_identity$|theme_updates_known$|lang_pack|sched_sweep_at$|cron_last_run$|site_health_last$|html_cache_|sidebar_pending)/;
  const unexpectedSettings = Object.keys(cmp.settings_changed).filter((k) => !upgradeKey.test(k));
  const newTables = Object.entries(cmp.tables_changed).filter(([, v]) => v.before === null).map(([k]) => k);
  // 最近使用 (admin_menu_usage) counts the signed-in admin's visits to pages that have a sidebar entry. The rehearsal's own
  // visits to the upgrade pages are expected there; any other row (another admin, another page, a deleted row) is not.
  const menu = cmp.tables_changed.admin_menu_usage;
  const visited = report.phases.upgrade.admin_pages || [];
  const menuFromRehearsal = !!menu && Array.isArray(menu.detail) && menu.detail.length > 0 && menu.before !== null && menu.after >= menu.before
    && menu.detail.every((r) => !r.deleted && Number(r.admin_id) === menu.upgrade_admin && visited.includes(new URL(r.url, legacy.url).pathname));
  if (menu) {
    check(menuFromRehearsal, `admin_menu_usage: the only change is the upgrading admin's 最近使用 entries for the upgrade pages this rehearsal opened (${visited.join(', ')})`,
      { before: menu.before, after: menu.after, rows: menu.detail, upgrade_admin: menu.upgrade_admin, visited });
  }
  const changedTables = Object.keys(cmp.tables_changed).filter((t) => !newTables.includes(t) && !(t === 'admin_menu_usage' && menuFromRehearsal));
  let cachedIndex = null;
  try { cachedIndex = JSON.parse((cmp.settings_changed.lang_pack_index || {}).after || 'null'); } catch {}
  check(!!cachedIndex && JSON.stringify(cachedIndex.packs) === JSON.stringify(langPacks) && cachedIndex.fetched_at > 0,
    `language-pack index: the update check fetched it from down.yikai.cn and cached all ${Object.keys(langPacks).length} packs (lang_pack_index)`, { cached: cachedIndex });
  check(changedTables.length === 0 && unexpectedSettings.length === 0,
    `upgrade changed no existing table row (${cmp.tables_compared} tables; new: ${newTables.join(', ') || 'none'}) and only upgrade bookkeeping settings`, { changedTables, unexpectedSettings, newTables, settings: Object.keys(cmp.settings_changed) });
  if (argv.keep === 'upgrade') return keepAlive({ legacy, repro: null, proxy });

  // ── the same scenarios on the upgraded site ──
  report.phases.upgraded = { version: cfg.target, about: await require('./about-scenario')(ctx(legacy, 'upgraded-v236')), home: await require('./home-scenario')(ctx(legacy, 'upgraded-v236')),
    slider: await require('./slider-scenario')(ctx(legacy, 'upgraded-v236')) };
  report.phases.upgraded.php_problems = legacy.phpProblems();
  check(report.phases.upgraded.php_problems.length === 0, 'upgraded site: no PHP errors or warnings in the server logs', report.phases.upgraded.php_problems.slice(0, 10));
  const proxied = proxy.requests();
  report.network = { proxy_requests: proxied.length, refused: proxied.filter((r) => r.refused), hosts: [...new Set(proxied.map((r) => r.host || r.kind))] };
  check(report.network.refused.length === 0, 'network: the sites contacted nothing but the substituted update server and language-pack index', report.network.refused.slice(0, 10));
  const downloads = proxied.filter((r) => r.kind === 'tls' && r.host === DOWNLOAD_HOST);
  report.network.lang_index = downloads;
  check(downloads.length > 0 && downloads.every((r) => r.method === 'GET' && r.path === LANG_INDEX_PATH && r.status === 200),
    `language packs: down.yikai.cn served only ${LANG_INDEX_PATH} (${downloads.length} fetch(es)); no pack download, because the sites use only bundled languages (zh-CN, en)`, downloads.slice(0, 10));
  for (const phase of ['repro', 'upgraded']) {
    const p = report.phases[phase];
    if (!p) continue;
    for (const s of ['about', 'home', 'slider']) say(`${phase} ${s}: ${p[s].checks.filter((c) => c.ok).length}/${p[s].checks.length} checks pass${p[s].aborted ? ' (aborted: ' + p[s].aborted.slice(0, 200) + ')' : ''}`);
  }
}

async function keepAlive(sites) {
  const session = { work, password: adminPassword, mysql_port: mysql.port, datadir: mysql.datadir,
    sites: Object.fromEntries(Object.entries(sites).filter(([k, v]) => v && v.url).map(([k, v]) => [k, { url: v.url, root: v.root }])), proxy_port: sites.proxy.port };
  fs.writeFileSync(path.join(work, 'session.json'), JSON.stringify(session, null, 2));
  say('KEEP: session at ' + path.join(work, 'session.json') + ' — create ' + path.join(work, 'stop') + ' to end');
  await lib.waitFor(async () => ({ ok: fs.existsSync(path.join(work, 'stop')) }), 'stop file', 24 * 3600 * 1000, 1000);
}

(async () => {
  let failed = null;
  try {
    await main();
  } catch (e) {
    failed = String(e && e.stack || e);
    check(false, 'run aborted', failed);
  } finally {
    try { if (browser) await browser.close(); } catch {}
    for (const s of servers.reverse()) { try { await s.kill(); } catch {} }
    if (mysql) report.mysql_cleanup = await mysql.stop();
    await lib.sleep(1000);
    if (!argv['keep-files']) {
      try { fs.rmSync(work, { recursive: true, force: true, maxRetries: 5 }); } catch (e) { note('cleanup failed: ' + e.message); }
      report.work_removed = !fs.existsSync(work);
    }
    report.finished = new Date().toISOString();
    report.harness_passed = report.checks.every((c) => c.ok);
    writeJson(path.join(out, 'report.json'), report);
    say((report.harness_passed ? 'HARNESS PASSED ' : 'HARNESS FAILED ') + report.checks.filter((c) => c.ok).length + '/' + report.checks.length);
    consoleLog.end();
    process.exitCode = report.harness_passed ? 0 : 1;
  }
})();
