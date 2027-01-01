<?php
/**
 * YikaiCMS - 产品设置
 *
 * PHP 8.0+
 */

declare(strict_types=1);

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/includes/currencies.php';   // commonCurrencies()：货币下拉的数据源
require_once ROOT_PATH . '/admin/includes/auth.php';

checkLogin();
requirePermission('edit_product');
if (isEnterpriseContentAdmin()) permissionDenied();

require_once ROOT_PATH . '/admin/includes/trans_pills.php';   // adminLangView / 语言切换器

// 视图语言：货币可按语言分设（多语言站中文版 ¥ / 英文版 $），沿用
// <key>_<lang> 后缀惯例；版式与规格预置是全局的，不分语言。
$_lang        = adminLangView();
$_defaultLang = $_lang['default'];
$_viewLang    = $_lang['view'];

// 保存设置
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    if (isset($_POST['catalog_product_page_size'])) {
        if (!validCatalogPageSize($_POST['catalog_product_page_size'])) error(__('catalog_page_size_invalid'), 422);
        settingModel()->saveBatch(['catalog_product_page_size' => $_POST['catalog_product_page_size']]);
    }
    settingModel()->set('product_layout', post('product_layout', 'sidebar'));
    settingModel()->set('show_price', post('show_price', '0'));
    // 2.4.0 询价入口：没有设置行时按开启（product_inquiry_cta.php），所以这里只认明确的 0 / 1
    foreach (['product_card_inquiry', 'product_inquiry_bar'] as $_ctaKey) {
        settingModel()->set($_ctaKey, post($_ctaKey, '1') === '0' ? '0' : '1');
    }
    // 2.4.0 首屏关键参数个数：0 = 不显示，其余 4–8；没有设置行时按 6（product_highlights.php）
    if (isset($_POST['product_key_specs'])) {
        $_keySpecs = (string) $_POST['product_key_specs'];
        settingModel()->set('product_key_specs', in_array($_keySpecs, ['0', '4', '5', '6', '7', '8'], true) ? $_keySpecs : '6');
    }
    settingModel()->set('product_spec_presets', trim((string) ($_POST['product_spec_presets'] ?? '')));

    // 货币：默认语言写 base 行，其它语言写 <key>_<lang>
    $_sfx = $_viewLang === $_defaultLang ? '' : ('_' . $_viewLang);
    $_sym = trim((string) ($_POST['currency_symbol'] ?? ''));
    $_dec = trim((string) ($_POST['currency_decimals'] ?? ''));
    if ($_dec !== '') {
        $_dec = (string) max(0, min(4, (int) $_dec));
    }
    settingModel()->set('currency_symbol' . $_sfx, mb_substr($_sym, 0, 8));
    settingModel()->set('currency_decimals' . $_sfx, $_dec);
    // 2.4.3：币种代码只给结构化数据用；「自定义」= 空，按符号判断，判断不出就不提供价格数据
    $_code = strtoupper(trim((string) ($_POST['currency_code'] ?? '')));
    settingModel()->set('currency_code' . $_sfx, in_array($_code, array_column(commonCurrencies(), 'code'), true) ? $_code : '');

    adminLog('setting', 'update', '更新产品设置');
    success();
}

// 当前视图下的货币值（用于回填表单）
$_curSfx     = $_viewLang === $_defaultLang ? '' : ('_' . $_viewLang);
$_curSymbol  = (string) config('currency_symbol' . $_curSfx, '');
$_curDecimal = (string) config('currency_decimals' . $_curSfx, '');
// 下拉里选中哪一项：存过代码用代码；没存过的按符号认，「$」这类有歧义的不替站长选
$_curCode    = (string) config('currency_code' . $_curSfx, '');
if ($_curCode === '' && $_curSymbol !== '') $_curCode = currencyCodeForSymbol($_curSymbol, $_viewLang);

$pageTitle = __('psetting_title');
$currentMenu = 'product_setting';

require_once ROOT_PATH . '/admin/includes/header.php';
require_once ROOT_PATH . '/admin/includes/product_nav.php';
?>

<?php /* Tab 导航 */ ?>

