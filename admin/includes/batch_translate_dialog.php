<?php
/**
 * 列表页的「批量翻译」对话框（2.4.0：文章列表用；产品列表仍用自己内联的同款对话框）。
 *
 * 列表页的 batchAction('batch_translate') 调 document.getElementById('tbtDialog').showModal()；
 * 勾选的行取 input.row-check:checked，与列表页的批量操作同一组复选框。
 */

declare(strict_types=1);

/**
 * @param string $type 批次的内容种类（TranslationBatches::TYPES 之一）
 * @param array<array-key,string> $langs 可选的目标语言 code => 名称（已去掉站点默认语言）；空则不输出
 */
function renderBatchTranslateDialog(string $type, array $langs): void
{
    if ($langs === []) return;
    $tasksUrl = BasePath::url('/admin/translation_tasks.php');
    ?>
<dialog id="tbtDialog" class="rounded-lg shadow-xl p-0 w-full max-w-sm" aria-labelledby="tbtDialogTitle" data-type="<?php echo e($type); ?>">
    <form method="dialog" class="p-5" onsubmit="event.preventDefault(); tbtCreate(this);">
        <h2 id="tbtDialogTitle" class="font-semibold text-gray-800 mb-3"><?php echo e(__('tbt_pick_langs')); ?></h2>
        <div class="grid grid-cols-2 gap-2 mb-4">
            <?php foreach ($langs as $code => $name): ?>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="langs[]" value="<?php echo e((string) $code); ?>"> <?php echo e($name); ?></label>
            <?php endforeach; ?>
        </div>
        <p class="text-xs text-gray-500 mb-4"><?php echo e(__('tbt_intro_content')); ?></p>
        <div class="flex justify-end gap-2">
            <button type="button" onclick="this.closest('dialog').close()" class="border px-4 py-1.5 rounded text-sm"><?php echo e(__('admin_cancel')); ?></button>
            <button type="submit" class="bg-primary text-white px-4 py-1.5 rounded text-sm"><?php echo e(__('tbt_start')); ?></button>
        </div>
    </form>
</dialog>
<script>
async function tbtCreate(form) {
    const fd = new FormData(form);
    fd.append('action', 'create');
    fd.append('type', document.getElementById('tbtDialog').dataset.type);
    document.querySelectorAll('input.row-check:checked').forEach(el => fd.append('ids[]', el.value));
    const response = await fetch(<?php echo json_encode($tasksUrl, JSON_UNESCAPED_SLASHES); ?>, { method: 'POST', body: fd });
    const data = await safeJson(response);
    if (data.code !== 0) { showMessage(data.msg, 'error'); return; }
    showMessage(data.msg);
    location.href = <?php echo json_encode($tasksUrl . '?id=', JSON_UNESCAPED_SLASHES); ?> + data.data.id;
}
</script>
    <?php
}
