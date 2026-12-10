<?php
/**
 * YikaiCMS - 产品分类管理
 *
 * PHP 8.0+
 */

declare(strict_types=1);

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/admin/includes/auth.php';
require_once ROOT_PATH . '/admin/includes/row_sort.php';

checkLogin();
requirePermission('edit_product');
if (isEnterpriseContentAdmin()) permissionDenied();

// 多语言翻译创建器：拦截 action=create_translation 的 POST
$langSwitcher = [
    'table'         => 'product_categories',
    'model'         => productCategoryModel(),
    'title_field'   => 'name',
    'summary_field' => 'description',
];
require_once ROOT_PATH . '/admin/includes/translate_action.php';

// 处理 AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');

    if ($action === 'save') {
        $id = postInt('id');
        $data = [
            'parent_id' => postInt('parent_id'),
            'name' => post('name'),
            'slug' => post('slug'),
            'image' => post('image'),
            'description' => post('description'),
            'seo_title' => post('seo_title'),
            'seo_keywords' => post('seo_keywords'),
            'seo_description' => post('seo_description'),
            'sort_order' => postInt('sort_order'),
            'status' => postInt('status', 1),
            'is_nav' => !empty($_POST['is_nav']) ? 1 : 0,
        ];

        // 新建行必须显式带 lang——列表按 view-lang 过滤，而列默认值是 'zh-CN'：
        // 非中文站（或在 ?lang=en 视图下）新建的分类会落到 zh-CN，列表里永远查不到，
        // 用户看到的现象是「添加了却没显示」（客户站实测）。
        // 与 content_edit.php 同范式：取当前视图语言，回退站点默认语言。
        if ($id <= 0) {
            $data['lang'] = (string) get('lang', (string) config('site_lang', 'zh-CN'));
        }

        if (empty($data['name'])) {
            error(__('pcat_name_required'));
        }
        $missingField = ExtFields::missingRequired('product_category', (array) ($_POST['ext_fields'] ?? []));
        if ($missingField !== null) {
            error(sprintf(__('ef_required_missing'), $missingField));
        }

        $data['slug'] = resolveSlug($data['slug'], $data['name'], 'product_categories', $id);

        if ($id > 0) {
            try {
                $id = productRouteModel()->saveEntity('category', $id, $data, post('custom_url', productRouteModel()->pathFor('category', $id)));
            } catch (InvalidArgumentException $e) { error(__($e->getMessage())); }
            adminLog('product_category', 'update', "更新产品分类ID: $id");
        } else {
            $data['created_at'] = time();
            try {
                $id = productRouteModel()->saveEntity('category', 0, $data, post('custom_url'));
            } catch (InvalidArgumentException $e) { error(__($e->getMessage())); }
            adminLog('product_category', 'create', "创建产品分类ID: $id");
        }
        // 产品分类字段（2.0.4 高级字段，专业版定义；值照常可填）
        ExtFields::save('product_category', (int) $id, (array) ($_POST['ext_fields'] ?? []));

        success(['id' => $id]);
    }

    // 拖动排序：只排同一上级下的行（换上级仍走编辑弹窗），见 admin/includes/row_sort.php
    if ($action === 'sort') {
        adminRowSortApply(productCategoryModel(), adminRowSortIds(static fn (int $id): ?array => productCategoryModel()->find($id)), 'product_category');
    }

    if ($action === 'delete') {
        $id = postInt('id');

        // 检查是否有子分类
        if (productCategoryModel()->count(['parent_id' => $id]) > 0) {
            error(__('pcat_has_children'));
        }

        // 检查是否有产品
        if (productModel()->count(['category_id' => $id]) > 0) {
            error(__('pcat_has_products'));
        }

        productCategoryModel()->deleteById($id);
        adminLog('product_category', 'delete', "删除产品分类ID: $id");
        success();
    }

    if ($action === 'toggle_status') {
        $id = postInt('id');
        $newStatus = productCategoryModel()->toggle($id, 'status');
        adminLog('product_category', 'update', "切换产品分类状态ID: $id");
        success(['status' => $newStatus]);
    }

    if ($action === 'toggle_nav') {
        $id = postInt('id');
        $newVal = productCategoryModel()->toggle($id, 'is_nav');
        adminLog('product_category', 'update', "切换产品分类导航ID: $id is_nav=$newVal");
        success(['is_nav' => $newVal]);
    }

    if ($action === 'batch_delete') {
        $ids = $_POST['ids'] ?? [];
        if (empty($ids)) error(__('pcat_pick_delete'));

        $failed = [];
        $deleted = 0;
        foreach ($ids as $id) {
            $id = (int)$id;
            if (productCategoryModel()->count(['parent_id' => $id]) > 0) {
                $cat = productCategoryModel()->find($id);
                $failed[] = ($cat['name'] ?? "ID:$id") . '（' . __('pcat_reason_children') . '）';
                continue;
            }
            if (productModel()->count(['category_id' => $id]) > 0) {
                $cat = productCategoryModel()->find($id);
                $failed[] = ($cat['name'] ?? "ID:$id") . '（' . __('pcat_reason_products') . '）';
                continue;
            }
            productCategoryModel()->deleteById($id);
            $deleted++;
        }

        adminLog('product_category', 'batch_delete', "批量删除产品分类: {$deleted}条");

        if (!empty($failed)) {
            success(['deleted' => $deleted, 'failed' => $failed]);
        }
        success(['deleted' => $deleted]);
    }

    exit;
}

