<?php
/**
 * 关键页查询次数（2.0.5 §5.3a 性能回归）：一次性沙盒站点（当前工作树 git ls-files + 真实安装器 + 演示数据），
 * 服务器带 YK_QUERY_COUNT=1 起，每个请求执行的语句数写进 storage/logs/query-count.log（Database::enableQueryCount）。
 *
 * 两类断言：
 *   1. N+1：列表页每页 6 条与 24 条的查询数之差不超过 N1_SLACK——条目多了查询不该跟着涨（每条都有一批 metas）；
 *   2. 预算：每页不超过 BUDGET 里的上限（按 2026-10-06 实测留余量；改大要说明原因）。
 *
 * 用法：php tests/e2e/query-budget-sandbox.php <仓库目录> [--report] [--sql]
 *   --report 只打印实测表、不判预算（调预算时用）；--sql 另把每页的语句存成 sql-<页>-<条数>.log 并保留沙盒（排查用）。全部通过时删除沙盒，失败时保留供排查。
 */
declare(strict_types=1);

$repo = rtrim(str_replace('\\', '/', $argv[1] ?? ''), '/');
$reportOnly = in_array('--report', $argv, true);
$sqlMode = in_array('--sql', $argv, true);
if (!is_file($repo . '/index.php')) { fwrite(STDERR, "bad repo\n"); exit(2); }
$php = PHP_BINARY;

/**
 * 页面 → 查询数上限（每页 24 条时）。2026-10-06 实测（导航一次取出 + 只读请求内记住栏目之后）再留约 15%：
 * 首页 53、英文首页 64、新闻列表 46、文章 42、产品列表 45、产品 51、案例列表 46、单页 36、搜索 35、站点地图 6。
 * 改动前同样的页面是 154–210 条（导航每个栏目、子栏目各查一次，一页渲染 4 次）。
 */
const BUDGET = [
    'home' => 62, 'home-en' => 74, 'news-list' => 54, 'article' => 50, 'product-list' => 54, 'product' => 60,
    'case-list' => 54, 'page' => 44, 'search' => 42, 'sitemap' => 10,
    // v2.1：12 行产品循环的 Blox 单页，2026-10-07 实测普通卡片 34、组件卡片 35（母版目录整页只取一次），留约 15%
    'plain-cards' => 40, 'component-cards' => 41,
    // 2.1.1：同一循环，每行两个实例固定在 v1、v2 / 组件套组件；2026-10-15 实测 38 / 35（24 个实例，固定的每个版本读一次快照 + 整页一次修订表检查）
    'pinned-cards' => 43, 'nested-cards' => 41,
    // 2.3.4 结构化参数筛选（设计 §7.4）：不超过产品列表 + 3（定义表一次、选项计数一次、数值上下界一次；筛选条件本身是列表 / 计数查询里的 EXISTS）
    'product-list-spec' => 57, 'product-list-spec-tag' => 57, 'product-list-tag' => 57,
];
const N1_SLACK = 4;

/**
 * 页面 → [本站 CSS+JS 的 KB 上限, 文件数上限]（2.3.0，路线图 CORE-05）。按实测留约 15%，改大要说明原因。
 * 只算本站资源；外部字体、CDN 不算。2026-11-16 实测（演示数据、每页 24 条）：
 * 首页 / 英文首页 525 KB 17 个、单页 518 KB 11 个、产品 379 KB 12 个、产品列表 316 KB 9 个，其余 304 KB 8 个。
 */
const ASSET_BUDGET = [
    'home' => [604, 20], 'home-en' => [604, 20], 'page' => [360, 12], 'product' => [436, 14], 'product-list' => [364, 11],
    'news-list' => [350, 10], 'article' => [350, 10], 'case-list' => [350, 10], 'search' => [350, 10],
    'product-list-spec' => [364, 11], 'product-list-spec-tag' => [364, 11], 'product-list-tag' => [364, 11],
    'plain-cards' => [350, 10], 'component-cards' => [350, 10], 'pinned-cards' => [350, 10], 'nested-cards' => [350, 10],
];

