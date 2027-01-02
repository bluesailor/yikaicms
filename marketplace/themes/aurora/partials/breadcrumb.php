<?php
/**
 * Aurora Theme - Breadcrumb
 *
 * @var array  $breadcrumbItems - [{name, url}] from the page
 * @var string $style           - 'light' | 'default'; Aurora is dark in both cases
 */
if (empty($breadcrumbItems)) return;
echo breadcrumbJsonLd($breadcrumbItems);
?>
<nav aria-label="<?php echo e(__('breadcrumb_nav')); ?>" class="aurora-breadcrumb mb-6">
    <ol class="flex flex-wrap items-center gap-2 text-xs text-slate-400">
        <li><a href="<?php echo e(langUrl('/')); ?>" class="hover:text-indigo-300 transition"><?php echo __('breadcrumb_home'); ?></a></li>
        <?php foreach ($breadcrumbItems as $i => $crumb): ?>
        <li class="flex items-center gap-2 min-w-0">
            <svg class="w-3 h-3 flex-shrink-0 opacity-60" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
            <?php if ($i === count($breadcrumbItems) - 1 || empty($crumb['url'])): ?>
            <span<?php echo $i === count($breadcrumbItems) - 1 ? ' aria-current="page"' : ''; ?> class="text-slate-200 truncate max-w-[60vw]"><?php echo e($crumb['name']); ?></span>
            <?php else: ?>
            <a href="<?php echo e($crumb['url']); ?>" class="hover:text-indigo-300 transition truncate max-w-[40vw]"><?php echo e($crumb['name']); ?></a>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ol>
</nav>
