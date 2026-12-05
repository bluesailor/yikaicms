<?php
/**
 * 起订量与价格区间随整站模板往返（2.4.0）：在一次性 SQLite 库上走 SiteTemplateData 的导出快照 → JSON → 清空 → 导入，
 * 核对 ProductOffer 的三个 meta 原样回来、没填的产品不多出行、下架产品不导出、价格列不变。ProductHighlightsTest 调用。
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('ROOT_PATH', dirname(__DIR__, 2));
define('DB_DRIVER', 'sqlite');
$databasePath = sys_get_temp_dir() . '/yk-offerprobe-' . bin2hex(random_bytes(6)) . '.sqlite';
define('DB_PATH', $databasePath);
define('DB_PREFIX', 'yikai_');
define('DB_CHARSET', 'utf8mb4');
define('DEBUG', true);
function config(string $key, mixed $default = ''): mixed { return settingModel()->get($key, $default); }
function configOverrides(): array { return []; }
function __(string $key, array $params = []): string { return $key; }
require ROOT_PATH . '/config/version.php';
require ROOT_PATH . '/config/database.php';
require ROOT_PATH . '/includes/models/autoload.php';
require ROOT_PATH . '/includes/SiteTemplateService.php';
require ROOT_PATH . '/includes/ProductOffer.php';
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
try {
    db()->getPdo()->exec((string) file_get_contents(ROOT_PATH . '/install/sql/sqlite.sql'));
    foreach (SiteTemplateData::TABLES as $table) db()->execute('DELETE FROM ' . DB_PREFIX . $table);
    db()->execute('DELETE FROM ' . DB_PREFIX . 'settings');
    settingModel()->clearCache();
    settingModel()->saveBatch(['site_lang' => 'zh-CN', 'enabled_languages' => '["zh-CN","ja"]', 'site_name' => 'Offer probe']);
    db()->insert('product_categories', ['id' => 5, 'name' => '回转支承', 'slug' => 'bearings', 'lang' => 'zh-CN', 'status' => 1]);
    db()->insert('products', ['id' => 11, 'category_id' => 5, 'title' => '单排球式回转支承', 'slug' => 'ring-11', 'lang' => 'zh-CN', 'status' => 1, 'price' => 880, 'market_price' => 0]);
    db()->insert('products', ['id' => 12, 'category_id' => 5, 'title' => '単列玉軸受', 'slug' => 'ring-12', 'lang' => 'ja', 'status' => 1, 'price' => 0, 'translation_group_id' => 11]);
    db()->insert('products', ['id' => 13, 'category_id' => 5, 'title' => '没填起订量', 'slug' => 'ring-13', 'lang' => 'zh-CN', 'status' => 1, 'price' => 0]);
    db()->insert('products', ['id' => 14, 'category_id' => 5, 'title' => '下架产品', 'slug' => 'ring-14', 'lang' => 'zh-CN', 'status' => 0, 'price' => 0]);
    $zh = ['moq' => '50', 'moq_unit' => '套', 'price_range' => 'USD 120–150 / 套（FOB 上海）'];
    $ja = ['moq' => '50', 'moq_unit' => 'セット', 'price_range' => ''];
    ProductOffer::save(11, $zh, ProductOffer::blank());
    ProductOffer::save(12, $ja, ProductOffer::blank());
    ProductOffer::save(14, ['moq' => '9', 'moq_unit' => '', 'price_range' => ''], ProductOffer::blank());
    metaModel()->set('product', 11, 'seo_title', 'SEO stays');
    check(ProductOffer::published(11) === $zh && ProductOffer::published(12) === array_replace($ja, ['price_range' => '']), 'values written');
    check(metaModel()->get('product', 12, ProductOffer::META_PRICE_RANGE) === null, 'an empty price range writes no row');

    $snapshot = json_decode(json_encode(SiteTemplateData::snapshot(true), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), true, 512, JSON_THROW_ON_ERROR);
    $offerRows = array_values(array_filter($snapshot['tables']['metas'], static fn (array $row): bool => str_starts_with((string) $row['meta_key'], '_yk_')));
    $keys = array_map(static fn (array $row): string => $row['owner_id'] . ':' . $row['meta_key'], $offerRows);
    sort($keys);
    // 已有行为（所有产品 meta 都这样，不是这一项引入的）：下架产品不导出，但它的 meta 行照样导出（14:_yk_moq），导入后成孤立行。
    // 这里把现状钉住，修不修另定（报告 §14 后续）。
    check($keys === ['11:_yk_moq', '11:_yk_moq_unit', '11:_yk_price_range', '12:_yk_moq', '12:_yk_moq_unit', '14:_yk_moq'],
        'export carries the offer metas: ' . implode(',', $keys));

    db()->beginTransaction();
    SiteTemplateData::replace($snapshot);
    db()->commit();
    settingModel()->clearCache();
    check(ProductOffer::published(11) === $zh, 'Chinese product offer round-trips');
    check(ProductOffer::published(12) === $ja, 'Japanese product offer round-trips (empty price range stays empty)');
    check(ProductOffer::published(13) === ProductOffer::blank(), 'a product without offer gets nothing');
    check((string) metaModel()->get('product', 11, 'seo_title') === 'SEO stays', 'other product metas unchanged');
    check((float) db()->fetchColumn('SELECT price FROM yikai_products WHERE id = 11') === 880.0, 'price column unchanged');
    check(db()->fetchOne('SELECT id FROM yikai_products WHERE id = 14') === null, 'unpublished product not exported');
    echo "Product offer template roundtrip passed\n";
} finally {
    if (is_file($databasePath)) {
        $instance = new ReflectionProperty(Database::class, 'instance');
        $instance->setValue(null, null);
        gc_collect_cycles();
        @unlink($databasePath);
    }
}
