<?php
/**
 * 产品编辑页的「参数」面板（2.3.4 结构化参数），放在旧规格参数编辑器上方。
 *
 * 提交约定（ProductEditDraft::form / ProductSpecValues::postedInput）：
 *   spec[代码] = 选项代码列表 / 数值 / {min,max} / '1' '0' / 文本，__present_spec[代码] = 1（控件出现过；空值 = 清除）；
 *   spec_map = {"旧规格名":"参数代码"} 的 JSON，__present_spec_map = 1（整份替换）。
 * 已停用的参数只显示已有的值，不出控件（值原样保留）。保存草稿不改已发布的值，应用后才生效。
 *
 * admin/product_edit.php 调用 renderProductSpecPanel($specPanel)；企业管理员同样可以填写值和对应旧规格行。
 */
declare(strict_types=1);

/** @param array<string,mixed>|null $specPanel 见 product_edit.php；null = 参数表还没建（迁移未跑），不显示面板 */
function renderProductSpecPanel(?array $specPanel): void
{
if ($specPanel === null) return;

$__ui = (string) $specPanel['ui'];
$__langNames = availableLanguages();
$__editLangName = (string) ($__langNames[$specPanel['lang']] ?? $specPanel['lang']);
$__shared = $specPanel['siblings'] > 0 ? sprintf(__('pspec_shared'), (int) $specPanel['siblings']) : __('pspec_shared_none');
$__mapDefs = [];
$__entryText = static function (array $def, array $entries) use ($__ui): string {
    $parts = [];
    foreach ($entries as $entry) {
        $parts[] = match ($def['value_type']) {
            'option' => ProductSpecDefs::optionLabel($def, (string) $entry['key'], $__ui),
            'bool' => __($entry['key'] === '1' ? 'pspec_bool_yes' : 'pspec_bool_no'),
            'range' => $entry['min'] . ' – ' . $entry['max'] . ($def['unit'] !== '' ? ' ' . $def['unit'] : ''),
            'number' => $entry['min'] . ($def['unit'] !== '' ? ' ' . $def['unit'] : ''),
            default => (string) $entry['text'],
        };
    }
    return implode(', ', $parts);
};
?>
<section class="border rounded-lg" data-testid="product-spec-panel" aria-labelledby="productSpecPanelTitle">
    <div class="px-4 py-3 border-b">
        <h3 id="productSpecPanelTitle" class="text-gray-800 font-medium"><?php echo e(__('pspec_panel_title')); ?></h3>
        <p class="text-xs text-gray-500 mt-1"><?php echo e(__('pspec_panel_tip')); ?></p>
    </div>
    <div class="px-4 py-4 space-y-4">
        <?php if ($specPanel['legacy_draft']): ?>
        <p class="text-sm rounded bg-amber-50 border border-amber-200 px-3 py-2" role="note"><?php echo e(__('pspec_draft_legacy')); ?></p>
        <?php endif; ?>
        <?php if ($specPanel['defs'] === []): ?>
        <p class="text-sm text-gray-500" data-testid="product-spec-none">
            <?php echo e(__('pspec_none')); ?>
            <?php if (!isEnterpriseContentAdmin()): ?>
            <a class="text-primary hover:underline" href="/admin/product_specs.php"><?php echo e(__('pspec_manage')); ?></a>
            <?php endif; ?>
        </p>
        <?php endif; ?>
        <?php foreach ($specPanel['defs'] as $__def):
            $__code = (string) $__def['code'];
            $__entries = $specPanel['values'][$__code] ?? [];
            $__label = ProductSpecDefs::label($__def, $__ui);
            $__id = 'spec_' . $__code;
            $__isText = $__def['value_type'] === 'text';
            $__enabled = (int) $__def['status'] === 1;
            if ($__enabled) {
                $__mapDefs[] = ['code' => $__code, 'label' => $__label, 'type' => $__def['value_type'], 'unit' => $__def['unit'],
                    'options' => array_map(static fn (array $o): array => ['code' => $o['code'], 'labels' => array_values($o['labels'])], $__def['options'])];
            }
        ?>
        <div class="grid grid-cols-1 md:grid-cols-4 gap-x-4 gap-y-1 items-start" data-spec-param="<?php echo e($__code); ?>" data-spec-type="<?php echo e($__def['value_type']); ?>">
            <div class="md:col-span-1">
                <?php if ($__def['value_type'] === 'option' || $__def['value_type'] === 'range'): ?>
                <span class="text-sm text-gray-700" id="<?php echo e($__id); ?>_label"><?php echo e($__label); ?></span>
                <?php else: ?>
                <label class="text-sm text-gray-700" id="<?php echo e($__id); ?>_label" for="<?php echo e($__id); ?>"><?php echo e($__label); ?></label>
                <?php endif; ?>
                <div class="text-xs text-gray-500" id="<?php echo e($__id); ?>_scope" data-spec-scope="<?php echo $__isText ? 'language' : 'shared'; ?>">
                    <?php echo e($__isText ? sprintf(__('pspec_lang_only'), $__editLangName) : $__shared); ?>
                </div>
            </div>
            <div class="md:col-span-3">
            <?php if (!$__enabled): ?>
                <p class="text-sm text-gray-600"><?php echo e($__entryText($__def, $__entries)); ?> <span class="text-xs text-gray-500">(<?php echo e(__('pspec_disabled_kept')); ?>)</span></p>
            <?php else: ?>
                <input type="hidden" name="__present_spec[<?php echo e($__code); ?>]" value="1">
                <?php if ($__def['value_type'] === 'option'):
                    $__selected = array_column($__entries, 'key'); ?>
                <div class="flex flex-wrap gap-x-4 gap-y-1" role="group" aria-labelledby="<?php echo e($__id); ?>_label" aria-describedby="<?php echo e($__id); ?>_scope">
                    <?php foreach ($__def['options'] as $__option): ?>
                    <label class="inline-flex items-center gap-1.5 text-sm">
                        <input type="checkbox" name="spec[<?php echo e($__code); ?>][]" value="<?php echo e($__option['code']); ?>" <?php echo in_array($__option['code'], $__selected, true) ? 'checked' : ''; ?>>
                        <?php echo e(ProductSpecDefs::optionLabel($__def, $__option['code'], $__ui)); ?>
                    </label>
                    <?php endforeach; ?>
                </div>
                <?php elseif ($__def['value_type'] === 'number'): ?>
                <div class="flex items-center gap-2">
                    <input id="<?php echo e($__id); ?>" type="text" inputmode="decimal" name="spec[<?php echo e($__code); ?>]" value="<?php echo e((string) ($__entries[0]['min'] ?? '')); ?>"
                           class="w-40 border rounded px-3 py-1.5 text-sm" aria-describedby="<?php echo e($__id); ?>_scope">
                    <?php if ($__def['unit'] !== ''): ?><span class="text-sm text-gray-600"><?php echo e($__def['unit']); ?></span><?php endif; ?>
                </div>
                <?php elseif ($__def['value_type'] === 'range'): ?>
                <div class="flex items-center gap-2" role="group" aria-labelledby="<?php echo e($__id); ?>_label" aria-describedby="<?php echo e($__id); ?>_scope">
                    <input type="text" inputmode="decimal" name="spec[<?php echo e($__code); ?>][min]" value="<?php echo e((string) ($__entries[0]['min'] ?? '')); ?>" aria-label="<?php echo e($__label . ' ' . __('pspec_range_min')); ?>" placeholder="<?php echo e(__('pspec_range_min')); ?>" class="w-28 border rounded px-3 py-1.5 text-sm">
                    <span aria-hidden="true">–</span>
                    <input type="text" inputmode="decimal" name="spec[<?php echo e($__code); ?>][max]" value="<?php echo e((string) ($__entries[0]['max'] ?? '')); ?>" aria-label="<?php echo e($__label . ' ' . __('pspec_range_max')); ?>" placeholder="<?php echo e(__('pspec_range_max')); ?>" class="w-28 border rounded px-3 py-1.5 text-sm">
                    <?php if ($__def['unit'] !== ''): ?><span class="text-sm text-gray-600"><?php echo e($__def['unit']); ?></span><?php endif; ?>
                </div>
                <?php elseif ($__def['value_type'] === 'bool'):
                    $__bool = (string) ($__entries[0]['key'] ?? ''); ?>
                <select id="<?php echo e($__id); ?>" name="spec[<?php echo e($__code); ?>]" class="border rounded px-3 py-1.5 text-sm" aria-describedby="<?php echo e($__id); ?>_scope">
                    <option value=""><?php echo e(__('pspec_bool_unset')); ?></option>
                    <option value="1" <?php echo $__bool === '1' ? 'selected' : ''; ?>><?php echo e(__('pspec_bool_yes')); ?></option>
                    <option value="0" <?php echo $__bool === '0' ? 'selected' : ''; ?>><?php echo e(__('pspec_bool_no')); ?></option>
                </select>
                <?php else: ?>
                <input id="<?php echo e($__id); ?>" type="text" name="spec[<?php echo e($__code); ?>]" maxlength="500" lang="<?php echo e((string) $specPanel['lang']); ?>"
                       value="<?php echo e((string) ($__entries[0]['text'] ?? '')); ?>" class="w-full border rounded px-3 py-1.5 text-sm" aria-describedby="<?php echo e($__id); ?>_scope">
                <?php endif; ?>
            <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>

        <div class="border-t pt-4" data-testid="product-spec-legacy-map">
            <h4 class="text-sm font-medium text-gray-700"><?php echo e(__('pspec_legacy_title')); ?></h4>
            <p class="text-xs text-gray-500 mt-1 mb-2"><?php echo e(__('pspec_legacy_tip')); ?></p>
            <input type="hidden" name="__present_spec_map" value="1">
            <input type="hidden" name="spec_map" id="specMapInput" value="<?php echo e(json_encode((object) $specPanel['map'], JSON_UNESCAPED_UNICODE)); ?>">
            <div id="specLegacyMap" class="space-y-2"></div>
            <p id="specLegacyMessage" role="status" aria-live="polite" class="text-sm text-gray-600 mt-2"></p>
        </div>
    </div>
</section>
<script>
(function () {
    var defs = <?php echo json_encode($__mapDefs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var mapInput = document.getElementById('specMapInput');
    var map = {};
    try { map = JSON.parse(mapInput.value || '{}') || {}; } catch (e) { map = {}; }
    var text = {
        none: <?= jsString(__('pspec_legacy_none')) ?>,
        notMapped: <?= jsString(__('pspec_not_mapped')) ?>,
        mapTo: <?= jsString(__('pspec_map_to')) ?>,
        mappedTo: <?= jsString(__('pspec_mapped_to')) ?>,
        useValue: <?= jsString(__('pspec_use_legacy_value')) ?>,
        noOption: <?= jsString(__('pspec_no_matching_option')) ?>,
        noNumber: <?= jsString(__('pspec_no_matching_number')) ?>,
        filled: <?= jsString(__('pspec_filled_from_legacy')) ?>
    };
    function defByCode(code) {
        for (var i = 0; i < defs.length; i++) if (defs[i].code === code) return defs[i];
        return null;
    }
    // Legacy row name as stored: shape A key, shape B "name", shape C "key".
    function legacyRows() {
        var data = window.specsData || {};
        var rows = [];
        Object.keys(data).forEach(function (key) {
            var item = data[key];
            var name = key;
            var value = item;
            if (Array.isArray(data)) {
                name = item && typeof item === 'object' ? String(item.name || item.key || '') : '';
                value = item && typeof item === 'object' ? item.value : '';
            }
            if (name !== '') rows.push({ key: key, name: name, value: value === null || value === undefined ? '' : String(value) });
        });
        return rows;
    }
    function save(rows) {
        var names = rows.map(function (row) { return row.name; });
        var kept = {};
        Object.keys(map).forEach(function (name) { if (names.indexOf(name) !== -1 && defByCode(map[name])) kept[name] = map[name]; });
        map = kept;
        mapInput.value = JSON.stringify(map);
    }
    function message(value) { document.getElementById('specLegacyMessage').textContent = value; }
    function fillFrom(def, value) {
        var param = document.querySelector('[data-spec-param="' + def.code + '"]');
        if (!param) return;
        var plain = value.trim();
        if (def.type === 'option') {
            var wanted = plain.toLowerCase();
            var box = null;
            def.options.forEach(function (option) {
                var names = [option.code].concat(option.labels).map(function (s) { return String(s).trim().toLowerCase(); });
                if (!box && names.indexOf(wanted) !== -1) box = param.querySelector('input[type="checkbox"][value="' + option.code + '"]');
            });
            if (!box) { message(text.noOption); return; }
            box.checked = true;
            box.focus();
        } else if (def.type === 'number' || def.type === 'range') {
            var numbers = plain.match(/-?\d+(?:\.\d+)?/g) || [];
            var inputs = param.querySelectorAll('input[type="text"]');
            if (numbers.length < (def.type === 'range' ? 2 : 1)) { message(text.noNumber); return; }
            inputs[0].value = numbers[0];
            if (def.type === 'range') inputs[1].value = numbers[1];
            inputs[0].focus();
        } else if (def.type === 'text') {
            var input = param.querySelector('input[type="text"]');
            input.value = plain;
            input.focus();
        } else {
            return;
        }
        message(text.filled.replace('%s', def.label));
    }
    window.renderSpecLegacyMap = function () {
        var box = document.getElementById('specLegacyMap');
        var rows = legacyRows();
        save(rows);
        box.innerHTML = '';
        if (rows.length === 0) {
            box.innerHTML = '<p class="text-sm text-gray-500">' + text.none.replace(/</g, '&lt;') + '</p>';
        }
        rows.forEach(function (row, index) {
            var line = document.createElement('div');
            line.className = 'flex flex-wrap items-center gap-2 text-sm';
            line.dataset.legacyMapRow = row.name;
            var name = document.createElement('span');
            name.className = 'w-40 truncate text-gray-700';
            name.title = name.textContent = row.name;
            var value = document.createElement('span');
            value.className = 'flex-1 min-w-0 truncate text-gray-500';
            value.title = value.textContent = row.value;
            var select = document.createElement('select');
            select.className = 'border rounded px-2 py-1 text-sm';
            select.setAttribute('aria-label', text.mapTo + ' ' + row.name);
            select.add(new Option(text.notMapped, ''));
            defs.forEach(function (def) { select.add(new Option(def.label, def.code, false, map[row.name] === def.code)); });
            var use = document.createElement('button');
            use.type = 'button';
            use.className = 'text-primary hover:underline disabled:text-gray-400';
            use.textContent = text.useValue;
            use.disabled = !map[row.name] || row.value.trim() === '';
            select.addEventListener('change', function () {
                if (select.value === '') delete map[row.name];
                else map[row.name] = select.value;
                save(legacyRows());
                use.disabled = !map[row.name] || row.value.trim() === '';
                markRows();
                message('');
            });
            use.addEventListener('click', function () {
                var def = defByCode(map[row.name]);
                if (def) fillFrom(def, row.value);
            });
            line.append(name, value, select, use);
            box.appendChild(line);
        });
        markRows();
    };
    // Mapped rows stay in the legacy editor (nothing is deleted) but are shown as replaced by the parameter.
    function markRows() {
        document.querySelectorAll('#specsList [data-legacy-name]').forEach(function (row) {
            var badge = row.querySelector('.spec-mapped-badge');
            if (badge) badge.remove();
            var def = defByCode(map[row.dataset.legacyName] || '');
            row.classList.toggle('opacity-60', !!def);
            if (def) {
                badge = document.createElement('span');
                badge.className = 'spec-mapped-badge text-xs rounded bg-gray-100 px-1.5 py-0.5 text-gray-600 whitespace-nowrap';
                badge.textContent = text.mappedTo.replace('%s', def.label);
                row.insertBefore(badge, row.lastElementChild);
            }
        });
    }
})();
</script>
<?php
}
