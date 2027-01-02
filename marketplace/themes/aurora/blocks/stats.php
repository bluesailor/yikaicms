<?php
/**
 * Aurora Theme - Stats Block
 *
 * Shows the figures entered under the home settings (home_stat_N_*) and nothing else: an empty figure is left out.
 */
$items = [];
foreach (range(1, 4) as $n) {
    $number = trim((string) config("home_stat_{$n}_num", ''));
    if ($number === '' && empty($ykHomeEdit)) continue;
    $items[$n - 1] = ['number' => $number, 'label' => (string) configLang("home_stat_{$n}_text", "home_stat_{$n}_text")];
}
if ($items === []) return;
$bg = getBlockBg($block ?? [], '');
$counterAttr = '';
if ((string) config('home_stat_counter_enabled', '1') !== '0') {
    BloxAssetCollector::addScript('/assets/js/yikay-counter.js');
    $counterAttr = ' data-blox-counter="' . e(json_encode([
        'enabled' => true,
        'start' => max(0, (int) config('home_stat_counter_start', 0)),
        'duration' => max(0, (int) config('home_stat_counter_duration', 0)),
    ], JSON_THROW_ON_ERROR)) . '"';
}
$_homeFieldAttr = isset($ykHomeFieldAttr) && is_callable($ykHomeFieldAttr)
    ? $ykHomeFieldAttr
    : static fn (string $field): string => '';
?>
<section class="py-20 relative overflow-hidden <?php echo $bg['class']; ?>" <?php echo $bg['style']; ?>>
    <?php echo $bg['overlay']; ?>
    <!-- 渐变分隔条 -->
    <div aria-hidden="true" class="absolute inset-x-0 top-0 h-px bg-gradient-to-r from-transparent via-indigo-500/50 to-transparent"></div>
    <div aria-hidden="true" class="absolute inset-x-0 bottom-0 h-px bg-gradient-to-r from-transparent via-purple-500/50 to-transparent"></div>

    <!-- 背景光斑 -->
    <div aria-hidden="true" class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 w-[800px] h-[400px] bg-gradient-radial from-indigo-500/10 to-transparent blur-3xl pointer-events-none"></div>

    <div class="container mx-auto px-6 lg:px-8 relative">
        <div class="grid grid-cols-2 md:grid-cols-4 gap-8" data-stagger<?php echo $counterAttr; ?>>
            <?php foreach ($items as $index => $stat): ?>
            <div class="text-center group">
                <div<?php echo $_homeFieldAttr('stats_items.' . $index . '.number'); ?> class="text-4xl md:text-5xl font-bold tracking-tight">
                    <span class="stat-number bg-gradient-to-br from-indigo-300 via-purple-300 to-pink-300 bg-clip-text text-transparent" data-count="<?php echo e($stat['number']); ?>"><?php echo e($stat['number']); ?></span>
                </div>
                <div<?php echo $_homeFieldAttr('stats_items.' . $index . '.label'); ?> class="mt-2 text-sm text-slate-300 tracking-wide">
                    <?php echo e($stat['label']); ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
