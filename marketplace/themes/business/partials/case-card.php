<?php
/**
 * Business 主题 — 案例卡片（深色叠层 hover 揭示）
 *
 *   @var array $item  ['title','cover','summary']
 */
?>
<a href="<?php echo contentUrl($item); ?>"
   class="group block relative bg-slate-900 border border-slate-200 overflow-hidden
          hover:border-primary transition">
    <div class="aspect-[4/3] overflow-hidden">
        <?php if (!empty($item['cover'])): ?>
        <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1280px) 300px, (min-width: 1024px) 25vw, (min-width: 768px) 33vw, (min-width: 640px) 50vw, 100vw'); ?>
             alt="<?php echo e($item['title']); ?>"
             class="w-full h-full object-cover transition duration-700 group-hover:scale-110 group-hover:opacity-40">
        <?php else: ?>
        <div class="w-full h-full bg-slate-800 flex items-center justify-center text-slate-300 text-sm">
            <?php echo __('admin_no_image'); ?>
        </div>
        <?php endif; ?>

        <!-- 悬停叠层：底部蓝色滑入条 -->
        <div aria-hidden="true"
             class="absolute inset-x-0 bottom-0 h-1 bg-primary
                    scale-x-0 group-hover:scale-x-100 origin-left transition duration-500"></div>

        <!-- Hover cue -->
        <div aria-hidden="true" class="absolute top-0 right-0 bg-slate-900/85 text-white text-xs font-bold uppercase tracking-widest px-3 py-1.5
                    opacity-0 group-hover:opacity-100 transition duration-300">
            <?php echo e(__('learn_more')); ?> &rarr;
        </div>
    </div>

    <div class="px-5 py-4 bg-white">
        <h2 class="font-bold text-slate-900 group-hover:text-primary transition line-clamp-2 leading-snug">
            <?php echo e($item['title']); ?>
        </h2>
        <?php if (!empty($item['summary'])): ?>
        <p class="mt-1.5 text-xs text-slate-600 line-clamp-2">
            <?php echo e($item['summary']); ?>
        </p>
        <?php endif; ?>
    </div>
</a>
