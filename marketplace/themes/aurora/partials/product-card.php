<?php
/**
 * Aurora Theme - Product Card
 *
 * @var array $item - title, cover, is_new, is_hot, is_recommend, model, price
 * @var bool $isProductType
 * @var ?int $cardPosition - position in the main grid (0-based); not set for related products, which stay lazy
 */
require_once ROOT_PATH . '/includes/product_inquiry_cta.php';
$cardInquiryUrl = productCardInquiryUrl($item, (bool) $isProductType);
if ($cardInquiryUrl !== '') {
    echo productCardInquiryStyles() . '<div class="yk-card-with-inquiry relative rounded-xl overflow-hidden aurora-glass aurora-glass-hover transition">';
}
?>
<a href="<?php echo $isProductType ? productUrl($item) : contentUrl($item); ?>"
   class="<?php echo $cardInquiryUrl !== '' ? 'yk-card-link group relative block' : 'group relative block rounded-xl overflow-hidden aurora-glass aurora-glass-hover transition'; ?>">
    <!-- Hover 渐变光边 -->
    <div aria-hidden="true" class="absolute -inset-px rounded-xl bg-gradient-to-r from-indigo-500/0 via-purple-500/0 to-pink-500/0 group-hover:from-indigo-500/40 group-hover:via-purple-500/40 group-hover:to-pink-500/40 transition-all duration-500 opacity-0 group-hover:opacity-100 -z-10 blur-md"></div>

    <div class="aspect-[4/3] overflow-hidden bg-slate-900 relative">
        <?php if ($item['cover']): ?>
        <img <?php echo isset($cardPosition) && $cardPosition < 4 ? ($cardPosition === 0 ? 'loading="eager" fetchpriority="high"' : 'loading="eager"') : 'loading="lazy"'; ?> decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1280px) 300px, (min-width: 1024px) 25vw, (min-width: 768px) 33vw, (min-width: 640px) 50vw, 100vw'); ?> alt="<?php echo e($item['title']); ?>"
             class="w-full h-full object-cover transition duration-500 group-hover:scale-105">
        <?php else: ?>
        <div class="w-full h-full flex items-center justify-center text-slate-400 text-xs">
            <?php echo __('admin_no_image'); ?>
        </div>
        <?php endif; ?>
        <!-- Tags 浮在图上 -->
        <div class="absolute top-3 left-3 flex flex-wrap gap-1.5">
            <?php if (!empty($item['is_new'])): ?>
            <span class="aurora-badge aurora-badge--new"><?php echo e(__('home_new')); ?></span>
            <?php endif; ?>
            <?php if (!empty($item['is_hot'])): ?>
            <span class="aurora-badge aurora-badge--hot"><?php echo e(__('home_hot')); ?></span>
            <?php endif; ?>
            <?php if (!empty($item['is_recommend'])): ?>
            <span class="aurora-badge aurora-badge--pick"><?php echo e(__('article_recommend')); ?></span>
            <?php endif; ?>
        </div>
        <!-- Image gradient overlay on hover -->
        <div aria-hidden="true" class="absolute inset-0 bg-gradient-to-t from-slate-950/60 to-transparent opacity-0 group-hover:opacity-100 transition"></div>
    </div>
    <div class="p-5">
        <h2 class="text-base font-medium text-slate-100 group-hover:text-white transition line-clamp-2 leading-snug">
            <?php echo e($item['title']); ?>
        </h2>
        <?php if ($isProductType && !empty($item['model'])): ?>
        <p class="text-xs text-slate-400 mt-1.5 font-mono"><?php echo e($item['model']); ?></p>
        <?php endif; ?>
        <?php if ($isProductType && !empty($item['spec_cards'])) {
            require_once ROOT_PATH . '/includes/partials/product-spec-cards.php';
            echo renderProductSpecCards($item['spec_cards']);
        } ?>
        <?php if (config('show_price', '0') === '1' && $isProductType && !empty($item['price']) && $item['price'] > 0): ?>
        <div class="mt-3 pt-3 border-t border-slate-800/60 flex items-center justify-between">
            <span class="text-lg font-semibold bg-gradient-to-r from-indigo-400 to-purple-400 bg-clip-text text-transparent"><?php echo formatPrice($item['price']); ?></span>
            <svg aria-hidden="true" focusable="false" class="w-4 h-4 text-slate-400 group-hover:text-indigo-400 group-hover:translate-x-1 transition-all" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
        </div>
        <?php endif; ?>
    </div>
</a>
<?php if ($cardInquiryUrl !== '') { echo renderProductCardInquiry($item, $cardInquiryUrl) . '</div>'; } ?>
