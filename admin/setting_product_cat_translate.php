<?php
/**
 * Yikai CMS - 产品分类翻译
 */
declare(strict_types=1);

define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/config.php';
require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/admin/includes/auth.php';

checkLogin();
requirePermission('*');

$defaultLang = config('site_lang', 'zh-CN');
$allLangs = availableLanguages();
$otherLangs = $allLangs;
unset($otherLangs[$defaultLang]);

$targetLang = get('lang', array_key_first($otherLangs) ?? 'en');
if (!isset($otherLangs[$targetLang])) $targetLang = array_key_first($otherLangs) ?? 'en';

$catTable = DB_PREFIX . 'product_categories';

// 源分类
$srcCats = db()->fetchAll(
    "SELECT * FROM {$catTable} WHERE lang = ? ORDER BY parent_id ASC, sort_order ASC, id ASC",
    [$defaultLang]
);

// 目标语言已有分类
$targetCats = [];
$targetRows = db()->fetchAll("SELECT * FROM {$catTable} WHERE lang = ?", [$targetLang]);
foreach ($targetRows as $r) {
    if ($r['translation_group_id'] > 0) $targetCats[(int)$r['translation_group_id']] = $r;
}

// POST 处理
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = post('action');

    if ($action === 'save') {
        $names = $_POST['name'] ?? [];
        $created = 0;
        $updated = 0;
        $proposed = 0;
        $kept = 0;
        $conflicts = [];
        // 2.4.0 执行单第 07 项：已有的分类译文与 AI 翻译、批量翻译同一条保护规则（TranslationWrite::apply）——
        // 已上线、人改过、审过或来历不明的不直接改名：名称存为待审，到产品分类列表的编辑弹窗里确认；没人动过的机器草稿照旧直接改
        require_once ROOT_PATH . '/includes/TranslationWrite.php';
        $catStates = new TranslationState(db());
        $isProtected = static function (array $target, array $src) use ($catStates): bool {
            if (TranslationWrite::isLive($target)) return true;
            return TranslationState::status($catStates->link('product_categories', (int) $target['id']),
                TranslationState::rowPrint($src, 'name', 'description'), TranslationState::rowPrint($target, 'name', 'description'))['protected'];
        };
        // 并发（所有者 12-11 复核）：$targetCats 是进 POST 之前读的快照。与 TranslationWrite 同一做法——每一笔写入都在事务里
        // 锁行重读：锁到的行与快照不同（期间被人发布、手改或删了）就不写，报单条翻译同一句冲突提示；相同才按这一刻的行判定保护。
        // 受保护的走 TranslationWrite::propose：它自己再锁原文与译文行重读，期间有变化同样报冲突、不存待审
        $writer = new TranslationWrite(db());
        /** @return array{0:string,1:?array<string,mixed>} [冲突代码（空串＝与快照相同）, 锁住的当前行] */
        $lockSame = static function (array $snapshot): array {
            $locked = db()->lockRow('product_categories', (int) $snapshot['id']);
            if ($locked === null) return ['target_deleted', null];
            if (TranslationWrite::fingerprint($locked) === TranslationWrite::fingerprint($snapshot)) return ['', $locked];
            $published = (int) ($locked['status'] ?? 0) !== 0 && (int) ($locked['status'] ?? 0) !== (int) ($snapshot['status'] ?? 0);
            return [$published ? 'target_published' : 'target_changed', $locked];
        };
        /**
         * 锁行、比对快照、按当前行判定保护，都没问题才执行 $write（同一事务）。
         * @return array{0:string,1:bool} [冲突代码, 当前行是否受保护]
         */
        $guardedWrite = static function (array $snapshot, array $src, Closure $write) use ($lockSame, $isProtected): array {
            db()->beginTransaction();
            try {
                [$conflict, $locked] = $lockSame($snapshot);
                $protected = $conflict === '' && $locked !== null && $isProtected($locked, $src);
                if ($conflict === '' && !$protected) $write();
                db()->commit();
            } catch (\Throwable $e) {
                db()->rollback();
                throw $e;
            }
            return [$conflict, $protected];
        };
        $conflictNote = static function (array $cat, string $code) use (&$conflicts): void {
            $conflicts[] = '「' . (string) $cat['name'] . '」' . __('lse_conflict_' . $code);
        };

        try {
            $idMap = [];
            foreach ($srcCats as $cat) {
                $catId = (int)$cat['id'];
                $groupId = (int)($cat['translation_group_id'] ?: $catId);
                if (!$cat['translation_group_id']) {
                    db()->execute("UPDATE {$catTable} SET translation_group_id = ? WHERE id = ?", [$catId, $catId]);
                    $cat['translation_group_id'] = $catId;   // 原文快照跟着改，propose 重读原文时才对得上
                }

                $newName = trim($names[$catId] ?? '');
                if ($newName === '') continue;

                if (isset($targetCats[$groupId])) {
                    $target = $targetCats[$groupId];
                    $idMap[$catId] = (int) $target['id'];
                    if ($newName === (string) $target['name']) continue;
                    [$conflict, $protected] = $guardedWrite($target, $cat, static function () use ($catTable, $newName, $targetLang, $target): void {
                        db()->execute("UPDATE {$catTable} SET name = ?, lang = ? WHERE id = ?", [$newName, $targetLang, (int) $target['id']]);
                    });
                    if ($conflict === '' && $protected) {
                        $conflict = $writer->propose(['table' => 'product_categories', 'model' => productCategoryModel(), 'lang' => $targetLang, 'group_id' => $groupId,
                            'src' => $cat, 'src_page' => null, 'target' => $target, 'target_page' => null,
                            'title_key' => 'name', 'summary_key' => 'description', 'body_field' => 'content'], ['title' => $newName])['conflict'];
                        if ($conflict === '') $proposed++;
                    } elseif ($conflict === '') $updated++;
                    if ($conflict !== '') $conflictNote($cat, $conflict);
                } else {
                    $slug = $cat['slug'] ? $targetLang . '-' . $cat['slug'] : '';
                    if ($slug) {
                        $existSlug = db()->fetchOne("SELECT * FROM {$catTable} WHERE slug = ?", [$slug]);
                        // 别名撞上的是另一条已上线或受保护的分类：不改它的名称、语言与翻译组（同样锁行、按当前行判定）
                        if ($existSlug) {
                            [$conflict, $protected] = $guardedWrite($existSlug, $cat, static function () use ($catTable, $newName, $targetLang, $groupId, $existSlug): void {
                                db()->execute("UPDATE {$catTable} SET name = ?, lang = ?, translation_group_id = ? WHERE id = ?",
                                    [$newName, $targetLang, $groupId, (int) $existSlug['id']]);
                            });
                            if ($conflict !== '') $conflictNote($cat, $conflict);
                            elseif ($protected) $kept++;
                            else {
                                $idMap[$catId] = (int) $existSlug['id'];
                                $updated++;
                            }
                            continue;
                        }
                    }
                    $parentId = 0;
                    if ($cat['parent_id'] > 0 && isset($idMap[(int)$cat['parent_id']])) {
                        $parentId = $idMap[(int)$cat['parent_id']];
                    }
                    $newId = (int)db()->insert('product_categories', [
                        'parent_id' => $parentId,
                        'name' => $newName,
                        'slug' => $slug,
                        'lang' => $targetLang,
                        'translation_group_id' => $groupId,
                        'image' => $cat['image'] ?? '',
                        'description' => '',
                        'seo_title' => '',
                        'seo_keywords' => '',
                        'seo_description' => '',
                        'status' => (int)($cat['status'] ?? 1),
                        'is_nav' => (int)($cat['is_nav'] ?? 1),
                        'sort_order' => (int)($cat['sort_order'] ?? 0),
                        'created_at' => time(),
                    ]);
                    $idMap[$catId] = $newId;
                    $created++;
                }
            }
        } catch (\Throwable $e) {
            error(str_replace(':error', $e->getMessage(), __('atr_save_failed')));
        }

        adminLog('setting', 'product_cat_translate', "产品分类翻译({$targetLang}): 创建{$created}, 更新{$updated}, 待审{$proposed}, 未改{$kept}, 冲突" . count($conflicts));
        $message = str_replace([':created', ':updated'], [(string) $created, (string) $updated], __('atr_save_success'));
        if ($proposed > 0) $message .= ' ' . str_replace(':count', (string) $proposed, __('atr_save_proposed'));
        if ($kept > 0) $message .= ' ' . str_replace(':count', (string) $kept, __('atr_save_kept'));
        if ($conflicts !== []) $message .= ' ' . implode(' ', $conflicts);
        success(['proposed' => $proposed, 'kept' => $kept, 'conflicts' => count($conflicts)], $message);
    }

    if ($action === 'ai_translate') {
        $toTranslate = [];
        foreach ($srcCats as $cat) {
            $groupId = (int)($cat['translation_group_id'] ?: $cat['id']);
            if (isset($targetCats[$groupId])) continue;
            if (dictTranslateTo($cat['name'], $targetLang)) continue;
            $toTranslate[] = $cat['name'];
        }
        if (empty($toTranslate)) {
            success([], str_replace(':item', __('atr_item_product_categories'), __('atr_all_done')));
            exit;
        }
        require_once ROOT_PATH . '/includes/AiService.php';
        $encryptedKey = config('ai_api_key', '');
        $aiKey = $encryptedKey ? AiService::decryptKey($encryptedKey) : '';
        if (!$aiKey) error(__('atr_ai_key_required'));

        $langName = $allLangs[$targetLang] ?? $targetLang;
        $prompt = "Translate the following Chinese product category names to {$langName}. Return ONLY a JSON object mapping Chinese to translation. No explanation.\n\n" . json_encode($toTranslate, JSON_UNESCAPED_UNICODE);
        $ai = new AiService(config('ai_provider', 'openai'), $aiKey, null);   // 模型跟随主 API，未填用该服务商默认（不再硬塞 gpt-4o-mini）
        $result = $ai->chat($prompt, 'You are a professional translator. Return only valid JSON.', 0.3);
        if (!$result['success']) error(str_replace(':error', (string) ($result['error'] ?? __('atr_unknown_error')), __('atr_ai_failed')));

        $content = preg_replace('/^```json\s*|```\s*$/m', '', trim($result['content'] ?? ''));
        $translations = json_decode($content, true);
        if (!is_array($translations)) error(__('atr_ai_bad_format'));
        success(['translations' => $translations], __('atr_ai_done'));
    }
}

