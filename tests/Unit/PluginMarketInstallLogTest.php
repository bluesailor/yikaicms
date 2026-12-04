<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/PluginMarketInstall.php';
require_once ROOT_PATH . '/includes/MarketDownloadUrl.php';

/**
 * v2.3.5: a failed market install used to leave no admin-log entry at all (v2.3.4 acceptance:
 * "管理日志无安装记录"), so a 405 on download looked the same as a bad signature. Each failure now
 * writes one market_install_failed line naming the stage, without the download URL (paid packages
 * carry a token), licence key or domain.
 */
final class PluginMarketInstallLogTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/yk-plugin-market-log-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/plugins', 0777, true);
        mkdir($this->root . '/storage', 0777, true);
    }

    protected function tearDown(): void
    {
        @rmdir($this->root . '/plugins');
        @rmdir($this->root . '/storage');
        @rmdir($this->root);
    }

    /**
     * @param array{body:?string,status:int,too_large:bool} $download
     * @return list<array{0:string,1:string}>
     */
    private function attempt(array $download, string $hash = '', string $downloadUrl = ''): array
    {
        $logs = [];
        $token = MarketDownloadUrl::ENDPOINT . '?token=SECRET_TOKEN_abc123.sig_1';
        $item = ['slug' => 'seo', 'name' => 'SEO', 'version' => '1.3.3', 'source' => 'official',
            'download_url' => $downloadUrl !== '' ? $downloadUrl : $token,
            'hash' => 'sha256:' . ($hash !== '' ? $hash : str_repeat('a', 64)), 'sig' => base64_encode('not-a-signature')];
        $market = new PluginMarketInstall(
            $this->root,
            static function (string $url) use ($item, $download): array {
                if (str_contains($url, '/api/plugins/list.php')) {
                    return ['body' => json_encode(['code' => 0, 'data' => ['protocol_version' => 2, 'plugins' => [$item]]]), 'status' => 200, 'too_large' => false];
                }
                return $download;
            },
            static function (string $action, string $message) use (&$logs): void {
                $logs[] = [$action, $message];
            }
        );
        self::assertFalse($market->install('seo')['ok']);
        return $logs;
    }

    public function testDownloadFailureNamesStageAndHttpStatusWithoutTheTokenUrl(): void
    {
        $logs = $this->attempt(['body' => null, 'status' => 405, 'too_large' => false]);
        self::assertSame([['market_install_failed',
            'Market plugin install failed: stage=download slug=seo version=1.3.3 reason=http_status http=405']], $logs);
        self::assertStringNotContainsString('SECRET_TOKEN', $logs[0][1]);
        self::assertStringNotContainsString('token', $logs[0][1]);
    }

    public function testOversizedDownloadIsLoggedAsTooLarge(): void
    {
        $logs = $this->attempt(['body' => null, 'status' => 200, 'too_large' => true]);
        self::assertSame('Market plugin install failed: stage=download slug=seo version=1.3.3 reason=too_large', $logs[0][1]);
    }

    public function testHashAndSignatureFailuresAreVerifyStage(): void
    {
        $package = 'PK fake package';
        $logs = $this->attempt(['body' => $package, 'status' => 200, 'too_large' => false]);
        self::assertSame('Market plugin install failed: stage=verify slug=seo version=1.3.3 reason=hash', $logs[0][1]);

        $logs = $this->attempt(['body' => $package, 'status' => 200, 'too_large' => false], hash('sha256', $package),
            'https://down.yikai.cn/soft/yikaicms/plugins/seo-v1.3.3.zip');
        self::assertSame('Market plugin install failed: stage=verify slug=seo version=1.3.3 reason=signature', $logs[0][1]);
        self::assertStringNotContainsString('down.yikai.cn', $logs[0][1]);
    }

    public function testUnreachableCatalogIsCatalogStage(): void
    {
        $logs = [];
        $market = new PluginMarketInstall(
            $this->root,
            static fn(string $url): array => ['body' => null, 'status' => 0, 'too_large' => false],
            static function (string $action, string $message) use (&$logs): void {
                $logs[] = [$action, $message];
            }
        );
        self::assertFalse($market->install('shop')['ok']);
        self::assertSame([['market_install_failed', 'Market plugin install failed: stage=catalog slug=shop reason=unavailable']], $logs);
    }
}
