<?php
/**
 * 询盘来源与通知结果（2.4.0 路线图 4.5 第 5 项）：
 *   - 页面语言随产品签名提交，篡改语言或换产品被拒；缓存里的旧签名仍收下，语言按产品行记
 *   - 通知结果挂到询盘自己的 mail_log 行；重试改同一行，不新建询盘、不碰别的询盘与别的邮件
 *   - 历史询盘（extra 里没有记录）显示未知、仍能看；SMTP 报错只给能看邮件日志的人
 */

declare(strict_types=1);

// tests 不加载 includes/functions.php：与 MailDeliveryTest 同一套发送桩（同名全局变量，先加载的那份生效）。
namespace {
    if (!function_exists('sendMailRaw')) {
        /** @param array<int,string|bool> $attachments */
        function sendMailRaw(string $to, string $subject, string $body, array $attachments = []): bool|string
        {
            $GLOBALS['yk_test_mail_calls'][] = ['to' => $to, 'subject' => $subject];
            $next = array_shift($GLOBALS['yk_test_mail_outcomes']);
            return $next === null ? true : $next;
        }
    }
    if (!function_exists('sendMail')) {
        /** 与 includes/functions.php 的 sendMail() 相同：发送 + 记日志 @param array<int,string> $attachments */
        function sendMail(string $to, string $subject, string $body, array $attachments = []): bool|string
        {
            $result = sendMailRaw($to, $subject, $body, $attachments);
            MailDelivery::record($to, $subject, $body, $result);
            return $result;
        }
    }
    if (!function_exists('configRawLang')) {
        function configRawLang(string $key, string $default = ''): string { return (string) config($key, $default); }
    }
    if (!function_exists('siteBaseUrl')) {
        // 与真实的 siteBaseUrl() 一样跟着 HTTP_HOST 走（命令行下没有就是 127.0.0.1）：这个桩在加载用例文件时就定义，
        // 其他用例（如 MediaUsageAuditTest 设 HTTP_HOST 判断同站地址）也会用到它
        function siteBaseUrl(): string { return 'http://' . (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1'); }
    }
}

namespace Yikai\Tests\Unit {

use FormSubmissionToken;
use InquiryAttribution;
use MailDelivery;
use Yikai\Tests\TestCase;

require_once ROOT_PATH . '/includes/hooks.php';
require_once ROOT_PATH . '/includes/FormSubmissionToken.php';
require_once ROOT_PATH . '/includes/InquiryAttribution.php';
require_once ROOT_PATH . '/includes/mail_notify.php';
require_once ROOT_PATH . '/admin/includes/form_fields.php';

final class InquiryAttributionTest extends TestCase
{
    private const SECRET = 'unit-test-secret';

    private mixed $mailFiltersBefore = null;

    protected function schemaSql(): array
    {
        return [
            'CREATE TABLE forms (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL DEFAULT \'contact\', product_id INTEGER NOT NULL DEFAULT 0,
                product_title TEXT NOT NULL DEFAULT \'\', source TEXT NOT NULL DEFAULT \'contact\', name TEXT NOT NULL DEFAULT \'\',
                phone TEXT NOT NULL DEFAULT \'\', email TEXT NOT NULL DEFAULT \'\', company TEXT NOT NULL DEFAULT \'\', content TEXT,
                extra TEXT, ip TEXT NOT NULL DEFAULT \'\', user_agent TEXT NOT NULL DEFAULT \'\', status INTEGER NOT NULL DEFAULT 0,
                follow_admin INTEGER NOT NULL DEFAULT 0, follow_note TEXT, created_at INTEGER NOT NULL DEFAULT 0)',
            'CREATE TABLE mail_log (id INTEGER PRIMARY KEY AUTOINCREMENT, to_email TEXT NOT NULL, subject TEXT NOT NULL DEFAULT \'\',
                body TEXT NOT NULL DEFAULT \'\', preview TEXT NOT NULL DEFAULT \'\', status TEXT NOT NULL DEFAULT \'failed\',
                error TEXT NOT NULL DEFAULT \'\', attempts INTEGER NOT NULL DEFAULT 1, created_at INTEGER NOT NULL DEFAULT 0,
                updated_at INTEGER NOT NULL DEFAULT 0)',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->mailFiltersBefore = $GLOBALS['ik_filters']['mail_notify'] ?? null;
        $GLOBALS['yk_test_mail_outcomes'] = [];
        $GLOBALS['yk_test_mail_calls'] = [];
        $GLOBALS['_test_config'] = array_merge($GLOBALS['_test_config'] ?? [], [
            'mail_notify_form' => '1', 'mail_admin' => 'sales@example.invalid',
            'mail_tpl_inquiry_subject' => 'New inquiry: {{product_title}}', 'mail_tpl_inquiry_body' => '<p>{{name}} — {{content}}</p>',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['mail_notify_form', 'mail_admin', 'mail_tpl_inquiry_subject', 'mail_tpl_inquiry_body'] as $key) unset($GLOBALS['_test_config'][$key]);
        if ($this->mailFiltersBefore === null) {
            unset($GLOBALS['ik_filters']['mail_notify']);
        } else {
            $GLOBALS['ik_filters']['mail_notify'] = $this->mailFiltersBefore;
        }
        parent::tearDown();
    }

    /** @param array<string,mixed> $extra */
    private function inquiry(array $extra, array $row = []): int
    {
        return (int) db()->insert('forms', array_merge([
            'type' => 'product-inquiry', 'product_id' => 7, 'product_title' => '回転輪軸受 YKS-011.25.500', 'source' => 'product',
            'name' => 'Sato', 'email' => 'sato@example.invalid', 'content' => '見積もり希望', 'extra' => json_encode($extra, JSON_UNESCAPED_UNICODE),
            'status' => 2, 'follow_admin' => 1, 'follow_note' => '電話済み', 'created_at' => time(),
        ], $row));
    }

    /** @return array<string,mixed> */
    private function form(int $id): array
    {
        return (array) db()->fetchOne('SELECT * FROM forms WHERE id = ?', [$id]);
    }

    private function notify(int $id): void
    {
        InquiryAttribution::linkNotification($id, notifyNewInquiry($this->form($id)));
    }

    public function testPageLanguageIsSignedWithTheProductAndOldSignaturesStillWork(): void
    {
        $product = ['id' => 7, 'lang' => 'ja'];
        $signed = InquiryAttribution::sign(7, 'ja', self::SECRET);
        self::assertSame(['lang' => 'ja', 'lang_source' => 'page'], InquiryAttribution::resolveLanguage(7, $signed, 'ja', self::SECRET, $product));
        self::assertNull(InquiryAttribution::resolveLanguage(7, $signed, 'en', self::SECRET, $product), '改了页面语言的提交要被拒');
        self::assertNull(InquiryAttribution::resolveLanguage(8, $signed, 'ja', self::SECRET, $product), '签名不能挪到别的产品上');
        self::assertNull(InquiryAttribution::resolveLanguage(7, $signed, '', self::SECRET, $product), '去掉页面语言也不能当旧签名用');
        self::assertNull(InquiryAttribution::resolveLanguage(7, 'forged', 'ja', self::SECRET, $product));
        self::assertNull(InquiryAttribution::resolveLanguage(7, InquiryAttribution::sign(7, 'xx-YY', self::SECRET), 'xx-YY', self::SECRET, $product), '未注册的语言不收');

        // 缓存里的旧页面：签名不带语言，仍然收下，语言按产品行记，并标明来源
        $legacy = FormSubmissionToken::contextSign('product-inquiry', 7, self::SECRET);
        self::assertSame(['lang' => 'ja', 'lang_source' => 'product'], InquiryAttribution::resolveLanguage(7, $legacy, '', self::SECRET, $product));
        self::assertSame(['lang' => 'ja', 'lang_source' => 'product'], InquiryAttribution::resolveLanguage(7, $legacy, 'en', self::SECRET, $product), '旧签名不认客户端报的语言');
        self::assertSame(['lang' => '', 'lang_source' => 'product'], InquiryAttribution::resolveLanguage(7, $legacy, '', self::SECRET, ['lang' => 'bogus']));
        self::assertTrue(FormSubmissionToken::contextVerify('product-inquiry', 7, $legacy, self::SECRET), '旧签名的校验方式不变');
    }

    public function testHistoricalInquiryShowsUnknownAndKeepsItsFields(): void
    {
        $id = $this->inquiry(['name' => 'Sato', 'quantity' => '20', 'product_specs' => 'Model: YKS-011.25.500']);
        $info = InquiryAttribution::describe($this->form($id), true);
        self::assertSame('', $info['lang']);
        self::assertSame('unknown', $info['notify']['state']);
        self::assertFalse($info['notify']['can_retry']);
        self::assertNull(InquiryAttribution::retry($id), '没有挂通知的历史询盘没什么可重试');
        $fields = array_column(formSubmissionExtraFields((string) $this->form($id)['extra'], ['quantity' => 'Quantity']), 'value', 'key');
        self::assertSame(['quantity' => '20', 'product_specs' => 'Model: YKS-011.25.500'], $fields);
    }

    /** 执行单第 06 项：提交时的型号快照；来源页只在页面语言就是产品行语言时才算 */
    public function testProductSnapshotKeepsTheModelAndOnlyComputesThePageForTheProductsOwnLanguage(): void
    {
        $product = ['id' => 7, 'lang' => 'zh-CN', 'model' => '  YKS-011.25.500 ', 'slug' => 'yks', 'category_slug' => 'slewing'];
        // 繁体视图渲染简体行：页面语言与产品行不同，不记来源页（不猜网址）
        self::assertSame(['model' => 'YKS-011.25.500'], InquiryAttribution::productSnapshot($product, ['lang' => 'zh-TW', 'lang_source' => 'page']));
        self::assertSame(['model' => 'YKS-011.25.500'], InquiryAttribution::productSnapshot($product, ['lang' => '', 'lang_source' => 'product']));
        self::assertSame([], InquiryAttribution::productSnapshot(['id' => 7, 'lang' => 'ja', 'model' => ''], ['lang' => 'en', 'lang_source' => 'page']), '没有型号就不记');
        self::assertSame(191, mb_strlen(InquiryAttribution::productSnapshot(['model' => str_repeat('型', 300)], ['lang' => '', 'lang_source' => 'product'])['model']));
    }

    /** 后台只认存下的站内路径：协议、主机、反斜杠、引号、尖括号与空白一律不出链接 */
    public function testDescribeShowsTheStoredModelAndOnlySafeSitePaths(): void
    {
        $page = static fn (mixed $value): string => InquiryAttribution::describe(['extra' => json_encode(['_yk_inquiry' => [
            'lang' => 'ja', 'lang_source' => 'page', 'model' => 'SB-011.25.0980', 'page' => $value]])], true)['page'];
        self::assertSame('/ja/product/s02-four-point-ja/s02-sb-0980-ja.html', $page('/ja/product/s02-four-point-ja/s02-sb-0980-ja.html'));
        self::assertSame('/index.php?r=product&id=7', $page('/index.php?r=product&id=7'));
        foreach (['', 'https://evil.example/x', '//evil.example/x', 'javascript:alert(1)', '/\\evil', '/a"onmouseover="x', '/a<b>', "/a\nb", '/a b', 12, null] as $bad) {
            self::assertSame('', $page($bad), var_export($bad, true));
        }
        $info = InquiryAttribution::describe(['extra' => json_encode(['_yk_inquiry' => ['lang' => 'ja', 'lang_source' => 'page', 'model' => 'SB-011.25.0980']])], true);
        self::assertSame(['SB-011.25.0980', ''], [$info['model'], $info['page']]);
        $old = InquiryAttribution::describe(['extra' => json_encode(['name' => 'Sato'])], true);
        self::assertSame(['', ''], [$old['model'], $old['page']], '历史询盘没有型号与来源页');
    }

    /**
     * 来源页的存储语义：可移植的站内路径（不带主机与安装子目录，非默认语言带 /xx），
     * 后台按当前部署补子目录或换成语言域名。四种部署：根目录、子目录、语言域名、语言域名 + 子目录。
     */
    public function testSourcePageIsStoredPortableAndOpensOnTheRightHostAndSubdirectory(): void
    {
        $GLOBALS['_test_config']['site_lang'] = 'zh-CN';
        $base = new \ReflectionProperty(\BasePath::class, 'base');
        $savedBase = $base->getValue();
        try {
            $deploy = static function (string $mount, ?array $domains, string $host) use ($base): void {
                $base->setValue(null, $mount);
                \LanguageDomains::setForTests($domains, 'https://example.com', $host);
            };
            $jaPath = '/product/s02-four-point-ja/s02-sb-0980-ja.html';

            // 根目录、没有语言域名：productUrl 已带 /ja，原样存；后台直接打开
            $deploy('', [], 'example.com');
            self::assertSame('/ja' . $jaPath, InquiryAttribution::portablePage('/ja' . $jaPath, 'ja'));
            self::assertSame('/ja' . $jaPath, InquiryAttribution::pageHref('/ja' . $jaPath));
            self::assertSame('/product/a.html', InquiryAttribution::portablePage('/product/a.html', 'zh-CN'), '默认语言不加前缀');
            self::assertSame('/index.php?r=product&id=7&lang=ja', InquiryAttribution::portablePage('/index.php?r=product&id=7&lang=ja', 'ja'), '动态网址的语言在查询串里');

            // 子目录 /sub：存的不带 /sub（网址里带了也去掉），后台补上
            $deploy('/sub', [], 'example.com');
            self::assertSame('/ja' . $jaPath, InquiryAttribution::portablePage('/ja' . $jaPath, 'ja'));
            self::assertSame('/ja' . $jaPath, InquiryAttribution::portablePage('/sub/ja' . $jaPath, 'ja'));
            self::assertSame('/sub/ja' . $jaPath, InquiryAttribution::pageHref('/ja' . $jaPath));

            // 日文用独立域名 ja.example.com：访客在那里提交，站内地址不带 /ja；存的时候补回 /ja，
            // 后台（主域名）打开时换成日文域名的完整地址，而不是主域名上的默认语言页面
            $deploy('', ['ja' => 'ja.example.com'], 'ja.example.com');
            self::assertSame('/ja' . $jaPath, InquiryAttribution::portablePage($jaPath, 'ja'));
            $deploy('', ['ja' => 'ja.example.com'], 'example.com');
            self::assertSame('https://ja.example.com' . $jaPath, InquiryAttribution::pageHref('/ja' . $jaPath));
            self::assertSame('/en/product/a.html', InquiryAttribution::pageHref('/en/product/a.html'), '没有独立域名的语言仍走 /en');

            // 语言域名 + 子目录：完整地址里带挂载目录
            $deploy('/sub', ['ja' => 'ja.example.com'], 'ja.example.com');
            self::assertSame('/ja' . $jaPath, InquiryAttribution::portablePage('/sub' . $jaPath, 'ja'));
            $deploy('/sub', ['ja' => 'ja.example.com'], 'example.com');
            self::assertSame('https://ja.example.com/sub' . $jaPath, InquiryAttribution::pageHref('/ja' . $jaPath));

            // 不是站内路径的一律不记、不出链接
            foreach (['https://evil.example/x', '//evil.example/x', 'javascript:alert(1)', ''] as $bad) {
                self::assertSame('', InquiryAttribution::portablePage($bad, 'ja'), $bad);
                self::assertSame('', InquiryAttribution::pageHref($bad), $bad);
            }
        } finally {
            $base->setValue(null, $savedBase);
            \LanguageDomains::setForTests(null);
        }
    }

    public function testFailedNotificationIsLinkedAndRetriedOnTheSameInquiry(): void
    {
        $ja = $this->inquiry(['name' => 'Sato', 'quantity' => '20', InquiryAttribution::KEY => ['lang' => 'ja', 'lang_source' => 'page']]);
        $contact = $this->inquiry(['name' => 'Li'], ['type' => 'contact', 'source' => 'contact', 'product_id' => 0, 'product_title' => '', 'name' => 'Li', 'follow_note' => null, 'status' => 0]);
        // 一封与这两条询盘都无关的失败邮件（比如找回密码）
        MailDelivery::record('someone@example.invalid', 'Password reset', '<p>reset</p>', '连接SMTP服务器失败: refused (111)');
        $unrelated = MailDelivery::lastRecordedId();

        $GLOBALS['yk_test_mail_outcomes'] = ['密码验证失败: 535 auth error', true];
        $this->notify($ja);
        $this->notify($contact);

        $failed = InquiryAttribution::describe($this->form($ja), true);
        self::assertSame('ja', $failed['lang']);
        self::assertSame('page', $failed['lang_source']);
        self::assertSame('failed', $failed['notify']['state']);
        self::assertSame(1, $failed['notify']['attempts']);
        self::assertStringContainsString('535', $failed['notify']['error']);
        self::assertTrue($failed['notify']['can_retry']);
        self::assertSame('', InquiryAttribution::describe($this->form($ja), false)['notify']['error'], 'SMTP 报错只给能看邮件日志的人');
        self::assertSame('sent', InquiryAttribution::describe($this->form($contact), true)['notify']['state']);
        self::assertSame('', InquiryAttribution::describe($this->form($contact), true)['lang'], '联系表单不记页面语言');
        self::assertSame('New inquiry: 回転輪軸受 YKS-011.25.500', $GLOBALS['yk_test_mail_calls'][0]['subject']);

        // 访客字段、产品与跟进记录都还在；系统记录不显示成访客字段
        $row = $this->form($ja);
        self::assertSame(['quantity' => '20'], array_column(formSubmissionExtraFields((string) $row['extra'], []), 'value', 'key'));
        self::assertSame(['回転輪軸受 YKS-011.25.500', 7, 2, '電話済み'], [$row['product_title'], (int) $row['product_id'], (int) $row['status'], $row['follow_note']]);

        $logs = (int) db()->fetchColumn('SELECT COUNT(*) FROM mail_log');
        $GLOBALS['yk_test_mail_outcomes'] = [true];
        self::assertSame(['result' => true, 'attempts' => 2], InquiryAttribution::retry($ja));
        $sent = InquiryAttribution::describe($this->form($ja), true);
        self::assertSame(['sent', 2, ''], [$sent['notify']['state'], $sent['notify']['attempts'], $sent['notify']['error']]);
        self::assertSame($logs, (int) db()->fetchColumn('SELECT COUNT(*) FROM mail_log'), '重试改同一行，不新建日志');
        self::assertSame(2, (int) db()->fetchColumn('SELECT COUNT(*) FROM forms'), '重试不新建询盘');
        self::assertSame('sales@example.invalid', end($GLOBALS['yk_test_mail_calls'])['to']);

        // 已发出的、别的询盘的、无关的失败邮件都不动
        self::assertNull(InquiryAttribution::retry($ja), '已发出的不再重发');
        self::assertNull(InquiryAttribution::retry($contact));
        self::assertNull(InquiryAttribution::retry(999));
        $other = (array) db()->fetchOne('SELECT status, attempts FROM mail_log WHERE id = ?', [$unrelated]);
        self::assertSame(['failed', 1], [$other['status'], (int) $other['attempts']], '无关的失败邮件不被询盘重试带上');
        self::assertCount(3, $GLOBALS['yk_test_mail_calls']);
    }

    public function testNotSentReasonsAreRecorded(): void
    {
        $cases = [];
        $GLOBALS['_test_config']['mail_notify_form'] = '0';
        $cases['off'] = $this->inquiry([]);
        $this->notify($cases['off']);
        $GLOBALS['_test_config']['mail_notify_form'] = '1';
        $GLOBALS['_test_config']['mail_admin'] = '';
        $cases['no_recipient'] = $this->inquiry([]);
        $this->notify($cases['no_recipient']);
        $GLOBALS['_test_config']['mail_admin'] = 'sales@example.invalid';
        $GLOBALS['_test_config']['mail_tpl_inquiry_body'] = '';
        $cases['no_template'] = $this->inquiry([]);
        $this->notify($cases['no_template']);
        $GLOBALS['_test_config']['mail_tpl_inquiry_body'] = '<p>{{name}}</p>';
        add_filter('mail_notify', static fn (array $mail): array => []);
        $cases['cancelled'] = $this->inquiry([]);
        $this->notify($cases['cancelled']);

        foreach ($cases as $state => $id) {
            $info = InquiryAttribution::describe($this->form($id), true);
            self::assertSame($state, $info['notify']['state'], $state);
            self::assertFalse($info['notify']['can_retry']);
        }
        self::assertSame([], $GLOBALS['yk_test_mail_calls']);
        self::assertSame(0, (int) db()->fetchColumn('SELECT COUNT(*) FROM mail_log'));
    }

    public function testPrunedLogAndMissingLogTable(): void
    {
        $GLOBALS['yk_test_mail_outcomes'] = ['down'];
        $id = $this->inquiry([InquiryAttribution::KEY => ['lang' => 'en', 'lang_source' => 'page']]);
        $this->notify($id);
        db()->execute('DELETE FROM mail_log');
        self::assertSame('pruned', InquiryAttribution::describe($this->form($id), true)['notify']['state']);
        self::assertNull(InquiryAttribution::retry($id));

        db()->getPdo()->exec('DROP TABLE mail_log');
        $other = $this->inquiry([]);
        $this->notify($other);
        self::assertSame('unlogged', InquiryAttribution::describe($this->form($other), true)['notify']['state'], '发了但没有日志表');
    }
}

}   // namespace Yikai\Tests\Unit
