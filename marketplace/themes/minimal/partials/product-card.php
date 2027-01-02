<?php
/**
 * Minimal Theme - Product Card
 *
 * Expected variables:
 * @var array $item - Product data with title, cover, is_new, is_hot, is_recommend, model, price
 * @var bool $isProductType - Whether the current channel is a product type
 * @var ?int $cardPosition - Position in the main grid (0-based); not set for related products, which stay lazy
 */
require_once ROOT_PATH . '/includes/product_inquiry_cta.php';
$cardInquiryUrl = productCardInquiryUrl($item, (bool) $isProductType);
if ($cardInquiryUrl !== '') {
    echo productCardInquiryStyles() . '<div class="yk-card-with-inquiry minimal-product-card border border-gray-200 hover:border-gray-400 transition">';
}
?>
<a href="<?php echo $isProductType ? productUrl($item) : contentUrl($item); ?>" class="<?php echo $cardInquiryUrl !== '' ? 'yk-card-link group block' : 'group block minimal-product-card border border-gray-200 hover:border-gray-400 transition'; ?>">
    <div class="aspect-[4/3] overflow-hidden">
        <?php if ($item['cover']): ?>
        <img <?php echo isset($cardPosition) && $cardPosition < 4 ? ($cardPosition === 0 ? 'loading="eager" fetchpriority="high"' : 'loading="eager"') : 'loading="lazy"'; ?> decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1280px) 300px, (min-width: 1024px) 25vw, (min-width: 768px) 33vw, (min-width: 640px) 50vw, 100vw'); ?> alt="<?php echo e($item['title']); ?>"
             class="w-full h-full object-cover">
        <?php else: ?>
        <div class="w-full h-full bg-gray-50 flex items-center justify-center text-gray-300">
            <?php echo __('admin_no_image'); ?>
        </div>
        <?php endif; ?>
    </div>
    <div class="p-4">
        <?php // Quiet text labels instead of coloured badges: the released card dropped these flags altogether. ?>
        <?php $cardFlags = $isProductType ? array_filter([
            !empty($item['is_new']) ? __('home_new') : '',
            !empty($item['is_hot']) ? __('home_hot') : '',
            !empty($item['is_recommend']) ? __('article_recommend') : '',
        ]) : []; ?>
        <?php if ($cardFlags): ?>
        <div class="mb-2 flex flex-wrap gap-2"><?php foreach ($cardFlags as $cardFlag): ?><span class="minimal-tag"><?php echo e($cardFlag); ?></span><?php endforeach; ?></div>
        <?php endif; ?>
        <h2 class="text-sm text-gray-700 group-hover:text-gray-900 transition line-clamp-2">
            <?php echo e($item['title']); ?>
        </h2>
        <?php if ($isProductType && !empty($item['model'])): ?>
        <p class="text-xs text-gray-500 mt-1"><?php echo e($item['model']); ?></p>
        <?php endif; ?>
        <?php if ($isProductType && !empty($item['spec_cards'])) {
            require_once ROOT_PATH . '/includes/partials/product-spec-cards.php';
            echo renderProductSpecCards($item['spec_cards']);
        } ?>
        <?php if (config('show_price', '0') === '1' && $isProductType && !empty($item['price']) && $item['price'] > 0): ?>
        <div class="mt-2 text-gray-900 text-sm"><?php echo formatPrice($item['price']); ?></div>
        <?php endif; ?>
    </div>
</a>
<?php if ($cardInquiryUrl !== '') { echo renderProductCardInquiry($item, $cardInquiryUrl) . '</div>'; } ?>
