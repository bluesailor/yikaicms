<?php
/**
 * 标题画布内联编辑夹具：一个 Blox 页面放多行标题、带空行的标题、带链接的多行标题、单行标题，
 * 以及先在侧栏改字、紧接着在画布内联输入用的 hil-panel，
 * 绑定站点名称的 hil-bound（画布上不能内联改字）与只绑定链接的 hil-urlbound（仍可内联改字）。
 * seed → {page}；draft <元素 ID> → 草稿里该元素的 data；restore 删除夹具页面。
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('ROOT_PATH', dirname(__DIR__, 2));
if (!str_starts_with(basename(ROOT_PATH), 'yikai-e2e-')) {
    throw new RuntimeException('Disposable smoke site required');
}
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/models/autoload.php';
require ROOT_PATH . '/includes/hooks.php';
require ROOT_PATH . '/includes/HtmlCache.php';
require ROOT_PATH . '/includes/builder/bootstrap.php';
if (DB_DRIVER !== 'sqlite' || parse_url(SITE_URL, PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Local SQLite required');
}

$path = ROOT_PATH . '/storage/heading-inline-fixture.json';
$action = (string) ($argv[1] ?? '');
$state = is_file($path) ? json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR) : null;

if ($action === 'restore') {
    if (is_array($state)) {
        db()->delete('contents', 'channel_id = ?', [(int) $state['page']]);
        db()->delete('blox_page_drafts', 'page_id = ?', [(int) $state['page']]);
        if (db()->tableExists('content_revisions')) {
            db()->delete('content_revisions', 'target_type = ? AND target_id = ?', ['page', (int) $state['page']]);
        }
        db()->delete('channels', 'id = ?', [(int) $state['page']]);
        unlink($path);
    }
    cacheClear();
    HtmlCache::invalidate();
    echo "restored\n";
    exit;
}
if ($action === 'draft') {
    $draft = db()->fetchColumn('SELECT draft_data FROM ' . DB_PREFIX . 'blox_page_drafts WHERE page_id = ?', [(int) ($state['page'] ?? 0)]);
    $found = null;
    $walk = static function (mixed $tree) use (&$walk, &$found, $argv): void {
        if (!is_array($tree) || $found !== null) return;
        if (($tree['id'] ?? null) === ($argv[2] ?? '') && is_array($tree['data'] ?? null)) {
            $found = $tree['data'];
            return;
        }
        foreach ($tree as $value) $walk($value);
    };
    $walk(json_decode((string) $draft, true));
    echo json_encode($found, JSON_UNESCAPED_UNICODE) . "\n";
    exit;
}
if ($action !== 'seed' || $state !== null) {
    throw new RuntimeException('usage: seed | draft <element id> | restore (restore the previous fixture first)');
}

$now = time();
$page = (int) channelModel()->create([
    'name' => 'Heading inline fixture', 'slug' => 'heading-inline-fixture', 'type' => 'page', 'lang' => 'zh-CN',
    'status' => 1, 'parent_id' => 0, 'content' => '', 'created_at' => $now, 'updated_at' => $now,
]);
file_put_contents($path, json_encode(['page' => $page], JSON_THROW_ON_ERROR));
$heading = static fn (string $id, array $data): array => ['id' => $id, 'type' => 'heading', 'data' => $data + ['level' => 'h2']];
$json = json_encode([
    'schema' => 1,
    'sections' => [[
        'settings' => ['padding' => 'md'],
        'columns' => [['elements' => [
            $heading('hil-multi', ['text' => "First line\nSecond line"]),
            $heading('hil-blank', ['text' => "Top line\n\nBottom line", 'level' => 'h3']),
            $heading('hil-link', ['text' => "Linked first\nLinked second", 'url' => '/contact.html']),
            $heading('hil-single', ['text' => 'Single   spaced heading']),
            $heading('hil-panel', ['text' => 'Panel heading']),
            $heading('hil-bound', ['text' => 'Static under binding', 'site_field' => 'site_name', 'site_fallback' => 'Bound fallback']),
            $heading('hil-urlbound', ['text' => 'Link bound heading', 'site_url_field' => 'site_url']),
        ]]],
    ]],
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
BloxFeaturePolicy::asTrustedWrite(static function () use ($page, $json): void {
    PageBloxDocument::saveAndPublish($page, $json);
});
cacheClear();
HtmlCache::invalidate();
echo json_encode(['page' => $page, 'siteName' => DynamicSiteData::value('site_name', 'text', 'Bound fallback')], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
