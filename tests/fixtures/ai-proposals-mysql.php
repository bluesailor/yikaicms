<?php
/**
 * AI proposals on strict MySQL: create, apply and undo through the real admin pages and the /mcp/ endpoint.
 *
 * Releases up to 2.4.1 stored the operation in varchar(10), so a product proposal (`product_update`) failed with
 * MySQL error 1406 under STRICT_TRANS_TABLES and no repository gate noticed. This fixture runs the same workflow as
 * the 2.4.2 package drill (sandbox check-ai-mcp.php) against a fresh install of the tree it lives in.
 *
 * Runs only on a disposable site (directory yikai-e2e-*) and a disposable MySQL server: database s103_aiprop_*,
 * 127.0.0.1, a test port, the data directory named in YK_AIPROP_MYSQL_DATADIR, and STRICT_TRANS_TABLES in both the
 * global and the session sql_mode. Called by tests/e2e/run-ai-proposals-mysql.js; each action prints one JSON line.
 *
 *   provision          empty database → install/sql/mysql.sql, a super admin (password from YK_AIPROP_ADMIN_PASSWORD,
 *                      never on the command line), English only, a list channel, an unpublished product and a builder page
 *   check <base url>   the HTTP workflow; exit 1 when any case fails
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
define('ROOT_PATH', dirname(__DIR__, 2));
if (!str_starts_with(basename(ROOT_PATH), 'yikai-e2e-')) throw new RuntimeException('Disposable site required');
define('IK_CLI', true);
require ROOT_PATH . '/config/config.php';
if (DB_DRIVER !== 'mysql' || !str_starts_with(DB_NAME, 's103_aiprop_') || DB_HOST !== '127.0.0.1' || (int) DB_PORT < 33080) {
    throw new RuntimeException('Disposable connection required');
}
require_once ROOT_PATH . '/config/database.php';
$expected = (string) getenv('YK_AIPROP_MYSQL_DATADIR');
$canonical = static fn (string $path): string => strtolower(rtrim(strtr($path, '\\', '/'), '/'));
if ($expected === '' || $canonical((string) db()->fetchColumn('SELECT @@datadir')) !== $canonical($expected)) throw new RuntimeException('Wrong MySQL datadir');
$modes = db()->fetchOne('SELECT @@GLOBAL.sql_mode AS global_mode, @@SESSION.sql_mode AS session_mode') ?? [];
foreach ($modes as $mode) {
    if (!in_array('STRICT_TRANS_TABLES', explode(',', (string) $mode), true)) throw new RuntimeException('Strict sql_mode required');
}

$p = DB_PREFIX;
$action = $argv[1] ?? '';
$out = static function (array $data, int $code = 0): never {
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit($code);
};
$columns = static fn (string $table): array => array_column(db()->fetchAll('SHOW COLUMNS FROM `' . DB_PREFIX . $table . '`'), 'Type', 'Field');
$only = static fn (string $table, array $row): array => array_intersect_key($row, $columns($table));
$errorLogs = static function (): array {
    $dir = ROOT_PATH . '/storage/logs';
    $logs = [];
    foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
        if (preg_match('/^error-\d{6}\.log$/', $name) === 1) $logs[$name] = (string) file_get_contents($dir . '/' . $name);
    }
    return $logs;
};

if ($action === 'provision') {
    if (db()->fetchAll('SHOW TABLES') !== []) throw new RuntimeException('An empty database is required');
    db()->getPdo()->exec((string) file_get_contents(ROOT_PATH . '/install/sql/mysql.sql'));
    $password = (string) getenv('YK_AIPROP_ADMIN_PASSWORD');
    if (strlen($password) < 12) throw new RuntimeException('Admin password required');
    $now = time();
    db()->execute("DELETE FROM {$p}users");
    db()->execute("INSERT INTO {$p}users (username, password, nickname, email, role_id, status, created_at, updated_at) VALUES ('admin', ?, 'Admin', 'admin@example.test', 1, 1, ?, ?)",
        [password_hash($password, PASSWORD_BCRYPT), $now, $now]);
    db()->execute("UPDATE {$p}settings SET value = 'en' WHERE `key` IN ('site_lang', 'admin_lang')");
    db()->execute("UPDATE {$p}settings SET value = ? WHERE `key` = 'enabled_languages'", [json_encode(['en'])]);

    $news = (int) db()->insert('channels', $only('channels', ['parent_id' => 0, 'lang' => 'en', 'name' => 'SYN-AI news', 'slug' => 'syn-ai-news',
        'type' => 'list', 'status' => 1, 'sort_order' => 90, 'created_at' => $now, 'updated_at' => $now]));
    $page = (int) db()->insert('channels', $only('channels', ['parent_id' => 0, 'lang' => 'en', 'name' => 'SYN-AI page', 'slug' => 'syn-ai-page',
        'type' => 'page', 'status' => 1, 'sort_order' => 91, 'created_at' => $now, 'updated_at' => $now]));
    $document = json_encode(['schema' => 1, 'settings' => [], 'sections' => [['id' => 'syn-section', 'settings' => [], 'columns' => [[
        'id' => 'syn-column', 'settings' => [], 'elements' => [
            ['id' => 'syn-heading', 'type' => 'heading', 'data' => ['text' => 'SYN-AI original heading', 'level' => 'h2']],
            ['id' => 'syn-image', 'type' => 'image', 'data' => ['src' => '/assets/icons/flags/gb.svg', 'alt' => 'SYN-AI original alt']],
        ]]]]]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    db()->insert('contents', $only('contents', ['channel_id' => $page, 'title' => 'SYN-AI page', 'lang' => 'en', 'status' => 1, 'content' => '',
        'content_type' => 'blocks', 'blocks_data' => $document, 'created_at' => $now, 'updated_at' => $now]));
    db()->insert('blox_page_drafts', $only('blox_page_drafts', ['page_id' => $page, 'draft_data' => $document, 'updated_at' => $now]));
    $product = (int) db()->insert('products', $only('products', ['lang' => 'en', 'category_id' => 0, 'title' => 'SYN-AI unpublished product',
        'slug' => 'syn-ai-product', 'summary' => 'SYN-AI original summary', 'content' => '<p>SYN-AI original content</p>', 'model' => 'SYN-AI-1',
        'status' => 0, 'created_at' => $now, 'updated_at' => $now, 'views' => 0]));
    file_put_contents(ROOT_PATH . '/storage/ai-proposals-seed.json', json_encode(['news' => $news, 'page' => $page, 'product' => $product], JSON_THROW_ON_ERROR));
    $out(['ok' => true, 'server' => db()->fetchColumn('SELECT VERSION()'), 'sql_mode' => $modes, 'seed' => ['news' => $news, 'page' => $page, 'product' => $product],
        'operation_columns' => ['ai_proposal_items' => $columns('ai_proposal_items')['operation'] ?? null, 'ai_change_log' => $columns('ai_change_log')['operation'] ?? null]]);
}

if ($action !== 'check') throw new RuntimeException('usage: provision | check <base url>');

require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/includes/ai-access/AiAccessTokenStore.php';
require_once ROOT_PATH . '/includes/ai-access/AiProductContentRules.php';
$base = rtrim((string) ($argv[2] ?? ''), '/');
if (preg_match('#^http://127\.0\.0\.1:\d+$#', $base) !== 1) throw new RuntimeException('A loopback base URL is required');
$seed = json_decode((string) file_get_contents(ROOT_PATH . '/storage/ai-proposals-seed.json'), true, 4, JSON_THROW_ON_ERROR);
$password = (string) getenv('YK_AIPROP_ADMIN_PASSWORD');
$logsBefore = $errorLogs();
$cases = [];
$case = static function (string $name, mixed $expected, mixed $observed) use (&$cases): void {
    $cases[] = ['case' => $name, 'ok' => $expected === $observed, 'expected' => $expected, 'observed' => $observed];
};
$jar = (string) tempnam(sys_get_temp_dir(), 'ykaip');
$http = static function (string $url, ?string $body, array $headers, bool $cookies) use ($jar): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => $headers]);
    if ($cookies) curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($body !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body]);
    $response = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, $response];
};
$admin = static fn (string $path, ?array $post = null, array $headers = []): array
    => $http($base . $path, $post === null ? null : http_build_query($post), $headers, true);
$csrfOf = static fn (string $html): string => preg_match('/name="_token" value="([^"]+)"|name="csrf-token" content="([^"]+)"/', $html, $m) === 1 ? ($m[1] !== '' ? $m[1] : $m[2]) : '';
$adminPost = static function (string $path, array $post) use ($admin, $csrfOf): array {
    [, $html] = $admin($path);
    $csrf = $csrfOf($html);
    [$code, $body] = $admin($path, $post + ['_token' => $csrf], ['X-Requested-With: XMLHttpRequest', 'X-CSRF-TOKEN: ' . $csrf]);
    $data = json_decode($body, true);
    return [$code, is_array($data) ? $data : ['raw' => substr($body, 0, 300)]];
};

// Admin: sign in, enable AI access, issue a token (the secret stays in this process).
[, $html] = $admin('/admin/login.php');
$admin('/admin/login.php', ['_token' => $csrfOf($html), 'username' => 'admin', 'password' => $password]);
[$code] = $admin('/admin/index.php');
$case('admin signs in', 200, $code);
[$code, $r] = $adminPost('/admin/ai_access.php', ['action' => 'enable']);
$case('admin enables AI access', [200, 0], [$code, $r['code'] ?? null]);
[$code, $r] = $adminPost('/admin/ai_access.php', ['action' => 'issue', 'name' => 'Strict MySQL smoke', 'days' => 1, 'scopes' => AiAccessTokenStore::ISSUABLE_SCOPES]);
$secret = (string) ($r['data']['secret'] ?? '');
$case('admin issues a token with every scope', [200, 0, true], [$code, $r['code'] ?? null, str_starts_with($secret, 'ykat_')]);
$tokenId = (int) db()->fetchColumn("SELECT MAX(id) FROM {$p}api_tokens");

// Client: MCP over HTTP.
$version = '2025-06-18';
$rpc = 0;
$mcp = static function (string $method, array $params = []) use ($http, $base, $version, &$rpc, &$secret): array {
    $headers = ['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Authorization: Bearer ' . $secret];
    if ($method !== 'initialize') $headers[] = 'MCP-Protocol-Version: ' . $version;
    [$code, $body] = $http($base . '/mcp/', json_encode(['jsonrpc' => '2.0', 'id' => ++$rpc, 'method' => $method, 'params' => (object) $params]), $headers, false);
    $data = json_decode($body, true);
    return [$code, is_array($data) ? $data : ['raw' => substr($body, 0, 300)]];
};
$tool = static function (string $name, array $args = []) use ($mcp): array {
    [$code, $data] = $mcp('tools/call', ['name' => $name, 'arguments' => (object) $args]);
    $result = $data['result'] ?? [];
    return [$code, (bool) ($result['isError'] ?? true), $result['structuredContent'] ?? ($data['error'] ?? $data)];
};
[$code, $data] = $mcp('initialize', ['protocolVersion' => $version, 'capabilities' => (object) [], 'clientInfo' => ['name' => 'strict-mysql-smoke', 'version' => '1']]);
$case('mcp initialize', [200, $version], [$code, $data['result']['protocolVersion'] ?? null]);
[$code, $error, $page] = $tool('page_read', ['id' => $seed['page'], 'lang' => 'en']);
$case('page_read returns a 64-hex base revision', [200, false, 1], [$code, $error, preg_match('/^[0-9a-f]{64}$/', (string) ($page['page']['base_revision'] ?? ''))]);
[$code, $error, $product] = $tool('product_read', ['id' => $seed['product']]);
$case('product_read returns a 64-hex base revision', [200, false, 1], [$code, $error, preg_match('/^[0-9a-f]{64}$/', (string) ($product['base_revision'] ?? ''))]);
$seoBefore = (string) (AiProductContentRules::metas(db(), (int) $seed['product'])['seo_title'] ?? '');

// Create: one proposal of each kind, plus an idempotent retry.
$tag = bin2hex(random_bytes(4));
$articleArgs = ['idempotency_key' => "smoke-article-{$tag}", 'items' => [['op' => 'create', 'lang' => 'en', 'channel_id' => $seed['news'],
    'title' => "SYN-AI article {$tag}", 'summary' => 'Proposed over MCP.', 'content' => '<p>Proposed body</p>']]];
$proposals = [];
[$code, $error, $proposals['article']] = $tool('article_draft_propose', $articleArgs);
$case('create: article proposal accepted', [200, false], [$code, $error]);
[, , $again] = $tool('article_draft_propose', $articleArgs);
$case('create: the same key returns the same article proposal', $proposals['article']['proposal_id'] ?? null, $again['proposal_id'] ?? 'x');
[$code, $error, $proposals['page']] = $tool('page_content_propose', ['idempotency_key' => "smoke-page-{$tag}", 'page_id' => $seed['page'], 'lang' => 'en',
    'base_revision' => (string) ($page['page']['base_revision'] ?? ''), 'changes' => [['element_id' => 'syn-heading', 'field' => 'text', 'value' => "SYN-AI heading {$tag}"]]]);
$case('create: page proposal accepted', [200, false], [$code, $error]);
[$code, $error, $proposals['product']] = $tool('product_content_propose', ['idempotency_key' => "smoke-product-{$tag}", 'items' => [['id' => $seed['product'], 'lang' => 'en',
    'base_revision' => (string) ($product['base_revision'] ?? ''), 'summary' => "SYN-AI summary {$tag}", 'seo_title' => "SYN-AI SEO {$tag}"]]]);
$case('create: product proposal accepted', [200, false], [$code, $error]);
$productCreateError = $error ? $proposals['product'] : null;
$items = [];
foreach ($proposals as $kind => $proposal) {
    [, , $status] = $tool('proposal_status', ['proposal_id' => (string) ($proposal['proposal_id'] ?? '')]);
    $items[$kind] = array_column($status['items'] ?? [], 'item_id');
    $case("create: {$kind} proposal is pending", ['pending'], array_values(array_unique(array_column($status['items'] ?? [], 'status'))));
}
$operation = static fn (string $itemId): ?string => ($value = db()->fetchColumn("SELECT operation FROM {$p}ai_proposal_items WHERE public_id = ?", [$itemId])) === false ? null : (string) $value;
$case('create: stored operations are create, page_edit and product_update',
    ['create', 'page_edit', 'product_update'], [$operation($items['article'][0] ?? ''), $operation($items['page'][0] ?? ''), $operation($items['product'][0] ?? '')]);

// Apply: the admin applies all three.
[$code, $r] = $adminPost('/admin/ai_proposals.php', ['action' => 'apply', 'item_ids' => array_merge(...array_values($items))]);
$case('apply: the admin applies all three', [200, 0], [$code, $r['code'] ?? null]);
$logs = [];
foreach ($items as $kind => $ids) {
    $row = db()->fetchOne("SELECT status, change_log_id FROM {$p}ai_proposal_items WHERE public_id = ?", [$ids[0] ?? '']) ?? [];
    $logs[$kind] = (int) ($row['change_log_id'] ?? 0);
    $case("apply: {$kind} item applied with a change log", ['applied', true], [$row['status'] ?? null, $logs[$kind] > 0]);
}
$logOperation = static fn (int $id): ?string => ($value = db()->fetchColumn("SELECT operation FROM {$p}ai_change_log WHERE id = ?", [$id])) === false ? null : (string) $value;
$case('apply: change log operations are create, page_edit and product_update',
    ['create', 'page_edit', 'product_update'], [$logOperation($logs['article']), $logOperation($logs['page']), $logOperation($logs['product'])]);
// Strict-mode probe on rows that exist on every version: can the operation column hold `product_update`? Rolled back.
$strictProbe = static function (string $table, string $where, array $params) use ($p): string {
    $pdo = db()->getPdo();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE {$p}{$table} SET operation = 'product_update' WHERE {$where}")->execute($params);
        return 'accepted';
    } catch (PDOException $error) {
        return trim(($error->errorInfo[1] ?? '') . ' ' . ($error->errorInfo[2] ?? $error->getMessage()));
    } finally {
        $pdo->rollBack();
    }
};
$probes = ['ai_proposal_items' => $strictProbe('ai_proposal_items', 'public_id = ?', [$items['article'][0] ?? '']),
    'ai_change_log' => $strictProbe('ai_change_log', 'id = ?', [$logs['article']])];
$case('strict MySQL: both operation columns accept product_update (rolled back)', ['ai_proposal_items' => 'accepted', 'ai_change_log' => 'accepted'], $probes);
$articleId = (int) db()->fetchColumn("SELECT target_id FROM {$p}ai_change_log WHERE id = ?", [$logs['article']]);
$article = db()->fetchOne("SELECT title, status, deleted_at FROM {$p}contents WHERE id = ?", [$articleId]) ?? [];
$case('apply: the article is an unpublished draft', ["SYN-AI article {$tag}", 0, null], [$article['title'] ?? null, (int) ($article['status'] ?? -1), array_key_exists('deleted_at', $article) ? $article['deleted_at'] : 'missing']);
$pageDraft = static fn (): string => (string) db()->fetchColumn("SELECT draft_data FROM {$p}blox_page_drafts WHERE page_id = ?", [$seed['page']]);
$case('apply: the page draft has the new heading', true, str_contains($pageDraft(), "SYN-AI heading {$tag}"));
$summary = static fn (): string => (string) db()->fetchColumn("SELECT summary FROM {$p}products WHERE id = ?", [$seed['product']]);
$seoTitle = static fn (): string => (string) (AiProductContentRules::metas(db(), (int) $seed['product'])['seo_title'] ?? '');
$case('apply: the product has the new summary and SEO title', ["SYN-AI summary {$tag}", "SYN-AI SEO {$tag}"], [$summary(), $seoTitle()]);

// Undo: the admin undoes each change.
foreach (['product', 'page', 'article'] as $kind) {
    [$code, $r] = $adminPost('/admin/ai_proposals.php', ['action' => 'undo', 'log_id' => $logs[$kind]]);
    $case("undo: the admin undoes the {$kind} change", [200, 0], [$code, $r['code'] ?? null]);
}
$case('undo: product summary and SEO title restored', ['SYN-AI original summary', $seoBefore], [$summary(), $seoTitle()]);
$case('undo: page draft heading restored', [false, true], [str_contains($pageDraft(), "SYN-AI heading {$tag}"), str_contains($pageDraft(), 'SYN-AI original heading')]);
$case('undo: created article moved to the recycle bin', true, db()->fetchColumn("SELECT deleted_at FROM {$p}contents WHERE id = ?", [$articleId]) !== null);
foreach ($items as $kind => $ids) {
    [, , $status] = $tool('proposal_status', ['proposal_id' => (string) ($proposals[$kind]['proposal_id'] ?? '')]);
    $case("undo: {$kind} proposal is reverted", ['reverted'], array_values(array_unique(array_column($status['items'] ?? [], 'status'))));
}
$case('undo: change logs marked undone, operations kept', [[1, 'create'], [1, 'page_edit'], [1, 'product_update']], array_map(
    static fn (int $id): array => [(int) db()->fetchColumn("SELECT undone FROM {$p}ai_change_log WHERE id = ?", [$id]), $logOperation($id)],
    [$logs['article'], $logs['page'], $logs['product']]));

[$code, $r] = $adminPost('/admin/ai_access.php', ['action' => 'revoke', 'id' => $tokenId]);
$case('admin revokes the token', [200, 0], [$code, $r['code'] ?? null]);
$secret = '';
@unlink($jar);

// Any new CMS error log entry fails the run; database errors are reported separately.
$added = '';
foreach ($errorLogs() as $name => $content) $added .= substr($content, strlen($logsBefore[$name] ?? ''));
preg_match_all('/^.*(?:SQLSTATE|\b1406\b|Data too long).*$/m', $added, $databaseErrors);
$case('no new CMS error log entries', '', trim($added));
$failed = count(array_filter($cases, static fn (array $c): bool => !$c['ok']));
$out(['failed' => $failed, 'passed' => count($cases) - $failed, 'product_create_error' => $productCreateError, 'strict_probe' => $probes, 'database_errors' => array_values(array_unique(array_map(
    static fn (string $line): string => substr(trim($line), 0, 400), $databaseErrors[0]))), 'cases' => $cases], $failed === 0 ? 0 : 1);
