<?php
/**
 * Minimal Theme - Page Hero
 *
 * Expected variables:
 * @var array $channel - Channel data with name, description, image
 * @var array $breadcrumbItems - Breadcrumb items array
 */
?>
<?php
if (isset($channel['show_hero']) && (int) $channel['show_hero'] === 0) return;
$ykPageHeroRenderedHeading = true;
// On a product category page the heading and the introduction belong to the category.
$heroName = (string) ($productCategory['name'] ?? $channel['name'] ?? '');
$heroDescription = isset($productCategory) ? (string) ($productCategory['description'] ?? '') : (string) ($channel['description'] ?? '');
?>
<section class="bg-white pt-6 md:pt-8 pb-12 md:pb-16">
    <div class="container mx-auto px-6 lg:px-8">
        <!-- Breadcrumb -->
        <?php if (empty($GLOBALS['ykBloxPageFrame']['page_breadcrumb_hidden'])): ?>
        <?php require __DIR__ . '/breadcrumb.php'; ?>
        <?php endif; ?>
        <!-- Title -->
        <div class="text-center">
            <h1 class="text-3xl md:text-4xl font-light text-gray-900 tracking-wide"><?php echo e($heroName); ?></h1>
            <?php if ($heroDescription !== ''): ?>
            <p class="text-gray-500 text-sm mt-4 max-w-xl mx-auto"><?php echo e($heroDescription); ?></p>
            <?php endif; ?>
            <div class="w-12 h-px bg-gray-900 mx-auto mt-6"></div>
        </div>
    </div>
</section>
