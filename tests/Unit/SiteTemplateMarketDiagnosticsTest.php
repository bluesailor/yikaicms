<?php
declare(strict_types=1);

namespace Yikai\Tests\Unit;

use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SiteTemplateMarket;
use SiteTemplateMarketDiagnostics;
use SiteTemplateMarketDownloadException;

require_once ROOT_PATH . '/config/version.php';
require_once ROOT_PATH . '/includes/SiteTemplateMarket.php';
require_once ROOT_PATH . '/includes/SiteTemplateMarketDiagnostics.php';

/** 模板市场「预览并导入」失败要在服务器日志里分清是哪一步、为什么，而页面上不泄露原始异常与本机路径。 */
final class SiteTemplateMarketDiagnosticsTest extends TestCase
{
    /** @return array{0:array<string,mixed>,1:string} */
    private function signed(string $bytes): array
    {
        $item = [
            'slug' => 'yikai-auto', 'name' => 'Auto parts', 'version' => '1.0.1', 'cms' => CMS_VERSION,
            'format_version' => 1, 'category' => 'trade', 'requires_php' => '>=8.0.0', 'status' => 'published', 'tier' => 'free',
            'package' => 'yikai-auto-site-v1.0.1.zip',
            'download_url' => 'https://update.yikaicms.com/packages/site-templates/yikai-auto-site-v1.0.1.zip',
            'hash' => 'sha256:' . hash('sha256', $bytes), 'size_bytes' => strlen($bytes),
        ];
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_sign(SiteTemplateMarket::canonical($item), $signature, $key, OPENSSL_ALGO_SHA256));
        $item['sig'] = base64_encode($signature);
        return [$item, openssl_pkey_get_details($key)['key']];
    }

    /** @return array<string,int|string|null> */
    private function downloadFailure(array $item, string $public, callable $transport, string $expectedCode = 'st_market_download'): array
    {
        $path = tempnam(sys_get_temp_dir(), 'yk-market-diag-');
        try {
            SiteTemplateMarket::download($item, $path, $public, $transport);
            self::fail('download should have failed');
        } catch (SiteTemplateMarketDownloadException $error) {
            self::assertSame($expectedCode, $error->getMessage());
            self::assertFileDoesNotExist($path);
            return $error->details();
        } finally { if (is_file($path)) unlink($path); }
    }

    public function testDownloadFailuresCarryStatusTransportKindAndByteCounts(): void
    {
        [$item, $public] = $this->signed('package');
        $forbidden = $this->downloadFailure($item, $public, static function (string $url, callable $accept, callable $write): array {
            $accept(6);
            $write('<html>');
            return ['status' => 403, 'error' => '', 'content_type' => 'text/html; charset=UTF-8', 'remote_ip' => '192.0.2.10'];
        });
        self::assertSame('http_status', $forbidden['reason']);
        self::assertSame(403, $forbidden['http_status']);
        self::assertSame(7, $forbidden['expected_bytes']);
        self::assertSame(6, $forbidden['content_length']);
        self::assertSame('text/html;charset=UTF-8', str_replace(' ', '', (string) $forbidden['content_type']));

        $timeout = $this->downloadFailure($item, $public, static function (string $url, callable $accept, callable $write): array {
            $write('pac');
            return ['status' => 200, 'error' => 'Operation timed out after 60000 milliseconds', 'errno' => 28];
        });
        self::assertSame(['transport', 'timeout', 28, 7, 3], [$timeout['reason'], $timeout['transport'], $timeout['errno'], $timeout['expected_bytes'], $timeout['received_bytes']]);

        $short = $this->downloadFailure($item, $public, static fn(string $u, callable $a, callable $write): array
            => ['status' => $write('pack') ? 200 : 0, 'error' => '']);
        self::assertSame(['short_body', 4], [$short['reason'], $short['received_bytes']]);

        $declared = $this->downloadFailure($item, $public, static fn(string $u, callable $accept): array
            => ['status' => 200, 'error' => $accept(9_000_000) ? '' : 'size']);
        self::assertSame(['size_header', 9_000_000, 'size'], [$declared['reason'], $declared['content_length'], $declared['transport']]);

        $overflow = $this->downloadFailure($item, $public, static fn(string $u, callable $a, callable $write): array
            => ['status' => 200, 'error' => $write('package+') === 0 ? 'Failure writing output to destination' : '', 'errno' => 23]);
        self::assertSame(['size_overflow', 'aborted'], [$overflow['reason'], $overflow['transport']]);

        $tampered = $this->downloadFailure($item, $public, static fn(string $u, callable $a, callable $write): array
            => ['status' => $write('tamper!') ? 200 : 0, 'error' => ''], 'st_market_hash');
        self::assertSame(['hash', 7], [$tampered['reason'], $tampered['received_bytes']]);

        // The raw cURL text can name the local CA bundle; only the kind and number are kept.
        foreach ([$forbidden, $timeout, $short, $declared, $overflow, $tampered] as $details) {
            self::assertStringNotContainsString('milliseconds', (string) json_encode($details));
            self::assertStringNotContainsString('destination', (string) json_encode($details));
        }
    }

    public function testTransportKindsAreCoarseAndStable(): void
    {
        self::assertSame('dns', SiteTemplateMarket::transportKind('x', 6));
        self::assertSame('connect', SiteTemplateMarket::transportKind('x', 7));
        self::assertSame('tls', SiteTemplateMarket::transportKind('x', 60));
        self::assertSame('tls', SiteTemplateMarket::transportKind('error setting certificate file: C:\\php\\cacert.pem', 77));
        self::assertSame('curl_999', SiteTemplateMarket::transportKind('x', 999));
        self::assertSame('connection', SiteTemplateMarket::transportKind('connection'));
        self::assertSame('other', SiteTemplateMarket::transportKind('D:\\secret\\path'));
    }

    public function testDownloadAndPreviewFailuresWriteDistinctSafeLogLines(): void
    {
        $lines = [];
        $logger = static function (string $line) use (&$lines): void { $lines[] = $line; };
        $item = ['slug' => 'yikai-auto', 'version' => '1.0.1'];

        $download = SiteTemplateMarketDiagnostics::failure('download', $item, new SiteTemplateMarketDownloadException('st_market_download', [
            'reason' => 'http_status', 'http_status' => 403, 'transport' => '', 'errno' => 0,
            'expected_bytes' => 8511418, 'received_bytes' => 162, 'content_length' => 162, 'content_type' => 'text/html', 'remote_ip' => '192.0.2.10', 'via' => 'curl',
        ]), $logger);
        self::assertSame('st_market_download', $download['message_key']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/D', $download['reference']);
        foreach (['stage=download', 'slug=yikai-auto', 'version=1.0.1', 'code=st_market_download', 'reason=http_status',
            'http_status=403', 'expected_bytes=8511418', 'received_bytes=162', 'ref=' . $download['reference']] as $needle) {
            self::assertStringContainsString($needle, $lines[0]);
        }

        $secret = 'SQLSTATE[HY000] [1045] Access denied for user root@localhost (using password: YES) in D:\\www\\site\\includes\\Database.php';
        $pdo = new PDOException($secret);
        $pdo->errorInfo = ['HY000', 1045, 'Access denied'];
        $preview = SiteTemplateMarketDiagnostics::failure('preview', $item, new RuntimeException('wrapped', 0, $pdo), $logger);
        self::assertSame('operation_failed', $preview['message_key'], 'an importer error must not be reported as an unfinished download');
        foreach (['stage=preview', 'code=unexpected', 'class=RuntimeException', 'cause=PDOException', 'sqlstate=HY000'] as $needle) {
            self::assertStringContainsString($needle, $lines[1]);
        }
        $coded = SiteTemplateMarketDiagnostics::failure('preview', $item, new RuntimeException('st_storage'), $logger);
        self::assertSame(['st_storage', 'st_storage'], [$coded['code'], $coded['message_key']]);
        self::assertStringContainsString('stage=preview', $lines[2]);

        self::assertCount(3, $lines);
        self::assertNotSame($lines[0], $lines[1]);
        foreach ($lines as $line) {
            self::assertStringNotContainsString('Access denied', $line);
            self::assertStringNotContainsString('password', $line);
            self::assertStringNotContainsString('D:\\', $line);
            self::assertStringNotContainsString('wrapped', $line);
            self::assertStringNotContainsString("\n", $line);
        }
    }

    public function testUnknownStageAndHostileFormValuesAreSanitised(): void
    {
        $lines = [];
        $result = SiteTemplateMarketDiagnostics::failure('bogus', ['slug' => "x\ny<script> /etc/passwd", 'version' => ['1']],
            new RuntimeException('Class "ZipArchive" not found'), static function (string $line) use (&$lines): void { $lines[] = $line; });
        self::assertSame('operation_failed', $result['message_key']);
        self::assertStringContainsString('stage=unknown', $lines[0]);
        self::assertStringContainsString('slug=xyscript/etc/passwd', $lines[0]);
        self::assertStringNotContainsString('ZipArchive" not found', $lines[0]);
        self::assertStringNotContainsString('version=', $lines[0]);
    }

    public function testMarketPageLogsEachStageAndNeverEchoesRawErrors(): void
    {
        $page = (string) file_get_contents(ROOT_PATH . '/admin/site_template_market.php');
        $positions = array_map(static fn(string $needle): int|false => strpos($page, $needle), [
            "\$stage = 'download';", 'SiteTemplateMarket::download($selected', "\$stage = 'verify';",
            'SiteTemplateMarket::verifyArchive($temporary, $selected)', "\$stage = 'preview';", '$service->prepare($temporary',
        ]);
        self::assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions, 'stage markers must precede the call they label');
        self::assertStringContainsString('SiteTemplateMarketDiagnostics::failure($stage', $page);
        self::assertStringNotContainsString('$error->getMessage()', $page);
        self::assertStringNotContainsString('getTraceAsString', $page);
    }
}
