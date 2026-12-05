<?php
/**
 * 首页产品手动选择与排序（2.4.0 路线图 4.5 第 7 项，移植自 7840cf88）的夹具：只在 run-local 建的一次性 SQLite 站点上运行。
 *
 *   seed     简中默认站点，启用 zh-CN / en；首页是已发布的 Blox 文档（旧格式：产品区块没有 product_selection，草稿与发布相同），
 *            产品区块沿用旧的自动配置（home_blocks_config 里 channel:5 = 推荐优先、4 个）；
 *            行动号召区块有按语言的覆盖标题（中文共享、英文自己的），用来证明改选品不碰别的语言文字。
 *            另建简中 Alpha / Beta / 草稿 / 回收站四个产品与英文 Alpha / Beta 译文（型号都以 ORDER- 开头）。
 *   state    草稿与已发布文档里产品区块的 product_selection，以及去掉它之后的文档摘要（判断别的内容有没有变）
 *   restore  还原夹具改过的设置，删掉夹具建的产品
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
define('ROOT_PATH', dirname(__DIR__, 2));
if (!str_starts_with(basename(ROOT_PATH), 'yikai-e2e-')
    || realpath(dirname(ROOT_PATH)) !== realpath(sys_get_temp_dir())
    || !is_file(ROOT_PATH . '/storage/.smoke-state-backup/manifest.json')) {
    throw new RuntimeException('Disposable runner site required');
}
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/hooks.php';
require ROOT_PATH . '/includes/models/autoload.php';
require ROOT_PATH . '/includes/builder/bootstrap.php';
if (DB_DRIVER !== 'sqlite' || parse_url(SITE_URL, PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Local SQLite required');
}

const ORDER_CHANNEL = 5;
const ORDER_BLOCK = 'channel:5';
const ORDER_ELEMENT = 'home_e_products';
$backup = ROOT_PATH . '/storage/home-product-order-fixture.json';
$settings = ['site_lang', 'enabled_languages', 'html_cache_enabled', 'url_mode', 'home_layout_active',
    'home_blox_data', 'home_blox_published', 'home_blox_active', 'home_blox_history', 'home_blocks_config'];
$prefix = DB_PREFIX;
$action = $argv[1] ?? '';

/** @return array{selection:mixed,blocks:array<string,mixed>} 产品区块的选品；各首页区块去掉选品后的数据（按元素 id） */
function orderDocumentState(string $key): array
{
    $document = json_decode((string) db()->fetchColumn('SELECT value FROM ' . DB_PREFIX . 'settings WHERE "key" = ?', [$key]), true);
    $selection = null;
    $blocks = [];
    $walk = static function (mixed $node) use (&$walk, &$selection, &$blocks): void {
        if (!is_array($node)) return;
        if (($node['type'] ?? '') === 'home-block' && is_array($node['data'] ?? null)) {
            $data = $node['data'];
            // 编辑器按编辑语言把栏目区块换成该语言的栏目行（英文里存成 channel:31），前台再按翻译组换回来：按翻译组比较
            if (preg_match('/^channel:(\d+)$/D', (string) ($data['block_type'] ?? ''), $match)) {
                $group = (int) db()->fetchColumn('SELECT translation_group_id FROM ' . DB_PREFIX . 'channels WHERE id = ?', [(int) $match[1]]);
                $data['block_type'] = 'channel-group:' . ($group ?: (int) $match[1]);
            }
            if (($node['id'] ?? '') === ORDER_ELEMENT) $selection = $data['product_selection'] ?? null;
            unset($data['product_selection']);
            ksort($data);
            $blocks[(string) ($node['id'] ?? '')] = $data;
        }
        foreach ($node as $child) $walk($child);
    };
    $walk(is_array($document) ? $document : []);
    ksort($blocks);
    return ['selection' => $selection, 'blocks' => $blocks];
}