// 从批量翻译任务点过来的（?review=编号，没带语言）：跳到这个分类自己的语言再打开它
if (isset($_GET['review']) && !isset($_GET['lang'])) {
    $_reviewLang = (string) db()->fetchColumn('SELECT lang FROM ' . DB_PREFIX . 'product_categories WHERE id = ?', [(int) $_GET['review']]);
    if ($_reviewLang !== '') redirect(BasePath::url('/admin/product_category.php?' . http_build_query(['lang' => $_reviewLang, 'review' => (int) $_GET['review']])));
}

// 视图语言：URL 参数 ?lang= 决定列哪个语言的分类
$_lang        = adminLangView();
$_defaultLang = $_lang['default'];
$_viewLang    = $_lang['view'];
$_enabledList = $_lang['enabled'];
$_langLabels  = availableLanguages();

// 列当前 view-lang 的行（直接走 lang 过滤分支）
$categories = productCategoryModel()->getFlatOptions(0, 0, $_viewLang);
foreach ($categories as &$category) {
    $category['custom_url'] = productRouteModel()->pathFor('category', (int) $category['id']);
}
unset($category);

// 待审的新译文（路线图 §4.5 第 2 项）：已启用、人改过或审过的分类重译时不覆盖，存为待审，
// 在编辑弹窗里并排看名称、描述（及 SEO）的现有值与新值，逐字段采用。采用前前台一直显示原来的译文
$pcatReviewLabels = [];
if ($_viewLang !== $_defaultLang && canUseAdminTranslation() && db()->tableExists('translation_links')) {
    require_once ROOT_PATH . '/includes/TranslationWrite.php';
    $pcatLinks = (new TranslationState(db()))->links('product_categories', array_map(static fn (array $row): int => (int) $row['id'], $categories));
    foreach ($categories as &$category) {
        $pcatLink = $pcatLinks[(int) $category['id']] ?? null;
        $pcatProposed = json_decode((string) ($pcatLink['proposal_json'] ?? ''), true);
        if ($pcatLink === null || !is_array($pcatProposed)) continue;
        $category['_review'] = [
            'rev' => TranslationState::proposalRevision($pcatLink),
            'at' => date('Y-m-d H:i', (int) $pcatLink['proposal_at']),
            'fields' => TranslationState::proposalDiff($pcatProposed, TranslationWrite::source($category, 'name', 'description', $category, 'content')),
        ];
    }
    unset($category, $pcatLink, $pcatProposed);
    $pcatReviewLabels = ['title' => __('pcat_name'), 'summary' => __('admin_description'), 'seo_title' => __('lse_field_seo_title'),
        'seo_keywords' => __('lse_field_seo_keywords'), 'seo_description' => __('lse_field_seo_description')];
}

// 加载翻译状态徽标索引
require_once ROOT_PATH . '/admin/includes/trans_pills.php';
$transStatus = loadTransStatus('product_categories');

// 获取每个分类的产品数量
$productCounts = [];
$countRows = db()->fetchAll(
    "SELECT category_id, COUNT(*) as cnt FROM " . DB_PREFIX . "products GROUP BY category_id"
);
foreach ($countRows as $row) {
    $productCounts[(int)$row['category_id']] = (int)$row['cnt'];
}

