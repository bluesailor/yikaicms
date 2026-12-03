<?php
/**
 * 首页区块：关于我们简介
 * 变量：$aboutChannel
 */
$aboutLayout = config('home_about_layout', 'text_left');
$aboutRatio = (string) config('home_about_ratio', '1_1');
$aboutBreakpoint = (string) config('home_about_breakpoint', 'lg') === 'md' ? 'md' : 'lg';
$aboutGridClasses = [
    'md' => [
        '5_7' => ['grid grid-cols-1 md:grid-cols-12 gap-10 md:gap-14 items-center', 'md:col-span-5', 'md:col-span-7'],
        '7_5' => ['grid grid-cols-1 md:grid-cols-12 gap-10 md:gap-14 items-center', 'md:col-span-7', 'md:col-span-5'],
        '1_2' => ['grid grid-cols-1 md:grid-cols-12 gap-10 md:gap-14 items-center', 'md:col-span-4', 'md:col-span-8'],
        '2_1' => ['grid grid-cols-1 md:grid-cols-12 gap-10 md:gap-14 items-center', 'md:col-span-8', 'md:col-span-4'],
        '1_1' => ['grid grid-cols-1 md:grid-cols-2 gap-10 md:gap-14 items-center', '', ''],
    ],
    'lg' => [
        '5_7' => ['grid grid-cols-1 lg:grid-cols-12 gap-10 lg:gap-14 items-center', 'lg:col-span-5', 'lg:col-span-7'],
        '7_5' => ['grid grid-cols-1 lg:grid-cols-12 gap-10 lg:gap-14 items-center', 'lg:col-span-7', 'lg:col-span-5'],
        '1_2' => ['grid grid-cols-1 lg:grid-cols-12 gap-10 lg:gap-14 items-center', 'lg:col-span-4', 'lg:col-span-8'],
        '2_1' => ['grid grid-cols-1 lg:grid-cols-12 gap-10 lg:gap-14 items-center', 'lg:col-span-8', 'lg:col-span-4'],
        '1_1' => ['grid grid-cols-1 lg:grid-cols-2 gap-10 lg:gap-14 items-center', '', ''],
    ],
];
[$aboutGridClass, $aboutTextSpanClass, $aboutImageSpanClass] =
    $aboutGridClasses[$aboutBreakpoint][$aboutRatio] ?? $aboutGridClasses[$aboutBreakpoint]['1_1'];
$aboutRatioSpans = match ($aboutRatio) {
    '5_7' => ['5/12', '7/12'],
    '7_5' => ['7/12', '5/12'],
    '1_2' => ['4/12', '8/12'],
    '2_1' => ['8/12', '4/12'],
    default => ['1/2', '1/2'],
};
$aboutRatioLabel = match ($aboutRatio) {
    '5_7' => '5:7',
    '7_5' => '7:5',
    '1_2' => '1:2',
    '2_1' => '2:1',
    default => '1:1',
};
$aboutIsImageLeft = $aboutLayout === 'image_left';
$aboutTextOrder = $aboutIsImageLeft ? 2 : 1;
$aboutImageOrder = $aboutIsImageLeft ? 1 : 2;
$aboutTextResponsiveClass = $aboutBreakpoint === 'md'
    ? ($aboutIsImageLeft ? 'order-2 md:border-l md:border-gray-200 md:pl-10' : 'order-1 md:pr-4')
    : ($aboutIsImageLeft ? 'order-2 lg:border-l lg:border-gray-200 lg:pl-10' : 'order-1 lg:pr-4');
$aboutImageResponsiveClass = $aboutBreakpoint === 'md'
    ? ($aboutIsImageLeft ? 'order-1 md:pr-4' : 'order-2 md:border-l md:border-gray-200 md:pl-10')
    : ($aboutIsImageLeft ? 'order-1 lg:pr-4' : 'order-2 lg:border-l lg:border-gray-200 lg:pl-10');
$aboutTextClass = trim(implode(' ', array_filter([
    $aboutTextSpanClass,
    $aboutTextResponsiveClass,
    $aboutBreakpoint === 'md' ? 'py-4 md:py-8' : 'py-4 lg:py-8',
])));
$aboutImageClass = trim(implode(' ', array_filter([
    $aboutImageSpanClass,
    $aboutImageResponsiveClass,
])));
$aboutEditMode = !empty($ykHomeEdit);
$aboutEditPath = $aboutEditMode ? trim((string) ($ykHomePath ?? '')) : '';
$aboutColumnPathAttr = $aboutEditPath !== ''
    ? ' data-yk-home-path="' . e($aboutEditPath) . '"'
    : '';
