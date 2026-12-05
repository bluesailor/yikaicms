<?php
/**
 * 2.4.0 询盘来源与通知结果在 MySQL 上（run-product-mysql.js 第 12 步，只在一次性 MySQL 实例与一次性站点里跑）。
 * 邮件只发到本地假 SMTP（tests/fixtures/fake-smtp-sink.js，127.0.0.1，不转发）。
 *
 * I1 日文页面签名提交的询盘：按 form_submit.php 的同一条路径（产品签名 → FormSubmissionLifecycle 入库 → 通知）保存，
 *    假 SMTP 拒收 → 这条询盘挂上 failed 的日志行；改成接收后重发 → 同一询盘、同一日志行变 sent，询盘与日志都不新增。
 * I2 并发：三个手动重发进程 + 两个定时任务进程同时抢同一封失败通知，只发出一封，attempts 只加一次。
 *    I2b 只有手动重发互抢（四个进程，退避窗口内定时任务不参与）：同样只发一封。
 * I3 认领后进程退出留下的 sending 行：手动重发不碰；过了退避窗口由定时任务接着发，也只发一次。
 * I4 历史询盘（2.4.0 之前的 extra、extra 为 NULL、extra 为空串）照常可读，显示未知；别的询盘与无关邮件不受影响。
 *
 *   php inquiry-attribution-mysql.php run              主流程，输出 JSON（与其他 MySQL 步骤同格式）
 *   php inquiry-attribution-mysql.php retry <job.json> 并发进程：等到约定时刻同时开抢
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
define('ROOT_PATH', dirname(__DIR__, 2));
if (!str_starts_with(basename(ROOT_PATH), 'yikai-e2e-')) throw new RuntimeException('Disposable site required');
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/models/autoload.php';
require_once ROOT_PATH . '/includes/hooks.php';
require_once ROOT_PATH . '/includes/FormSubmissionToken.php';
require_once ROOT_PATH . '/includes/FormSubmissionLifecycle.php';
require_once ROOT_PATH . '/includes/InquiryAttribution.php';
require_once ROOT_PATH . '/includes/MailDelivery.php';
require_once ROOT_PATH . '/includes/mail_notify.php';
require_once ROOT_PATH . '/admin/includes/form_fields.php';
if (DB_DRIVER !== 'mysql' || !str_starts_with(DB_NAME, 's103_product_') || DB_HOST !== '127.0.0.1' || (int) DB_PORT < 33080) {
    throw new RuntimeException('Disposable connection required');
}
$expected = (string) getenv('YK_PRODUCT_MYSQL_DATADIR');
$actual = (string) db()->fetchColumn('SELECT @@datadir');
$canonical = static fn(string $path): string => strtolower(str_replace('\\', '/', rtrim($path, '/\\')));
if ($expected === '' || $canonical($actual) !== $canonical($expected)) throw new RuntimeException('Wrong MySQL datadir');
db()->execute('SET SESSION innodb_lock_wait_timeout = 12');

$action = $argv[1] ?? '';
$p = DB_PREFIX;

if ($action === 'retry') {
    $job = json_decode((string) file_get_contents((string) ($argv[2] ?? '')), true, 512, JSON_THROW_ON_ERROR);
    $connection = (int) db()->fetchColumn('SELECT CONNECTION_ID()');
    file_put_contents($job['ready'], (string) $connection);
    $late = microtime(true) > (float) $job['start_at'];
    while (microtime(true) < (float) $job['start_at']) usleep(500);
    $started = microtime(true);
    $result = $job['mode'] === 'manual'
        ? InquiryAttribution::retry((int) $job['form_id'])
        : MailDelivery::retryFailed(5);
    echo json_encode(['mode' => $job['mode'], 'connection' => $connection, 'late' => $late, 'started' => $started,
        'finished' => microtime(true), 'result' => $result], JSON_THROW_ON_ERROR);
    exit(0);
}
if ($action !== 'run') throw new RuntimeException('Unknown action');

$checks = [];
$check = static function (bool $ok, string $label) use (&$checks): void { $checks[] = ['ok' => $ok, 'label' => $label]; };
$output = [];
$tag = bin2hex(random_bytes(3));
$now = time();

// ── 本地假 SMTP ──
$sinkDir = ROOT_PATH . '/storage/inquiry-mysql-sink-' . $tag;
mkdir($sinkDir, 0700, true);
file_put_contents($sinkDir . '/mode', 'reject');
file_put_contents($sinkDir . '/delay', '700');
$sink = proc_open([getenv('NODE_BINARY') ?: 'node', ROOT_PATH . '/tests/fixtures/fake-smtp-sink.js', $sinkDir],
    [0 => ['pipe', 'r'], 1 => ['file', $sinkDir . '/stdout.log', 'w'], 2 => ['file', $sinkDir . '/stderr.log', 'w']], $sinkPipes, ROOT_PATH);
if (!is_resource($sink)) throw new RuntimeException('Fake SMTP did not start');
$deadline = microtime(true) + 15;
while (!is_file($sinkDir . '/port') && microtime(true) < $deadline) usleep(50000);
$sinkPort = (int) @file_get_contents($sinkDir . '/port');
if ($sinkPort < 1024) throw new RuntimeException('Fake SMTP port missing');
$events = static function () use ($sinkDir): array {
    $lines = is_file($sinkDir . '/events.jsonl') ? file($sinkDir . '/events.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    return array_map(static fn(string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines ?: []);
};
$messages = static fn(): array => array_values(array_filter($events(), static fn(array $e): bool => $e['event'] === 'message'));

try {
    settingModel()->saveBatch([
        'mail_notify_form' => '1', 'mail_admin' => 'sales@example.invalid', 'mail_from' => 'site@example.invalid',
        'smtp_host' => '127.0.0.1', 'smtp_port' => (string) $sinkPort, 'smtp_secure' => 'none', 'smtp_user' => 'mysql-local-sink',
    ]);
    SecretStore::put('smtp_pass', bin2hex(random_bytes(12)));
    $secret = (string) (defined('ENCRYPT_KEY') ? ENCRYPT_KEY : '');
    $check($secret !== '', 'site has a signing secret');

    // 日文产品（与中文原文同组）
    $zhId = (int) productModel()->create(['title' => 'MySQL 询盘产品 ' . $tag, 'slug' => 'inq-zh-' . $tag, 'content' => '<p>zh</p>', 'lang' => 'zh-CN',
        'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
    db()->execute("UPDATE {$p}products SET translation_group_id = id WHERE id = ?", [$zhId]);
    $jaTitle = 'MySQL 問い合わせ製品 ' . $tag;
    $jaId = (int) productModel()->create(['title' => $jaTitle, 'slug' => 'inq-ja-' . $tag, 'content' => '<p>ja</p>', 'lang' => 'ja',
        'translation_group_id' => $zhId, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
    $jaProduct = productModel()->find($jaId);

    // ── I4 准备：历史询盘与无关邮件，记下原样 ──
    $historical = [];
    foreach (['legacy-json' => json_encode(['name' => 'Old buyer', 'content' => 'Before 2.4.0', 'budget' => '5000']), 'null' => null, 'empty' => ''] as $kind => $extra) {
        $historical[$kind] = (int) db()->insert('forms', ['type' => 'product-inquiry', 'product_id' => $jaId, 'product_title' => $jaTitle, 'source' => 'product',
            'name' => 'Historical ' . $kind, 'phone' => '', 'email' => 'old@example.invalid', 'company' => '', 'content' => 'Before 2.4.0', 'extra' => $extra,
            'ip' => '127.0.0.1', 'user_agent' => 'mysql', 'status' => 1, 'follow_admin' => 1, 'follow_note' => 'Old note ' . $kind, 'created_at' => $now - 86400 * 40]);
    }
    $rowsOf = static fn(array $ids): array => db()->fetchAll("SELECT * FROM {$p}forms WHERE id IN (" . implode(',', array_map('intval', $ids)) . ') ORDER BY id');
    $historicalBefore = $rowsOf(array_values($historical));
    MailDelivery::record('someone@example.invalid', 'Unrelated failure ' . $tag, '<p>unrelated</p>', 'unrelated failure');
    $unrelatedLog = MailDelivery::lastRecordedId();
    $unrelatedBefore = db()->fetchOne("SELECT * FROM {$p}mail_log WHERE id = ?", [$unrelatedLog]);

    // ── I1 提交：与 form_submit.php 同一条路径 ──
    $signature = InquiryAttribution::sign($jaId, 'ja', $secret);
    $language = InquiryAttribution::resolveLanguage($jaId, $signature, 'ja', $secret, $jaProduct);
    $check($language === ['lang' => 'ja', 'lang_source' => 'page'], 'Japanese page signature resolves to ja / page');
    $check(InquiryAttribution::resolveLanguage($jaId, $signature, 'en', $secret, $jaProduct) === null, 'tampered page language is rejected');
    $check(InquiryAttribution::resolveLanguage($zhId, $signature, 'ja', $secret, productModel()->find($zhId)) === null, 'signature for another product is rejected');
    $legacy = InquiryAttribution::resolveLanguage($jaId, FormSubmissionToken::contextSign('product-inquiry', $jaId, $secret), '', $secret, $jaProduct);
    $check($legacy === ['lang' => 'ja', 'lang_source' => 'product'], 'cached-page legacy signature falls back to the product language');

    $marker = 'MySQL buyer ' . $tag;
    $formData = ['name' => $marker, 'email' => 'buyer@example.invalid', 'content' => 'Please quote 200 pcs', InquiryAttribution::KEY => $language];
    $data = ['type' => 'product-inquiry', 'product_id' => $jaId, 'product_title' => $jaTitle, 'source' => 'product', 'name' => $marker, 'phone' => '',
        'email' => 'buyer@example.invalid', 'company' => 'ACME', 'content' => 'Please quote 200 pcs',
        'extra' => json_encode($formData, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'ip' => '127.0.0.1', 'user_agent' => 'mysql', 'status' => 0, 'created_at' => $now];
    $formsBefore = (int) db()->fetchColumn("SELECT COUNT(*) FROM {$p}forms");
    $formId = (int) formModel()->create($data);
    $notifyErrors = [];
    FormSubmissionLifecycle::afterCommit($formId, $data, static function (): void {}, static function (array $saved) use ($formId): void {
        InquiryAttribution::linkNotification($formId, notifyNewInquiry($saved));
    }, static function (string $message) use (&$notifyErrors): bool { $notifyErrors[] = $message; return true; });
    $check($notifyErrors === [], 'notification ran without errors' . ($notifyErrors === [] ? '' : ': ' . implode('; ', $notifyErrors)));
    $row = db()->fetchOne("SELECT * FROM {$p}forms WHERE id = ?", [$formId]);
    $logId = InquiryAttribution::logId($row);
    $log = db()->fetchOne("SELECT * FROM {$p}mail_log WHERE id = ?", [$logId]);
    $described = InquiryAttribution::describe($row, true);
    $check($logId > 0 && $log !== null, 'the inquiry is linked to its notification log row');
    $check(($log['status'] ?? '') === 'failed' && (int) ($log['attempts'] ?? 0) === 1 && str_contains((string) ($log['error'] ?? ''), '535'), 'rejected first send is logged as failed with the SMTP error');
    $check($described['lang'] === 'ja' && $described['lang_source'] === 'page' && $described['notify']['state'] === 'failed' && $described['notify']['can_retry'] === true,
        'inquiry reads ja / page / failed / can retry');
    $check(InquiryAttribution::describe($row, false)['notify']['error'] === '', 'SMTP error is hidden from viewers without mail-log access');
    $check(count($events()) === 1 && $events()[0]['event'] === 'rejected' && $messages() === [], 'fake SMTP saw one rejected attempt and no message');
    $output['submit'] = ['form_id' => $formId, 'log_id' => $logId, 'extra' => json_decode((string) $row['extra'], true)];

    // 跟进信息先写上，后面要原样保留
    db()->update('forms', ['status' => 1, 'follow_admin' => 1, 'follow_note' => 'Called back ' . $tag], 'id = ?', [$formId]);

    // ── I2 并发重发：接收模式，三个手动重发 + 两个定时任务同时开抢 ──
    file_put_contents($sinkDir . '/mode', 'accept');
    db()->update('mail_log', ['updated_at' => $now - 3600], 'id = ?', [$logId]);   // 让定时任务也有资格（过了退避窗口）
    $logsBefore = (int) db()->fetchColumn("SELECT COUNT(*) FROM {$p}mail_log");
    $race = static function (array $modes, int $formId) use ($sinkDir): array {
        $startAt = microtime(true) + 4.0;
        $processes = [];
        foreach ($modes as $index => $mode) {
            $job = ['mode' => $mode, 'form_id' => $formId, 'start_at' => $startAt, 'ready' => $sinkDir . "/ready-$index"];
            $jobPath = $sinkDir . "/job-$index.json";
            file_put_contents($jobPath, json_encode($job, JSON_THROW_ON_ERROR));
            $proc = proc_open([PHP_BINARY, __FILE__, 'retry', $jobPath], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOT_PATH);
            if (!is_resource($proc)) throw new RuntimeException('Worker did not start');
            fclose($pipes[0]);
            $processes[] = [$proc, $pipes];
        }
        $results = [];
        foreach ($processes as [$proc, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            if ($code !== 0) throw new RuntimeException('Worker failed: ' . substr($err . $out, -1500));
            $results[] = json_decode((string) $out, true, 512, JSON_THROW_ON_ERROR);
        }
        return $results;
    };
    $results = $race(['manual', 'manual', 'manual', 'cron', 'cron'], $formId);
    $output['race'] = $results;
    $check(array_filter(array_column($results, 'late')) === [], 'all five workers were connected before the common start time');
    $check(count(array_unique(array_column($results, 'connection'))) === 5, 'five separate MySQL connections');
    $starts = array_column($results, 'started');
    $check(max($starts) - min($starts) < 0.25, 'workers started within 250 ms of each other');
    $manualWins = array_values(array_filter($results, static fn(array $r): bool => $r['mode'] === 'manual' && $r['result'] !== null));
    $cronWins = array_sum(array_map(static fn(array $r): int => $r['mode'] === 'cron' ? (int) $r['result']['retried'] : 0, $results));
    $check(count($manualWins) + $cronWins === 1, 'exactly one worker claimed the failed notification (manual ' . count($manualWins) . ', cron ' . $cronWins . ')');
    $sent = $messages();
    $check(count($sent) === 1, 'fake SMTP received exactly one message (got ' . count($sent) . ')');
    $check(($sent[0]['rcpt'] ?? '') === 'sales@example.invalid' && str_contains((string) ($sent[0]['subject'] ?? ''), $jaTitle), 'the message went to the notification address and names the Japanese product');
    $log = db()->fetchOne("SELECT * FROM {$p}mail_log WHERE id = ?", [$logId]);
    $check($log['status'] === 'sent' && (int) $log['attempts'] === 2 && $log['error'] === '', 'same log row is now sent after exactly one more attempt');
    $check((int) db()->fetchColumn("SELECT COUNT(*) FROM {$p}mail_log") === $logsBefore, 'no new mail_log rows');
    $check((int) db()->fetchColumn("SELECT COUNT(*) FROM {$p}forms") === $formsBefore + 1 + 0, 'still exactly one new inquiry');
    $row = db()->fetchOne("SELECT * FROM {$p}forms WHERE id = ?", [$formId]);
    $described = InquiryAttribution::describe($row, true);
    $check($described['notify']['state'] === 'sent' && $described['notify']['attempts'] === 2 && $described['notify']['can_retry'] === false && InquiryAttribution::logId($row) === $logId,
        'the existing inquiry now reads sent, attempts 2, same log id');
    $check((int) $row['product_id'] === $jaId && $row['product_title'] === $jaTitle && (int) $row['status'] === 1 && $row['follow_note'] === 'Called back ' . $tag
        && json_decode((string) $row['extra'], true)['content'] === 'Please quote 200 pcs', 'product, follow-up and visitor fields preserved');
    $check(InquiryAttribution::retry($formId) === null, 'a second manual retry finds nothing to resend');

    // ── I2b 只有手动重发互抢（两位管理员同时点、同一人连点）：第二条询盘先被拒收，再由四个手动进程同时重发 ──
    file_put_contents($sinkDir . '/mode', 'reject');
    $second = $data;
    $second['name'] = $marker . ' second';
    $secondId = (int) formModel()->create($second);
    FormSubmissionLifecycle::afterCommit($secondId, $second, static function (): void {}, static function (array $saved) use ($secondId): void {
        InquiryAttribution::linkNotification($secondId, notifyNewInquiry($saved));
    });
    $secondLog = InquiryAttribution::logId(db()->fetchOne("SELECT * FROM {$p}forms WHERE id = ?", [$secondId]));
    $check($secondLog > 0 && $secondLog !== $logId && db()->fetchColumn("SELECT status FROM {$p}mail_log WHERE id = ?", [$secondLog]) === 'failed',
        'second inquiry has its own failed notification row');
    file_put_contents($sinkDir . '/mode', 'accept');
    $sentBefore = count($messages());
    $results = $race(['manual', 'manual', 'manual', 'manual'], $secondId);   // 刚失败、在退避窗口内：定时任务不会碰，只有手动重发在抢
    $output['manual_race'] = $results;
    $starts = array_column($results, 'started');
    $check(array_filter(array_column($results, 'late')) === [] && max($starts) - min($starts) < 0.25, 'four manual workers started together');
    $wins = array_values(array_filter($results, static fn(array $r): bool => $r['result'] !== null));
    $check(count($wins) === 1 && $wins[0]['result']['result'] === true && $wins[0]['result']['attempts'] === 2, 'exactly one manual retry claimed and sent (got ' . count($wins) . ')');
    $check(count($messages()) === $sentBefore + 1, 'fake SMTP received exactly one message for the second inquiry');
    $secondRow = db()->fetchOne("SELECT * FROM {$p}mail_log WHERE id = ?", [$secondLog]);
    $check($secondRow['status'] === 'sent' && (int) $secondRow['attempts'] === 2, 'second notification row is sent after one more attempt');
    $check(db()->fetchColumn("SELECT status FROM {$p}mail_log WHERE id = ?", [$logId]) === 'sent'
        && (int) db()->fetchColumn("SELECT attempts FROM {$p}mail_log WHERE id = ?", [$logId]) === 2, 'first inquiry notification untouched by the second race');

    // ── I3 发送途中进程退出留下的 sending 行 ──
    MailDelivery::record('sales@example.invalid', 'Stuck notification ' . $tag, '<p>stuck</p>', 'first failure');
    $stuckLog = MailDelivery::lastRecordedId();
    $stuckForm = (int) db()->insert('forms', ['type' => 'product-inquiry', 'product_id' => $jaId, 'product_title' => $jaTitle, 'source' => 'product',
        'name' => 'Stuck ' . $tag, 'email' => 'stuck@example.invalid', 'content' => 'stuck', 'ip' => '127.0.0.1', 'user_agent' => 'mysql', 'status' => 0, 'created_at' => $now,
        'extra' => json_encode(['name' => 'Stuck ' . $tag, InquiryAttribution::KEY => ['lang' => 'ja', 'lang_source' => 'page', 'mail' => ['status' => 'failed', 'log_id' => $stuckLog]]])]);
    db()->update('mail_log', ['status' => 'sending', 'updated_at' => $now - 3600], 'id = ?', [$stuckLog]);
    $check(InquiryAttribution::retry($stuckForm) === null, 'manual retry leaves a row another process claimed');
    $check(InquiryAttribution::describe(db()->fetchOne("SELECT * FROM {$p}forms WHERE id = ?", [$stuckForm]), true)['notify']['state'] === 'sending', 'claimed row reads as sending on the inquiry');
    $sentBefore = count($messages());
    $results = $race(['cron', 'cron', 'manual'], $stuckForm);
    $output['stale_race'] = $results;
    $stuck = db()->fetchOne("SELECT * FROM {$p}mail_log WHERE id = ?", [$stuckLog]);
    $check($stuck['status'] === 'sent' && (int) $stuck['attempts'] === 2 && count($messages()) === $sentBefore + 1, 'stale sending row is picked up by cron and sent exactly once');

    // ── I4 历史询盘与无关邮件 ──
    $after = $rowsOf(array_values($historical));
    $check($after === $historicalBefore, 'historical inquiries are byte-for-byte unchanged');
    foreach ($historical as $kind => $id) {
        $form = db()->fetchOne("SELECT * FROM {$p}forms WHERE id = ?", [$id]);
        $view = InquiryAttribution::describe($form, true);
        $check($view['lang'] === '' && $view['lang_source'] === '' && $view['notify']['state'] === 'unknown' && $view['notify']['can_retry'] === false, "historical ($kind) reads as unknown");
        $check(InquiryAttribution::retry($id) === null, "historical ($kind) has nothing to resend");
    }
    $legacyFields = formSubmissionExtraFields((string) db()->fetchColumn("SELECT extra FROM {$p}forms WHERE id = ?", [$historical['legacy-json']]), []);
    $check(in_array('5000', array_map('strval', array_column($legacyFields, 'value')), true), 'historical visitor fields still list in the admin detail');
    $newFields = formSubmissionExtraFields((string) $row['extra'], []);
    $check(!in_array(InquiryAttribution::KEY, array_column($newFields, 'key'), true), 'the reserved attribution key is not listed as a visitor field');
    $check(db()->fetchOne("SELECT * FROM {$p}mail_log WHERE id = ?", [$unrelatedLog]) === $unrelatedBefore, 'unrelated failed mail untouched (inside the cron backoff window, never reachable by inquiry retry)');
    $output['sink'] = ['port' => $sinkPort, 'events' => $events()];
    $output['engine'] = ['version' => db()->fetchColumn('SELECT VERSION()'), 'version_comment' => db()->fetchColumn('SELECT @@version_comment'),
        'innodb_version' => db()->fetchColumn('SELECT @@innodb_version'), 'isolation' => db()->fetchColumn('SELECT @@transaction_isolation')];
} finally {
    proc_terminate($sink);
    proc_close($sink);
}

$output = ['action' => 'inquiry-attribution', 'php' => PHP_VERSION, 'server' => db()->fetchColumn('SELECT VERSION()'), 'database' => DB_NAME,
    'assertions' => count($checks), 'failed' => count(array_filter($checks, static fn(array $row): bool => !$row['ok'])), 'checks' => $checks] + $output;
echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
exit($output['failed'] === 0 ? 0 : 1);
