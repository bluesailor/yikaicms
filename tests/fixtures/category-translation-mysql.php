<?php
/**
 * 2.4.0 执行单第 07 项在 MySQL 上：产品分类批次与旧产品分类翻译页的写入保护（与 product-drafts-mysql.php 共用 $check / $output）。
 *
 * C1 分类「更新过期译文」批次，两个独立执行器同时跑（真实 AiService + 本地模拟服务商）：人改过的草稿、已审已上线、机器译已上线
 *    三条只存待审，分类行逐字节不变；机器草稿只写一次；同源同目标在未完成批次里不重复排队；每项只发一次模型请求。
 * L1–L3 旧页保存与「另一位管理员」真并发：对方在自己的事务里先改了目标行并持有行锁；页面已读过快照，写入时在 FOR UPDATE 上等，
 *    对方提交后页面按当前行判定，报单条翻译同一句冲突、不覆盖。L1 机器草稿被发布；L2 机器译已上线的被改名；L3 别名撞上的机器草稿被发布。
 * L4、L5 无并发对照：机器草稿照旧直接改名；已上线的只存待审。
 */

declare(strict_types=1);

require_once ROOT_PATH . '/includes/TranslationState.php';
require_once ROOT_PATH . '/includes/TranslationWrite.php';

$db = db();
$p = DB_PREFIX;
$now = time();
$tag = bin2hex(random_bytes(3));
$states = new TranslationState($db);
$stem = ROOT_PATH . '/storage/catmysql-' . bin2hex(random_bytes(4));

$cat = static function (string $name, string $lang = 'zh-CN', int $group = 0, int $status = 1, string $slug = '') use ($db, $p, $now): int {
    $id = (int) productCategoryModel()->create(['name' => $name, 'slug' => $slug !== '' ? $slug : 'pcm-' . bin2hex(random_bytes(4)), 'description' => $name . ' 描述',
        'lang' => $lang, 'translation_group_id' => $group, 'status' => $status, 'created_at' => $now]);
    if ($group === 0 && $lang === 'zh-CN') $db->execute("UPDATE {$p}product_categories SET translation_group_id = id WHERE id = ?", [$id]);
    return $id;
};
$row = static fn (int $id): array => (array) $db->fetchOne("SELECT * FROM {$p}product_categories WHERE id = ?", [$id]);
$fp = static fn (int $id): string => TranslationState::rowFingerprint($row($id), 'name', 'description');
$machine = static fn (int $target, int $src) => $states->recordMachine('product_categories', $target, $src, 'en', $fp($src), $fp($target), $now);
$proposal = static function (int $id) use ($states): ?array {
    $decoded = json_decode((string) ($states->link('product_categories', $id)['proposal_json'] ?? ''), true);
    return is_array($decoded) ? $decoded : null;
};
$spawn = static function (array $args, string $name) use ($stem) {
    $pipes = [];
    $proc = proc_open([PHP_BINARY, ...$args], [0 => ['pipe', 'r'], 1 => ['file', "{$stem}.{$name}.out", 'w'], 2 => ['file', "{$stem}.{$name}.err", 'w']], $pipes, ROOT_PATH);
    if (!is_resource($proc)) throw new RuntimeException('Process startup failed: ' . $name);
    fclose($pipes[0]);
    return $proc;
};
$finish = static function ($proc, float $seconds): bool {
    $deadline = microtime(true) + $seconds;
    while (proc_get_status($proc)['running'] && microtime(true) < $deadline) usleep(10000);
    $done = !proc_get_status($proc)['running'];
    if (!$done) proc_terminate($proc);
    proc_close($proc);
    return $done;
};
$json = static function (string $file): ?array {
    $text = (string) @file_get_contents($file);
    $start = strpos($text, '{');
    $decoded = $start === false ? null : json_decode(substr($text, $start), true);
    return is_array($decoded) ? $decoded : null;
};

