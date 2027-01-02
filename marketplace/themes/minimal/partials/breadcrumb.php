<?php
/**
 * Minimal 主题 — 面包屑（极细一行 / 分隔，全灰阶）
 *
 *   @var array  $breadcrumbItems  [['name'=>...,'url'=>...]...]
 *   @var string $style            'light' (image bg) | 'default' (light bg)
 */
$style = $style ?? 'default';
$muted = $style === 'light' ? 'text-gray-300' : 'text-gray-400';
$hover = $style === 'light' ? 'hover:text-white' : 'hover:text-gray-900';
$cur   = $style === 'light' ? 'text-white' : 'text-gray-900';
echo breadcrumbJsonLd($breadcrumbItems ?? []);
?>
<nav aria-label="<?php echo e(__('breadcrumb_nav')); ?>" class="text-xs <?php echo $muted; ?> tracking-wide mb-6">
    <ol class="flex flex-wrap items-center gap-y-1">
        <li><a href="<?php echo e(langUrl('/')); ?>" class="<?php echo $hover; ?> transition"><?php echo __('breadcrumb_home'); ?></a></li>
        <?php foreach (($breadcrumbItems ?? []) as $i => $item): ?>
        <li class="flex items-center min-w-0">
            <span class="mx-2 opacity-50" aria-hidden="true">/</span>
            <?php if ($i === count($breadcrumbItems) - 1): ?>
            <span aria-current="page" class="<?php echo $cur; ?> truncate max-w-[60vw]"><?php echo e($item['name']); ?></span>
            <?php else: ?>
            <a href="<?php echo e($item['url']); ?>" class="<?php echo $hover; ?> transition truncate max-w-[40vw]"><?php echo e($item['name']); ?></a>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ol>
</nav>
