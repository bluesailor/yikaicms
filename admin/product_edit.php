<?php
/**
 * YikaiCMS - 产品编辑
 *
 * PHP 8.0+
 */

declare(strict_types=1);

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/admin/includes/auth.php';

checkLogin();
requirePermission('edit_product');

// 多语言翻译创建器：拦截 action=create_translation 的 POST
$langSwitcher = [
    'table' => 'products',
    'model' => productModel(),
    'title_field'   => 'title',
    'summary_field' => 'summary',
];
require_once ROOT_PATH . '/admin/includes/translate_action.php';
require_once ROOT_PATH . '/includes/ScheduledPublish.php';
require_once ROOT_PATH . '/includes/ProductEditDraft.php';

$id = getInt('id');
$product = null;

if ($id > 0) {
    $product = productModel()->find($id);
    if (!$product) {
        header('Location: /admin/product.php');
        exit;
    }
}

// 处理保存
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $saveMode = (string) post('product_save', 'apply');
    if (!in_array($saveMode, ['apply', 'draft', 'restore'], true)) error(__('admin_bad_params'));
    $postedType = post('product_type', 'custom');
    if (!in_array($postedType, ['standard', 'custom'], true)) $postedType = 'custom';
    $data = [
        'category_id' => postInt('category_id'),
        'title' => post('title'),
        'subtitle' => post('subtitle'),
        'slug' => post('slug'),
        'model' => post('model'),
        'cover' => post('cover'),
        'images' => post('images'),
        'summary' => post('summary'),
        'content' => is_string($_POST['content'] ?? null) ? $_POST['content'] : '',
        'specs' => post('specs'),
        'tags' => post('tags'),
        'product_type' => $postedType,
        'material' => trim(post('material')),
        'scene'    => trim(post('scene')),
        'is_top' => postInt('is_top'),
        'is_recommend' => postInt('is_recommend'),
        'is_hot' => postInt('is_hot'),
        'is_new' => postInt('is_new'),
        'status' => postInt('status', 1),
        'updated_at' => time(),
    ];

    // 仅在开启价格显示时更新价格字段
    if (config('show_price', '0') === '1') {
        $data['price'] = (float)($_POST['price'] ?? 0);
        $data['market_price'] = (float)($_POST['market_price'] ?? 0);
    }

    $isExisting = $id > 0;
    if (!$isExisting) {
        $data['created_at'] = time();
        $data['admin_id'] = $_SESSION['admin_id'];
        $data['lang'] = (string) get('lang', (string) config('site_lang', 'zh-CN'));
    }
    try {
        $id = ProductEditDraft::save($id, $data, (array) ($_POST['ext_fields'] ?? []), $saveMode, postInt('restore_revision'));
    } catch (ProductSpecError $e) {
        // Structured parameter value rejected (2.3.4): "<parameter>: <reason>" in the admin language.
        error($e->display(getLang()));
    } catch (InvalidArgumentException $e) {
        $key = $e->getMessage();
        error(__($key), in_array($key, ['prod_edit_draft_conflict', 'prod_edit_draft_stale'], true) ? 409 : 1);
    } catch (DomainException $e) {
        error($e->getMessage());
    }
    if ($saveMode === 'apply') {
        adminLog('product', $isExisting ? 'update' : 'create', 'Save product #' . $id);
    }
    success(['id' => $id]);
}

$productLive = $product;
$liveForm = $product ? ProductEditDraft::live($product) : null;
$draftRecord = $product ? contentRevisionModel()->productEditDraft($id) : null;
$activeDraft = $draftRecord && getInt('live') !== 1 ? ProductEditDraft::snapshot($draftRecord) : null;
$liveVersion = $liveForm ? ProductEditDraft::fingerprint($liveForm) : '';
$draftStale = $activeDraft && $activeDraft['base'] !== $liveVersion;
$productHistory = $product ? contentRevisionModel()->listFor('product_edit', $id) : [];
if ($activeDraft) {
    $product = array_replace($product, $activeDraft['fields']);
}

// 预置规格参数（产品设置里配置，每行 键|显示名|默认值）：新建预填、编辑可一键补齐
$specPresets = [];
foreach (preg_split('/\r\n|\r|\n/', (string) config('product_spec_presets', '')) ?: [] as $__pl) {
    $__pl = trim($__pl);
    if ($__pl === '') {
        continue;
    }
    [$__pk, $__plbl, $__pdv] = array_pad(explode('|', $__pl, 3), 3, '');
    $__pk = trim($__pk);
    if ($__pk !== '') {
        $specPresets[$__pk] = ['label' => trim($__plbl) !== '' ? trim($__plbl) : $__pk, 'value' => trim($__pdv)];
    }
}

// 编辑视图的语言：编辑现有 → 用该产品的 lang；新建 → 用 ?lang= 参数，没传则用源语言
$_defaultLang = (string) config('site_lang', 'zh-CN');
if ($product && !empty($product['lang'])) {
    $_editLang = (string) $product['lang'];
} else {
    $_editLang = (string) get('lang', $_defaultLang);
}

// 获取分类树（按当前编辑语言过滤，避免新建中文产品时下拉看见 EN/JA 分类）
$categories = productCategoryModel()->getFlatOptions(0, 0, $_editLang);

// 获取标签数据
$allTags = productModel()->getAllTags();
$hotTags = $allTags;
usort($hotTags, fn($a, $b) => $b['count'] - $a['count']);
$hotTags = array_slice($hotTags, 0, 15);
$recentTags = $allTags;
usort($recentTags, fn($a, $b) => $b['latest'] - $a['latest']);
$recentTags = array_slice($recentTags, 0, 10);

// 结构化参数面板（2.3.4）：显示工作草稿里的值；草稿早于 2.3.4（没有 specv）或没有草稿时显示已发布的值。
// 选项 / 数值 / 范围 / 是否 由同一产品的各语言版本共用，文本只属于当前语言。
$specPanel = null;
if (ProductSpecValues::ready()) {
    $__specSource = $activeDraft && array_key_exists('specv', $activeDraft) ? $activeDraft : ($liveForm ?? ['specv' => [], 'smap' => []]);
    $__specValues = [];
    foreach (ProductSpecValues::canonicalList($__specSource['specv'] ?? []) as $__entry) {
        $__specValues[$__entry['def']][] = $__entry;
    }
    $__specSiblings = 0;
    if ($productLive) {
        $__specKey = ProductSpecValues::productKey($productLive);
        $__specSiblings = (int) db()->fetchColumn('SELECT COUNT(*) FROM ' . DB_PREFIX
            . 'products WHERE (translation_group_id = ? OR id = ?) AND id <> ? AND deleted_at IS NULL', [$__specKey, $__specKey, $id]);
    }
    $specPanel = [
        'defs' => array_values(array_filter(ProductSpecDefs::all(), static fn (array $def): bool
            => (int) $def['status'] === 1 || isset($__specValues[$def['code']]))),
        'values' => $__specValues,
        'map' => ProductSpecValues::legacyMap($__specSource['smap'] ?? []),
        'siblings' => $__specSiblings,
        'legacy_draft' => $activeDraft && !array_key_exists('specv', $activeDraft),
        'lang' => $_editLang,
        'ui' => getLang(),
    ];
}

