<?php
/**
 * Business 主题 — 面包屑（>> 三角分隔，单色调，紧凑）
 *
 *   @var array  $breadcrumbItems  [['name'=>...,'url'=>...]...]
 *   @var string $style            'light' (image bg) | 'default' (dark slate bg)
 */
$style = $style ?? 'default';
$muted = $style === 'light' ? 'text-slate-200' : 'text-slate-600';
$hover = $style === 'light' ? 'hover:text-white' : 'hover:text-slate-900';
$current = $style === 'light' ? 'text-white' : 'text-slate-900';
echo breadcrumbJsonLd($breadcrumbItems ?? []);
?>
<nav aria-label="<?php echo e(__('breadcrumb_nav')); ?>" class="business-breadcrumb text-xs <?php echo $muted; ?> font-medium tracking-wide">
    <ol class="flex flex-wrap items-center gap-1">
        <li><a href="<?php echo e(langUrl('/')); ?>" class="<?php echo $hover; ?> uppercase"><?php echo __('breadcrumb_home'); ?></a></li>
        <?php foreach (($breadcrumbItems ?? []) as $i => $item): ?>
        <li class="flex items-center gap-1 min-w-0">
            <svg class="w-3 h-3 flex-shrink-0 opacity-60" aria-hidden="true" focusable="false" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd"/></svg>
            <?php if ($i === count($breadcrumbItems) - 1): ?>
            <span aria-current="page" class="<?php echo $current; ?> truncate max-w-[60vw]"><?php echo e($item['name']); ?></span>
            <?php else: ?>
            <a href="<?php echo e($item['url']); ?>" class="<?php echo $hover; ?> truncate max-w-[40vw]"><?php echo e($item['name']); ?></a>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ol>
</nav>
