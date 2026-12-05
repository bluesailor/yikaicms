<?php
/**
 * 产品详情首屏要点 e2e 夹具（product-highlights.spec.js，2.4.0 路线图 4.5 第 6 项第二片）。只在一次性的本地 SQLite 站点上运行。
 *
 * 数据是虚构的回转支承（型号、尺寸、载荷都是编的）：
 *   P1 中、英、日三行同一翻译组，9 个参数定义里 8 个有值（「轴向游隙」= 0，「重量」没有值），「额定轴向静载荷」勾了卡片显示；
 *      起订量：中文 50 套 + 价格区间，英文 50 sets + 价格区间（价格为 0），日文 50 セット、没有价格区间。
 *      中文、英文走原生详情页；日文用 Blox 模板 A（新元素「关键参数与起订量」+ 产品参数 + 询价）。
 *   P2 只有中文、只有旧的文字规格、没有起订量：模拟升级上来的老产品，首屏不应多出任何东西。
 *   P3 只有中文、有参数与起订量，但用的是已发布的老式 Blox 模板 B（没有新元素）：输出不应变化。
 *
 *   setup                 建数据（重复调用返回同一份）；关整页缓存与询盘邮件；打开价格显示；删掉 product_key_specs 设置行
 *   set <key> <value>     改一个设置（value 为 - 时删除设置行）
 *   offer <id>            已发布的起订量三项
 *   history <id>          这个产品的编辑历史（id、摘要）
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
define('ROOT_PATH', dirname(__DIR__, 2));
if (!str_starts_with(basename(ROOT_PATH), 'yikai-e2e-')
    || !is_file(ROOT_PATH . '/storage/.smoke-state-backup/manifest.json')) {
    throw new RuntimeException('Disposable site required');
}
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/models/autoload.php';
require ROOT_PATH . '/includes/builder/bootstrap.php';
require ROOT_PATH . '/includes/HtmlCache.php';
require_once ROOT_PATH . '/includes/ProductSpecs.php';
require_once ROOT_PATH . '/includes/ProductOffer.php';
if (DB_DRIVER !== 'sqlite' || parse_url(SITE_URL, PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Local SQLite required');
}

const HL_LANGS = ['zh-CN', 'en', 'ja'];
$action = $argv[1] ?? '';
$statePath = ROOT_PATH . '/storage/e2e-product-highlights.json';
$now = time();
$json = static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$p = DB_PREFIX;

$publish = static function (string $name, int $productId, string $lang, array $extraElements) use ($json): int {
    $document = BloxDocumentPipeline::decode(ProductTemplateDocument::seed($lang));
    $document['settings']['product_template'] = ['mode' => 'selected', 'ids' => [$productId], 'lang' => $lang];
    foreach ($extraElements as $type) {
        $document['sections'][] = ['columns' => [['width' => 12, 'elements' => [['type' => $type, 'data' => []]]]]];
    }
    $processed = BloxDocumentPipeline::process($json($document), 'product-template')['json'];
    $id = (int) bloxTemplateModel()->createDraft('product-detail', $name, $processed);
    bloxTemplateModel()->publishDraft($id);
    return $id;
};

$urls = static function (array $ids): array {
    $out = [];
    foreach ($ids as $key => $id) {
        $row = db()->fetchOne('SELECT p.*, c.slug AS category_slug FROM ' . DB_PREFIX . 'products p LEFT JOIN ' . DB_PREFIX
            . 'product_categories c ON c.id = p.category_id WHERE p.id = ?', [$id]);
        $out[$key] = ['id' => (int) $id, 'url' => productUrl($row), 'title' => (string) $row['title']];
    }
    return $out;
};

if ($action === 'setup') {
    if (is_file($statePath)) {
        echo file_get_contents($statePath);
        exit;
    }
    settingModel()->saveBatch(['html_cache_enabled' => '0', 'mail_notify_form' => '0', 'show_price' => '1', 'product_layout' => 'top']);
    db()->execute('DELETE FROM ' . $p . 'settings WHERE "key" = ?', ['product_key_specs']);
    settingModel()->clearCache();

    // 分类与产品（三种语言同一翻译组）
    $category = [];
    $group = 0;
    foreach (HL_LANGS as $lang) {
        $id = (int) productCategoryModel()->create(['name' => ['zh-CN' => 'E2E 回转支承', 'en' => 'E2E Slewing Rings', 'ja' => 'E2E 旋回輪'][$lang],
            'slug' => 'e2e-hl-rings' . ($lang === 'zh-CN' ? '' : '-' . strtolower($lang)), 'lang' => $lang, 'translation_group_id' => $group,
            'status' => 1, 'sort_order' => 90, 'created_at' => $now]);
        if ($group === 0) {
            $group = $id;
            db()->execute('UPDATE ' . $p . 'product_categories SET translation_group_id = id WHERE id = ?', [$id]);
        }
        $category[$lang] = $id;
    }
    $p1 = [];
    $group = 0;
    $titles = ['zh-CN' => '单排四点接触球式回转支承 HL-1250', 'en' => 'Four-Point Contact Slewing Ring HL-1250', 'ja' => '4点接触旋回輪 HL-1250'];
    $prices = ['zh-CN' => 880, 'en' => 0, 'ja' => 0];
    foreach (HL_LANGS as $lang) {
        $id = (int) productModel()->create(['lang' => $lang, 'translation_group_id' => $group, 'category_id' => $category[$lang],
            'title' => $titles[$lang], 'model' => 'HL-1250', 'slug' => 'e2e-hl-1250' . ($lang === 'zh-CN' ? '' : '-' . strtolower($lang)),
            'summary' => ['zh-CN' => '摘要：外齿型。', 'en' => 'Summary: external gear.', 'ja' => '概要：外歯タイプ。'][$lang],
            'specs' => $json([['name' => ['zh-CN' => '包装', 'en' => 'Packing', 'ja' => '梱包'][$lang], 'value' => ['zh-CN' => '木箱', 'en' => 'Wooden case', 'ja' => '木箱'][$lang]]]),
            'cover' => '/assets/images/demo/product-101-v2.webp', 'price' => $prices[$lang], 'market_price' => 0,
            'status' => 1, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        if ($group === 0) {
            $group = $id;
            db()->execute('UPDATE ' . $p . 'products SET translation_group_id = id WHERE id = ?', [$id]);
        }
        $p1[$lang] = $id;
    }
    $p2 = (int) productModel()->create(['lang' => 'zh-CN', 'category_id' => $category['zh-CN'], 'title' => '升级前的老产品 HL-OLD', 'model' => 'HL-OLD-9',
        'slug' => 'e2e-hl-old', 'specs' => "外径: 600 mm\n材质: 42CrMo", 'price' => 199, 'market_price' => 0, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
    db()->execute('UPDATE ' . $p . 'products SET translation_group_id = id WHERE id = ?', [$p2]);
    $p3 = (int) productModel()->create(['lang' => 'zh-CN', 'category_id' => $category['zh-CN'], 'title' => '老式 Blox 模板产品 HL-B', 'model' => 'HL-B-1',
        'slug' => 'e2e-hl-blox-old', 'price' => 0, 'market_price' => 0, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
    db()->execute('UPDATE ' . $p . 'products SET translation_group_id = id WHERE id = ?', [$p3]);

    // 参数定义：sort_order 决定顺序；只有轴向载荷勾了卡片显示（应排第一）；重量没有值（不出）
    $defs = [
        ['code' => 'e2e_outer', 'value_type' => 'number', 'unit' => 'mm', 'labels' => ['zh-CN' => '外径', 'en' => 'Outer diameter', 'ja' => '外径']],
        ['code' => 'e2e_clearance', 'value_type' => 'number', 'unit' => 'mm', 'labels' => ['zh-CN' => '轴向游隙', 'en' => 'Axial clearance', 'ja' => 'アキシアルすきま']],
        ['code' => 'e2e_gear', 'value_type' => 'option', 'labels' => ['zh-CN' => '齿型', 'en' => 'Gear type', 'ja' => '歯車形式'],
            'options' => [['code' => 'external', 'labels' => ['zh-CN' => '外齿', 'en' => 'External gear', 'ja' => '外歯']],
                ['code' => 'internal', 'labels' => ['zh-CN' => '内齿', 'en' => 'Internal gear', 'ja' => '内歯']]]],
        ['code' => 'e2e_tolerance', 'value_type' => 'text', 'labels' => ['zh-CN' => '安装孔公差', 'en' => 'Mounting hole tolerance', 'ja' => '取付穴公差']],
        ['code' => 'e2e_torque', 'value_type' => 'number', 'unit' => 'kN·m', 'labels' => ['zh-CN' => '额定倾覆力矩', 'en' => 'Tilting moment rating', 'ja' => '定格転倒モーメント']],
        ['code' => 'e2e_weight', 'value_type' => 'number', 'unit' => 'kg', 'labels' => ['zh-CN' => '重量', 'en' => 'Weight', 'ja' => '質量']],
        ['code' => 'e2e_temp', 'value_type' => 'range', 'unit' => '°C', 'labels' => ['zh-CN' => '工作温度', 'en' => 'Operating temperature', 'ja' => '使用温度範囲']],
        ['code' => 'e2e_sealed', 'value_type' => 'bool', 'labels' => ['zh-CN' => '双面密封', 'en' => 'Sealed on both sides', 'ja' => '両側シール']],
        ['code' => 'e2e_load', 'value_type' => 'number', 'unit' => 'kN', 'card' => 1, 'labels' => ['zh-CN' => '额定轴向静载荷', 'en' => 'Static axial load rating', 'ja' => '基本静アキシアル定格荷重']],
    ];
    foreach ($defs as $index => $def) ProductSpecDefs::create($def + ['sort_order' => 900 + $index * 10, 'status' => 1]);
    ProductSpecDefs::forget();
    $byCode = ProductSpecDefs::byCode();
    $shared = ['e2e_outer' => '1250', 'e2e_clearance' => '0', 'e2e_gear' => 'external', 'e2e_torque' => '185', 'e2e_temp' => ['min' => '-20', 'max' => '70'],
        'e2e_sealed' => '1', 'e2e_load' => '1960'];
    $tolerance = ['zh-CN' => 'H8（±0.05 mm）', 'en' => 'H8 (±0.05 mm)', 'ja' => 'H8（±0.05 mm）'];
    $write = static function (int $key, array $shared, array $textByLang) use ($byCode): void {
        foreach (HL_LANGS as $lang) {
            $entries = [];
            foreach ($shared as $code => $raw) array_push($entries, ...ProductSpecValues::parse($byCode[$code], $raw, $lang));
            if (isset($textByLang[$lang])) array_push($entries, ...ProductSpecValues::parse($byCode['e2e_tolerance'], $textByLang[$lang], $lang));
            ProductSpecValues::replace($key, $lang, ProductSpecValues::sort($entries));
        }
    };
    $write($p1['zh-CN'], $shared, $tolerance);
    $write($p3, ['e2e_outer' => '800', 'e2e_load' => '900'], []);

    ProductOffer::save($p1['zh-CN'], ['moq' => '50', 'moq_unit' => '套', 'price_range' => 'USD 120–150 / 套（FOB 上海）'], ProductOffer::blank());
    ProductOffer::save($p1['en'], ['moq' => '50', 'moq_unit' => 'sets', 'price_range' => 'USD 120–150 per set (FOB Shanghai)'], ProductOffer::blank());
    ProductOffer::save($p1['ja'], ['moq' => '50', 'moq_unit' => 'セット', 'price_range' => ''], ProductOffer::blank());
    ProductOffer::save($p3, ['moq' => '10', 'moq_unit' => '台', 'price_range' => ''], ProductOffer::blank());

    $templates = [
        'with_highlights' => $publish('E2E 首屏要点（日文）', $p1['ja'], 'ja', ['product-highlights', 'product-specs', 'product-inquiry']),
        'old_layout' => $publish('E2E 已发布老模板', $p3, 'zh-CN', ['product-specs']),
    ];
    HtmlCache::invalidate();
    $state = ['products' => $urls(['zh' => $p1['zh-CN'], 'en' => $p1['en'], 'ja' => $p1['ja'], 'legacy' => $p2, 'old_blox' => $p3]), 'templates' => $templates];
    file_put_contents($statePath, $json($state));
    echo $json($state);
} elseif ($action === 'set') {
    $key = (string) ($argv[2] ?? '');
    if (!in_array($key, ['show_price', 'product_key_specs'], true)) throw new RuntimeException('Unknown setting');
    if (($argv[3] ?? '') === '-') db()->execute('DELETE FROM ' . $p . 'settings WHERE "key" = ?', [$key]);
    else settingModel()->set($key, (string) $argv[3]);
    settingModel()->clearCache();
    HtmlCache::invalidate();
} elseif ($action === 'offer') {
    echo $json(ProductOffer::published((int) ($argv[2] ?? 0)));
} elseif ($action === 'history') {
    echo $json(array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'summary' => (string) ($row['summary'] ?? '')],
        contentRevisionModel()->listFor('product_edit', (int) ($argv[2] ?? 0))));
} else {
    throw new RuntimeException('Unknown action');
}
