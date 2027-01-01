<?php
/**
 * Pagination partial
 *
 * Expected variables:
 * @var int $page - Current page number
 * @var int $total - Total number of items
 * @var int $perPage - Items per page
 * @var int $totalPages - Total number of pages (pre-calculated)
 * @var callable $pageUrl - Function that takes page number and returns URL string
 */
?>
<?php if ($total > $perPage): ?>
<?php
// 1.0.10: a labelled <nav> with aria-current, 44px targets, and the first and last page always one tap away.
$pagerStart = max(1, $page - 2);
$pagerEnd = min($totalPages, $page + 2);
$pagerLink = 'inline-flex items-center justify-center min-h-11 yk-default-pager__item px-3 border border-gray-300 rounded bg-white text-gray-700 hover:bg-gray-100 transition';
?>
<nav class="yk-default-pager mt-8 flex flex-wrap items-center justify-center gap-2" aria-label="<?php echo e(__('blox_dynamic_pagination_label')); ?>" data-catalog-pagination>
    <?php if ($page > 1): ?>
    <a href="<?php echo e($pageUrl($page - 1)); ?>" rel="prev" class="<?php echo $pagerLink; ?>"><?php echo __('list_prev_page'); ?></a>
    <?php endif; ?>
    <?php if ($pagerStart > 1): ?>
    <a href="<?php echo e($pageUrl(1)); ?>" class="<?php echo $pagerLink; ?>">1</a>
    <?php if ($pagerStart > 2): ?><span class="px-1 text-gray-500" aria-hidden="true">&hellip;</span><?php endif; ?>
    <?php endif; ?>
    <?php for ($i = $pagerStart; $i <= $pagerEnd; $i++): ?>
    <?php if ($i === (int) $page): ?>
    <span class="inline-flex items-center justify-center min-h-11 yk-default-pager__item px-3 border rounded bg-primary text-white border-primary font-medium" aria-current="page"><?php echo $i; ?></span>
    <?php else: ?>
    <a href="<?php echo e($pageUrl($i)); ?>" class="<?php echo $pagerLink; ?>"><?php echo $i; ?></a>
    <?php endif; ?>
    <?php endfor; ?>
    <?php if ($pagerEnd < $totalPages): ?>
    <?php if ($pagerEnd < $totalPages - 1): ?><span class="px-1 text-gray-500" aria-hidden="true">&hellip;</span><?php endif; ?>
    <a href="<?php echo e($pageUrl($totalPages)); ?>" class="<?php echo $pagerLink; ?>"><?php echo $totalPages; ?></a>
    <?php endif; ?>
    <?php if ($page < $totalPages): ?>
    <a href="<?php echo e($pageUrl($page + 1)); ?>" rel="next" class="<?php echo $pagerLink; ?>"><?php echo __('list_next_page'); ?></a>
    <?php endif; ?>
</nav>
<?php endif; ?>
