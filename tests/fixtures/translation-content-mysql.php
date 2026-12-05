<?php
/**
 * 2.4.0：文章与单页的批量翻译在 MySQL 上的并发与中断（自成一个文件，与 product-drafts-mysql.php 共用 $check / $output）。
 *
 * R1 两个独立进程同时处理文章、单页、产品三种批次：每项只发一次模型请求、只写一份译文；
 * R2 目标语言缺上级栏目：不发请求、不沿用原语言栏目；补上栏目后重试，两个执行器一起接着做；
 * R3 执行器在模型请求途中被杀：已发布、已审的文章与单页译文一个字不变；租约到期后两个执行器接手，
 *    已收到的回复不重发，新建的单页只有一行栏目、一行正文。
 * R4 单页栏目下两行正文：判过期、保护、写库都按编辑页打开的置顶那一行，另一行原样。
 * R5 等上级栏目期间与重试之后，已存下的模型回复不丢、不重发。
 * R6 产品规格按参数定义的翻译规则（原样保留、只翻名称、翻译值、未设置）：两个执行器同时译英文、日文，
 *    数字符号单位被改的英文值只进待审，同一定义的两种语言名称都不丢。
 */

declare(strict_types=1);

require_once ROOT_PATH . '/includes/TranslationState.php';

$db = db();
$prefix = DB_PREFIX;
$now = time();
$svc = new TranslationBatches($db);
$tag = bin2hex(random_bytes(3));

$channel = static function (string $name, string $lang = 'zh-CN', int $group = 0, string $type = 'list', int $parent = 0) use ($db, $prefix, $now): int {
    $id = (int) channelModel()->create(['name' => $name, 'slug' => 'c-' . bin2hex(random_bytes(4)), 'type' => $type, 'lang' => $lang,
        'translation_group_id' => $group, 'parent_id' => $parent, 'description' => $name . ' 描述', 'status' => 1, 'created_at' => $now]);
    if ($group === 0) $db->execute("UPDATE {$prefix}channels SET translation_group_id = id WHERE id = ?", [$id]);
    return $id;
};
$article = static fn (string $title, int $channelId, string $lang = 'zh-CN', int $group = 0, string $body = ''): int => (int) contentModel()->create([
    'title' => $title, 'summary' => $title . '摘要', 'content' => $body !== '' ? $body : '<p>' . $title . '正文</p>', 'slug' => 'a-' . bin2hex(random_bytes(4)),
    'channel_id' => $channelId, 'type' => 'article', 'lang' => $lang, 'translation_group_id' => $group, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
]);
$pageBody = static fn (int $channelId, string $title, string $body, string $lang = 'zh-CN'): int => (int) contentModel()->create([
    'title' => $title, 'summary' => $title . '摘要', 'content' => $body, 'slug' => 'pg-' . bin2hex(random_bytes(4)),
    'channel_id' => $channelId, 'type' => 'page', 'lang' => $lang, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
]);
$page = static function (string $name, int $parent = 0, string $body = '') use ($channel, $pageBody): int {
    $id = $channel($name, 'zh-CN', 0, 'page', $parent);
    $pageBody($id, $name, $body !== '' ? $body : '<p>' . $name . '页面正文</p>');
    return $id;
};
$long = static fn (string $word): string => '<p>' . implode('</p><p>', array_map(static fn (int $n): string => str_repeat($word . '第' . $n . '段说明。', 25), range(1, 4))) . '</p>';
$rowsHash = static fn (string $table, array $ids): string => hash('sha256', json_encode(
    $db->fetchAll("SELECT * FROM {$prefix}{$table} WHERE id IN (" . implode(',', array_map('intval', $ids)) . ') ORDER BY id'), JSON_THROW_ON_ERROR));
$itemRows = static fn (int $batch): array => $db->fetchAll("SELECT source_id, lang, status, attempts, target_id, error, partial_json, result_json FROM {$prefix}translation_batch_items WHERE batch_id = ? ORDER BY id", [$batch]);
$statuses = static fn (int $batch): array => array_map(static fn (array $r): string => $r['lang'] . ':' . $r['status'], $itemRows($batch));