try {
    // -----------------------------------------------------------------------------------------
    // C1：分类批次
    // -----------------------------------------------------------------------------------------
    $sources = $targets = [];
    foreach (['edited' => 0, 'reviewed' => 1, 'live' => 1, 'draft' => 0] as $kind => $status) {
        $src = $cat("批量分类{$tag}-{$kind}");
        $en = $cat("Batch category {$tag} {$kind}", 'en', $src, $status);
        if ($kind === 'reviewed') $states->markReviewed('product_categories', $en, $src, 'en', $fp($src), $fp($en), 1, $now);
        else $machine($en, $src);
        if ($kind === 'edited') $db->execute("UPDATE {$p}product_categories SET name = ? WHERE id = ?", ["Batch category {$tag} edited by sales", $en]);
        $sources[$kind] = $src;
        $targets[$kind] = $en;
    }
    foreach ($sources as $kind => $src) {
        $db->execute("UPDATE {$p}product_categories SET name = ?, description = ? WHERE id = ?", ["批量分类{$tag}-{$kind}（修订）", '修订后的描述', $src]);
    }
    $before = array_map($row, $targets);
    $svc = new TranslationBatches($db);
    $batch = $svc->create(1, array_values($sources), ['en'], 'zh-CN', $now, 'update', 'category');
    $again = $svc->create(1, array_values($sources), ['en'], 'zh-CN', $now, 'update', 'category');
    $check($batch['total'] === 4, 'C1: the update batch queues all four outdated English categories');
    $check($again['total'] === 0 && $again['queued_elsewhere'] === 4, 'C1: the same sources and language are not queued twice while the first batch is open');

    $mockLog = "{$stem}.mock.log";
    touch($mockLog);
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $mockPipes = [];
    $mock = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, ROOT_PATH . '/tests/fixtures/ai-mock-router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', "{$stem}.mock.out", 'a'], 2 => ['file', "{$stem}.mock.out", 'a']], $mockPipes, null, ['AI_MOCK_LOG' => $mockLog] + getenv());
    try {
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) usleep(50000);
        $workers = [];
        for ($i = 1; $i <= 2; $i++) {
            file_put_contents("{$stem}.w{$i}.job.json", json_encode(['ready' => "{$stem}.w{$i}.ready", 'go' => "{$stem}.go", 'calls' => "{$stem}.calls",
                'endpoint' => 'http://127.0.0.1:' . $port . '/translate/v1'], JSON_THROW_ON_ERROR));
            $workers[$i] = $spawn([ROOT_PATH . '/tests/fixtures/product-drafts-mysql.php', 'tworker', "{$stem}.w{$i}.job.json"], "w{$i}");
        }
        $deadline = microtime(true) + 15;
        while ((!is_file("{$stem}.w1.ready") || !is_file("{$stem}.w2.ready")) && microtime(true) < $deadline) usleep(5000);
        $check(is_file("{$stem}.w1.ready") && is_file("{$stem}.w2.ready"), 'C1: both workers connected before release');
        touch("{$stem}.go");
        $finished = [];
        foreach ($workers as $i => $proc) $finished[$i] = $finish($proc, 90);
        $results = array_map(static fn (int $i): ?array => $json("{$stem}.w{$i}.out"), [1, 2]);
        $check($finished === [1 => true, 2 => true] && array_filter($results, static fn (?array $r): bool => empty($r['ok'])) === [],
            'C1: both workers finished without errors (' . json_encode($results) . ')');
        clearstatcache(true, $mockLog);
        // 服务商日志每行一次请求，记着请求体：两个执行器之间没有重发的话，请求体两两不同
        $bodies = array_map(static fn (string $line): string => (string) json_encode(json_decode($line, true)['body'] ?? null), file($mockLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        $requests = count($bodies);
        $distinct = count(array_unique($bodies));
    } finally {
        proc_terminate($mock);
        proc_close($mock);
    }

    $items = [];
    foreach ($db->fetchAll("SELECT target_id, status, attempts FROM {$p}translation_batch_items WHERE batch_id = ? ORDER BY id", [$batch['batch_id']]) as $item) {
        $items[(string) array_search((int) $item['target_id'], $targets, true)] = (string) $item['status'] . '/' . (int) $item['attempts'];
    }
    ksort($items);
    $check($items === ['draft' => 'applied/1', 'edited' => 'proposed/1', 'live' => 'proposed/1', 'reviewed' => 'proposed/1'],
        'C1: only the untouched machine draft is applied, the three protected ones are proposed, each attempted once (' . json_encode($items) . ')');
    $check((string) ($svc->batch($batch['batch_id'])['status'] ?? '') === 'done', 'C1: the batch is done');
    $batchRequests = (int) $db->fetchColumn("SELECT requests FROM {$p}translation_batches WHERE id = ?", [$batch['batch_id']]);
    $check($requests > 0 && $requests === $batchRequests && $distinct === $requests,
        "C1: the batch counted every request the provider received and nothing was sent twice across both workers ({$requests} received, {$batchRequests} counted, {$distinct} distinct)");
    foreach (['edited', 'reviewed', 'live'] as $kind) {
        $check($row($targets[$kind]) === $before[$kind], "C1: protected {$kind} category row is byte-identical");
        $check(is_string($proposal($targets[$kind])['title'] ?? null), "C1: protected {$kind} category has a proposal waiting for review");
    }
    $draftAfter = $row($targets['draft']);
    $check($draftAfter['name'] !== $before['draft']['name'] && (int) $draftAfter['status'] === 0 && $proposal($targets['draft']) === null,
        'C1: the machine draft was overwritten in place and stays a draft');
    $output['category_batch'] = ['items' => $items, 'requests' => $requests, 'distinct' => $distinct];

    // -----------------------------------------------------------------------------------------
    // L1–L5：旧产品分类翻译页
    // -----------------------------------------------------------------------------------------
    $admin = (int) $db->insert('users', ['username' => 'mysql-cat-' . $tag, 'password' => password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT),
        'role_id' => 1, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
    $token = bin2hex(random_bytes(16));
    /**
     * 页面保存一次。$hold 给出时，先起「另一位管理员」：在自己的事务里改掉 $hold['id'] 这一行并持有锁，等页面在锁上等了 1.5 秒再放行
     * @return array{response:?array, blocked:?bool, held:?array}
     */
    $save = static function (string $name, array $names, ?array $hold = null) use ($stem, $spawn, $finish, $json, $admin, $token): array {
        $holder = null;
        if ($hold !== null) {
            file_put_contents("{$stem}.{$name}.hold.json", json_encode($hold + ['ready' => "{$stem}.{$name}.held", 'release' => "{$stem}.{$name}.release"], JSON_THROW_ON_ERROR));
            $holder = $spawn([ROOT_PATH . '/tests/fixtures/product-drafts-mysql.php', 'cat-hold', "{$stem}.{$name}.hold.json"], "{$name}.hold");
            $deadline = microtime(true) + 15;
            while (!is_file("{$stem}.{$name}.held") && microtime(true) < $deadline) usleep(5000);
            if (!is_file("{$stem}.{$name}.held")) throw new RuntimeException("{$name}: the other admin never took the row lock");
        }
        file_put_contents("{$stem}.{$name}.page.json", json_encode(['admin_id' => $admin, 'token' => $token, 'lang' => 'en', 'names' => $names,
            'started' => "{$stem}.{$name}.started"], JSON_THROW_ON_ERROR));
        $page = $spawn([ROOT_PATH . '/tests/fixtures/category-page-mysql.php', "{$stem}.{$name}.page.json"], "{$name}.page");
        $blocked = null;
        if ($holder !== null) {
            $deadline = microtime(true) + 15;
            while (!is_file("{$stem}.{$name}.started") && microtime(true) < $deadline) usleep(5000);
            usleep(1500000);
            // 页面已读过快照，此刻应当停在 FOR UPDATE 上等对方提交
            $blocked = proc_get_status($page)['running'];
            touch("{$stem}.{$name}.release");
            if (!$finish($holder, 20)) throw new RuntimeException("{$name}: the other admin did not commit");
        }
        if (!$finish($page, 60)) throw new RuntimeException("{$name}: the page did not finish");
        $response = $json("{$stem}.{$name}.page.out");
        if ($response === null) {
            throw new RuntimeException("{$name}: no JSON response: " . substr((string) @file_get_contents("{$stem}.{$name}.page.out") . (string) @file_get_contents("{$stem}.{$name}.page.err"), 0, 2000));
        }
        return ['response' => $response, 'blocked' => $blocked, 'held' => $hold !== null ? $json("{$stem}.{$name}.hold.out") : null];
    };
    $data = static fn (array $saved): array => [(int) ($saved['response']['code'] ?? -1), (int) ($saved['response']['data']['proposed'] ?? -1),
        (int) ($saved['response']['data']['kept'] ?? -1), (int) ($saved['response']['data']['conflicts'] ?? -1)];
    $colleague = "Renamed by a colleague {$tag}";

    // L1：机器草稿，在页面读快照之后、写入之前被发布
    $l1src = $cat("旧页分类{$tag}-L1");
    $l1 = $cat("Legacy category {$tag} L1", 'en', $l1src, 0);
    $machine($l1, $l1src);
    $l1before = $row($l1);
    $saved = $save('l1', [$l1src => "L1 stale snapshot name {$tag}"], ['id' => $l1, 'what' => 'publish']);
    $after = $row($l1);
    $check($saved['blocked'] === true, 'L1: the page waited on the row lock the other admin held');
    $check($data($saved) === [0, 0, 0, 1] && str_contains((string) $saved['response']['msg'], __('lse_conflict_target_published')),
        'L1: the save reports one target_published conflict (' . json_encode($saved['response'], JSON_UNESCAPED_UNICODE) . ')');
    $check($after === array_replace($l1before, ['status' => $after['status']]) && (int) $after['status'] === 1 && $proposal($l1) === null,
        'L1: the published category keeps its name; no proposal from the stale snapshot');

    // L2：机器译已上线，被别人改名
    $l2src = $cat("旧页分类{$tag}-L2");
    $l2 = $cat("Legacy category {$tag} L2", 'en', $l2src, 1);
    $machine($l2, $l2src);
    $saved = $save('l2', [$l2src => "L2 stale snapshot name {$tag}"], ['id' => $l2, 'what' => 'rename', 'name' => $colleague]);
    $check($saved['blocked'] === true, 'L2: the page waited on the row lock the other admin held');
    $check($data($saved) === [0, 0, 0, 1] && str_contains((string) $saved['response']['msg'], __('lse_conflict_target_changed')),
        'L2: the save reports one target_changed conflict (' . json_encode($saved['response'], JSON_UNESCAPED_UNICODE) . ')');
    $check((string) $row($l2)['name'] === $colleague && (int) $row($l2)['status'] === 1 && $proposal($l2) === null,
        "L2: the colleague's name stays; no proposal from the stale snapshot");

    // L3：没有英文译文的原文，别名撞上一条机器译英文草稿（不在翻译组里）；写入前那条被发布
    $l3slug = 'l3-' . $tag;
    $l3src = $cat("旧页分类{$tag}-L3", 'zh-CN', 0, 1, $l3slug);
    $l3 = $cat("Legacy category {$tag} L3 slug", 'en', 0, 0, 'en-' . $l3slug);
    $machine($l3, $l3src);
    $l3before = $row($l3);
    $saved = $save('l3', [$l3src => "L3 stale snapshot name {$tag}"], ['id' => $l3, 'what' => 'publish']);
    $after = $row($l3);
    $check($saved['blocked'] === true, 'L3: the page waited on the row lock the other admin held');
    $check($data($saved) === [0, 0, 0, 1] && str_contains((string) $saved['response']['msg'], __('lse_conflict_target_published')),
        'L3: the slug-collision write reports one target_published conflict (' . json_encode($saved['response'], JSON_UNESCAPED_UNICODE) . ')');
    $check($after === array_replace($l3before, ['status' => $after['status']]) && (int) $after['status'] === 1,
        'L3: the colliding category keeps its name, language and translation group');

    // L4：无并发，机器草稿照旧直接改名
    $l4src = $cat("旧页分类{$tag}-L4");
    $l4 = $cat("Legacy category {$tag} L4", 'en', $l4src, 0);
    $machine($l4, $l4src);
    $saved = $save('l4', [$l4src => "L4 new draft name {$tag}"]);
    $check($data($saved) === [0, 0, 0, 0] && (string) $row($l4)['name'] === "L4 new draft name {$tag}" && (int) $row($l4)['status'] === 0,
        'L4: without a race the machine draft is renamed in place (' . json_encode($saved['response'], JSON_UNESCAPED_UNICODE) . ')');

    // L5：无并发，已上线的只存待审
    $l5src = $cat("旧页分类{$tag}-L5");
    $l5 = $cat("Legacy category {$tag} L5", 'en', $l5src, 1);
    $machine($l5, $l5src);
    $l5before = $row($l5);
    $saved = $save('l5', [$l5src => "L5 proposed name {$tag}"]);
    $check($data($saved) === [0, 1, 0, 0] && $row($l5) === $l5before && ($proposal($l5)['title'] ?? null) === "L5 proposed name {$tag}",
        'L5: without a race the live category is unchanged and the new name waits for review (' . json_encode($saved['response'], JSON_UNESCAPED_UNICODE) . ')');
    $output['legacy_page'] = ['admin' => $admin];
} finally {
    foreach (glob($stem . '*') ?: [] as $file) @unlink($file);
}
