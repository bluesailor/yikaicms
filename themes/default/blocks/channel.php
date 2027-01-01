<?php
/**
 * 首页区块：单个栏目（产品/案例/文章等）
 * 变量：$currentChannel, $block
 */
if (empty($currentChannel)) return;
$hChannel = $currentChannel;
$channelType = $hChannel['type'];
$contents = $hChannel['contents'];
// 无内容的栏目不在首页渲染（避免输出只有标题/骨架占位的空区块）
if (empty($contents)) return;
require_once ROOT_PATH . '/includes/product_inquiry_cta.php';
$bg = getBlockBg($block ?? [], '@auto');
$perRow = (int) ($hChannel['per_row'] ?? 0);
$productGrid = AbstractElement::gridClasses($perRow, 4);
$caseGrid = AbstractElement::gridClasses($perRow, 3);
$articleGrid = AbstractElement::gridClasses($perRow, 4);
// 产品图比例与填充（2.3.1，区块「样式」里设）：跟随排版时与升级前输出相同
$productFrame = class_exists('BloxImageFraming')
    ? BloxImageFraming::productFrame(is_array($block ?? null) ? $block : [], 'aspect-[4/3]')
    : ['frameClass' => 'aspect-[4/3]', 'frameStyle' => '', 'imgClass' => 'h-full object-cover', 'imgStyle' => '', 'custom' => false];
$productFrameNone = $productFrame['frameClass'] === '' && $productFrame['frameStyle'] === '';
$productCardRadiusStyle = ($hChannel['is_product'] ?? false) && class_exists('HomeBloxBlockSchema')
    ? HomeBloxBlockSchema::productCardRadiusStyle($block['product_card_radius'] ?? null) : '';
