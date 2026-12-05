<?php
/**
 * 起订量与价格区间随整站模板往返（2.4.0）：在一次性 SQLite 库上走 SiteTemplateData 的导出快照 → JSON → 清空 → 导入，
 * 核对 ProductOffer 的三个 meta 原样回来、没填的产品不多出行、价格列不变；
 * 2.4.0 起产品 meta 只跟着导出的产品走（下架、回收站、未发布译文的 meta 不进包），旧包仍可导入。ProductHighlightsTest 调用。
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
    $now = time();
    db()->insert('products', ['id' => 11, 'category_id' => 5, 'title' => '单排球式回转支承', 'slug' => 'ring-11', 'lang' => 'zh-CN', 'status' => 1, 'price' => 880, 'market_price' => 0, 'translation_group_id' => 11]);
    db()->insert('products', ['id' => 12, 'category_id' => 5, 'title' => '単列玉軸受', 'slug' => 'ring-12', 'lang' => 'ja', 'status' => 1, 'price' => 0, 'translation_group_id' => 11]);
    db()->insert('products', ['id' => 13, 'category_id' => 5, 'title' => '没填起订量', 'slug' => 'ring-13', 'lang' => 'zh-CN', 'status' => 1, 'price' => 0]);
    db()->insert('products', ['id' => 14, 'category_id' => 5, 'title' => '下架产品', 'slug' => 'ring-14', 'lang' => 'zh-CN', 'status' => 0, 'price' => 0]);
    db()->insert('products', ['id' => 15, 'category_id' => 5, 'title' => '回收站产品', 'slug' => 'ring-15', 'lang' => 'zh-CN', 'status' => 1, 'price' => 0, 'deleted_at' => $now]);
    db()->insert('products', ['id' => 16, 'category_id' => 5, 'title' => 'Ball slewing ring (draft)', 'slug' => 'ring-16', 'lang' => 'en', 'status' => 0, 'price' => 0, 'translation_group_id' => 11]);
    $zh = ['moq' => '50', 'moq_unit' => '套', 'price_range' => 'USD 120–150 / 套（FOB 上海）'];
    $ja = ['moq' => '50', 'moq_unit' => 'セット', 'price_range' => ''];
    ProductOffer::save(11, $zh, ProductOffer::blank());
    ProductOffer::save(12, $ja, ProductOffer::blank());
    foreach ([14, 15, 16] as $omitted) {
        ProductOffer::save($omitted, ['moq' => '9', 'moq_unit' => 'pcs', 'price_range' => 'hidden'], ProductOffer::blank());
        metaModel()->set('product', $omitted, 'seo_title', 'omitted ' . $omitted);
    }
    metaModel()->set('product', 11, 'seo_title', 'SEO stays');
    metaModel()->set('product', 12, 'seo_title', 'SEO ja');
    metaModel()->set('product_category', 5, 'banner_title', 'Category meta stays');
    check(ProductOffer::published(11) === $zh && ProductOffer::published(12) === array_replace($ja, ['price_range' => '']), 'values written');
    check(metaModel()->get('product', 12, ProductOffer::META_PRICE_RANGE) === null, 'an empty price range writes no row');

    // 完整快照（导入前备份、撤销、数据指纹用的那份）不受导出筛选影响：没发布的产品与它们的 meta 一行不少
    $metaRows = static fn (): int => (int) db()->fetchColumn('SELECT COUNT(*) FROM yikai_metas');
    $liveMetas = $metaRows();
    $fingerprint = SiteTemplateData::fingerprint();
    $full = SiteTemplateData::snapshot();
    check(count($full['tables']['metas']) === $liveMetas && count($full['tables']['products']) === 6, 'complete snapshot keeps every product and meta');

    $snapshot = json_decode(json_encode(SiteTemplateData::snapshot(true), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), true, 512, JSON_THROW_ON_ERROR);
    check($metaRows() === $liveMetas && SiteTemplateData::fingerprint() === $fingerprint, 'export leaves live data untouched');
    $exportedProducts = array_map(static fn (array $row): int => (int) $row['id'], $snapshot['tables']['products']);
    check($exportedProducts === [11, 12, 13], 'only published, undeleted products are exported: ' . implode(',', $exportedProducts));
    $productMetaKeys = [];
    foreach ($snapshot['tables']['metas'] as $row) {
        if ($row['owner_type'] === 'product') $productMetaKeys[] = $row['owner_id'] . ':' . $row['meta_key'];
    }
    sort($productMetaKeys);
    // 发布的产品与已发布的译文带着各自的 meta；下架（14）、回收站（15）、未发布的译文（16）的 meta 都不再随包走
    check($productMetaKeys === ['11:_yk_moq', '11:_yk_moq_unit', '11:_yk_price_range', '11:seo_title', '12:_yk_moq', '12:_yk_moq_unit', '12:seo_title'],
        'export carries only the exported products\' metas: ' . implode(',', $productMetaKeys));
    $categoryMetas = array_filter($snapshot['tables']['metas'], static fn (array $row): bool => $row['owner_type'] === 'product_category');
    check(count($categoryMetas) === 1, 'metas of other owner types are unchanged');
    SiteTemplateData::validate($snapshot);

    db()->beginTransaction();
    SiteTemplateData::replace($snapshot);
    db()->commit();
    settingModel()->clearCache();
    check(ProductOffer::published(11) === $zh, 'Chinese product offer round-trips');
    check(ProductOffer::published(12) === $ja, 'Japanese translation offer round-trips (empty price range stays empty)');
    check((string) metaModel()->get('product', 12, 'seo_title') === 'SEO ja', 'translation keeps its other metas');
    check(ProductOffer::published(13) === ProductOffer::blank(), 'a product without offer gets nothing');
    check((string) metaModel()->get('product', 11, 'seo_title') === 'SEO stays', 'other product metas unchanged');
    check((string) metaModel()->get('product_category', 5, 'banner_title') === 'Category meta stays', 'category meta round-trips');
    check((float) db()->fetchColumn('SELECT price FROM yikai_products WHERE id = 11') === 880.0, 'price column unchanged');
    check((int) db()->fetchColumn("SELECT COUNT(*) FROM yikai_metas WHERE owner_type = 'product' AND owner_id NOT IN (SELECT id FROM yikai_products)") === 0,
        'import leaves no orphan product metas');

    // 旧包（本次修正之前导出的）仍可导入：带着下架产品 14 的孤立 meta，照旧通过校验、原样写入（导入侧不筛，见报告 §15）
    $legacy = $snapshot;
    $legacy['tables']['metas'][] = ['id' => 9001, 'owner_type' => 'product', 'owner_id' => 14, 'meta_key' => ProductOffer::META_MOQ,
        'meta_value' => '9', 'created_at' => $now, 'updated_at' => $now];
    SiteTemplateData::validate($legacy);
    db()->execute("DELETE FROM sqlite_sequence WHERE name = 'yikai_products'");   // 新装站点：产品编号从包里的最大值往后排
    db()->beginTransaction();
    SiteTemplateData::replace($legacy);
    db()->commit();
    check(ProductOffer::published(11) === $zh && ProductOffer::published(12) === $ja, 'legacy package imports the published offers');
    check(metaModel()->get('product', 14, ProductOffer::META_MOQ) === '9', 'legacy orphan row is written unchanged');
    // 已知风险（现状钉住）：之后新建的产品拿到编号 14，就「继承」了旧包里的孤立起订量
    $newId = (int) db()->insert('products', ['category_id' => 5, 'title' => '导入后新建', 'slug' => 'ring-new', 'lang' => 'zh-CN', 'status' => 1, 'price' => 0]);
    check($newId === 14 && ProductOffer::published($newId)['moq'] === '9', 'a product created after a legacy import reuses the orphan id ' . $newId);
    echo "Product offer template roundtrip passed\n";
} finally {
    if (is_file($databasePath)) {
        $instance = new ReflectionProperty(Database::class, 'instance');
        $instance->setValue(null, null);
        gc_collect_cycles();
        @unlink($databasePath);
    }
}