$fail = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : "\n     " . substr($detail, 0, 700)) . "\n";
    if (!$ok) $fail++;
};

function http(int $port, string $path, array $post = []): array
{
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => ['Host: main.test:' . $port]]);
    if ($post !== []) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hsize), $m);
    return ['status' => $status, 'location' => trim($m[1] ?? ''), 'body' => substr($raw, $hsize)];
}

$site = str_replace('\\', '/', sys_get_temp_dir()) . '/yk-querybudget-' . bin2hex(random_bytes(4));
mkdir($site, 0700, true);
foreach (explode("\0", trim((string) shell_exec('git -C ' . escapeshellarg($repo) . ' ls-files -z'))) as $rel) {
    if ($rel === '' || preg_match('#^(?:tests|docs|\.github|node_modules)/#', $rel) || !is_file($repo . '/' . $rel)) continue;
    if (!is_dir(dirname($site . '/' . $rel))) mkdir(dirname($site . '/' . $rel), 0700, true);
    copy($repo . '/' . $rel, $site . '/' . $rel);
}
file_put_contents($site . '/router.php', '<?php
$p = (string) parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$run = static function (string $rel): bool {
    $f = __DIR__ . $rel;
    $_SERVER["SCRIPT_NAME"] = $rel; $_SERVER["SCRIPT_FILENAME"] = $f; $_SERVER["PHP_SELF"] = $rel;
    chdir(dirname($f)); require $f; return true;
};
if ($p !== "/" && is_file(__DIR__ . $p) && !str_ends_with($p, ".php")) return false;
if ($p !== "/" && is_file(__DIR__ . $p)) return $run($p);
if ($p !== "/" && is_dir(__DIR__ . $p) && is_file(rtrim(__DIR__ . $p, "/") . "/index.php")) return $run(rtrim($p, "/") . "/index.php");
return $run("/index.php");
');
file_put_contents($site . '/e2e-driver.php', <<<'PHP'
<?php
define("ROOT_PATH", __DIR__);
require ROOT_PATH . "/config/config.php";
require ROOT_PATH . "/includes/functions.php";
require ROOT_PATH . "/includes/models/autoload.php";
require ROOT_PATH . "/includes/hooks.php";
$t = DB_PREFIX;
if ($argv[1] === "seed") {
    settingModel()->set("url_mode", "pretty");
    settingModel()->set("enabled_languages", json_encode(["zh-CN", "en", "ja"]));
    settingModel()->set("show_lang_switcher", "1");
    settingModel()->set("html_cache_enabled", "0");
    // 凑够条目：新闻 30 篇、产品 30 个、案例 30 个，每条带 6 个 metas（模拟高级字段）
    $copy = static function (string $table, array $row, string $prefix, int $n) use ($t): array {
        unset($row["id"]);
        $ids = [];
        for ($i = 1; $i <= $n; $i++) {
            $id = (int) db()->insert($table, array_merge($row, ["slug" => $prefix . $i, "title" => ucfirst($prefix) . " " . $i, "translation_group_id" => 0]));
            db()->update($table, ["translation_group_id" => $id], "id = ?", [$id]);
            $ids[] = $id;
        }
        return $ids;
    };
    $article = db()->fetchOne("SELECT * FROM {$t}contents WHERE type = 'article' AND lang = 'zh-CN' AND status = 1 ORDER BY id LIMIT 1");   // 演示文章在新闻的子分类里
    $case = db()->fetchOne("SELECT * FROM {$t}contents WHERE type = 'case' AND lang = 'zh-CN' AND status = 1 ORDER BY id LIMIT 1");
    $product = db()->fetchOne("SELECT * FROM {$t}products WHERE lang = 'zh-CN' AND status = 1 ORDER BY id LIMIT 1");
    if (!$article || !$product || !$case) { echo "{}"; exit(1); }
    foreach ($copy("contents", $article, "qb-article-", 30) as $id) for ($k = 1; $k <= 6; $k++) setMeta("content", $id, "qb_field_" . $k, "v" . $k);
    foreach ($copy("contents", $case, "qb-case-", 30) as $id) for ($k = 1; $k <= 6; $k++) setMeta("content", $id, "qb_field_" . $k, "v" . $k);
    $qbProducts = $copy("products", $product, "qb-product-", 30);
    // 2.4.3：40 个分类、两级——分类多不能让每页多出几十条查询（此前一个分类一条）
    $qbParent = 0;
    for ($i = 1; $i <= 40; $i++) {
        $id = (int) db()->insert("product_categories", ["parent_id" => $i % 4 === 1 ? 0 : $qbParent, "name" => "QB category " . $i, "slug" => "qb-category-" . $i, "lang" => "zh-CN", "status" => 1, "sort_order" => $i]);
        if ($i % 4 === 1) $qbParent = $id;
    }
    foreach ($qbProducts as $id) for ($k = 1; $k <= 6; $k++) setMeta("product", $id, "qb_field_" . $k, "v" . $k);
    // 2.3.4：四个可筛选参数（选项、数值、范围、是否），30 个产品都有值；一个标签、一个品牌供组合筛选
    require_once ROOT_PATH . "/includes/ProductSpecs.php";
    ProductSpecDefs::create(["code" => "material", "value_type" => "option", "filterable" => 1, "card" => 1, "labels" => ["zh-CN" => "材质", "en" => "Material"],
        "options" => [["code" => "ss304", "labels" => ["zh-CN" => "304"]], ["code" => "steel", "labels" => ["zh-CN" => "碳钢"]]]]);
    ProductSpecDefs::create(["code" => "length", "value_type" => "number", "unit" => "mm", "filterable" => 1, "card" => 1, "labels" => ["zh-CN" => "长度"]]);
    ProductSpecDefs::create(["code" => "temp", "value_type" => "range", "unit" => "℃", "filterable" => 1, "labels" => ["zh-CN" => "温度"]]);
    ProductSpecDefs::create(["code" => "sealed", "value_type" => "bool", "filterable" => 1, "labels" => ["zh-CN" => "密封"]]);
    $qbBrand = (int) db()->insert("brands", ["name" => "QB Brand", "slug" => "qb-brand", "lang" => "zh-CN", "status" => 1, "sort_order" => 0]);
    $qbTag = (int) db()->insert("product_tags", ["name" => "QB tag", "slug" => "qb-tag", "group_name" => "QB", "lang" => "zh-CN", "status" => 1, "sort_order" => 0]);
    foreach ($qbProducts as $i => $id) {
        ProductSpecValues::replace($id, "zh-CN", [ProductSpecValues::entry("material", "", $i % 2 ? "steel" : "ss304"),
            ProductSpecValues::entry("length", "", "", "", (string) (10 + $i), (string) (10 + $i)), ProductSpecValues::entry("temp", "", "", "", "-20", (string) (40 + $i)),
            ProductSpecValues::entry("sealed", "", "1")]);
        db()->update("products", ["brand_id" => $qbBrand], "id = ?", [$id]);
        db()->insert("product_tag_map", ["product_id" => $id, "tag_id" => $qbTag]);
    }
    // v2.1 组件：同一个 12 行产品循环，一页放普通卡片、一页放组件卡片——组件不能带来按实例的查询
    require_once ROOT_PATH . "/includes/builder/bootstrap.php";
    $master = BloxComponents::processMaster(json_encode(["schema" => 1,
        "settings" => ["component" => ["props" => [["key" => "title", "type" => "text", "label" => "Title", "default" => "x", "targets" => [["node" => "qbc-t", "field" => "text"]]]]]],
        "sections" => [["id" => "qbc-s", "settings" => [], "columns" => [["id" => "qbc-c", "elements" => [["id" => "qbc-root", "type" => "container", "data" => ["children" => [
            ["id" => "qbc-t", "type" => "heading", "data" => ["text" => "x", "level" => "h3"]],
            ["id" => "qbc-b", "type" => "button", "data" => ["text" => "More", "url" => "{{loop.url}}"]],
        ]]]]]]]],
    ]), "tpl0");
    $tpl = bloxTemplateModel()->createDraft("component", "QB card", $master["json"]);
    bloxTemplateModel()->publishDraft($tpl);
    $uuid = (string) json_decode((string) bloxTemplateModel()->find($tpl)["metadata"], true)["component"]["uuid"];
    $loopPage = static function (string $slug, array $card): string {
        $id = (int) channelModel()->create(["name" => $slug, "slug" => $slug, "type" => "page", "lang" => "zh-CN", "status" => 1, "parent_id" => 0, "content" => "", "created_at" => time(), "updated_at" => time()]);
        $json = json_encode(["schema" => 1, "sections" => [["id" => $slug . "-s", "settings" => [], "columns" => [["id" => $slug . "-c", "elements" => [
            ["id" => $slug . "-loop", "type" => "container", "data" => ["_query" => ["source" => "type:product", "limit" => 12], "children" => [$card]]],
        ]]]]]]);
        BloxFeaturePolicy::asTrustedWrite(static fn () => PageBloxDocument::saveAndPublish($id, (string) $json));
        return (string) parse_url(channelUrl(channelModel()->find($id) ?? []), PHP_URL_PATH);
    };
    $plain = $loopPage("qb-plain-cards", ["id" => "qbp-card", "type" => "container", "data" => ["children" => [
        ["id" => "qbp-t", "type" => "heading", "data" => ["text" => "{{loop.title}}", "level" => "h3"]],
        ["id" => "qbp-b", "type" => "button", "data" => ["text" => "More", "url" => "{{loop.url}}"]],
    ]]]);
    $components = $loopPage("qb-component-cards", ["id" => "qbk-card", "type" => "component", "data" => ["component" => $uuid, "props" => ["title" => "{{loop.title}}"]]]);
    // 2.1.1：每行两个实例分别固定在 v1、v2（母版已到 v3）——每个固定的版本整页只多读一次快照，不按实例查
    for ($v = 2; $v <= 3; $v++) {
        bloxTemplateModel()->updateDraft($tpl, $master["json"], []);
        bloxTemplateModel()->publishDraft($tpl);
    }
    $pinned = $loopPage("qb-pinned-cards", ["id" => "qbn-card", "type" => "container", "data" => ["children" => [
        ["id" => "qbn-v1", "type" => "component", "data" => ["component" => $uuid, "pin" => 1, "props" => ["title" => "{{loop.title}}"]]],
        ["id" => "qbn-v2", "type" => "component", "data" => ["component" => $uuid, "pin" => 2, "props" => ["title" => "{{loop.title}}"]]],
    ]]]);
    // 组件套组件：外层母版里放这张卡片，循环 12 行 = 24 个实例；母版目录仍是整页一次
    $outer = BloxComponents::processMaster(json_encode(["schema" => 1, "settings" => [],
        "sections" => [["id" => "qbo-s", "settings" => [], "columns" => [["id" => "qbo-c", "elements" => [["id" => "qbo-root", "type" => "container", "data" => ["children" => [
            ["id" => "qbo-inner", "type" => "component", "data" => ["component" => $uuid, "props" => ["title" => "{{loop.title}}"]]],
        ]]]]]]]],
    ]), "tpl0");
    $outerTpl = bloxTemplateModel()->createDraft("component", "QB outer", $outer["json"]);
    bloxTemplateModel()->publishDraft($outerTpl);
    $outerUuid = (string) json_decode((string) bloxTemplateModel()->find($outerTpl)["metadata"], true)["component"]["uuid"];
    $nested = $loopPage("qb-nested-cards", ["id" => "qbo-card", "type" => "component", "data" => ["component" => $outerUuid]]);
    settingModel()->rotateHtmlCacheGeneration();
    echo json_encode(["article" => contentDefaultPrettyUrl($article + ["type" => "article"]), "product" => productPrettyUrl($product),
        "plain_cards" => $plain, "component_cards" => $components, "pinned_cards" => $pinned, "nested_cards" => $nested,
        "brand" => $qbBrand, "tag" => $qbTag], JSON_UNESCAPED_SLASHES);
} elseif ($argv[1] === "pagesize") {
    foreach (["product", "article", "case"] as $kind) settingModel()->set("catalog_" . $kind . "_page_size", $argv[2]);
    settingModel()->rotateHtmlCacheGeneration();
    echo "ok";
}
PHP);

$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$log = $site . '/server.log';
$proc = proc_open([$php, '-S', '127.0.0.1:' . $port, '-t', $site, $site . '/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $site, ['YK_QUERY_COUNT' => $sqlMode ? 'sql' : '1'] + getenv(), ['bypass_shell' => true]);
$counts = $site . '/storage/logs/query-count.log';

try {
    $ready = false;
    for ($i = 0; $i < 120 && !$ready; $i++) { usleep(250000); $probe = http($port, '/install/index.php'); $ready = $probe['status'] === 200; }
    $check($ready, 'sandbox server up', (string) @file_get_contents($log));
    if (!$ready) throw new RuntimeException('server');
    $inst = json_decode(http($port, '/install/index.php', [
        'action' => 'install', 'db_driver' => 'sqlite', 'db_prefix' => 'yikai_', 'admin_user' => 'e2e' . bin2hex(random_bytes(2)),
        'admin_pass' => 'E2e#' . bin2hex(random_bytes(8)), 'admin_email' => 'e2e@example.test', 'site_name' => 'E2E',
        'site_url' => 'http://main.test:' . $port, 'site_lang' => 'zh-CN', 'admin_lang' => 'zh-CN', 'install_demo' => '1'])['body'], true);
    $check(is_array($inst) && !empty($inst['success']), 'install with demo data', json_encode($inst));
    $drive = static fn(string ...$args): string => trim((string) shell_exec(escapeshellarg($php) . ' ' . escapeshellarg($site . '/e2e-driver.php') . ' ' . implode(' ', array_map('escapeshellarg', $args))));
    $seed = json_decode($drive('seed'), true);
    $check(is_array($seed) && isset($seed['article']), 'seed 90 entries with 6 metas each', json_encode($seed));
    if (!is_array($seed) || !isset($seed['article'])) throw new RuntimeException('seed');

    $pages = [
        'home' => '/', 'home-en' => '/en/', 'news-list' => '/news.html', 'article' => $seed['article'], 'product-list' => '/product.html',
        'product' => $seed['product'], 'case-list' => '/cases.html', 'page' => '/about/company.html', 'search' => '/search.php?keyword=qb', 'sitemap' => '/sitemap.xml',
        'plain-cards' => $seed['plain_cards'], 'component-cards' => $seed['component_cards'],
        'pinned-cards' => $seed['pinned_cards'], 'nested-cards' => $seed['nested_cards'],
        'product-list-spec' => '/product.html?spec_length=10~50&spec_material=ss304',
        'product-list-tag' => '/product.html?brand=' . $seed['brand'] . '&tag=' . $seed['tag'] . '&sort=newest',
        'product-list-spec-tag' => '/product.html?brand=' . $seed['brand'] . '&tag=' . $seed['tag'] . '&spec_material=ss304,steel&spec_sealed=1&spec_temp=0~&sort=newest',
    ];
    // 搜索每页条数不随栏目设置变，结果链接也不带别名，不参与「条目多了查询数不涨」的对比
    $listPages = ['news-list', 'product-list', 'case-list', 'product-list-spec', 'product-list-tag', 'product-list-spec-tag'];
    /** 请求一次（先热一次：首个请求会建缓存表等），返回这次请求的语句数 */
    $sqlLog = $site . '/storage/logs/query-sql.log';
    $measure = static function (string $path, string $keep) use ($port, $counts, $sqlLog, $site): array {
        http($port, $path);
        @unlink($counts);
        @unlink($sqlLog);
        $r = http($port, $path);
        if (is_file($sqlLog)) rename($sqlLog, $site . '/sql-' . $keep . '.log');
        $lines = file_exists($counts) ? file($counts, FILE_IGNORE_NEW_LINES) : [];
        $last = (string) end($lines);
        // 列表页实际列出了多少条造出来的条目（确认每页条数设置真的生效）
        $items = count(array_unique(preg_match_all('#href="[^"]*qb-(?:article|case|product)-\d+#', $r['body'], $m) ? $m[0] : []));
        return [$r['status'], (int) substr($last, (int) strrpos($last, "\t") + 1), $items, $r['body']];
    };
    /**
     * 2.3.0（路线图 CORE-05）：页面加载的本站样式表与脚本——字节数与文件数。和查询数一样是确定的，不受机器快慢影响，
     * 所以能拿来判失败；外部字体、CDN 不算（不在我们控制内，也随网络变）。同一文件只取一次。
     */
    $assetBytes = [];
    $assetWeight = static function (string $html) use ($port, &$assetBytes): array {
        $urls = [];
        if (preg_match_all('#<link\b[^>]*>#i', $html, $links)) {
            foreach ($links[0] as $tag) {
                if (preg_match('#\brel=["\']?stylesheet#i', $tag) && preg_match('#\bhref=["\']([^"\']+)#i', $tag, $h)) $urls[] = $h[1];
            }
        }
        if (preg_match_all('#<script\b[^>]*\bsrc=["\']([^"\']+)#i', $html, $scripts)) array_push($urls, ...$scripts[1]);
        $total = 0;
        $files = 0;
        foreach (array_unique($urls) as $url) {
            $url = html_entity_decode($url, ENT_QUOTES);
            $url = (string) preg_replace('#^https?://main\.test:\d+#', '', $url);
            if (!str_starts_with($url, '/') || str_starts_with($url, '//')) continue;   // 外部资源
            $path = (string) strtok($url, '?#');
            $assetBytes[$path] ??= strlen(http($port, $path)['body']);
            $total += $assetBytes[$path];
            $files++;
        }
        return [(int) round($total / 1024), $files];
    };

    $table = [];
    $listed = [];
    $weights = [];
    $cardLabels = [];
    foreach ([6, 24] as $size) {
        $check($drive('pagesize', (string) $size) === 'ok', "page size $size");
        foreach ($pages as $name => $path) {
            [$status, $n, $items, $body] = $measure($path, $name . '-' . $size);
            $check($status === 200, "$name ($path) is 200 at page size $size", (string) $status);
            $table[$name][$size] = $n;
            $listed[$name][$size] = $items;
            if ($size === 24 && $name !== 'sitemap') $weights[$name] = $assetWeight($body);
            if ($name === 'product-list' || $name === 'product-list-spec') $cardLabels[$name][$size] = substr_count($body, 'class="yk-spec-cards ');
        }
    }
    echo "\npage            q@6   q@24  budget  items@6  items@24   cssjsKB  files  kbBudget  filesBudget\n";
    foreach ($table as $name => $row) printf("%-14s %5d %6d %7d %8d %9d %9d %6d %9d %12d\n", $name, $row[6], $row[24], BUDGET[$name] ?? 0, $listed[$name][6], $listed[$name][24],
        $weights[$name][0] ?? 0, $weights[$name][1] ?? 0, ASSET_BUDGET[$name][0] ?? 0, ASSET_BUDGET[$name][1] ?? 0);
    echo "\n";
    foreach ($listPages as $name) {
        $check($listed[$name][24] > $listed[$name][6], "$name lists more entries at page size 24 ({$listed[$name][6]} → {$listed[$name][24]})");
        $check($table[$name][24] - $table[$name][6] <= N1_SLACK, "$name has no per-item queries (6 → 24 items: {$table[$name][6]} → {$table[$name][24]})");
    }
    // 2.3.4：卡片参数标签（material、length 勾了「卡片显示」）——每个列出的造数产品一组标签，整页只多一次查询（已含在上面的 N+1 检查里）
    foreach (array_keys($cardLabels) as $name) foreach ([6, 24] as $size) {
        $check($cardLabels[$name][$size] >= $listed[$name][$size] && $listed[$name][$size] > 0, "$name shows spec labels on every listed product at page size $size ({$cardLabels[$name][$size]} label lists, {$listed[$name][$size]} products)");
    }
    // 2.3.4：结构化参数筛选不超过不带筛选的产品列表 + 3（设计 §7.4）
    foreach ([6, 24] as $size) {
        // 同样的标签 + 品牌 + 排序，带与不带结构化参数筛选相比
        foreach (['product-list-spec' => 'product-list', 'product-list-spec-tag' => 'product-list-tag'] as $name => $base) {
            $check($table[$name][$size] <= $table[$base][$size] + 3,
                "$name costs at most 3 queries more than $base at page size $size ({$table[$base][$size]} → {$table[$name][$size]})");
        }
    }
    // 组件卡片页 vs 普通卡片页：同样 12 行循环，组件整页最多多一次查询（母版目录按请求只取一次）
    $componentRendered = substr_count(http($port, $seed['component_cards'])['body'], 'data-yk-component=');
    $check($componentRendered >= 12, "component loop renders one instance per row ($componentRendered)");
    $check($table['component-cards'][24] <= $table['plain-cards'][24] + 1,
        "component cards cost at most one extra query ({$table['plain-cards'][24]} → {$table['component-cards'][24]})");
    // 2.1.1：24 个固定在两个旧版本的实例——每个版本整页读一次快照；24 个外层实例套内层——目录仍只取一次
    $pinnedRendered = substr_count(http($port, $seed['pinned_cards'])['body'], 'data-yk-component=');
    $check($pinnedRendered >= 24, "pinned loop renders two pinned instances per row ($pinnedRendered)");
    $check($table['pinned-cards'][24] <= $table['component-cards'][24] + 3,
        "instances pinned to two old versions cost one snapshot read per version plus one table check ({$table['component-cards'][24]} → {$table['pinned-cards'][24]})");
    $nestedRendered = substr_count(http($port, $seed['nested_cards'])['body'], 'data-yk-component=');
    $check($nestedRendered >= 24, "nested loop renders outer and inner per row ($nestedRendered)");
    $check($table['nested-cards'][24] <= $table['component-cards'][24] + 1,
        "nested components cost no per-instance queries ({$table['component-cards'][24]} → {$table['nested-cards'][24]})");
    if (!$reportOnly) {
        foreach ($table as $name => $row) {
            $check($row[24] <= (BUDGET[$name] ?? 0), "$name stays within its budget ({$row[24]} ≤ " . (BUDGET[$name] ?? 0) . ')');
        }
        foreach ($weights as $name => [$kb, $files]) {
            [$kbBudget, $filesBudget] = ASSET_BUDGET[$name] ?? [0, 0];
            $check($kb <= $kbBudget && $files <= $filesBudget, "$name loads at most {$kbBudget} KB of own CSS/JS in {$filesBudget} files ({$kb} KB, {$files} files)");
        }
    }
} catch (RuntimeException) {
    // 已在 $check 里记过失败
} finally {
    $pid = (int) (proc_get_status($proc)['pid'] ?? 0);
    if (PHP_OS_FAMILY === 'Windows' && $pid > 0) exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
    else proc_terminate($proc);
    proc_close($proc);
}

echo "\n" . ($fail === 0 ? 'ALL PASS' : $fail . ' FAILED') . "\n";
if ($fail === 0 && !$sqlMode) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($site);
} else {
    echo "kept sandbox $site\n";
}
exit($fail === 0 ? 0 : 1);
