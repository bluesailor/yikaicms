<?php
/**
 * Aurora Theme - Job Card
 *
 * @var array $item - title, job_type, education, experience, headcount, location, salary, publish_time
 */
$jobTags = array_filter([
    !empty($item['job_type']) ? JobModel::fieldLabel('job_type', (string) $item['job_type']) : '',
    !empty($item['education']) ? JobModel::fieldLabel('education', (string) $item['education']) : '',
    !empty($item['experience']) ? JobModel::fieldLabel('experience', (string) $item['experience']) : '',
    !empty($item['headcount']) ? __('job_hire_count', ['count' => (int) $item['headcount']]) : '',
]);
$jobTime = (int) (($item['publish_time'] ?? 0) ?: ($item['created_at'] ?? 0));
?>
<a href="<?php echo jobUrl($item); ?>" class="group block rounded-xl p-6 aurora-glass aurora-glass-hover transition">
    <div class="flex flex-wrap gap-4 items-start justify-between">
        <h2 class="text-lg font-semibold text-slate-100 group-hover:text-white transition"><?php echo e($item['title']); ?></h2>
        <?php if (!empty($item['salary'])): ?>
        <div class="text-lg font-semibold text-indigo-300"><?php echo e($item['salary']); ?></div>
        <?php endif; ?>
    </div>
    <?php if ($jobTags): ?>
    <ul class="mt-3 flex flex-wrap gap-2">
        <?php foreach ($jobTags as $jobTag): ?><li class="aurora-badge aurora-badge--pick"><?php echo e($jobTag); ?></li><?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <div class="mt-4 flex flex-wrap items-center gap-x-6 gap-y-2 text-sm text-slate-400">
        <?php if (!empty($item['location'])): ?><span><?php echo e($item['location']); ?></span><?php endif; ?>
        <?php if ($jobTime > 0): ?><time datetime="<?php echo date('Y-m-d', $jobTime); ?>"><?php echo e(displayDate($jobTime)); ?></time><?php endif; ?>
        <span class="inline-flex items-center gap-1 text-indigo-300"><?php echo e(__('job_view_detail')); ?> <span aria-hidden="true">&rarr;</span></span>
    </div>
</a>