$pageTitle = $product ? __('prod_edit') : __('prod_add');
$currentMenu = 'product';

$langSwitcher['item']     = $productLive;
$langSwitcher['edit_url'] = '/admin/product_edit.php';
$langSwitcher['preview_edit_draft'] = $draftRecord !== null;

require_once ROOT_PATH . '/admin/includes/header.php';
?>

<?php require ROOT_PATH . '/admin/includes/lang_switcher_edit.php'; ?>

<form id="editForm" class="space-y-6">
    <?php if ($productLive): ?>
    <input type="hidden" name="product_live_version" value="<?php echo e($liveVersion); ?>">
    <input type="hidden" name="product_draft_version" value="<?php echo (int) ($draftRecord['id'] ?? 0); ?>">
    <input type="hidden" name="product_editing_draft" value="<?php echo $activeDraft ? 1 : 0; ?>">
    <?php if ($draftRecord): ?>
        <div class="bg-white border rounded p-4" role="status">
            <?php echo e(__($activeDraft ? ($draftStale ? 'prod_edit_draft_stale' : 'prod_edit_draft_open') : 'prod_edit_draft_available')); ?>
            <span class="text-sm text-gray-500"><?php echo e(date('Y-m-d H:i', (int) $draftRecord['created_at'])); ?></span>
            <a class="ms-2 underline" href="/admin/product_edit.php?id=<?php echo $id; ?><?php echo $activeDraft ? '&amp;live=1' : ''; ?>">
                <?php echo e(__($activeDraft ? 'prod_edit_current' : 'prod_edit_resume')); ?>
            </a>
        </div>
    <?php endif; ?>
    <?php endif; ?>
    <div class="flex flex-col lg:flex-row gap-6">
        <?php /* 主内容区 */ ?>
        <div class="flex-1 min-w-0 space-y-6">
            <div class="bg-white rounded-lg shadow p-6">
                <div class="space-y-4">
                    <div>
                        <label class="block text-gray-700 mb-1"><?php echo __('label_product_name'); ?> <span class="text-red-500">*</span></label>
                        <input type="text" name="title" value="<?php echo e($product['title'] ?? ''); ?>" required
                               class="w-full border rounded px-4 py-2 text-lg" placeholder="<?php echo e(__('prod_name_ph')); ?>">
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-gray-700 mb-1"><?php echo __('label_subtitle'); ?></label>
                            <input type="text" name="subtitle" value="<?php echo e($product['subtitle'] ?? ''); ?>"
                                   class="w-full border rounded px-4 py-2" placeholder="<?php echo __('optional'); ?>">
                        </div>
                        <div>
                            <label class="block text-gray-700 mb-1"><?php echo __('label_product_model'); ?></label>
                            <input type="text" name="model" value="<?php echo e($product['model'] ?? ''); ?>"
                                   class="w-full border rounded px-4 py-2" placeholder="<?php echo __('optional'); ?>">
                        </div>
                    </div>

                    <div>
                        <label class="block text-gray-700 mb-1"><?php echo __('label_product_summary'); ?></label>
                        <textarea name="summary" rows="3" class="w-full border rounded px-4 py-2"
                                  placeholder="<?php echo e(__('prod_summary_ph')); ?>"><?php echo e($product['summary'] ?? ''); ?></textarea>
                    </div>

                    <div>
                        <label class="block text-gray-700 mb-1"><?php echo __('label_product_detail'); ?></label>
                        <div id="toolbar-container" class="border border-b-0 rounded-t-lg bg-gray-50"></div>
                        <div id="editor-container" class="border rounded-b-lg" style="min-height: 400px;"></div>
                        <input type="hidden" name="content" id="contentInput">
                    </div>

                    <?php require_once ROOT_PATH . '/admin/includes/product_spec_panel.php'; renderProductSpecPanel($specPanel); ?>

                    <?php
                    // 新建产品：用预置参数预填（键→默认值）；编辑：保留已存数据
                    $__specsInit = (string) ($product['specs'] ?? '');
                    if ($__specsInit === '' || $__specsInit === '{}') {
                        $__specsInit = $specPresets
                            ? json_encode(array_map(static fn($p) => $p['value'], $specPresets), JSON_UNESCAPED_UNICODE)
                            : '{}';
                    }
                    // 默认折叠：已填有值的产品自动展开（有内容就该看见），全空/新建保持收起不占版面
                    $__specsFilled = 0;
                    foreach ((array) (json_decode($__specsInit, true) ?: []) as $__sv) {
                        $___specValueFilled = is_array($__sv)
                            ? (bool) array_filter($__sv, static fn(mixed $v): bool => is_scalar($v)
                                ? trim((string) $v) !== ''
                                : !empty($v))
                            : trim((string) $__sv) !== '';
                        if ($___specValueFilled) {
                            $__specsFilled++;
                        }
                    }
                    ?>
                    <details class="group border rounded-lg"<?php echo $__specsFilled > 0 ? ' open' : ''; ?>>
                        <summary class="flex items-center justify-between px-4 py-3 cursor-pointer list-none text-gray-700 hover:text-primary transition">
                            <span><?php echo __('admin_product_specs'); ?>
                                <span id="specsCount" class="text-xs text-gray-400 ml-1"><?php echo $__specsFilled > 0 ? "（{$__specsFilled}）" : ''; ?></span>
                            </span>
                            <i class="ti ti-chevron-down text-gray-400 transition-transform group-open:rotate-180"></i>
                        </summary>
                        <div class="px-4 pb-4">
                            <input type="hidden" name="specs" id="specsInput" value="<?php echo e($__specsInit); ?>">
                            <div id="specsList" class="space-y-2 mb-3"></div>
                            <div id="specForm" hidden class="border rounded p-3 mb-3">
                                <div class="flex flex-wrap gap-2">
                                    <label class="flex-1 text-sm"><?php echo e(__('admin_spec_key')); ?>
                                        <input type="text" id="newSpecKey" class="block w-full border rounded px-3 py-1.5" onkeydown="specFormKeydown(event)">
                                    </label>
                                    <label class="flex-1 text-sm"><?php echo e(__('admin_spec_value')); ?>
                                        <input type="text" id="newSpecValue" class="block w-full border rounded px-3 py-1.5" onkeydown="specFormKeydown(event)">
                                    </label>
                                </div>
                                <div class="flex gap-3 mt-2">
                                    <button type="button" onclick="commitSpecRow()" class="text-sm text-primary hover:underline"><?php echo e(__('admin_add_spec')); ?></button>
                                    <button type="button" onclick="cancelSpecRow()" class="text-sm text-gray-500 hover:underline"><?php echo e(__('admin_cancel')); ?></button>
                                </div>
                            </div>
                            <p id="specError" role="status" aria-live="polite" class="text-sm text-red-600 mb-2"></p>
                            <button type="button" onclick="addSpecRow()" class="text-sm text-primary hover:underline">+ <?php echo __('admin_add_spec'); ?></button>
                            <?php if ($specPresets): ?>
                            <button type="button" onclick="fillSpecPresets()" class="text-sm text-primary hover:underline ml-3"><i class="ti ti-list-check"></i> <?php echo __('admin_spec_fill_preset'); ?></button>
                            <?php endif; ?>
                        </div>
                    </details>
                </div>
            </div>

            <?php /* 图片画廊（多图，lightbox 前端展示） */ ?>
            <div class="bg-white rounded-lg shadow p-6">
                <h2 class="font-bold text-gray-800 mb-2"><?php echo e(__('prod_gallery')); ?></h2>
                <p class="text-xs text-gray-500 mb-3"><?php echo e(__('prod_gallery_tip')); ?></p>
                <input type="hidden" name="images" id="imagesInput" value="<?php echo e($product['images'] ?? ''); ?>">
                <div id="galleryPreview" class="grid grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-3 mb-3"></div>
                <div class="flex gap-2">
                    <button type="button" onclick="uploadGalleryImage()"
                            class="bg-gray-500 hover:bg-gray-600 text-white px-4 py-2 rounded text-sm inline-flex items-center gap-1">
                        <i class="ti ti-plus text-base"></i>
                        <?php echo e(trim(__('admin_upload_image')) . ' ' . trim(__('prod_multi_select'))); ?>
                    </button>
                    <button type="button" onclick="pickGalleryFromMedia()"
                            class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded text-sm inline-flex items-center gap-1">
                        <i class="ti ti-photo text-base"></i>
                        <?php echo __('admin_media_library'); ?>
                    </button>
                </div>
            </div>

            <?php /* 扩展字段（2.0.4：产品也能填；按产品分类挂载的字段随分类切换显隐） */ ?>
            <?php
            require_once ROOT_PATH . '/admin/includes/extfield_helpers.php';
            efRenderFields('product', (int) $id, ['term_id' => (int) ($product['category_id'] ?? 0), 'term_input' => '#categoryIdInput', 'values' => $activeDraft['ext'] ?? null]);
            ?>
        </div>

        <?php /* 侧边栏 */ ?>
        <div class="w-full lg:w-80 flex-shrink-0 space-y-6">
            <div class="bg-white rounded-lg shadow p-6">
                <h2 class="font-bold text-gray-800 mb-4"><?php echo __('label_publish_settings'); ?></h2>
                <div class="space-y-4">
                    <div>
                        <label class="block text-gray-700 mb-2"><?php echo __('label_category'); ?></label>
                        <input type="hidden" name="category_id" id="categoryIdInput" value="<?php echo (int)($product['category_id'] ?? 0); ?>">
                        <div class="border rounded p-3 max-h-60 overflow-y-auto space-y-1" id="categoryTree">
                            <?php
                            $currentCatId = (int)($product['category_id'] ?? 0);
                            $checkedIds = [];
                            if ($currentCatId > 0) {
                                $checkedIds[] = $currentCatId;
                                $tmpId = $currentCatId;
                                foreach (array_reverse($categories) as $c) {
                                    if ((int)$c['id'] === $tmpId && (int)$c['parent_id'] > 0) {
                                        $checkedIds[] = (int)$c['parent_id'];
                                        $tmpId = (int)$c['parent_id'];
                                    }
                                }
                            }
                            foreach ($categories as $cat):
                                $isChecked = in_array((int)$cat['id'], $checkedIds);
                                $ml = (int)($cat['_level'] ?? 0) * 20;
                            ?>
                            <label class="flex items-center gap-2 py-1 px-1 rounded hover:bg-gray-50 cursor-pointer" style="margin-left: <?php echo $ml; ?>px;">
                                <input type="checkbox" class="cat-checkbox rounded"
                                       value="<?php echo $cat['id']; ?>"
                                       data-parent="<?php echo (int)$cat['parent_id']; ?>"
                                       <?php echo $isChecked ? 'checked' : ''; ?>>
                                <span class="text-sm <?php echo (int)($cat['_level'] ?? 0) === 0 ? 'font-medium text-gray-800' : 'text-gray-600'; ?>">
                                    <?php echo e($cat['name']); ?>
                                </span>
                            </label>
                            <?php endforeach; ?>
                            <?php if (empty($categories)): ?>
                            <div class="text-sm text-gray-400 text-center py-2"><?php echo __('empty_no_category'); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div>
                        <label class="block text-gray-700 mb-1"><?php echo __('admin_slug'); ?> (Slug)</label>
                        <input type="text" name="slug" value="<?php echo e($product['slug'] ?? ''); ?>"
                               class="w-full border rounded px-4 py-2" placeholder="<?php echo e(__('prod_slug_ph')); ?>">
                        <label for="productCustomUrl" class="block text-gray-700 mt-4 mb-1"><?php echo e(__('product_url_label')); ?></label>
                        <input type="text" id="productCustomUrl" name="custom_url" value="<?php echo e($activeDraft['route'] ?? $liveForm['route'] ?? ''); ?>"
                               class="w-full border rounded px-4 py-2" placeholder="/footmaster/gd-60/" maxlength="1500">
                        <p class="text-xs text-gray-500 mt-1"><?php echo e(__('product_url_hint')); ?></p>
                    </div>

                    <?php if (getLang() === 'ja'): /* 日语版专用：商品类型 / 素材 / 使用场景 */ ?>
                    <div>
                        <label class="block text-gray-700 mb-2">商品類型</label>
                        <?php $ptype = $product['product_type'] ?? 'custom'; ?>
                        <div class="grid grid-cols-2 gap-2">
                            <label class="flex items-start gap-2 border rounded-lg p-3 cursor-pointer hover:bg-gray-50 <?php echo $ptype === 'standard' ? 'border-primary bg-blue-50' : 'border-gray-200'; ?>">
                                <input type="radio" name="product_type" value="standard" class="mt-1" <?php echo $ptype === 'standard' ? 'checked' : ''; ?>>
                                <div>
                                    <div class="text-sm font-medium text-gray-800">標準製品</div>
                                    <div class="text-xs text-gray-500 mt-0.5">既製品・定型文言。そのまま注文できます</div>
                                </div>
                            </label>
                            <label class="flex items-start gap-2 border rounded-lg p-3 cursor-pointer hover:bg-gray-50 <?php echo $ptype === 'custom' ? 'border-primary bg-blue-50' : 'border-gray-200'; ?>">
                                <input type="radio" name="product_type" value="custom" class="mt-1" <?php echo $ptype === 'custom' ? 'checked' : ''; ?>>
                                <div>
                                    <div class="text-sm font-medium text-gray-800">オーダー製作</div>
                                    <div class="text-xs text-gray-500 mt-0.5">オーダー品。文字・サイズをご相談いただけます</div>
                                </div>
                            </label>
                        </div>
                    </div>

                    <div>
                        <label class="block text-gray-700 mb-1">素材 (Material)</label>
                        <?php
                        $materialOptions = ['木材', 'アクリル', 'アルミ複合板', 'ステンレス', '複合板', 'その他'];
                        $curMaterial = $product['material'] ?? '';
                        ?>
                        <input type="text" name="material" value="<?php echo e($curMaterial); ?>"
                               list="materialList"
                               class="w-full border rounded px-4 py-2" placeholder="例：木材、アクリル、ステンレス">
                        <datalist id="materialList">
                            <?php foreach ($materialOptions as $opt): ?>
                            <option value="<?php echo e($opt); ?>">
                            <?php endforeach; ?>
                        </datalist>
                        <p class="text-xs text-gray-400 mt-1">公開サイトの「素材で絞り込み」に使用します。自由入力も候補からの選択も可能です</p>
                    </div>

                    <div>
                        <label class="block text-gray-700 mb-1">使用シーン (Scene)</label>
                        <?php
                        $sceneOptions = ['オフィス', '店舗', 'レストラン', 'カフェ', '美容院', 'クリニック', '住宅'];
                        $curScene = $product['scene'] ?? '';
                        ?>
                        <input type="text" name="scene" value="<?php echo e($curScene); ?>"
                               list="sceneList"
                               class="w-full border rounded px-4 py-2" placeholder="例：オフィス、店舗、住宅">
                        <datalist id="sceneList">
                            <?php foreach ($sceneOptions as $opt): ?>
                            <option value="<?php echo e($opt); ?>">
                            <?php endforeach; ?>
                        </datalist>
                        <p class="text-xs text-gray-400 mt-1">公開サイトの「使用シーンで絞り込み」に使用します</p>
                    </div>
                    <?php endif; /* lang === ja */ ?>

                    <div>
                        <label class="block text-gray-700 mb-1"><?php echo __('label_publish_status'); ?></label>
                        <select name="status" id="productStatus" class="w-full border rounded px-4 py-2" data-testid="product-status">
                            <option value="1" <?php echo ($product['status'] ?? 1) == 1 ? 'selected' : ''; ?>><?php echo __('status_on'); ?></option>
                            <option value="0" <?php echo ($product['status'] ?? 1) == 0 ? 'selected' : ''; ?>><?php echo __('status_off'); ?></option>
                            <option value="3" <?php echo ($product['status'] ?? 1) == 3 ? 'selected' : ''; ?>><?php echo __('prod_status_scheduled'); ?></option>
                        </select>
                    </div>

                    <div id="productPublishTimeBox">
                        <label class="block text-gray-700 mb-1"><?php echo __('prod_publish_time'); ?></label>
                        <input type="datetime-local" name="publish_time" id="productPublishTime" data-testid="product-publish-time"
                               value="<?php echo e($activeDraft['time'] ?? $liveForm['time'] ?? ''); ?>"
                               class="w-full border rounded px-4 py-2">
                        <p id="productPublishHint" class="text-xs text-orange-500 mt-1 hidden" data-testid="product-schedule-hint"
                           data-scheduled="<?php echo e(__('prod_scheduled_hint')); ?>"
                           data-future="<?php echo e(__('prod_future_time_hint')); ?>"></p>
                    </div>
                    <script>
                    (function () {
                        // 与保存规则一致：定时需要时间；「上架」配未来时间仍立即上架，提示想到点上架就选「定时上架」
                        var sel = document.getElementById('productStatus');
                        var time = document.getElementById('productPublishTime');
                        var hint = document.getElementById('productPublishHint');
                        if (!sel || !time || !hint) return;
                        function sync() {
                            var future = time.value !== '' && new Date(time.value).getTime() > Date.now();
                            var text = sel.value === '3' ? hint.dataset.scheduled : (sel.value === '1' && future ? hint.dataset.future : '');
                            time.required = sel.value === '3';
                            hint.textContent = text;
                            hint.classList.toggle('hidden', text === '');
                        }
                        sel.addEventListener('change', sync);
                        time.addEventListener('input', sync);
                        sync();
                    })();
                    </script>

                    <div class="flex flex-wrap gap-4">
                        <label class="flex items-center gap-2">
                            <input type="checkbox" name="is_top" value="1"
                                   <?php echo ($product['is_top'] ?? 0) ? 'checked' : ''; ?>>
                            <span><?php echo __('admin_top'); ?></span>
                        </label>
                        <label class="flex items-center gap-2">
                            <input type="checkbox" name="is_recommend" value="1"
                                   <?php echo ($product['is_recommend'] ?? 0) ? 'checked' : ''; ?>>
                            <span><?php echo __('admin_recommend'); ?></span>
                        </label>
                        <label class="flex items-center gap-2">
                            <input type="checkbox" name="is_hot" value="1"
                                   <?php echo ($product['is_hot'] ?? 0) ? 'checked' : ''; ?>>
                            <span><?php echo __('admin_hot'); ?></span>
                        </label>
                        <label class="flex items-center gap-2">
                            <input type="checkbox" name="is_new" value="1"
                                   <?php echo ($product['is_new'] ?? 0) ? 'checked' : ''; ?>>
                            <span><?php echo __('status_new'); ?></span>
                        </label>
                    </div>
                </div>
            </div>

            <?php
            // 起订量与价格区间（2.4.0）：工作草稿里有 offer 用草稿的值，否则用已发布的值；留空 = 前台不显示
            $__offer = $activeDraft && is_array($activeDraft['offer'] ?? null) ? array_replace(ProductOffer::blank(), $activeDraft['offer'])
                : ($liveForm['offer'] ?? ProductOffer::blank());
            ?>
            <div class="bg-white rounded-lg shadow p-6" data-testid="product-offer-panel">
                <h2 class="font-bold text-gray-800 mb-1"><?php echo e(__('prod_offer_settings')); ?></h2>
                <p class="text-sm text-gray-500 mb-4"><?php echo e(__('prod_offer_tip')); ?></p>
                <input type="hidden" name="<?php echo ProductOffer::PRESENT_MOQ; ?>" value="1">
                <div class="grid grid-cols-3 gap-3">
                    <div class="col-span-2">
                        <label for="offerMoq" class="block text-gray-700 mb-1"><?php echo e(__('prod_moq')); ?></label>
                        <input type="text" inputmode="decimal" id="offerMoq" name="offer_moq" value="<?php echo e($__offer['moq']); ?>" maxlength="13"
                               class="w-full border rounded px-4 py-2" placeholder="<?php echo e(__('prod_moq_ph')); ?>">
                    </div>
                    <div>
                        <label for="offerMoqUnit" class="block text-gray-700 mb-1"><?php echo e(__('prod_moq_unit')); ?></label>
                        <input type="text" id="offerMoqUnit" name="offer_moq_unit" value="<?php echo e($__offer['moq_unit']); ?>" maxlength="<?php echo ProductOffer::MAX_UNIT; ?>"
                               class="w-full border rounded px-4 py-2" placeholder="<?php echo e(__('prod_moq_unit_ph')); ?>">
                    </div>
                </div>
                <?php if (config('show_price', '0') === '1'): ?>
                <input type="hidden" name="<?php echo ProductOffer::PRESENT_PRICE; ?>" value="1">
                <div class="mt-4">
                    <label for="offerPriceRange" class="block text-gray-700 mb-1"><?php echo e(__('prod_price_range')); ?></label>
                    <input type="text" id="offerPriceRange" name="offer_price_range" value="<?php echo e($__offer['price_range']); ?>" maxlength="<?php echo ProductOffer::MAX_PRICE_RANGE; ?>"
                           class="w-full border rounded px-4 py-2" placeholder="<?php echo e(__('prod_price_range_ph')); ?>">
                </div>
                <?php endif; ?>
            </div>

            <?php if (config('show_price', '0') === '1'): ?>
            <div class="bg-white rounded-lg shadow p-6">
                <h2 class="font-bold text-gray-800 mb-4"><?php echo e(__('prod_price_settings')); ?></h2>
                <div class="space-y-4">
                    <div>
                        <label class="block text-gray-700 mb-1"><?php echo e(__('prod_price')); ?></label>
                        <input type="number" step="0.01" name="price" value="<?php echo $product['price'] ?? ''; ?>"
                               class="w-full border rounded px-4 py-2" placeholder="<?php echo e(__('prod_price_ph')); ?>">
                    </div>
                    <div>
                        <label class="block text-gray-700 mb-1"><?php echo __('label_market_price'); ?></label>
                        <input type="number" step="0.01" name="market_price" value="<?php echo $product['market_price'] ?? ''; ?>"
                               class="w-full border rounded px-4 py-2" placeholder="<?php echo e(__('prod_market_price_ph')); ?>">
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div class="bg-white rounded-lg shadow p-6">
                <h2 class="font-bold text-gray-800 mb-4"><?php echo __('label_product_images'); ?></h2>
                <div class="space-y-4">
                    <div>
                        <label class="block text-gray-700 mb-1"><?php echo e(__('admin_cover')); ?></label>
                        <input type="text" name="cover" id="coverInput"
                               value="<?php echo e($product['cover'] ?? ''); ?>"
                               class="w-full border rounded px-3 py-2 text-sm" placeholder="<?php echo __('label_image_url'); ?>">
                        <div class="flex gap-2 mt-2">
                            <button type="button" onclick="uploadCover()"
                                    class="flex-1 bg-gray-500 hover:bg-gray-600 text-white py-2 rounded text-sm inline-flex items-center justify-center gap-1">
                                <i class="ti ti-upload text-base"></i>
                                <?php echo __('admin_upload_image'); ?></button>
                            <button type="button" onclick="pickCoverFromMedia()"
                                    class="flex-1 bg-blue-500 hover:bg-blue-600 text-white py-2 rounded text-sm inline-flex items-center justify-center gap-1">
                                <i class="ti ti-photo text-base"></i>
                                <?php echo __("admin_media_library"); ?></button>
                        </div>
                        <div id="coverPreview" class="mt-2">
                            <?php if (!empty($product['cover'])): ?>
                            <img src="<?php echo e($product['cover']); ?>" class="w-full rounded">
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="bg-white rounded-lg shadow p-6">
                <h2 class="font-bold text-gray-800 mb-4"><?php echo __('label_product_tags'); ?></h2>
                <div class="space-y-3">
                    <div>
                        <input type="text" name="tags" id="tagsInput" value="<?php echo e($product['tags'] ?? ''); ?>"
                               class="w-full border rounded px-4 py-2" placeholder="<?php echo __('label_tags_hint'); ?>">
                    </div>
                    <div id="selectedTags" class="flex flex-wrap gap-1.5"></div>
                    <?php if (!empty($hotTags)): ?>
                    <div>
                        <p class="text-xs text-gray-400 mb-1.5"><?php echo e(__('prod_hot_tags')); ?></p>
                        <div class="flex flex-wrap gap-1.5">
                            <?php foreach ($hotTags as $t): ?>
                            <button type="button" onclick="toggleTag(this)" data-tag="<?php echo e($t['tag']); ?>"
                                    class="tag-btn text-xs border rounded-full px-2.5 py-0.5 hover:border-primary hover:text-primary transition">
                                <?php echo e($t['tag']); ?><span class="text-gray-300 ml-0.5"><?php echo $t['count']; ?></span>
                            </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php
                    // 最近标签去掉与热门重复的
                    $hotTagNames = array_column($hotTags, 'tag');
                    $uniqueRecent = array_filter($recentTags, fn($t) => !in_array($t['tag'], $hotTagNames));
                    ?>
                    <?php if (!empty($uniqueRecent)): ?>
                    <div>
                        <p class="text-xs text-gray-400 mb-1.5"><?php echo e(__('prod_recent_tags')); ?></p>
                        <div class="flex flex-wrap gap-1.5">
                            <?php foreach ($uniqueRecent as $t): ?>
                            <button type="button" onclick="toggleTag(this)" data-tag="<?php echo e($t['tag']); ?>"
                                    class="tag-btn text-xs border rounded-full px-2.5 py-0.5 hover:border-primary hover:text-primary transition">
                                <?php echo e($t['tag']); ?>
                            </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

        </div>
    </div>

    <?php if ($productHistory !== []): ?>
    <details class="bg-white border rounded p-4">
        <summary><?php echo e(__('revision_history')); ?></summary>
        <ul class="space-y-2 mt-3">
            <?php foreach ($productHistory as $version): ?>
            <li class="flex flex-wrap items-center gap-3">
                <span><?php echo e(date('Y-m-d H:i:s', (int) $version['created_at'])); ?></span>
                <span><?php echo e((string) $version['summary']); ?></span>
                <a class="underline" target="_blank" rel="noopener" href="/admin/draft_preview.php?type=products&amp;id=<?php echo $id; ?>&amp;revision=<?php echo (int) $version['id']; ?>"><?php echo e(__('revision_preview')); ?></a>
                <button type="submit" name="restore_revision" value="<?php echo (int) $version['id']; ?>" formnovalidate class="border rounded px-3 py-1">
                    <?php echo e(__('prod_edit_restore_draft')); ?>
                </button>
            </li>
            <?php endforeach; ?>
        </ul>
    </details>
    <?php endif; ?>
    <?php /* 底部 sticky 操作栏 */ ?>
    <div class="sticky bottom-0 z-30 -mx-6 -mb-6 mt-8 bg-white border-t shadow-[0_-4px_12px_rgba(0,0,0,0.05)] px-6 py-3">
        <div class="flex flex-wrap gap-3 justify-end items-center">
            <span class="text-xs text-gray-400 mr-auto hidden sm:inline"><?php echo e(__($productLive ? 'prod_edit_draft_tip' : 'prod_confirm_before_save')); ?></span>
            <a href="/admin/product.php" class="px-5 py-2 border rounded hover:bg-gray-100 transition inline-flex items-center gap-1 text-sm">
                <i class="ti ti-arrow-left text-base"></i>
                <?php echo __('admin_back'); ?>
            </a>
            <?php if ($draftRecord): ?>
            <a href="/admin/draft_preview.php?type=products&amp;id=<?php echo $id; ?>&amp;edit_draft=1" target="_blank" rel="noopener" class="px-5 py-2 border rounded">
                <?php echo e(__('prod_edit_preview_draft')); ?>
            </a>
            <?php endif; ?>
            <?php if ($productLive): ?>
            <button type="submit" name="product_save" value="draft" formnovalidate class="px-5 py-2 bg-primary text-white rounded">
                <?php echo e(__('prod_edit_save_draft')); ?>
            </button>
            <?php endif; ?>
            <button type="submit" name="product_save" value="apply" <?php echo $draftStale ? 'disabled' : ''; ?> class="px-5 py-2 border rounded transition inline-flex items-center gap-1 text-sm font-medium">
                <i class="ti ti-check text-base"></i>
                <?php echo e(__($activeDraft ? 'prod_edit_apply_draft' : ($productLive ? 'prod_edit_update_current' : 'btn_save'))); ?>
            </button>
        </div>
    </div>
