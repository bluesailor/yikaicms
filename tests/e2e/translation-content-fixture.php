<?php
/**
 * translation-batches-content.spec.js 的夹具：只在一次性的本地 SQLite 站点里运行。
 *
 *   seed                 建栏目、文章、单页与一组已发布已审的英文译文，输出各编号（JSON）
 *   accounts             建只管文章 / 只管单页的两个账号（密码取环境变量 E2E_ACCOUNT_PASSWORD）
 *   state <批次>         批次行与逐项状态
 *   translations         文章 / 单页的译文行（按翻译组与语言）
 *   reviewed             已发布已审译文的行指纹与前台地址
 *   touch                改已审译文的原文（文章改标题，单页只改正文行）
 *   two-bodies           两个单页，英文版栏目下各有两行正文（编辑页打开置顶、编号更小的那一行）；之后只改原文那一行正文
 *   bodies <栏目…>       这些栏目下的全部正文行（按编号）
 *   category             一个中文产品分类与它已启用的英文机器译文（前台可见）
 *   category-row <编号>  分类行与它的译文链接状态
 *   race <编号> publish|rename|off  模拟另一位管理员：下一次有语句更新这条分类（锁行或写入）时，紧接着把它发布 / 改名（SQLite 触发器；off 撤掉）
 *   category-batch       四个中文产品分类与各自的英文译文（人改过的草稿 / 已审已上线 / 机器译已上线 / 机器译草稿），之后改原文名称与说明（分类批次）
 *   create <种类> <模式> <语言> <编号…>   直接建批（不触发后台执行，留给可以被杀掉的执行器）
 *   expire <批次>        把这一批各项的等待 / 租约时间清零（相当于过了退避时间或租约到期）
 *   worker               一个后台执行器进程：与定时任务同一段代码（drain 45 秒）
 *   cron-token           定时任务地址里的令牌（只给用例在内存里用）
 *   spec-product [扭矩规则]  一款带结构化参数的中文产品（各翻译规则的参数定义、旧版参数行与对照表；扭矩默认不设规则，留给后台改）
 *   spec-shared <编号> <后缀> <外径>  像中文编辑那样改这款产品的共用参数值「外径」（别的编辑在译文草稿之后保存了中文版）
 *   product-draft <编号>  这个产品的私有草稿：有没有、标题、草稿里的参数值（代码 => 共用值 / 文本值）
 *   glossary-article     「E2E新闻」栏目下一篇带术语、型号、尺寸和链接的中文文章（先 seed）
 *   glossary-state <编号> 这篇文章的英文、日文译文（标题、摘要、正文）与译文链接状态，以及站点术语表各语言的存储值
 *   glossary-category    名称与说明都含「回转支承」的中文产品分类，和一条人改过名称、未启用的英文机器译文
 *   glossary-category-state <编号>  这个分类组各语言译文行、读时状态与待审标记
 *   category-enable <编号>  启用一个产品分类
 *   spec-state <编号> <后缀>  这款产品各语言的参数文本值、共用值、参数名、译文行的旧版参数与译文链接状态
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('ROOT_PATH', dirname(__DIR__, 2));
if (!is_file(ROOT_PATH . '/storage/.smoke-state-backup/manifest.json')
    || !str_starts_with(basename(ROOT_PATH), 'yikai-e2e-')) {
    throw new RuntimeException('Disposable site required');
}
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/models/autoload.php';
require_once ROOT_PATH . '/includes/TranslationBatches.php';
require_once ROOT_PATH . '/includes/TranslationState.php';
require_once ROOT_PATH . '/includes/Cron.php';
if (DB_DRIVER !== 'sqlite' || parse_url(SITE_URL, PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Local SQLite required');
}

$db = db();
$p = DB_PREFIX;
$now = time();
$action = (string) ($argv[1] ?? '');
$stateFile = ROOT_PATH . '/storage/e2e-translation-content.json';
$seed = is_file($stateFile) ? (array) json_decode((string) file_get_contents($stateFile), true) : [];

$channel = static function (string $name, string $lang = 'zh-CN', int $group = 0, string $type = 'list', int $parent = 0, int $status = 1) use ($db, $p, $now): int {
    $id = (int) channelModel()->create(['name' => $name, 'slug' => 'e2e-c-' . bin2hex(random_bytes(4)), 'type' => $type, 'lang' => $lang,
        'translation_group_id' => $group, 'parent_id' => $parent, 'description' => $name . ' 描述', 'status' => $status, 'created_at' => $now]);
    if ($group === 0) $db->execute("UPDATE {$p}channels SET translation_group_id = id WHERE id = ?", [$id]);
    return $id;
};
$article = static fn (string $title, int $channelId, string $lang = 'zh-CN', int $group = 0, string $body = ''): int => (int) contentModel()->create([
    'title' => $title, 'summary' => $title . '摘要', 'content' => $body !== '' ? $body : '<p>' . $title . '正文</p>', 'slug' => 'e2e-a-' . bin2hex(random_bytes(4)),
    'channel_id' => $channelId, 'type' => 'article', 'lang' => $lang, 'translation_group_id' => $group, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
]);
$pageBody = static fn (int $channelId, string $title, string $body, string $lang = 'zh-CN'): int => (int) contentModel()->create([
    'title' => $title, 'summary' => $title . '摘要', 'content' => $body, 'slug' => 'e2e-pg-' . bin2hex(random_bytes(4)),
    'channel_id' => $channelId, 'type' => 'page', 'lang' => $lang, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
]);
$page = static function (string $name, int $parent = 0) use ($channel, $pageBody): int {
    $id = $channel($name, 'zh-CN', 0, 'page', $parent);
    $pageBody($id, $name, '<p>' . $name . '页面正文</p>');
    return $id;
};
$bodyOf = static fn (int $channelId): ?array => $db->fetchOne("SELECT * FROM {$p}contents WHERE channel_id = ? ORDER BY id DESC LIMIT 1", [$channelId]);
$out = [];

switch ($action) {
    case 'seed':
        if ($seed !== []) { $out = $seed; break; }
        $states = new TranslationState($db);
        // 站点「新闻」栏目下的一个子栏目（文章列表只列新闻栏目及其子栏目下的文章），有英文、日文版：文章直接翻
        $root = (int) $db->fetchColumn("SELECT id FROM {$p}channels WHERE slug = 'news' AND lang = 'zh-CN' AND parent_id = 0");
        if ($root === 0) throw new RuntimeException('The disposable site has no news channel');
        $news = $channel('E2E新闻', 'zh-CN', 0, 'list', $root);
        $newsEn = $channel('E2E News', 'en', $news, 'list', findTranslatedChannelId($root, 'en'));
        $newsJa = $channel('E2Eニュース', 'ja', $news, 'list', findTranslatedChannelId($root, 'ja'));
        $articles = [$article('E2E文章一', $news), $article('E2E文章二', $news), $article('E2E文章三', $news)];
        $more = [$article('E2E续跑一', $news), $article('E2E续跑二', $news), $article('E2E失败重试', $news)];
        // 顶层单页，与挂在「E2E关于」（列表栏目，没有任何译文）下的子单页
        $contact = $page('E2E联系我们');
        $about = $channel('E2E关于');
        $history = $page('E2E公司历史', $about);
        // 已发布、已审的英文文章与英文单页
        $reviewedSrc = $article('E2E年度报告', $news);
        $db->execute("UPDATE {$p}contents SET translation_group_id = id WHERE id = ?", [$reviewedSrc]);
        $reviewedEn = $article('E2E Reviewed annual report', $newsEn, 'en', $reviewedSrc, '<p>E2E reviewed article body, checked by a person.</p>');
        $states->markReviewed('contents', $reviewedEn, $reviewedSrc, 'en', TranslationState::rowFingerprint(contentModel()->find($reviewedSrc), 'title', 'summary'),
            TranslationState::rowFingerprint(contentModel()->find($reviewedEn), 'title', 'summary'), 1, $now);
        $policy = $page('E2E质保政策');
        $policyEn = $channel('E2E Reviewed warranty policy', 'en', $policy, 'page');
        $pageBody($policyEn, 'E2E Reviewed warranty policy', '<p>E2E reviewed page body, checked by a person.</p>', 'en');
        $states->markReviewed('channels', $policyEn, $policy, 'en', TranslationState::rowFingerprint(channelModel()->find($policy), 'name', 'description', $bodyOf($policy)),
            TranslationState::rowFingerprint(channelModel()->find($policyEn), 'name', 'description', $bodyOf($policyEn)), 1, $now);
        $fresh = $article('E2E中断新文章', $news);
        $out = compact('news', 'newsEn', 'newsJa', 'articles', 'more', 'contact', 'about', 'history', 'reviewedSrc', 'reviewedEn', 'policy', 'policyEn', 'fresh');
        file_put_contents($stateFile, json_encode($out, JSON_THROW_ON_ERROR));
        break;

    case 'accounts':
        $password = (string) getenv('E2E_ACCOUNT_PASSWORD');
        if (strlen($password) < 12) throw new RuntimeException('Account password required');
        foreach (['e2e_tbt_article' => ['edit_article'], 'e2e_tbt_page' => ['edit_page']] as $user => $permissions) {
            if ($db->fetchOne("SELECT id FROM {$p}users WHERE username = ?", [$user])) continue;
            $role = (int) $db->insert('roles', ['name' => 'E2E ' . $user, 'permissions' => json_encode($permissions), 'status' => 1, 'created_at' => $now]);
            $db->insert('users', ['username' => $user, 'password' => password_hash($password, PASSWORD_DEFAULT), 'role_id' => $role, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        }
        $out = ['users' => ['article' => 'e2e_tbt_article', 'page' => 'e2e_tbt_page']];
        break;

    case 'state':
        $id = (int) ($argv[2] ?? 0);
        $batch = (array) $db->fetchOne("SELECT id, content_type, status, note, total, calls, requests, max_calls FROM {$p}translation_batches WHERE id = ?", [$id]);
        $out = ['batch' => array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, $batch),
            'items' => array_map(static fn (array $r): array => ['source_id' => (int) $r['source_id'], 'lang' => (string) $r['lang'], 'status' => (string) $r['status'], 'attempts' => (int) $r['attempts'],
                'target_id' => (int) $r['target_id'], 'error' => (string) $r['error'], 'has_result' => $r['result_json'] !== null, 'leased' => (int) $r['lease_until'] > time()],
                $db->fetchAll("SELECT * FROM {$p}translation_batch_items WHERE batch_id = ? ORDER BY id", [$id])),
            'events' => array_column($db->fetchAll("SELECT event FROM {$p}translation_batch_events WHERE batch_id = ? ORDER BY id", [$id]), 'event')];
        break;

    case 'translations':
        // 译文行：每个（原文，语言）应当正好一行
        $ids = array_map('intval', array_slice($argv, 3));
        $in = implode(',', $ids ?: [0]);
        if (($argv[2] ?? '') === 'article') {
            $out = $db->fetchAll("SELECT id, translation_group_id AS source, lang, title, channel_id, status FROM {$p}contents WHERE type = 'article' AND translation_group_id IN ({$in}) AND id NOT IN ({$in}) AND deleted_at IS NULL ORDER BY translation_group_id, lang, id");
        } else {
            $out = $db->fetchAll("SELECT c.id, c.translation_group_id AS source, c.lang, c.name AS title, c.parent_id, c.status, (SELECT COUNT(*) FROM {$p}contents b WHERE b.channel_id = c.id) AS bodies,"
                . " (SELECT u.translation_group_id FROM {$p}channels u WHERE u.id = c.parent_id) AS parent_group, (SELECT u.lang FROM {$p}channels u WHERE u.id = c.parent_id) AS parent_lang"
                . " FROM {$p}channels c WHERE c.type = 'page' AND c.translation_group_id IN ({$in}) AND c.id NOT IN ({$in}) ORDER BY c.translation_group_id, c.lang, c.id");
        }
        $out = array_map(static fn (array $r): array => array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, $r), $out);
        break;

    case 'page-rows':
        // 单页的栏目行和正文行（单页编辑页保存的就是这两行），按传入的顺序
        foreach (array_map('intval', array_slice($argv, 2)) as $id) {
            $row = (array) $db->fetchOne("SELECT id, lang, name, slug, description, content FROM {$p}channels WHERE id = ?", [$id]);
            $body = $bodyOf($id) ?? [];
            $out[] = ['id' => (int) ($row['id'] ?? 0), 'lang' => (string) ($row['lang'] ?? ''), 'name' => (string) ($row['name'] ?? ''), 'slug' => (string) ($row['slug'] ?? ''),
                'description' => (string) ($row['description'] ?? ''), 'content' => (string) ($row['content'] ?? ''),
                'body_title' => (string) ($body['title'] ?? ''), 'body' => (string) ($body['content'] ?? '')];
        }
        break;

    case 'reviewed':
        $rows = [contentModel()->find((int) $seed['reviewedEn']), channelModel()->find((int) $seed['policyEn']), $bodyOf((int) $seed['policyEn'])];
        // 行内容的指纹：浏览次数除外（前台每看一次就加一，和翻译无关）
        $stable = array_map(static fn (array $row): array => array_diff_key($row, ['views' => true]), $rows);
        $out = ['hash' => hash('sha256', json_encode($stable, JSON_THROW_ON_ERROR)),
            'status' => [(int) $rows[0]['status'], (int) $rows[1]['status'], (int) $rows[2]['status']],
            'article_url' => contentUrl($rows[0]), 'page_url' => channelUrl($rows[1]),
            'article_rows' => (int) $db->fetchColumn("SELECT COUNT(*) FROM {$p}contents WHERE translation_group_id = ? AND lang = 'en' AND deleted_at IS NULL", [(int) $seed['reviewedSrc']]),
            'page_rows' => (int) $db->fetchColumn("SELECT COUNT(*) FROM {$p}channels WHERE translation_group_id = ? AND lang = 'en'", [(int) $seed['policy']]),
            'page_bodies' => (int) $db->fetchColumn("SELECT COUNT(*) FROM {$p}contents WHERE channel_id = ?", [(int) $seed['policyEn']]),
            'proposals' => (int) $db->fetchColumn("SELECT COUNT(*) FROM {$p}translation_links WHERE proposal_json <> '' AND ((table_name = 'contents' AND target_id = ?) OR (table_name = 'channels' AND target_id = ?))",
                [(int) $seed['reviewedEn'], (int) $seed['policyEn']])];
        break;

    case 'touch':
        $db->execute("UPDATE {$p}contents SET title = 'E2E年度报告（修订）' WHERE id = ?", [(int) $seed['reviewedSrc']]);
        $db->execute("UPDATE {$p}contents SET content = '<p>E2E质保政策（修订）</p>' WHERE channel_id = ?", [(int) $seed['policy']]);
        $out = ['ok' => true];
        break;

    case 'two-bodies':
        // 2.4.0 评审回归：批量更新曾取最新的那一行正文（id DESC），而编辑页打开的是置顶的那一行（is_top DESC, id DESC）。
        // machine：没人碰过的机器草稿，更新直接写；published：编辑页那一行已发布，新译文存为待审
        $states = new TranslationState($db);
        $body = static fn (int $channelId, string $lang, string $content, int $top, int $status): int => (int) contentModel()->create([
            'title' => 'T', 'summary' => 'S', 'content' => $content, 'slug' => 'e2e-pg-' . bin2hex(random_bytes(4)), 'channel_id' => $channelId, 'type' => 'page',
            'lang' => $lang, 'is_top' => $top, 'status' => $status, 'created_at' => $now, 'updated_at' => $now]);
        foreach (['machine' => 'E2E两行正文草稿', 'published' => 'E2E两行正文已发布'] as $kind => $name) {
            $src = $channel($name, 'zh-CN', 0, 'page');
            $srcPinned = $body($src, 'zh-CN', '<p>' . $name . '原文正文</p>', 1, 1);
            $en = $channel('E2E two bodies ' . $kind, 'en', $src, 'page', 0, 0);
            $pinned = $body($en, 'en', '<p>E2E pinned English body (' . $kind . ')</p>', 1, $kind === 'published' ? 1 : 0);
            $secondary = $body($en, 'en', '<p>E2E pinned English body (' . $kind . ')</p>', 0, 0);
            $states->recordMachine('channels', $en, $src, 'en',
                TranslationState::rowFingerprint(channelModel()->find($src), 'name', 'description', contentModel()->find($srcPinned)),
                TranslationState::rowFingerprint(channelModel()->find($en), 'name', 'description', contentModel()->find($pinned)), $now);
            $db->execute("UPDATE {$p}contents SET content = ? WHERE id = ?", ['<p>' . $name . '原文正文（修订）</p>', $srcPinned]);
            $out[$kind] = compact('src', 'en', 'pinned', 'secondary');
        }
        break;

    case 'bodies':
        $ids = implode(',', array_map('intval', array_slice($argv, 2)) ?: [0]);
        $out = array_map(static fn (array $r): array => array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, $r),
            $db->fetchAll("SELECT id, channel_id, is_top, status, title, content, updated_at FROM {$p}contents WHERE channel_id IN ({$ids}) ORDER BY id"));
        break;

    case 'category':
        $src = (int) productCategoryModel()->create(['name' => 'E2E液压泵', 'slug' => 'e2e-pc-' . bin2hex(random_bytes(4)), 'description' => 'E2E液压泵的分类说明',
            'lang' => 'zh-CN', 'status' => 1, 'created_at' => $now]);
        $db->execute("UPDATE {$p}product_categories SET translation_group_id = id WHERE id = ?", [$src]);
        $en = (int) productCategoryModel()->create(['name' => 'E2E Hydraulic pumps (live)', 'slug' => 'e2e-pc-' . bin2hex(random_bytes(4)), 'description' => 'E2E live English description',
            'lang' => 'en', 'translation_group_id' => $src, 'status' => 1, 'created_at' => $now]);
        (new TranslationState($db))->recordMachine('product_categories', $en, $src, 'en',
            TranslationState::rowFingerprint(productCategoryModel()->find($src), 'name', 'description'),
            TranslationState::rowFingerprint(productCategoryModel()->find($en), 'name', 'description'), $now);
        // 英文分类的前台地址：本进程的显示语言是站点默认语言，按地址模式补上英文
        $url = productCategoryUrl(productCategoryModel()->find($en));
        $url = isDynamicUrlMode() ? $url . (str_contains($url, '?') ? '&' : '?') . '_lang=en' : '/en' . $url;
        $out = ['src' => $src, 'en' => $en, 'url' => $url];
        break;

    case 'category-row':
        $id = (int) ($argv[2] ?? 0);
        $row = (array) $db->fetchOne("SELECT name, description, seo_title, status FROM {$p}product_categories WHERE id = ?", [$id]);
        $link = (new TranslationState($db))->link('product_categories', $id);
        $out = ['name' => (string) ($row['name'] ?? ''), 'description' => (string) ($row['description'] ?? ''), 'status' => (int) ($row['status'] ?? -1),
            'state' => (string) ($link['state'] ?? ''), 'proposal' => (string) ($link['proposal_json'] ?? '') !== ''];
        break;

    case 'category-batch':
        // 2.4.0 执行单第 07 项：分类批次的四种英文译文；原文改过之后四条都算过期
        $states = new TranslationState($db);
        $fp = static fn (int $id): string => TranslationState::rowFingerprint((array) productCategoryModel()->find($id), 'name', 'description');
        foreach (['edited' => 0, 'reviewed' => 1, 'live' => 1, 'draft' => 0] as $kind => $status) {
            $src = (int) productCategoryModel()->create(['name' => 'E2E分类批量-' . $kind, 'slug' => 'e2e-pcb-' . bin2hex(random_bytes(4)), 'description' => 'E2E分类批量说明-' . $kind,
                'lang' => 'zh-CN', 'status' => 1, 'created_at' => $now]);
            $db->execute("UPDATE {$p}product_categories SET translation_group_id = id WHERE id = ?", [$src]);
            $en = (int) productCategoryModel()->create(['name' => 'E2E batch category ' . $kind, 'slug' => 'e2e-pcb-' . bin2hex(random_bytes(4)), 'description' => 'E2E batch description ' . $kind,
                'lang' => 'en', 'translation_group_id' => $src, 'status' => $status, 'created_at' => $now]);
            if ($kind === 'reviewed') $states->markReviewed('product_categories', $en, $src, 'en', $fp($src), $fp($en), 1, $now);
            else $states->recordMachine('product_categories', $en, $src, 'en', $fp($src), $fp($en), $now);
            if ($kind === 'edited') $db->execute("UPDATE {$p}product_categories SET name = ? WHERE id = ?", ['E2E batch category edited by sales', $en]);
            $db->execute("UPDATE {$p}product_categories SET name = ?, description = ? WHERE id = ?", ['E2E分类批量-' . $kind . '（修订）', 'E2E分类批量说明（修订）-' . $kind, $src]);
            $url = productCategoryUrl(productCategoryModel()->find($en));
            $out[$kind] = ['src' => $src, 'en' => $en, 'url' => isDynamicUrlMode() ? $url . (str_contains($url, '?') ? '&' : '?') . '_lang=en' : '/en' . $url];
        }
        break;

    case 'race':
        // 旧产品分类翻译页的并发：页面在保存开始时读快照，写入前锁行重读。触发器在本请求第一次碰这一行时把它改掉，
        // 等于别人恰好在读快照与写入之间发布或改了名。没有锁行重读的旧代码会照旧快照覆盖
        $id = (int) ($argv[2] ?? 0);
        $what = (string) ($argv[3] ?? 'off');
        $db->getPdo()->exec('DROP TRIGGER IF EXISTS e2e_category_race');
        if ($what === 'publish' || $what === 'rename') {
            [$set, $when] = $what === 'publish' ? ['status = 1', 'NEW.status = 0'] : ["name = 'E2E renamed by a colleague'", "NEW.name <> 'E2E renamed by a colleague'"];
            $db->getPdo()->exec("CREATE TRIGGER e2e_category_race AFTER UPDATE ON {$p}product_categories WHEN NEW.id = {$id} AND {$when} BEGIN UPDATE {$p}product_categories SET {$set} WHERE id = {$id}; END");
        }
        $out = ['race' => $what, 'id' => $id];
        break;

    case 'create':
        $out = (new TranslationBatches($db))->create(1, array_map('intval', array_slice($argv, 5)), explode(',', (string) $argv[4]), 'zh-CN', $now, (string) $argv[3], (string) $argv[2]);
        break;

    case 'expire':
        $out = ['changed' => $db->execute("UPDATE {$p}translation_batch_items SET lease_until = 0 WHERE batch_id = ? AND status IN ('pending', 'generating')", [(int) ($argv[2] ?? 0)])];
        break;

    case 'worker':
        $out = ['drained' => (new TranslationBatches($db))->drain(45)];
        break;

    case 'spec-product':
        // 代码带随机后缀：同一个一次性站点上重跑也不撞代码
        $tag = bin2hex(random_bytes(3));
        $def = static fn (string $code, string $type, string $rule, array $labels, string $unit = ''): int => ProductSpecDefs::create([
            'code' => 'e2e_' . $code . '_' . $tag, 'value_type' => $type, 'unit' => $unit, 'labels' => $labels, 'translate_rule' => $rule, 'status' => 1]);
        $defs = [
            'model_no' => $def('model_no', 'text', 'keep', ['zh-CN' => '型号']),
            'tolerance' => $def('tolerance', 'text', 'keep', ['zh-CN' => '公差']),
            'outer_dia' => $def('outer_dia', 'number', 'label', ['zh-CN' => '外径'], 'mm'),
            'rated_load' => $def('rated_load', 'range', 'label', ['zh-CN' => '额定载荷', 'en' => 'Rated load (reviewed)'], 'kN'),
            'torque' => $def('torque', 'text', (string) ($argv[2] ?? ''), ['zh-CN' => '扭矩']),
            'material' => $def('material', 'text', 'value', ['zh-CN' => '材质']),
            'note' => $def('note', 'text', '', ['zh-CN' => '检验']),
            'mounting' => $def('mounting', 'text', 'value', ['zh-CN' => '安装方式']),
        ];
        $src = (int) productModel()->create(['title' => 'E2E回转支承', 'summary' => 'E2E回转支承摘要', 'content' => '<p>E2E回转支承正文</p>',
            'specs' => json_encode([['name' => '型号', 'value' => '011.25.500'], ['name' => '安装方式', 'value' => '螺栓连接 M20×1.5'], ['name' => '润滑', 'value' => '锂基润滑脂']], JSON_UNESCAPED_UNICODE),
            'slug' => 'e2e-ps-' . $tag, 'lang' => 'zh-CN', 'translation_group_id' => 0, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $db->execute("UPDATE {$p}products SET translation_group_id = id WHERE id = ?", [$src]);
        $posted = ['e2e_model_no_' . $tag => 'YKS-011.25.500', 'e2e_tolerance_' . $tag => '±0.05 mm', 'e2e_outer_dia_' . $tag => '500',
            'e2e_rated_load_' . $tag => ['min' => '120', 'max' => '180'], 'e2e_torque_' . $tag => '最大 35 kN·m（静态）',
            'e2e_material_' . $tag => '42CrMo 合金钢', 'e2e_note_' . $tag => '出厂前逐件检测'];
        $entries = ProductSpecValues::mergeInput([], $posted, array_fill_keys(array_keys($posted), '1'), 'zh-CN');
        ProductSpecValues::replace($src, 'zh-CN', ProductSpecValues::validate($entries, [], 'zh-CN'));
        metaModel()->set('product', $src, ProductSpecValues::LEGACY_MAP_META, json_encode(['型号' => 'e2e_model_no_' . $tag, '安装方式' => 'e2e_mounting_' . $tag], JSON_UNESCAPED_UNICODE));
        $out = ['src' => $src, 'tag' => $tag, 'defs' => $defs];
        break;

    case 'spec-state':
        $src = (int) ($argv[2] ?? 0);
        $suffix = '_' . (string) ($argv[3] ?? '');
        $short = static fn (string $code): string => (string) preg_replace('/^e2e_(.*)' . preg_quote($suffix, '/') . '$/', '$1', $code);
        $out = ['texts' => [], 'shared' => [], 'labels' => [], 'rules' => [], 'targets' => [], 'specs' => [], 'links' => []];
        foreach ($db->fetchAll("SELECT d.code, v.lang, v.value_key, v.value_text, v.num_min, v.num_max FROM {$p}product_spec_values v JOIN {$p}product_spec_defs d ON d.id = v.def_id
            WHERE v.product_key = ? AND d.code LIKE ? ORDER BY d.code, v.lang, v.sort_order", [$src, '%' . $suffix]) as $row) {
            if ((string) $row['lang'] === '') $out['shared'][] = [$short((string) $row['code']), (string) $row['value_key'], (string) $row['value_text'], (string) $row['num_min'], (string) $row['num_max']];
            else $out['texts'][(string) $row['lang']][$short((string) $row['code'])] = (string) $row['value_text'];
        }
        ProductSpecDefs::forget();
        foreach (ProductSpecDefs::byCode() as $code => $d) {
            if (!str_ends_with((string) $code, $suffix)) continue;
            $out['labels'][$short((string) $code)] = $d['labels'];
            $out['rules'][$short((string) $code)] = (string) $d['translate_rule'];
        }
        $states = new TranslationState($db);
        foreach (['en', 'ja'] as $lang) {
            $id = (int) $db->fetchColumn("SELECT id FROM {$p}products WHERE translation_group_id = ? AND lang = ?", [$src, $lang]);
            if ($id === 0) continue;
            $link = $states->link('products', $id);
            $out['targets'][$lang] = $id;
            $out['titles'][$lang] = (string) productModel()->find($id)['title'];
            $out['specs'][$lang] = json_decode((string) productModel()->find($id)['specs'], true);
            $out['links'][$lang] = ['state' => (string) ($link['state'] ?? ''), 'proposal' => (string) ($link['proposal_json'] ?? '') !== ''];
        }
        break;

    case 'spec-shared':
        $src = (int) ($argv[2] ?? 0);
        $code = 'e2e_outer_dia_' . (string) ($argv[3] ?? '');
        $published = ProductSpecValues::forProduct($src, 'zh-CN');
        $entries = ProductSpecValues::mergeInput($published, [$code => (string) ($argv[4] ?? '')], [$code => '1'], 'zh-CN');
        $out = ['changed' => ProductSpecValues::replace($src, 'zh-CN', ProductSpecValues::validate($entries, $published, 'zh-CN'))];
        break;

    case 'product-draft':
        $record = contentRevisionModel()->productEditDraft((int) ($argv[2] ?? 0));
        $out = ['draft' => $record !== null];
        if ($record !== null) {
            $snapshot = json_decode((string) $record['snapshot'], true);
            $out['title'] = (string) ($snapshot['fields']['title'] ?? '');
            $out['specv'] = [];
            foreach ((array) ($snapshot['specv'] ?? []) as $entry) {
                $value = (string) ($entry['text'] ?? '') !== '' ? (string) $entry['text'] : (string) ($entry['min'] ?? '');
                $out['specv'][(string) preg_replace('/^e2e_(.*)_[0-9a-f]{6}$/', '$1', (string) $entry['def'])] = $value;
            }
        }
        break;

    case 'glossary-article':
        if ($seed === []) throw new RuntimeException('seed first');
        $id = $article('回转支承选型指南', (int) $seed['news'], 'zh-CN', 0, '<p>型号 YKS-011.25.500 <a href="/products/yks.html">回转支承</a>，外径 500 mm。</p>');
        $db->execute("UPDATE {$p}contents SET translation_group_id = id, summary = ? WHERE id = ?", ['回转支承选型要点', $id]);
        $out = ['src' => $id];
        break;

    case 'glossary-state':
        $src = (int) ($argv[2] ?? 0);
        $states = new TranslationState($db);
        $out = ['rows' => [], 'settings' => []];
        foreach ($db->fetchAll("SELECT id, lang, title, summary, content, status FROM {$p}contents WHERE translation_group_id = ? AND id <> ? AND deleted_at IS NULL ORDER BY lang", [$src, $src]) as $row) {
            $link = $states->link('contents', (int) $row['id']);
            $out['rows'][(string) $row['lang']] = ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'summary' => (string) $row['summary'], 'content' => (string) $row['content'],
                'status' => (int) $row['status'], 'state' => (string) ($link['state'] ?? ''), 'proposal' => (string) ($link['proposal_json'] ?? '') !== ''];
        }
        foreach ($db->fetchAll("SELECT `key`, value FROM {$p}settings WHERE `key` LIKE 'translation_glossary_%' ORDER BY `key`") as $row) {
            $out['settings'][substr((string) $row['key'], strlen('translation_glossary_'))] = json_decode((string) $row['value'], true);
        }
        break;

    case 'glossary-category':
        // 第 07 项：中文分类名称与说明都含「回转支承」；英文分类是机器译的、后来有人把名称改成销售用语，且未启用（只因人改过而受保护）
        $src = (int) productCategoryModel()->create(['name' => '回转支承', 'slug' => 'e2e-gc-' . bin2hex(random_bytes(4)), 'description' => '回转支承的分类说明',
            'lang' => 'zh-CN', 'status' => 1, 'created_at' => $now]);
        $db->execute("UPDATE {$p}product_categories SET translation_group_id = id WHERE id = ?", [$src]);
        $en = (int) productCategoryModel()->create(['name' => 'Turntable bearings', 'slug' => 'e2e-gc-' . bin2hex(random_bytes(4)), 'description' => 'Old machine description',
            'lang' => 'en', 'translation_group_id' => $src, 'status' => 0, 'created_at' => $now]);
        (new TranslationState($db))->recordMachine('product_categories', $en, $src, 'en',
            TranslationState::rowFingerprint(productCategoryModel()->find($src), 'name', 'description'),
            TranslationState::rowFingerprint(productCategoryModel()->find($en), 'name', 'description'), $now);
        $db->execute("UPDATE {$p}product_categories SET name = ? WHERE id = ?", ['Slewing rings for wind turbines', $en]);
        $out = ['src' => $src, 'en' => $en];
        break;

    case 'glossary-category-state':
        // 一个分类组各语言的行、读时状态（edited/reviewed/protected）与待审标记
        $src = (int) ($argv[2] ?? 0);
        $states = new TranslationState($db);
        $source = productCategoryModel()->find($src);
        $out = [];
        foreach ($db->fetchAll("SELECT * FROM {$p}product_categories WHERE translation_group_id = ? AND id <> ? ORDER BY lang", [$src, $src]) as $row) {
            $link = $states->link('product_categories', (int) $row['id']);
            $status = TranslationState::status($link, TranslationState::rowPrint((array) $source, 'name', 'description'), TranslationState::rowPrint($row, 'name', 'description'));
            $out[(string) $row['lang']] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'description' => (string) $row['description'], 'status' => (int) $row['status'],
                'state' => (string) ($link['state'] ?? ''), 'edited' => $status['edited'], 'protected' => $status['protected'], 'proposal' => $status['proposal']];
        }
        break;

    case 'category-enable':
        // 启用（上线）一个分类：启用状态不算可翻译字段，机器译文的状态不变，但上线后受保护
        $db->execute("UPDATE {$p}product_categories SET status = 1 WHERE id = ?", [(int) ($argv[2] ?? 0)]);
        $out = ['ok' => true];
        break;

    case 'cron-token':
        $out = ['token' => Cron::token()];
        break;

    default:
        fwrite(STDERR, "unknown action\n");
        exit(2);
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
