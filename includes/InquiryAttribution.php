<?php
declare(strict_types=1);

require_once __DIR__ . '/i18n/LanguageRegistry.php';
require_once __DIR__ . '/i18n/LanguageDomains.php';
require_once __DIR__ . '/BasePath.php';
require_once __DIR__ . '/MailDelivery.php';

/**
 * 询盘来源与通知结果（2.4.0 路线图 4.5 第 5 项）。
 *
 * 存在哪：询盘自己那一行的 forms.extra（JSON）里一个保留键 KEY，值是对象：
 *   {"lang":"ja","lang_source":"page","model":"SB-011.25.0980","page":"/ja/product/…html","mail":{"status":"sent|failed|off|…","log_id":12}}
 * model / page 是 2.4.0 执行单第 06 项加的提交时快照（productSnapshot），更早的 2.4.0 开发版询盘没有这两项。
 * 为什么不放 metas：整站模板导入会清空 metas 整表、再写入包里的行（SiteTemplateData::replace），
 * 询盘挂在 metas 上的东西会随导入消失；forms 是站点私有表，导入、导出都不碰。也不加列：forms 没有新字段，
 * 老站、老询盘、整站模板都不受影响。extra 里的对象值不会显示成访客填写的字段（formSubmissionExtraFields
 * 只列标量），KEY 与 page_lang 是保留字段名，表单模板不能用（formFieldSetValid）。
 *
 * 页面语言：产品页在签发产品 ID 时把访客所在页面的语言（displayLang）一起签进 product_sig，
 * 服务端验签后记下，lang_source = page。缓存里的旧页面只有不带语言的签名：仍然收下，语言取产品行自己的语言
 * （产品路由保证页面语言与产品行语言一致，繁体视图除外），lang_source = product。没有 KEY 的历史询盘显示「未知」。
 *
 * 通知结果：只存 mail_log 行的 ID，状态每次现读——定时任务、后台邮件日志、询盘详情里的重试都改同一行，
 * 询盘上看到的就是最新结果，重试不会新建询盘也不会新建日志行。
 */
final class InquiryAttribution
{
    public const KEY = '_yk_inquiry';
    public const PAGE_LANG_FIELD = 'page_lang';
    public const SLUG = 'product-inquiry';

    /** 页面上签发的产品上下文：产品 ID + 当前页面语言 */
    public static function sign(int $productId, string $pageLanguage, string $secret): string
    {
        return FormSubmissionToken::contextSign(self::SLUG, $productId, $secret, $pageLanguage);
    }

    /**
     * 验签并定下这条询盘的语言。返回 null = 签名不对（调用方拒绝请求）。
     *
     * @param array<string,mixed> $product 已按签名里的 ID 从数据库取出的产品行
     * @return array{lang:string,lang_source:string}|null
     */
    public static function resolveLanguage(int $productId, string $signature, string $pageLanguage, string $secret, array $product): ?array
    {
        if ($pageLanguage !== '' && LanguageRegistry::has($pageLanguage)
            && FormSubmissionToken::contextVerify(self::SLUG, $productId, $signature, $secret, $pageLanguage)) {
            return ['lang' => $pageLanguage, 'lang_source' => 'page'];
        }
        if (FormSubmissionToken::contextVerify(self::SLUG, $productId, $signature, $secret)) {
            $lang = (string) ($product['lang'] ?? '');
            return ['lang' => LanguageRegistry::has($lang) ? $lang : '', 'lang_source' => 'product'];
        }
        return null;
    }