</form>

<input type="file" id="coverFileInput" class="hidden" accept="image/*">
<input type="file" id="galleryFileInput" class="hidden" accept="image/*" multiple>

<script>
function uploadCover() {
    document.getElementById('coverFileInput').click();
}

document.getElementById('coverFileInput').addEventListener('change', async function() {
    if (!this.files[0]) return;

    const formData = new FormData();
    formData.append('file', this.files[0]);
    formData.append('type', 'images');

    try {
        const response = await fetch((window.YK_BASE || '') + '/admin/upload.php', { method: 'POST', body: formData });
        const data = await safeJson(response);

        if (data.code === 0) {
            document.getElementById('coverInput').value = data.data.url;
            document.getElementById('coverPreview').innerHTML = '';
            const coverImg = document.createElement('img');
            coverImg.src = data.data.url;
            coverImg.className = 'w-full rounded';
            document.getElementById('coverPreview').appendChild(coverImg);
            showMessage(<?= jsString(__('admin_success')) ?>);
        } else {
            showMessage(data.msg, 'error');
        }
    } catch (err) {
        showMessage(<?= jsString(__('admin_fail')) ?>, 'error');
    }

    this.value = '';
});

function pickCoverFromMedia() {
    openMediaPicker(function(url) {
        document.getElementById('coverInput').value = url;
        document.getElementById('coverPreview').innerHTML = '';
        var coverImg = document.createElement('img');
        coverImg.src = url;
        coverImg.className = 'w-full rounded';
        document.getElementById('coverPreview').appendChild(coverImg);
    });
}

