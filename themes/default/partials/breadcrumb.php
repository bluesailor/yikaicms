<?php
/**
 * Breadcrumb navigation partial
 *
 * Expected variables:
 * @var array $breadcrumbItems - Array of ['name' => ..., 'url' => ...]
 * @var string $style - Optional: 'light' for image bg (gray-300 text), 'default' for gradient bg (gray-400 text)
 */
$style = $style ?? 'default';
$compact = $style === 'compact';
$darkText = $compact || $style === 'dark';
$textColor = $darkText ? 'text-gray-600' : ($style === 'light' ? 'text-gray-200' : 'text-gray-300');
$linkHover = $darkText ? 'hover:text-gray-900' : 'hover:text-white';
echo breadcrumbJsonLd($breadcrumbItems ?? []);
if ($compact):
?>
<nav class="yk-breadcrumb-nav" aria-label="<?= e(__('breadcrumb_nav')) ?>">
    <ol>
        <li><a href="<?= e(langUrl('/')) ?>" aria-label="<?= e(__('breadcrumb_home')) ?>"><i class="ti ti-home" aria-hidden="true"></i></a></li>
        <?php foreach (($breadcrumbItems ?? []) as $i => $item): ?>
        <li>
            <i class="ti ti-chevron-right yk-breadcrumb-separator" aria-hidden="true"></i>
            <?php if ($i === count($breadcrumbItems) - 1): ?>
            <span aria-current="page"><?= e($item['name']) ?></span>
            <?php else: ?>
            <a href="<?= e($item['url']) ?>"><?= e($item['name']) ?></a>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ol>
</nav>
<?php return; endif; ?>
<nav class="yk-default-breadcrumb text-sm <?php echo $textColor; ?> mb-6" aria-label="<?php echo e(__('breadcrumb_nav')); ?>">
    <ol class="flex flex-wrap items-center gap-2">
        <li><a href="<?php echo e(langUrl('/')); ?>" class="<?php echo $linkHover; ?>"><?php echo __('breadcrumb_home'); ?></a></li>
        <?php foreach (($breadcrumbItems ?? []) as $i => $item): ?>
        <li class="flex items-center gap-2 min-w-0">
            <span aria-hidden="true">/</span>
            <?php if ($i === count($breadcrumbItems) - 1): ?>
            <span class="<?php echo $darkText ? 'text-gray-900' : 'text-white'; ?>" aria-current="page"><?php echo e($item['name']); ?></span>
            <?php else: ?>
            <a href="<?php echo e($item['url']); ?>" class="<?php echo $linkHover; ?>"><?php echo e($item['name']); ?></a>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ol>
</nav>