$aboutBreakpointLabel = __($aboutBreakpoint === 'md' ? 'blox_bp_tablet_two' : 'blox_bp_tablet_one');
$aboutGridEditAttr = $aboutEditMode
    ? ' data-yk-home-columns="2" data-yk-home-breakpoint="' . e($aboutBreakpoint) . '" data-yk-home-layout-label="' . e(__('blox_home_about_two_columns') . ' · ' . $aboutRatioLabel . ' · ' . $aboutBreakpointLabel) . '"'
    : '';
$aboutTextEditAttr = $aboutEditMode
    ? ' data-yk-home-column="text" data-yk-home-column-label="' . e($aboutTextOrder . ' · ' . __('blox_home_about_text_column') . ' · ' . $aboutRatioSpans[0]) . '"' . $aboutColumnPathAttr
    : '';
$aboutImageEditAttr = $aboutEditMode
    ? ' data-yk-home-column="image" data-yk-home-column-label="' . e($aboutImageOrder . ' · ' . __('blox_home_about_image_column') . ' · ' . $aboutRatioSpans[1]) . '"' . $aboutColumnPathAttr
    : '';
$aboutContent = HomeAboutContent::resolve($aboutChannel ?? null);
$aboutImage = $aboutContent['override_image'];
$aboutImageWidth = match ($aboutRatio) {
    '5_7' => '58vw',
    '7_5' => '42vw',
    '1_2' => '67vw',
    '2_1' => '33vw',
    default => '50vw',
};
$aboutImageSizes = '(min-width: ' . ($aboutBreakpoint === 'md' ? '768px' : '1024px') . ') '
    . $aboutImageWidth . ', 100vw';
$aboutTagTitle = $aboutContent['override_tag_title'];
$aboutTagDesc = $aboutContent['override_tag_description'];
$aboutTitle = $aboutContent['override_title'];
$bg = getBlockBg($block ?? [], '@auto');
?>
<section class="blk <?php echo $bg['class']; ?>" <?php echo $bg['style']; ?>>
    <?php echo $bg['overlay']; ?>
    <div class="<?php echo $bg['container']; ?> <?php echo $bg['content']; ?>">
        <div class="<?php echo e($aboutGridClass); ?>"<?php echo $aboutGridEditAttr; ?>>
            <div class="<?php echo e($aboutTextClass); ?>"<?php echo $aboutTextEditAttr; ?> data-animate="<?php echo $aboutIsImageLeft ? 'fade-left' : 'fade-right'; ?>">
                <div class="yk-about-heading w-fit max-w-full">
                    <h2 class="blk-title mb-2"><?php echo e($aboutTitle); ?></h2>
                    <?php echo homeTitleDeco(false); ?>
                </div>
                <p class="text-gray-600 text-lg leading-relaxed mb-6 mt-6">
                    <?php echo e($aboutContent['override_content']); ?>
                </p>
                <?php if ($aboutChannel): ?>
                <a href="<?php echo e(LocalizedUrl::siteLink($aboutContent['override_button_url'])); ?>" class="yk-about-more inline-flex items-center gap-3 border border-gray-300 bg-gray-50 text-gray-800 hover:bg-gray-100 hover:border-gray-400 px-5 py-3 rounded-md transition-colors focus-visible:outline-2 focus-visible:outline-offset-4">
                    <?php echo e($aboutContent['override_button_text']); ?> <i class="<?php echo e(BloxIcon::classes('arrow-right', 'arrow-right')); ?>" aria-hidden="true"></i>
                </a>
                <?php endif; ?>
            </div>
            <div class="<?php echo e($aboutImageClass); ?>"<?php echo $aboutImageEditAttr; ?> data-animate="<?php echo $aboutIsImageLeft ? 'fade-right' : 'fade-left'; ?>">
                <div class="relative overflow-hidden rounded-lg bg-gray-100 shadow-sm aspect-[4/3]">
                    <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($aboutImage, 'medium', $aboutImageSizes); ?> alt="<?php echo __('home_about_title'); ?>" class="u-img w-full h-full object-cover">
                    <?php if ($aboutTagTitle || $aboutTagDesc): ?>
                    <?php
                    $aboutTagBackground = AbstractElement::cssColor(config('home_about_tag_background', '')) ?: 'rgba(239,246,255,0.94)';
                    $aboutTagColor = AbstractElement::cssColor(config('home_about_tag_color', '')) ?: '#1e3a8a';
                    ?>
                    <?php // yk-default-about-badge 提供柔和描边/阴影与换行；可配置的底色与文字色走内联样式优先 ?>
                    <div class="yk-default-about-badge absolute bottom-4 left-4 px-4 py-3 rounded-lg" style="background-color:<?php echo e($aboutTagBackground); ?>;color:<?php echo e($aboutTagColor); ?>">
                        <?php if ($aboutTagTitle): ?>
                        <div class="font-bold text-lg"><?php echo e($aboutTagTitle); ?></div>
                        <?php endif; ?>
                        <?php if ($aboutTagDesc): ?>
                        <div class="text-sm"><?php echo e($aboutTagDesc); ?></div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</section>
