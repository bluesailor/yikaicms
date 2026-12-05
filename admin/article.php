<?php
/**
 * YikaiCMS - 文章管理
 *
 * 合并后使用 ContentModel + ChannelModel
 * PHP 8.0+
 */

declare(strict_types=1);

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/admin/includes/auth.php';
require_once ROOT_PATH . '/admin/includes/list_ui.php';   // 列表共享组件：行内操作 / 批量下拉 / 封面占位

checkLogin();
requirePermission('edit_article');

// 视图语言（?lang=en/ja 切换列哪个语言；默认为 site_lang）
// 必须先于 news 栏目查询：news 栏目在每种语言下是不同的行（id 不同），
// 用错语言会导致 channel_id 过滤命中空集。
$_lang        = adminLangView();
$_defaultLang = $_lang['default'];
$_viewLang    = $_lang['view'];
$_enabledList = $_lang['enabled'];
$_langLabels  = availableLanguages();
$paginationLang = $_viewLang;

// 获取视图语言下的 news 栏目。
// 注意：翻译流程会给 slug 加 -{lang} 后缀（news → news-ja），不能按 slug 直查。
// 必须先用默认语言 slug 拿到源行，再通过 translation_group_id 找姊妹栏目。
$newsChannel = null;
$srcNews = getChannelBySlug('news'); // 默认语言（通常 zh-CN）的源 news
if ($srcNews) {
    if ($srcNews['lang'] === $_viewLang) {
        $newsChannel = $srcNews;
    } else {
        $sisterId = findTranslatedChannelId((int)$srcNews['id'], $_viewLang);
        if ($sisterId > 0) {
            $newsChannel = channelModel()->find($sisterId);
        }
    }
}
$newsChannelId = $newsChannel ? (int)$newsChannel['id'] : 0;
$newsChildIds = $newsChannelId > 0 ? channelModel()->getChildIds($newsChannelId) : [];

// 处理 AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');

    if ($action === 'delete') {
        requirePermission('delete_article');
        // 文章入口只处理文章行：案例/单页/下载同表，光有模块权限拦不住跨类型删除
        $id = postInt('id');
        requireContentRowOfType($id, 'article', 'delete');
        contentModel()->deleteById($id);
        adminLog('article', 'delete', "删除文章ID: $id");
        success();
    }

    if ($action === 'duplicate') {
        $id  = postInt('id');
        $src = requireContentRowOfType($id, 'article');
        // 复制为草稿：清主键/统计/时间，重算 slug；translation_group_id 必须清零，
        // 否则副本会被当成原文的翻译行而在语言切换时相互覆盖。
        unset($src['id'], $src['deleted_at']);
        $src['title']                = $src['title'] . ' ' . __('admin_copy_suffix');
        $src['slug']                 = resolveSlug('', (string) $src['title'], 'contents', 0);
        $src['status']               = 0;
        $src['views']                = 0;
        $src['translation_group_id'] = 0;
        $src['publish_time']         = 0;
        $src['created_at']           = time();
        $src['updated_at']           = time();
        $src['admin_id']             = $_SESSION['admin_id'] ?? 0;
        $newId = contentModel()->create($src);
        adminLog('article', 'duplicate', "复制文章 #$id → #$newId");
        success(['id' => $newId]);
    }

    if ($action === 'batch_delete') {
        requirePermission('delete_article');
        $ids = requireContentRowsOfType((array) ($_POST['ids'] ?? []), 'article', 'delete');
        if (!empty($ids)) {
            contentModel()->deleteByIds($ids);
            adminLog('article', 'batch_delete', '批量删除：' . implode(',', $ids));
        }
        success();
    }

    if ($action === 'batch_publish' || $action === 'batch_unpublish') {
        // 必须走模型：直接 UPDATE 不触发 data_changed，页面缓存与静态文件不会失效，
        // 匿名访客能继续读到已下架正文（2026-09-17 审计 F02 实测复现）。
        $ids = requireContentRowsOfType((array) ($_POST['ids'] ?? []), 'article');
        if (!empty($ids)) {
            $status = $action === 'batch_publish' ? 1 : 0;
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            contentModel()->updateWhere(
                ['status' => $status, 'updated_at' => time()],
                "id IN ({$placeholders})",
                $ids
            );
            if ($status === 1) {
                // 定时文章被「立即发布」：未来的发布时间改为现在，列表与前台不会挂着未来日期
                $now = time();
                contentModel()->updateWhere(['publish_time' => $now], "id IN ({$placeholders}) AND publish_time > ?", array_merge($ids, [$now]));
            }
            adminLog('article', $action, ($status ? '批量发布：' : '批量下架：') . implode(',', $ids));
        }
        success();
    }

    if ($action === 'toggle_status' || $action === 'toggle_top' || $action === 'toggle_recommend') {
        $id = postInt('id');
        requireContentRowOfType($id, 'article');
        $field = ['toggle_status' => 'status', 'toggle_top' => 'is_top', 'toggle_recommend' => 'is_recommend'][$action];
        $row = contentModel()->find($id);
        if ($field === 'status' && $row && (int) $row['status'] === 3) {
            // 定时文章「切换状态」= 立即发布（toggle 会把非 0 当成已发布而改成草稿）
            contentModel()->updateById($id, ['status' => 1, 'publish_time' => time(), 'updated_at' => time()]);
            success(['status' => 1]);
        }
        $newValue = contentModel()->toggle($id, $field);
        success([$field => $newValue]);
    }

    exit;
}