$pageTitle = __('product_tab_category');
$currentMenu = 'product_category';

require_once ROOT_PATH . '/admin/includes/header.php';
require_once ROOT_PATH . '/admin/includes/product_nav.php';
?>

<?php /* Tab 导航 */ ?>

<?php if (count($_enabledList) > 1): ?>
<?php /* 语言切换器 */ ?>

<div class="bg-white rounded-lg shadow mb-4 px-5 py-3 flex items-center gap-3 flex-wrap text-sm">
    <span class="text-gray-500"><?php echo e(__('admin_view_lang')); ?></span>
    <?php foreach ($_enabledList as $_lc):
        if (!isset($_langLabels[$_lc])) continue;
        $_isCurrent = ($_lc === $_viewLang);
        $_isDefault = ($_lc === $_defaultLang);
    ?>
    <a href="?lang=<?php echo e($_lc); ?>"
       class="px-3 py-1 rounded-full transition <?php echo $_isCurrent ? 'bg-primary text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'; ?>">
        <?php echo e($_langLabels[$_lc]); ?>
        <?php if ($_isDefault): ?><span class="ml-1 text-[10px]">(<?php echo e(__('lang_source')); ?>)</span><?php endif; ?>
    </a>
    <?php endforeach; ?>
    <?php if ($_viewLang !== $_defaultLang): ?>
    <span class="ml-auto text-xs text-amber-600"><?php echo str_replace(':lang', e($_langLabels[$_defaultLang] ?? $_defaultLang), e(__('pcat_source_lang_tip'))); ?></span>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php /* 工具栏 */ ?>
<div class="bg-white rounded-lg shadow mb-6">
    <div class="p-4 flex justify-between items-center">
        <div id="batchBar" class="hidden items-center gap-3">
            <span class="text-sm text-gray-500"><?php echo str_replace(':n', '<span id="selectedCount" class="font-medium text-gray-800">0</span>', e(__('admin_selected_n'))); ?></span>
            <button onclick="batchDelete()" class="text-red-600 hover:text-red-800 text-sm inline-flex items-center gap-1">
                <i class="ti ti-trash text-sm"></i>
                <?php echo e(__('admin_batch_delete')); ?></button>
        </div>
        <div id="batchPlaceholder"></div>
        <button onclick="openEditModal()" class="bg-primary hover:bg-secondary text-white px-4 py-2 rounded inline-flex items-center gap-1">
            <i class="ti ti-plus text-base"></i>
            <?php echo __('admin_category_add'); ?>
        </button>
    </div>
</div>

