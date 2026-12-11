<?php
/**
 * Concurrent component publishing acceptance (roadmap §4.2 item 4, Builder plan item 10).
 *
 * Test-only. Runs in a disposable copied site (tests/e2e/run-blox-publish-race-mysql.js) against an owned,
 * throwaway MySQL instance. Every publish goes through BloxTemplateModel::publishDraft, the same model entry
 * point the admin routes reach, from separate PHP processes with their own connections and admin IDs:
 *   - mode "list": bare autocommit call, as admin/blox_templates.php does for components;
 *   - mode "api":  wrapped in db()->beginTransaction()/commit(), as admin/blox_template_api.php does.
 *
 * Overlap is proven by observation, never assumed from timing: the parent holds InnoDB row locks on the
 * templates being published, starts both workers, and releases the locks only after information_schema shows
 * BOTH worker connections in LOCK WAIT on those rows (by then each worker has already read the row and run the
 * cycle check, because publishDraft reads before its first write). No application code is hooked or slowed.
 *
 * Exit codes of "run": 0 = every invariant held; 1 = a race invariant was violated (confirmed defect);
 * 2 = inconclusive (serial baseline failed, overlap not observed, or a worker crashed).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);
define('ROOT_PATH', dirname(__DIR__, 2));
if (!str_starts_with(basename(ROOT_PATH), 'yikai-e2e-')) throw new RuntimeException('Disposable site required');
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/models/autoload.php';
require_once ROOT_PATH . '/includes/builder/bootstrap.php';   // as the admin builder pages load it
require_once ROOT_PATH . '/includes/builder/BloxComponents.php';
if (DB_DRIVER !== 'mysql' || !str_starts_with(DB_NAME, 's104_blox_race_') || DB_HOST !== '127.0.0.1' || (int) DB_PORT < 33080) {
    throw new RuntimeException('Disposable connection required');
}
$canonical = static fn(string $path): string => strtolower(str_replace('\\', '/', rtrim($path, '/\\')));
$expectedDatadir = (string) getenv('YK_BLOX_RACE_DATADIR');
if ($expectedDatadir === '' || $canonical((string) db()->fetchColumn('SELECT @@datadir')) !== $canonical($expectedDatadir)) {
    throw new RuntimeException('Wrong MySQL datadir');
}
db()->execute('SET SESSION innodb_lock_wait_timeout = 30');
$action = $argv[1] ?? '';
$T = DB_PREFIX . 'blox_templates';
$R = DB_PREFIX . 'blox_component_revisions';

/** Release builds of the editor: one root container holding a heading and, optionally, one nested instance. */
$master = static function (string $title, ?string $innerUuid = null): string {
    $children = [['id' => 'e_title', 'type' => 'heading', 'data' => ['text' => $title, 'level' => 'h3']]];
    if ($innerUuid !== null) {
        $children[] = ['id' => 'e_inner', 'type' => 'component', 'data' => ['component' => $innerUuid, 'props' => []]];
    }
    return json_encode([
        'schema' => 1,
        'settings' => ['component' => ['props' => [
            ['key' => 'title', 'type' => 'text', 'label' => 'Title', 'default' => $title, 'targets' => [['node' => 'e_title', 'field' => 'text']]],
        ]]],
        'sections' => [[
            'id' => 's_card', 'type' => 'section', 'settings' => [],
            'columns' => [['id' => 'c_card', 'elements' => [[
                'id' => 'e_root', 'type' => 'container', 'data' => ['children' => $children],
            ]]]],
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
};

if ($action === 'worker') {
    // One admin publishing from its own process and connection. No barrier here: the DB lock is the barrier.
    $job = json_decode((string) file_get_contents((string) $argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $_SESSION = ['admin_id' => (int) $job['admin'], 'admin_username' => 'race-admin-' . (int) $job['admin']];
    $connection = (int) db()->fetchColumn('SELECT CONNECTION_ID()');
    file_put_contents($job['ready'], json_encode(['connection' => $connection, 'pid' => getmypid()], JSON_THROW_ON_ERROR));
    $started = microtime(true);
    $out = ['admin' => (int) $job['admin'], 'template' => (int) $job['id'], 'mode' => $job['mode'], 'connection' => $connection, 'pid' => getmypid()];
    try {
        if ($job['mode'] === 'api') {
            db()->beginTransaction();
            try {
                bloxTemplateModel()->publishDraft((int) $job['id']);
                db()->commit();
            } catch (Throwable $e) {
                db()->rollback();
                throw $e;
            }
        } else {
            bloxTemplateModel()->publishDraft((int) $job['id']);
        }
        $out['ok'] = true;
    } catch (Throwable $e) {
        $out['ok'] = false;
        $out['error'] = $e->getMessage();
        $out['error_class'] = get_class($e);
    }
    $out['elapsed_ms'] = (int) round((microtime(true) - $started) * 1000);
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit(0);
}

$server = static fn(): array => [
    'version' => (string) db()->fetchColumn('SELECT VERSION()'),
    'version_comment' => (string) db()->fetchColumn('SELECT @@version_comment'),
    'isolation' => (string) db()->fetchColumn('SELECT @@GLOBAL.transaction_isolation'),
    'autocommit' => (int) db()->fetchColumn('SELECT @@GLOBAL.autocommit'),
    'innodb_lock_wait_timeout_global' => (int) db()->fetchColumn('SELECT @@GLOBAL.innodb_lock_wait_timeout'),
    'database' => DB_NAME,
    'port' => (int) DB_PORT,
];

if ($action === 'provision') {
    if (db()->fetchAll('SHOW TABLES') !== []) throw new RuntimeException('An empty database is required');
    db()->getPdo()->exec((string) file_get_contents(ROOT_PATH . '/install/sql/mysql.sql'));
    $revisionIndexes = db()->fetchAll('SHOW INDEX FROM ' . $R);
    echo json_encode([
        'server' => $server(),
        'schema' => 'install/sql/mysql.sql of this checkout',
        'tables' => count(db()->fetchAll('SHOW TABLES')),
        // Recorded so the report states exactly which constraint (if any) protected the revisions.
        'revision_indexes' => array_map(static fn(array $r): array => ['key' => $r['Key_name'], 'column' => $r['Column_name'], 'non_unique' => (int) $r['Non_unique']], $revisionIndexes),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit(0);
}

if ($action === 'migration') {
    // Replays the 20261212 unique-revision migration on this MySQL server against a 2.4.0-shaped revisions table
    // (plain index) that holds the duplicate pair concurrent publishing used to leave. Exit 0 = every check held.
    $migration = require ROOT_PATH . '/migrations/20261212_blox_component_revision_unique.php';
    $indexes = static fn(): array => array_map(
        static fn(array $r): array => ['key' => $r['Key_name'], 'column' => $r['Column_name'], 'non_unique' => (int) $r['Non_unique']],
        db()->fetchAll('SHOW INDEX FROM ' . $R)
    );
    if (db()->fetchAll("SHOW INDEX FROM {$R} WHERE Key_name = 'uk_blox_component_rev'") !== []) {
        db()->execute("ALTER TABLE {$R} DROP INDEX uk_blox_component_rev, ADD INDEX idx_blox_component_rev (component_uuid, version)");
    }
    $legacyIndexes = $indexes();
    $uuid = 'cmp_' . bin2hex(random_bytes(8));
    foreach ([[1, 'v1', 1], [2, 'v2-first', 101], [2, 'v2-second', 102], [3, 'v3', 1]] as [$version, $snapshot, $admin]) {
        db()->insert('blox_component_revisions', ['component_uuid' => $uuid, 'version' => $version, 'snapshot' => $snapshot, 'admin_id' => $admin, 'created_at' => time()]);
    }
    $rowsBefore = (int) db()->fetchColumn("SELECT COUNT(*) FROM {$R}");
    $checkBefore = ($migration['check'])();
    $message = ($migration['php'])();
    $rowsAfter = (int) db()->fetchColumn("SELECT COUNT(*) FROM {$R}");
    $kept = db()->fetchAll("SELECT version, snapshot, admin_id FROM {$R} WHERE component_uuid = ? ORDER BY version", [$uuid]);
    $duplicateGroups = (int) db()->fetchColumn("SELECT COUNT(*) FROM (SELECT 1 FROM {$R} GROUP BY component_uuid, version HAVING COUNT(*) > 1) d");
    $afterIndexes = $indexes();
    $refused = null;
    try {
        db()->insert('blox_component_revisions', ['component_uuid' => $uuid, 'version' => 2, 'snapshot' => 'again', 'admin_id' => 1, 'created_at' => time()]);
    } catch (PDOException $e) {
        $refused = (string) ($e->errorInfo[1] ?? $e->getCode());
    }
    $rerun = ($migration['php'])();
    $checks = [];
    $check = static function (bool $ok, string $label, array $detail = []) use (&$checks): void { $checks[] = ['ok' => $ok, 'label' => $label] + ($detail ? ['detail' => $detail] : []); };
    $check($checkBefore === false, 'check() reports the 2.4.0 table as pending');
    $check($message === '已清理 1 份同号重复修订并加唯一索引', 'migration removed exactly the one duplicate', ['message' => $message]);
    $check($rowsAfter === $rowsBefore - 1, 'only the duplicate row was removed', ['before' => $rowsBefore, 'after' => $rowsAfter]);
    $check(array_column($kept, 'snapshot') === ['v1', 'v2-second', 'v3'], 'the newest row of the duplicate pair survived', ['kept' => $kept]);
    $check($duplicateGroups === 0, 'no duplicate (uuid, version) group remains', ['groups' => $duplicateGroups]);
    $check(in_array(['key' => 'uk_blox_component_rev', 'column' => 'version', 'non_unique' => 0], $afterIndexes, true)
        && !in_array('idx_blox_component_rev', array_column($afterIndexes, 'key'), true), 'unique index replaced the plain one', ['indexes' => $afterIndexes]);
    $check(($migration['check'])() === true, 'check() reports the migration as applied');
    $check($refused === '1062', 'a further duplicate insert is refused with ER_DUP_ENTRY', ['error' => $refused]);
    $check($rerun === '唯一索引已存在', 'a second run is a no-op', ['message' => $rerun]);
    $failed = array_filter($checks, static fn(array $c): bool => !$c['ok']);
    echo json_encode(['server' => $server(), 'legacy_indexes' => $legacyIndexes, 'checks' => $checks, 'exit' => $failed === [] ? 0 : 1],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit($failed === [] ? 0 : 1);
}

if ($action !== 'run') {
    fwrite(STDERR, "usage: provision | run | migration | worker <job.json>\n");
    exit(2);
}

// ── parent: scenarios ────────────────────────────────────────────────────────────────────────────

$_SESSION = ['admin_id' => 1, 'admin_username' => 'race-setup'];
$parentConnection = (int) db()->fetchColumn('SELECT CONNECTION_ID()');
$stemBase = ROOT_PATH . '/storage/blox-race-' . bin2hex(random_bytes(4));

$create = static function (string $name, string $json): array {
    $model = bloxTemplateModel();
    $id = $model->createDraft('component', $name, BloxComponents::processMaster($json, 'tpl0')['json']);
    $model->publishDraft($id);
    BloxComponents::resetForTests();
    $uuid = (string) json_decode((string) $model->find($id)['metadata'], true)['component']['uuid'];
    return ['id' => $id, 'uuid' => $uuid];
};
$setDraft = static function (int $id, string $json): void {
    bloxTemplateModel()->updateDraft($id, BloxComponents::processMaster($json, 'tpl' . $id)['json'], []);
};

/** Rows and revisions of the given templates, with hashes instead of document bodies. */
$snapshot = static function (array $ids) use ($T, $R): array {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $rows = db()->fetchAll("SELECT id, status, metadata, draft_data, published_data, updated_at, published_at FROM {$T} WHERE id IN ({$in}) ORDER BY id", $ids);
    $templates = [];
    $uuids = [];
    foreach ($rows as $row) {
        $component = json_decode((string) $row['metadata'], true)['component'] ?? [];
        $published = json_decode((string) $row['published_data'], true);
        $sections = is_array($published['sections'] ?? null) ? $published['sections'] : (is_array($published) ? $published : []);
        $root = BloxComponents::rootElement($sections);
        $uuids[] = (string) ($component['uuid'] ?? '');
        $templates[] = [
            'id' => (int) $row['id'],
            'uuid' => (string) ($component['uuid'] ?? ''),
            'status' => (int) $row['status'],
            'metadata_version' => (int) ($component['version'] ?? 0),
            'published_sha256' => hash('sha256', (string) $row['published_data']),
            'draft_sha256' => hash('sha256', (string) $row['draft_data']),
            'published_dependencies' => $root === null ? [] : BloxComponents::directDependencies([$root]),
        ];
    }
    $uin = implode(',', array_fill(0, count($uuids), '?'));
    $revisions = array_map(static fn(array $r): array => [
        'id' => (int) $r['id'], 'uuid' => (string) $r['component_uuid'], 'version' => (int) $r['version'],
        'admin_id' => (int) $r['admin_id'], 'snapshot_sha256' => hash('sha256', (string) $r['snapshot']),
    ], db()->fetchAll("SELECT id, component_uuid, version, admin_id, snapshot FROM {$R} WHERE component_uuid IN ({$uin}) ORDER BY id", $uuids));
    return ['templates' => $templates, 'revisions' => $revisions];
};

/** Published component graph of the whole site: does any published master reach itself? */
$publishedCycles = static function () use ($T): array {
    $graph = [];
    foreach (db()->fetchAll("SELECT published_data, metadata FROM {$T} WHERE type = 'component' AND status = 1") as $row) {
        $uuid = (string) (json_decode((string) $row['metadata'], true)['component']['uuid'] ?? '');
        $published = json_decode((string) $row['published_data'], true);
        $sections = is_array($published['sections'] ?? null) ? $published['sections'] : (is_array($published) ? $published : []);
        $root = BloxComponents::rootElement($sections);
        $graph[$uuid] = $root === null ? [] : BloxComponents::directDependencies([$root]);
    }
    $cycles = [];
    foreach (array_keys($graph) as $start) {
        $stack = [[$start, [$start]]];
        while ($stack !== []) {
            [$node, $path] = array_pop($stack);
            foreach ($graph[$node] ?? [] as $next) {
                if ($next === $start) {
                    $cycles[] = implode(' -> ', array_merge($path, [$start]));
                } elseif (!in_array($next, $path, true) && count($path) < 16) {
                    $stack[] = [$next, array_merge($path, [$next])];
                }
            }
        }
    }
    return array_values(array_unique($cycles));
};

/** Start one worker process; returns its handle. */
$spawn = static function (array $job) use ($stemBase): array {
    $stem = $stemBase . '-' . $job['label'];
    $job['ready'] = $stem . '.ready.json';
    file_put_contents($stem . '.job.json', json_encode($job, JSON_THROW_ON_ERROR));
    $pipes = [];
    $proc = proc_open([PHP_BINARY, __FILE__, 'worker', $stem . '.job.json'],
        [0 => ['pipe', 'r'], 1 => ['file', $stem . '.out.json', 'w'], 2 => ['file', $stem . '.err.log', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Worker startup failed');
    fclose($pipes[0]);
    return ['proc' => $proc, 'stem' => $stem, 'ready' => $job['ready'], 'admin' => $job['admin']];
};
$readyConnection = static function (array $worker): ?int {
    if (!is_file($worker['ready'])) return null;
    $signal = json_decode((string) file_get_contents($worker['ready']), true);
    return isset($signal['connection']) ? (int) $signal['connection'] : null;
};
/** Wait for a worker to exit (bounded) and return its result plus exit code. */
$finish = static function (array $worker): array {
    $deadline = microtime(true) + 60;
    while (($status = proc_get_status($worker['proc']))['running'] && microtime(true) < $deadline) usleep(10000);
    if ($status['running']) {
        proc_terminate($worker['proc']);
        proc_close($worker['proc']);
        return ['admin' => $worker['admin'], 'exit' => null, 'crashed' => 'deadline exceeded'];
    }
    proc_close($worker['proc']);
    $raw = (string) @file_get_contents($worker['stem'] . '.out.json');
    $result = json_decode($raw, true);
    $stderr = trim((string) @file_get_contents($worker['stem'] . '.err.log'));
    if (!is_array($result)) {
        return ['admin' => $worker['admin'], 'exit' => $status['exitcode'], 'crashed' => substr($stderr . $raw, -2000)];
    }
    return $result + ['exit' => $status['exitcode']] + ($stderr !== '' ? ['stderr' => substr($stderr, -2000)] : []);
};

/**
 * Serial: each worker runs to completion before the next starts.
 * Overlap: the parent locks every template row FOR UPDATE, starts every worker, waits until information_schema shows each
 * worker connection in LOCK WAIT behind the parent's transaction, records that evidence, then commits.
 */
$execute = static function (array $jobs, ?array $lockIds) use ($spawn, $readyConnection, $finish, $T, $parentConnection): array {
    if ($lockIds === null) {
        $results = [];
        foreach ($jobs as $job) $results[] = $finish($spawn($job));
        return ['results' => $results, 'overlap' => null];
    }
    $db = db();
    $db->beginTransaction();
    // The barrier holds every template row through both access paths (the type index and the primary key), so a
    // worker's first lock request waits on the parent whichever path its statement takes: the target rows'
    // UPDATE (unlocked code) or a lock over all component rows (a publish that serialises).
    $db->fetchAll("SELECT id FROM {$T} FORCE INDEX (idx_blox_templates_type) WHERE type = 'component' FOR UPDATE");
    $db->fetchAll("SELECT id FROM {$T} FOR UPDATE");
    $in = implode(',', array_fill(0, count($lockIds), '?'));
    $locked = $db->fetchAll("SELECT id FROM {$T} WHERE id IN ({$in}) ORDER BY id FOR UPDATE", $lockIds);
    $running = [];
    $overlap = ['parent_connection' => $parentConnection, 'locked_ids' => array_map('intval', array_column($locked, 'id')),
        'locked_component_rows' => (int) $db->fetchColumn("SELECT COUNT(*) FROM {$T} WHERE type = 'component'"), 'observed' => false];
    try {
        foreach ($jobs as $job) $running[] = $spawn($job);
        $deadline = microtime(true) + 15;
        do {
            $connections = array_values(array_filter(array_map($readyConnection, $running), static fn($c) => $c !== null));
            if (count($connections) === count($running)) {
                $places = implode(',', array_fill(0, count($connections), '?'));
                $waits = $db->fetchAll(
                    "SELECT r.trx_mysql_thread_id AS waiting_connection, r.trx_id AS waiting_trx, r.trx_state AS state, r.trx_query AS waiting_query,
                            b.trx_mysql_thread_id AS blocking_connection, b.trx_id AS blocking_trx, l.lock_table, l.lock_index, l.lock_mode, l.lock_data
                       FROM information_schema.innodb_lock_waits w
                       JOIN information_schema.innodb_trx r ON r.trx_id = w.requesting_trx_id
                       JOIN information_schema.innodb_trx b ON b.trx_id = w.blocking_trx_id
                       JOIN information_schema.innodb_locks l ON l.lock_id = w.requested_lock_id
                      WHERE r.trx_mysql_thread_id IN ({$places})",
                    $connections
                );
                $blockedByParent = array_unique(array_map(
                    static fn(array $w): int => (int) $w['waiting_connection'],
                    array_filter($waits, static fn(array $w): bool => (int) $w['blocking_connection'] === $parentConnection && $w['state'] === 'LOCK WAIT')
                ));
                $overlap['worker_connections'] = $connections;
                $overlap['lock_waits'] = $waits;
                if (count($blockedByParent) === count($running)) {
                    $overlap['observed'] = true;
                    break;
                }
            }
            // Observer interval only; the outcome never depends on it. It must exceed 100 ms: InnoDB refreshes the
            // information_schema.innodb_trx/innodb_locks cache only after 100 ms without a read, so faster polling
            // keeps reading a frozen snapshot (seen on 5.7.26 in run-2).
            usleep(200000);
        } while (microtime(true) < $deadline);
        if (!$overlap['observed']) {
            $overlap['raw_innodb_trx'] = $db->fetchAll('SELECT trx_id, trx_state, trx_mysql_thread_id, trx_query FROM information_schema.innodb_trx');
        }
        $db->commit();
        $results = [];
        foreach ($running as $worker) $results[] = $finish($worker);
        return ['results' => $results, 'overlap' => $overlap];
    } finally {
        if ($db->getPdo()->inTransaction()) $db->rollback();
        foreach ($running as $worker) if (is_resource($worker['proc'])) { proc_terminate($worker['proc']); proc_close($worker['proc']); }
    }
};

$scenarios = [];
$sameMaster = static function (string $mode, bool $race) use ($create, $setDraft, $master, $execute, $snapshot): array {
    $tag = ($race ? 'race' : 'serial') . '-' . $mode;
    $c = $create("Same master {$tag}", $master("Card {$tag} v1"));
    $setDraft($c['id'], $master("Card {$tag} v2"));
    $before = $snapshot([$c['id']]);
    $jobs = [
        ['label' => "{$tag}-same-101", 'admin' => 101, 'id' => $c['id'], 'mode' => $mode],
        ['label' => "{$tag}-same-102", 'admin' => 102, 'id' => $c['id'], 'mode' => $mode],
    ];
    $run = $execute($jobs, $race ? [$c['id']] : null);
    $after = $snapshot([$c['id']]);
    $checks = [];
    $check = static function (bool $ok, string $label, array $detail = []) use (&$checks): void { $checks[] = ['ok' => $ok, 'label' => $label] + ($detail ? ['detail' => $detail] : []); };
    $succeeded = count(array_filter($run['results'], static fn(array $r): bool => ($r['ok'] ?? false) === true));
    $new = array_values(array_filter($after['revisions'], static fn(array $r): bool => !in_array($r['id'], array_column($before['revisions'], 'id'), true)));
    $versions = array_column($after['revisions'], 'version');
    $ordered = $versions;
    $increasing = true;
    for ($i = 1; $i < count($ordered); $i++) if ($ordered[$i] <= $ordered[$i - 1]) $increasing = false;
    $row = $after['templates'][0];
    $latest = $after['revisions'] === [] ? null : array_reduce($after['revisions'], static fn(?array $carry, array $r): array => $carry === null || $r['version'] > $carry['version'] || ($r['version'] === $carry['version'] && $r['id'] > $carry['id']) ? $r : $carry);
    $check($succeeded === 2, 'both publishers succeeded', ['succeeded' => $succeeded]);
    $check(count($new) === $succeeded, 'one new revision per successful publish', ['new_revisions' => count($new)]);
    $check(count($versions) === count(array_unique($versions)), 'revision versions are unique', ['versions' => $versions]);
    $check($increasing, 'revision versions strictly increase in insertion order', ['versions_by_id' => $ordered]);
    $check($row['metadata_version'] === 1 + $succeeded, 'published version advanced once per successful publish', ['metadata_version' => $row['metadata_version'], 'expected' => 1 + $succeeded]);
    $check($latest !== null && $row['metadata_version'] === $latest['version'], 'published version equals the newest revision version', ['metadata_version' => $row['metadata_version'], 'newest_revision' => $latest['version'] ?? null]);
    $check($latest !== null && $row['published_sha256'] === $latest['snapshot_sha256'], 'published document equals the newest revision snapshot');
    $admins = array_column($new, 'admin_id');
    sort($admins);
    $check($admins === [101, 102], 'new revisions record both distinct admin IDs', ['admin_ids' => array_column($new, 'admin_id')]);
    return ['scenario' => 'same-master', 'mode' => $mode, 'kind' => $race ? 'overlap' : 'serial', 'template' => $c] + $run + ['before' => $before, 'after' => $after, 'checks' => $checks];
};
$reciprocal = static function (string $mode, bool $race) use ($create, $setDraft, $master, $execute, $snapshot, $publishedCycles): array {
    $tag = ($race ? 'race' : 'serial') . '-' . $mode;
    $a = $create("Reciprocal A {$tag}", $master("A {$tag}"));
    $b = $create("Reciprocal B {$tag}", $master("B {$tag}"));
    $setDraft($a['id'], $master("A {$tag} with B", $b['uuid']));
    $setDraft($b['id'], $master("B {$tag} with A", $a['uuid']));
    $before = $snapshot([$a['id'], $b['id']]);
    $jobs = [
        ['label' => "{$tag}-cycle-101", 'admin' => 101, 'id' => $a['id'], 'mode' => $mode],
        ['label' => "{$tag}-cycle-102", 'admin' => 102, 'id' => $b['id'], 'mode' => $mode],
    ];
    $run = $execute($jobs, $race ? [$a['id'], $b['id']] : null);
    $after = $snapshot([$a['id'], $b['id']]);
    $cycles = array_values(array_filter($publishedCycles(), static fn(string $c): bool => str_contains($c, $a['uuid']) || str_contains($c, $b['uuid'])));
    $checks = [];
    $check = static function (bool $ok, string $label, array $detail = []) use (&$checks): void { $checks[] = ['ok' => $ok, 'label' => $label] + ($detail ? ['detail' => $detail] : []); };
    $outcomes = array_map(static fn(array $r): string => ($r['ok'] ?? false) ? 'published' : (($r['error'] ?? '') === __('blox_component_cycle') ? 'refused: cycle' : 'error: ' . ($r['error'] ?? $r['crashed'] ?? '?')), $run['results']);
    $check($cycles === [], 'no published component cycle', ['cycles' => $cycles]);
    $check(count(array_filter($outcomes, static fn(string $o): bool => $o === 'published')) === 1, 'exactly one of the reciprocal publishes succeeded', ['outcomes' => $outcomes]);
    $check(in_array('refused: cycle', $outcomes, true), 'the other publish was refused with the cycle message', ['outcomes' => $outcomes]);
    return ['scenario' => 'reciprocal', 'mode' => $mode, 'kind' => $race ? 'overlap' : 'serial', 'templates' => ['A' => $a, 'B' => $b], 'cycles' => $cycles] + $run + ['before' => $before, 'after' => $after, 'checks' => $checks];
};

// Serial baseline first (proves the harness and the single-admin behaviour), then the observed overlaps.
foreach (['list', 'api'] as $mode) {
    $scenarios[] = $sameMaster($mode, false);
    $scenarios[] = $reciprocal($mode, false);
}
foreach (['list', 'api'] as $mode) {
    $scenarios[] = $sameMaster($mode, true);
    $scenarios[] = $reciprocal($mode, true);
}

$inconclusive = [];
$violations = [];
foreach ($scenarios as $s) {
    $name = $s['scenario'] . '/' . $s['mode'] . '/' . $s['kind'];
    foreach ($s['results'] as $r) {
        if (isset($r['crashed']) || ($r['exit'] ?? 1) !== 0) $inconclusive[] = $name . ': worker ' . $r['admin'] . ' crashed';
    }
    if ($s['kind'] === 'overlap' && !($s['overlap']['observed'] ?? false)) $inconclusive[] = $name . ': overlap not observed';
    foreach ($s['checks'] as $c) {
        if (!$c['ok']) {
            if ($s['kind'] === 'serial') $inconclusive[] = $name . ': serial baseline failed: ' . $c['label'];
            else $violations[] = $name . ': ' . $c['label'];
        }
    }
}
$exit = $inconclusive !== [] ? 2 : ($violations !== [] ? 1 : 0);
foreach (glob($stemBase . '-*') ?: [] as $file) @unlink($file);
echo json_encode([
    'server' => $server(),
    'parent_connection' => $parentConnection,
    'php' => PHP_VERSION,
    'verdict' => ['exit' => $exit, 'meaning' => [0 => 'all invariants held', 1 => 'race invariant violated (confirmed defect)', 2 => 'inconclusive'][$exit],
        'violations' => $violations, 'inconclusive' => $inconclusive],
    'scenarios' => $scenarios,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
exit($exit);