// 获取子栏目（替代原来的 article_categories）
$categories = [];
if ($newsChannelId > 0) {
    $categories = channelModel()->getFlatList($newsChannelId, 0, $_viewLang);
}
// 插件可接管文章分类（老站文章挂在 news 以外的栏目里）：返回栏目行数组即生效，列表范围随之改为这些栏目
$pluginCategories = adminArticleCategories((string) $_viewLang);
if ($pluginCategories !== null) $categories = $pluginCategories;

// 查询参数
$channelId = getInt('channel_id');
$status = get('status', '');
$keyword = get('keyword');
$page = max(1, getInt('page', 1));
$perPage = adminListPageSize('article', $page);

$offset = ($page - 1) * $perPage;

// a.deleted_at IS NULL：ContentModel 为软删除，后台列表此前是裸 SQL 漏了该过滤，
// 导致"删除后前台消失、后台仍显示"。回收站另设入口，主列表只看未删除。
$where = ['a.lang = ?', 'a.deleted_at IS NULL'];
$params = [$_viewLang];

// 限制只查询 news 栏目下的内容
if ($channelId > 0) {
    $where[] = 'a.channel_id = ?';
    $params[] = $channelId;
} elseif ($pluginCategories !== null) {
    $scopeIds = array_map(static fn(array $c): int => (int) $c['id'], $pluginCategories);
    $placeholders = implode(',', array_fill(0, count($scopeIds), '?')) ?: '0';
    $where[] = "(a.channel_id IN ({$placeholders}) OR (a.channel_id = 0 AND a.type = 'article'))";
    $params = array_merge($params, $scopeIds);
} elseif ($newsChannelId > 0) {
    // 编辑器未选子栏目时会回退到 news 根栏目，因此列表范围必须同时包含根栏目和子栏目。
    // channel_id=0 是更早版本留下的未分类文章，也继续显示，避免后台失去修改入口。
    $newsScopeIds = array_values(array_unique(array_merge([$newsChannelId], $newsChildIds)));
    $placeholders = implode(',', array_fill(0, count($newsScopeIds), '?'));
    $where[] = "(a.channel_id IN ({$placeholders}) OR (a.channel_id = 0 AND a.type = 'article'))";
    $params = array_merge($params, $newsScopeIds);
}

if (isset($status) && $status !== '') {
    $where[] = 'a.status = ?';
    $params[] = (int)$status;
}
if ((string) $keyword !== '') {
    $where[] = '(a.title LIKE ? OR a.summary LIKE ?)';
    $params[] = '%' . $keyword . '%';
    $params[] = '%' . $keyword . '%';
}

$whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$total = (int)db()->fetchColumn(
    "SELECT COUNT(*) FROM " . DB_PREFIX . "contents a {$whereSQL}",
    $params
);

$articles = db()->fetchAll(
    "SELECT a.*, c.name as channel_name, c.slug AS channel_slug, c.type AS channel_type
     FROM " . DB_PREFIX . "contents a
     LEFT JOIN " . DB_PREFIX . "channels c ON a.channel_id = c.id
     {$whereSQL} ORDER BY a.is_top DESC, a.id DESC LIMIT ? OFFSET ?",
    array_merge($params, [$perPage, $offset])
);

$pageTitle = __('admin_article');
$currentMenu = 'article';

