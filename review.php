<?php
/**
 * 产品详情模板的客户只读审阅页（2.4.x 执行单第 12 项）。
 *
 * 地址里的令牌对应一条审阅链接（TemplateReviewLinks）：固定的模板草稿快照 + 一个已上架的样品产品 + 样品的语言。
 * - 不需要也不产生后台会话；令牌无效、到期、已撤销，或样品已下架、样品的语言已停用，一律 404，不说明是哪一种；
 * - 用真实产品详情页（product.php）渲染那份快照：不发布、不加浏览量、不进整页缓存，询价表单只读；
 * - 只接受 GET / HEAD；页面不许被收录，也不把带令牌的地址放进 Referer。
 */
declare(strict_types=1);

define('ROOT_PATH', __DIR__);
require_once ROOT_PATH . '/includes/php_guard.php';
require_once ROOT_PATH . '/includes/BasePath.php';
BasePath::bootstrap();
if (!file_exists(ROOT_PATH . '/installed.lock')) {
    http_response_code(404);
    exit;
}
/** @psalm-suppress MissingFile Per-install config is intentionally absent in clean checkouts. */
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/includes/models/autoload.php';
require_once ROOT_PATH . '/includes/builder/BloxTemplateEditPolicy.php';
// 只定义构建器类；SITE_LANG 要等认出样品后再定，所以这里还不能载 init.php
require_once ROOT_PATH . '/includes/builder/bootstrap.php';

header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

// 审阅的是草稿：产品模板的编辑功能停用（或授权失效）后，旧链接也不再打开
$reviewEnabled = bloxPageEditorEnabled() && BloxTemplateEditPolicy::allows('product-detail', bloxAdvancedFeaturesEnabled());
$reviewToken = $_GET['t'] ?? '';
$reviewLink = $reviewEnabled && is_string($reviewToken) ? TemplateReviewLinks::resolve($reviewToken) : null;
$reviewProduct = $reviewLink === null ? null : productModel()->find($reviewLink['product_id']);
$reviewDocument = null;
if ($reviewLink !== null && $reviewProduct && TemplateReviewLinks::productViewable($reviewProduct)
    && (string) $reviewProduct['lang'] === $reviewLink['lang'] && isset(enabledLanguages()[$reviewLink['lang']])) {
    try {
        $reviewDocument = BloxDocumentPipeline::decode($reviewLink['draft']);
    } catch (Throwable) {
        $reviewDocument = null;
    }
}
if ($reviewLink === null || !$reviewProduct || $reviewDocument === null) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>404</title></head>'
        . '<body style="font-family:system-ui,sans-serif;padding:48px 24px;text-align:center;color:#475569" data-testid="template-review-invalid">'
        . e(__('blox_tpl_review_invalid')) . '</body></html>';
    exit;
}

define('SITE_LANG', (string) $reviewProduct['lang']);
define('YK_PRODUCT_TEMPLATE_REVIEW', [
    'review_id' => $reviewLink['id'],
    'template_id' => $reviewLink['template_id'],
    'draft' => $reviewLink['draft'],
    'expires_at' => $reviewLink['expires_at'],
]);
// 与后台草稿预览相同：product.php 只认地址里的 id。换成链接固定的样品编号——
// 令牌以外的任何查询参数都带不偏页面。
/** @var array<string,mixed> $reviewQuery */
$reviewQuery = ['id' => (int) $reviewProduct['id']];
$_GET = $reviewQuery;
$GLOBALS['_LANG_DATA'] = null;
require ROOT_PATH . '/product.php';