<?php /* 设置表单 */ ?>
<div class="bg-white rounded-lg shadow">
    <div class="p-6">
        <form id="settingForm" class="space-y-6 max-w-xl">
    <?php echo adminLangField(); ?>
            <div>
                <label for="catalog-page-size"><?= e(__('setting_catalog_product_page_size')) ?></label>
                <input id="catalog-page-size" type="number" min="1" max="100" step="1" name="catalog_product_page_size" value="<?= e((string) config('catalog_product_page_size', '')) ?>" class="border rounded px-4 py-2">
                <p class="text-sm text-gray-500"><?= e(__('setting_catalog_product_page_size_tip')) ?></p>
                <a href="/admin/setting.php?tab=pagination" class="text-primary"><?= e(__('setting_tab_pagination')) ?></a>
            </div>
            <?php /* 产品列表版式 */ ?>
            <div>
                <label class="font-medium text-gray-800"><?php echo e(__('psetting_layout')); ?></label>
                <p class="text-sm text-gray-500 mt-1 mb-3"><?php echo e(__('psetting_layout_tip')); ?></p>
                <?php $currentLayout = config('product_layout', 'sidebar'); ?>
                <div class="grid grid-cols-2 gap-4" id="layoutPicker">
                    <label class="relative cursor-pointer layout-option" data-value="sidebar">
                        <input type="radio" name="product_layout" value="sidebar" class="hidden" <?php echo $currentLayout === 'sidebar' ? 'checked' : ''; ?>>
                        <div class="border-2 rounded-lg p-4 transition <?php echo $currentLayout === 'sidebar' ? 'border-primary bg-blue-50' : 'border-gray-200 hover:border-gray-300'; ?>">
                            <div class="flex gap-2 mb-2 h-16">
                                <div class="w-1/4 bg-gray-300 rounded text-[10px] flex items-center justify-center text-gray-500"><?php echo e(__('admin_category')); ?></div>
                                <div class="flex-1 grid grid-cols-3 gap-1">
                                    <div class="bg-gray-200 rounded"></div>
                                    <div class="bg-gray-200 rounded"></div>
                                    <div class="bg-gray-200 rounded"></div>
                                    <div class="bg-gray-200 rounded"></div>
                                    <div class="bg-gray-200 rounded"></div>
                                    <div class="bg-gray-200 rounded"></div>
                                </div>
                            </div>
                            <div class="text-sm font-medium text-center <?php echo $currentLayout === 'sidebar' ? 'text-primary' : 'text-gray-700'; ?>"><?php echo e(__('psetting_layout_sidebar')); ?></div>
                        </div>
                    </label>
                    <label class="relative cursor-pointer layout-option" data-value="top">
                        <input type="radio" name="product_layout" value="top" class="hidden" <?php echo $currentLayout === 'top' ? 'checked' : ''; ?>>
                        <div class="border-2 rounded-lg p-4 transition <?php echo $currentLayout === 'top' ? 'border-primary bg-blue-50' : 'border-gray-200 hover:border-gray-300'; ?>">
                            <div class="mb-2 h-16">
                                <div class="flex gap-1 mb-1.5">
                                    <div class="h-3 bg-gray-300 rounded-full flex-1"></div>
                                    <div class="h-3 bg-gray-300 rounded-full flex-1"></div>
                                    <div class="h-3 bg-gray-200 rounded-full flex-1"></div>
                                    <div class="h-3 bg-gray-200 rounded-full flex-1"></div>
                                </div>
                                <div class="grid grid-cols-4 gap-1 flex-1">
                                    <div class="bg-gray-200 rounded h-full"></div>
                                    <div class="bg-gray-200 rounded h-full"></div>
                                    <div class="bg-gray-200 rounded h-full"></div>
                                    <div class="bg-gray-200 rounded h-full"></div>
                                </div>
                            </div>
                            <div class="text-sm font-medium text-center <?php echo $currentLayout === 'top' ? 'text-primary' : 'text-gray-700'; ?>"><?php echo e(__('psetting_layout_top')); ?></div>
                        </div>
                    </label>
                </div>
            </div>

            <hr>

            <?php /* 显示产品价格 */ ?>
            <div class="flex items-center justify-between">
                <div>
                    <label class="font-medium text-gray-800"><?php echo e(__('psetting_show_price')); ?></label>
                    <p class="text-sm text-gray-500 mt-1"><?php echo e(__('psetting_show_price_tip')); ?></p>
                </div>
                <label class="relative inline-flex items-center cursor-pointer">
                    <input type="hidden" name="show_price" value="0">
                    <input type="checkbox" name="show_price" value="1"
                           class="sr-only peer"
                           <?php echo config('show_price', '0') === '1' ? 'checked' : ''; ?>>
                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-primary/20 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-primary"></div>
                </label>
            </div>

            <hr>

            <?php /* 2.4.0 询价入口：产品卡片询价按钮、产品详情常驻询价条 */ ?>
            <div class="flex items-center justify-between">
                <div>
                    <label class="font-medium text-gray-800" for="product_card_inquiry"><?php echo e(__('psetting_card_inquiry')); ?></label>
                    <p class="text-sm text-gray-500 mt-1"><?php echo e(__('psetting_card_inquiry_tip')); ?></p>
                </div>
                <label class="relative inline-flex items-center cursor-pointer">
                    <input type="hidden" name="product_card_inquiry" value="0">
                    <input type="checkbox" name="product_card_inquiry" id="product_card_inquiry" value="1"
                           class="sr-only peer"
                           <?php echo (string) config('product_card_inquiry', '1') === '1' ? 'checked' : ''; ?>>
                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-primary/20 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-primary"></div>
                </label>
            </div>

            <div class="flex items-center justify-between">
                <div>
                    <label class="font-medium text-gray-800" for="product_inquiry_bar"><?php echo e(__('psetting_inquiry_bar')); ?></label>
                    <p class="text-sm text-gray-500 mt-1"><?php echo e(__('psetting_inquiry_bar_tip')); ?></p>
                </div>
                <label class="relative inline-flex items-center cursor-pointer">
                    <input type="hidden" name="product_inquiry_bar" value="0">
                    <input type="checkbox" name="product_inquiry_bar" id="product_inquiry_bar" value="1"
                           class="sr-only peer"
                           <?php echo (string) config('product_inquiry_bar', '1') === '1' ? 'checked' : ''; ?>>
                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-primary/20 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-primary"></div>
                </label>
            </div>

            <div class="flex items-center justify-between gap-4">
                <div>
                    <label class="font-medium text-gray-800" for="product_key_specs"><?php echo e(__('psetting_key_specs')); ?></label>
                    <p class="text-sm text-gray-500 mt-1"><?php echo e(__('psetting_key_specs_tip')); ?></p>
                </div>
                <?php $_keySpecsNow = (string) config('product_key_specs', '6'); ?>
                <select name="product_key_specs" id="product_key_specs" class="border rounded px-3 py-2">
                    <option value="0"<?php echo $_keySpecsNow === '0' ? ' selected' : ''; ?>><?php echo e(__('psetting_key_specs_off')); ?></option>
                    <?php foreach (['4', '5', '6', '7', '8'] as $_n): ?>
                    <option value="<?php echo $_n; ?>"<?php echo $_keySpecsNow === $_n ? ' selected' : ''; ?>><?php echo e(__('psetting_key_specs_count', ['count' => $_n])); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <hr>

            <?php /* 货币设置 */ ?>
            <div>
                <label class="font-medium text-gray-800"><?php echo e(__('psetting_currency')); ?></label>
                <p class="text-sm text-gray-500 mt-1 mb-3"><?php echo e(__('psetting_currency_tip')); ?></p>
                <?php echo renderAdminLangSwitcher($_viewLang, __('psetting_currency_lang_hint')); ?>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-2">
                    <div>
                        <label class="block text-sm text-gray-600 mb-1"><?php echo e(__('psetting_currency_pick')); ?></label>
                        <select id="currencyPick" name="currency_code" class="w-full border rounded px-4 py-2">
                            <option value=""><?php echo e(__('psetting_currency_custom')); ?></option>
                            <?php foreach (commonCurrencies() as $_c): ?>
                            <option value="<?php echo e($_c['code']); ?>"
                                    data-symbol="<?php echo e($_c['symbol']); ?>"
                                    data-decimals="<?php echo (int) $_c['decimals']; ?>"
                                    <?php echo $_curCode === $_c['code'] ? 'selected' : ''; ?>>
                                <?php echo e($_c['code'] . ' · ' . __($_c['name_key']) . ' · ' . $_c['symbol']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm text-gray-600 mb-1"><?php echo e(__('psetting_currency_symbol')); ?></label>
                        <input type="text" name="currency_symbol" maxlength="8" value="<?php echo e($_curSymbol); ?>"
                               class="w-full border rounded px-4 py-2" placeholder="<?php echo e(__('psetting_currency_symbol_ph')); ?>">
                    </div>
                    <div>
                        <label class="block text-sm text-gray-600 mb-1"><?php echo e(__('psetting_currency_decimals')); ?></label>
                        <input type="number" name="currency_decimals" min="0" max="4" value="<?php echo e($_curDecimal); ?>"
                               class="w-full border rounded px-4 py-2" placeholder="<?php echo e(__('psetting_currency_decimals_ph')); ?>">
                    </div>
                </div>
                <p class="text-xs text-gray-400 mt-2"><?php echo e(__('psetting_currency_pick_tip')); ?></p>
                <p class="text-xs text-gray-400 mt-1"><?php echo e(__('psetting_currency_code_tip')); ?></p>
                <p class="text-xs text-gray-400 mt-1"><?php echo e(__('psetting_currency_preview')); ?>
                    <span class="font-medium text-gray-700" id="currencyPreview"><?php echo formatPrice(1234.5); ?></span></p>
                <script>
                (function () {
                    // 选货币 → 自动填符号与小数位。小数位才是这个下拉的价值：日元/韩元/越南盾
                    // 是 0 位，客户多半不知道，填成 2 位就出现「¥1,234.00」这种一眼假的价格。
                    var pick = document.getElementById('currencyPick');
                    if (!pick) return;
                    var sym = document.querySelector('input[name="currency_symbol"]');
                    var dec = document.querySelector('input[name="currency_decimals"]');
                    var prev = document.getElementById('currencyPreview');

                    function render() {
                        if (!prev) return;
                        var s = (sym && sym.value) || '';
                        var d = dec && dec.value !== '' ? Math.max(0, Math.min(4, parseInt(dec.value, 10) || 0)) : 2;
                        prev.textContent = s === '' ? prev.textContent : s + (1234.5).toFixed(d).replace(/\B(?=(\d{3})+(?!\d))/, ',');
                    }
                    pick.addEventListener('change', function () {
                        var o = pick.options[pick.selectedIndex];
                        if (!o || !o.value) return;            // 「自定义」不覆盖已填内容
                        if (sym) sym.value = o.dataset.symbol || '';
                        if (dec) dec.value = o.dataset.decimals || '';
                        render();
                    });
                    // 手动改符号/小数位时，下拉退回「自定义」，避免显示与实际不符
                    [sym, dec].forEach(function (el) {
                        if (!el) return;
                        el.addEventListener('input', function () {
                            var o = pick.options[pick.selectedIndex];
                            if (o && o.value && (el === sym ? o.dataset.symbol !== el.value : o.dataset.decimals !== el.value)) {
                                pick.value = '';
                            }
                            render();
                        });
                    });
                })();
                </script>
            </div>

            <hr>

            <?php /* 结构化产品参数（2.3.4）：定义在单独的页面管理，与这里同一条权限规则 */ ?>
            <div class="flex items-start justify-between gap-4" data-testid="product-specs-link">
                <div>
                    <span class="font-medium text-gray-800"><?php echo e(__('pspec_title')); ?></span>
                    <p class="text-sm text-gray-500 mt-1"><?php echo e(__('pspec_settings_tip')); ?></p>
                </div>
                <a href="/admin/product_specs.php?lang=<?php echo e(rawurlencode($_viewLang)); ?>" class="shrink-0 border rounded px-4 py-2 text-sm text-primary hover:bg-gray-50 inline-flex items-center gap-1">
                    <i class="ti ti-adjustments-horizontal" aria-hidden="true"></i><?php echo e(__('pspec_manage')); ?>
                </a>
            </div>

            <hr>

            <?php /* 预置规格参数 */ ?>
            <div>
                <label class="font-medium text-gray-800"><?php echo __('admin_spec_presets'); ?></label>
                <p class="text-sm text-gray-500 mt-1 mb-3"><?php echo __('admin_spec_presets_tip'); ?></p>
                <textarea name="product_spec_presets" rows="7" class="w-full border rounded px-4 py-2 font-mono text-sm"
                          placeholder="<?php echo e(__('psetting_spec_ph')); ?>"><?php echo e((string) config('product_spec_presets', '')); ?></textarea>
                <p class="text-xs text-gray-400 mt-2"><?php echo __('admin_spec_presets_fmt'); ?></p>
            </div>

            <hr>

            <div class="flex justify-end">
                <button type="submit" class="bg-primary hover:bg-secondary text-white px-6 py-2 rounded inline-flex items-center gap-1">
                    <i class="ti ti-check text-base"></i>
                    <?php echo e(__('admin_save_settings')); ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
// 版式选择切换
document.querySelectorAll('.layout-option').forEach(function(label) {
    label.addEventListener('click', function() {
        document.querySelectorAll('.layout-option').forEach(function(item) {
            var box = item.querySelector('div');
            var text = item.querySelector('.text-sm');
            box.classList.remove('border-primary', 'bg-blue-50');
            box.classList.add('border-gray-200');
            text.classList.remove('text-primary');
            text.classList.add('text-gray-700');
        });
        var box = this.querySelector('div');
        var text = this.querySelector('.text-sm');
        box.classList.remove('border-gray-200');
        box.classList.add('border-primary', 'bg-blue-50');
        text.classList.remove('text-gray-700');
        text.classList.add('text-primary');
    });
});

document.getElementById('settingForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    const formData = new FormData(this);
    try {
        const response = await fetch('', { method: 'POST', body: formData, headers: {'X-Requested-With': 'XMLHttpRequest'} });
        const data = await safeJson(response);
        if (data.code === 0) {
            showMessage(<?= jsString(__('admin_saved')) ?>);
        } else {
            showMessage(data.msg, 'error');
        }
    } catch(err) {
        showMessage(<?php echo json_encode(__('admin_request_failed'), JSON_UNESCAPED_UNICODE); ?>, 'error');
    }
});
</script>

<?php adminModuleEnd(); require_once ROOT_PATH . '/admin/includes/footer.php'; ?>
