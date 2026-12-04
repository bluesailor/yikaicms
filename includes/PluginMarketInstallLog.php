<?php
declare(strict_types=1);

require_once __DIR__ . '/PluginMarketInstall.php';

/**
 * 插件市场安装失败时写一行管理日志，分清是哪一步：catalog / download / verify / install（v2.3.5）。
 *
 * v2.3.4 的市场安装失败不留任何记录，下载被拒（405）、包被截断、验签失败在后台看起来都一样。
 * 这里不改 PluginMarketInstall.php：已打过「下载走 GET」单文件补丁的 2.3.4 站点，那个文件与 2.3.5
 * 逐字节相同，升级时就不会被当成「本站改过的核心文件」拦下。做法是给安装器套一层记录下载结果的
 * 传输函数（安装器本来就支持注入），安装返回后按结果判定阶段。
 *
 * 只记阶段、插件、版本、原因码与 HTTP 状态码；不记下载地址（付费包地址带令牌）、授权码或域名。
 */
final class PluginMarketInstallLog
{
    /** @var array<string,string> 目录里 slug → version（来自最近一次目录响应） */
    private array $versions = [];
    /** @var null|array{status:int,too_large:bool,received:bool} 最近一次包下载（无正文的请求） */
    private ?array $download = null;
    /** @var Closure(string,string):void */
    private Closure $log;

    /** @param null|Closure(string,string):void $log 测试注入（action, message）；默认写管理日志 */
    public function __construct(?Closure $log = null)
    {
        $this->log = $log ?? static function (string $action, string $message): void {
            if (function_exists('adminLog')) adminLog('plugin', $action, $message);
        };
    }

    /**
     * 带记录的官方市场安装器。
     * @param null|Closure(string,int,int,string=):array{body:?string,status:int,too_large:bool} $http 测试注入；默认真实网络
     */
    public function market(string $root, ?Closure $http = null): PluginMarketInstall
    {
        $http ??= static function (string $url, int $timeout, int $maxBytes, string $postBody = ''): array {
            $status = 0;
            $tooLarge = false;
            $body = PluginMarketInstall::httpGet($url, $timeout, $status, $maxBytes, $tooLarge, $postBody);
            return ['body' => $body, 'status' => $status, 'too_large' => $tooLarge];
        };
        return new PluginMarketInstall($root, function (string $url, int $timeout, int $maxBytes, string $postBody = '') use ($http): array {
            $response = $http($url, $timeout, $maxBytes, $postBody);
            if ($postBody !== '' || str_starts_with($url, PluginMarketInstall::API)) {
                $this->rememberCatalog($response['body']);
            } else {
                $this->download = ['status' => (int) $response['status'], 'too_large' => (bool) $response['too_large'], 'received' => $response['body'] !== null];
            }
            return $response;
        });
    }

    /**
     * 每次 install() 之后调用：失败就记一行，并清掉本次下载记录（同一安装器可连续装多个插件）。
     * @param array{ok:bool,msg:string,slug:string,version:string} $result
     */
    public function record(string $slug, array $result): void
    {
        $download = $this->download;
        $this->download = null;
        if ($result['ok']) return;

        $msg = $result['msg'];
        if ($download === null) {
            [$stage, $reason, $http] = ['catalog', $msg === __('pl_market_offline') ? 'unavailable' : 'refused', null];
        } elseif (!$download['received']) {
            [$stage, $reason, $http] = ['download', $download['too_large'] ? 'too_large' : 'http_status', $download['too_large'] ? null : $download['status']];
        } elseif ($msg === __('pl_download_failed')) {
            [$stage, $reason, $http] = ['download', 'local_write', null];
        } elseif ($msg === __('pl_hash_failed')) {
            [$stage, $reason, $http] = ['verify', 'hash', null];
        } elseif ($msg === __('pl_sig_failed')) {
            [$stage, $reason, $http] = ['verify', 'signature', null];
        } else {
            [$stage, $reason, $http] = ['install', self::installerCode($msg), null];
        }

        $clean = static fn(string $value): string => (string) preg_replace('/[^A-Za-z0-9._-]/', '', substr($value, 0, 64));
        $version = $this->versions[$slug] ?? '';
        ($this->log)('market_install_failed', 'Market plugin install failed: stage=' . $stage . ' slug=' . $clean($slug)
            . ($version !== '' ? ' version=' . $clean($version) : '')
            . ' reason=' . $reason . ($http !== null ? ' http=' . $http : ''));
    }

    private function rememberCatalog(?string $body): void
    {
        $data = is_string($body) ? json_decode($body, true) : null;
        $plugins = is_array($data) && is_array($data['data']['plugins'] ?? null) ? $data['data']['plugins'] : [];
        foreach ($plugins as $item) {
            if (is_array($item) && is_string($item['slug'] ?? null) && is_scalar($item['version'] ?? null)) {
                $this->versions[$item['slug']] = (string) $item['version'];
            }
        }
    }

    /** 安装器返回的是翻译后的文案：反查成 PluginInstaller 的错误码 */
    private static function installerCode(string $msg): string
    {
        foreach (['no_zip', 'open_zip', 'invalid', 'mismatch', 'unsafe', 'origin_unknown', 'origin_changed', 'busy', 'rollback_failed'] as $code) {
            if ($msg === PluginMarketInstall::errorMessage($code)) return $code;
        }
        return 'failed';
    }
}