// 重新加载
$targetRows = db()->fetchAll("SELECT * FROM {$catTable} WHERE lang = ?", [$targetLang]);
$targetCats = [];
foreach ($targetRows as $r) {
    if ($r['translation_group_id'] > 0) $targetCats[(int)$r['translation_group_id']] = $r;
}

$pageTitle = str_replace(':item', __('atr_item_product_categories'), __('atr_title'));
$currentMenu = 'setting_product_cat_translate';

require_once ROOT_PATH . '/admin/includes/header.php';
?>

<div>
    <div class="bg-white rounded-lg shadow mb-6 px-6 py-4 flex items-center justify-between">
        <div class="flex items-center gap-4">
            <span class="text-sm text-gray-500"><?php echo e(__('atr_translate_to')); ?></span>
            <?php foreach ($otherLangs as $lc => $ll): ?>
            <a href="?lang=<?php echo e($lc); ?>"
               class="px-4 py-1.5 rounded-full text-sm border transition <?php echo $lc === $targetLang ? 'bg-primary text-white border-primary' : 'text-gray-600 border-gray-200 hover:border-primary hover:text-primary'; ?>">
                <?php echo e($ll); ?>
            </a>
            <?php endforeach; ?>
        </div>
        <a href="/admin/setting_channel_translate.php?lang=<?php echo e($targetLang); ?>" class="text-sm text-gray-400 hover:text-primary">← <?php echo e(str_replace(':item', __('atr_item_channels'), __('atr_title'))); ?></a>
    </div>

    <form id="translateForm">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="save">

        <div class="bg-white rounded-lg shadow">
            <div class="px-6 py-4 border-b flex items-center justify-between">
                <h2 class="font-bold text-gray-800">
                    <?php echo e($allLangs[$defaultLang]); ?> → <?php echo e($allLangs[$targetLang] ?? $targetLang); ?>
                </h2>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="fillDict()" class="text-xs border rounded px-3 py-1.5 hover:bg-gray-50 transition"><?php echo e(__('atr_dict_fill')); ?></button>
                    <button type="button" onclick="aiTranslate()" class="text-xs border rounded px-3 py-1.5 hover:bg-gray-50 transition text-primary border-primary"><?php echo e(__('atr_ai_empty')); ?></button>
                </div>
            </div>
            <div class="divide-y">
                <?php if (empty($srcCats)): ?>
                <div class="px-6 py-8 text-center text-gray-400 text-sm"><?php echo e(str_replace(':item', __('atr_item_product_categories'), __('atr_no_items'))); ?></div>
                <?php endif; ?>

                <?php foreach ($srcCats as $cat):
                    $catId = (int)$cat['id'];
                    $groupId = (int)($cat['translation_group_id'] ?: $catId);
                    $existing = $targetCats[$groupId] ?? null;
                    $dictResult = dictTranslateTo($cat['name'], $targetLang);
                    $currentValue = $existing ? $existing['name'] : '';
                    $indent = $cat['parent_id'] > 0;
                ?>
                <div class="px-6 py-3 flex items-center gap-4 hover:bg-gray-50" data-src-name="<?php echo e($cat['name']); ?>">
                    <div class="w-1/3 text-sm <?php echo $indent ? 'pl-6' : 'font-medium'; ?>">
                        <?php if ($indent): ?><span class="text-gray-300 mr-1">└</span><?php endif; ?>
                        <?php echo e($cat['name']); ?>
                    </div>
                    <div class="flex-1">
                        <input type="text" name="name[<?php echo $catId; ?>]"
                               value="<?php echo e($currentValue); ?>"
                               placeholder="<?php echo e($dictResult ?? ''); ?>"
                               data-dict="<?php echo e($dictResult ?? ''); ?>"
                               class="w-full border rounded px-3 py-1.5 text-sm focus:ring-2 focus:ring-primary focus:border-primary outline-none <?php echo $currentValue ? 'border-green-300' : ($dictResult ? 'border-blue-200' : 'border-gray-200'); ?>">
                    </div>
                    <div class="w-16 text-center">
                        <?php if ($currentValue): ?>
                        <span class="text-xs text-green-500">✓</span>
                        <?php elseif ($dictResult): ?>
                        <span class="text-xs text-blue-400"><?php echo e(__('atr_dictionary')); ?></span>
                        <?php else: ?>
                        <span class="text-xs text-gray-300">—</span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="px-6 py-4 border-t flex items-center justify-between">
                <span class="text-xs text-gray-400">
                    <?php echo e(str_replace([':total', ':translated', ':item'], [(string) count($srcCats), (string) count(array_filter($targetCats)), __('atr_item_product_categories')], __('atr_count_summary'))); ?>
                </span>
                <button type="submit" class="bg-primary hover:bg-secondary text-white px-6 py-2 rounded transition inline-flex items-center gap-2">
                    <i class="ti ti-check text-base"></i>
                    <?php echo e(__('atr_save')); ?>
                </button>
            </div>
        </div>
    </form>