<?php /* 列表 */ ?>
<div class="bg-white rounded-lg shadow">
    <div class="overflow-x-auto">
        <table class="w-full">
            <thead class="bg-gray-50">
                <tr>
                    <th class="w-10 px-4 py-3"><input type="checkbox" id="checkAll" class="rounded" onchange="toggleAll(this)"></th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase"><?php echo __('admin_name'); ?></th>
                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase"><?php echo __('admin_count'); ?></th>
                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase"><?php echo __('admin_sort_order'); ?></th>
                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase"><?php echo __('admin_status'); ?></th>
                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase"><?php echo e(__('pcat_col_nav')); ?></th>
                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase"><?php echo e(__('admin_translate')); ?></th>
                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase"><?php echo __('admin_action'); ?></th>
                </tr>
            </thead>
            <tbody class="divide-y" id="pcatRows">
                <?php foreach ($categories as $item):
                    $count = $productCounts[(int)$item['id']] ?? 0;
                ?>
                <tr class="hover:bg-gray-50"<?php echo adminRowSortAttrs((int) $item['id'], (int) ($item['parent_id'] ?? 0)); ?>>
                    <td class="px-4 py-3"><input type="checkbox" class="row-check rounded" value="<?php echo $item['id']; ?>" onchange="updateBatchBar()"></td>
                    <td class="px-4 py-3">
                        <?php echo adminRowSortHandle(); ?>
                        <span class="text-gray-400"><?php echo $item['_prefix']; ?></span>
                        <span class="font-medium"><?php echo e($item['name']); ?></span>
                        <?php if (!empty($item['slug'])): ?>
                        <code class="text-xs bg-gray-100 px-2 py-1 rounded ml-2"><?php echo e($item['slug']); ?></code>
                        <?php endif; ?>
                        <?php if (!empty($item['_review'])): ?>
                        <button type="button" data-testid="product-category-review" onclick="this.closest('tr').querySelector('[data-testid=product-category-edit]').click()"
                                class="ml-2 px-2 py-0.5 rounded text-xs bg-blue-100 text-blue-700" title="<?php echo e(__('lse_state_proposal_hint')); ?>"><?php echo e(__('lse_state_proposal')); ?></button>
                        <?php endif; ?>
                    </td>
                    <td class="px-4 py-3 text-center">
                        <?php if ($count > 0): ?>
                        <a href="/admin/product.php?category_id=<?php echo $item['id']; ?>" class="text-primary hover:underline text-sm"><?php echo $count; ?></a>
                        <?php else: ?>
                        <span class="text-gray-400 text-sm">0</span>
                        <?php endif; ?>
                    </td>
                    <td data-sort-cell class="px-4 py-3 text-center text-gray-500"><?php echo $item['sort_order']; ?></td>
                    <td class="px-4 py-3 text-center">
                        <button onclick="toggleStatus(<?php echo $item['id']; ?>, this)"
                                class="text-xs px-2 py-1 rounded cursor-pointer <?php echo $item['status'] ? 'bg-green-100 text-green-600' : 'bg-gray-100 text-gray-500'; ?>">
                            <?php echo $item['status'] ? __('admin_enabled') : __('admin_disabled'); ?>
                        </button>
                    </td>
                    <td class="px-4 py-3 text-center">
                        <button onclick="toggleNav(<?php echo $item['id']; ?>, this)"
                                class="text-xs px-2 py-1 rounded cursor-pointer <?php echo !empty($item['is_nav']) ? 'bg-blue-100 text-blue-600' : 'bg-gray-100 text-gray-400'; ?>"
                                title="<?php echo e(__('pcat_nav_toggle_tip')); ?>">
                            <?php echo !empty($item['is_nav']) ? e(__('admin_show')) : e(__('admin_hide')); ?>
                        </button>
                    </td>
                    <td class="px-4 py-3 text-center">
                        <?php
                        // 当前若是翻译行，徽标索引按源 id（translation_group_id）查
                        $_pillSrcId = (int) ($item['translation_group_id'] ?: $item['id']);
                        echo renderTransPills($_pillSrcId, $transStatus, '/admin/product_category.php', 'edit');
                        ?>
                    </td>
                    <td class="px-4 py-3 text-center">
                        <button data-testid="product-category-edit" data-id="<?php echo (int) $item['id']; ?>" onclick='openEditModal(<?php echo json_encode($item, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)'
                                class="text-primary hover:underline text-sm mr-2 inline-flex items-center gap-1">
                            <i class="ti ti-pencil text-sm"></i>
                            <?php echo __('admin_edit'); ?></button>
                        <a href="<?php echo e('/admin/draft_preview.php?type=product_categories&id=' . (int) $item['id']); ?>" target="_blank" rel="noopener" class="text-primary hover:underline text-sm"><?php echo e(__('admin_draft_preview')); ?></a>
                        <select aria-label="<?php echo e(__('admin_ai_assistant')); ?>" data-source="<?php echo (int) $item['id']; ?>" onchange="translateCategory(this)" class="border rounded px-2 py-1 text-sm">
                            <option value=""><?php echo e(__('admin_ai_assistant')); ?></option>
                            <?php foreach (availableLanguages() as $code => $label): if ($code === config('site_lang', 'zh-CN')) continue; ?>
                            <option value="<?php echo e($code); ?>"><?php echo e(($code === ($item['lang'] ?? 'zh-CN') ? __('lse_retranslate') . ' · ' : '') . $label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button onclick="deleteCategory(<?php echo $item['id']; ?>)"
                                class="text-red-600 hover:underline text-sm inline-flex items-center gap-1">
                            <i class="ti ti-trash text-sm"></i>
                            <?php echo __('admin_delete'); ?></button>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($categories)): ?>
                <tr>
                    <td colspan="8" class="px-4 py-8 text-center text-gray-500"><?php echo __('admin_no_data'); ?></td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php /* 编辑弹窗 */ ?>
