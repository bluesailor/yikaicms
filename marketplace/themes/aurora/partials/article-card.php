<?php
/**
 * Aurora Theme - Article Card
 *
 * @var array $item - title, cover, summary, publish_time, created_at, channel_name
 * @var ?array $listOpts - 栏目「列表显示元素」配置（channelListOptions()），null = 全显示
 */
$__lo = $listOpts ?? null;
$cardTime = (int) (($item['publish_time'] ?? 0) ?: ($item['created_at'] ?? 0));
$cardSummary = (string) ($item['summary'] ?? '') ?: cutStr(strip_tags((string) ($item['content'] ?? '')), 120);
?>
<a href="<?php echo e($item['url'] ?? contentUrl($item)); ?>"
   class="group relative aurora-article rounded-xl overflow-hidden aurora-glass aurora-glass-hover transition">
    <div aria-hidden="true" class="absolute -inset-px rounded-xl bg-gradient-to-r from-indigo-500/0 via-purple-500/0 to-pink-500/0 group-hover:from-indigo-500/30 group-hover:to-purple-500/30 transition-all duration-500 opacity-0 group-hover:opacity-100 -z-10 blur-md"></div>

    <?php if (listShowEl($__lo, 'cover') && !empty($item['cover'])): ?>
    <div class="aurora-article-media overflow-hidden bg-slate-900">
        <img loading="lazy" decoding="async" <?php echo responsiveImageAttributes($item['cover'], 'medium', '(min-width: 1024px) 60vw, 100vw'); ?> alt="<?php echo e($item['title']); ?>"
             class="w-full h-full object-cover transition duration-500 group-hover:scale-105 opacity-90 group-hover:opacity-100">
    </div>
    <?php endif; ?>

    <div class="p-6 min-w-0">
        <?php if (listShowEl($__lo, 'channel') && !empty($item['channel_name'])): ?>
        <div class="inline-flex items-center px-2 py-0.5 rounded-md text-xs font-medium text-indigo-300 bg-indigo-500/10 border border-indigo-500/20 mb-3">
            <?php echo e($item['channel_name']); ?>
        </div>
        <?php endif; ?>
        <h2 class="text-lg font-semibold text-slate-100 group-hover:text-white transition line-clamp-2 leading-snug">
            <?php if (!empty($item['is_top'])): ?><span class="aurora-badge aurora-badge--pick me-1"><?php echo e(__('article_top')); ?></span><?php endif; ?>
            <?php echo e($item['title']); ?>
        </h2>
        <?php if (listShowEl($__lo, 'summary') && $cardSummary !== ''): ?>
        <p class="mt-3 text-sm text-slate-400 leading-relaxed line-clamp-3">
            <?php echo e($cardSummary); ?>
        </p>
        <?php endif; ?>
        <div class="mt-5 flex items-center justify-between pt-4 border-t border-slate-800/60">
            <?php if (listShowEl($__lo, 'date') && $cardTime > 0): ?>
            <time datetime="<?php echo date('Y-m-d', $cardTime); ?>" class="text-xs text-slate-400"><?php echo e(displayDate($cardTime)); ?></time>
            <?php else: ?>
            <span></span>
            <?php endif; ?>
            <span class="inline-flex items-center gap-1 text-xs text-slate-400 group-hover:text-indigo-300 transition">
                <?php echo __('read_more'); ?>
                <svg aria-hidden="true" focusable="false" class="w-3.5 h-3.5 transition-transform group-hover:translate-x-1" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
            </span>
        </div>
    </div>
</a>
