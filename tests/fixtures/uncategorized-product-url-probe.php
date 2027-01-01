<?php
/**
 * 没有分类的产品的网址探针（独立进程、真实的 functions.php 与完整表结构）：由 UncategorizedProductUrlTest 断言。
 * 单测进程里 productUrl / productPrettyUrl 是桩，测不到真实函数之间的传参，所以另起进程。
 *
 * 用法：php uncategorized-product-url-probe.php <当前显示语言>
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('ROOT_PATH', dirname(__DIR__, 2));
define('DB_DRIVER', 'sqlite');
define('DB_PATH', ':memory:');
define('DB_PREFIX', 'yikai_');
define('DB_CHARSET', 'utf8mb4');
define('DEBUG', true);
define('SITE_LANG', $argv[1] ?? 'zh-CN');
define('SITE_URL', 'https://example.test');

require ROOT_PATH . '/config/database.php';
require ROOT_PATH . '/includes/models/autoload.php';
db()->getPdo()->exec((string) file_get_contents(ROOT_PATH . '/install/sql/sqlite.sql'));
foreach (['products', 'product_categories', 'product_routes'] as $table) db()->execute('DELETE FROM ' . DB_PREFIX . $table);
require ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/includes/Dispatcher.php';
settingModel()->saveBatch(['site_lang' => 'zh-CN', 'url_mode' => 'pretty', 'enabled_languages' => '["zh-CN","en"]']);

$category = (int) db()->insert('product_categories', ['name' => '泵', 'slug' => 'pumps', 'lang' => 'zh-CN', 'status' => 1]);
$add = static fn (string $lang, string $slug, int $group = 0, int $categoryId = 0): int => (int) db()->insert('products', [
    'category_id' => $categoryId, 'title' => $lang . ' ' . $slug, 'slug' => $slug, 'lang' => $lang,
    'translation_group_id' => $group, 'status' => 1, 'created_at' => 1800000000, 'updated_at' => 1800000000,
]);
$ids = ['zh_slug' => $add('zh-CN', 'loose-zh'), 'zh_plain' => $add('zh-CN', '')];
$ids['en_slug'] = $add('en', 'loose-en', $ids['zh_slug']);
$ids['en_plain'] = $add('en', '', $ids['zh_plain']);
$ids['missing_category'] = $add('zh-CN', 'orphan', 0, 99999);   // 分类已删除，和没有分类是同一回事
$ids['categorized'] = $add('zh-CN', 'p100', 0, $category);
$ids['registered'] = $add('zh-CN', 'custom');
$ids['registered_en'] = $add('en', 'custom-en', $ids['registered']);
db()->update('products', ['translation_group_id' => $ids['zh_slug']], 'id = ?', [$ids['zh_slug']]);
db()->update('products', ['translation_group_id' => $ids['zh_plain']], 'id = ?', [$ids['zh_plain']]);
db()->update('products', ['translation_group_id' => $ids['registered']], 'id = ?', [$ids['registered']]);
productRouteModel()->assign('product', $ids['registered'], '/brand/custom/', 'zh-CN');
productRouteModel()->assign('product', $ids['registered_en'], '/en/brand/custom/', 'en');

$out = [];
foreach ($ids as $name => $id) {
    $row = productModel()->getPublished($id);
    if ($row === null) throw new RuntimeException('Missing product ' . $name);
    $url = LocalizedUrl::urlFor('product', $row, (string) $row['lang']);
    LocalizedUrl::enter('product', $row, true);
    $out[$name] = [
        'id' => $id,
        'localized' => $url,
        'product_url' => productUrl($row),
        'alternates' => LocalizedUrl::alternates('product', $row),
        'switch_en' => LocalizedUrl::switchTarget('en'),
        'hreflang' => LocalizedUrl::hreflangTags(),
        'default' => function_exists('productDefaultPrettyUrl') ? productDefaultPrettyUrl($row) : null,
        'route' => Dispatcher::match($url),
    ];
}
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
