<?php
/**
 * Yikai CMS - 产品详情页
 *
 * PHP 8.0+
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

$isNativeProductPreview = defined('YK_PRODUCT_NATIVE_PREVIEW') && YK_PRODUCT_NATIVE_PREVIEW === true;
// 2.4.0 第 04 项：登录态前台草稿预览（admin/product_template_preview.php）。与主题默认预览一样：
// 不进整页缓存、不跳登记网址、不加浏览量、询价只读；只是正文换成选定模板的草稿。
$productTemplateDraftPreview = ProductTemplateDocument::draftPreviewContext();
// 2.4.x 第 12 项：客户只读审阅（review.php 核对过令牌）。同样不进缓存、不跳转、不加浏览量、询价只读，
// 正文是审阅链接固定的那份模板草稿；访客没有后台会话。
$productTemplateReview = ProductTemplateDocument::reviewContext();
$isAdminProductPreview = $isNativeProductPreview || $productTemplateDraftPreview !== null || $productTemplateReview !== null;
if (!$isAdminProductPreview) HtmlCache::start(600);

$productId = getInt('id');
$slug = trim((string) get('slug', ''));

// slug → id（lang-aware：URL 用源 slug 也能跳到当前语言行），与 detail.php 同款解析
if ($productId <= 0 && $slug !== '') {
    $row = productModel()->findBySlugLang($slug);
    if ($row) {
        $productId = (int) $row['id'];
    }
}

if ($productId <= 0) {
    header('HTTP/1.1 404 Not Found');
    render404(__('error_product_not_found'));
}

// 数据装配交给 ProductDetailController：产品载入、浏览量自增、分类/相关/上下篇、
// 图片组与规格解析。与 detail.php / article.php 同款、逻辑由 ProductDetailControllerTest 守护。
if (!$isAdminProductPreview) redirectToRegisteredUrl('product', $productId);   // 旧地址 301 到登记网址
require_once __DIR__ . '/controllers/detail/ProductDetailController.php';
require_once __DIR__ . '/includes/InquiryAttribution.php';
require_once __DIR__ . '/includes/product_inquiry_cta.php';
require_once __DIR__ . '/includes/product_highlights.php';
$_vars = (new ProductDetailController())->prepare($productId, !$isAdminProductPreview);
if ($_vars === null) {
    header('HTTP/1.1 404 Not Found');
    render404(__('error_product_not_found'));
}
// 详情模板上下文需要控制器的派生数据（相册 / 参数 / 上下篇 / 相关），
// 产品行本身没有这些；extract 后 $_vars 会销毁，故先留一份。
$productTemplateVars = $_vars;
// 记下本页条目（hreflang / 语言切换）；请求的语言没有这个产品的译文时 302 到它自己的语言版本
LocalizedUrl::enter('product', $_vars['product'], $isAdminProductPreview || isset($_GET['preview']));
extract($_vars, EXTR_OVERWRITE);
unset($_vars);

$productImageUrls = [];
foreach ($productImages as $image) {
    if (is_string($image) && $image !== '') {
        $productImageUrls[] = $image;
    }
}
$productImages = $productImageUrls;
$productImageSizes = '(min-width: 1024px) 50vw, 100vw';
$productImageVariants = array_map(
    static function (string $image) use ($productImageSizes): array {
        $main = responsiveImageData($image, 'medium');
        $main['sizes'] = $productImageSizes;

        return [
            'main' => $main,
        ];
    },
    array_values($productImages)
);

// 页面信息
// 产品表没有 SEO 列：自定义 SEO 标题 / 描述 / 关键词存在 metas（WordPress 导入的 Yoast 设置也写在这里）
$productSeoId = (int) $product['id'];
$pageTitle = trim((string) getMeta('product', $productSeoId, 'seo_title', '')) ?: $product['title'];
$pageKeywords = trim((string) getMeta('product', $productSeoId, 'seo_keywords', '')) ?: ($product['tags'] ?: configJsonLang('site_keywords'));
$pageDescription = trim((string) getMeta('product', $productSeoId, 'seo_description', '')) ?: ($product['summary'] ?: cutStr(strip_tags((string) $product['content']), 150));

// 获取导航
$navChannels = getNavChannels();

// 获取产品中心栏目（lang-aware）
$productChannel = getChannelBySlug('product', true);

// 当前菜单高亮
$currentSlug = 'product';
$GLOBALS['currentProductCategoryId'] = (int) ($product['category_id'] ?? 0);   // 栏目导航元素：详情页高亮所属产品分类
NavCurrent::markDetail();   // 详情页：所属栏目在导航里标为所在区域（aria-current="true"），不冒充栏目页

// SEO: OpenGraph & JSON-LD
$ogType = 'product';
$siteUrl = siteBaseUrl();
$canonicalUrl = LocalizedUrl::canonical('product', $product, productPrettyUrl($product));   // 动态网址模式下用动态地址
if (!empty($product['cover'])) {
    $ogImage = $product['cover'];
}
// 前台就地编辑：管理浮条「编辑此页」指向产品编辑器
if (!empty($_SESSION['admin_id']) && !empty($product['id'])) {
    $GLOBALS['ik_edit_url'] = '/admin/product_edit.php?id=' . (int) $product['id'];
}
$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'Product',
    'name' => $product['title'],
    'description' => $pageDescription,
    'url' => $canonicalUrl,
    // Google 商品富结果的常用字段：sku 用站内唯一 id；品牌无独立维护项，取站点名
    'sku' => 'p-' . (int) $product['id'],
    'brand' => ['@type' => 'Brand', 'name' => configRawLang('site_name', 'Yikai CMS')],
];
if (!empty($product['cover'])) {
    $jsonLd['image'] = $siteUrl . $product['cover'];
}
if (!empty($product['price']) && $product['price'] > 0) {
    $jsonLd['offers'] = [
        '@type' => 'Offer',
        'url' => $canonicalUrl,
        'price' => $product['price'],
        'priceCurrency' => 'CNY',
        'availability' => 'https://schema.org/InStock',
    ];
}

// Native detail markup and its scripts remain an indivisible fallback.
$productTemplateHtml = match (true) {
    $isNativeProductPreview => '',
    $productTemplateDraftPreview !== null => ProductTemplateDocument::renderDraftPreview($productTemplateVars, $productTemplateDraftPreview),
    $productTemplateReview !== null => ProductTemplateDocument::renderDraftPreview($productTemplateVars, $productTemplateReview),
    default => ProductTemplateDocument::renderPublished($productTemplateVars),
};
unset($productTemplateVars);
// Collect template assets before the theme emits its head.
require_once theme_path('layouts/header.php');
if ($isNativeProductPreview) {
    echo '<div role="status" class="border-b bg-gray-50 px-4 py-3 text-sm text-gray-700" data-testid="product-native-preview">'
        . e(__('blox_product_native_preview_status')) . '</div>';
}
if ($productTemplateReview !== null) {
    // 审阅横幅：告诉客户这是待审的设计、到什么时候为止能看、询价表单不能提交；不带后台信息
    echo '<div role="status" class="border-b border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900" data-testid="product-template-review"'
        . ' data-review-id="' . $productTemplateReview['review_id'] . '" data-lang="' . e(siteLang()) . '" data-product-id="' . (int) $product['id'] . '">'
        . '<strong>' . e(__('blox_tpl_review_banner_title')) . '</strong> '
        . e(__('blox_tpl_review_banner_note', ['date' => date('Y-m-d H:i', $productTemplateReview['expires_at'])]))
        . '</div>';
}
if ($productTemplateDraftPreview !== null) {
    // 草稿预览横幅：说明这是哪份模板的未发布草稿、询价只读，以及按草稿条件发布后这条产品会怎样
    $draftVerdict = ProductTemplateDocument::draftPreviewVerdict($product, $productTemplateDraftPreview);
    $draftVerdictText = match ($draftVerdict['verdict']) {
        'won' => __('blox_tpl_draft_verdict_won'),
        'native' => __('blox_tpl_draft_verdict_native'),
        'lost' => __('blox_tpl_draft_verdict_lost', ['id' => (string) $draftVerdict['decided_template_id']]),
        'conflicted' => __('blox_tpl_draft_verdict_conflicted'),
        default => __('blox_tpl_draft_verdict_not_used'),
    };
    echo '<div role="status" class="border-b border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-testid="product-template-draft-preview"'
        . ' data-template-id="' . (int) $productTemplateDraftPreview['template_id'] . '" data-verdict="' . e($draftVerdict['verdict']) . '"'
        . ' data-lang="' . e(siteLang()) . '" data-product-id="' . (int) $product['id'] . '"'
        . ' data-history="' . $productTemplateDraftPreview['history'] . '">'
        . '<strong>' . e(__($productTemplateDraftPreview['history'] > 0 ? 'blox_tpl_history_preview_title' : 'blox_tpl_draft_title', ['name' => $productTemplateDraftPreview['name']])) . '</strong> '
        . e(__($productTemplateDraftPreview['history'] > 0 ? 'blox_tpl_history_preview_private' : 'blox_tpl_draft_private'))
        . ' <span data-testid="product-template-draft-verdict">' . e($draftVerdictText) . '</span>'
        . (trim($productTemplateHtml) === '' ? ' <span data-testid="product-template-draft-empty">' . e(__('blox_tpl_draft_empty')) . '</span>' : '')
        . '</div>';
}
if (trim($productTemplateHtml) !== '') {
    echo $productTemplateHtml;
} else {
?>

<?php /* 面包屑 */ ?>
<div class="bg-gray-100 py-4">
    <div class="container mx-auto px-4">
        <nav aria-label="<?php echo e(__('breadcrumb_nav')); ?>" class="flex flex-wrap items-center gap-2 text-sm text-gray-600">
            <a href="<?php echo e(langUrl('/')); ?>" class="shrink-0 hover:text-primary"><?php echo __('breadcrumb_home'); ?></a>
            <span aria-hidden="true" class="shrink-0">/</span>
            <?php if ($productChannel): ?>
            <a href="<?php echo e(contentListUrl($productChannel)); ?>" class="shrink-0 hover:text-primary">
                <?php echo e($productChannel['name']); ?>
            </a>
            <span aria-hidden="true" class="shrink-0">/</span>
            <?php endif; ?>
            <?php if ($productCategory): ?>
            <a href="<?php echo e(draftPreviewEntityUrl('product_categories', $productCategory, productCategoryUrl($productCategory))); ?>" class="shrink-0 hover:text-primary">
                <?php echo e($productCategory['name']); ?>
            </a>
            <span aria-hidden="true" class="shrink-0">/</span>
            <?php endif; ?>
            <span aria-current="page" class="min-w-0 max-w-full text-primary [overflow-wrap:anywhere]"><?php echo e($product['title']); ?></span>
        </nav>
    </div>