    /**
     * 提交时的产品快照：型号与来源页，和语言一起记进这条询盘的 KEY。之后改产品的型号或网址不影响这条询盘。
     * 来源页由服务端按产品行算出（不收客户端传来的网址），存可移植的站内路径（portablePage）；只在页面语言就是
     * 产品行语言时记下（繁体视图渲染简体行这类情况不记，后台只显示产品链接）。
     *
     * @param array<string,mixed> $product 产品行（带 category_slug 才能算出带分类的网址）
     * @param array{lang:string,lang_source:string} $language resolveLanguage() 的结果
     * @return array{model?:string,page?:string}
     */
    public static function productSnapshot(array $product, array $language): array
    {
        $out = [];
        $model = trim((string) ($product['model'] ?? ''));
        if ($model !== '') $out['model'] = mb_substr($model, 0, 191);
        if ($language['lang'] === '' || $language['lang'] !== (string) ($product['lang'] ?? '')) return $out;
        try {
            $page = self::portablePage(productUrl($product), $language['lang']);
        } catch (\Throwable) {
            return $out;
        }
        if ($page !== '') $out['page'] = $page;
        return $out;
    }

    /**
     * 来源页存成「可移植的站内路径」：不带主机、不带安装子目录，非默认语言带 /xx 前缀——与编辑器存进页面的链接同一种写法，
     * 换主机、开关语言域名、迁到子目录都还能用。
     *   - 子目录安装：网址里若已带挂载目录就去掉（显示时由 pageHref 补上）；
     *   - 语言域名：在 ja.example.com 上提交时站内地址不带 /ja，这里补回，否则在主域名的后台打开会变成默认语言的页面；
     *   - 动态网址（/index.php?…）的语言在查询串里，不加前缀。
     * 不是站内路径时返回 ''。
     */
    public static function portablePage(string $url, string $lang): string
    {
        $base = BasePath::get();
        if ($base !== '' && str_starts_with($url, $base . '/')) $url = substr($url, strlen($base));
        if (!self::sitePath($url)) return '';
        $default = function_exists('config') ? (string) config('site_lang', 'zh-CN') : 'zh-CN';
        $path = substr($url, 0, strcspn($url, '?#'));
        if ($lang !== '' && $lang !== $default && LanguageRegistry::has($lang) && LanguageRegistry::prefixOf($path) === null
            && $path !== '/index.php' && !str_starts_with($url, '/index.php?')) {
            $url = '/' . $lang . $url;
        }
        return self::sitePath($url) ? $url : '';
    }

    /**
     * 后台打开来源页用的地址：语言有独立域名时给该域名的完整地址（LanguageDomains::rewriteUrl，含挂载目录），
     * 其余补安装子目录（BasePath::url）。$page 必须是已校验的站内路径。
     */
    public static function pageHref(string $page): string
    {
        if (!self::sitePath($page)) return '';
        $url = LanguageDomains::rewriteUrl($page);
        return preg_match('#^https?://#i', $url) === 1 ? $url : BasePath::url($url);
    }

    /** 站内路径：以单个 / 开头、没有协议与主机，不含控制字符、空白、引号与尖括号（产品网址里这些都已转义） */
    private static function sitePath(mixed $page): bool
    {
        return is_string($page) && $page !== '' && strlen($page) <= 2000 && $page[0] === '/'
            && !str_starts_with($page, '//') && preg_match('/[\x00-\x20\x7F\\\\"\'<>]/', $page) !== 1;
    }