require_once ROOT_PATH . '/admin/includes/trans_pills.php';
$transStatus = loadTransStatus('contents');

require_once ROOT_PATH . '/admin/includes/header.php';
require ROOT_PATH . '/admin/includes/workflow_nav.php';   // 「文章列表 / 文章分类」标签
?>

<?php echo renderAdminLangSwitcher($_viewLang); ?>

<?php /* 筛选栏 */ ?>
<div class="bg-white rounded-lg shadow mb-6">
    <form method="get" class="p-4 flex flex-wrap items-center gap-4">
            <?php echo renderAdminPageSize($perPage); ?>
        <input type="hidden" name="lang" value="<?php echo e($_viewLang); ?>">
        <select name="channel_id" aria-label="<?php echo e(__('admin_category')); ?>" class="border rounded px-3 py-2 text-sm">
            <option value=""><?php echo __('admin_all'); ?></option>
            <?php foreach ($categories as $cat): ?>
            <option value="<?php echo $cat['id']; ?>" <?php echo $channelId === (int)$cat['id'] ? 'selected' : ''; ?>>
                <?php echo e($cat['_prefix'] . $cat['name']); ?>
            </option>
            <?php endforeach; ?>
        </select>

        <select name="status" aria-label="<?php echo e(__('admin_status')); ?>" class="border rounded px-3 py-2 text-sm">
            <option value=""><?php echo __('admin_all'); ?></option>
            <option value="1" <?php echo $status === '1' ? 'selected' : ''; ?>><?php echo __('admin_published'); ?></option>
            <option value="0" <?php echo $status === '0' ? 'selected' : ''; ?>><?php echo __('admin_draft'); ?></option>
            <option value="3" <?php echo $status === '3' ? 'selected' : ''; ?>><?php echo __('admin_scheduled'); ?></option>
        </select>

        <div class="relative">
            <input type="text" name="keyword" value="<?php echo e($keyword); ?>"
                   placeholder="<?php echo __('admin_search'); ?>..."
                   class="border rounded pl-3 pr-8 py-2 text-sm w-48">
            <button type="submit" aria-label="<?php echo e(__('search')); ?>" class="absolute right-1 top-1/2 -translate-y-1/2 p-1 text-gray-500 hover:text-primary">
                <i class="ti ti-search text-base" aria-hidden="true"></i>
            </button>
        </div>

        <div class="ml-auto flex items-center gap-2">
            <?php if ($newsChannel && bloxPageEditorEnabled() && hasPermission('blox_edit') && hasPermission('edit_page')): ?>
            <a href="/admin/blox_editor.php?id=<?php echo (int) $newsChannel['id']; ?>"
               class="border border-primary text-primary hover:bg-primary hover:text-white px-4 py-2 rounded text-sm transition inline-flex items-center gap-1">
                <i class="ti ti-layout-dashboard text-base"></i>
                <?php echo e(__('blox_edit_news_page')); ?>
            </a>
            <?php endif; ?>
            <a href="/admin/article_edit.php<?php echo e($_lang['qs']); ?>" class="bg-primary hover:bg-secondary text-white px-4 py-2 rounded text-sm transition">
                + <?php echo __('admin_add'); ?>
            </a>
        </div>
    </form>
</div>

