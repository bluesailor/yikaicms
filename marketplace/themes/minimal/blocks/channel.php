<?php
/**
 * Minimal Theme - Channel Block
 * Variables: $currentChannel, $block
 */
declare(strict_types=1);

if (empty($currentChannel)) return;
$bg = getBlockBg($block ?? [], 'bg-white');
require_once dirname(__DIR__) . '/partials/block-tone.php';
$tone = minimalBlockTone($block ?? []);
$hChannel = $currentChannel;
$channelType = $hChannel['type'];
$contents = $hChannel['contents'];
// No bare heading or grey skeleton on a public page: a channel without content is left out.
if (empty($contents)) return;
require_once ROOT_PATH . '/includes/product_inquiry_cta.php';
// Product image ratio, fit and card corners set on the block in the builder (unset = the theme's 3:2 frame).
$productFrame = BloxImageFraming::productFrame(is_array($block ?? null) ? $block : [], 'aspect-[4/3]');
$productRadius = ($hChannel['is_product'] ?? false) ? HomeBloxBlockSchema::productCardRadiusStyle($block['product_card_radius'] ?? null) : '';
$perRow = (int) ($hChannel['per_row'] ?? 0);
$productGrid = AbstractElement::gridClasses($perRow, 2);
$caseGrid = AbstractElement::gridClasses($perRow, 2);
$articleGrid = AbstractElement::gridClasses($perRow, 3);
?>
<section class="minimal-showcase py-20 <?php echo $bg['class'] . $tone; ?>" <?php echo $bg['style']; ?>>
    <?php echo $bg['overlay']; ?>
    <div class="<?php echo $bg['container']; ?> <?php echo $bg['content']; ?> px-6 lg:px-8">
        <!-- Section Title -->
        <div class="mb-16">
            <h2 class="text-2xl font-light text-gray-900 tracking-wide"><?php echo e($hChannel['name']); ?></h2>
            <?php echo homeTitleDeco(false, '', '<div class="w-12 h-px bg-gray-900 mt-4"></div>'); ?>
            <?php if ($hChannel['description']): ?>
            <p class="text-gray-500 text-sm mt-4 max-w-xl"><?php echo e($hChannel['description']); ?></p>
            <?php endif; ?>
        </div>

        <?php if ($hChannel['is_product'] ?? false): ?>
        <!-- Products -->
        <?php $categories = $hChannel['categories'] ?? []; ?>
        <?php if (!empty($categories)): ?>
        <div class="flex flex-wrap gap-4 mb-12" id="productCategoryNav">
            <button type="button" class="category-btn min-h-11 px-1 text-sm tracking-wide transition border-b bg-primary text-white" data-category="all" aria-pressed="true">
                <?php echo __('all'); ?>
            </button>
            <?php foreach ($categories as $cat): ?>
            <button type="button" class="category-btn min-h-11 px-1 text-sm tracking-wide transition border-b bg-gray-100 text-gray-600" data-category="<?php echo (int) $cat['id']; ?>" data-category-ids="<?php echo e(implode(' ', productCategoryModel()->getChildIds((int) $cat['id']))); ?>" aria-pressed="false">
                <?php echo e($cat['name']); ?>
            </button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="grid <?php echo $productGrid; ?> gap-6" id="productGrid">
            <?php foreach ($contents as $item): ?>
            <?php $homeInquiryUrl = productCardInquiryUrl($item, true); if ($homeInquiryUrl !== '') echo productCardInquiryStyles(); ?>
            <div class="minimal-work-card product-item<?php echo $homeInquiryUrl !== '' ? ' yk-card-with-inquiry' : ''; ?>" data-category="<?php echo (int) ($item['category_id'] ?? 0); ?>">
            <a href="<?php echo productUrl($item); ?>" class="yk-card-link block transition group">
                <div class="<?php echo e(trim((!empty($productFrame['custom']) ? '' : 'minimal-work-image ') . $productFrame['frameClass'])); ?> overflow-hidden"<?php $frameStyle = trim($productFrame['frameStyle'] . ($productFrame['frameStyle'] !== '' && $productRadius !== '' ? ';' : '') . $productRadius); echo $frameStyle !== '' ? ' style="' . e($frameStyle) . '"' : ''; ?>>
                    <?php if ($item['cover']): ?>
                    <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1080px) 480px, (min-width: 768px) 50vw, 100vw'); ?> alt="<?php echo e($item['title']); ?>" class="w-full <?php echo e($productFrame['imgClass']); ?>"<?php echo $productFrame['imgStyle'] !== '' ? ' style="' . e($productFrame['imgStyle']) . '"' : ''; ?>>
                    <?php else: ?>
                    <div class="w-full h-full bg-gray-50 flex items-center justify-center text-gray-300">
                        <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                        </svg>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="p-4">
                    <h3 class="text-sm text-gray-700 group-hover:text-gray-900 transition line-clamp-2">
                        <?php echo e($item['title']); ?>
                    </h3>
                    <?php if (config('show_price', '0') === '1' && !empty($item['price']) && $item['price'] > 0): ?>
                    <div class="mt-2 text-gray-900 text-sm"><?php echo formatPrice($item['price']); ?></div>
                    <?php endif; ?>
                </div>
            </a>
            <?php if ($homeInquiryUrl !== '') echo renderProductCardInquiry($item, $homeInquiryUrl); ?>
            </div>
            <?php endforeach; ?>
        </div>

        <?php elseif ($channelType === 'case'): ?>
        <!-- Cases -->
        <div class="grid <?php echo $caseGrid; ?> gap-8">
            <?php foreach ($contents as $item): ?>
            <a href="<?php echo contentUrl($item); ?>" class="minimal-work-card block border border-gray-200 hover:border-gray-400 transition group">
                <div class="minimal-work-image aspect-[4/3] overflow-hidden">
                    <?php if ($item['cover']): ?>
                    <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1080px) 480px, (min-width: 768px) 50vw, 100vw'); ?> alt="<?php echo e($item['title']); ?>" class="w-full h-full object-cover">
                    <?php else: ?>
                    <div class="w-full h-full bg-gray-50 flex items-center justify-center text-gray-300">
                        <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                        </svg>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="p-6">
                    <h3 class="text-base text-gray-700 group-hover:text-gray-900 transition line-clamp-2">
                        <?php echo e($item['title']); ?>
                    </h3>
                    <p class="text-gray-500 text-sm mt-2 line-clamp-2">
                        <?php echo e(cutStr(($item['summary'] ?? '') ?: strip_tags((string) ($item['content'] ?? '')), 60)); ?>
                    </p>
                </div>
            </a>
            <?php endforeach; ?>
        </div>

        <?php else: ?>
        <!-- Articles -->
        <div class="grid <?php echo $articleGrid; ?> gap-6">
            <?php foreach ($contents as $item):
                // The shared builder keeps the right address for every language, alias and URL mode.
                $itemUrl = contentUrl($item);
            ?>
            <a href="<?php echo e($itemUrl); ?>" class="block border border-gray-200 hover:border-gray-400 transition group">
                <?php if ($item['cover']): ?>
                <div class="overflow-hidden aspect-[4/3]">
                    <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1080px) 330px, (min-width: 768px) 33vw, 100vw'); ?> alt="<?php echo e($item['title']); ?>" class="w-full h-full object-cover">
                </div>
                <?php endif; ?>
                <div class="p-4">
                    <div class="text-xs text-gray-500 mb-2">
                        <?php echo e(displayDate((int) (($item['publish_time'] ?? 0) ?: ($item['created_at'] ?? 0)))); ?>
                    </div>
                    <h3 class="text-sm text-gray-700 group-hover:text-gray-900 transition line-clamp-2">
                        <?php echo e($item['title']); ?>
                    </h3>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="mt-16">
            <a href="<?php echo e(LocalizedUrl::siteLink(($hChannel['home_button_url'] ?? '') ?: channelUrl($hChannel))); ?>" class="inline-block text-sm tracking-wide text-gray-500 border-b border-gray-300 pb-1 hover:text-gray-900 hover:border-gray-900 transition">
                <?php echo e($hChannel['home_button_text'] ?? __('home_view_all')); ?> <span aria-hidden="true">&rarr;</span>
            </a>
        </div>
    </div>
</section>
