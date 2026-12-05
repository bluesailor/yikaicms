<?php
/**
 * 产品参数定义（2.3.4 结构化参数）：代码、类型、单位、各语言名称、选项、停用。
 *
 * 权限与产品设置相同：edit_product，企业管理员不能进（页面与它的 POST 动作都是 403）。
 * 参数值在产品编辑页填写（企业管理员可以），这里只管定义。
 * 有产品用到后，代码、类型和在用的选项不能再改；有值的定义不能删，只能停用（值保留）。
 */

declare(strict_types=1);

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/admin/includes/auth.php';

checkLogin();
requirePermission('edit_product');
if (isEnterpriseContentAdmin()) {
    http_response_code(403);
    permissionDenied();
}

require_once ROOT_PATH . '/includes/ProductSpecs.php';
require_once ROOT_PATH . '/admin/includes/trans_pills.php';

$_lang = adminLangView();
$_viewLang = $_lang['view'];
$_defaultLang = $_lang['default'];
$specLangs = array_values(array_unique(array_merge([$_defaultLang], $_lang['enabled'])));
$specLangNames = availableLanguages();
$uiLang = getLang();
$specsReady = ProductSpecValues::ready();

/**
 * 表单 → ProductSpecDefs 的输入。只改启用语言的名称，其它语言已存的名称、分组与 2.4.0 预留的翻译规则原样保留。
 *
 * @param list<string> $langs
 * @return array<string,mixed>
 */
function productSpecFormInput(array $langs, ?array $current): array
{
    $labels = $current['labels'] ?? [];
    foreach ($langs as $lang) {
        $labels[$lang] = (string) ($_POST['labels'][$lang] ?? '');
    }
    $type = (string) post('value_type');
    $options = [];
    $currentOptions = array_column($current['options'] ?? [], 'labels', 'code');
    foreach (is_array($_POST['options'] ?? null) ? $_POST['options'] : [] as $option) {
        $code = is_array($option) ? trim((string) ($option['code'] ?? '')) : '';
        if ($code === '') continue;
        $optionLabels = $currentOptions[$code] ?? [];
        foreach ($langs as $lang) {
            $optionLabels[$lang] = (string) ($option['labels'][$lang] ?? '');
        }
        $options[] = ['code' => $code, 'labels' => $optionLabels, 'sort' => count($options) * 10];
    }
    return [
        'code' => post('code'),
        'value_type' => $type,
        'unit' => in_array($type, ['number', 'range'], true) ? post('unit') : '',
        'labels' => $labels,
        'options' => $type === 'option' ? $options : null,
        'group_code' => (string) ($current['group_code'] ?? ''),
        'filterable' => $type !== 'text' ? postInt('filterable') : 0,
        'card' => postInt('card'),
        // 2.4.0 翻译规则；表单没带（旧页面）时保留原值
        'translate_rule' => array_key_exists('translate_rule', $_POST) ? (string) post('translate_rule') : (string) ($current['translate_rule'] ?? ''),
        'sort_order' => (string) postInt('sort_order'),
        'status' => postInt('status'),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$specsReady) error(__('pspec_not_ready'));
    $action = post('action');
    try {
        if ($action === 'save') {
            $id = postInt('id');
            $current = $id > 0 ? ProductSpecDefs::find($id) : null;
            if ($id > 0 && !$current) error(__('spec_def_missing'));
            $input = productSpecFormInput($specLangs, $current);
            if ($id > 0) {
                ProductSpecDefs::update($id, $input);
            } else {
                $id = ProductSpecDefs::create($input);
            }
            adminLog('product', $current ? 'update' : 'create', 'Product parameter ' . (string) $input['code']);
            success(['id' => $id]);
        }
        if ($action === 'set_status') {
            $id = postInt('id');
            ProductSpecDefs::setStatus($id, postInt('status') === 1);
            adminLog('product', 'update', 'Product parameter #' . $id . (postInt('status') === 1 ? ' enabled' : ' disabled'));
            success();
        }
        if ($action === 'delete') {
            $id = postInt('id');
            ProductSpecDefs::delete($id);
            adminLog('product', 'delete', 'Product parameter #' . $id);
            success();
        }
    } catch (ProductSpecError $e) {
        error($e->display($uiLang));
    }
    error(__('admin_bad_params'));
}