<div id="editModal" class="fixed inset-0 z-50 hidden">
    <div class="absolute inset-0 bg-black/50" onclick="closeModal()"></div>
    <div class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 bg-white rounded-lg shadow-xl w-full max-w-lg max-h-[90vh] overflow-y-auto">
        <div class="px-6 py-4 border-b flex justify-between items-center sticky top-0 bg-white">
            <h3 class="font-bold text-gray-800" id="modalTitle"><?php echo e(__('pcat_add')); ?></h3>
            <button onclick="closeModal()" class="text-gray-400 hover:text-gray-600">&times;</button>
        </div>
        <?php /* 待审的新译文：逐字段勾选采用（与各编辑页的语言版本条同一套审阅动作，见 translation_review_action.php） */ ?>
        <div id="pcatReview" data-testid="product-category-review-panel" class="hidden mx-6 mt-4 bg-blue-50 border border-blue-200 rounded-lg px-4 py-3 text-sm">
            <p class="font-medium text-blue-900 mb-1"><?php echo e(__('lse_proposal_title')); ?></p>
            <p class="text-blue-800 mb-2" id="pcatReviewHint"></p>
            <div id="pcatReviewFields"></div>
            <div class="flex gap-2 pt-2">
                <button type="button" id="pcatReviewAccept" class="bg-primary text-white px-4 py-1.5 rounded text-sm" onclick="categoryReview('translation_accept', this)"><?php echo e(__('lse_proposal_accept')); ?></button>
                <button type="button" id="pcatReviewDiscard" class="border px-4 py-1.5 rounded text-sm" onclick="categoryReview('translation_discard', this)"><?php echo e(__('lse_proposal_discard')); ?></button>
            </div>
        </div>
        <form id="editForm" class="p-6 space-y-4">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" id="editId" value="0">

            <div>
                <label class="block text-gray-700 mb-1"><?php echo e(__('pcat_parent')); ?></label>
                <select name="parent_id" id="editParentId" class="w-full border rounded px-4 py-2">
                    <option value="0"><?php echo __('admin_none'); ?></option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?php echo $cat['id']; ?>"><?php echo $cat['_prefix'] . e($cat['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="block text-gray-700 mb-1"><?php echo e(__('pcat_name')); ?> <span class="text-red-500">*</span></label>
                <input type="text" name="name" id="editName" required class="w-full border rounded px-4 py-2">
            </div>

            <div>
                <label class="block text-gray-700 mb-1"><?php echo __('admin_slug'); ?> (Slug)</label>
                <input type="text" name="slug" id="editSlug" class="w-full border rounded px-4 py-2" placeholder="<?php echo e(__('pcat_slug_ph')); ?>">
                <label for="editCustomUrl" class="block text-gray-700 mt-4 mb-1"><?php echo e(__('product_url_label')); ?></label>
                <input type="text" name="custom_url" id="editCustomUrl" class="w-full border rounded px-4 py-2" placeholder="/products/medical/" maxlength="1500">
                <p class="text-xs text-gray-500 mt-1"><?php echo e(__('product_url_hint')); ?></p>
            </div>

            <div class="grid grid-cols-3 gap-4">
                <div>
                    <label class="block text-gray-700 mb-1"><?php echo __('label_sort_order'); ?></label>
                    <input type="number" name="sort_order" id="editSortOrder" value="0" class="w-full border rounded px-4 py-2">
                </div>
                <div>
                    <label class="block text-gray-700 mb-1"><?php echo __('label_status'); ?></label>
                    <select name="status" id="editStatus" class="w-full border rounded px-4 py-2">
                        <option value="1"><?php echo __('admin_enabled'); ?></option>
                        <option value="0"><?php echo __('admin_disabled'); ?></option>
                    </select>
                </div>
                <div>
                    <label class="block text-gray-700 mb-1"><?php echo e(__('pcat_nav_show')); ?></label>
                    <select name="is_nav" id="editIsNav" class="w-full border rounded px-4 py-2">
                        <option value="1"><?php echo e(__('admin_show')); ?></option>
                        <option value="0"><?php echo e(__('admin_hide')); ?></option>
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-gray-700 mb-1"><?php echo __('admin_image'); ?></label>
                <div class="flex gap-2">
                    <input type="text" name="image" id="editImage" class="flex-1 border rounded px-4 py-2">
                    <button type="button" onclick="uploadImage()" class="bg-gray-500 hover:bg-gray-600 text-white px-4 py-2 rounded"><?php echo __('admin_choose_file'); ?></button>
                    <button type="button" onclick="pickImageFromMedia()" class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded"><?php echo __('admin_media_library'); ?></button>
                </div>
                <div id="imagePreview" class="mt-2"></div>
            </div>

            <div>
                <label class="block text-gray-700 mb-1"><?php echo __('admin_description'); ?></label>
                <textarea name="description" id="editDescription" rows="2" class="w-full border rounded px-4 py-2"></textarea>
            </div>

            <?php /* 产品分类字段（2.0.4）：打开弹窗时按条目取服务端渲染的字段区 */ ?>
            <div id="efFields" class="hidden border-t pt-4"></div>

            <div class="flex justify-end gap-2 pt-4">
                <button type="button" onclick="closeModal()" class="border px-4 py-2 rounded hover:bg-gray-100"><?php echo __('admin_cancel'); ?></button>
                <button type="submit" class="bg-primary hover:bg-secondary text-white px-6 py-2 rounded inline-flex items-center gap-1">
                    <i class="ti ti-check text-base"></i>
                    <?php echo __('admin_save'); ?></button>
            </div>
        </form>
    </div>
