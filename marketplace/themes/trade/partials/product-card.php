<?php
/**
 * Product card partial
 *
 * Expected variables:
 * @var array $item - Product data with title, cover, is_new, is_hot, is_recommend, model, price
 * @var bool $isProductType - Whether the current channel is a product type
 * @var int|null $cardPosition - 在主列表里的位置（0 起）：首屏的几张不延迟加载；相关产品等其它位置不传
 *
 * 2.4.0：产品卡片可带「询价」按钮（product_inquiry_cta.php）。按钮与卡片链接是兄弟元素，外面包一层卡片外框；
 * 没有按钮时（非产品、开关关闭、站点没有询价表单）输出与以前逐字节相同。
 */
require_once ROOT_PATH . '/includes/product_inquiry_cta.php';
$cardInquiryUrl = productCardInquiryUrl($item, (bool) $isProductType);
if ($cardInquiryUrl !== '') {
    echo productCardInquiryStyles() . '<div class="yk-card-with-inquiry bg-white rounded-lg overflow-hidden shadow hover:shadow-lg transition">';
}
?>
<a href="<?php echo $isProductType ? productUrl($item) : contentUrl($item); ?>" class="<?php echo $cardInquiryUrl !== '' ? 'yk-card-link group relative block' : 'group bg-white rounded-lg overflow-hidden shadow hover:shadow-lg transition relative'; ?>">
    <div class="aspect-[4/3] overflow-hidden relative">
        <?php if ($item['cover']): ?>
        <img <?php echo isset($cardPosition) && $cardPosition < 4 ? ($cardPosition === 0 ? 'loading="eager" fetchpriority="high"' : 'loading="eager"') : 'loading="lazy"'; ?> decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1280px) 25vw, (min-width: 768px) 33vw, 100vw'); ?> alt="<?php echo e($item['title']); ?>"
             class="w-full h-full object-cover group-hover:scale-110 transition duration-500">
        <?php else: ?>
        <div class="w-full h-full bg-gray-100 flex items-center justify-center text-gray-500">
            <?php echo __('admin_no_image'); ?>
        </div>
        <?php endif; ?>
        <?php if ($isProductType && (!empty($item['is_new']) || !empty($item['is_hot']) || !empty($item['is_recommend']))): ?>
        <div class="absolute top-2 left-2 flex flex-col gap-1">
            <?php if (!empty($item['is_new'])): ?>
            <span class="bg-green-700 text-white text-xs px-2 py-0.5 rounded"><?php echo e(__('home_new')); ?></span>
            <?php endif; ?>
            <?php if (!empty($item['is_hot'])): ?>
            <span class="bg-red-600 text-white text-xs px-2 py-0.5 rounded"><?php echo e(__('home_hot')); ?></span>
            <?php endif; ?>
            <?php if (!empty($item['is_recommend'])): ?>
            <span class="yk-trade-recommend-badge bg-primary text-white text-xs px-2 py-0.5 rounded"><?php echo __('article_recommend'); ?></span>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
    <div class="p-4">
        <h2 class="font-bold text-dark group-hover:text-primary transition line-clamp-2">
            <?php echo e($item['title']); ?>
        </h2>
        <?php if ($isProductType && !empty($item['model'])): ?>
        <p class="text-xs text-gray-500 mt-1"><?php echo e($item['model']); ?></p>
        <?php endif; if ($isProductType && !empty($item['spec_cards'])) { require_once ROOT_PATH . '/includes/partials/product-spec-cards.php'; echo renderProductSpecCards($item['spec_cards']); } ?>
        <?php if (config('show_price', '0') === '1' && $isProductType && !empty($item['price']) && $item['price'] > 0): ?>
        <div class="mt-2 text-primary font-bold"><?php echo formatPrice($item['price']); ?></div>
        <?php endif; ?>
    </div>
</a>
<?php if ($cardInquiryUrl !== '') { echo renderProductCardInquiry($item, $cardInquiryUrl) . '</div>'; } ?>