// === 多图ギャラリー管理 ===
// 兼容读取：JSON 数组 / 换行分隔 / 历史的 || 分隔
function parseGalleryInput(raw) {
    raw = (raw || '').trim();
    if (!raw) return [];
    try {
        var arr = JSON.parse(raw);
        if (Array.isArray(arr)) return arr.filter(Boolean);
    } catch(e) {}
    if (raw.indexOf('||') !== -1) return raw.split('||').filter(Boolean);
    return raw.split(/\r?\n/).map(function(s){return s.trim();}).filter(Boolean);
}
var galleryImages = parseGalleryInput(document.getElementById('imagesInput').value);

function syncGallery() {
    // 统一存 JSON 数组
    document.getElementById('imagesInput').value = JSON.stringify(galleryImages);
    renderGallery();
}

function renderGallery() {
    var box = document.getElementById('galleryPreview');
    if (!box) return;
    if (galleryImages.length === 0) {
        box.innerHTML = ('<div class="col-span-full text-sm text-gray-400 py-8 text-center border-2 border-dashed border-gray-300 rounded">' + <?= jsString(e(__('admin_gallery_empty'))) ?> + '</div>');
        return;
    }
    box.innerHTML = galleryImages.map(function(url, i) {
        var safe = url.replace(/"/g, '&quot;');
        return '<div class="relative group aspect-square bg-gray-100 rounded overflow-hidden" draggable="true" data-index="' + i + '">' +
               '  <img src="' + safe + '" class="w-full h-full object-cover pointer-events-none">' +
               '  <div class="absolute inset-0 bg-black/50 opacity-0 group-hover:opacity-100 transition flex items-center justify-center gap-1">' +
               (i > 0 ? '    <button type="button" onclick="galleryMove(' + i + ',-1)" class="text-white bg-gray-700/80 hover:bg-gray-600 rounded w-7 h-7 text-sm" title="<?php echo e(__('admin_move_left')); ?>">←</button>' : '') +
               (i < galleryImages.length - 1 ? '    <button type="button" onclick="galleryMove(' + i + ',1)" class="text-white bg-gray-700/80 hover:bg-gray-600 rounded w-7 h-7 text-sm" title="<?php echo e(__('admin_move_right')); ?>">→</button>' : '') +
               '    <button type="button" onclick="removeGalleryImage(' + i + (')" class="text-white bg-red-500 hover:bg-red-600 rounded w-7 h-7 text-sm" title="' + <?= jsString(__('btn_delete')) ?> + '">×</button>') +
               '  </div>' +
               '  <div class="absolute top-1 left-1 bg-black/60 text-white text-xs px-1.5 py-0.5 rounded pointer-events-none">' + (i + 1) + '</div>' +
               '</div>';
    }).join('');
    // 拖拽排序
    box.querySelectorAll('[draggable="true"]').forEach(function(el) {
        el.addEventListener('dragstart', function(e) { e.dataTransfer.setData('text/plain', el.dataset.index); el.style.opacity='0.4'; });
        el.addEventListener('dragend', function() { el.style.opacity='1'; });
        el.addEventListener('dragover', function(e) { e.preventDefault(); el.style.outline='2px solid #3b82f6'; });
        el.addEventListener('dragleave', function() { el.style.outline=''; });
        el.addEventListener('drop', function(e) {
            e.preventDefault(); el.style.outline='';
            var from = parseInt(e.dataTransfer.getData('text/plain'), 10);
            var to = parseInt(el.dataset.index, 10);
            if (!isNaN(from) && !isNaN(to) && from !== to) {
                var item = galleryImages.splice(from, 1)[0];
                galleryImages.splice(to, 0, item);
                syncGallery();
            }
        });
    });
}

function galleryMove(i, dir) {
    var j = i + dir;
    if (j < 0 || j >= galleryImages.length) return;
    var tmp = galleryImages[i];
    galleryImages[i] = galleryImages[j];
    galleryImages[j] = tmp;
    syncGallery();
}

function addGalleryImage(url) {
    galleryImages.push(url);
    syncGallery();
}

function removeGalleryImage(i) {
    galleryImages.splice(i, 1);
    syncGallery();
}

function uploadGalleryImage() {
    var input = document.createElement('input');
    input.type = 'file'; input.accept = 'image/*'; input.multiple = true;
    input.onchange = async function() {
        for (var f of this.files) {
            var formData = new FormData();
            formData.append('file', f);
            formData.append('type', 'images');
            try {
                var response = await fetch((window.YK_BASE || '') + '/admin/upload.php', { method: 'POST', body: formData });
                var data = await safeJson(response);
                if (data.code === 0) addGalleryImage(data.data.url);
                else showMessage(data.msg, 'error');
            } catch (err) { showMessage(<?= jsString(__('admin_upload_failed')) ?>, 'error'); }
        }
    };
    input.click();
}

function pickGalleryFromMedia() {
    openMediaPicker(function(url) { addGalleryImage(url); });
}

// 首次渲染前把历史 || 格式规整为 JSON
syncGallery();

// === 规格参数管理 ===
var specsData = {};
try { specsData = JSON.parse(document.getElementById('specsInput').value || '{}'); } catch(e) { specsData = {}; }

// 规格键名标签映射
var specLabels = {
    'material': <?= jsString(__("spec_material")) ?>,
    'material_label': <?= jsString(__("spec_material_label")) ?>,
    'scene': <?= jsString(__("spec_scene")) ?>,
    'size': <?= jsString(__("spec_size")) ?>,
    'method': <?= jsString(__("spec_method")) ?>,
    'finish': <?= jsString(__("spec_finish")) ?>,
    'mount': <?= jsString(__("spec_mount")) ?>,
    'use': <?= jsString(__("spec_use")) ?>,
    'corner': <?= jsString(__("spec_corner")) ?>,
};
// 预置参数（产品设置配置）：显示名并入标签映射；「从预置补齐」按缺哪补哪，不覆盖已填值
var specPresets = <?php echo json_encode($specPresets, JSON_UNESCAPED_UNICODE); ?>;
Object.keys(specPresets).forEach(function (k) { specLabels[k] = specPresets[k].label; });
function specName(key) {
    var item = specsData[key];
    return Array.isArray(specsData) && item && typeof item === 'object' && typeof item.name === 'string' ? item.name : key;
}
function hasSpecName(name) {
    return Object.keys(specsData).some(function (key) { return specName(key) === name; });
}
function fillSpecPresets() {
    var added = 0;
    Object.keys(specPresets).forEach(function (k) {
        if (!hasSpecName(k)) {
            if (Array.isArray(specsData)) specsData.push({name: k, value: specPresets[k].value || ''});
            else specsData[k] = specPresets[k].value || '';
            added++;
        }
    });
    if (added) syncSpecs();
}

function renderSpecs() {
    var list = document.getElementById('specsList');
    list.innerHTML = '';
    // WooCommerce 式排布：预置参数（固定显示名、按预置顺序）在前，自定义键值行在后
    var presetOrder = Array.isArray(specsData) ? [] : Object.keys(specPresets).filter(function (k) { return Object.prototype.hasOwnProperty.call(specsData, k); });
    var customKeys = Object.keys(specsData).filter(function (k) { return !presetOrder.includes(k); });
    if (presetOrder.length + customKeys.length === 0) {
        list.innerHTML = ('<div class="text-sm text-gray-400 py-2">' + <?= jsString(e(__("admin_no_specs"))) ?> + '</div>');
        return;
    }
    presetOrder.forEach(function (key) {
        var div = document.createElement('div');
        div.className = 'flex items-center gap-2';
        var label = document.createElement('span');
        label.className = 'w-32 text-sm text-gray-600 px-1 truncate';
        label.title = label.textContent = specPresets[key].label;
        div.dataset.legacyName = key;
        div.appendChild(label);
        appendSpecValue(div, key, specPresets[key].label);
        list.appendChild(div);
    });
    customKeys.forEach(function(key) {
        var div = document.createElement('div');
        div.className = 'flex items-center gap-2';
        var label = Object.prototype.hasOwnProperty.call(specLabels, specName(key)) ? specLabels[specName(key)] : specName(key);
        var input = document.createElement('input');
        input.type = 'text';
        input.className = 'spec-key w-32 border rounded px-3 py-1.5 text-sm bg-gray-50';
        input.value = specName(key);
        input.dataset.old = key;
        input.setAttribute('aria-label', <?php echo json_encode(__('admin_spec_key'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
        input.addEventListener('change', function () { updateSpecKey(input); });
        // Name as stored (shape B "name", shape C "key"), for the parameter mapping in the panel above
        var stored = Array.isArray(specsData) && specsData[key] && typeof specsData[key] === 'object' ? String(specsData[key].name || specsData[key].key || '') : key;
        if (stored !== '') div.dataset.legacyName = stored;
        div.appendChild(input);
        appendSpecValue(div, key, label, true);
        list.appendChild(div);
    });
}

function appendSpecValue(row, key, label, showLabel) {
    var valueInput = document.createElement('input');
    valueInput.type = 'text';
    valueInput.className = 'spec-val flex-1 border rounded px-3 py-1.5 text-sm';
    valueInput.value = formatSpecValue(specsData[key]);
    valueInput.dataset.key = key;
    valueInput.placeholder = <?php echo json_encode(__('admin_spec_val_ph'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    valueInput.setAttribute('aria-label', label + ' ' + <?php echo json_encode(__('admin_spec_value'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
    valueInput.addEventListener('input', function () { updateSpecVal(valueInput); });
    row.appendChild(valueInput);
    if (showLabel) {
        var hint = document.createElement('span');
        hint.className = 'text-xs text-gray-400 w-16 truncate';
        hint.title = hint.textContent = label;
        row.appendChild(hint);
    }
    var remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'text-red-400 hover:text-red-600 text-lg font-bold';
    remove.textContent = '×';
    remove.setAttribute('aria-label', <?php echo json_encode(__('admin_remove'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?> + ' ' + label);
    remove.addEventListener('click', function () { removeSpec(key); });
    row.appendChild(remove);
}

function syncSpecs() {
    document.getElementById('specsInput').value = JSON.stringify(specsData);
    renderSpecs();
    // 折叠标题上的已填计数同步
    var filled = Object.keys(specsData).filter(function (k) { return formatSpecValue(specsData[k]).trim() !== ''; }).length;
    var cnt = document.getElementById('specsCount');
    if (cnt) cnt.textContent = filled > 0 ? '（' + filled + '）' : '';
}

function addSpecRow() {
    document.getElementById('specForm').hidden = false;
    document.getElementById('specError').textContent = '';
    document.getElementById('newSpecKey').value = '';
    document.getElementById('newSpecValue').value = '';
    document.getElementById('newSpecKey').focus();
}

function cancelSpecRow() {
    document.getElementById('specForm').hidden = true;
    document.getElementById('specError').textContent = '';
    document.querySelector('[onclick="addSpecRow()"]').focus();
}

function specFormKeydown(event) {
    if (event.isComposing) return;
    if (event.key === 'Enter') { event.preventDefault(); commitSpecRow(); }
    if (event.key === 'Escape') { event.preventDefault(); cancelSpecRow(); }
}

function commitSpecRow() {
    var keyInput = document.getElementById('newSpecKey');
    var key = keyInput.value.trim();
    var value = document.getElementById('newSpecValue').value;
    var error = document.getElementById('specError');
    if (!key || hasSpecName(key)) {
        error.textContent = !key ? <?php echo json_encode(__('admin_spec_name_required'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?> : <?php echo json_encode(__('admin_spec_exists'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        keyInput.focus();
        return;
    }
    if (Array.isArray(specsData)) specsData.push({name: key, value: value});
    else Object.defineProperty(specsData, key, {value: value, writable: true, configurable: true, enumerable: true});
    syncSpecs();
    document.getElementById('specForm').hidden = true;
    error.textContent = '';
    // 聚焦到新行的值输入框
    var inputs = document.querySelectorAll('.spec-val');
    if (inputs.length) inputs[inputs.length - 1].focus();
}

function updateSpecKey(el) {
    var oldKey = el.dataset.old;
    var newKey = el.value.trim();
    if (!newKey || newKey === specName(oldKey)) { el.value = specName(oldKey); return; }
    document.getElementById('specError').textContent = '';
    if (hasSpecName(newKey)) { document.getElementById('specError').textContent = <?php echo json_encode(__('admin_spec_exists'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>; el.value = specName(oldKey); return; }
    if (Array.isArray(specsData)) {
        if (specsData[oldKey] && typeof specsData[oldKey] === 'object') specsData[oldKey].name = newKey;
        else specsData[oldKey] = {name: newKey, value: specsData[oldKey]};
        syncSpecs();
        return;
    }
    Object.defineProperty(specsData, newKey, {value: specsData[oldKey], writable: true, configurable: true, enumerable: true});
    delete specsData[oldKey];
    syncSpecs();
}

function updateSpecVal(el) {
    var key = el.dataset.key;
    if (Array.isArray(specsData) && specsData[key] && typeof specsData[key] === 'object' && Object.prototype.hasOwnProperty.call(specsData[key], 'value')) {
        specsData[key].value = el.value;
    } else specsData[key] = el.value;
    document.getElementById('specsInput').value = JSON.stringify(specsData);
}

function removeSpec(key) {
    if (Array.isArray(specsData)) specsData.splice(Number(key), 1);
    else delete specsData[key];
    syncSpecs();
}

function escapeAttr(s) {
    return String(s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/'/g,'&#39;').replace(/</g,'&lt;');
}

function formatSpecValue(value) {
    if (value === null || value === undefined) return '';
    if (typeof value === 'object') {
        if (Object.prototype.hasOwnProperty.call(value, 'value')) {
            return formatSpecValue(value.value);
        }
        try { return JSON.stringify(value); } catch (e) { return ''; }
    }
    return String(value);
}

// The parameter panel (2.3.4) lists the same legacy rows for mapping; refresh it whenever this editor re-renders.
var renderLegacySpecRows = renderSpecs;
renderSpecs = function () {
    renderLegacySpecRows();
    if (typeof renderSpecLegacyMap === 'function') renderSpecLegacyMap(); // window property; absent in the node harness
};
renderSpecs();
</script>

<?php /* 标签逻辑 */ ?>
<script>
(function() {
    const input = document.getElementById('tagsInput');
    const container = document.getElementById('selectedTags');

    function getTags() {
        return input.value.split(',').map(s => s.trim()).filter(Boolean);
    }

    function setTags(tags) {
        input.value = tags.join(',');
        renderPills();
        syncButtons();
    }

    function renderPills() {
        const tags = getTags();
        container.innerHTML = tags.map(tag =>
            `<span class="inline-flex items-center gap-1 bg-primary/10 text-primary text-xs px-2.5 py-1 rounded-full">
                ${tag}<button type="button" onclick="removeTag('${tag.replace(/'/g, "\\'")}')" class="hover:text-red-500">&times;</button>
            </span>`
        ).join('');
    }

    function syncButtons() {
        const tags = getTags();
        document.querySelectorAll('.tag-btn').forEach(btn => {
            if (tags.includes(btn.dataset.tag)) {
                btn.classList.add('border-primary', 'text-primary', 'bg-primary/5');
            } else {
                btn.classList.remove('border-primary', 'text-primary', 'bg-primary/5');
            }
        });
    }

    window.toggleTag = function(btn) {
        const tag = btn.dataset.tag;
        const tags = getTags();
        const idx = tags.indexOf(tag);
        if (idx >= 0) {
            tags.splice(idx, 1);
        } else {
            tags.push(tag);
        }
        setTags(tags);
    };

    window.removeTag = function(tag) {
        setTags(getTags().filter(t => t !== tag));
    };

    input.addEventListener('change', () => { renderPills(); syncButtons(); });

    // 初始化
    renderPills();
    syncButtons();
})();
</script>

<?php /* 分类复选框逻辑 */ ?>
<script>
(function() {
    const checkboxes = document.querySelectorAll('.cat-checkbox');
    const hiddenInput = document.getElementById('categoryIdInput');

    function updateHiddenInput() {
        let deepest = null;
        let maxLevel = -1;
        checkboxes.forEach(cb => {
            if (cb.checked) {
                const label = cb.closest('label');
                const ml = parseInt(label.style.marginLeft) || 0;
                if (ml >= maxLevel) {
                    maxLevel = ml;
                    deepest = cb.value;
                }
            }
        });
        hiddenInput.value = deepest || 0;
    }

    function getChildren(parentId) {
        return document.querySelectorAll(`.cat-checkbox[data-parent="${parentId}"]`);
    }

    function getParent(cb) {
        const parentId = cb.dataset.parent;
        if (!parentId || parentId === '0') return null;
        return document.querySelector(`.cat-checkbox[value="${parentId}"]`);
    }

    function checkParents(cb) {
        const parent = getParent(cb);
        if (parent && !parent.checked) {
            parent.checked = true;
            checkParents(parent);
        }
    }

    function uncheckChildren(cb) {
        const children = getChildren(cb.value);
        children.forEach(child => {
            child.checked = false;
            uncheckChildren(child);
        });
    }

    function hasCheckedChild(parentId) {
        const children = getChildren(parentId);
        for (const child of children) {
            if (child.checked) return true;
        }
        return false;
    }

    function uncheckParentsIfNoChildren(cb) {
        const parent = getParent(cb);
        if (parent && parent.checked && !hasCheckedChild(parent.value)) {
            parent.checked = false;
            uncheckParentsIfNoChildren(parent);
        }
    }

    checkboxes.forEach(cb => {
        cb.addEventListener('change', function() {
            if (this.checked) {
                checkParents(this);
            } else {
                uncheckChildren(this);
                uncheckParentsIfNoChildren(this);
            }
            updateHiddenInput();
        });
    });
})();
</script>

<?php
$productContent = json_encode($product['content'] ?? '', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
$extraJs = '<script>
try {
    var editor = initWangEditor("#toolbar-container", "#editor-container", {
        placeholder: ' . json_encode(__('prod_content_ph'), JSON_UNESCAPED_UNICODE) . ',
        html: ' . $productContent . ',
        uploadUrl: (window.YK_BASE || "") + "/admin/upload.php",
        onChange: function(editor) {
            document.getElementById("contentInput").value = editor.getHtml();
        }
    });
} catch(e) { console.warn("Editor init error:", e); }

document.getElementById("editForm").addEventListener("submit", async function(e) {
    e.preventDefault();
    const form = this;
    if (form.dataset.saving === "1") return;
    document.querySelectorAll("#specsList .spec-val").forEach(updateSpecVal);
    try { document.getElementById("contentInput").value = editor.getHtml(); } catch(ex) {}

    const restore = e.submitter?.name === "restore_revision";
    const mode = restore ? "restore" : (e.submitter?.value || (form.elements.product_live_version ? "draft" : "apply"));
    const formData = new FormData(form);
    // The legacy editor adapter also creates a content textarea. Submit the current editor value once.
    formData.set("content", document.getElementById("contentInput").value);
    formData.set("product_save", mode);
    if (restore) formData.set("restore_revision", e.submitter.value);
    form.dataset.saving = "1";
    let saved = false;
    try {
        const response = await fetch("", { method: "POST", body: formData });
        const data = await safeJson(response);
        if (data.code === 0) {
            saved = true;
            showMessage("' . addslashes(__('msg_save_success')) . '");
            const next = mode === "apply" ? "/admin/product.php" : "/admin/product_edit.php?id=" + data.data.id;
            setTimeout(function() { location.href = (window.YK_BASE || "") + next; }, 350);
        } else {
            showMessage(data.msg, "error");
        }
    } catch (error) {
        showMessage(' . json_encode(__('operation_failed'), JSON_HEX_TAG | JSON_HEX_AMP) . ', "error");
    } finally {
        if (!saved) delete form.dataset.saving;
    }
});
</script>';

require_once ROOT_PATH . '/admin/includes/footer.php';
?>
