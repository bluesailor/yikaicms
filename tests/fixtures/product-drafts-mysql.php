<?php
/** Destructive fixtures are admitted only in an owned, disposable MySQL site. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
define('ROOT_PATH', dirname(__DIR__, 2));
if (!str_starts_with(basename(ROOT_PATH), 'yikai-e2e-')) throw new RuntimeException('Disposable site required');
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/models/autoload.php';
require ROOT_PATH . '/includes/ScheduledPublish.php';
require ROOT_PATH . '/includes/ProductEditDraft.php';
require_once ROOT_PATH . '/includes/ProductSpecs.php';
require ROOT_PATH . '/includes/Migrator.php';
require ROOT_PATH . '/includes/TranslationBatches.php';
if (DB_DRIVER !== 'mysql' || !str_starts_with(DB_NAME, 's103_product_') || DB_HOST !== '127.0.0.1' || (int) DB_PORT < 33080) {
    throw new RuntimeException('Disposable connection required');
}
$expected = (string) getenv('YK_PRODUCT_MYSQL_DATADIR');
$actual = (string) db()->fetchColumn('SELECT @@datadir');
$canonical = static fn(string $path): string => strtolower(str_replace('\\', '/', rtrim($path, '/\\')));
if ($expected === '' || $canonical($actual) !== $canonical($expected)) throw new RuntimeException('Wrong MySQL datadir');
db()->execute('SET SESSION innodb_lock_wait_timeout = 12');
$_SESSION = ['admin_id' => 1, 'admin_username' => 'draft-test-admin'];
const DRAFT_PROBE_ID = 90001;
$action = $argv[1] ?? '';
$output = [];
$checks = [];
$check = static function(bool $ok, string $label) use (&$checks): void { $checks[] = ['ok' => $ok, 'label' => $label]; };
$stateFile = ROOT_PATH . '/storage/product-mysql-baseline.json';
$tables = ['translation_batches', 'translation_batch_items', 'translation_batch_events', 'translation_links', 'product_spec_defs', 'product_spec_values'];
$hashes = static function(): array {
    $out = [];
    foreach (['products', 'contents', 'channels', 'users', 'roles', 'settings', 'metas', 'product_routes'] as $name) {
        $rows = db()->fetchAll('SELECT * FROM ' . DB_PREFIX . $name . ' ORDER BY id');
        $out[$name] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }
    return $out;
};

if ($action === 'provision') {
    if (db()->fetchAll('SHOW TABLES') !== []) throw new RuntimeException('An empty database is required');
    $sql = file_get_contents(ROOT_PATH . '/storage/v220-mysql.sql');
    db()->getPdo()->exec($sql);
    db()->execute("INSERT INTO " . DB_PREFIX . "products (id, title, slug, content, summary, lang, status, specs, cover, images, created_at, updated_at)
        VALUES (?, 'Original published product', 'mysql-draft-probe', '<p>Original body</p>', 'Original summary', 'zh-CN', 1, ?, '/assets/images/blox-templates/section-feature-grid.png', ?, 1, 1)",
        [DRAFT_PROBE_ID, '{"Power":"100 W"}', '["/assets/images/blox-templates/section-feature-grid.png"]']);
    $check(!db()->tableExists('translation_batches') && !db()->tableExists('translation_links') && !db()->tableExists('product_spec_values'), 'released v2.2.0 has none of the new migrations');
    file_put_contents($stateFile, json_encode($hashes(), JSON_THROW_ON_ERROR));
} elseif ($action === 'verify' || $action === 'verify-partial') {
    $check($hashes() === json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR), 'all pre-upgrade product/content/settings/account/route/meta rows preserved byte-for-byte');
    foreach ($tables as $name) {
        $check(db()->tableExists($name), $name . ' exists');
        $migrationId = match ($name) { 'translation_links' => '20261108_translation_links', 'translation_batch_events' => '20261116_translation_batch_worker',
            'product_spec_defs', 'product_spec_values' => '20261201_product_spec_tables', default => '20261107_translation_batches' };
        $all = array_column(Migrator::loadAll(), null, 'id');
        $check(Migrator::isApplied($all[$migrationId]), $migrationId . ' recognized by the common migrator');
        $quote = '`yikai_' . $name . '`';
        $source = (string) file_get_contents(ROOT_PATH . '/install/sql/mysql.sql');
        $start = strpos($source, 'CREATE TABLE ' . $quote . ' (');
        $ddl = substr($source, $start, strpos($source, ";\n", $start) - $start);
        preg_match_all('/^\s+`([a-z_]+)`\s+/m', $ddl, $matches);
        $columns = array_column(db()->fetchAll('SHOW COLUMNS FROM ' . DB_PREFIX . $name), 'Field');
        $check($columns === $matches[1], $name . ' upgrade columns match fresh-install columns');
    }
    $indexes = db()->fetchAll('SHOW INDEX FROM ' . DB_PREFIX . 'translation_batch_items');
    $check(count(array_filter($indexes, static fn(array $row): bool => $row['Key_name'] === 'uk_translation_batch_items' && (int) $row['Non_unique'] === 0)) === 3, 'batch item uniqueness covers batch, source and language');
    $indexes = db()->fetchAll('SHOW INDEX FROM ' . DB_PREFIX . 'translation_links');
    $check(count(array_filter($indexes, static fn(array $row): bool => $row['Key_name'] === 'uk_translation_links_target' && (int) $row['Non_unique'] === 0)) === 2, 'translation target uniqueness retained');
    if ($action === 'verify-partial') {
        $check((int) db()->fetchColumn('SELECT COUNT(*) FROM ' . DB_PREFIX . 'translation_batches WHERE id = 70001') === 1, 'partial-migration retry preserves a batch row in the surviving table');
    }
} elseif ($action === 'partial') {
    db()->insert('translation_batches', ['id' => 70001, 'admin_id' => 1, 'content_type' => 'product', 'langs' => '["en"]', 'total' => 1, 'created_at' => 1, 'updated_at' => 1]);
    db()->execute('DROP TABLE ' . DB_PREFIX . 'translation_batch_items');
    $check(!Migrator::isApplied((require ROOT_PATH . '/migrations/20261107_translation_batches.php')), 'a partially created batch schema is detected as pending');
} elseif ($action === 'worker') {
    $job = json_decode((string) file_get_contents((string) $argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $started = microtime(true);
    file_put_contents($job['ready'], json_encode(['connection' => (int) db()->fetchColumn('SELECT CONNECTION_ID()')]));
    $_POST = $job['post'];
    try {
        ProductEditDraft::save((int) ($job['id'] ?? DRAFT_PROBE_ID), $job['fields'], $job['ext'], $job['mode'], $job['revision'] ?? 0);
        $output = ['ok' => true];
    } catch (Throwable $exception) {
        $output = ['ok' => false, 'error' => $exception->getMessage()];
    }
    $output['elapsed'] = microtime(true) - $started;
} elseif ($action === 'spec-preview') {
    // Separate process: YK_ADMIN_DRAFT_PREVIEW is a constant, built here exactly as admin/draft_preview.php builds it.
    require __DIR__ . '/product-spec-drafts-mysql.php';
} elseif ($action === 'tworker') {
    // CORE-01：一个独立进程里的后台执行器。等父进程放行后和另一个执行器同时 drain 同一批
    $job = json_decode((string) file_get_contents((string) $argv[2]), true, 512, JSON_THROW_ON_ERROR);
    file_put_contents($job['ready'], (string) getmypid());
    $deadline = microtime(true) + 20;
    while (!is_file($job['go']) && microtime(true) < $deadline) usleep(5000);
    $log = $job['calls'];
    if (isset($job['endpoint'])) {
        // 真实 AiService 接本地模拟服务商：请求数以服务商自己的日志为准
        require_once ROOT_PATH . '/includes/AiService.php';
        $svc = new TranslationBatches(db(), static fn (array $source, string $lang, AiRequestContext $context): array
            => TranslationWrite::generateWith(new AiService('deepseek', 'test-key', 'mock', (string) $job['endpoint']), $source, $lang, 120, $context));
        $output = ['ok' => true, 'drained' => $svc->drain(60)];
        goto done;
    }
    // 假模型每项发 2 次请求（翻译、校对），与真实 AiService 一样每次发出前先过额度（2.3.1）
    $svc = new TranslationBatches(db(), static function (array $source, string $lang, AiRequestContext $context) use ($log): array {
        foreach (['translate', 'review'] as $step) {
            $context->beforeRequest();
            file_put_contents($log . '.requests', $source['title'] . '|' . $lang . '|' . $step . '|' . getmypid() . "\n", FILE_APPEND | LOCK_EX);
            usleep(40000);   // 模型请求进行中：让两个执行器的领取、占额度与写库交错
        }
        file_put_contents($log, $source['title'] . '|' . $lang . '|' . getmypid() . "\n", FILE_APPEND | LOCK_EX);
        return ['title' => $source['title'] . ' [' . $lang . ']', 'summary' => 'Summary', 'content' => '<p>Body</p>'];
    });
    $output = ['ok' => true, 'drained' => $svc->drain(30)];
    done:
} elseif ($action === 'translation-workers') {
    $db = db();
    $prefix = DB_PREFIX;
    $ids = [];
    for ($i = 1; $i <= 6; $i++) {
        $ids[] = (int) productModel()->create(['title' => 'Worker race ' . $i, 'summary' => 'S', 'content' => '<p>B</p>', 'slug' => 'worker-race-' . $i,
            'lang' => 'zh-CN', 'status' => 1, 'created_at' => 1, 'updated_at' => 1]);
    }
    $svc = new TranslationBatches($db);
    $batch = $svc->create(1, $ids, ['en', 'ja'], 'zh-CN', time());
    $check($batch['total'] === 12, 'batch of 6 products × 2 languages created');
    // 两个独立进程同时 drain：等两边都连上数据库再一起放行
    $race = static function (string $stem, ?string $endpoint = null) use ($check): array {
        $running = [];
        foreach ([1, 2] as $n) {
            $job = ['ready' => "{$stem}.{$n}.ready", 'go' => "{$stem}.go", 'calls' => "{$stem}.calls"] + ($endpoint !== null ? ['endpoint' => $endpoint] : []);
            file_put_contents("{$stem}.{$n}.job.json", json_encode($job, JSON_THROW_ON_ERROR));
            $pipes = [];
            $proc = proc_open([PHP_BINARY, __FILE__, 'tworker', "{$stem}.{$n}.job.json"],
                [0 => ['pipe', 'r'], 1 => ['file', "{$stem}.{$n}.out.json", 'w'], 2 => ['file', "{$stem}.{$n}.err", 'w']], $pipes);
            if (!is_resource($proc)) throw new RuntimeException('Worker startup failed');
            fclose($pipes[0]);
            $running[] = ['proc' => $proc, 'n' => $n, 'ready' => $job['ready']];
        }
        try {
            $deadline = microtime(true) + 15;
            while ((!is_file("{$stem}.1.ready") || !is_file("{$stem}.2.ready")) && microtime(true) < $deadline) usleep(5000);
            $check(is_file("{$stem}.1.ready") && is_file("{$stem}.2.ready"), 'both workers connected before release');
            touch("{$stem}.go");
            $results = [];
            foreach ($running as $worker) {
                $deadline = microtime(true) + 60;
                while (proc_get_status($worker['proc'])['running'] && microtime(true) < $deadline) usleep(10000);
                if (proc_get_status($worker['proc'])['running']) throw new RuntimeException('Worker deadline exceeded');
                proc_close($worker['proc']);
                $results[] = json_decode((string) file_get_contents("{$stem}.{$worker['n']}.out.json"), true, 512, JSON_THROW_ON_ERROR);
            }
        } finally {
            foreach ($running as $worker) if (is_resource($worker['proc'])) { proc_terminate($worker['proc']); proc_close($worker['proc']); }
        }
        return $results;
    };
    $stem = ROOT_PATH . '/storage/tworker-' . bin2hex(random_bytes(5));
    $results = $race($stem);
    $calls = array_values(array_filter(explode("\n", (string) @file_get_contents("{$stem}.calls"))));
    $pids = array_unique(array_map(static fn (string $line): string => explode('|', $line)[2], $calls));
    $check(count($results) === 2 && $results[0]['ok'] && $results[1]['ok'], 'both workers finished without errors');
    $check(count($calls) === 12 && count(array_unique(array_map(static fn (string $l): string => implode('|', array_slice(explode('|', $l), 0, 2)), $calls))) === 12,
        'each product × language was sent to the model exactly once across both workers (' . count($calls) . ' calls)');
    $check(count($pids) === 2, 'both workers did part of the batch (interleaved, not one after the other)');
    $check($svc->counts($batch['batch_id']) === ['applied' => 12] && $svc->batch($batch['batch_id'])['status'] === 'done', 'every item applied once and the batch is done');
    $check((int) $db->fetchColumn("SELECT MAX(attempts) FROM {$prefix}translation_batch_items WHERE batch_id = ?", [$batch['batch_id']]) === 1, 'no item was claimed twice');
    $places = implode(',', array_fill(0, count($ids), '?'));
    $dups = $db->fetchAll("SELECT translation_group_id, lang, COUNT(*) AS n FROM {$prefix}products WHERE translation_group_id IN ({$places}) AND lang IN ('en', 'ja') AND deleted_at IS NULL GROUP BY translation_group_id, lang", $ids);
    $check(count($dups) === 12 && max(array_map('intval', array_column($dups, 'n'))) === 1, 'exactly one translation per product and language, no duplicate commits');
    $requests = array_values(array_filter(explode("\n", (string) @file_get_contents("{$stem}.calls.requests"))));
    $counters = array_map('intval', $db->fetchOne("SELECT calls, requests FROM {$prefix}translation_batches WHERE id = ?", [$batch['batch_id']]));
    $check($counters['calls'] === 12, 'the attempt counter shows one generation attempt per item (' . $counters['calls'] . ')');
    $check(count($requests) === 24 && $counters['requests'] === 24, 'the request counter matches the model requests actually sent (' . $counters['requests'] . ' counted, ' . count($requests) . ' sent)');
    foreach (glob($stem . '*') ?: [] as $file) @unlink($file);

    // 2.3.1：两个执行器争同一批的最后几个额度，合计不能越过上限
    $ids2 = [];
    for ($i = 1; $i <= 6; $i++) {
        $ids2[] = (int) productModel()->create(['title' => 'Quota race ' . $i, 'summary' => 'S', 'content' => '<p>B</p>', 'slug' => 'quota-race-' . $i,
            'lang' => 'zh-CN', 'status' => 1, 'created_at' => 1, 'updated_at' => 1]);
    }
    $batch2 = $svc->create(1, $ids2, ['en'], 'zh-CN', time());
    $db->execute("UPDATE {$prefix}translation_batches SET max_calls = 9 WHERE id = ?", [$batch2['batch_id']]);
    $stem = ROOT_PATH . '/storage/tworker-' . bin2hex(random_bytes(5));
    $results = $race($stem);
    $sent = array_values(array_filter(explode("\n", (string) @file_get_contents("{$stem}.calls.requests"))));
    $row2 = $db->fetchOne("SELECT status, note, requests, max_calls FROM {$prefix}translation_batches WHERE id = ?", [$batch2['batch_id']]);
    $check(count($results) === 2 && $results[0]['ok'] && $results[1]['ok'], 'both workers finished the limited batch without errors');
    $check(count($sent) === 9 && (int) $row2['requests'] === 9, 'with a limit of 9 the two workers sent exactly 9 requests in total (' . count($sent) . ' sent, ' . (int) $row2['requests'] . ' counted)');
    $check($row2['status'] === 'paused' && $row2['note'] === 'budget', 'the batch paused at its request limit');
    $held = (int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}translation_batch_items WHERE batch_id = ? AND status = 'generating'", [$batch2['batch_id']]);
    $check($held === 0, 'no item is left claimed after the pause');
    foreach (glob($stem . '*') ?: [] as $file) @unlink($file);

    // 2.3.1：真实 AiService + 本地模拟服务商（php -S）。服务商自己的请求日志是唯一依据
    require_once ROOT_PATH . '/includes/TranslationState.php';
    $stem = ROOT_PATH . '/storage/tmock-' . bin2hex(random_bytes(5));
    $mockLog = "{$stem}.mock.log";
    touch($mockLog);
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $mockPipes = [];
    $mock = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, ROOT_PATH . '/tests/fixtures/ai-mock-router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', "{$stem}.mock.out", 'a'], 2 => ['file', "{$stem}.mock.out", 'a']], $mockPipes, null, ['AI_MOCK_LOG' => $mockLog] + getenv());
    for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) usleep(50000);
    $endpoint = 'http://127.0.0.1:' . $port . '/translate/v1';
    $mockBodies = static function () use ($mockLog): array {
        clearstatcache(true, $mockLog);
        return array_map(static fn (string $l): string => (string) json_encode(json_decode($l, true)['body'] ?? null), file($mockLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    };
    $published = static fn (array $ids): string => hash('sha256', json_encode($db->fetchAll("SELECT * FROM {$prefix}products WHERE id IN (" . implode(',', array_map('intval', $ids)) . ') ORDER BY id'), JSON_THROW_ON_ERROR));
    try {
        // M1：两个执行器共用一批的额度 5，每项要 2 次请求（翻译、校对）：服务商恰好收到 5 次，整批暂停；提高额度继续后不重发
        $ids3 = [];
        foreach (['液压泵', '齿轮泵', '柱塞泵', '叶片泵'] as $i => $title) {
            $ids3[] = (int) productModel()->create(['title' => $title, 'summary' => '摘要', 'content' => '<p>正文</p>', 'slug' => 'mock-race-' . $i,
                'lang' => 'zh-CN', 'status' => 1, 'created_at' => 1, 'updated_at' => 1]);
        }
        $batch3 = $svc->create(1, $ids3, ['en'], 'zh-CN', time());
        $db->execute("UPDATE {$prefix}translation_batches SET max_calls = 5 WHERE id = ?", [$batch3['batch_id']]);
        $results = $race("{$stem}.m1", $endpoint);
        $row3 = $db->fetchOne("SELECT status, note, requests, max_calls FROM {$prefix}translation_batches WHERE id = ?", [$batch3['batch_id']]);
        $check(count($results) === 2 && $results[0]['ok'] && $results[1]['ok'], 'mock provider: both workers finished without errors');
        $check(count($mockBodies()) === 5 && (int) $row3['requests'] === 5, 'mock provider: limit 5 shared by two workers, the provider received exactly 5 requests (' . count($mockBodies()) . ' received, ' . (int) $row3['requests'] . ' counted)');
        $check($row3['status'] === 'paused' && $row3['note'] === 'budget', 'mock provider: the batch paused at its request limit');
        $svc->resume($batch3['batch_id'], time());
        $results = $race("{$stem}.m1b", $endpoint);
        $bodies = $mockBodies();
        $row3 = $db->fetchOne("SELECT status, requests FROM {$prefix}translation_batches WHERE id = ?", [$batch3['batch_id']]);
        $check($row3['status'] === 'done' && $svc->counts($batch3['batch_id']) === ['applied' => 4], 'mock provider: after raising the limit both workers finished the batch');
        $check(count($bodies) === 8 && count(array_unique($bodies)) === 8 && (int) $row3['requests'] === 8,
            'mock provider: 4 items × 2 requests = 8 received in total, none repeated after the pause (' . count($bodies) . ' received, ' . count(array_unique($bodies)) . ' distinct, ' . (int) $row3['requests'] . ' counted)');
        $places = implode(',', array_fill(0, count($ids3), '?'));
        $dups = $db->fetchAll("SELECT translation_group_id, COUNT(*) AS n FROM {$prefix}products WHERE translation_group_id IN ({$places}) AND lang = 'en' AND deleted_at IS NULL GROUP BY translation_group_id", $ids3);
        $check(count($dups) === 4 && max(array_map('intval', array_column($dups, 'n'))) === 1, 'mock provider: exactly one draft per product, no duplicates');

        // M2：长描述（多段）+ 已发布、审过的英文版，原文改过后排「更新」批次。
        // 执行器在第 3 个请求途中被杀；接手的执行器重放前 2 个回复，只补发第 3 个起的请求；已发布译文自始至终不变
        file_put_contents($mockLog, '');
        $long = (int) productModel()->create(['title' => '回转支承', 'summary' => '摘要', 'slug' => 'mock-long',
            'content' => '<p>' . implode('</p><p>', array_map(static fn (int $n): string => str_repeat('外圈带齿的回转支承第' . $n . '段说明。', 25), range(1, 4))) . '</p>',
            'lang' => 'zh-CN', 'status' => 1, 'created_at' => 1, 'updated_at' => 1]);
        $db->execute("UPDATE {$prefix}products SET translation_group_id = id WHERE id = ?", [$long]);
        $en = (int) productModel()->create(['title' => 'Published slewing bearing', 'summary' => 'Published summary', 'content' => '<p>Published body</p>', 'slug' => 'mock-long-en',
            'lang' => 'en', 'translation_group_id' => $long, 'status' => 1, 'created_at' => 1, 'updated_at' => 1]);
        (new TranslationState($db))->markReviewed('products', $en, $long, 'en', TranslationState::rowFingerprint(productModel()->find($long), 'title', 'summary'),
            TranslationState::rowFingerprint(productModel()->find($en), 'title', 'summary'), 1, time());
        $db->execute("UPDATE {$prefix}products SET summary = '新摘要' WHERE id = ?", [$long]);
        $before = $published([$en]);
        $batch4 = $svc->create(1, [$long], ['en'], 'zh-CN', time(), 'update');
        $check($batch4['total'] === 1, 'mock provider: the outdated published translation is queued for update');
        file_put_contents("{$mockLog}.control", json_encode(['3' => 'slow:6']));
        $job = ['ready' => "{$stem}.m2.ready", 'go' => "{$stem}.m2.go", 'calls' => "{$stem}.m2.calls", 'endpoint' => $endpoint];
        file_put_contents("{$stem}.m2.job.json", json_encode($job, JSON_THROW_ON_ERROR));
        touch($job['go']);
        $workerPipes = [];
        $worker = proc_open([PHP_BINARY, __FILE__, 'tworker', "{$stem}.m2.job.json"], [0 => ['pipe', 'r'], 1 => ['file', "{$stem}.m2.out", 'w'], 2 => ['file', "{$stem}.m2.err", 'w']], $workerPipes);
        $deadline = microtime(true) + 30;
        while (count($mockBodies()) < 3 && microtime(true) < $deadline) usleep(20000);
        proc_terminate($worker, 9);   // 第 3 个请求发出、回复未到：直接杀掉
        proc_close($worker);
        $item4 = $db->fetchOne("SELECT status, attempts, partial_json FROM {$prefix}translation_batch_items WHERE batch_id = ?", [$batch4['batch_id']]);
        $saved = count(AiRequestContext::decodeReplies((string) ($item4['partial_json'] ?? '')));
        $check(count($mockBodies()) === 3 && $item4['status'] === 'generating' && $saved === 2,
            'mock provider: worker killed during request 3 of a long translation, the first 2 replies are already saved (' . $saved . ' saved, item ' . $item4['status'] . ')');
        $check($published([$en]) === $before, 'mock provider: the published translation is unchanged after the crash');
        @unlink("{$mockLog}.control");
        $db->execute("UPDATE {$prefix}translation_batch_items SET lease_until = 0 WHERE batch_id = ?", [$batch4['batch_id']]);   // 租约到期（模拟过了 5 分钟）
        file_put_contents($job['calls'], '');
        $worker = proc_open([PHP_BINARY, __FILE__, 'tworker', "{$stem}.m2.job.json"], [0 => ['pipe', 'r'], 1 => ['file', "{$stem}.m2b.out", 'w'], 2 => ['file', "{$stem}.m2b.err", 'w']], $workerPipes);
        $deadline = microtime(true) + 60;
        while (proc_get_status($worker)['running'] && microtime(true) < $deadline) usleep(20000);
        proc_close($worker);
        $bodies = $mockBodies();
        $times = array_count_values($bodies);
        $row4 = $db->fetchOne("SELECT status, requests, calls FROM {$prefix}translation_batches WHERE id = ?", [$batch4['batch_id']]);
        $item4 = $db->fetchOne("SELECT status, attempts FROM {$prefix}translation_batch_items WHERE batch_id = ?", [$batch4['batch_id']]);
        $check($row4['status'] === 'done' && $item4['status'] === 'proposed', 'mock provider: the restarted worker finished the item (' . $row4['status'] . ', ' . $item4['status'] . ')');
        $check(count($bodies) >= 4 && $times[$bodies[0]] === 1 && $times[$bodies[1]] === 1 && $times[$bodies[2]] === 2 && count($bodies) === count($times) + 1,
            'mock provider: replies 1–2 were reused, only the in-flight request 3 was sent again (' . count($bodies) . ' received, ' . count($times) . ' distinct)');
        $check((int) $row4['requests'] === count($bodies), 'mock provider: the batch counted every request the provider received, including the one in flight at the crash (' . (int) $row4['requests'] . ')');
        $check($published([$en]) === $before, 'mock provider: the published, reviewed translation is still unchanged (stored as a proposal)');
        $check((int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}products WHERE translation_group_id = ? AND lang = 'en' AND deleted_at IS NULL", [$long]) === 1, 'mock provider: no duplicate English row');
        $output['mock_requests'] = ['shared_limit_5' => 5, 'after_resume' => 8, 'crash_restart' => count($bodies), 'crash_restart_distinct' => count($times)];
    } finally {
        proc_terminate($mock);
        proc_close($mock);
        foreach (glob($stem . '*') ?: [] as $file) @unlink($file);
    }
} elseif ($action === 'concurrency') {
    $db = db();
    $prefix = DB_PREFIX;
    db()->insert('extfields', ['owner_type' => 'product', 'field_key' => 'draft_note', 'field_name' => 'Draft note', 'field_type' => 'text']);
    metaModel()->set('product', DRAFT_PROBE_ID, 'draft_note', 'Original note');
    $original = productModel()->find(DRAFT_PROBE_ID);
    $reset = static function() use ($original): void {
        db()->delete('content_revisions', 'target_id = ? AND target_type IN (?, ?)', [DRAFT_PROBE_ID, 'product_edit', 'product_edit_draft']);
        productModel()->updateById(DRAFT_PROBE_ID, $original);
        productRouteModel()->remove('product', DRAFT_PROBE_ID);
        metaModel()->set('product', DRAFT_PROBE_ID, 'draft_note', 'Original note');
        ScheduledPublish::setProductTime(DRAFT_PROBE_ID, 0);
    };
    $job = static function(string $title, string $mode = 'draft'): array {
        $live = ProductEditDraft::live(productModel()->find(DRAFT_PROBE_ID));
        $record = contentRevisionModel()->productEditDraft(DRAFT_PROBE_ID);
        $draft = $record ? ProductEditDraft::snapshot($record) : $live;
        return ['mode' => $mode, 'fields' => array_replace($draft['fields'], [
            'title' => $title, 'content' => '<p>' . $title . '</p>', 'summary' => $title,
            'cover' => '/assets/images/blox-templates/section-image-text.jpg',
            'images' => '["/assets/images/blox-templates/section-image-text.jpg"]', 'specs' => '{"Power":"250 W"}', 'status' => 0,
        ]), 'ext' => ['draft_note' => $title], 'post' => [
            'product_live_version' => ProductEditDraft::fingerprint($live),
            'product_draft_version' => (int) ($record['id'] ?? 0), 'product_editing_draft' => $record ? 1 : 0,
            'custom_url' => '/draft-mysql/' . DRAFT_PROBE_ID . '/', 'publish_time' => '',
        ]];
    };
    $save = static function(array $item): void {
        $_POST = $item['post'];
        ProductEditDraft::save(DRAFT_PROBE_ID, $item['fields'], $item['ext'], $item['mode'], $item['revision'] ?? 0);
    };
    // Parent owns the row lock first. Observe actual InnoDB LOCK WAIT states before releasing it.
    $race = static function(array $jobs, ?Closure $change = null) use ($db, $check): array {
        $db->beginTransaction();
        $db->lockRow('products', DRAFT_PROBE_ID);
        if ($change) $change();
        $running = [];
        try {
            foreach ($jobs as $index => $item) {
                $stem = ROOT_PATH . '/storage/draft-worker-' . bin2hex(random_bytes(5));
                $item['ready'] = $stem . '.ready.json';
                file_put_contents($stem . '.job.json', json_encode($item, JSON_THROW_ON_ERROR));
                $pipes = [];
                $proc = proc_open([PHP_BINARY, __FILE__, 'worker', $stem . '.job.json'],
                    [0 => ['pipe', 'r'], 1 => ['file', $stem . '.out.json', 'w'], 2 => ['file', $stem . '.err', 'w']], $pipes);
                if (!is_resource($proc)) throw new RuntimeException('Worker startup failed');
                fclose($pipes[0]);
                $running[] = ['proc' => $proc, 'stem' => $stem, 'ready' => $item['ready']];
            }
            $waiting = false;
            $deadline = microtime(true) + 8;
            do {
                $connections = [];
                foreach ($running as $worker) {
                    if (is_file($worker['ready'])) {
                        $signal = json_decode((string) file_get_contents($worker['ready']), true);
                        if (isset($signal['connection'])) $connections[] = (int) $signal['connection'];
                    }
                }
                if (count($connections) === count($jobs)) {
                    $places = implode(',', array_fill(0, count($connections), '?'));
                    $count = (int) $db->fetchColumn("SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT' AND trx_mysql_thread_id IN ({$places})", $connections);
                    $waiting = $count === count($jobs);
                }
                if (!$waiting) usleep(20000);
            } while (!$waiting && microtime(true) < $deadline);
            $check($waiting, count($jobs) . ' independent connections observed waiting for the held product row lock');
            $db->commit();
            $out = [];
            foreach ($running as $worker) {
                $deadline = microtime(true) + 15;
                while (proc_get_status($worker['proc'])['running'] && microtime(true) < $deadline) usleep(10000);
                if (proc_get_status($worker['proc'])['running']) {
                    proc_terminate($worker['proc']);
                    throw new RuntimeException('Worker deadline exceeded');
                }
                proc_close($worker['proc']);
                $out[] = json_decode((string) file_get_contents($worker['stem'] . '.out.json'), true, 512, JSON_THROW_ON_ERROR);
            }
            return $out;
        } finally {
            if ($db->getPdo()->inTransaction()) $db->rollback();
            foreach ($running as $worker) if (is_resource($worker['proc'])) { proc_terminate($worker['proc']); proc_close($worker['proc']); }
        }
    };
    $oneWinner = static function(array $results, string $label) use ($check): void {
        $check(count(array_filter($results, static fn(array $result): bool => $result['ok'])) === 1
            && count(array_filter($results, static fn(array $result): bool => ($result['error'] ?? '') === 'prod_edit_draft_conflict')) === 1, $label);
    };

    $reset();
    $results = $race([$job('Writer A'), $job('Writer B')]);
    $oneWinner($results, 'two concurrent initial drafts have exactly one winner and one conflict');
    $check((int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}content_revisions WHERE target_type = 'product_edit_draft' AND target_id = ?", [DRAFT_PROBE_ID]) === 1, 'only one working draft row exists');
    $check(productModel()->find(DRAFT_PROBE_ID) === $original, 'initial draft race leaves the published row unchanged');
    $check(contentRevisionModel()->productEditDraft(DRAFT_PROBE_ID) !== null, 'winning draft is readable after commit');

    $reset();
    $stale = $job('Stale writer');
    $results = $race([$stale], static fn() => productModel()->updateById(DRAFT_PROBE_ID, ['content' => '<p>Human edit wins</p>']));
    $check(($results[0]['error'] ?? '') === 'prod_edit_draft_conflict', 'a human edit committed first rejects the blocked draft writer');
    $check(productModel()->find(DRAFT_PROBE_ID)['content'] === '<p>Human edit wins</p>' && contentRevisionModel()->productEditDraft(DRAFT_PROBE_ID) === null, 'human content preserved and no stale draft created');

    $reset();
    $results = $race([$job('Counter-safe draft')], static fn() => $db->execute("UPDATE {$prefix}products SET views = views + 1 WHERE id = ?", [DRAFT_PROBE_ID]));
    $check($results[0]['ok'] && (int) productModel()->find(DRAFT_PROBE_ID)['views'] === (int) $original['views'] + 1, 'visit counters do not cause false edit conflicts');

    $reset();
    $save($job('First saved draft'));
    $results = $race([$job('Apply contender', 'apply'), $job('Newer draft contender')]);
    $oneWinner($results, 'apply and a newer draft cannot both consume the same draft version');
    $row = productModel()->find(DRAFT_PROBE_ID);
    $check(($row['title'] === 'Apply contender' && (int) $row['status'] === 0 && contentRevisionModel()->productEditDraft(DRAFT_PROBE_ID) === null)
        || ($row['title'] === $original['title'] && (int) $row['status'] === 1 && ProductEditDraft::snapshot(contentRevisionModel()->productEditDraft(DRAFT_PROBE_ID))['fields']['title'] === 'Newer draft contender'), 'winning apply or save has consistent product and draft state');

    $reset();
    $save($job('History A'));
    $save($job('History B'));
    $history = contentRevisionModel()->listFor('product_edit', DRAFT_PROBE_ID);
    $restore = $job('Restore contender', 'restore');
    $restore['revision'] = (int) $history[0]['id'];
    $results = $race([$restore, $job('Save contender')]);
    $oneWinner($results, 'history restore and save have exactly one winner');
    $check(productModel()->find(DRAFT_PROBE_ID) === $original, 'history restore race preserves the published version');

    $reset();
    $save($job('Retained draft'));
    $results = $race([$job('Stale apply', 'apply')], static fn() => productModel()->updateById(DRAFT_PROBE_ID, ['summary' => 'New public summary']));
    $check(($results[0]['error'] ?? '') === 'prod_edit_draft_conflict'
        && ProductEditDraft::snapshot(contentRevisionModel()->productEditDraft(DRAFT_PROBE_ID))['fields']['title'] === 'Retained draft', 'changed published content blocks apply while preserving the draft');

    $reset();
    $save($job('Deletion-safe draft'));
    $results = $race([$job('Blocked deleted writer')], static fn() => productModel()->updateById(DRAFT_PROBE_ID, ['deleted_at' => time()]));
    $check(($results[0]['error'] ?? '') === 'product_url_missing'
        && contentRevisionModel()->productEditDraft(DRAFT_PROBE_ID) !== null, 'deletion during save does not resurrect the product or remove its draft');

    $reset();
    $save($job('Atomic apply'));
    $beforeHistory = contentRevisionModel()->listFor('product_edit', DRAFT_PROBE_ID);
    $beforeDraft = contentRevisionModel()->productEditDraft(DRAFT_PROBE_ID);
    $db->execute("CREATE TRIGGER pd_reject_meta BEFORE UPDATE ON {$prefix}metas FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'draft atomic failure'");
    try {
        $save($job('Atomic failure', 'apply'));
        $check(false, 'metadata failure must throw');
    } catch (PDOException $exception) {
        $check(str_contains($exception->getMessage(), 'draft atomic failure'), 'real database failure occurs after the product and route updates');
    } finally {
        $db->execute('DROP TRIGGER pd_reject_meta');
    }
    $check(productModel()->find(DRAFT_PROBE_ID) === $original && productRouteModel()->pathFor('product', DRAFT_PROBE_ID) === '', 'failed apply rolls back product and custom route');
    $check($beforeDraft === contentRevisionModel()->productEditDraft(DRAFT_PROBE_ID)
        && $beforeHistory === contentRevisionModel()->listFor('product_edit', DRAFT_PROBE_ID)
        && metaModel()->get('product', DRAFT_PROBE_ID, 'draft_note') === 'Original note', 'failed apply preserves metadata, the current draft and history');
} elseif ($action === 'spec-drafts') {
    // 2.3.4 structured values in drafts, preview, apply and restore (own file: shares $check / $output with this one)
    require __DIR__ . '/product-spec-drafts-mysql.php';
} elseif ($action === 'cat-hold') {
    // 「另一位管理员」（category-translation-mysql.php L1–L3）：在自己的事务里先发布或改名这一条分类并持有行锁，等放行才提交
    $job = json_decode((string) file_get_contents((string) $argv[2]), true, 512, JSON_THROW_ON_ERROR);
    db()->beginTransaction();
    if ($job['what'] === 'publish') db()->execute('UPDATE ' . DB_PREFIX . 'product_categories SET status = 1 WHERE id = ?', [(int) $job['id']]);
    else db()->execute('UPDATE ' . DB_PREFIX . 'product_categories SET name = ? WHERE id = ?', [(string) $job['name'], (int) $job['id']]);
    file_put_contents((string) $job['ready'], (string) getmypid());
    $deadline = microtime(true) + 30;
    while (!is_file((string) $job['release']) && microtime(true) < $deadline) usleep(5000);
    db()->commit();
    $output = ['released' => is_file((string) $job['release'])];
} elseif ($action === 'category-writes') {
    // 2.4.0 product category batches and the legacy category translation page under real row locks (own file: shares $check / $output)
    require __DIR__ . '/category-translation-mysql.php';
} elseif ($action === 'content-workers') {
    // 2.4.0 article and page batches: racing workers, missing parent channel, killed worker (own file: shares $check / $output with this one)
    require __DIR__ . '/translation-content-mysql.php';
}

if ($action !== 'worker' && $action !== 'tworker' && $action !== 'spec-preview') {
    $output = ['action' => $action, 'php' => PHP_VERSION, 'server' => db()->fetchColumn('SELECT VERSION()'), 'database' => DB_NAME,
        'assertions' => count($checks), 'failed' => count(array_filter($checks, static fn(array $row): bool => !$row['ok'])), 'checks' => $checks] + $output;
}
echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
exit(($output['failed'] ?? 0) === 0 ? 0 : 1);
