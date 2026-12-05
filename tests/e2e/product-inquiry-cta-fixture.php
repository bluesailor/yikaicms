<?php
/**
 * 产品卡片询价按钮与常驻询价条 e2e 夹具（product-inquiry-cta.spec.js）。只在一次性的本地 SQLite 站点上运行。
 *
 *   setup                关整页缓存与询盘邮件通知（不发任何邮件）；清空联系电话 / 邮箱（模拟没填可选联系方式的老站）；
 *                        删除两个开关的设置行（模拟升级上来、从没保存过产品设置的站）；给第一款日文产品写型号；
 *                        发布两个只作用于指定日文产品的 Blox 详情模板：一个带询价元素、一个不带
 *   contacts             填上联系电话与邮箱
 *   toggles <card> <bar> 设两个开关（0 / 1）
 *   form <0|1>           停用 / 启用 product-inquiry 表单模板
 *   catalog-cards        用 Blox 产品目录的三种卡片样式渲染第一款日文产品，返回 HTML
 *   state <marker>       按姓名找询盘：产品、页面语言
 *   restore              还原 setup 改过的设置、产品型号，删除测试模板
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
if (DB_DRIVER !== 'sqlite' || parse_url(SITE_URL, PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Local SQLite required');
}

$action = $argv[1] ?? '';
$statePath = ROOT_PATH . '/storage/e2e-product-inquiry-cta.json';
$p = DB_PREFIX;
$settingKeys = ['html_cache_enabled', 'mail_notify_form', 'product_card_inquiry', 'product_inquiry_bar',
    'contact_phone', 'contact_phone_ja', 'contact_email', 'contact_email_ja', 'product_layout'];
$rawSetting = static function (string $key) use ($p): ?string {
    $value = db()->fetchColumn('SELECT value FROM ' . $p . 'settings WHERE "key" = ?', [$key]);
    return $value === false || $value === null ? null : (string) $value;
};
$writeSetting = static function (string $key, ?string $value) use ($p): void {
    if ($value === null) {
        db()->execute('DELETE FROM ' . $p . 'settings WHERE "key" = ?', [$key]);
    } else {
        settingModel()->set($key, $value);
    }
};
$jaProducts = static function () use ($p): array {
    return db()->fetchAll('SELECT p.*, c.slug AS category_slug FROM ' . $p . 'products p LEFT JOIN ' . $p
        . "product_categories c ON c.id = p.category_id WHERE p.lang = 'ja' AND p.status = 1 ORDER BY p.id LIMIT 3");
};
$publish = static function (string $name, int $productId, bool $withInquiry): int {
    $document = BloxDocumentPipeline::decode(ProductTemplateDocument::seed('ja'));
    $document['settings']['product_template'] = ['mode' => 'selected', 'ids' => [$productId], 'lang' => 'ja'];
    if ($withInquiry) {
        $document['sections'][] = ['columns' => [['width' => 12, 'elements' => [['type' => 'product-inquiry', 'data' => []]]]]];
    }
    $json = BloxDocumentPipeline::process(json_encode($document, JSON_THROW_ON_ERROR), 'product-template')['json'];
    $id = (int) bloxTemplateModel()->createDraft('product-detail', $name, $json);
    bloxTemplateModel()->publishDraft($id);
    return $id;
};

if ($action === 'setup') {
    if (is_file($statePath)) throw new RuntimeException('Fixture already set up');
    $products = $jaProducts();
    while (count($products) < 3) {
        // 演示数据日文产品不足三款时补一款（同分类），测试结束随一次性站点删除
        $base = $products[0];
        productModel()->create(['title' => 'E2E 問い合わせ製品 ' . count($products), 'slug' => 'e2e-cta-' . count($products) . '-' . bin2hex(random_bytes(3)),
            'content' => '<p>e2e</p>', 'lang' => 'ja', 'category_id' => (int) $base['category_id'], 'cover' => (string) $base['cover'],
            'status' => 1, 'created_at' => time(), 'updated_at' => time()]);
        $products = $jaProducts();
    }
    $before = ['settings' => [], 'model' => ['id' => (int) $products[0]['id'], 'value' => (string) ($products[0]['model'] ?? '')]];
    foreach ($settingKeys as $key) $before['settings'][$key] = $rawSetting($key);
    file_put_contents($statePath, json_encode($before, JSON_THROW_ON_ERROR));

    settingModel()->saveBatch(['html_cache_enabled' => '0', 'mail_notify_form' => '0', 'product_layout' => 'top']);
    foreach (['product_card_inquiry', 'product_inquiry_bar', 'contact_phone', 'contact_phone_ja', 'contact_email', 'contact_email_ja'] as $key) {
        $writeSetting($key, null);
    }
    db()->update('products', ['model' => 'YKS-JA-500'], 'id = ?', [(int) $products[0]['id']]);
    $state = json_decode((string) file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR);
    $state['templates'] = [
        'with_inquiry' => $publish('E2E CTA with inquiry', (int) $products[1]['id'], true),
        'without_inquiry' => $publish('E2E CTA without inquiry', (int) $products[2]['id'], false),
    ];
    file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
    HtmlCache::invalidate();
    $products = $jaProducts();
    $zh = db()->fetchOne('SELECT p.*, c.slug AS category_slug FROM ' . $p . 'products p LEFT JOIN ' . $p
        . "product_categories c ON c.id = p.category_id WHERE p.lang = 'zh-CN' AND p.status = 1 ORDER BY p.id LIMIT 1");
    echo json_encode([
        'products' => array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'title' => (string) $row['title'],
            'model' => (string) $row['model'], 'url' => productUrl($row)], $products),
        'zh' => ['id' => (int) $zh['id'], 'title' => (string) $zh['title'], 'url' => productUrl($zh)],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (!is_file($statePath) && $action !== 'restore') throw new RuntimeException('Run setup first');

if ($action === 'contacts') {
    settingModel()->saveBatch(['contact_phone' => '+81 3-1234-5678', 'contact_email' => 'sales@example.invalid']);
} elseif ($action === 'toggles') {
    settingModel()->saveBatch(['product_card_inquiry' => ($argv[2] ?? '') === '0' ? '0' : '1', 'product_inquiry_bar' => ($argv[3] ?? '') === '0' ? '0' : '1']);
} elseif ($action === 'form') {
    db()->update('form_templates', ['status' => ($argv[2] ?? '') === '0' ? 0 : 1], 'slug = ?', ['product-inquiry']);
} elseif ($action === 'catalog-cards') {
    require_once ROOT_PATH . '/includes/builder/ProductCatalogLayout.php';
    $item = $jaProducts()[0];
    $out = [];
    // 与 views/list/product-catalog/render.php 准备的变量相同；目录自带的「按钮」文字（链接里的 span）也打开
    $pcImageRatio = ProductCatalogLayout::imageRatioClass('landscape');
    $pcImageFrame = ProductCatalogLayout::imageFrame([]);
    foreach (ProductCatalogLayout::CARDS as $card) {
        $catalog = ['card' => $card, 'align' => 'left', 'show_image' => true, 'show_title' => true, 'show_summary' => true,
            'show_button' => true, 'button_text' => '詳細を見る', 'image_frame' => $pcImageFrame];
        $context = ['isProductType' => true];
        $isProductType = true;
        ob_start();
        require ROOT_PATH . '/views/list/product-catalog/cards.php';
        $out[$card] = (string) ob_get_clean();
    }
    $isProductType = false;
    ob_start();
    require ROOT_PATH . '/themes/default/partials/product-card.php';
    $out['case-partial'] = (string) ob_get_clean();
    echo json_encode(['cards' => $out, 'url' => productUrl($item)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} elseif ($action === 'state') {
    $marker = (string) ($argv[2] ?? '');
    $row = db()->fetchOne('SELECT product_id, product_title, extra FROM ' . $p . 'forms WHERE name = ? ORDER BY id DESC LIMIT 1', [$marker]);
    $extra = is_array($row) ? json_decode((string) $row['extra'], true) : null;
    echo json_encode(['row' => $row ? ['product_id' => (int) $row['product_id'], 'product_title' => (string) $row['product_title'],
        'attribution' => $extra['_yk_inquiry'] ?? null] : null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} elseif ($action === 'restore') {
    if (is_file($statePath)) {
        $state = json_decode((string) file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR);
        foreach ($state['settings'] as $key => $value) $writeSetting($key, $value);
        db()->update('products', ['model' => $state['model']['value']], 'id = ?', [$state['model']['id']]);
        db()->update('form_templates', ['status' => 1], 'slug = ?', ['product-inquiry']);
        foreach ($state['templates'] ?? [] as $id) {
            db()->execute('DELETE FROM ' . $p . 'blox_templates WHERE id = ?', [(int) $id]);
        }
        unlink($statePath);
        HtmlCache::invalidate();
    }
} else {
    throw new RuntimeException('Unknown action');
}
