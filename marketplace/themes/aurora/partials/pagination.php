<?php
/**
 * Aurora Theme - Pagination
 *
 * @var int      $page       - current page
 * @var int      $total      - number of items
 * @var int      $perPage    - items per page
 * @var int      $totalPages - number of pages
 * @var callable $pageUrl    - page number to address; keeps filters, sorting and language
 */
if (($total ?? 0) <= ($perPage ?? 1) || ($totalPages ?? 1) <= 1) return;
$start = max(1, min($page - 2, $totalPages - 4));
$end = min($totalPages, max($page + 2, 5));
$pageLink = 'aurora-pager__item border border-slate-700 text-slate-300 hover:text-white hover:border-slate-500 transition';
$pageGap = '<li aria-hidden="true" class="px-1 text-slate-400">…</li>';
?>
<nav aria-label="<?php echo e(__('blox_dynamic_pagination_label')); ?>" data-catalog-pagination class="flex justify-center mt-12">
    <ul class="flex flex-wrap items-center justify-center gap-1">
        <?php if ($page > 1): ?>
        <li><a href="<?php echo $pageUrl($page - 1); ?>" rel="prev" aria-label="<?php echo e(__('list_prev_page')); ?>" class="<?php echo $pageLink; ?>"><svg class="w-4 h-4" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg></a></li>
        <?php endif; ?>
        <?php if ($start > 1): ?>
        <li><a href="<?php echo $pageUrl(1); ?>" class="<?php echo $pageLink; ?>">1</a></li>
        <?php if ($start > 2) echo $pageGap; ?>
        <?php endif; ?>
        <?php for ($i = $start; $i <= $end; $i++): ?>
        <li><?php if ($i === $page): ?><span aria-current="page" class="aurora-pager__item font-medium text-white bg-gradient-to-r from-indigo-600 to-purple-600"><?php echo $i; ?></span><?php else: ?><a href="<?php echo $pageUrl($i); ?>" class="<?php echo $pageLink; ?>"><?php echo $i; ?></a><?php endif; ?></li>
        <?php endfor; ?>
        <?php if ($end < $totalPages): ?>
        <?php if ($end < $totalPages - 1) echo $pageGap; ?>
        <li><a href="<?php echo $pageUrl($totalPages); ?>" class="<?php echo $pageLink; ?>"><?php echo $totalPages; ?></a></li>
        <?php endif; ?>
        <?php if ($page < $totalPages): ?>
        <li><a href="<?php echo $pageUrl($page + 1); ?>" rel="next" aria-label="<?php echo e(__('list_next_page')); ?>" class="<?php echo $pageLink; ?>"><svg class="w-4 h-4" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg></a></li>
        <?php endif; ?>
    </ul>
</nav>