/** 起 $n 个执行器进程，等它们都连上数据库再一起放行；返回各自的输出 */
$race = static function (string $stem, int $n = 2, ?string $endpoint = null) use ($check): array {
    $running = [];
    for ($i = 1; $i <= $n; $i++) {
        $job = ['ready' => "{$stem}.{$i}.ready", 'go' => "{$stem}.go", 'calls' => "{$stem}.calls"] + ($endpoint !== null ? ['endpoint' => $endpoint] : []);
        file_put_contents("{$stem}.{$i}.job.json", json_encode($job, JSON_THROW_ON_ERROR));
        $pipes = [];
        $proc = proc_open([PHP_BINARY, ROOT_PATH . '/tests/fixtures/product-drafts-mysql.php', 'tworker', "{$stem}.{$i}.job.json"],
            [0 => ['pipe', 'r'], 1 => ['file', "{$stem}.{$i}.out.json", 'w'], 2 => ['file', "{$stem}.{$i}.err", 'w']], $pipes);
        if (!is_resource($proc)) throw new RuntimeException('Worker startup failed');
        fclose($pipes[0]);
        $running[] = ['proc' => $proc, 'n' => $i];
    }
    $results = [];
    try {
        $deadline = microtime(true) + 15;
        $allReady = static function () use ($stem, $n): bool {
            for ($i = 1; $i <= $n; $i++) if (!is_file("{$stem}.{$i}.ready")) return false;
            return true;
        };
        while (!$allReady() && microtime(true) < $deadline) usleep(5000);
        $check($allReady(), basename($stem) . ': all ' . $n . ' workers connected before release');
        touch("{$stem}.go");
        foreach ($running as $worker) {
            $deadline = microtime(true) + 90;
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
$allOk = static fn (array $results): bool => $results !== [] && array_filter($results, static fn (array $r): bool => empty($r['ok'])) === [];

// ---------------------------------------------------------------------------------------------
// R1：文章 6 篇 × 英日、单页 4 个 × 英日、产品 3 个 × 英，两个执行器同时跑三种批次
// ---------------------------------------------------------------------------------------------
$news = $channel("新闻{$tag}");
$newsEn = $channel("News {$tag}", 'en', $news);
$newsJa = $channel("ニュース {$tag}", 'ja', $news);
$articleIds = [];
for ($i = 1; $i <= 6; $i++) $articleIds[] = $article("文章竞跑{$tag}-{$i}", $news);
$pageIds = [];
for ($i = 1; $i <= 4; $i++) $pageIds[] = $page("单页竞跑{$tag}-{$i}");
$productIds = [];
for ($i = 1; $i <= 3; $i++) {
    $productIds[] = (int) productModel()->create(['title' => "产品竞跑{$tag}-{$i}", 'summary' => 'S', 'content' => '<p>B</p>', 'slug' => "content-race-{$tag}-{$i}",
        'lang' => 'zh-CN', 'status' => 1, 'created_at' => 1, 'updated_at' => 1]);
}
$ba = $svc->create(1, $articleIds, ['en', 'ja'], 'zh-CN', $now, 'missing', 'article');
$bp = $svc->create(1, $pageIds, ['en', 'ja'], 'zh-CN', $now, 'missing', 'page');
$bq = $svc->create(1, $productIds, ['en'], 'zh-CN', $now);
$check($ba['total'] === 12 && $bp['total'] === 8 && $bq['total'] === 3, 'R1: article 6×2, page 4×2 and product 3×1 batches created (' . "{$ba['total']}/{$bp['total']}/{$bq['total']})");
$types = array_column($db->fetchAll("SELECT id, content_type FROM {$prefix}translation_batches WHERE id IN (?, ?, ?)", [$ba['batch_id'], $bp['batch_id'], $bq['batch_id']]), 'content_type', 'id');
$check($types[$ba['batch_id']] === 'article' && $types[$bp['batch_id']] === 'page' && $types[$bq['batch_id']] === 'product', 'R1: each batch records its own content kind');

$stem = ROOT_PATH . '/storage/cworker-' . bin2hex(random_bytes(5));
$results = $race($stem);
$calls = array_values(array_filter(explode("\n", (string) @file_get_contents("{$stem}.calls"))));
$pairs = array_map(static fn (string $l): string => implode('|', array_slice(explode('|', $l), 0, 2)), $calls);
$pids = array_unique(array_map(static fn (string $l): string => explode('|', $l)[2], $calls));
$check($allOk($results), 'R1: both workers finished without errors');
$check(count($calls) === 23 && count(array_unique($pairs)) === 23, 'R1: every article, page and product × language went to the model exactly once across both workers (' . count($calls) . ' calls, ' . count(array_unique($pairs)) . ' distinct)');
$check(count($pids) === 2, 'R1: both workers did part of the work');
$check($svc->counts($ba['batch_id']) === ['applied' => 12] && $svc->counts($bp['batch_id']) === ['applied' => 8] && $svc->counts($bq['batch_id']) === ['applied' => 3],
    'R1: every item applied (' . json_encode([$svc->counts($ba['batch_id']), $svc->counts($bp['batch_id']), $svc->counts($bq['batch_id'])]) . ')');
$check($svc->batch($ba['batch_id'])['status'] === 'done' && $svc->batch($bp['batch_id'])['status'] === 'done' && $svc->batch($bq['batch_id'])['status'] === 'done', 'R1: all three batches are done');
$check((int) $db->fetchColumn("SELECT MAX(attempts) FROM {$prefix}translation_batch_items WHERE batch_id IN (?, ?, ?)", [$ba['batch_id'], $bp['batch_id'], $bq['batch_id']]) === 1, 'R1: no item was claimed twice');
$in = static fn (array $ids): string => implode(',', array_map('intval', $ids));
$dupA = $db->fetchAll("SELECT translation_group_id, lang, COUNT(*) AS n, MIN(channel_id) AS ch, MIN(status) AS st FROM {$prefix}contents WHERE type = 'article' AND translation_group_id IN ({$in($articleIds)}) AND lang IN ('en', 'ja') AND deleted_at IS NULL GROUP BY translation_group_id, lang");
$check(count($dupA) === 12 && max(array_map('intval', array_column($dupA, 'n'))) === 1, 'R1: exactly one article translation per article and language');
$wrongChannel = array_filter($dupA, static fn (array $r): bool => (int) $r['ch'] !== ($r['lang'] === 'en' ? $newsEn : $newsJa));
$check($wrongChannel === [], 'R1: every article translation sits in the translated channel of its own language');
$check(array_unique(array_map('intval', array_column($dupA, 'st'))) === [0], 'R1: machine translations of articles are saved as drafts');
$dupP = $db->fetchAll("SELECT translation_group_id, lang, COUNT(*) AS n, MIN(id) AS id FROM {$prefix}channels WHERE type = 'page' AND translation_group_id IN ({$in($pageIds)}) AND lang IN ('en', 'ja') GROUP BY translation_group_id, lang");
$check(count($dupP) === 8 && max(array_map('intval', array_column($dupP, 'n'))) === 1, 'R1: exactly one page translation per page and language');
$bodies = $db->fetchAll("SELECT channel_id, COUNT(*) AS n FROM {$prefix}contents WHERE channel_id IN ({$in(array_column($dupP, 'id'))}) GROUP BY channel_id");
$check(count($bodies) === 8 && max(array_map('intval', array_column($bodies, 'n'))) === 1, 'R1: every translated page has exactly one body row');
$dupQ = $db->fetchAll("SELECT translation_group_id, COUNT(*) AS n FROM {$prefix}products WHERE translation_group_id IN ({$in($productIds)}) AND lang = 'en' AND deleted_at IS NULL GROUP BY translation_group_id");
$check(count($dupQ) === 3 && max(array_map('intval', array_column($dupQ, 'n'))) === 1, 'R1: the product batch in the same run still produced exactly one draft per product');
$sourcesHashBefore = [$rowsHash('contents', $articleIds), $rowsHash('channels', $pageIds)];
foreach (glob($stem . '*') ?: [] as $file) @unlink($file);
$results = $race($stem . 'b');
$check($allOk($results) && !is_file("{$stem}b.calls"), 'R1: running both workers again sends nothing to the model');
$check((int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}contents WHERE type = 'article' AND translation_group_id IN ({$in($articleIds)}) AND lang IN ('en', 'ja')") === 12
    && (int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}channels WHERE type = 'page' AND translation_group_id IN ({$in($pageIds)}) AND lang IN ('en', 'ja')") === 8, 'R1: and writes nothing more');
$check($sourcesHashBefore === [$rowsHash('contents', $articleIds), $rowsHash('channels', $pageIds)], 'R1: source rows are untouched by the second run');
foreach (glob($stem . '*') ?: [] as $file) @unlink($file);

// ---------------------------------------------------------------------------------------------
// R2、R3：真实 AiService + 本地模拟服务商；请求数以服务商自己的日志为准
// ---------------------------------------------------------------------------------------------
$stem = ROOT_PATH . '/storage/cmock-' . bin2hex(random_bytes(5));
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
try {
    // R2：公告栏目只有英文版；「关于」栏目（列表）只有英文版，下面挂一个子单页
    $notice = $channel("公告{$tag}");
    $noticeEn = $channel("Notices {$tag}", 'en', $notice);
    $about = $channel("关于{$tag}");
    $aboutEn = $channel("About {$tag}", 'en', $about);
    $a2 = $article("停机通知{$tag}", $notice);
    $p2 = $page("公司历史{$tag}", $about);
    $b2a = $svc->create(1, [$a2], ['en', 'ja'], 'zh-CN', time(), 'missing', 'article');
    $b2p = $svc->create(1, [$p2], ['en', 'ja'], 'zh-CN', time(), 'missing', 'page');
    $results = $race("{$stem}.r2", 2, $endpoint);
    $received = count($mockBodies());
    $check($allOk($results), 'R2: both workers finished without errors');
    $check($statuses($b2a['batch_id']) === ['en:applied', 'ja:blocked'] && $statuses($b2p['batch_id']) === ['en:applied', 'ja:blocked'],
        'R2: English is written, Japanese waits for its parent channel (' . json_encode([$statuses($b2a['batch_id']), $statuses($b2p['batch_id'])]) . ')');
    $r2requests = (int) $db->fetchColumn("SELECT SUM(requests) FROM {$prefix}translation_batches WHERE id IN (?, ?)", [$b2a['batch_id'], $b2p['batch_id']]);
    $check($received > 0 && $received === $r2requests, "R2: the provider received only the English requests ({$received} received, {$r2requests} counted)");
    $jaItems = array_merge(array_slice($itemRows($b2a['batch_id']), 1), array_slice($itemRows($b2p['batch_id']), 1));
    $check(array_filter($jaItems, static fn (array $r): bool => (int) $r['attempts'] !== 0 || $r['result_json'] !== null || !str_starts_with((string) $r['error'], 'parent_missing:')) === [],
        'R2: the waiting items used no attempt and no request, and name the missing channel');
    $check((int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}contents WHERE translation_group_id = ? AND lang = 'ja'", [$a2]) === 0
        && (int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}channels WHERE translation_group_id = ? AND lang = 'ja'", [$p2]) === 0,
        'R2: nothing was created in Japanese under the source-language channel');
    $enArticle = $db->fetchOne("SELECT channel_id, status FROM {$prefix}contents WHERE translation_group_id = ? AND lang = 'en'", [$a2]);
    $enPage = $db->fetchOne("SELECT id, parent_id, status FROM {$prefix}channels WHERE translation_group_id = ? AND lang = 'en'", [$p2]);
    $check((int) $enArticle['channel_id'] === $noticeEn && (int) $enPage['parent_id'] === $aboutEn, 'R2: the English article and the English sub-page hang under the English channels');
    $events = array_column($db->fetchAll("SELECT event, detail FROM {$prefix}translation_batch_events WHERE batch_id IN (?, ?) AND event = 'blocked' ORDER BY id", [$b2a['batch_id'], $b2p['batch_id']]), 'detail');
    sort($events);
    $expectedEvents = ["公告{$tag}", "关于{$tag}"];
    sort($expectedEvents);
    $check($events === $expectedEvents, 'R2: the task log names the channel each item is waiting for');
    // 没补栏目就重试：还是等，不发请求
    $svc->retry($b2a['batch_id'], time());
    $svc->retry($b2p['batch_id'], time());
    $race("{$stem}.r2early", 2, $endpoint);
    $check(count($mockBodies()) === $received && $statuses($b2a['batch_id'])[1] === 'ja:blocked' && $statuses($b2p['batch_id'])[1] === 'ja:blocked', 'R2: retrying before the channel exists sends nothing and keeps waiting');
    // 补上日文栏目，重试，两个执行器一起接着做
    $noticeJa = $channel("お知らせ {$tag}", 'ja', $notice);
    $aboutJa = $channel("会社情報 {$tag}", 'ja', $about);
    $check($svc->retry($b2a['batch_id'], time()) === 1 && $svc->retry($b2p['batch_id'], time()) === 1, 'R2: retry re-queues exactly the waiting item of each batch');
    $results = $race("{$stem}.r2b", 2, $endpoint);
    $bodies = $mockBodies();
    $check($allOk($results) && $statuses($b2a['batch_id']) === ['en:applied', 'ja:applied'] && $statuses($b2p['batch_id']) === ['en:applied', 'ja:applied'], 'R2: after the parent channels are translated, retry finishes both batches');
    $check(count($bodies) === 2 * $received && count(array_unique($bodies)) === count($bodies), 'R2: Japanese cost as many requests as English and nothing was sent twice (' . count($bodies) . ' received, ' . count(array_unique($bodies)) . ' distinct)');
    $jaArticle = $db->fetchAll("SELECT channel_id FROM {$prefix}contents WHERE translation_group_id = ? AND lang = 'ja'", [$a2]);
    $jaPage = $db->fetchAll("SELECT id, parent_id FROM {$prefix}channels WHERE translation_group_id = ? AND lang = 'ja'", [$p2]);
    $check(count($jaArticle) === 1 && (int) $jaArticle[0]['channel_id'] === $noticeJa && count($jaPage) === 1 && (int) $jaPage[0]['parent_id'] === $aboutJa, 'R2: one Japanese article and one Japanese sub-page, each under the Japanese channel');
    $check((int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}contents WHERE translation_group_id = ? AND lang = 'en'", [$a2]) === 1
        && (int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}channels WHERE translation_group_id = ? AND lang = 'en'", [$p2]) === 1, 'R2: the English translations were not written again');
    $output['r2_requests'] = ['english' => $received, 'total' => count($bodies)];

    // R3a：已发布、已审的英文文章与英文单页；原文改过后建「更新过期译文」批次，执行器在第 3 个请求途中被杀
    file_put_contents($mockLog, '');
    $states = new TranslationState($db);
    $a3 = $article("回转支承选型{$tag}", $news, 'zh-CN', 0, $long('外圈带齿的回转支承'));
    $db->execute("UPDATE {$prefix}contents SET translation_group_id = id WHERE id = ?", [$a3]);
    $a3en = $article("Published selection guide {$tag}", $newsEn, 'en', $a3, '<p>Published, reviewed article body</p>');
    $states->markReviewed('contents', $a3en, $a3, 'en', TranslationState::rowFingerprint(contentModel()->find($a3), 'title', 'summary'),
        TranslationState::rowFingerprint(contentModel()->find($a3en), 'title', 'summary'), 1, time());
    $p3 = $page("质量保证{$tag}", 0, $long('出厂前逐件检验'));
    $p3en = $channel("Published quality page {$tag}", 'en', $p3, 'page');
    $p3enBody = $pageBody($p3en, "Published quality page {$tag}", '<p>Published, reviewed page body</p>', 'en');
    $bodyOf = static fn (int $id): ?array => $db->fetchOne("SELECT * FROM {$prefix}contents WHERE channel_id = ? ORDER BY id DESC LIMIT 1", [$id]);
    $states->markReviewed('channels', $p3en, $p3, 'en', TranslationState::rowFingerprint(channelModel()->find($p3), 'name', 'description', $bodyOf($p3)),
        TranslationState::rowFingerprint(channelModel()->find($p3en), 'name', 'description', $bodyOf($p3en)), 1, time());
    $db->execute("UPDATE {$prefix}contents SET summary = '新摘要' WHERE id = ?", [$a3]);
    $db->execute("UPDATE {$prefix}contents SET content = CONCAT(content, '<p>新增一段。</p>') WHERE channel_id = ?", [$p3]);   // 单页只改正文行
    $published = static fn (): array => [$rowsHash('contents', [$a3en, $p3enBody]), $rowsHash('channels', [$p3en])];
    $before = $published();
    $b3a = $svc->create(1, [$a3], ['en'], 'zh-CN', time(), 'update', 'article');
    $check($b3a['total'] === 1, 'R3: the outdated published article translation is queued for update');
    file_put_contents("{$mockLog}.control", json_encode(['3' => 'slow:6']));
    $job = ['ready' => "{$stem}.r3.ready", 'go' => "{$stem}.r3.go", 'calls' => "{$stem}.r3.calls", 'endpoint' => $endpoint];
    file_put_contents("{$stem}.r3.job.json", json_encode($job, JSON_THROW_ON_ERROR));
    touch($job['go']);
    $workerPipes = [];
    $worker = proc_open([PHP_BINARY, ROOT_PATH . '/tests/fixtures/product-drafts-mysql.php', 'tworker', "{$stem}.r3.job.json"],
        [0 => ['pipe', 'r'], 1 => ['file', "{$stem}.r3.out", 'w'], 2 => ['file', "{$stem}.r3.err", 'w']], $workerPipes);
    $deadline = microtime(true) + 30;
    while (count($mockBodies()) < 3 && microtime(true) < $deadline) usleep(20000);
    proc_terminate($worker, 9);
    proc_close($worker);
    $item = $itemRows($b3a['batch_id'])[0];
    $saved = count(AiRequestContext::decodeReplies((string) ($item['partial_json'] ?? '')));
    $check(count($mockBodies()) === 3 && $item['status'] === 'generating' && $saved === 2, "R3: worker killed during request 3 of the article, the first 2 replies are saved ({$saved} saved, item {$item['status']})");
    $check($published() === $before, 'R3: the published article and page translations are unchanged after the crash');
    @unlink("{$mockLog}.control");
    // 被杀的那项还在租约里：别的执行器这时不碰它
    $race("{$stem}.r3leased", 2, $endpoint);
    $check(count($mockBodies()) === 3 && $itemRows($b3a['batch_id'])[0]['status'] === 'generating', 'R3: while the dead worker\'s lease is still valid nobody else touches the item');
    $db->execute("UPDATE {$prefix}translation_batch_items SET lease_until = 0 WHERE batch_id = ?", [$b3a['batch_id']]);   // 租约到期（模拟过了 5 分钟）
    $b3p = $svc->create(1, [$p3], ['en'], 'zh-CN', time(), 'update', 'page');
    $check($b3p['total'] === 1, 'R3: a page whose body row alone changed is queued for update');
    $results = $race("{$stem}.r3b", 2, $endpoint);
    $bodies = $mockBodies();
    $times = array_count_values($bodies);
    $check($allOk($results) && $statuses($b3a['batch_id']) === ['en:proposed'] && $statuses($b3p['batch_id']) === ['en:proposed'],
        'R3: the two workers that took over finished both items as proposals (' . json_encode([$statuses($b3a['batch_id']), $statuses($b3p['batch_id'])]) . ')');
    $check($times[$bodies[0]] === 1 && $times[$bodies[1]] === 1 && $times[$bodies[2]] === 2 && count($bodies) === count($times) + 1,
        'R3: replies 1–2 of the article were reused, only the request in flight at the crash was sent again (' . count($bodies) . ' received, ' . count($times) . ' distinct)');
    $counted = (int) $db->fetchColumn("SELECT SUM(requests) FROM {$prefix}translation_batches WHERE id IN (?, ?)", [$b3a['batch_id'], $b3p['batch_id']]);
    $check($counted === count($bodies), "R3: the batches counted every request the provider received ({$counted})");
    $check($published() === $before, 'R3: the published, reviewed article and page (channel row and body row) are still byte-for-byte unchanged');
    $check((int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}contents WHERE translation_group_id = ? AND lang = 'en' AND deleted_at IS NULL", [$a3]) === 1
        && (int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}channels WHERE translation_group_id = ? AND lang = 'en'", [$p3]) === 1
        && (int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}contents WHERE channel_id = ?", [$p3en]) === 1, 'R3: no duplicate English article, page or page body');
    $proposals = $db->fetchAll("SELECT table_name, state, proposal_json FROM {$prefix}translation_links WHERE (table_name = 'contents' AND target_id = ?) OR (table_name = 'channels' AND target_id = ?) ORDER BY table_name", [$a3en, $p3en]);
    $check(count($proposals) === 2 && array_filter($proposals, static fn (array $r): bool => (string) $r['proposal_json'] === '') === [], 'R3: both new translations are stored as proposals for field-by-field review');

    // R3b：全新的单页（长正文），执行器在第 2 个请求途中被杀；租约到期后两个执行器抢着接手
    file_put_contents($mockLog, '');
    $p4 = $page("安装指南{$tag}", 0, $long('吊装时保持水平'));
    $b4 = $svc->create(1, [$p4], ['en'], 'zh-CN', time(), 'missing', 'page');
    file_put_contents("{$mockLog}.control", json_encode(['2' => 'slow:6']));
    $job = ['ready' => "{$stem}.r4.ready", 'go' => "{$stem}.r4.go", 'calls' => "{$stem}.r4.calls", 'endpoint' => $endpoint];
    file_put_contents("{$stem}.r4.job.json", json_encode($job, JSON_THROW_ON_ERROR));
    touch($job['go']);
    $worker = proc_open([PHP_BINARY, ROOT_PATH . '/tests/fixtures/product-drafts-mysql.php', 'tworker', "{$stem}.r4.job.json"],
        [0 => ['pipe', 'r'], 1 => ['file', "{$stem}.r4.out", 'w'], 2 => ['file', "{$stem}.r4.err", 'w']], $workerPipes);
    $deadline = microtime(true) + 30;
    while (count($mockBodies()) < 2 && microtime(true) < $deadline) usleep(20000);
    proc_terminate($worker, 9);
    proc_close($worker);
    @unlink("{$mockLog}.control");
    $item = $itemRows($b4['batch_id'])[0];
    $check(count($mockBodies()) === 2 && $item['status'] === 'generating' && (int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}channels WHERE translation_group_id = ? AND lang = 'en'", [$p4]) === 0,
        'R3: worker killed during request 2 of a new page, nothing is written yet (item ' . $item['status'] . ')');
    $db->execute("UPDATE {$prefix}translation_batch_items SET lease_until = 0 WHERE batch_id = ?", [$b4['batch_id']]);
    $results = $race("{$stem}.r4b", 3, $endpoint);
    $bodies = $mockBodies();
    $times = array_count_values($bodies);
    $check($allOk($results) && $statuses($b4['batch_id']) === ['en:applied'], 'R3: three workers raced for the abandoned page item and it was applied (' . json_encode($statuses($b4['batch_id'])) . ')');
    $check($times[$bodies[0]] === 1 && $times[$bodies[1]] === 2 && count($bodies) === count($times) + 1, 'R3: only the request in flight at the crash was repeated (' . count($bodies) . ' received, ' . count($times) . ' distinct)');
    $enPages = $db->fetchAll("SELECT id, status FROM {$prefix}channels WHERE translation_group_id = ? AND lang = 'en'", [$p4]);
    $check(count($enPages) === 1 && (int) $enPages[0]['status'] === 0 && (int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}contents WHERE channel_id = ?", [(int) ($enPages[0]['id'] ?? 0)]) === 1,
        'R3: exactly one English page (draft) with exactly one body row');
    $check((int) $itemRows($b4['batch_id'])[0]['attempts'] === 2, 'R3: the item was claimed once by the killed worker and once by the one that finished it');
    $again = $svc->create(1, [$p4, $a3], ['en'], 'zh-CN', time(), 'missing', 'page');
    $check($again['total'] === 1 && $again['not_source'] === 1 && $statuses($again['batch_id']) === ['en:exists'], 'R3: queuing the same page again finds the translation and creates nothing; an article id is not accepted as a page');
    $output['r3_requests'] = ['new_page_received' => count($bodies), 'new_page_distinct' => count($times)];

    // R4：单页栏目下两行正文。编辑页打开置顶的那一行（编号更小），另有一行更新、未置顶的草稿，文字相同。
    // 批量更新要读、判过期、保护、写进编辑页那一行（0e09f25a 修的回归；之前写进了另一行）。四种情况一起交给两个执行器
    file_put_contents($mockLog, '');
    $bodyRow = static fn (int $channelId, string $lang, string $content, int $top, int $status): int => (int) contentModel()->create([
        'title' => 'T', 'summary' => 'S', 'content' => $content, 'slug' => 'pg-' . bin2hex(random_bytes(4)), 'channel_id' => $channelId, 'type' => 'page',
        'lang' => $lang, 'is_top' => $top, 'status' => $status, 'created_at' => $now, 'updated_at' => $now]);
    // 单页编辑页（admin/page_edit.php）打开正文的取法，照抄在这里，不借被测代码
    $editorBody = static fn (int $channelId): ?array => $db->fetchOne("SELECT * FROM {$prefix}contents WHERE channel_id = ? ORDER BY is_top DESC, id DESC LIMIT 1", [$channelId]);
    $r4 = [];
    foreach (['machine' => false, 'source_rows' => true, 'published' => false, 'edited' => false] as $kind => $twoSourceRows) {
        $src = $channel("两行正文{$kind}{$tag}", 'zh-CN', 0, 'page');
        $srcPinned = $bodyRow($src, 'zh-CN', "<p>原文页面正文{$kind}</p>", 1, 1);
        if ($twoSourceRows) $bodyRow($src, 'zh-CN', "<p>原文页面正文{$kind}</p>", 0, 0);
        $en = $channel("Two bodies {$kind} {$tag}", 'en', $src, 'page');
        $db->execute("UPDATE {$prefix}channels SET status = 0 WHERE id = ?", [$en]);
        $enPinned = $bodyRow($en, 'en', "<p>English page body {$kind}</p>", 1, $kind === 'published' ? 1 : 0);
        $enSecondary = $bodyRow($en, 'en', "<p>English page body {$kind}</p>", 0, 0);
        $check($enPinned < $enSecondary && (int) $editorBody($en)['id'] === $enPinned, "R4 {$kind}: the editor's pinned body is the older of the two rows");
        $states->recordMachine('channels', $en, $src, 'en',
            TranslationState::rowFingerprint(channelModel()->find($src), 'name', 'description', contentModel()->find($srcPinned)),
            TranslationState::rowFingerprint(channelModel()->find($en), 'name', 'description', contentModel()->find($enPinned)), time());
        if ($kind === 'edited') $db->execute("UPDATE {$prefix}contents SET content = '<p>Edited by hand</p>' WHERE id = ?", [$enPinned]);
        $check($svc->create(1, [$src], ['en'], 'zh-CN', time(), 'update', 'page')['total'] === 0, "R4 {$kind}: not outdated before the source body changes");
        // 只改编辑页打开的那一行原文（source_rows：另一行原文没动，仍然要判为过期）
        $db->execute("UPDATE {$prefix}contents SET content = ? WHERE id = ?", ["<p>新版正文{$kind}</p>", $srcPinned]);
        $r4[$kind] = ['src' => $src, 'en' => $en, 'pinned' => $enPinned, 'secondary' => $enSecondary,
            'pinned_hash' => $rowsHash('contents', [$enPinned]), 'secondary_hash' => $rowsHash('contents', [$enSecondary]),
            'pinned_content' => (string) contentModel()->find($enPinned)['content']];
        $r4[$kind]['batch'] = $svc->create(1, [$src], ['en'], 'zh-CN', time(), 'update', 'page');
        $check($r4[$kind]['batch']['total'] === 1, "R4 {$kind}: a change to the editor's source body alone is outdated");
    }
    $results = $race("{$stem}.r4pinned", 2, $endpoint);
    $check($allOk($results), 'R4: both workers finished without errors');
    foreach ($r4 as $kind => $case) {
        $protected = $kind === 'published' || $kind === 'edited';
        $status = $statuses($case['batch']['batch_id']);
        $check($status === [$protected ? 'en:proposed' : 'en:applied'], "R4 {$kind}: item " . ($protected ? 'became a proposal' : 'applied') . ' (' . json_encode($status) . ')');
        $editor = $editorBody($case['en']);
        $check((int) ($editor['id'] ?? 0) === $case['pinned'], "R4 {$kind}: reopening the page editor still selects the pinned body");
        $check($rowsHash('contents', [$case['secondary']]) === $case['secondary_hash'], "R4 {$kind}: the newer unpinned body matches its pre-run snapshot");
        $check((int) $db->fetchColumn("SELECT COUNT(*) FROM {$prefix}contents WHERE channel_id = ?", [$case['en']]) === 2, "R4 {$kind}: no third body row was created");
        $proposal = json_decode((string) $db->fetchColumn("SELECT proposal_json FROM {$prefix}translation_links WHERE table_name = 'channels' AND target_id = ?", [$case['en']]), true);
        if ($protected) {
            $check($rowsHash('contents', [$case['pinned']]) === $case['pinned_hash'], "R4 {$kind}: the protected pinned body is unchanged");
            $check(is_array($proposal) && str_contains((string) ($proposal['content'] ?? ''), 'Translated '), "R4 {$kind}: the new body waits as a proposal");
        } else {
            $check((string) $editor['content'] !== $case['pinned_content'] && str_contains((string) $editor['content'], 'Translated '), "R4 {$kind}: the new translation went into the pinned body the editor opens");
            $check($proposal === null, "R4 {$kind}: no proposal left behind");
        }
    }
    $output['r4_requests'] = count($mockBodies());

    // R5：两次以上请求的文章。第 2 个请求服务商报错，第 1 个回复已存下；退避期间英文栏目被删 → 等上级栏目。
    // 存下的回复要撑过等待与重试：补回栏目、重试后第 1 个请求不再发（0e09f25a 修的回归；之前进 blocked 和重试时都清空了）
    file_put_contents($mockLog, '');
    $manuals = $channel("手册{$tag}");
    $manualsEn = $channel("Manuals {$tag}", 'en', $manuals);
    $a5 = $article("回转支承维护手册{$tag}", $manuals, 'zh-CN', 0, $long('定期补充润滑脂'));
    $b5 = $svc->create(1, [$a5], ['en'], 'zh-CN', time(), 'missing', 'article');
    $saved5 = static fn (): int => count(AiRequestContext::decodeReplies((string) ($itemRows($b5['batch_id'])[0]['partial_json'] ?? '')));
    file_put_contents("{$mockLog}.control", json_encode(['2' => '500']));
    $race("{$stem}.r5a", 1, $endpoint);
    @unlink("{$mockLog}.control");
    $item = $itemRows($b5['batch_id'])[0];
    $check($item['status'] === 'pending' && $saved5() === 1 && count($mockBodies()) === 2, 'R5: request 2 failed, reply 1 is saved and the item waits to retry (item ' . $item['status'] . ', ' . $saved5() . ' saved, ' . count($mockBodies()) . ' received)');
    $db->execute("DELETE FROM {$prefix}channels WHERE id = ?", [$manualsEn]);
    $db->execute("UPDATE {$prefix}translation_batch_items SET lease_until = 0 WHERE batch_id = ?", [$b5['batch_id']]);   // 退避到点
    $results = $race("{$stem}.r5b", 2, $endpoint);
    $requests5 = (int) $db->fetchColumn("SELECT requests FROM {$prefix}translation_batches WHERE id = ?", [$b5['batch_id']]);
    $check($allOk($results) && $statuses($b5['batch_id']) === ['en:blocked'], 'R5: with the English channel gone the item waits for its parent (' . json_encode($statuses($b5['batch_id'])) . ')');
    $check($saved5() === 1 && count($mockBodies()) === 2 && $requests5 === 2, 'R5: entering blocked keeps the saved reply and sends nothing (' . $saved5() . " saved, {$requests5} counted)");
    $manualsEn2 = $channel("Manuals {$tag}", 'en', $manuals);
    $check($svc->retry($b5['batch_id'], time()) === 1 && $saved5() === 1, 'R5: retry re-queues the item and keeps the saved reply');
    $results = $race("{$stem}.r5c", 2, $endpoint);
    $bodies = $mockBodies();
    $times = array_count_values($bodies);
    $requests5 = (int) $db->fetchColumn("SELECT requests FROM {$prefix}translation_batches WHERE id = ?", [$b5['batch_id']]);
    $check($allOk($results) && $statuses($b5['batch_id']) === ['en:applied'], 'R5: after the channel is back the retry applies the item');
    $check(count($bodies) >= 3 && $times[$bodies[0]] === 1 && $times[$bodies[1]] === 2 && count($bodies) === count($times) + 1,
        'R5: request 1 was sent exactly once, only request 2 was sent again (' . count($bodies) . ' received, ' . count($times) . ' distinct)');
    $check($requests5 === count($bodies), "R5: the batch counted every request the provider received ({$requests5})");
    $en5 = $db->fetchAll("SELECT channel_id FROM {$prefix}contents WHERE translation_group_id = ? AND lang = 'en' AND deleted_at IS NULL", [$a5]);
    $check(count($en5) === 1 && (int) $en5[0]['channel_id'] === $manualsEn2, 'R5: exactly one English article, under the restored English channel');
    $output['r5_requests'] = ['received' => count($bodies), 'distinct' => count($times)];

    // R6（2.4.0，路线图 §4.5 第 3 项）：按参数定义的规格翻译规则。中文产品带结构化参数与旧规格行，两个执行器同时处理英文、日文。
    // 服务商按词典回答：英文把「kN·m」改成「kNm」、把「M20×1.5」改成「M20x1.5」，日文都不改。
    // 两个执行器会同时给同一条定义补英文、日文名称：锁定定义行重读后再写，哪种语言的名称都不能丢
    file_put_contents($mockLog, '');
    $c6 = static fn (string $name): string => $name . '_' . $tag;
    $defs6 = [
        'model' => ['text', 'keep', ['zh-CN' => '型号'], ''], 'tol' => ['text', 'keep', ['zh-CN' => '公差'], ''],
        'od' => ['number', 'label', ['zh-CN' => '外径'], 'mm'], 'load' => ['range', 'label', ['zh-CN' => '额定载荷', 'en' => 'Rated load'], 'kN'],
        'torque' => ['text', 'value', ['zh-CN' => '扭矩'], ''], 'material' => ['text', 'value', ['zh-CN' => '材质'], ''],
        'note' => ['text', '', ['zh-CN' => '检验'], ''], 'mount' => ['text', 'value', ['zh-CN' => '安装方式'], ''],
    ];
    foreach ($defs6 as $name => [$type, $rule, $labels, $unit]) {
        ProductSpecDefs::create(['code' => $c6($name), 'value_type' => $type, 'unit' => $unit, 'labels' => $labels, 'translate_rule' => $rule]);
    }
    file_put_contents("{$mockLog}.dict", json_encode([
        'en' => ['外径' => 'Outer diameter', '扭矩' => 'Torque', '最大 35 kN·m（静态）' => 'Max. 35 kNm (static)', '材质' => 'Material',
            '42CrMo 合金钢' => '42CrMo alloy steel', '安装方式' => 'Mounting', '螺栓连接 M20×1.5' => 'Bolted M20x1.5'],
        'ja' => ['外径' => '外径', '额定载荷' => '定格荷重', '扭矩' => 'トルク', '最大 35 kN·m（静态）' => '最大 35 kN·m（静的）', '材质' => '材質',
            '42CrMo 合金钢' => '42CrMo 合金鋼', '安装方式' => '取付方式', '螺栓连接 M20×1.5' => 'ボルト締結 M20×1.5'],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $p6 = (int) productModel()->create(['title' => "回转支承{$tag}", 'summary' => '摘要', 'content' => '<p>正文</p>', 'slug' => 'p6-' . $tag,
        'specs' => json_encode([['name' => '型号', 'value' => '011.25.500'], ['name' => '安装方式', 'value' => '螺栓连接 M20×1.5']], JSON_UNESCAPED_UNICODE),
        'lang' => 'zh-CN', 'translation_group_id' => 0, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
    $db->execute("UPDATE {$prefix}products SET translation_group_id = id WHERE id = ?", [$p6]);
    $posted6 = [$c6('model') => 'YKS-011.25.500', $c6('tol') => '±0.05 mm', $c6('od') => '500', $c6('load') => ['min' => '120', 'max' => '180'],
        $c6('torque') => '最大 35 kN·m（静态）', $c6('material') => '42CrMo 合金钢', $c6('note') => '出厂前逐件检测'];
    ProductSpecValues::replace($p6, 'zh-CN', ProductSpecValues::validate(
        ProductSpecValues::mergeInput([], $posted6, array_fill_keys(array_keys($posted6), '1'), 'zh-CN'), [], 'zh-CN'));
    metaModel()->set('product', $p6, ProductSpecValues::LEGACY_MAP_META, json_encode(['型号' => $c6('model'), '安装方式' => $c6('mount')], JSON_UNESCAPED_UNICODE));
    $shared6 = $db->fetchAll("SELECT def_id, num_min, num_max FROM {$prefix}product_spec_values WHERE product_key = ? AND lang = '' ORDER BY def_id", [$p6]);
    $b6 = $svc->create(1, [$p6], ['en', 'ja'], 'zh-CN', time(), 'missing', 'product');
    $results = $race("{$stem}.r6", 2, $endpoint);
    $check($allOk($results) && $statuses($b6['batch_id']) === ['en:applied', 'ja:applied'], 'R6: both workers finished, English and Japanese applied (' . json_encode($statuses($b6['batch_id'])) . ')');
    $check((int) $db->fetchColumn("SELECT MAX(attempts) FROM {$prefix}translation_batch_items WHERE batch_id = ?", [$b6['batch_id']]) === 1, 'R6: no item was claimed twice');
    $texts6 = static function (string $lang) use ($db, $prefix, $p6, $tag): array {
        $out = [];
        foreach ($db->fetchAll("SELECT d.code, v.value_text FROM {$prefix}product_spec_values v JOIN {$prefix}product_spec_defs d ON d.id = v.def_id
            WHERE v.product_key = ? AND v.lang = ?", [$p6, $lang]) as $row) $out[str_replace('_' . $tag, '', (string) $row['code'])] = (string) $row['value_text'];
        ksort($out);
        return $out;
    };
    $check($texts6('en') === ['material' => '42CrMo alloy steel', 'model' => 'YKS-011.25.500', 'tol' => '±0.05 mm'],
        'R6: English keeps model and tolerance character for character, writes the material, holds back the torque whose unit changed (' . json_encode($texts6('en'), JSON_UNESCAPED_UNICODE) . ')');
    $check($texts6('ja') === ['material' => '42CrMo 合金鋼', 'model' => 'YKS-011.25.500', 'tol' => '±0.05 mm', 'torque' => '最大 35 kN·m（静的）'],
        'R6: Japanese keeps model and tolerance, writes torque and material (' . json_encode($texts6('ja'), JSON_UNESCAPED_UNICODE) . ')');
    $check($db->fetchAll("SELECT def_id, num_min, num_max FROM {$prefix}product_spec_values WHERE product_key = ? AND lang = '' ORDER BY def_id", [$p6]) === $shared6,
        'R6: shared number and range values are untouched');
    ProductSpecDefs::forget();
    $labels6 = static fn (string $name): array => ProductSpecDefs::findByCode($c6($name))['labels'] ?? [];
    $check($labels6('od') === ['en' => 'Outer diameter', 'ja' => '外径', 'zh-CN' => '外径'] && $labels6('torque') === ['en' => 'Torque', 'ja' => 'トルク', 'zh-CN' => '扭矩']
        && $labels6('material') === ['en' => 'Material', 'ja' => '材質', 'zh-CN' => '材质'],
        'R6: both workers filled their own language name on the same definitions and neither was lost (' . json_encode($labels6('od'), JSON_UNESCAPED_UNICODE) . ')');
    $check($labels6('load') === ['en' => 'Rated load', 'ja' => '定格荷重', 'zh-CN' => '额定载荷'] && $labels6('model') === ['zh-CN' => '型号'] && $labels6('note') === ['zh-CN' => '检验'],
        'R6: the human English name is kept, keep and unset rules add no names');
    $en6 = (int) $db->fetchColumn("SELECT id FROM {$prefix}products WHERE translation_group_id = ? AND lang = 'en'", [$p6]);
    $ja6 = (int) $db->fetchColumn("SELECT id FROM {$prefix}products WHERE translation_group_id = ? AND lang = 'ja'", [$p6]);
    $specs6 = static fn (int $id): array => json_decode((string) $db->fetchColumn("SELECT specs FROM {$prefix}products WHERE id = ?", [$id]), true) ?: [];
    $proposal6 = static fn (int $id): ?array => json_decode((string) $db->fetchColumn("SELECT proposal_json FROM {$prefix}translation_links WHERE table_name = 'products' AND target_id = ?", [$id]), true);
    $check($specs6($en6) === [['name' => '型号', 'value' => '011.25.500'], ['name' => '安装方式', 'value' => '螺栓连接 M20×1.5']]
        && $specs6($ja6) === [['name' => '型号', 'value' => '011.25.500'], ['name' => '取付方式', 'value' => 'ボルト締結 M20×1.5']],
        'R6: legacy rows: the kept row is unchanged in both languages, the English row whose symbol changed stays as the source');
    $p6en = $proposal6($en6);
    $check(array_column($p6en['product_specs'] ?? [], 'value', 'field') === ['spec_text:' . $c6('torque') => 'Max. 35 kNm (static)']
        && str_contains((string) ($p6en['specs'] ?? ''), 'Bolted M20x1.5') && $proposal6($ja6) === null,
        'R6: the English torque and legacy row wait for review, Japanese has nothing to review');
    // 请求体按原样（不转义中文）连起来再找：送出的原文都在提示词里
    $bodies6 = implode("\n", array_map(static fn (string $l): string => (string) json_encode(json_decode($l, true)['body'] ?? null, JSON_UNESCAPED_UNICODE),
        file($mockLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []));
    $check(str_contains($bodies6, '42CrMo 合金钢') && str_contains($bodies6, '外径'), 'R6: the request log is readable (the translated value and name were sent)');
    $check(!str_contains($bodies6, 'YKS-011.25.500') && !str_contains($bodies6, '±0.05 mm') && !str_contains($bodies6, '出厂前逐件检测') && !str_contains($bodies6, '型号'),
        'R6: kept values, kept names and parameters without a rule were never sent to the provider');
    $output['r6_requests'] = count($mockBodies());
    @unlink("{$mockLog}.dict");
} finally {
    proc_terminate($mock);
    proc_close($mock);
    foreach (glob($stem . '*') ?: [] as $file) @unlink($file);
}
