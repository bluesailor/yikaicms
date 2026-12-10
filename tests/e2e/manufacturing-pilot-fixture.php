<?php
/**
 * 2.4.0 执行单第 09 项：制造业试点的本地演练夹具（只在一次性 SQLite 测试站里跑，由 manufacturing-pilot.spec.js 调用）。
 * 没有客户数据：导入包是合成的脱敏样板（与产品导入测试同一套生成法，换成回转支承类的通用品名、型号与参数），
 * 不含任何真实企业名称、联系人或图片。每个动作打印一行 JSON（含本步机器用时 seconds）。
 *
 *   package <款数>           incoming/pilot-sb 下生成导入包：三个分类（回转支承 / 齿圈 / 配件），每款一张不同的图、型号与两项参数
 *   change <款数>            把包里前 N 款的标题与摘要改掉（模拟客户发来改过的表格）
 *   queue                    预览 + 建任务 + 排队（与页面 job_create 相同），输出预览统计
 *   worker <任务>            一个执行者把这个任务跑完
 *   undo <任务>              整批撤销
 *   snapshot                 这个包的产品与分类在库里的指纹（按导入键排序；去掉浏览量、更新时间这类计数列）
 *   product <导入键>         这批导入里的一款：原文行（型号、参数）与英、日译文行（状态、标题、型号、参数、分类及其状态）、日文前台地址
 *   category-enable <id>     启用分类批次建的某个非默认语言试点分类草稿（前台产品页要求分类启用；分类的审阅与发布见 translation-batches-content）
 *   content                  「试点新闻」栏目下 10 篇文章 + 3 个单页（中文），输出编号
 *   restore                  删掉本夹具建的全部数据与导入包（同一个一次性站点上可以重跑）
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
define('ROOT_PATH', dirname(__DIR__, 2));
if (!is_file(ROOT_PATH . '/storage/.smoke-state-backup/manifest.json') || !str_starts_with(basename(ROOT_PATH), 'yikai-e2e-')) {
    throw new RuntimeException('Disposable site required');
}
define('IK_CLI', true);
require ROOT_PATH . '/config/config.php';
if (DB_DRIVER !== 'sqlite' || parse_url(SITE_URL, PHP_URL_HOST) !== '127.0.0.1') throw new RuntimeException('Local SQLite required');
require_once ROOT_PATH . '/includes/init.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportPlanner.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportSiteDb.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportWorker.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportJobs.php';

$started = microtime(true);
$out = static function (array $data) use ($started): never {
    echo json_encode($data + ['seconds' => round(microtime(true) - $started, 3)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
};
$action = (string) ($argv[1] ?? '');
$p = DB_PREFIX;
$prefix = 'pilot-sb';
$dir = ROOT_PATH . "/storage/product-import/incoming/{$prefix}";
$jobs = new ProductImportJobs(ROOT_PATH . '/storage/product-import/jobs');
$lang = siteLang();
$stateFile = ROOT_PATH . '/storage/e2e-manufacturing-pilot.json';
$state = is_file($stateFile) ? (array) json_decode((string) file_get_contents($stateFile), true) : [];
$saveState = static fn (array $s) => file_put_contents($stateFile, json_encode($s, JSON_UNESCAPED_UNICODE));

$categories = [
    ['key' => "{$prefix}-slewing", 'name' => '试点 单排球式回转支承', 'model' => 'SB'],
    ['key' => "{$prefix}-gear", 'name' => '试点 外齿圈', 'model' => 'GR'],
    ['key' => "{$prefix}-parts", 'name' => '试点 配件与密封', 'model' => 'AC'],
];

if ($action === 'package') {
    $count = max(3, min(200, (int) ($argv[2] ?? 100)));
    if (!is_dir($dir . '/images')) mkdir($dir . '/images', 0755, true);
    $products = [];
    for ($i = 1; $i <= $count; $i++) {
        $category = $categories[($i - 1) % 3];
        $img = imagecreatetruecolor(320, 320);
        imagefill($img, 0, 0, imagecolorallocate($img, ($i * 37) % 256, ($i * 91) % 256, ($i * 53) % 256));
        imagestring($img, 5, 20, 20, "PILOT-{$category['model']}-{$i}", imagecolorallocate($img, 255, 255, 255));
        imagepng($img, "{$dir}/images/p{$i}.png");
        $outer = 400 + $i * 10;
        $products[] = ['key' => "{$prefix}-{$i}", 'title' => sprintf('%s PILOT-%s-%03d', $category['name'], $category['model'], $i), 'category' => $category['key'],
            'cover' => "images/p{$i}.png", 'model' => sprintf('PILOT-%s-%03d', $category['model'], $i),
            'summary' => "外径 {$outer} mm，适用于工程机械与回转平台（脱敏样板）",
            'content' => "<p>试点产品 {$i} 的详情（脱敏样板，不含真实企业数据）。</p>",
            'specs' => ['外径 (mm)' => (string) $outer, '材料' => '42CrMo']];
    }
    file_put_contents("{$dir}/products.json", json_encode([
        'format' => 'yikai-product-package', 'version' => 1, 'lang' => $lang,
        'categories' => array_map(static fn (array $c): array => ['key' => $c['key'], 'name' => $c['name']], $categories),
        'products' => $products,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    $out(['products' => count($products), 'categories' => count($categories)]);
}

if ($action === 'change') {
    $n = max(1, (int) ($argv[2] ?? 10));
    $manifest = json_decode((string) file_get_contents("{$dir}/products.json"), true);
    foreach (array_slice(array_keys($manifest['products']), 0, $n) as $i) {
        $manifest['products'][$i]['title'] .= '（改版）';
        $manifest['products'][$i]['summary'] .= '；2026-12 改版';
    }
    file_put_contents("{$dir}/products.json", json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    $out(['changed' => $n]);
}

if ($action === 'queue') {
    $package = ProductImportPackage::fromDirectory($dir, ROOT_PATH);
    $plan = (new ProductImportPlanner($package, new ProductImportSiteDb($lang, ROOT_PATH)))->plan();
    // v2.3.0 没有表格列对应（2.3.4 起），同一个夹具也能在 v2.3.0 上跑导入对照
    $job = ProductImportRunner::newJob($plan, [], $dir, $lang, 1, $prefix, method_exists($package, 'columnMapping') ? $package->columnMapping() : []);
    $jobs->save($job);
    $jobs->markActive((string) $job['id']);
    $changed = array_values(array_filter($plan['products'], static fn (array $r): bool => $r['action'] === 'update' && $r['changes'] !== []));
    $out(['job' => $job['id'], 'summary' => $plan['summary'], 'errors' => array_column($plan['errors'], 'code'),
        'changed_keys' => array_column($changed, 'key'), 'changes' => array_values(array_unique(array_merge([], ...array_map(static fn (array $r): array => (array) $r['changes'], $changed))))]);
}

if ($action === 'worker' || $action === 'undo') {
    $id = (string) ($argv[2] ?? '');
    $worker = new ProductImportWorker($jobs, ROOT_PATH);
    $result = $action === 'undo' ? $worker->undo($id) : $worker->runJob($id, 300, 'cli');
    $job = $jobs->load($id) ?? [];
    $out(['result' => $result['result'], 'status' => $result['job']['status'] ?? ($job['status'] ?? null),
        'created_products' => count((array) ($job['created']['products'] ?? [])), 'created_categories' => count((array) ($job['created']['categories'] ?? [])),
        'updated_products' => count((array) ($job['updated_ids'] ?? [])), 'undo_conflicts' => count((array) ($job['undo_conflicts'] ?? [])), 'failed' => count(array_filter((array) ($job['items'] ?? []), static fn (array $r): bool => ($r['status'] ?? '') === 'error'))]);
}

if ($action === 'snapshot') {
    $volatile = array_flip(['views', 'updated_at']);
    $rows = [];
    foreach (db()->fetchAll("SELECT * FROM {$p}products WHERE deleted_at IS NULL ORDER BY id") as $row) {
        $key = (string) getMeta('product', (int) $row['id'], 'import_key');
        if (!str_starts_with($key, $prefix . '-')) continue;
        $row = array_diff_key($row, $volatile);
        ksort($row);
        $rows[$key] = $row;
    }
    ksort($rows);
    $cats = db()->fetchAll("SELECT id, name, slug, parent_id, status FROM {$p}product_categories WHERE name LIKE '试点 %' AND lang = ? ORDER BY name", [$lang]);
    $categoryIds = array_map('intval', array_column($cats, 'id'));
    $cats = array_map(static fn (array $c): array => array_diff_key($c, ['id' => 1]), $cats);
    $out(['products' => count($rows), 'categories' => count($cats), 'hash' => hash('sha256', json_encode([$rows, $cats], JSON_UNESCAPED_UNICODE)),
        'models' => count(array_unique(array_column($rows, 'model'))), 'category_ids' => $categoryIds,
        'product_ids' => array_map('intval', array_column($rows, 'id'))]);
}

if ($action === 'product') {
    $key = (string) ($argv[2] ?? '');
    if (!preg_match('/^pilot-sb-[0-9]+$/D', $key)) throw new InvalidArgumentException('bad key');
    $src = null;
    foreach (db()->fetchAll("SELECT * FROM {$p}products WHERE lang = ? AND deleted_at IS NULL ORDER BY id", [$lang]) as $row) {
        if ((string) getMeta('product', (int) $row['id'], 'import_key') === $key) { $src = $row; break; }
    }
    if ($src === null) throw new RuntimeException('not imported');
    $view = static function (array $row): array {
        $category = (array) productCategoryModel()->find((int) $row['category_id']);
        return ['id' => (int) $row['id'], 'lang' => (string) $row['lang'], 'status' => (int) $row['status'], 'title' => (string) $row['title'],
            'model' => (string) $row['model'], 'summary' => (string) $row['summary'], 'specs' => json_decode((string) $row['specs'], true),
            'category_id' => (int) $row['category_id'], 'category_lang' => (string) ($category['lang'] ?? ''), 'category_status' => (int) ($category['status'] ?? -1)];
    };
    $translations = [];
    $urls = [];
    foreach (db()->fetchAll("SELECT * FROM {$p}products WHERE translation_group_id = ? AND id <> ? AND deleted_at IS NULL ORDER BY id", [(int) $src['id'], (int) $src['id']]) as $row) {
        $translations[(string) $row['lang']] = $view($row);
        // 前台正式地址带分类别名（与 product-template-sample-fixture 的 state 同一算法）
        $row['category_slug'] = (string) (productCategoryModel()->find((int) $row['category_id'])['slug'] ?? '');
        $urls[(string) $row['lang']] = productPrettyUrl($row);
    }
    $out(['key' => $key, 'src' => $view($src), 'translations' => $translations, 'urls' => $urls]);
}

if ($action === 'category-enable') {
    $row = (array) productCategoryModel()->find((int) ($argv[2] ?? 0));
    if ($row === [] || (string) $row['lang'] === $lang || (int) $row['translation_group_id'] === (int) $row['id']) throw new RuntimeException('not a pilot translation');
    db()->execute("UPDATE {$p}product_categories SET status = 1 WHERE id = ?", [(int) $row['id']]);
    HtmlCache::invalidate();
    $out(['id' => (int) $row['id'], 'status' => 1]);
}

if ($action === 'content') {
    $now = time();
    $news = (int) channelModel()->create(['name' => '试点新闻', 'slug' => 'pilot-news-' . bin2hex(random_bytes(3)), 'type' => 'list', 'lang' => $lang,
        'description' => '试点新闻栏目（脱敏样板）', 'status' => 1, 'created_at' => $now]);
    db()->execute("UPDATE {$p}channels SET translation_group_id = id WHERE id = ?", [$news]);
    $articles = [];
    for ($i = 1; $i <= 10; $i++) {
        $articles[] = (int) contentModel()->create(['title' => "试点新闻 {$i}：回转支承安装与保养要点", 'summary' => "试点新闻 {$i} 的摘要（脱敏样板）",
            'content' => "<p>试点新闻 {$i} 正文：安装前检查螺栓预紧力，定期补充润滑脂。</p>", 'slug' => 'pilot-a-' . bin2hex(random_bytes(3)),
            'channel_id' => $news, 'type' => 'article', 'lang' => $lang, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
    }
    $pages = [];
    foreach (['试点 关于我们', '试点 质量控制', '试点 联系我们'] as $name) {
        $id = (int) channelModel()->create(['name' => $name, 'slug' => 'pilot-pg-' . bin2hex(random_bytes(3)), 'type' => 'page', 'lang' => $lang,
            'description' => $name . ' 描述', 'status' => 1, 'created_at' => $now]);
        db()->execute("UPDATE {$p}channels SET translation_group_id = id WHERE id = ?", [$id]);
        contentModel()->create(['title' => $name, 'summary' => $name . ' 摘要', 'content' => '<p>' . $name . ' 页面正文（脱敏样板）</p>', 'slug' => 'pilot-pgb-' . bin2hex(random_bytes(3)),
            'channel_id' => $id, 'type' => 'page', 'lang' => $lang, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $pages[] = $id;
    }
    $saveState(['channels' => array_merge([$news], $pages)]);
    $out(['articles' => $articles, 'pages' => $pages, 'news' => $news]);
}

if ($action === 'restore') {
    $channels = array_map('intval', (array) ($state['channels'] ?? []));
    $groups = $channels === [] ? [] : array_column(db()->fetchAll("SELECT id FROM {$p}channels WHERE translation_group_id IN (" . implode(',', $channels) . ')'), 'id');
    $removed = 0;
    if ($groups !== []) {
        $in = implode(',', array_map('intval', $groups));
        $articleIds = array_column(db()->fetchAll("SELECT id FROM {$p}contents WHERE channel_id IN ({$in})"), 'id');
        $articleGroups = $articleIds === [] ? [] : array_column(db()->fetchAll("SELECT id FROM {$p}contents WHERE translation_group_id IN (" . implode(',', array_map('intval', $articleIds)) . ')'), 'id');
        $all = array_unique(array_merge($articleIds, $articleGroups));
        if ($all !== []) $removed += db()->execute("DELETE FROM {$p}contents WHERE id IN (" . implode(',', array_map('intval', $all)) . ')');
        $removed += db()->execute("DELETE FROM {$p}channels WHERE id IN ({$in})");
    }
    if (is_dir($dir)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
    if (is_file($stateFile)) unlink($stateFile);
    $out(['removed_rows' => $removed]);
}

throw new InvalidArgumentException('unknown action');