</div>

<input type="file" id="imageFileInput" class="hidden" accept="image/*">
<?php if (ExtFields::fields('product_category') !== []) { require_once ROOT_PATH . '/admin/includes/extfield_helpers.php'; echo efScriptsHtml(); } ?>

<?php echo adminRowSortScript('pcatRows'); ?>
<script>
async function translateCategory(select) {
    const language = select.value;
    if (!language) return;
    select.disabled = true;
    const body = new FormData();
    body.append('action', 'create_translation');
    body.append('src_id', select.dataset.source);
    body.append('to_lang', language);
    body.append('retranslate', '1');
    try {
        const response = await fetch(location.pathname, { method: 'POST', body });
        const result = await safeJson(response);
        if (result.code !== 0) throw new Error(result.msg || 'Translation failed');
        // 已启用或人改过的分类：新译文存为待审，跳到那种语言并打开它的审阅
        if (result.data && result.data.proposal) {
            showMessage(result.msg);
            setTimeout(() => { location.href = '?lang=' + encodeURIComponent(language) + '&review=' + encodeURIComponent(result.data.id); }, 2500);
            return;
        }
        location.href = '?lang=' + encodeURIComponent(language);
    } catch (exception) {
        showMessage(exception.message, 'error');
        select.disabled = false;
        select.value = '';
    }
}

function openEditModal(item = null) {
    document.getElementById('modalTitle').textContent = item ? <?= jsString(__('admin_edit')) ?> : <?= jsString(__('admin_category_add')) ?>;
    document.getElementById('editId').value = item?.id || 0;
    document.getElementById('editParentId').value = item?.parent_id || 0;
    document.getElementById('editName').value = item?.name || '';
    document.getElementById('editSlug').value = item?.slug || '';
    document.getElementById('editCustomUrl').value = item?.custom_url || '';
    document.getElementById('editSortOrder').value = item?.sort_order || 0;
    document.getElementById('editStatus').value = item?.status ?? 1;
    document.getElementById('editIsNav').value = (item && (item.is_nav === 0 || item.is_nav === '0')) ? 0 : 1;
    document.getElementById('editImage').value = item?.image || '';
    document.getElementById('editDescription').value = item?.description || '';
    document.getElementById('editModal').classList.remove('hidden');
    if (window.YkExtFields) window.YkExtFields.mount(document.getElementById('efFields'), 'product_category', item?.id || 0);
    renderCategoryReview(item);
}