<?php /* 文章列表 */ ?>
<div class="bg-white rounded-lg shadow">
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="bg-gray-50 text-left">
                    <th class="px-4 py-3 w-8"><input type="checkbox" id="checkAll"></th>
                    <th class="px-4 py-3"><?php echo __('admin_title_label'); ?></th>
                    <th class="px-4 py-3"><?php echo __('admin_category'); ?></th>
                    <th class="px-4 py-3"><?php echo __('admin_top'); ?></th>
                    <th class="px-4 py-3"><?php echo __('admin_recommend'); ?></th>
                    <th class="px-4 py-3"><?php echo __('detail_views'); ?></th>
                    <th class="px-4 py-3"><?php echo __('admin_date'); ?></th>
                    <th class="px-4 py-3"><?php echo e(__('admin_translation')); ?></th>
                </tr>
            </thead>
            <tbody class="divide-y">
                <?php if (empty($articles)): ?>
                <tr><td colspan="7" class="px-4 py-8 text-center text-gray-400"><?php echo __('admin_no_data'); ?></td></tr>
                <?php else: ?>
                <?php foreach ($articles as $item): ?>
                <tr class="group hover:bg-gray-50" id="row-<?php echo $item['id']; ?>">
                    <td class="px-4 py-3"><input type="checkbox" name="ids[]" value="<?php echo $item['id']; ?>" class="row-check"></td>
                    <td class="px-4 py-3">
                        <div class="flex items-center gap-3">
                            <?php if ($item['cover']): ?>
                            <img src="<?php echo e(thumbnail($item['cover'], 'thumb')); ?>" alt="" class="w-10 h-10 rounded object-cover flex-shrink-0">
                            <?php else: ?>
                            <?php // 无封面用同尺寸占位，保证标题列左边缘始终对齐 ?>
                            <span class="w-10 h-10 rounded bg-gray-100 text-gray-300 flex items-center justify-center flex-shrink-0" title="<?php echo __('admin_no_cover'); ?>">
                                <i class="ti ti-photo text-lg"></i>
                            </span>
                            <?php endif; ?>
                            <div class="min-w-0">
                                <div class="flex items-center gap-2 min-w-0">
                                    <a href="/admin/article_edit.php?id=<?php echo $item['id']; ?>" class="text-gray-800 hover:text-primary font-medium line-clamp-1">
                                        <?php echo e($item['title']); ?>
                                    </a>
                                    <?php // 草稿在前台不可访问，标题旁直接标明，避免点「查看」得到 404 ?>
                                    <?php if (empty($item['status'])): ?>
                                    <span class="shrink-0 text-[10px] font-semibold px-1.5 py-0.5 rounded bg-amber-100 text-amber-700"
                                          title="<?php echo e(__('admin_draft_not_public')); ?>"><?php echo __('admin_draft'); ?></span>
                                    <?php elseif ((int) $item['status'] === 3): ?>
                                    <span class="shrink-0 text-[10px] font-semibold px-1.5 py-0.5 rounded bg-orange-100 text-orange-700" data-testid="article-scheduled-badge"
                                          title="<?php echo e(__('admin_scheduled') . '：' . date('Y-m-d H:i', (int) $item['publish_time'])); ?>"><?php echo __('admin_scheduled'); ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php // 行内操作（借鉴 WordPress）：桌面端悬停显现，移动端常驻；
                                      // 始终占位，避免悬停时行高跳动 ?>
                                <div class="row-actions mt-1 flex items-center gap-2 text-sm text-gray-600 opacity-100 md:opacity-0 md:group-focus-within:opacity-100 md:group-hover:opacity-100 transition-opacity">
                                    <a href="/admin/article_edit.php?id=<?php echo $item['id']; ?>" class="hover:text-primary hover:underline"><?php echo __('admin_edit'); ?></a>
                                    <span class="text-gray-300">|</span>
                                    <button type="button" onclick="duplicateItem(<?php echo $item['id']; ?>)" class="hover:text-primary hover:underline"><?php echo __('admin_duplicate'); ?></button>
                                    <span class="text-gray-300">|</span>
                                    <?php if (hasPermission('delete_article')): ?>
                                    <button type="button" onclick="deleteItem(<?php echo $item['id']; ?>)" class="hover:text-primary hover:underline"><?php echo __('admin_move_to_trash'); ?></button>
                                    <span class="text-gray-300">|</span>
                                    <?php endif; ?>
                                    <?php if ((int) $item['status'] !== 1): ?>
                                    <?php // 草稿与定时文章前台不可访问，给「预览」：带签名 token，仅签发者本人可看 ?>
                                    <a href="<?php echo e(contentUrl($item)); ?><?php echo (str_contains(contentUrl($item), '?') ? '&' : '?'); ?>preview=<?php echo e(contentPreviewToken((int) $item['id'])); ?>"
                                       target="_blank" rel="noopener" class="text-amber-600 hover:text-amber-700 hover:underline"
                                       title="<?php echo e(__('admin_draft_not_public')); ?>"><?php echo __('admin_preview'); ?></a>
                                    <?php else: ?>
                                    <a href="<?php echo e(contentUrl($item)); ?>" target="_blank" rel="noopener" class="hover:text-primary hover:underline"><?php echo __('admin_view'); ?></a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </td>
                    <td class="px-4 py-3 text-gray-500"><?php echo e($item['channel_name'] ?? '-'); ?></td>
                    <td class="px-4 py-3">
                        <button onclick="toggleTop(<?php echo $item['id']; ?>)" class="top-btn-<?php echo $item['id']; ?>">
                            <?php echo $item['is_top'] ? '<span class="text-red-500">' . __('admin_yes') . '</span>' : '<span class="text-gray-300">' . __('admin_no') . '</span>'; ?>
                        </button>
                    </td>
                    <td class="px-4 py-3">
                        <button onclick="toggleRecommend(<?php echo $item['id']; ?>)" class="rec-btn-<?php echo $item['id']; ?>">
                            <?php echo $item['is_recommend'] ? '<span class="text-orange-500">' . __('admin_yes') . '</span>' : '<span class="text-gray-300">' . __('admin_no') . '</span>'; ?>
                        </button>
                    </td>
                    <td class="px-4 py-3 text-gray-500"><?php echo number_format((int)$item['views']); ?></td>
                    <?php // 日期列合并状态（借鉴 WordPress）：状态可点切换，下方是发布/更新时间 ?>
                    <td class="px-4 py-3 whitespace-nowrap">
                        <?php if ((int) $item['status'] === 3): ?>
                        <?php // 定时文章不做一键切换（含义不明）：到点自动发布，改动请进编辑页或用批量「发布」立即发布 ?>
                        <span class="text-sm block text-orange-500"><?php echo __('admin_scheduled'); ?></span>
                        <?php else: ?>
                        <button onclick="toggleStatus(<?php echo $item['id']; ?>)" class="status-btn-<?php echo $item['id']; ?> text-sm block">
                            <?php if ($item['status']): ?>
                            <span class="text-green-600"><?php echo __('admin_published'); ?></span>
                            <?php else: ?>
                            <span class="text-gray-400"><?php echo __('admin_draft'); ?></span>
                            <?php endif; ?>
                        </button>
                        <?php endif; ?>
                        <span class="text-gray-400 text-xs">
                            <?php $_ts = (int) ($item['publish_time'] ?: $item['updated_at'] ?? 0); ?>
                            <?php echo $_ts ? date('Y-m-d H:i', $_ts) : '-'; ?>
                        </span>
                    </td>
                    <td class="px-4 py-3"><?php echo renderTransPills((int)$item['id'], $transStatus, '/admin/article_edit.php'); ?></td>
                </tr>
                <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php /* 底部操作栏 & 分页 */ ?>
    <div class="px-4 py-3 border-t flex items-center justify-between">
        <?php // 批量操作（借鉴 WordPress）：下拉选动作 + 应用按钮，替代并排按钮，
              // 避免误点破坏性操作，也便于以后加动作而不撑长工具栏 ?>
        <?php // 批量翻译（2.4.0）：站点启用了第二种语言、账号能用 AI 翻译时出现（只翻默认语言的文章）
              $tbtLangs = in_array('article', translationBatchTypes(), true) ? array_diff_key(enabledLanguages(), [(string) config('site_lang', 'zh-CN') => true]) : []; ?>
        <div class="flex items-center gap-2">
            <select id="bulkAction" aria-label="<?php echo e(__('admin_bulk_actions')); ?>" class="border rounded px-3 py-1.5 text-sm bg-white">
                <option value=""><?php echo __('admin_bulk_actions'); ?></option>
                <option value="batch_publish"><?php echo __('admin_published'); ?></option>
                <option value="batch_unpublish"><?php echo __('admin_unpublished'); ?></option>
                <?php if (hasPermission('delete_article')): ?><option value="batch_delete"><?php echo __('admin_move_to_trash'); ?></option><?php endif; ?>
                <?php if ($tbtLangs !== []): ?><option value="batch_translate"><?php echo e(__('tbt_bulk')); ?></option><?php endif; ?>
            </select>
            <?php if ($tbtLangs !== []): ?><a href="<?php echo e(BasePath::url('/admin/translation_tasks.php')); ?>" class="text-sm text-primary hover:underline"><?php echo e(__('tbt_title')); ?></a><?php endif; ?>
            <button onclick="applyBulk()" class="border px-4 py-1.5 rounded text-sm hover:bg-gray-50 text-gray-700"><?php echo __('admin_apply'); ?></button>
            <span id="bulkCount" class="text-xs text-gray-400"></span>
        </div>
        <?php if ($total > $perPage): ?>
        <div class="flex items-center gap-2 text-sm">
            <span class="text-gray-400"><?php echo str_replace(':n', (string) $total, e(__('admin_total_n'))); ?></span>
            <?php
            $totalPages = (int)ceil($total / $perPage);
            $qstr = http_build_query(array_filter(
                [
                    'channel_id' => $channelId,
                    'status' => $status,
                    'keyword' => $keyword,
                    'lang' => $paginationLang,
                    'per_page' => $perPage,
                ],
                static fn(mixed $value): bool => $value !== '' && $value !== null
            ));
            ?>
            <?php if ($page > 1): ?>
            <a href="?page=<?php echo $page - 1; ?>&<?php echo $qstr; ?>" class="px-3 py-1 border rounded hover:bg-gray-50"><?php echo __('list_prev_page'); ?></a>
            <?php endif; ?>
            <?php if ($page < $totalPages): ?>
            <a href="?page=<?php echo $page + 1; ?>&<?php echo $qstr; ?>" class="px-3 py-1 border rounded hover:bg-gray-50"><?php echo __('list_next_page'); ?></a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<script>