</div>

<?php /* 产品详情 */ ?>
<section class="py-12">
    <div class="container mx-auto px-4">
        <div class="bg-white rounded-lg shadow overflow-hidden">
            <?php /* 产品主体 */ ?>
            <div class="flex flex-col lg:flex-row">
                <?php /* 左侧图片 */ ?>
                <div class="lg:w-1/2 p-6">
                    <?php if (!empty($productImages)): ?>
                    <?php /* 主图（点击打开 lightbox） */ ?>
                    <div class="aspect-square overflow-hidden rounded-lg bg-gray-100 mb-4 relative group cursor-zoom-in"
                         onclick="openLightbox(currentImageIdx)">
                        <img decoding="async" fetchpriority="high" <?php echo responsiveImageAttributes($productImages[0], 'medium', $productImageSizes); ?> alt="<?php echo e($product['title']); ?>"
                             id="mainImage" class="w-full h-full object-contain transition-transform group-hover:scale-105">
                        <?php /* 放大镜图标 */ ?>
                        <div class="absolute top-3 right-3 bg-black/50 text-white rounded-full p-2 opacity-0 group-hover:opacity-100 transition">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 3h6m0 0v6m0-6L14 10M9 21H3m0 0v-6m0 6l7-7"/>
                            </svg>
                        </div>
                        <?php if (count($productImages) > 1): ?>
                        <div class="absolute bottom-3 right-3 bg-black/60 text-white text-xs px-2 py-1 rounded-full">
                            1 / <?php echo count($productImages); ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php /* 缩略图 */ ?>
                    <?php if (count($productImages) > 1): ?>
                    <div class="flex gap-2 overflow-x-auto">
                        <?php foreach ($productImages as $i => $img): ?>
                        <button type="button" onclick="changeImage(<?php echo $i; ?>)"
                                data-idx="<?php echo $i; ?>"
                                class="thumb-btn flex-shrink-0 w-20 h-20 border-2 rounded overflow-hidden hover:border-primary transition <?php echo $i === 0 ? 'border-primary' : 'border-gray-200'; ?>">
                            <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($img, 'thumb', '80px'); ?> alt="" class="w-full h-full object-cover">
                        </button>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                    <?php else: ?>
                    <div class="aspect-square bg-gray-200 rounded-lg flex items-center justify-center text-gray-400">
                        <?php echo __('no_image'); ?>
                    </div>
                    <?php endif; ?>
                </div>

                <?php /* 右侧信息 */ ?>
                <div class="lg:w-1/2 p-6 lg:border-l">
                    <h1 class="text-2xl font-bold text-dark mb-2"><?php echo e($product['title']); ?></h1>

                    <?php if ($product['subtitle']): ?>
                    <p class="text-gray-500 mb-4"><?php echo e($product['subtitle']); ?></p>
                    <?php endif; ?>

                    <?php if ($product['model']): ?>
                    <p class="text-sm text-gray-500 mb-4">
                        <?php echo __('product_model'); ?>: <span class="text-dark"><?php echo e($product['model']); ?></span>
                    </p>
                    <?php endif; ?>

                    <?php if (config('show_price', '0') === '1' && $product['price'] > 0): ?>
                    <div class="mb-6">
                        <span class="text-3xl font-bold text-primary"><?php echo formatPrice($product['price']); ?></span>
                        <?php if ($product['market_price'] > $product['price']): ?>
                        <span class="text-gray-400 line-through ml-2"><?php echo formatPrice($product['market_price']); ?></span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <?php
                    // 商城等插件的购买入口（价格区之后、简介之前）；无订阅者零输出
                    do_action('product_detail_purchase', $product);
                    // 2.4.0：首屏要点（价格区间、起订量、关键参数）；都没有时零输出
                    echo renderProductHighlights($spec_rows ?? [], is_array($offer ?? null) ? $offer : ProductOffer::forDisplay($product));
                    ?>

                    <?php if ($product['summary']): ?>
                    <div class="text-gray-600 mb-6 leading-relaxed">
                        <?php echo nl2br(e($product['summary'])); ?>
                    </div>
                    <?php endif; ?>

                    <?php /* 标签：有同名筛选标签的链到那个标签的产品列表，否则链到产品搜索（搜索也查标签） */ ?>
                    <?php if ($product['tags']): ?>
                    <?php
                    $tagNames = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $product['tags'])), 'strlen')));
                    $tagIdsByName = [];
                    if ($tagNames !== [] && $productChannel && db()->tableExists('product_tags')) {
                        $tagRows = db()->fetchAll(
                            'SELECT id, name FROM ' . DB_PREFIX . 'product_tags WHERE status = 1 AND lang = ? AND name IN (' . implode(',', array_fill(0, count($tagNames), '?')) . ')',
                            array_merge([(string) ($product['lang'] ?? siteLang())], $tagNames)
                        );
                        foreach ($tagRows as $tagRow) {
                            $tagIdsByName[(string) $tagRow['name']] ??= (int) $tagRow['id'];
                        }
                    }
                    $tagListUrl = $productChannel ? channelUrl($productChannel) : '';
                    ?>
                    <div class="flex flex-wrap gap-2 mb-6">
                        <?php foreach ($tagNames as $tag): ?>
                        <?php if ($tagListUrl !== ''): ?>
                        <a href="<?php echo e($tagListUrl . (str_contains($tagListUrl, '?') ? '&' : '?') . (isset($tagIdsByName[$tag]) ? 'tag=' . $tagIdsByName[$tag] : 'keyword=' . rawurlencode($tag))); ?>"
                           class="px-3 py-1 bg-gray-100 text-gray-600 text-sm rounded-full hover:bg-primary hover:text-white transition" data-product-tag>
                            <?php echo e($tag); ?>
                        </a>
                        <?php else: ?>
                        <span class="px-3 py-1 bg-gray-100 text-gray-600 text-sm rounded-full"><?php echo e($tag); ?></span>
                        <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <?php /* 咨询信息 */ ?>
                    <div class="border-t pt-5 mt-2 space-y-3">
                        <?php if (configRawLang('contact_phone')): ?>
                        <div class="flex items-center gap-3 text-sm text-gray-600">
                            <svg class="w-4 h-4 text-gray-400 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"></path></svg>
                            <span><?php echo __('product_hotline'); ?>：<a href="tel:<?php echo e(configRawLang('contact_phone')); ?>" class="text-dark font-medium hover:text-primary"><?php echo e(configRawLang('contact_phone')); ?></a></span>
                        </div>
                        <?php endif; ?>
                        <?php if (configRawLang('contact_email')): ?>
                        <div class="flex items-center gap-3 text-sm text-gray-600">
                            <svg class="w-4 h-4 text-gray-400 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path></svg>
                            <span><?php echo __('product_email'); ?>：<a href="mailto:<?php echo e(configRawLang('contact_email')); ?>" class="text-dark hover:text-primary"><?php echo e(configRawLang('contact_email')); ?></a></span>
                        </div>
                        <?php endif; ?>
                        <a href="<?php echo e(adminPreviewContentHref(langUrl('/contact.html'))); ?>" class="inline-flex items-center gap-2 text-sm text-primary hover:text-secondary font-medium mt-1">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"></path></svg>
                            <?php echo __('product_online_inquiry'); ?>
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path></svg>
                        </a>
                    </div>

                    <?php $productInquiryFields = renderProductInquiryFields((string) $product['title']); ?>
                    <?php if ($productInquiryFields !== ''): ?>
                    <?php /* 产品询盘表单：原生页与 Blox 共用后台 product-inquiry 字段模板。锚点给卡片询价按钮与常驻询价条用（product_inquiry_cta.php）。 */ ?>
                    <div class="border-t pt-5 mt-4" id="<?= PRODUCT_INQUIRY_ANCHOR ?>" tabindex="-1">
                        <h3 class="text-sm font-bold text-dark mb-3 flex items-center gap-2">
                            <svg class="w-4 h-4 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"></path></svg>
                            <?php echo __('product_inquiry'); ?>
                        </h3>
                        <form id="inquiryForm" class="space-y-3" enctype="multipart/form-data"
                              <?php if (!$isAdminProductPreview): ?>method="post" action="/form_submit.php?_lang=<?= e(rawurlencode(siteLang())) ?>"<?php else: ?>data-yk-preview="1"<?php endif; ?>>
                            <?php /* 2.4.0：后台预览不签发表单签名与产品签名，拿预览页的隐藏字段拼出的提交会被 form_submit.php 拒收 */ ?>
                            <?= renderFormSecurityFields('product-inquiry', !$isAdminProductPreview) ?>
                            <?php
                            $inquirySecret = defined('ENCRYPT_KEY') ? (string) ENCRYPT_KEY : '';
                            ?>
                            <input type="hidden" name="product_id" value="<?php echo (int)$product['id']; ?>">
                            <?php /* 2.4.0：页面语言随产品 ID 一起签发，后台询盘据此显示访客所在的页面语言 */ ?>
                            <input type="hidden" name="<?= InquiryAttribution::PAGE_LANG_FIELD ?>" value="<?= e(displayLang()) ?>">
                            <?php if (!$isAdminProductPreview): ?><input type="hidden" name="product_sig" value="<?= e(InquiryAttribution::sign((int) $product['id'], displayLang(), $inquirySecret)) ?>"><?php endif; ?>
                            <input type="hidden" name="product_title" value="<?php echo e($product['title']); ?>">
                            <?php if ($isAdminProductPreview): ?><fieldset disabled class="space-y-3"><?php endif; ?>
                            <?= $productInquiryFields ?>
                            <?php if ($isAdminProductPreview): ?></fieldset><?php endif; ?>
                            <p id="inquiryMsg" class="text-sm text-center hidden" role="status" aria-live="polite"></p>
                        </form>
                        <?= renderFormNonceClientScript() ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php /* Tab 切换区 */ ?>
            <?php
            // 2.3.4：结构化参数行排在旧规格行前面，同一张表；没有结构化参数的产品输出与以前逐字节相同
            $specs = array_merge(array_map(static fn (array $row): array => ['name' => $row['label'], 'value' => $row['value']], $spec_rows ?? []), $specs);
            $hasSpecs = !empty($specs);
            $hasContent = !empty($product['content']);
            $tabCount = ($hasSpecs ? 1 : 0) + ($hasContent ? 1 : 0);
            ?>
            <?php if ($tabCount > 0): ?>
            <div class="border-t">
                <?php /* Tab 导航 */ ?>
                <div class="flex border-b bg-gray-50" id="productTabs">
                    <?php if ($hasContent): ?>
                    <button type="button" class="product-tab px-6 py-4 font-bold text-primary border-b-2 border-primary" data-tab="detail">
                        <?php echo __('product_tab_detail'); ?>
                    </button>
                    <?php endif; ?>
                    <?php if ($hasSpecs): ?>
                    <button type="button" class="product-tab px-6 py-4 font-bold text-gray-500 hover:text-primary border-b-2 border-transparent" data-tab="specs">
                        <?php echo e(__('detail_specs')); ?>
                    </button>
                    <?php endif; ?>
                </div>

                <?php /* Tab 内容 */ ?>
                <?php if ($hasContent): ?>
                <div class="tab-panel p-6 prose prose-lg max-w-none" id="tab-detail"<?php echo (!empty($_SESSION['admin_id']) && !empty($product['id'])) ? ' data-yk-edit="/admin/product_edit.php?id=' . (int) $product['id'] . '" data-yk-edit-label="✎ ' . e(__('prod_edit')) . '"' : ''; ?>>
                    <?php if (class_exists('TagEngine')) TagEngine::setItem($product, 'product'); ?>
                    <?php echo renderContent($product['content']); ?>
                </div>
                <?php endif; ?>

                <?php if ($hasSpecs): ?>
                <div class="tab-panel p-6 hidden" id="tab-specs">
                    <table class="w-full">
                        <tbody class="divide-y">
                            <?php foreach ($specs as $spec): ?>
                            <tr>
                                <td class="py-3 w-1/4 text-gray-500 font-medium"><?php echo e($spec['name'] ?? ''); ?></td>
                                <td class="py-3 text-dark"><?php echo e($spec['value'] ?? ''); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

        <?php /* 上一个/下一个产品 */ ?>
        <?php if ($prevProduct || $nextProduct): ?>
        <div class="mt-8 grid grid-cols-1 md:grid-cols-2 gap-4">
            <?php if ($prevProduct): ?>
            <a href="<?php echo productUrl($prevProduct); ?>" class="flex items-center gap-4 bg-white rounded-lg shadow p-4 hover:shadow-lg transition group">
                <svg class="w-5 h-5 text-gray-400 group-hover:text-primary flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                </svg>
                <?php if ($prevProduct['cover']): ?>
                <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($prevProduct['cover'], 'thumb', '64px'); ?> alt="<?php echo e($prevProduct['title']); ?>" class="w-16 h-16 object-cover rounded flex-shrink-0">
                <?php endif; ?>
                <div class="min-w-0">
                    <div class="text-xs text-gray-400 mb-1"><?php echo e(__('detail_prev_product')); ?></div>
                    <div class="font-medium text-dark group-hover:text-primary transition truncate"><?php echo e($prevProduct['title']); ?></div>
                </div>
            </a>
            <?php else: ?>
            <div></div>
            <?php endif; ?>

            <?php if ($nextProduct): ?>
            <a href="<?php echo productUrl($nextProduct); ?>" class="flex items-center gap-4 bg-white rounded-lg shadow p-4 hover:shadow-lg transition group justify-end text-right">
                <div class="min-w-0">
                    <div class="text-xs text-gray-400 mb-1"><?php echo e(__('detail_next_product')); ?></div>
                    <div class="font-medium text-dark group-hover:text-primary transition truncate"><?php echo e($nextProduct['title']); ?></div>
                </div>
                <?php if ($nextProduct['cover']): ?>
                <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($nextProduct['cover'], 'thumb', '64px'); ?> alt="<?php echo e($nextProduct['title']); ?>" class="w-16 h-16 object-cover rounded flex-shrink-0">
                <?php endif; ?>
                <svg class="w-5 h-5 text-gray-400 group-hover:text-primary flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                </svg>
            </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php /* 相关产品 */ ?>
        <?php if (!empty($relatedProducts)): ?>
        <div class="mt-12">
            <h2 class="text-2xl font-bold text-dark mb-6"><?php echo e(__('detail_related_products')); ?></h2>
            <div class="grid grid-cols-2 md:grid-cols-4 gap-6">
                <?php foreach ($relatedProducts as $item): ?>
                <a href="<?php echo productUrl($item); ?>" class="group bg-white rounded-lg overflow-hidden shadow hover:shadow-lg transition">
                    <div class="aspect-[4/3] overflow-hidden">
                        <?php if ($item['cover']): ?>
                        <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 768px) 25vw, 50vw'); ?> alt="<?php echo e($item['title']); ?>"
                             class="w-full h-full object-cover group-hover:scale-110 transition duration-500">
                        <?php else: ?>
                        <div class="w-full h-full bg-gray-200 flex items-center justify-center text-gray-400">
                            <?php echo __('no_image'); ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="p-4">
                        <h3 class="font-medium text-dark group-hover:text-primary transition line-clamp-2">
                            <?php echo e($item['title']); ?>
                        </h3>
                        <?php if (config('show_price', '0') === '1' && $item['price'] > 0): ?>
                        <div class="mt-2 text-primary font-bold"><?php echo formatPrice($item['price']); ?></div>
                        <?php endif; ?>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</section>

