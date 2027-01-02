<?php
declare(strict_types=1);
/**
 * Business 主题 - 栏目区块（按可见顺序交替配色）
 *
 * 历史版本按栏目类型硬编码背景，新闻和核心优势都可能变成深色带。
 * 现在交给 home-surface 管线统一处理，并允许编辑器为单块指定浅色/深色/自定义背景。
 */
if (empty($currentChannel)) return;
$hChannel = $currentChannel;
$channelType = $hChannel['type'];
$contents = $hChannel['contents'];
require_once ROOT_PATH . '/includes/product_inquiry_cta.php';
// Product image ratio, fit and card corners set on the block in the builder (unset = the theme's own square frame).
$productFrame = BloxImageFraming::productFrame(is_array($block ?? null) ? $block : [], 'aspect-square');
$productRadius = ($hChannel['is_product'] ?? false) ? HomeBloxBlockSchema::productCardRadiusStyle($block['product_card_radius'] ?? null) : '';
$perRow = (int) ($hChannel['per_row'] ?? 0);
$productGrid = AbstractElement::gridClasses($perRow, 3);
$caseGrid = AbstractElement::gridClasses($perRow, 3);
$articleGrid = AbstractElement::gridClasses($perRow, 4);
require_once dirname(__DIR__) . '/partials/home-surface.php';
$surface = businessHomeSurface($block ?? []);
?>
<section class="py-20 business-surface" <?= $surface['attributes'] ?> <?= $surface['style'] ?>>
    <?= $surface['overlay'] ?>
    <div class="<?= e($surface['container'] . ' ' . $surface['content']) ?>">
        <!-- title -->
        <div class="flex items-end justify-between mb-12" data-animate="fade-up">
            <div>
                <h2 class="text-3xl font-bold business-title mb-3"><?php echo e($hChannel['name']); ?></h2>
                <?php echo homeTitleDeco(false, '', '<span class="business-divider business-divider--start" aria-hidden="true"></span>'); ?>
                <?php if ($hChannel['description']): ?>
                <p class="mt-2 business-copy"><?php echo e($hChannel['description']); ?></p>
                <?php endif; ?>
            </div>
            <a href="<?php echo e(($hChannel['home_button_url'] ?? '') ?: channelUrl($hChannel)); ?>" class="hidden md:inline-flex items-center gap-1 bg-primary hover:bg-secondary text-white px-5 py-2 rounded-full text-sm font-medium transition">
                <?php echo e($hChannel['home_button_text'] ?? __('home_view_all')); ?>
                <svg aria-hidden="true" focusable="false" class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
        </div>

        <?php if (!empty($contents)): ?>

        <?php if ($hChannel['is_product'] ?? false): ?>
        <!-- Product grid with category filter -->
        <?php $categories = $hChannel['categories'] ?? []; ?>
        <?php if (!empty($categories)): ?>
        <div class="flex flex-wrap gap-3 mb-8" id="productCategoryNav">
            <button type="button" class="category-btn min-h-11 px-5 py-2 rounded-full text-sm transition bg-primary text-white" data-category="all" aria-pressed="true"><?php echo __('all'); ?></button>
            <?php foreach ($categories as $cat): ?>
            <button type="button" class="category-btn min-h-11 px-5 py-2 rounded-full text-sm transition bg-gray-100 text-gray-600 hover:bg-gray-200" data-category="<?php echo (int) $cat['id']; ?>" data-category-ids="<?php echo e(implode(' ', productCategoryModel()->getChildIds((int) $cat['id']))); ?>" aria-pressed="false"><?php echo e($cat['name']); ?></button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="grid <?php echo $productGrid; ?> gap-6" id="productGrid" data-stagger>
            <?php foreach ($contents as $item): ?>
            <?php $homeInquiryUrl = productCardInquiryUrl($item, true); if ($homeInquiryUrl !== '') echo productCardInquiryStyles(); ?>
            <div class="product-item business-home-product<?php echo $homeInquiryUrl !== '' ? ' yk-card-with-inquiry' : ''; ?>" data-category="<?php echo (int) ($item['category_id'] ?? 0); ?>">
            <a href="<?php echo productUrl($item); ?>" class="yk-card-link block group">
                <div class="<?php echo e(trim('bg-gray-100 rounded-lg overflow-hidden mb-3 ' . $productFrame['frameClass'])); ?>"<?php $frameStyle = trim($productFrame['frameStyle'] . ($productFrame['frameStyle'] !== '' && $productRadius !== '' ? ';' : '') . $productRadius); echo $frameStyle !== '' ? ' style="' . e($frameStyle) . '"' : ''; ?>>
                    <?php if ($item['cover']): ?>
                    <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1280px) 400px, (min-width: 768px) 33vw, 50vw'); ?> alt="<?php echo e($item['title']); ?>" class="w-full <?php echo e($productFrame['imgClass']); ?> group-hover:scale-105 transition duration-500"<?php echo $productFrame['imgStyle'] !== '' ? ' style="' . e($productFrame['imgStyle']) . '"' : ''; ?>>
                    <?php else: ?>
                    <div class="w-full h-full flex items-center justify-center text-gray-300">
                        <svg class="w-12 h-12" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    </div>
                    <?php endif; ?>
                </div>
                <h3 class="text-center text-sm font-medium business-link transition"><?php echo e($item['title']); ?></h3>
                <?php if (config('show_price', '0') === '1' && !empty($item['price']) && $item['price'] > 0): ?>
                <p class="mt-1 mb-3 text-center font-bold business-price"><?php echo formatPrice($item['price']); ?></p>
                <?php endif; ?>
            </a>
            <?php if ($homeInquiryUrl !== '') echo renderProductCardInquiry($item, $homeInquiryUrl, 'business-home-inquiry'); ?>
            </div>
            <?php endforeach; ?>
        </div>

        <?php elseif ($channelType === 'case'): ?>
        <!-- Case Grid -->
        <div class="grid <?php echo $caseGrid; ?> gap-6" data-stagger>
            <?php foreach ($contents as $item): ?>
            <a href="<?php echo contentUrl($item); ?>" class="block group">
                <div class="aspect-[4/3] bg-gray-200 rounded-lg overflow-hidden mb-3">
                    <?php if ($item['cover']): ?>
                    <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1280px) 400px, (min-width: 768px) 33vw, 50vw'); ?> alt="<?php echo e($item['title']); ?>" class="w-full h-full object-cover group-hover:scale-105 transition duration-500">
                    <?php endif; ?>
                </div>
                <h3 class="text-center text-sm font-medium business-link transition"><?php echo e($item['title']); ?></h3>
            </a>
            <?php endforeach; ?>
        </div>

        <?php else: ?>
        <!-- Article grid -->
        <div class="grid <?php echo $articleGrid; ?> gap-6" data-stagger>
            <?php foreach ($contents as $item): ?>
            <a href="<?php echo contentUrl($item); ?>" class="block group">
                <div class="aspect-[16/9] business-card overflow-hidden mb-3">
                    <?php if (!empty($item['cover'])): ?>
                    <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1280px) 400px, (min-width: 768px) 33vw, 50vw'); ?> alt="<?php echo e($item['title']); ?>" class="w-full h-full object-cover group-hover:scale-105 transition duration-500">
                    <?php else: ?>
                    <div class="w-full h-full flex items-center justify-center text-gray-400" aria-hidden="true">
                        <svg class="w-12 h-12" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M19 20H5a2 2 0 01-2-2V6a2 2 0 012-2h10a2 2 0 012 2v1m2 13a2 2 0 01-2-2V7m2 13a2 2 0 002-2V9a2 2 0 00-2-2h-2m-4-3H9M7 16h6M7 8h6v4H7V8z"/></svg>
                    </div>
                    <?php endif; ?>
                </div>
                <h3 class="font-bold business-link transition"><?php echo e($item['title']); ?></h3>
                <p class="text-sm business-copy mt-1"><?php echo e(displayDate((int) (($item['publish_time'] ?? 0) ?: ($item['created_at'] ?? 0)))); ?></p>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- View more on mobile -->
        <div class="mt-8 text-center md:hidden">
            <a href="<?php echo e(($hChannel['home_button_url'] ?? '') ?: channelUrl($hChannel)); ?>" class="inline-block bg-primary hover:bg-secondary text-white px-6 py-2 rounded-full text-sm transition">
                <?php echo e($hChannel['home_button_text'] ?? __('home_view_all')); ?> &raquo;
            </a>
        </div>

        <?php endif; ?>
    </div>
</section>