$definitions = $specsReady ? ProductSpecDefs::all() : [];
$usage = $specsReady ? ProductSpecDefs::usageCounts() : [];
$editDef = $specsReady && getInt('edit') > 0 ? ProductSpecDefs::find(getInt('edit')) : null;
$editUsage = $editDef ? (int) ($usage[$editDef['id']] ?? 0) : 0;
$optionUsage = $editDef && $editDef['value_type'] === 'option' ? ProductSpecDefs::optionUsage($editDef['id']) : [];
$typeLabels = [
    'option' => __('pspec_type_option'), 'number' => __('pspec_type_number'), 'range' => __('pspec_type_range'),
    'bool' => __('pspec_type_bool'), 'text' => __('pspec_type_text'),
];
// 2.4.0 翻译规则的名称（选择框与列表标签）
$ruleLabels = ['' => __('pspec_rule_default'), 'keep' => __('pspec_rule_keep'), 'label' => __('pspec_rule_label'), 'value' => __('pspec_rule_value')];
$ruleShort = ['keep' => __('pspec_rule_keep_short'), 'label' => __('pspec_rule_label_short'), 'value' => __('pspec_rule_value_short')];
$formType = $editDef['value_type'] ?? 'option';
$formOptions = $editDef['options'] ?? [];
if (!$editDef) $formOptions = [['code' => '', 'labels' => []]];

$pageTitle = __('pspec_title');
$currentMenu = 'product_setting';
$productNavActiveRoute = 'product_setting.php';
require_once ROOT_PATH . '/admin/includes/header.php';
require_once ROOT_PATH . '/admin/includes/product_nav.php';
?>