?>
<section class="blk <?php echo $bg['class']; ?>" <?php echo $bg['style']; ?>>
    <?php echo $bg['overlay']; ?>
    <div class="<?php echo $bg['container']; ?> <?php echo $bg['content']; ?>">
        <div class="text-center mb-12" data-animate="fade-up">
            <h2 class="blk-title mb-2"><?php echo homeTitleInner($hChannel['name']); ?></h2>
            <?php echo homeTitleDeco(); ?>
            <?php if ($hChannel['description']): ?>
            <p class="blk-sub"><?php echo e($hChannel['description']); ?></p>
            <?php endif; ?>
        </div>

        <?php if (!empty($contents)): ?>

        <?php if ($hChannel['is_product'] ?? false): ?>
        <?php /* Product: Card Grid with Category Navigation */ ?>
        <?php $categories = $hChannel['categories'] ?? []; ?>
        <?php if (!empty($categories)): ?>
        <div class="flex flex-wrap justify-center gap-3 mb-8" id="productCategoryNav">
            <button type="button" class="category-btn px-5 py-2 rounded-full text-sm transition bg-primary text-white" data-category="all" aria-pressed="true">
                <?php echo __('all'); ?>
            </button>
            <?php foreach ($categories as $cat): ?>
            <button type="button" class="category-btn px-5 py-2 rounded-full text-sm transition bg-gray-100 text-gray-600 hover:bg-gray-200" data-category="<?php echo $cat['id']; ?>" data-category-ids="<?php echo e(implode(' ', productCategoryModel()->getChildIds((int) $cat['id']))); ?>" aria-pressed="false">
                <?php echo e($cat['name']); ?>
            </button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="grid <?php echo $productGrid; ?> gap-6" id="productGrid">
            <?php
            foreach ($contents as $item):
                // 1.0.10: the home grid offers the same inquiry button as the catalogue. The button is a sibling of the
                // card link, so the frame (filter target, radius) moves to the wrapper; without a button nothing changes.
                $homeInquiryUrl = productCardInquiryUrl($item, true);
                $homeCardAttrs = ' data-category="' . (int) ($item['category_id'] ?? 0) . '"'
                    . ($productCardRadiusStyle !== '' ? ' style="' . e($productCardRadiusStyle) . '"' : '');
                if ($homeInquiryUrl !== '') {
                    echo productCardInquiryStyles() . '<div class="product-item u-card yk-card-with-inquiry"' . $homeCardAttrs . '>';
                }
            ?>
            <a href="<?php echo e(productUrl($item)); ?>" class="<?php echo $homeInquiryUrl !== '' ? 'yk-card-link block group' : 'product-item block u-card group'; ?>"<?php echo $homeInquiryUrl !== '' ? '' : $homeCardAttrs; ?>>
                <div class="<?php echo e(trim('relative overflow-hidden ' . $productFrame['frameClass'])); ?>"<?php echo $productFrame['frameStyle'] !== '' ? ' style="' . e($productFrame['frameStyle']) . '"' : ''; ?>>
                    <?php if ($item['cover']): ?>
                    <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1280px) 25vw, (min-width: 768px) 33vw, 100vw'); ?> alt="<?php echo e($item['title']); ?>" class="w-full <?php echo e($productFrame['imgClass']); ?> group-hover:scale-110 transition duration-500"<?php echo $productFrame['imgStyle'] !== '' ? ' style="' . e($productFrame['imgStyle']) . '"' : ''; ?>>
                    <?php else: ?>
                    <div class="w-full <?php echo $productFrameNone ? 'aspect-[4/3]' : 'h-full'; ?> bg-gray-200 flex items-center justify-center text-gray-400">
                        <svg class="w-12 h-12" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                        </svg>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($item['is_hot'])): ?>
                    <span class="absolute top-2 left-2 bg-red-600 text-white text-xs px-2 py-1 rounded"><?php echo __('home_hot'); ?></span>
                    <?php elseif (!empty($item['is_new'])): ?>
                    <span class="absolute top-2 left-2 bg-green-700 text-white text-xs px-2 py-1 rounded"><?php echo __('home_new'); ?></span>
                    <?php endif; ?>
                </div>
                <div class="p-4">
                    <h3 class="font-bold text-dark group-hover:text-primary transition line-clamp-2 text-sm md:text-base">
                        <?php echo e($item['title']); ?>
                    </h3>
                    <?php if (config('show_price', '0') === '1' && !empty($item['price']) && $item['price'] > 0): ?>
                    <div class="mt-2 text-primary font-bold text-sm"><?php echo formatPrice($item['price']); ?></div>
                    <?php endif; ?>
                </div>
            </a>
            <?php if ($homeInquiryUrl !== '') { echo renderProductCardInquiry($item, $homeInquiryUrl) . '</div>'; } ?>
            <?php endforeach; ?>
        </div>

        <?php elseif ($channelType === 'case'): ?>
        <?php /* Example: Card Grid */ ?>
        <div class="grid <?php echo $caseGrid; ?> gap-8">
            <?php foreach ($contents as $item): ?>
            <a href="<?php echo contentUrl($item); ?>" class="block u-card group">
                <div class="relative overflow-hidden aspect-[4/3]">
                    <?php if ($item['cover']): ?>
                    <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1280px) 33vw, (min-width: 768px) 50vw, 100vw'); ?> alt="<?php echo e($item['title']); ?>" class="w-full h-full object-cover group-hover:scale-110 transition duration-500">
                    <?php else: ?>
                    <div class="w-full h-full bg-gray-200 flex items-center justify-center text-gray-400">
                        <svg class="w-12 h-12" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                        </svg>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($item['is_hot'])): ?>
                    <span class="absolute top-2 left-2 bg-red-600 text-white text-xs px-2 py-1 rounded"><?php echo __('home_hot'); ?></span>
                    <?php endif; ?>
                </div>
                <div class="p-6">
                    <h3 class="text-lg font-bold text-dark mb-2 group-hover:text-primary transition line-clamp-2">
                        <?php echo e($item['title']); ?>
                    </h3>
                    <p class="text-gray-600 text-sm line-clamp-2">
                        <?php echo e(cutStr($item['summary'] ?: strip_tags($item['content'] ?? ''), 60)); ?>
                    </p>
                </div>
            </a>
            <?php endforeach; ?>
        </div>

        <?php else: ?>
        <?php /* Articles/News: List Style (无封面文章显示占位图，不再过滤丢弃) */ ?>
        <?php $withCover = $contents; ?>
        <div class="grid <?php echo $articleGrid; ?> gap-6">
            <?php foreach (array_slice($withCover, 0, 4) as $item):
                $itemUrl = contentUrl($item);   // 文章路由已由 contentUrl 统一处理，不再本地特判
                $itemCatName = $item['channel_name'] ?? $hChannel['name'];
            ?>
            <a href="<?php echo $itemUrl; ?>" class="block u-card group">
                <div class="overflow-hidden aspect-[4/3]">
                <?php if ($item['cover']): ?>
                    <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1280px) 25vw, (min-width: 768px) 50vw, 100vw'); ?> alt="<?php echo e($item['title']); ?>" class="w-full h-full object-cover group-hover:scale-110 transition duration-500">
                <?php else: ?>
                    <div class="w-full h-full bg-gray-100 flex items-center justify-center text-gray-300">
                        <svg class="w-12 h-12" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                    </div>
                <?php endif; ?>
                </div>
                <div class="p-4">
                    <div class="text-xs text-gray-500 mb-2">
                        <?php echo e($itemCatName); ?> · <?php echo friendlyTime((int)(($item['publish_time'] ?? 0) ?: ($item['created_at'] ?? 0))); ?>
                    </div>
                    <h3 class="font-bold text-dark group-hover:text-primary transition line-clamp-2">
                        <?php echo e($item['title']); ?>
                    </h3>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php else: ?>
        <?php /* The content appears to be empty or without meaningful substance. */ ?>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
            <?php for ($i = 0; $i < 3; $i++): ?>
            <div class="u-card">
                <div class="aspect-[4/3] bg-gray-200 flex items-center justify-center text-gray-400">
                    <svg class="w-12 h-12" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                    </svg>
                </div>
                <div class="p-6">
                    <div class="h-4 bg-gray-200 rounded mb-3"></div>
                    <div class="h-3 bg-gray-100 rounded w-2/3"></div>
                </div>
            </div>
            <?php endfor; ?>
        </div>
        <?php endif; ?>

        <div class="text-center mt-10">
            <a href="<?php echo e(($hChannel['home_button_url'] ?? '') ?: channelUrl($hChannel)); ?>" class="inline-block border-2 border-primary text-primary hover:bg-primary hover:text-white px-8 py-3 rounded-full transition">
                <?php echo e($hChannel['home_button_text'] ?? __('home_view_all')); ?> &raquo;
            </a>
        </div>
    </div>
</section>
