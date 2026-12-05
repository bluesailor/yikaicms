<?php
/**
 * 翻译术语表（2.4.0 路线图 4.5 第 4 项）：每种目标语言一组「原文术语 → 首选译法 + 可接受的其他译法」。
 *
 * 权限与语言设置、AI 设置相同：只给超级管理员（requirePermission('*')）——术语表影响全站所有 AI 翻译。
 * 规则见 includes/TranslationGlossary.php：站点条目优先于内置默认术语；单条与批量翻译同一套；
 * 不改写已有译文，不进整站模板。
 */

declare(strict_types=1);

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/admin/includes/auth.php';

checkLogin();
requirePermission('*');

require_once ROOT_PATH . '/includes/TranslationGlossary.php';

$sourceLang = (string) config('site_lang', 'zh-CN');
$languageNames = availableLanguages();
$targets = [];
foreach (array_keys(enabledLanguages()) as $code) {
    if ((string) $code !== $sourceLang) $targets[] = (string) $code;
}
$lang = (string) get('lang', $targets[0] ?? '');
if ($targets !== [] && !in_array($lang, $targets, true)) $lang = $targets[0];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postLang = (string) post('lang');
    if (!in_array($postLang, $targets, true)) error(__('admin_bad_params'));
    $rows = [];
    foreach (is_array($_POST['entries'] ?? null) ? $_POST['entries'] : [] as $row) {
        if (is_array($row)) $rows[] = ['term' => (string) ($row['term'] ?? ''), 'preferred' => (string) ($row['preferred'] ?? ''), 'alternatives' => (string) ($row['alternatives'] ?? '')];
    }
    try {
        $entries = TranslationGlossary::normalize($rows);
        TranslationGlossary::save($postLang, $entries, post('version'));
    } catch (TranslationGlossaryError $e) {
        error(__($e->getMessage(), $e->params), $e->getMessage() === 'tg_err_conflict' ? 409 : 1);
    }
    adminLog('setting', 'update', 'Translation glossary ' . $postLang . ': ' . count($entries) . ' terms');
    success(['count' => count($entries), 'version' => TranslationGlossary::version($postLang)]);
}

$entries = $lang !== '' ? TranslationGlossary::entries($lang) : [];
$version = $lang !== '' ? TranslationGlossary::version($lang) : '';
$defaults = $lang !== '' ? TranslationGlossary::defaults($lang) : [];
$effective = $lang !== '' ? TranslationGlossary::terms($lang) : [];
if ($entries === []) $entries[] = ['term' => '', 'preferred' => '', 'alternatives' => []];

$pageTitle = __('tg_title');
$currentMenu = 'translation_glossary';
require_once ROOT_PATH . '/admin/includes/header.php';
?>

