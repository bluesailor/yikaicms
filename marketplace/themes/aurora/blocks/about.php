<?php
/**
 * Aurora Theme - About Block
 * Variables: $aboutChannel
 */
// Title, copy, image, badge and button all come from one resolver, so every language shows its own text.
$about = HomeAboutContent::resolve($aboutChannel ?? null);
$aboutImageFirst = (string) config('home_about_layout', 'text_left') === 'image_left';
?>
<section class="py-24 relative">
    <div class="container mx-auto px-6 lg:px-8 relative">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-16 items-center">
            <?php ob_start(); ?>
            <div>
                <?php if ($about['override_tag_title'] !== '' || $about['override_tag_description'] !== ''): ?>
                <p class="inline-flex flex-wrap items-center gap-2 px-3 py-1 rounded-full text-xs font-medium text-indigo-300 bg-indigo-500/10 border border-indigo-500/20 mb-5">
                    <?php echo e(trim($about['override_tag_title'] . ' ' . $about['override_tag_description'])); ?>
                </p>
                <?php endif; ?>
                <h2 class="text-3xl md:text-4xl font-bold text-white tracking-tight leading-tight"><?php echo e($about['override_title']); ?></h2>
                <?php echo homeTitleDeco(true, '', ''); ?>
                <p class="text-slate-300 leading-relaxed mt-6 text-base"><?php echo nl2br(e($about['override_content'])); ?></p>
                <?php if ($about['override_button_url'] !== ''): ?>
                <a href="<?php echo e(LocalizedUrl::siteLink($about['override_button_url'])); ?>"
                   class="group inline-flex min-h-11 items-center gap-2 mt-8 px-5 py-2.5 rounded-lg border border-slate-700 text-slate-200 text-sm hover:text-white hover:border-slate-500 hover:bg-white/5 transition">
                    <?php echo e($about['override_button_text']); ?>
                    <svg aria-hidden="true" focusable="false" class="w-4 h-4 transition-transform group-hover:translate-x-1" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                </a>
                <?php endif; ?>
            </div>
            <?php $aboutText = (string) ob_get_clean(); ?>
            <?php if (!$aboutImageFirst) echo $aboutText; ?>
            <div class="relative">
                <div aria-hidden="true" class="absolute -inset-4 bg-gradient-to-r from-indigo-500/20 to-purple-500/20 rounded-2xl blur-2xl"></div>
                <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($about['override_image'], 'medium', '(min-width: 1280px) 560px, (min-width: 1024px) 50vw, 100vw'); ?> alt="<?php echo e($about['override_title']); ?>"
                     class="relative w-full h-auto rounded-2xl border border-slate-800 shadow-2xl shadow-black/50">
            </div>
            <?php if ($aboutImageFirst) echo $aboutText; ?>
        </div>
    </div>
</section>
