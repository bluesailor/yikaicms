<?php
/**
 * Aurora Theme - Advantage / Features Block
 *
 * The four entries, icons and texts come from the home settings (home_adv_N_*), in the displayed language.
 */
$advIcons = getAdvantageIcons();
$advIconDefaults = ['check-circle', 'academic-cap', 'briefcase', 'users'];
$advDescription = (string) configLang('home_advantage_desc', 'home_advantage_desc');
$bg = getBlockBg($block ?? [], '');
$_homeFieldAttr = isset($ykHomeFieldAttr) && is_callable($ykHomeFieldAttr)
    ? $ykHomeFieldAttr
    : static fn (string $field): string => '';
?>
<section class="py-24 relative <?php echo $bg['class']; ?>" <?php echo $bg['style']; ?>>
    <?php echo $bg['overlay']; ?>
    <div class="<?php echo $bg['container']; ?> <?php echo $bg['content']; ?> px-6 lg:px-8">
        <div class="text-center max-w-2xl mx-auto mb-16">
            <h2<?php echo $_homeFieldAttr('override_title'); ?> class="text-3xl md:text-4xl font-bold text-white tracking-tight">
                <?php echo e(configLang('home_advantage_title') ?: __('home_our_advantage')); ?>
            </h2>
            <?php echo homeTitleDeco(true, '', ''); ?>
            <?php if ($advDescription !== ''): ?>
            <p<?php echo $_homeFieldAttr('override_description'); ?> class="text-slate-300 mt-4 text-base leading-relaxed">
                <?php echo e($advDescription); ?>
            </p>
            <?php endif; ?>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
            <?php for ($i = 0; $i < 4; $i++):
                $n = $i + 1;
                $iconKey = (string) config("home_adv_{$n}_icon", $advIconDefaults[$i]);
                $iconData = BloxIcon::parse($iconKey, 'check-circle');
            ?>
            <div class="group relative p-7 rounded-2xl aurora-glass aurora-glass-hover transition">
                <!-- Icon -->
                <div<?php echo $_homeFieldAttr('advantage_items.' . $i . '.icon'); ?> class="w-12 h-12 rounded-xl bg-gradient-to-br from-indigo-500/20 to-purple-500/20 border border-indigo-500/30 flex items-center justify-center mb-5 group-hover:shadow-lg group-hover:shadow-indigo-500/20 transition">
                    <?php if ($iconData['library'] === 'bootstrap'): ?>
                    <i aria-hidden="true" class="<?php echo e(BloxIcon::classes($iconData['value'])); ?> text-2xl text-indigo-300"></i>
                    <?php else: ?>
                    <svg class="w-6 h-6 text-indigo-300" aria-hidden="true" focusable="false" fill="currentColor" viewBox="0 0 20 20"><?php echo $advIcons[$iconKey]['svg'] ?? $advIcons['check-circle']['svg']; ?></svg>
                    <?php endif; ?>
                </div>
                <h3<?php echo $_homeFieldAttr('advantage_items.' . $i . '.title'); ?> class="text-lg font-semibold text-slate-100 mb-2">
                    <?php echo e(configLang("home_adv_{$n}_title", "home_adv_{$n}_title")); ?>
                </h3>
                <p<?php echo $_homeFieldAttr('advantage_items.' . $i . '.description'); ?> class="text-sm text-slate-300 leading-relaxed">
                    <?php echo e(configLang("home_adv_{$n}_desc", "home_adv_{$n}_desc")); ?>
                </p>
                <!-- decorative corner -->
                <div aria-hidden="true" class="absolute -top-px -right-px w-20 h-20 bg-gradient-to-bl from-indigo-500/10 to-transparent rounded-tr-2xl rounded-bl-full opacity-0 group-hover:opacity-100 transition"></div>
            </div>
            <?php endfor; ?>
        </div>
    </div>
</section>