document.getElementById('checkAll')?.addEventListener('change', function() {
    document.querySelectorAll('.row-check').forEach(cb => cb.checked = this.checked);
});

async function postAction(action, data = {}) {
    const formData = new FormData();
    formData.append('action', action);
    for (const [k, v] of Object.entries(data)) {
        if (Array.isArray(v)) v.forEach(i => formData.append(k + '[]', i));
        else formData.append(k, v);
    }
    const res = await fetch('', { method: 'POST', body: formData });
    return await safeJson(res);
}

async function toggleStatus(id) {
    const data = await postAction('toggle_status', { id });
    if (data.code === 0) location.reload();
}
async function toggleTop(id) {
    const data = await postAction('toggle_top', { id });
    if (data.code === 0) location.reload();
}
async function toggleRecommend(id) {
    const data = await postAction('toggle_recommend', { id });
    if (data.code === 0) location.reload();
}
async function deleteItem(id) {
    if (!confirm(<?= jsString(__('admin_confirm_delete')) ?>)) return;
    const data = await postAction('delete', { id });
    if (data.code === 0) { document.getElementById('row-' + id)?.remove(); showMessage(<?= jsString(__('admin_deleted')) ?>); }
}
async function duplicateItem(id) {
    const data = await postAction('duplicate', { id });
    if (data.code === 0) {
        showMessage(<?= jsString(__('admin_duplicated')) ?>);
        setTimeout(() => location.href = (window.YK_BASE || '') + '/admin/article_edit.php?id=' + data.data.id, 700);
    } else {
        showMessage(data.msg, 'error');
    }
}
function applyBulk() {
    const sel = document.getElementById('bulkAction');
    if (!sel.value) { showMessage(<?= jsString(__('admin_bulk_pick_action')) ?>, 'error'); return; }
    batchAction(sel.value);
}
// 选中数量实时提示，动作前心里有数
function refreshBulkCount() {
    const n = document.querySelectorAll('.row-check:checked').length;
    const el = document.getElementById('bulkCount');
    if (el) el.textContent = n ? (<?= jsString(__('admin_selected_prefix')) ?> + n) : '';
}
document.addEventListener('change', function (e) {
    if (e.target.classList && (e.target.classList.contains('row-check') || e.target.id === 'checkAll')) refreshBulkCount();
});
async function batchAction(action) {
    const ids = [...document.querySelectorAll('.row-check:checked')].map(cb => cb.value);
    if (!ids.length) { showMessage(<?= jsString(__('admin_please_select')) ?>, 'error'); return; }
    if (action === 'batch_translate') { document.getElementById('tbtDialog').showModal(); return; }
    const labels = {
        batch_publish: <?= jsString(__('admin_published')) ?>,
        batch_unpublish: <?= jsString(__('admin_unpublished')) ?>,
        batch_delete: <?= jsString(__('admin_move_to_trash')) ?>
    };
    if (!confirm(<?= jsString(__('admin_bulk_confirm_prefix')) ?> + (labels[action] || '') + ' ' + ids.length + (' ' + <?= jsString(__('admin_bulk_confirm_suffix')) ?>))) return;
    const data = await postAction(action, { ids });
    if (data.code === 0) { showMessage(<?= jsString(__('admin_success')) ?>); setTimeout(() => location.reload(), 1000); }
}
</script>
<?php require_once ROOT_PATH . '/admin/includes/batch_translate_dialog.php'; renderBatchTranslateDialog('article', $tbtLangs); ?>

<?php adminModuleEnd(); ?>
<?php require_once ROOT_PATH . '/admin/includes/footer.php'; ?>
