<?php
declare(strict_types=1);
/**
 * Business 主题 - 关于我们（交替配色，左图右文）
 */
// Title, copy, image, badge and button all come from one resolver, so every language shows its own text.
$about = HomeAboutContent::resolve($aboutChannel ?? null);
$aboutTitle = $about['override_title'];
require_once dirname(__DIR__) . '/partials/home-surface.php';
$surface = businessHomeSurface($block ?? []);
?>
<section class="py-20 business-surface" <?= $surface['attributes'] ?> <?= $surface['style'] ?>>
    <?= $surface['overlay'] ?>
    <div class="<?= e($surface['container'] . ' ' . $surface['content']) ?>">
        <div class="text-center mb-12" data-animate="fade-up">
            <h2 class="text-3xl font-bold business-title mb-4"><?php echo e($aboutTitle); ?></h2>
            <?php echo homeTitleDeco(false, '', '<span class="business-divider" aria-hidden="true"></span>'); ?>
        </div>
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-12 items-center">
            <div class="relative" data-animate="fade-right">
                <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($about['override_image'], 'medium', '(min-width: 1280px) 600px, (min-width: 1024px) 50vw, 100vw'); ?> alt="<?php echo e($aboutTitle); ?>" class="rounded-lg shadow-lg w-full h-auto">
                <?php if ($about['override_tag_title'] !== '' || $about['override_tag_description'] !== ''): ?>
                <div class="business-about-badge">
                    <?php if ($about['override_tag_title'] !== ''): ?><strong class="block text-lg"><?php echo e($about['override_tag_title']); ?></strong><?php endif; ?>
                    <?php if ($about['override_tag_description'] !== ''): ?><span class="block text-sm"><?php echo e($about['override_tag_description']); ?></span><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <div data-animate="fade-left">
                <p class="business-copy leading-relaxed mb-8 text-base"><?php echo e($about['override_content']); ?></p>
                <?php if ($aboutChannel): ?>
                <a href="<?php echo e(LocalizedUrl::siteLink($about['override_button_url'])); ?>" class="inline-block bg-primary hover:bg-secondary text-white px-6 py-3 rounded-full transition font-medium">
                    <?php echo e($about['override_button_text']); ?> &raquo;
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