<?php if (!$specsReady): ?>
<div class="bg-white rounded-lg shadow p-6" role="status" data-testid="product-specs-not-ready"><?php echo e(__('pspec_not_ready')); ?></div>
<?php else: ?>
<p class="text-sm text-gray-600 mb-4 max-w-3xl"><?php echo e(__('pspec_intro')); ?></p>
<div class="grid grid-cols-1 lg:grid-cols-5 gap-6" data-testid="product-specs-page">
    <div class="lg:col-span-3">
        <div class="bg-white rounded-lg shadow">
            <div class="px-6 py-4 border-b flex justify-between items-center">
                <h2 class="font-bold"><?php echo e(__('pspec_list')); ?> <span class="text-gray-400 font-normal">(<?php echo count($definitions); ?>)</span></h2>
                <?php if ($editDef): ?>
                <a href="/admin/product_specs.php?lang=<?php echo e(rawurlencode($_viewLang)); ?>" class="text-sm text-primary hover:underline">+ <?php echo e(__('pspec_add')); ?></a>
                <?php endif; ?>
            </div>
            <?php if ($definitions === []): ?>
            <p class="px-6 py-8 text-sm text-gray-500"><?php echo e(__('pspec_empty')); ?></p>
            <?php else: ?>
            <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-xs text-gray-500">
                    <tr>
                        <th scope="col" class="px-4 py-3 text-left font-medium"><?php echo e(__('pspec_col_label')); ?></th>
                        <th scope="col" class="px-4 py-3 text-left font-medium"><?php echo e(__('pspec_col_type')); ?></th>
                        <th scope="col" class="px-4 py-3 text-right font-medium"><?php echo e(__('pspec_col_usage')); ?></th>
                        <th scope="col" class="px-4 py-3 text-left font-medium"><?php echo e(__('pspec_col_status')); ?></th>
                        <th scope="col" class="px-4 py-3 text-right font-medium"><span class="sr-only"><?php echo e(__('admin_actions')); ?></span></th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                <?php foreach ($definitions as $def): $used = (int) ($usage[$def['id']] ?? 0); ?>
                    <tr data-spec-code="<?php echo e($def['code']); ?>" class="<?php echo (int) $def['status'] === 1 ? '' : 'text-gray-400'; ?>">
                        <td class="px-4 py-3">
                            <div class="font-medium text-gray-800"><?php echo e(ProductSpecDefs::label($def, $uiLang)); ?></div>
                            <code class="text-xs text-gray-500"><?php echo e($def['code']); ?></code>
                        </td>
                        <td class="px-4 py-3">
                            <?php echo e($typeLabels[$def['value_type']] ?? $def['value_type']); ?>
                            <?php if ($def['unit'] !== ''): ?><span class="text-gray-500">· <?php echo e($def['unit']); ?></span><?php endif; ?>
                            <?php if ($def['value_type'] === 'option'): ?><span class="text-gray-500">· <?php echo e(sprintf(__('pspec_options_n'), count($def['options']))); ?></span><?php endif; ?>
                            <?php if ((int) $def['filterable'] === 1): ?><span class="ms-1 text-xs rounded bg-gray-100 px-1.5 py-0.5"><?php echo e(__('pspec_filterable_short')); ?></span><?php endif; ?>
                            <?php if (isset($ruleShort[$def['translate_rule']])): ?><span class="ms-1 text-xs rounded bg-blue-50 text-blue-700 px-1.5 py-0.5" data-testid="product-spec-rule" data-rule="<?php echo e($def['translate_rule']); ?>"><?php echo e($ruleShort[$def['translate_rule']]); ?></span><?php endif; ?>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums" data-testid="product-spec-usage"><?php echo e(sprintf(__('pspec_usage_n'), $used)); ?></td>
                        <td class="px-4 py-3">
                            <?php if ((int) $def['status'] === 1): ?>
                            <span class="text-green-700"><?php echo e(__('pspec_enabled')); ?></span>
                            <?php else: ?>
                            <span><?php echo e(__('pspec_disabled')); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            <a class="text-primary hover:underline" href="/admin/product_specs.php?edit=<?php echo (int) $def['id']; ?>&amp;lang=<?php echo e(rawurlencode($_viewLang)); ?>"><?php echo e(__('admin_edit')); ?></a>
                            <button type="button" class="ms-3 text-gray-600 hover:underline" data-spec-status="<?php echo (int) $def['id']; ?>" data-status="<?php echo (int) $def['status'] === 1 ? 0 : 1; ?>">
                                <?php echo e(__((int) $def['status'] === 1 ? 'pspec_disable' : 'pspec_enable')); ?>
                            </button>
                            <?php if ($used === 0): ?>
                            <button type="button" class="ms-3 text-red-600 hover:underline" data-spec-delete="<?php echo (int) $def['id']; ?>"><?php echo e(__('admin_delete')); ?></button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
            <p class="px-6 py-3 border-t text-xs text-gray-500"><?php echo e(__('pspec_disable_tip')); ?></p>
        </div>
    </div>

    <div class="lg:col-span-2">
        <form id="specDefForm" class="bg-white rounded-lg shadow p-6 space-y-5" data-testid="product-spec-form">
            <h2 class="font-bold"><?php echo e(__($editDef ? 'pspec_edit' : 'pspec_add')); ?></h2>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?php echo (int) ($editDef['id'] ?? 0); ?>">
            <?php if ($editUsage > 0): ?>
            <p class="text-sm rounded bg-amber-50 border border-amber-200 px-3 py-2" role="note"><?php echo e(sprintf(__('pspec_code_locked'), $editUsage)); ?></p>
            <?php endif; ?>
            <div>
                <label for="specCode" class="block text-sm font-medium text-gray-700 mb-1"><?php echo e(__('pspec_col_code')); ?></label>
                <input id="specCode" type="text" name="code" required maxlength="64" pattern="[a-z][a-z0-9_]{1,63}" autocomplete="off" spellcheck="false"
                       value="<?php echo e($editDef['code'] ?? ''); ?>" <?php echo $editUsage > 0 ? 'readonly aria-readonly="true"' : ''; ?>
                       class="w-full border rounded px-3 py-2 font-mono <?php echo $editUsage > 0 ? 'bg-gray-50' : ''; ?>" aria-describedby="specCodeTip">
                <p id="specCodeTip" class="text-xs text-gray-500 mt-1"><?php echo e(__('pspec_code_tip')); ?></p>
            </div>
            <div>
                <label for="specType" class="block text-sm font-medium text-gray-700 mb-1"><?php echo e(__('pspec_col_type')); ?></label>
                <?php if ($editUsage > 0): ?>
                <input type="hidden" name="value_type" value="<?php echo e($formType); ?>">
                <input id="specType" type="text" readonly aria-readonly="true" value="<?php echo e($typeLabels[$formType] ?? $formType); ?>" data-type="<?php echo e($formType); ?>" class="w-full border rounded px-3 py-2 bg-gray-50">
                <?php else: ?>
                <select id="specType" name="value_type" class="w-full border rounded px-3 py-2">
                    <?php foreach ($typeLabels as $type => $label): ?>
                    <option value="<?php echo e($type); ?>" <?php echo $formType === $type ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>
            </div>
            <div data-spec-for="number range">
                <label for="specUnit" class="block text-sm font-medium text-gray-700 mb-1"><?php echo e(__('pspec_col_unit')); ?></label>
                <input id="specUnit" type="text" name="unit" maxlength="32" value="<?php echo e($editDef['unit'] ?? ''); ?>" class="w-40 border rounded px-3 py-2" aria-describedby="specUnitTip">
                <p id="specUnitTip" class="text-xs text-gray-500 mt-1"><?php echo e(__('pspec_unit_tip')); ?></p>
            </div>
            <div>
                <label for="specTranslateRule" class="block text-sm font-medium text-gray-700 mb-1"><?php echo e(__('pspec_translate_rule')); ?></label>
                <select id="specTranslateRule" name="translate_rule" class="w-full border rounded px-3 py-2" aria-describedby="specTranslateRuleTip">
                    <?php foreach ($ruleLabels as $rule => $ruleLabel): ?>
                    <option value="<?php echo e((string) $rule); ?>" <?php echo (string) ($editDef['translate_rule'] ?? '') === (string) $rule ? 'selected' : ''; ?>><?php echo e($ruleLabel); ?></option>
                    <?php endforeach; ?>
                </select>
                <p id="specTranslateRuleTip" class="text-xs text-gray-500 mt-1"><?php echo e(__('pspec_translate_rule_tip')); ?></p>
            </div>
            <fieldset>
                <legend class="text-sm font-medium text-gray-700 mb-1"><?php echo e(__('pspec_labels')); ?></legend>
                <p class="text-xs text-gray-500 mb-2"><?php echo e(__('pspec_labels_tip')); ?></p>
                <div class="space-y-2">
                <?php foreach ($specLangs as $lang): ?>
                    <label class="flex items-center gap-3 text-sm">
                        <span class="w-24 shrink-0 text-gray-600"><?php echo e((string) ($specLangNames[$lang] ?? $lang)); ?></span>
                        <input type="text" name="labels[<?php echo e($lang); ?>]" maxlength="100" lang="<?php echo e($lang); ?>"
                               value="<?php echo e((string) ($editDef['labels'][$lang] ?? '')); ?>" class="flex-1 border rounded px-3 py-1.5">
                    </label>
                <?php endforeach; ?>
                </div>
            </fieldset>
            <fieldset data-spec-for="option">
                <legend class="text-sm font-medium text-gray-700 mb-2"><?php echo e(__('pspec_options')); ?></legend>
                <div id="specOptions" class="space-y-3">
                <?php foreach ($formOptions as $index => $option): $optionUsed = (int) ($optionUsage[$option['code']] ?? 0); ?>
                    <div class="border rounded p-3 space-y-2" data-spec-option>
                        <div class="flex items-center gap-2">
                            <label class="text-xs text-gray-600 w-24 shrink-0" for="specOpt<?php echo (int) $index; ?>"><?php echo e(__('pspec_option_code')); ?></label>
                            <input id="specOpt<?php echo (int) $index; ?>" type="text" name="options[<?php echo (int) $index; ?>][code]" maxlength="64" spellcheck="false"
                                   value="<?php echo e($option['code']); ?>" <?php echo $optionUsed > 0 ? 'readonly aria-readonly="true"' : ''; ?> class="flex-1 border rounded px-2 py-1 font-mono text-sm <?php echo $optionUsed > 0 ? 'bg-gray-50' : ''; ?>">
                            <?php if ($optionUsed > 0): ?>
                            <span class="text-xs text-gray-500"><?php echo e(sprintf(__('pspec_option_in_use'), $optionUsed)); ?></span>
                            <?php else: ?>
                            <button type="button" class="text-sm text-red-600 hover:underline" data-spec-option-remove><?php echo e(__('pspec_option_remove')); ?></button>
                            <?php endif; ?>
                        </div>
                        <?php foreach ($specLangs as $lang): ?>
                        <label class="flex items-center gap-2 text-sm">
                            <span class="text-xs text-gray-500 w-24 shrink-0"><?php echo e((string) ($specLangNames[$lang] ?? $lang)); ?></span>
                            <input type="text" name="options[<?php echo (int) $index; ?>][labels][<?php echo e($lang); ?>]" maxlength="100" lang="<?php echo e($lang); ?>"
                                   value="<?php echo e((string) ($option['labels'][$lang] ?? '')); ?>" class="flex-1 border rounded px-2 py-1">
                        </label>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
                </div>
                <template id="specOptionTemplate">
                    <div class="border rounded p-3 space-y-2" data-spec-option>
                        <div class="flex items-center gap-2">
                            <label class="text-xs text-gray-600 w-24 shrink-0" for="specOpt__N__"><?php echo e(__('pspec_option_code')); ?></label>
                            <input id="specOpt__N__" type="text" name="options[__N__][code]" maxlength="64" spellcheck="false" class="flex-1 border rounded px-2 py-1 font-mono text-sm">
                            <button type="button" class="text-sm text-red-600 hover:underline" data-spec-option-remove><?php echo e(__('pspec_option_remove')); ?></button>
                        </div>
                        <?php foreach ($specLangs as $lang): ?>
                        <label class="flex items-center gap-2 text-sm">
                            <span class="text-xs text-gray-500 w-24 shrink-0"><?php echo e((string) ($specLangNames[$lang] ?? $lang)); ?></span>
                            <input type="text" name="options[__N__][labels][<?php echo e($lang); ?>]" maxlength="100" lang="<?php echo e($lang); ?>" class="flex-1 border rounded px-2 py-1">
                        </label>
                        <?php endforeach; ?>
                    </div>
                </template>
                <button type="button" id="specOptionAdd" class="mt-2 text-sm text-primary hover:underline">+ <?php echo e(__('pspec_option_add')); ?></button>
            </fieldset>
            <div class="space-y-2">
                <label class="flex items-center gap-2 text-sm" data-spec-for="option number range bool">
                    <input type="checkbox" name="filterable" value="1" <?php echo (int) ($editDef['filterable'] ?? 0) === 1 ? 'checked' : ''; ?>> <?php echo e(__('pspec_filterable')); ?>
                </label>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="card" value="1" <?php echo (int) ($editDef['card'] ?? 0) === 1 ? 'checked' : ''; ?>> <?php echo e(__('pspec_card')); ?>
                </label>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="status" value="1" <?php echo (int) ($editDef['status'] ?? 1) === 1 ? 'checked' : ''; ?>> <?php echo e(__('pspec_enabled')); ?>
                </label>
                <label class="flex items-center gap-2 text-sm">
                    <span><?php echo e(__('pspec_sort')); ?></span>
                    <input type="number" name="sort_order" step="1" value="<?php echo (int) ($editDef['sort_order'] ?? 0); ?>" class="w-24 border rounded px-2 py-1">
                </label>
            </div>
            <div class="flex items-center gap-3 pt-2">
                <button type="submit" class="bg-primary hover:bg-secondary text-white px-5 py-2 rounded"><?php echo e(__('admin_save')); ?></button>
                <?php if ($editDef): ?>
                <a href="/admin/product_specs.php?lang=<?php echo e(rawurlencode($_viewLang)); ?>" class="text-sm text-gray-600 hover:underline"><?php echo e(__('admin_cancel')); ?></a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var form = document.getElementById('specDefForm');
    var typeField = document.getElementById('specType');
    var optionList = document.getElementById('specOptions');
    var nextOption = optionList.querySelectorAll('[data-spec-option]').length;
    var listUrl = (window.YK_BASE || '') + '/admin/product_specs.php?lang=' + encodeURIComponent(<?= jsString($_viewLang) ?>);

    function currentType() {
        return typeField.tagName === 'SELECT' ? typeField.value : typeField.dataset.type;
    }
    function toggleTypeFields() {
        var type = currentType();
        form.querySelectorAll('[data-spec-for]').forEach(function (el) {
            el.hidden = el.dataset.specFor.split(' ').indexOf(type) === -1;
        });
    }
    async function send(body) {
        try {
            var response = await fetch((window.YK_BASE || '') + '/admin/product_specs.php', { method: 'POST', body: body, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            var data = await safeJson(response);
            if (data.code !== 0) {
                showMessage(data.msg, 'error');
                return null;
            }
            return data;
        } catch (err) {
            showMessage(<?= jsString(__('admin_request_failed')) ?>, 'error');
            return null;
        }
    }

    typeField.addEventListener('change', toggleTypeFields);
    toggleTypeFields();
    document.getElementById('specOptionAdd').addEventListener('click', function () {
        var html = document.getElementById('specOptionTemplate').innerHTML.replace(/__N__/g, String(nextOption++));
        optionList.insertAdjacentHTML('beforeend', html);
        optionList.lastElementChild.querySelector('input').focus();
    });
    optionList.addEventListener('click', function (event) {
        var button = event.target.closest('[data-spec-option-remove]');
        if (button) button.closest('[data-spec-option]').remove();
    });
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        var data = await send(new FormData(form));
        if (data) {
            showMessage(<?= jsString(__('admin_saved')) ?>);
            location.href = listUrl + '&edit=' + encodeURIComponent(data.data.id);
        }
    });
    document.querySelectorAll('[data-spec-status]').forEach(function (button) {
        button.addEventListener('click', async function () {
            var body = new FormData();
            body.append('action', 'set_status');
            body.append('id', button.dataset.specStatus);
            body.append('status', button.dataset.status);
            if (await send(body)) location.reload();
        });
    });
    document.querySelectorAll('[data-spec-delete]').forEach(function (button) {
        button.addEventListener('click', async function () {
            if (!confirm(<?= jsString(__('pspec_delete_confirm')) ?>)) return;
            var body = new FormData();
            body.append('action', 'delete');
            body.append('id', button.dataset.specDelete);
            if (await send(body)) location.href = listUrl;
        });
    });
})();
</script>
<?php endif; ?>

<?php adminModuleEnd(); require_once ROOT_PATH . '/admin/includes/footer.php'; ?>
