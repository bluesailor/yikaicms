<?php
/**
 * Aurora Theme - Page Hero (inner page header)
 *
 * @var array  $channel         - current channel
 * @var ?array $productCategory - current product category, when there is one
 * @var array  $breadcrumbItems - [{name, url}]
 */
if (isset($channel['show_hero']) && (int) $channel['show_hero'] === 0) return;
// The page then leaves out its own h1 (article pages showed two before).
$ykPageHeroRenderedHeading = true;
$_heroTitle = (string) ($productCategory['name'] ?? $channel['name'] ?? '');
$_heroDesc = isset($productCategory) ? (string) ($productCategory['description'] ?? '') : (string) ($channel['description'] ?? '');
// The channel's own picture, its parent's or the site default, as chosen in the admin.
$_heroStyle = PageHeroStyleResolver::resolve($channel);
$_heroBg = UrlPolicy::image($_heroStyle['background']);
$_heroCentered = ($_heroStyle['options']['alignment'] ?? '') === 'center';
?>
<section class="relative overflow-hidden border-b border-slate-800/60">
    <?php if ($_heroBg !== ''): ?>
    <div class="absolute inset-0" aria-hidden="true">
        <img <?php echo responsiveImageAttributes($_heroBg, 'large', '100vw'); ?> alt="" class="w-full h-full object-cover opacity-20" decoding="async">
        <div class="absolute inset-0 bg-gradient-to-b from-slate-950/60 via-slate-950/80 to-slate-950"></div>
    </div>
    <?php endif; ?>

    <!-- Glow -->
    <div aria-hidden="true" class="absolute top-0 left-1/4 w-96 h-64 bg-indigo-500/15 rounded-full blur-3xl"></div>
    <div aria-hidden="true" class="absolute top-0 right-1/4 w-96 h-64 bg-purple-500/15 rounded-full blur-3xl"></div>

    <div class="container mx-auto px-6 lg:px-8 relative pt-6 pb-16">
        <?php if (empty($GLOBALS['ykBloxPageFrame']['page_breadcrumb_hidden'])): ?>
        <?php $style = 'light'; require theme_path('partials/breadcrumb.php'); ?>
        <?php endif; ?>
        <div class="max-w-3xl pt-8 <?php echo $_heroCentered ? 'mx-auto text-center' : ''; ?>">
            <h1 class="text-4xl md:text-5xl font-bold text-white tracking-tight leading-tight"><?php echo e($_heroTitle); ?></h1>
            <?php if ($_heroDesc !== ''): ?>
            <p class="mt-5 text-base md:text-lg text-slate-300 leading-relaxed"><?php echo e($_heroDesc); ?></p>
            <?php endif; ?>
        </div>
    </div>
</section>
