<?php
/**
 * 首页区块：CTA行动号召
 */
$bg = getBlockBg($block ?? [], 'bg-primary text-white');
$_homeFieldAttr = isset($ykHomeFieldAttr) && is_callable($ykHomeFieldAttr)
    ? $ykHomeFieldAttr
    : static fn (string $field): string => '';
?>
<section class="blk <?php echo $bg['class']; ?>" <?php echo $bg['style']; ?>>
    <?php echo $bg['overlay']; ?>
    <div class="<?php echo $bg['container']; ?> text-center <?php echo $bg['content']; ?>" data-animate="fade-up">
        <h2<?php echo $_homeFieldAttr('override_title'); ?> class="blk-title blk-title--light mb-2"><?php echo e(configLang('home_cta_title', 'home_cta_title')); ?></h2>
        <?php echo homeTitleDeco(true); ?>
        <p<?php echo $_homeFieldAttr('override_description'); ?> class="text-xl mb-8 mt-4"><?php echo e(configLang('home_cta_desc', 'home_cta_desc')); ?></p>
        <div class="flex flex-wrap justify-center gap-4">
            <a<?php echo $_homeFieldAttr('override_button_text'); ?> href="<?php echo e(LocalizedUrl::siteLink(safeUrl((string) config('home_cta_link', '')) ?: '/contact.html')); ?>" class="btn-inquiry px-8 py-3 rounded-full font-bold shadow-lg transition">
                <?php echo e(config('home_cta_button', '') ?: __('detail_consult')); ?>
            </a>
            <?php if ($phone = configRawLang('contact_phone')): ?>
            <a<?php echo $_homeFieldAttr('override_call_text'); ?> href="tel:<?php echo e(preg_replace('/[^0-9+]/', '', (string) $phone)); ?>" class="border-2 border-white text-white hover:bg-white hover:text-primary px-8 py-3 rounded-full font-bold transition">
                <?php echo e(config('home_cta_call_button', '') ?: __('detail_call')); ?>
            </a>
            <?php endif; ?>
        </div>
    </div>
</section>
