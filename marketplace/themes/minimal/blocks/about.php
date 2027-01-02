<?php
/**
 * Minimal Theme - About Block
 * Variables: $aboutChannel
 */
$aboutLayout = config('home_about_layout', 'text_left');
// Title, copy, image, badge and button all come from one resolver, so every language shows its own text.
$about = HomeAboutContent::resolve($aboutChannel ?? null);
$aboutTitle = $about['override_title'];
$bg = getBlockBg($block ?? [], 'bg-white');
require_once dirname(__DIR__) . '/partials/block-tone.php';
$tone = minimalBlockTone($block ?? []);
?>
<section class="py-20 <?php echo $bg['class'] . $tone; ?>" <?php echo $bg['style']; ?>>
    <?php echo $bg['overlay']; ?>
    <div class="<?php echo $bg['container']; ?> <?php echo $bg['content']; ?> px-6 lg:px-8">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-16 items-center">
            <?php if ($aboutLayout === 'image_left'): ?>
            <!-- Image Left -->
            <figure>
                <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($about['override_image'], 'medium', '(min-width: 1024px) 480px, 100vw'); ?> alt="<?php echo e($aboutTitle); ?>" class="w-full h-auto">
                <?php if ($about['override_tag_title'] !== '' || $about['override_tag_description'] !== ''): ?>
                <figcaption class="mt-4 pt-4 border-t border-gray-300 text-sm text-gray-600">
                    <strong class="font-medium text-gray-900"><?php echo e($about['override_tag_title']); ?></strong>
                    <?php echo e($about['override_tag_description']); ?>
                </figcaption>
                <?php endif; ?>
            </figure>
            <div>
                <h2 class="text-2xl font-light text-gray-900 tracking-wide"><?php echo e($aboutTitle); ?></h2>
                <?php echo homeTitleDeco(false, '', '<div class="w-12 h-px bg-gray-900 mt-4"></div>'); ?>
                <p class="text-gray-600 leading-relaxed mt-8 text-base">
                    <?php echo e($about['override_content']); ?>
                </p>
                <?php if ($about['override_button_url'] !== ''): ?>
                <a href="<?php echo e(LocalizedUrl::siteLink($about['override_button_url'])); ?>" class="inline-block mt-8 text-sm tracking-wide text-gray-500 border-b border-gray-300 pb-1 hover:text-gray-900 hover:border-gray-900 transition">
                    <?php echo e($about['override_button_text']); ?> <span aria-hidden="true">&rarr;</span>
                </a>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <!-- Text Left (default) -->
            <div>
                <h2 class="text-2xl font-light text-gray-900 tracking-wide"><?php echo e($aboutTitle); ?></h2>
                <?php echo homeTitleDeco(false, '', '<div class="w-12 h-px bg-gray-900 mt-4"></div>'); ?>
                <p class="text-gray-600 leading-relaxed mt-8 text-base">
                    <?php echo e($about['override_content']); ?>
                </p>
                <?php if ($about['override_button_url'] !== ''): ?>
                <a href="<?php echo e(LocalizedUrl::siteLink($about['override_button_url'])); ?>" class="inline-block mt-8 text-sm tracking-wide text-gray-500 border-b border-gray-300 pb-1 hover:text-gray-900 hover:border-gray-900 transition">
                    <?php echo e($about['override_button_text']); ?> <span aria-hidden="true">&rarr;</span>
                </a>
                <?php endif; ?>
            </div>
            <figure>
                <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($about['override_image'], 'medium', '(min-width: 1024px) 480px, 100vw'); ?> alt="<?php echo e($aboutTitle); ?>" class="w-full h-auto">
                <?php if ($about['override_tag_title'] !== '' || $about['override_tag_description'] !== ''): ?>
                <figcaption class="mt-4 pt-4 border-t border-gray-300 text-sm text-gray-600">
                    <strong class="font-medium text-gray-900"><?php echo e($about['override_tag_title']); ?></strong>
                    <?php echo e($about['override_tag_description']); ?>
                </figcaption>
                <?php endif; ?>
            </figure>
            <?php endif; ?>
        </div>
    </div>
</section>