<div class="max-w-5xl space-y-6" data-testid="translation-glossary-page">
    <div class="bg-white rounded-lg shadow p-6 text-sm text-gray-600 space-y-2">
        <p><?php echo e(__('tg_intro', ['source' => (string) ($languageNames[$sourceLang] ?? $sourceLang)])); ?></p>
        <p><?php echo e(__('tg_rules')); ?></p>
    </div>

    <?php if ($targets === []): ?>
    <div class="bg-white rounded-lg shadow p-6 text-sm" role="status" data-testid="translation-glossary-no-languages">
        <?php echo e(__('tg_no_languages')); ?>
        <a class="text-primary hover:underline" href="<?php echo e(BasePath::url('/admin/setting_lang.php')); ?>"><?php echo e(__('admin_setting_lang')); ?></a>
    </div>
    <?php else: ?>
    <nav class="flex flex-wrap gap-2" aria-label="<?php echo e(__('tg_target_language')); ?>">
        <?php foreach ($targets as $code): ?>
        <a href="?lang=<?php echo e(rawurlencode($code)); ?>" class="px-3 py-1 rounded-full text-sm <?php echo $code === $lang ? 'bg-primary text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'; ?>"
           <?php echo $code === $lang ? 'aria-current="page"' : ''; ?> data-lang="<?php echo e($code); ?>"><?php echo e((string) ($languageNames[$code] ?? $code)); ?></a>
        <?php endforeach; ?>
    </nav>

    <form id="glossaryForm" class="bg-white rounded-lg shadow" data-testid="translation-glossary-form">
        <input type="hidden" name="lang" value="<?php echo e($lang); ?>">
        <input type="hidden" name="version" value="<?php echo e($version); ?>">
        <div class="px-6 py-4 border-b">
            <h2 class="font-bold"><?php echo e(__('tg_site_terms', ['lang' => (string) ($languageNames[$lang] ?? $lang)])); ?></h2>
            <p class="text-xs text-gray-500 mt-1"><?php echo e(__('tg_site_terms_tip')); ?></p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-left text-gray-600">
                    <tr>
                        <th scope="col" class="px-4 py-2 w-1/4"><?php echo e(__('tg_col_term')); ?></th>
                        <th scope="col" class="px-4 py-2 w-1/4"><?php echo e(__('tg_col_preferred')); ?></th>
                        <th scope="col" class="px-4 py-2"><?php echo e(__('tg_col_alternatives')); ?></th>
                        <th scope="col" class="px-4 py-2 w-16"><span class="sr-only"><?php echo e(__('admin_delete')); ?></span></th>
                    </tr>
                </thead>
                <tbody id="glossaryRows">
                    <?php foreach ($entries as $i => $entry): ?>
                    <tr class="border-t align-top" data-glossary-row>
                        <td class="px-4 py-2"><input type="text" name="entries[<?php echo $i; ?>][term]" value="<?php echo e($entry['term']); ?>" maxlength="<?php echo TranslationGlossary::MAX_LENGTH; ?>" class="w-full border rounded px-2 py-1" aria-label="<?php echo e(__('tg_col_term')); ?>" data-field="term"></td>
                        <td class="px-4 py-2"><input type="text" name="entries[<?php echo $i; ?>][preferred]" value="<?php echo e($entry['preferred']); ?>" maxlength="<?php echo TranslationGlossary::MAX_LENGTH; ?>" class="w-full border rounded px-2 py-1" aria-label="<?php echo e(__('tg_col_preferred')); ?>" data-field="preferred"></td>
                        <td class="px-4 py-2"><textarea name="entries[<?php echo $i; ?>][alternatives]" rows="2" class="w-full border rounded px-2 py-1" aria-label="<?php echo e(__('tg_col_alternatives')); ?>" data-field="alternatives"><?php echo e(implode("\n", $entry['alternatives'])); ?></textarea></td>
                        <td class="px-4 py-2"><button type="button" class="text-red-600 hover:underline text-sm" data-glossary-remove><?php echo e(__('admin_delete')); ?></button></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="px-6 py-4 border-t flex flex-wrap gap-3 items-center">
            <button type="button" id="glossaryAdd" class="border rounded px-4 py-2 text-sm"><?php echo e(__('tg_add_row')); ?></button>
            <button type="submit" class="bg-primary hover:bg-secondary text-white px-5 py-2 rounded"><?php echo e(__('admin_save')); ?></button>
            <span class="text-xs text-gray-500"><?php echo e(__('tg_alternatives_tip')); ?></span>
        </div>
    </form>

    <section class="bg-white rounded-lg shadow" data-testid="translation-glossary-defaults" aria-labelledby="glossaryDefaultsTitle">
        <div class="px-6 py-4 border-b">
            <h2 id="glossaryDefaultsTitle" class="font-bold"><?php echo e(__('tg_defaults')); ?></h2>
            <p class="text-xs text-gray-500 mt-1"><?php echo e(__('tg_defaults_tip')); ?></p>
        </div>
        <?php if ($defaults === []): ?>
        <p class="px-6 py-4 text-sm text-gray-500"><?php echo e(__('tg_defaults_none')); ?></p>
        <?php else: ?>
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-left text-gray-600">
                <tr><th scope="col" class="px-4 py-2"><?php echo e(__('tg_col_term')); ?></th><th scope="col" class="px-4 py-2"><?php echo e(__('tg_col_renderings')); ?></th><th scope="col" class="px-4 py-2"><?php echo e(__('tg_col_status')); ?></th></tr>
            </thead>
            <tbody>
                <?php foreach ($defaults as $term => $variants): $active = ($effective[$term] ?? null) === $variants; ?>
                <tr class="border-t" data-default-term="<?php echo e((string) $term); ?>" data-active="<?php echo $active ? '1' : '0'; ?>">
                    <td class="px-4 py-2"><?php echo e((string) $term); ?></td>
                    <td class="px-4 py-2"><?php echo e(implode(' / ', $variants)); ?></td>
                    <td class="px-4 py-2 <?php echo $active ? 'text-green-700' : 'text-gray-500'; ?>"><?php echo e(__($active ? 'tg_default_active' : 'tg_default_overridden')); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<template id="glossaryRowTemplate">
    <tr class="border-t align-top" data-glossary-row>
        <td class="px-4 py-2"><input type="text" name="entries[__N__][term]" maxlength="<?php echo TranslationGlossary::MAX_LENGTH; ?>" class="w-full border rounded px-2 py-1" aria-label="<?php echo e(__('tg_col_term')); ?>" data-field="term"></td>
        <td class="px-4 py-2"><input type="text" name="entries[__N__][preferred]" maxlength="<?php echo TranslationGlossary::MAX_LENGTH; ?>" class="w-full border rounded px-2 py-1" aria-label="<?php echo e(__('tg_col_preferred')); ?>" data-field="preferred"></td>
        <td class="px-4 py-2"><textarea name="entries[__N__][alternatives]" rows="2" class="w-full border rounded px-2 py-1" aria-label="<?php echo e(__('tg_col_alternatives')); ?>" data-field="alternatives"></textarea></td>
        <td class="px-4 py-2"><button type="button" class="text-red-600 hover:underline text-sm" data-glossary-remove><?php echo e(__('admin_delete')); ?></button></td>
    </tr>
</template>

<script>
(function () {
    var form = document.getElementById('glossaryForm');
    if (!form) return;
    var rows = document.getElementById('glossaryRows');
    var next = rows.querySelectorAll('[data-glossary-row]').length;
    document.getElementById('glossaryAdd').addEventListener('click', function () {
        rows.insertAdjacentHTML('beforeend', document.getElementById('glossaryRowTemplate').innerHTML.replace(/__N__/g, String(next++)));
        rows.lastElementChild.querySelector('input').focus();
    });
    rows.addEventListener('click', function (event) {
        var button = event.target.closest('[data-glossary-remove]');
        if (button) button.closest('[data-glossary-row]').remove();
    });
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        try {
            var data = await safeJson(await fetch(location.href, { method: 'POST', body: new FormData(form) }));
            if (data.code === 0) {
                form.elements.version.value = data.data.version;
                showMessage(<?= jsString(__('admin_saved')) ?>);
                setTimeout(function () { location.reload(); }, 500);
            } else {
                showMessage(data.msg, 'error');
            }
        } catch (err) {
            showMessage(<?= jsString(__('admin_request_failed')) ?>, 'error');
        }
    });
})();
</script>

<?php require_once ROOT_PATH . '/admin/includes/footer.php'; ?>
