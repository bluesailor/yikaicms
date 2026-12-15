<?php
/**
 * 新建单页首次发布前不对外（2.4.0）的浏览器回归夹具：只在 run-local 建的一次性 SQLite 站点上运行。
 *
 *   prepare      关闭整页缓存（访客看到的一定是当次渲染），记下原值
 *   info <id>    单页的状态、类型、是否在等首次发布、已发布正文、公开网址与名称（JSON）
 *   list-channel 一个已启用的文章列表栏目（JSON）
 *   restore      还原 prepare 改过的设置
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
require ROOT_PATH . '/includes/PagePublication.php';
if (DB_DRIVER !== 'sqlite' || parse_url(SITE_URL, PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Local SQLite only');
}
$backup = ROOT_PATH . '/storage/page-first-publication-backup.json';
$action = $argv[1] ?? '';
if ($action === 'prepare') {
    if (is_file($backup)) throw new RuntimeException('Unrestored fixture state');
    $rows = db()->fetchAll('SELECT * FROM ' . DB_PREFIX . 'settings WHERE `key` = ?', ['html_cache_enabled']);
    file_put_contents($backup, json_encode($rows, JSON_THROW_ON_ERROR));
    settingModel()->saveBatch(['html_cache_enabled' => '0']);
    exit;
}
if ($action === 'restore') {
    if (!is_file($backup)) exit;
    $rows = json_decode((string) file_get_contents($backup), true, 512, JSON_THROW_ON_ERROR);
    db()->delete('settings', '`key` = ?', ['html_cache_enabled']);
    foreach ($rows as $row) db()->insert('settings', $row);
    unlink($backup);
    exit;
}
if ($action === 'info') {
    $id = (int) ($argv[2] ?? 0);
    // 类型转换的用例里这一行可能暂时不是单页：按编号读，类型一并给出
    $row = channelModel()->find($id);
    if (!$row) throw new RuntimeException('Page not found');
    $published = db()->fetchColumn('SELECT content FROM ' . DB_PREFIX . 'contents WHERE channel_id = ? ORDER BY id DESC LIMIT 1', [$id]);
    echo json_encode([
        'id' => $id,
        'name' => (string) $row['name'],
        'type' => (string) $row['type'],
        'status' => (int) $row['status'],
        'is_nav' => (int) $row['is_nav'],
        'is_home' => (int) $row['is_home'],
        'awaiting' => PagePublication::awaitingFirstPublication($id),
        // 构建器发布写进 contents 的正文：用来独立确认「内容写入成功」，与可见性分开判断
        'published' => is_string($published) ? $published : '',
        'url' => channelUrl($row),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}
if ($action === 'list-channel') {
    // 一个已启用的非单页栏目（文章列表），给「非单页栏目的启停不受影响」用
    $row = db()->fetchOne('SELECT id, status, type FROM ' . DB_PREFIX . "channels WHERE type = 'list' AND status = 1 ORDER BY id LIMIT 1");
    if (!$row) throw new RuntimeException('No list channel');
    echo json_encode(['id' => (int) $row['id'], 'status' => (int) $row['status'], 'type' => (string) $row['type'],
        'awaiting' => PagePublication::awaitingFirstPublication((int) $row['id'])], JSON_THROW_ON_ERROR);
    exit;
}
throw new RuntimeException('Unknown fixture action');
