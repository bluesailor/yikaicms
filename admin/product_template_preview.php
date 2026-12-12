<?php
/**
 * 产品详情模板草稿的登录态前台预览（2.4.0 执行单第 04 项）。
 *
 * 用真实产品详情页（product.php）渲染：选定样品 + 样品自身的语言 + 模板**已保存的草稿**。
 * - 权限：与编辑器打开产品模板相同（blox_global 等），再加读产品样品的 edit_product；
 * - 不改任何数据：不发布、不加浏览量、不进整页缓存（product.php 按 draftPreviewContext() 跳过）；
 * - 询价表单只读（ProductTemplateDocument::isPreview()），预览里提交不出真实询盘；
 * - 匿名访问正式地址仍是已发布模板：草稿只经这个入口、且只在有后台会话时生效。
 */
declare(strict_types=1);

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/admin/includes/auth.php';
checkLogin();
requireBloxTemplateTypePermission('product-detail');
if (!hasPermission('edit_product')) {
    // 样品是产品内容：没有产品编辑权限就看不到草稿预览（明确回 403，别让拒绝页被当成正常页面）
    http_response_code(403);
    permissionDenied();
}
require_once ROOT_PATH . '/includes/builder/BloxTemplateEditPolicy.php';
// 只定义构建器类（文档解码、条件判定）；SITE_LANG 要等选出样品后再定，所以这里还不能载 init.php
require_once ROOT_PATH . '/includes/builder/bootstrap.php';
if (!bloxPageEditorEnabled() || !BloxTemplateEditPolicy::allows('product-detail', bloxAdvancedFeaturesEnabled())) error(__('blox_feature_disabled'));

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$previewTemplate = bloxTemplateModel()->findForExport(getInt('template'));
if (!$previewTemplate || (string) ($previewTemplate['type'] ?? '') !== 'product-detail') {
    http_response_code(404);
    exit(e(__('blox_tpl_not_found')));
}
// 草稿为空（从未单独保存过草稿）时就是已发布内容本身
$previewDraft = trim((string) ($previewTemplate['draft_data'] ?? ''));
if ($previewDraft === '') $previewDraft = trim((string) ($previewTemplate['published_data'] ?? ''));
// 2.4.x 第 11 项：带 history=<发布记录编号> 时看的是那一次发布的内容（恢复之前先看一眼），同样只读、不进缓存
$previewHistoryId = getInt('history');
if ($previewHistoryId > 0) {
    $previewDraft = (string) DetailTemplateHistory::snapshot((int) $previewTemplate['id'], $previewHistoryId);
    if ($previewDraft === '') {
        http_response_code(404);
        exit(e(__('blox_tpl_history_missing')));
    }
}
try {
    $previewDocument = BloxDocumentPipeline::decode($previewDraft);
} catch (Throwable) {
    http_response_code(422);
    exit(e(__('blox_product_preview_empty')));
}

$previewProduct = productModel()->find(getInt('product'));
if (!$previewProduct || !isset(availableLanguages()[(string) $previewProduct['lang']])) {
    http_response_code(404);
    exit(e(__('error_product_not_found')));
}

define('SITE_LANG', (string) $previewProduct['lang']);
// 产品行走后台草稿预览的同一通道：控制器用这行（未上架的样品也能看），不加浏览量
define('YK_ADMIN_DRAFT_PREVIEW', ['table' => 'products', 'row' => $previewProduct]);
define('YK_PRODUCT_TEMPLATE_DRAFT_PREVIEW', [
    'template_id' => (int) $previewTemplate['id'],
    'name' => (string) ($previewTemplate['name'] ?? ''),
    'draft' => $previewDraft,
    'scope' => DetailTemplateProvider::scopeFromSettings('product', $previewDocument['settings']),
    'history' => $previewHistoryId,
]);
// 与 admin/draft_preview.php 相同：product.php 在控制器之前只认地址里的 id/slug。把查询参数换成已校验样品行的编号，
// 正文、预览上下文与横幅必然是同一个产品——不会因缺 id 而 404，也不会被另带的 id/slug 带到别的产品。
/** @var array<string,mixed> $previewQuery 只声明成普通查询数组：免得静态检查把 $_GET 当成只有 id 的固定结构，误报 init.php 里读别的参数 */
$previewQuery = ['id' => (int) $previewProduct['id']];
$_GET = $previewQuery;
$GLOBALS['_LANG_DATA'] = null;
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
require ROOT_PATH . '/product.php';