</div>

<script>
async function aiTranslate() {
    var empties = [];
    document.querySelectorAll('#translateForm input[type=text]').forEach(function(input) {
        if (!input.value && !input.dataset.dict) {
            var row = input.closest('[data-src-name]');
            if (row) empties.push(row.dataset.srcName);
        }
    });
    if (empties.length === 0) {
        showMessage(<?php echo json_encode(str_replace(':item', __('atr_item_product_categories'), __('atr_no_empty')), JSON_UNESCAPED_UNICODE); ?>);
        return;
    }
    if (!confirm(<?php echo json_encode(str_replace(':item', __('atr_item_product_categories'), __('atr_ai_confirm')), JSON_UNESCAPED_UNICODE); ?>.replace(':n', empties.length))) return;

    var fd = new FormData();
    fd.append('action', 'ai_translate');
    fd.append('<?php echo CSRF_TOKEN_NAME; ?>', '<?php echo csrfToken(); ?>');
    try {
        var resp = await fetch(location.href, { method: 'POST', body: fd });
        var data = await safeJson(resp);
        if (data.code === 0 && data.data && data.data.translations) {
            var t = data.data.translations;
            var filled = 0;
            document.querySelectorAll('#translateForm [data-src-name]').forEach(function(row) {
                var name = row.dataset.srcName;
                var input = row.querySelector('input[type=text]');
                if (!input.value && t[name]) {
                    input.value = t[name];
                    input.classList.add('border-purple-300');
                    filled++;
                }
            });
            showMessage(<?php echo json_encode(__('atr_ai_filled'), JSON_UNESCAPED_UNICODE); ?>.replace(':n', filled));
        } else {
            showMessage(data.msg || <?php echo json_encode(__('atr_ai_failed_short'), JSON_UNESCAPED_UNICODE); ?>, 'error');
        }
    } catch(e) { showMessage(<?php echo json_encode(__('admin_request_failed'), JSON_UNESCAPED_UNICODE); ?>, 'error'); }
}

function fillDict() {
    var filled = 0;
    document.querySelectorAll('#translateForm input[type=text][data-dict]').forEach(function(input) {
        if (!input.value && input.dataset.dict) {
            input.value = input.dataset.dict;
            input.classList.add('border-blue-300');
            filled++;
        }
    });
    showMessage(<?php echo json_encode(__('atr_dict_filled'), JSON_UNESCAPED_UNICODE); ?>.replace(':n', filled));
}

document.getElementById('translateForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    var fd = new FormData(this);
    var resp = await fetch(location.href, { method: 'POST', body: fd });
    var data = await safeJson(resp);
    if (data.code === 0) {
        showMessage(data.msg || <?php echo json_encode(__('admin_saved'), JSON_UNESCAPED_UNICODE); ?>);
        setTimeout(function() { location.reload(); }, 800);
    } else {
        showMessage(data.msg || <?php echo json_encode(__('admin_save_failed'), JSON_UNESCAPED_UNICODE); ?>, 'error');
    }
});
</script>

<?php require_once ROOT_PATH . '/admin/includes/footer.php'; ?>