const pcatReviewLabels = <?php echo json_encode((object) $pcatReviewLabels, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>;
let pcatReviewing = null;
function renderCategoryReview(item) {
    const panel = document.getElementById('pcatReview');
    const review = item && item._review;
    pcatReviewing = review ? { id: item.id, rev: review.rev } : null;
    panel.classList.toggle('hidden', !review);
    if (!review) return;
    document.getElementById('pcatReviewHint').textContent = <?= jsString(__('lse_proposal_hint')) ?>.replace(':time', review.at);
    const list = document.getElementById('pcatReviewFields');
    const fields = Object.entries(review.fields || {});
    list.replaceChildren();
    if (!fields.length) {
        const same = document.createElement('p');
        same.className = 'text-blue-800 mb-2';
        same.textContent = <?= jsString(__('lse_proposal_same')) ?>;
        list.append(same);
    }
    fields.forEach(([field, [now, next]]) => {
        const set = document.createElement('fieldset');
        set.className = 'border-t border-blue-200 py-3';
        set.dataset.field = field;
        const label = document.createElement('label');
        label.className = 'flex items-center gap-2 font-medium mb-2';
        const box = document.createElement('input');
        box.type = 'checkbox';
        box.value = field;
        box.checked = true;
        label.append(box, document.createTextNode(pcatReviewLabels[field] || field));
        const grid = document.createElement('div');
        grid.className = 'grid gap-2 md:grid-cols-2';
        [[<?= jsString(__('lse_proposal_current')) ?>, now, 'current'], [<?= jsString(__('lse_proposal_new')) ?>, next, 'proposed']].forEach(([caption, value, role]) => {
            const cell = document.createElement('div');
            const title = document.createElement('span');
            title.className = 'text-xs text-gray-500';
            title.textContent = caption;
            const text = document.createElement('textarea');
            text.readOnly = true;
            text.rows = 3;
            text.className = 'w-full border rounded p-2 text-xs bg-white';
            text.dataset.role = role;
            text.value = value;
            cell.append(title, text);
            grid.append(cell);
        });
        set.append(label, grid);
        list.append(set);
    });
    document.getElementById('pcatReviewAccept').classList.toggle('hidden', !fields.length);
}

// 采用所选字段 / 放弃：带回弹窗打开时看到的待审版本，之后有人又生成了一份就被拒绝（409），请刷新重看
async function categoryReview(action, btn) {
    if (!pcatReviewing || btn.disabled) return;
    const fields = [...document.querySelectorAll('#pcatReviewFields input[type=checkbox]:checked')].map(box => box.value);
    if (action === 'translation_accept' && !fields.length) {
        showMessage(<?= jsString(__('lse_accept_nothing_selected')) ?>, 'error');
        return;
    }
    btn.disabled = true;
    const body = new FormData();
    body.append('action', action);
    body.append('target_id', pcatReviewing.id);
    body.append('proposal_rev', pcatReviewing.rev);
    fields.forEach(field => body.append('fields[]', field));
    try {
        const data = await safeJson(await fetch(location.pathname, { method: 'POST', body }));
        showMessage(data.msg || '', data.code === 0 ? 'success' : 'error');
        if (data.code === 0) {
            // 重新载入列表，但去掉 ?review=：否则审阅完弹窗又自己打开
            const next = new URL(location.href);
            next.searchParams.delete('review');
            setTimeout(() => location.replace(next.href), 600);
        } else btn.disabled = false;
    } catch (exception) {
        btn.disabled = false;
        showMessage(<?= jsString(__('admin_request_failed')) ?>, 'error');
    }
}

// 重译后跳过来的（?review=编号）：直接打开那个分类的审阅
const pcatReviewId = new URLSearchParams(location.search).get('review');
if (pcatReviewId) document.querySelector('[data-testid="product-category-edit"][data-id="' + CSS.escape(pcatReviewId) + '"]')?.click();

function closeModal() {
    document.getElementById('editModal').classList.add('hidden');
}

document.getElementById('editForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    const formData = new FormData(this);
    const response = await fetch('', { method: 'POST', body: formData });
    const data = await safeJson(response);
    if (data.code === 0) {
        showMessage(<?= jsString(__('admin_saved')) ?>);
        setTimeout(() => location.reload(), 1000);
    } else {
        showMessage(data.msg, 'error');
    }
});

async function deleteCategory(id) {
    if (!confirm(<?= jsString(__('admin_confirm_delete')) ?>)) return;
    const formData = new FormData();
    formData.append('action', 'delete');
    formData.append('id', id);
    const response = await fetch('', { method: 'POST', body: formData });
    const data = await safeJson(response);
    if (data.code === 0) {
        showMessage(<?= jsString(__('admin_deleted')) ?>);
        setTimeout(() => location.reload(), 1000);
    } else {
        showMessage(data.msg, 'error');
    }
}

// 全选 / 批量操作
function toggleAll(master) {
    document.querySelectorAll('.row-check').forEach(cb => cb.checked = master.checked);
    updateBatchBar();
}