if ($action === 'state') {
    echo json_encode([
        'active' => (string) config('home_blox_active', ''),
        'draft' => orderDocumentState('home_blox_data'),
        'published' => orderDocumentState('home_blox_published'),
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}
if ($action === 'restore') {
    if (!is_file($backup)) exit;
    $state = json_decode((string) file_get_contents($backup), true, 32, JSON_THROW_ON_ERROR);
    foreach ($state['settings'] as $key => $row) {
        db()->delete('settings', '"key" = ?', [$key]);
        if ($row !== null) db()->insert('settings', $row);
    }
    db()->execute("DELETE FROM {$prefix}products WHERE slug LIKE 'blox-order-%'");
    unlink($backup);
    exit;
}
if ($action !== 'seed' || is_file($backup)) throw new RuntimeException('Unexpected fixture state');

$state = ['settings' => []];
foreach ($settings as $key) {
    $state['settings'][$key] = db()->fetchOne("SELECT * FROM {$prefix}settings WHERE \"key\" = ?", [$key]) ?: null;
}
file_put_contents($backup, json_encode($state, JSON_THROW_ON_ERROR));

foreach (['zh-CN', 'en'] as $language) {
    $channel = db()->fetchOne("SELECT id FROM {$prefix}channels WHERE type = 'product' AND lang = ? AND status = 1 AND (id = ? OR translation_group_id = ?)",
        [$language, ORDER_CHANNEL, ORDER_CHANNEL]);
    if (!$channel) throw new RuntimeException('Missing product channel for ' . $language);
}

// 旧的自动展示配置：推荐优先、4 个（区块本身 sort=inherit / limit=0，沿用这里）
$blocks = json_decode((string) config('home_blocks_config', '[]'), true) ?: [];
$blocks = array_values(array_filter($blocks, static fn ($row): bool => is_array($row) && ($row['type'] ?? '') !== ORDER_BLOCK));
$blocks[] = ['type' => ORDER_BLOCK, 'enabled' => true, 'limit' => 4, 'per_row' => 4, 'sort' => 'recommend'];
settingModel()->saveBatch([
    'site_lang' => 'zh-CN', 'enabled_languages' => '["zh-CN","en"]', 'url_mode' => 'pretty', 'html_cache_enabled' => '0',
    'home_layout_active' => '0', 'home_blocks_config' => json_encode($blocks, JSON_THROW_ON_ERROR),
]);

$products = [];
$zhNames = ['Alpha' => '甲', 'Beta' => '乙', 'Draft' => '草稿', 'Deleted' => '已删'];
foreach (['zh-CN' => ['Alpha', 'Beta', 'Draft', 'Deleted'], 'en' => ['Alpha', 'Beta']] as $language => $names) {
    $base = db()->fetchOne("SELECT * FROM {$prefix}products WHERE lang = ? AND status = 1 AND deleted_at IS NULL ORDER BY id LIMIT 1", [$language]);
    if ($base === null) throw new RuntimeException('Missing product seed for ' . $language);
    unset($base['id']);
    foreach ($names as $name) {
        $suffix = $language === 'en' ? '-en' : '';
        $slug = 'blox-order-' . strtolower($name) . $suffix;
        $title = $language === 'en' ? 'Order ' . $name . ' EN' : '排序' . $zhNames[$name] . '产品';
        $row = array_replace($base, [
            'lang' => $language, 'title' => $title, 'slug' => $slug, 'model' => 'ORDER-' . strtoupper($name) . strtoupper($suffix),
            'status' => $name === 'Draft' ? 0 : 1, 'deleted_at' => $name === 'Deleted' ? time() : null,
            'is_recommend' => 0, 'is_top' => 0, 'sort_order' => 90000,
            'translation_group_id' => $language === 'en' ? (int) $products['zh-CN'][$name]['id'] : 0,
        ]);
        $id = (int) db()->insert('products', $row);
        $products[$language][$name] = ['id' => $id, 'title' => $title, 'slug' => $slug];
    }
}

// 已发布的旧首页：产品区块没有 product_selection；行动号召区块中文用共享覆盖标题、英文有自己的
$section = static fn (string $id, array $data): array => ['id' => 'home_s_' . $id, 'type' => 'section', 'settings' => ['padding' => 'none'],
    'columns' => [['id' => 'home_c_' . $id, 'span' => 12, 'elements' => [['id' => 'home_e_' . $id, 'type' => 'home-block', 'data' => $data]]]]];
$document = ['schema' => 1, 'sections' => [
    $section('products', ['block_type' => ORDER_BLOCK, 'enabled' => true, 'sort' => 'inherit', 'limit' => 0, 'per_row' => 0]),
    $section('cta', ['block_type' => 'cta', 'enabled' => true, 'override_title' => '中文行动标题 HPO',
        HomeBlockTextLocalization::KEY => ['en' => ['override_title' => 'English CTA HPO']]]),
]];
$json = json_encode($document, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
BloxFeaturePolicy::asTrustedWrite(static function () use ($json): void {
    HomeBloxDocument::saveDraft($json);
    HomeBloxDocument::publishDraft();
});
echo json_encode(['type' => ORDER_BLOCK, 'products' => $products,
    'cta' => ['zh-CN' => '中文行动标题 HPO', 'en' => 'English CTA HPO']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
