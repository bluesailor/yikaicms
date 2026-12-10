<?php
/**
 * 询盘来源与通知结果 e2e 夹具（inquiry-attribution.spec.js）。只在一次性的本地 SQLite 站点上运行。
 *
 *   setup <port>    通知邮件改走 127.0.0.1:<port> 的本地假 SMTP（用例里的 node 服务，不连外网）；密码是当场生成的
 *                   一次性值（不回显）；插入一条 2.4.0 之前格式的历史询盘、一封与询盘无关的失败邮件；
 *                   建两个受限账号（只有询盘权限 / 没有询盘权限），密码取环境变量 E2E_ACCOUNT_PASSWORD
 *   state <marker>  按姓名标记找询盘行（含 extra 解码）、挂着的日志行、相关产品行，以及无关邮件与历史询盘的现状
 *   restore         还原 setup 改过的设置与 SMTP 密码，删掉 setup 建的历史询盘、无关邮件与两个账号（同站可再次 setup）
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
define('ROOT_PATH', dirname(__DIR__, 2));
if (!str_starts_with(basename(ROOT_PATH), 'yikai-e2e-')
    || !is_file(ROOT_PATH . '/storage/.smoke-state-backup/manifest.json')) {
    throw new RuntimeException('Disposable site required');
}
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/models/autoload.php';
require_once ROOT_PATH . '/includes/MailDelivery.php';
if (DB_DRIVER !== 'sqlite' || parse_url(SITE_URL, PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Local SQLite required');
}

$action = $argv[1] ?? '';
$statePath = ROOT_PATH . '/storage/e2e-inquiry-attribution.json';
$p = DB_PREFIX;

if ($action === 'setup') {
    $port = (int) ($argv[2] ?? 0);
    if ($port < 1024 || $port > 65535 || is_file($statePath)) throw new RuntimeException('Invalid fixture state');
    $password = (string) getenv('E2E_ACCOUNT_PASSWORD');
    if (strlen($password) < 12) throw new RuntimeException('Account password required');
    $settings = [
        'html_cache_enabled' => '0', 'form_security_version' => '2', 'form_signature_max_age' => '7200',
        'mail_notify_form' => '1', 'mail_admin' => 'sales@example.invalid', 'mail_from' => 'site@example.invalid',
        'smtp_host' => '127.0.0.1', 'smtp_port' => (string) $port, 'smtp_secure' => 'none', 'smtp_user' => 'e2e-local-sink',
    ];
    $before = [];
    foreach ($settings as $key => $_) $before[$key] = (string) config($key, '');
    file_put_contents($statePath, json_encode(['settings' => $before, 'smtp_pass' => SecretStore::get('smtp_pass')], JSON_THROW_ON_ERROR));
    settingModel()->saveBatch($settings);
    SecretStore::put('smtp_pass', bin2hex(random_bytes(12)));
    MailDelivery::ensureTable();
    $now = time();

    // 2.4.0 之前的询盘：extra 里只有访客字段，没有页面语言与通知记录
    $product = (array) db()->fetchOne("SELECT id, title FROM {$p}products WHERE lang = 'ja' AND status = 1 ORDER BY id LIMIT 1");
    $historical = (int) db()->insert('forms', [
        'type' => 'product-inquiry', 'product_id' => (int) ($product['id'] ?? 0), 'product_title' => (string) ($product['title'] ?? ''),
        'source' => 'product', 'name' => 'E2E historical buyer', 'phone' => '+81 3 0000 0000', 'email' => 'old@example.invalid',
        'company' => '', 'content' => 'Inquiry from before 2.4.0', 'extra' => json_encode(['name' => 'E2E historical buyer', 'content' => 'Inquiry from before 2.4.0']),
        'ip' => '127.0.0.1', 'user_agent' => 'e2e', 'status' => 1, 'follow_admin' => 1, 'follow_note' => 'Old follow-up', 'created_at' => $now - 86400 * 30,
    ]);
    // 与询盘无关的失败邮件（如找回密码）：询盘重试不能带上它
    MailDelivery::record('someone@example.invalid', 'E2E unrelated mail', '<p>unrelated</p>', 'E2E unrelated failure');
    $unrelated = MailDelivery::lastRecordedId();

    $accounts = [];
    $roleIds = [];
    foreach (['sales' => ['form'], 'editor' => ['edit_article']] as $name => $permissions) {
        $role = (int) db()->insert('roles', ['name' => 'E2E inquiry ' . $name, 'permissions' => json_encode($permissions), 'status' => 1, 'created_at' => $now]);
        $username = 'e2e_inq_' . $name;
        db()->insert('users', ['username' => $username, 'password' => password_hash($password, PASSWORD_DEFAULT), 'role_id' => $role, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $accounts[$name] = $username;
        $roleIds[] = $role;
    }
    // 建了什么记下来，restore 删掉：同一个一次性站点上可以再次 setup（多个用例文件同站合跑）
    $saved = json_decode((string) file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR);
    file_put_contents($statePath, json_encode($saved + [
        'created' => ['forms' => [$historical], 'mail_log' => [$unrelated], 'roles' => $roleIds, 'users' => array_values($accounts)]], JSON_THROW_ON_ERROR));
    echo json_encode(['historical' => $historical, 'unrelated' => $unrelated, 'accounts' => $accounts], JSON_THROW_ON_ERROR);
    exit;
}

if ($action === 'state') {
    $marker = (string) ($argv[2] ?? '');
    if (!preg_match('/^E2E inquiry [0-9]+$/', $marker)) throw new RuntimeException('Invalid test marker');
    $rows = [];
    foreach (db()->fetchAll("SELECT * FROM {$p}forms WHERE name = ? ORDER BY id", [$marker]) as $row) {
        $extra = json_decode((string) $row['extra'], true);
        $logId = (int) ($extra['_yk_inquiry']['mail']['log_id'] ?? 0);
        $product = (array) db()->fetchOne("SELECT id, title, lang FROM {$p}products WHERE id = ?", [(int) $row['product_id']]);
        $log = $logId > 0 ? db()->fetchOne("SELECT id, to_email, subject, status, error, attempts FROM {$p}mail_log WHERE id = ?", [$logId]) : null;
        $rows[] = ['id' => (int) $row['id'], 'product_id' => (int) $row['product_id'], 'product_title' => (string) $row['product_title'],
            'status' => (int) $row['status'], 'follow_note' => (string) $row['follow_note'], 'extra' => $extra, 'product' => $product, 'log' => $log];
    }
    $setup = json_decode((string) @file_get_contents($statePath), true);
    echo json_encode([
        'rows' => $rows,
        'forms' => (int) db()->fetchColumn("SELECT COUNT(*) FROM {$p}forms"),
        'logs' => (int) db()->fetchColumn("SELECT COUNT(*) FROM {$p}mail_log"),
        'unrelated' => db()->fetchOne("SELECT status, attempts FROM {$p}mail_log WHERE subject = 'E2E unrelated mail'"),
        'historical' => db()->fetchOne("SELECT status, follow_note, extra FROM {$p}forms WHERE name = 'E2E historical buyer'"),
        'set_up' => is_array($setup),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'restore') {
    if (is_file($statePath)) {
        $state = json_decode((string) file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR);
        settingModel()->saveBatch($state['settings']);
        SecretStore::put('smtp_pass', (string) $state['smtp_pass']);
        $created = is_array($state['created'] ?? null) ? $state['created'] : [];
        foreach ((array) ($created['forms'] ?? []) as $id) db()->execute("DELETE FROM {$p}forms WHERE id = ?", [(int) $id]);
        foreach ((array) ($created['mail_log'] ?? []) as $id) db()->execute("DELETE FROM {$p}mail_log WHERE id = ?", [(int) $id]);
        foreach ((array) ($created['users'] ?? []) as $name) db()->execute("DELETE FROM {$p}users WHERE username = ?", [(string) $name]);
        foreach ((array) ($created['roles'] ?? []) as $id) db()->execute("DELETE FROM {$p}roles WHERE id = ?", [(int) $id]);
        unlink($statePath);
    }
    exit;
}
throw new RuntimeException('Unknown action');