function updateBatchBar() {
    const checked = document.querySelectorAll('.row-check:checked');
    const bar = document.getElementById('batchBar');
    const placeholder = document.getElementById('batchPlaceholder');
    document.getElementById('selectedCount').textContent = checked.length;
    if (checked.length > 0) {
        bar.classList.remove('hidden');
        bar.classList.add('flex');
        placeholder.classList.add('hidden');
    } else {
        bar.classList.add('hidden');
        bar.classList.remove('flex');
        placeholder.classList.remove('hidden');
    }
    // 同步全选框状态
    const all = document.querySelectorAll('.row-check');
    document.getElementById('checkAll').checked = all.length > 0 && checked.length === all.length;
}

async function batchDelete() {
    const ids = [...document.querySelectorAll('.row-check:checked')].map(cb => cb.value);
    if (!ids.length) return;
    if (!confirm(<?php echo json_encode(__('pcat_batch_confirm'), JSON_UNESCAPED_UNICODE); ?>.replace(':n', ids.length))) return;

    const formData = new FormData();
    formData.append('action', 'batch_delete');
    ids.forEach(id => formData.append('ids[]', id));
    const response = await fetch('', { method: 'POST', body: formData });
    const data = await safeJson(response);
    if (data.code === 0) {
        let msg = <?php echo json_encode(__('pcat_batch_done'), JSON_UNESCAPED_UNICODE); ?>.replace(':n', data.data.deleted);
        if (data.data.failed && data.data.failed.length) {
            msg += '\n' + <?php echo json_encode(__('pcat_batch_failed'), JSON_UNESCAPED_UNICODE); ?> + '\n' + data.data.failed.join('\n');
        }
        showMessage(msg);
        setTimeout(() => location.reload(), 1200);
    } else {
        showMessage(data.msg, 'error');
    }
}

async function toggleStatus(id, btn) {
    const formData = new FormData();
    formData.append('action', 'toggle_status');
    formData.append('id', id);
    const response = await fetch('', { method: 'POST', body: formData });
    const data = await safeJson(response);
    if (data.code === 0) {
        if (data.data.status) {
            btn.className = 'text-xs px-2 py-1 rounded cursor-pointer bg-green-100 text-green-600';
            btn.textContent = <?= jsString(__('admin_enabled')) ?>;
        } else {
            btn.className = 'text-xs px-2 py-1 rounded cursor-pointer bg-gray-100 text-gray-500';
            btn.textContent = <?= jsString(__('admin_disabled')) ?>;
        }
    }
}

async function toggleNav(id, btn) {
    const formData = new FormData();
    formData.append('action', 'toggle_nav');
    formData.append('id', id);
    const response = await fetch('', { method: 'POST', body: formData });
    const data = await safeJson(response);
    if (data.code === 0) {
        if (data.data.is_nav) {
            btn.className = 'text-xs px-2 py-1 rounded cursor-pointer bg-blue-100 text-blue-600';
            btn.textContent = <?php echo json_encode(__('admin_show'), JSON_UNESCAPED_UNICODE); ?>;
        } else {
            btn.className = 'text-xs px-2 py-1 rounded cursor-pointer bg-gray-100 text-gray-400';
            btn.textContent = <?php echo json_encode(__('admin_hide'), JSON_UNESCAPED_UNICODE); ?>;
        }
    }
}

function uploadImage() {
    document.getElementById('imageFileInput').click();
}

function pickImageFromMedia() {
    openMediaPicker(function(url) {
        document.getElementById('editImage').value = url;
        var preview = document.getElementById('imagePreview');
        if (preview) {
            preview.innerHTML = '<img src="' + url + '" class="h-16 rounded">';
        }
    });
}

document.getElementById('imageFileInput').addEventListener('change', async function() {
    if (!this.files[0]) return;
    const formData = new FormData();
    formData.append('file', this.files[0]);
    formData.append('type', 'images');
    try {
        const response = await fetch((window.YK_BASE || '') + '/admin/upload.php', { method: 'POST', body: formData });
        const data = await safeJson(response);
        if (data.code === 0) {
            document.getElementById('editImage').value = data.data.url;
            showMessage(<?= jsString(__('admin_success')) ?>);
        } else {
            showMessage(data.msg, 'error');
        }
    } catch (err) {
        showMessage(<?= jsString(__('admin_fail')) ?>, 'error');
    }
    this.value = '';
});
</script>

<?php adminModuleEnd(); require_once ROOT_PATH . '/admin/includes/footer.php'; ?>
