<?php
/**
 * Minimal 主题 — 案例卡片
 *
 * 大图 + 极简标注，hover 时图片轻微淡出，无叠层无标签。
 *
 *   @var array $item  ['title','cover','summary']
 */
?>
<a href="<?php echo contentUrl($item); ?>" class="group block">
    <div class="aspect-[4/3] overflow-hidden bg-gray-50">
        <?php if (!empty($item['cover'])): ?>
        <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1280px) 300px, (min-width: 1024px) 25vw, (min-width: 768px) 33vw, (min-width: 640px) 50vw, 100vw'); ?>
             alt="<?php echo e($item['title']); ?>"
             class="w-full h-full object-cover transition duration-700
                    group-hover:opacity-80 group-hover:scale-[1.02]">
        <?php else: ?>
        <div class="w-full h-full flex items-center justify-center text-gray-300 text-xs tracking-widest uppercase">
            <?php echo __('admin_no_image'); ?>
        </div>
        <?php endif; ?>
    </div>
    <div class="mt-4 flex items-baseline gap-3">
        <h2 class="text-sm text-gray-700 group-hover:text-gray-900 transition line-clamp-2 flex-1">
            <?php echo e($item['title']); ?>
        </h2>
        <span aria-hidden="true" class="text-gray-500">&rarr;</span>
    </div>
    <?php if (!empty($item['summary'])): ?>
    <p class="mt-2 text-xs text-gray-500 line-clamp-2 leading-relaxed"><?php echo e($item['summary']); ?></p>
    <?php endif; ?>
</a>