<?php if (!empty($productImages)): ?>
<?php /* PhotoSwipe 灯箱资源（替代手写 lightbox：双指缩放/滑动/键盘全内置） */ ?>

<link rel="stylesheet" href="/assets/photoswipe/photoswipe.css">
<script src="/assets/photoswipe/photoswipe.umd.min.js"></script>
<script src="/assets/photoswipe/photoswipe-lightbox.umd.min.js"></script>
<?php endif; ?>
<script src="/assets/js/product-gallery.js"></script>

<script>
<?php /* 产品图片数组（脚本里用的地址输出改写够不着，子目录部署要补前缀） */ ?>
var productImages = <?php echo json_encode(array_map([BasePath::class, 'url'], array_values($productImages)), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var productImageVariants = <?php echo json_encode(array_map(static fn(array $v): array => ['main' => BasePath::imageData($v['main'])] + $v, $productImageVariants), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
var currentImageIdx = 0;

function changeImage(idx) {
    <?php /* 兼容旧签名（字符串 src） */ ?>
    if (typeof idx === 'string') {
        idx = productImages.indexOf(idx);
        if (idx < 0) return;
    }
    if (idx < 0 || idx >= productImages.length) return;
    currentImageIdx = idx;
    var main = document.getElementById('mainImage');
    if (main && productImageVariants[idx]) {
        window.YikaiProductGallery.applyImageVariant(main, productImageVariants[idx].main);
    }
    document.querySelectorAll('.thumb-btn').forEach(function(btn) {
        var i = parseInt(btn.dataset.idx, 10);
        if (i === idx) {
            btn.classList.remove('border-gray-200');
            btn.classList.add('border-primary');
        } else {
            btn.classList.remove('border-primary');
            btn.classList.add('border-gray-200');
        }
    });
    <?php /* 同步主图右下角的「1 / N」 */ ?>
    var counter = main && main.parentElement
        ? main.parentElement.querySelector('.absolute.bottom-3')
        : null;
    if (counter) counter.textContent = (idx + 1) + ' / ' + productImages.length;
}

<?php /* ============ PhotoSwipe 灯箱 ============ pswpDims：src -> {w,h}，提前探测真实尺寸，供 PhotoSwipe 正确缩放 */ ?>
var pswpDims = {};
productImages.forEach(function (src) {
    var im = new Image();
    im.onload = function () { pswpDims[src] = { w: im.naturalWidth, h: im.naturalHeight }; };
    im.src = src;
});
function openLightbox(idx) {
    if (!productImages.length || !window.PhotoSwipeLightbox) return;
    var ds = productImages.map(function (src) {
        var d = pswpDims[src] || { w: 1600, h: 1600 };
        return { src: src, width: d.w, height: d.h };
    });
    var lb = new PhotoSwipeLightbox({
        dataSource: ds, pswpModule: window.PhotoSwipe,
        showHideAnimationType: 'zoom', bgOpacity: 0.92
    });
    lb.init();
    lb.loadAndOpen(idx || 0);
    lb.on('destroy', function () { lb = null; });
}
<?php /* Tab 切换 */ ?>
document.querySelectorAll('.product-tab').forEach(function(tab) {
    tab.addEventListener('click', function() {
        var target = this.dataset.tab;
        document.querySelectorAll('.product-tab').forEach(function(t) {
            t.classList.remove('text-primary', 'border-primary');
            t.classList.add('text-gray-500', 'border-transparent');
        });
        this.classList.remove('text-gray-500', 'border-transparent');
        this.classList.add('text-primary', 'border-primary');
        document.querySelectorAll('.tab-panel').forEach(function(p) {
            p.classList.add('hidden');
        });
        document.getElementById('tab-' + target).classList.remove('hidden');
    });
});

<?php /* 产品询盘表单提交 */ ?>
var inquiryForm = document.getElementById('inquiryForm');
if (inquiryForm) inquiryForm.addEventListener('submit', function(e) {
    e.preventDefault();
    var form = this;
    var endpoint = form.getAttribute('action') || '';
    if (form.getAttribute('data-yk-preview') === '1' || endpoint === '') return;
    var btn = form.querySelector('button[type="submit"]');
    var msg = document.getElementById('inquiryMsg');
    if (!btn) return;
    var submitLabel = btn.textContent;
    btn.disabled = true;
    btn.textContent = '<?php echo __("product_submitting"); ?>';
    msg.classList.add('hidden');

    window.ykFormNonce(form).then(function() {
        var formData = new FormData(form);
        var nonce = form.elements.namedItem('form_nonce');
        if (nonce) nonce.value = '';
        return fetch(endpoint, { method: 'POST', body: formData });
    })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            msg.classList.remove('hidden');
            if (data.code === 0) {
                msg.className = 'text-sm text-center text-green-600';
                msg.textContent = data.msg;
                form.reset();
            } else {
                msg.className = 'text-sm text-center text-red-600';
                msg.textContent = data.msg;
            }
            if (data.refresh_token) {
                ['form_ts', 'form_sig'].forEach(function(key) {
                    var field = form.elements.namedItem(key);
                    if (field) { field.value = String(data.refresh_token[key]); field.defaultValue = field.value; }
                });
            }
            var captcha = form.querySelector('img[src*="captcha.php"]');
            if (captcha) captcha.src = '<?php echo BasePath::url('/captcha.php'); ?>?' + Date.now();
            btn.disabled = false;
            btn.textContent = submitLabel;
        })
        .catch(function(err) {
            msg.classList.remove('hidden');
            msg.className = 'text-sm text-center text-red-600';
            msg.textContent = err && err.message ? err.message : '<?php echo __("product_network_error"); ?>';
            btn.disabled = false;
            btn.textContent = submitLabel;
        });
});
</script>

<?php } ?>
<?php
// 2.4.0 常驻询价条：原生页与 Blox 模板都在这里输出；本页确实有询价表单（原生表单，或 Blox 询价元素带出的锚点）才出现
echo renderProductInquiryBar($product, trim($productTemplateHtml) !== ''
    ? str_contains($productTemplateHtml, 'id="' . PRODUCT_INQUIRY_ANCHOR . '"')
    : (isset($productInquiryFields) && $productInquiryFields !== ''));
?>
<?php require_once theme_path('layouts/footer.php'); ?>
<?php if (!$isAdminProductPreview) HtmlCache::end(); ?>