    /**
     * 提交后把通知结果挂到这条询盘上（只改 extra 里的 KEY，其余字段、跟进状态与备注不动）。
     *
     * @param array{status:string,log_id:int} $outcome notifyNewInquiry() 的返回值
     */
    public static function linkNotification(int $formId, array $outcome): void
    {
        if ($formId <= 0) return;
        $row = db()->fetchOne('SELECT extra FROM ' . DB_PREFIX . 'forms WHERE id = ?', [$formId]);
        if ($row === null) return;
        $extra = json_decode((string) ($row['extra'] ?? ''), true);
        $extra = is_array($extra) ? $extra : [];
        $meta = is_array($extra[self::KEY] ?? null) ? $extra[self::KEY] : [];
        $meta['mail'] = ['status' => (string) $outcome['status'], 'log_id' => max(0, (int) $outcome['log_id'])];
        $extra[self::KEY] = $meta;
        db()->update('forms', ['extra' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)], 'id = ?', [$formId]);
    }

    /** @return array<string,mixed> extra 里的 KEY；历史询盘没有 */
    public static function meta(array $form): array
    {
        $extra = json_decode((string) ($form['extra'] ?? ''), true);
        return is_array($extra) && is_array($extra[self::KEY] ?? null) ? $extra[self::KEY] : [];
    }

    /** 这条询盘挂着的日志行 ID（0 = 没有） */
    public static function logId(array $form): int
    {
        $mail = self::meta($form)['mail'] ?? null;
        return is_array($mail) ? max(0, (int) ($mail['log_id'] ?? 0)) : 0;
    }

    /**
     * 后台显示用：语言与通知状态。$showError 只给能看邮件日志的人（超级管理员），SMTP 报错可能带服务器地址。
     *
     * @return array{lang:string,lang_source:string,model:string,page:string,notify:array{state:string,attempts:int,updated_at:int,error:string,can_retry:bool}}
     */
    public static function describe(array $form, bool $showError): array
    {
        $meta = self::meta($form);
        $lang = is_string($meta['lang'] ?? null) && LanguageRegistry::has($meta['lang']) ? $meta['lang'] : '';
        $notify = ['state' => 'unknown', 'attempts' => 0, 'updated_at' => 0, 'error' => '', 'can_retry' => false];
        $mail = is_array($meta['mail'] ?? null) ? $meta['mail'] : null;
        if ($mail !== null) {
            $logId = max(0, (int) ($mail['log_id'] ?? 0));
            $status = (string) ($mail['status'] ?? '');
            if ($logId > 0) {
                $log = db()->tableExists('mail_log')
                    ? db()->fetchOne('SELECT status, error, attempts, updated_at FROM ' . DB_PREFIX . 'mail_log WHERE id = ?', [$logId])
                    : null;
                if ($log === null) {
                    $notify['state'] = 'pruned';
                } else {
                    $state = (string) $log['status'];
                    $notify = [
                        'state' => in_array($state, ['sent', 'failed', 'sending'], true) ? $state : 'unknown',
                        'attempts' => (int) $log['attempts'],
                        'updated_at' => (int) $log['updated_at'],
                        'error' => $showError && $state === 'failed' ? (string) $log['error'] : '',
                        'can_retry' => $state === 'failed',
                    ];
                }
            } elseif (in_array($status, ['off', 'no_recipient', 'no_template', 'cancelled'], true)) {
                $notify['state'] = $status;
            } elseif (in_array($status, ['sent', 'failed'], true)) {
                $notify['state'] = 'unlogged';   // 发了，但日志表不在或写日志失败
            }
        }
        $model = is_string($meta['model'] ?? null) ? trim($meta['model']) : '';
        $page = self::sitePath($meta['page'] ?? null) ? (string) $meta['page'] : '';
        return ['lang' => $lang, 'lang_source' => $lang !== '' ? (string) ($meta['lang_source'] ?? '') : '',
            'model' => $model, 'page' => $page, 'notify' => $notify];
    }

    /**
     * 重发这条询盘自己的通知邮件（复用 MailDelivery::retryOne：同一日志行、attempts+1、并发只发一次）。
     * 只按询盘 ID 找它挂着的日志行，不接受外部传入的日志 ID。
     *
     * @return array{result:bool|string,attempts:int}|null null = 没有可重试的失败通知
     */
    public static function retry(int $formId): ?array
    {
        $form = $formId > 0 ? db()->fetchOne('SELECT id, extra FROM ' . DB_PREFIX . 'forms WHERE id = ?', [$formId]) : null;
        if ($form === null) return null;
        $logId = self::logId($form);
        return $logId > 0 ? MailDelivery::retryOne($logId) : null;
    }
}
