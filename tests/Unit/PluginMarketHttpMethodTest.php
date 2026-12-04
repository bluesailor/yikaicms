<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/PluginMarketInstall.php';

/**
 * v2.3.5 regression: v2.3.4 set CURLOPT_POSTFIELDS => null for package downloads, which still
 * switches cURL to POST. The package host (down.yikai.cn, an OSS static origin) answers POST with
 * 405, so every market install/upgrade failed. Downloads must go out as GET; catalog requests that
 * carry the licence key and domain in the body must stay POST.
 *
 * The test talks to a real local HTTP server and records the request line it receives, so it checks
 * the method on the wire rather than the cURL options we think we set.
 */
final class PluginMarketHttpMethodTest extends TestCase
{
    /** @var resource|null */
    private $server = null;
    private string $dir = '';
    private string $base = '';

    protected function setUp(): void
    {
        if (!function_exists('curl_init')) {
            self::markTestSkipped('ext-curl is required for the wire-level method check');
        }
        $this->dir = sys_get_temp_dir() . '/yk-plugin-market-method-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0775, true);
        // Mimics the OSS package origin: static files refuse POST with 405, and every response
        // echoes what the server actually received.
        file_put_contents($this->dir . '/router.php', <<<'PHP'
<?php
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$seen = json_encode([
    'method' => $method,
    'path' => parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH),
    'query' => (string) ($_SERVER['QUERY_STRING'] ?? ''),
    'content_type' => (string) ($_SERVER['CONTENT_TYPE'] ?? ''),
    'body' => file_get_contents('php://input'),
]);
file_put_contents(__DIR__ . '/requests.log', $seen . "\n", FILE_APPEND | LOCK_EX);
if (str_ends_with((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '.zip') && $method !== 'GET') {
    http_response_code(405);
    echo 'Method Not Allowed';
    return true;
}
header('Content-Type: application/json');
echo $seen;
return true;
PHP);

        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) {
            self::markTestSkipped('Cannot reserve a local port: ' . $errstr);
        }
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($address, strrpos($address, ':') + 1);

        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $this->dir, $this->dir . '/router.php'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            $this->dir
        );
        if (!is_resource($process)) {
            self::markTestSkipped('Cannot start the PHP built-in server');
        }
        $this->server = $process;
        $this->base = 'http://127.0.0.1:' . $port;
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($socket)) {
                fclose($socket);
                return;
            }
            usleep(50_000);
        }
        self::fail('The local PHP server did not start on port ' . $port);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->server = null;
        foreach (['router.php', 'requests.log'] as $file) {
            @unlink($this->dir . '/' . $file);
        }
        @rmdir($this->dir);
    }

    public function testPackageDownloadIsSentAsGetWithoutBody(): void
    {
        $status = 0;
        $tooLarge = false;
        $body = PluginMarketInstall::httpGet($this->base . '/soft/yikaicms/plugins/seo-v1.3.3.zip', 5, $status, 1_048_576, $tooLarge);

        $requests = $this->requests();
        self::assertCount(1, $requests);
        self::assertSame('GET', $requests[0]['method'], 'Package downloads must not be sent as POST (the OSS origin answers 405)');
        self::assertSame('', $requests[0]['body']);
        self::assertSame('', $requests[0]['content_type']);
        self::assertSame(200, $status);
        self::assertFalse($tooLarge);
        self::assertIsString($body);
    }

    public function testCatalogRequestWithCredentialsStaysPost(): void
    {
        $status = 0;
        $tooLarge = false;
        $form = 'key=YK-TEST-KEY&domain=example.test';
        $body = PluginMarketInstall::httpGet($this->base . '/api/plugins/list.php?protocol_version=2', 5, $status, 0, $tooLarge, $form);

        $requests = $this->requests();
        self::assertCount(1, $requests);
        self::assertSame('POST', $requests[0]['method']);
        self::assertSame($form, $requests[0]['body'], 'Credentials travel in the body');
        self::assertSame('application/x-www-form-urlencoded', $requests[0]['content_type']);
        self::assertStringNotContainsString('YK-TEST-KEY', $requests[0]['query'], 'Credentials must not appear in the URL');
        self::assertSame(200, $status);
        self::assertIsString($body);
    }

    /**
     * The installer's default transport is what install() and catalog() actually call:
     * catalog() passes the credential body (4 args), install() downloads with 3 args.
     */
    public function testInstallerDefaultTransportUsesGetForDownloadsAndPostForCatalog(): void
    {
        $installer = new PluginMarketInstall($this->dir);
        $transport = (new ReflectionProperty(PluginMarketInstall::class, 'httpGet'))->getValue($installer);
        self::assertInstanceOf(Closure::class, $transport);

        $download = $transport($this->base . '/soft/yikaicms/plugins/shop-v0.8.3.zip', 5, 1_048_576);
        $catalog = $transport($this->base . '/api/plugins/list.php', 5, 0, 'key=&domain=example.test');

        self::assertSame(200, $download['status'], 'A POST here would be refused with 405 like on down.yikai.cn');
        self::assertIsString($download['body']);
        self::assertSame(200, $catalog['status']);
        self::assertSame(['GET', 'POST'], array_column($this->requests(), 'method'));
    }

    public function testSourceDoesNotSetPostFieldsForBodylessRequests(): void
    {
        // Static guard for the exact v2.3.4 shape: any CURLOPT_POSTFIELDS assignment that can be
        // null/empty turns the request into POST, so it may only appear inside the non-empty branch.
        $source = (string) file_get_contents(ROOT_PATH . '/includes/PluginMarketInstall.php');
        self::assertDoesNotMatchRegularExpression('/CURLOPT_POSTFIELDS\s*=>\s*[^,\]]*\?\s*[^:]+:\s*null/', $source);
        self::assertDoesNotMatchRegularExpression('/CURLOPT_POST\s*=>\s*\$postBody\s*!==/', $source);
    }

    /** @return list<array{method:string,path:string,query:string,content_type:string,body:string}> */
    private function requests(): array
    {
        $log = @file_get_contents($this->dir . '/requests.log');
        if (!is_string($log) || $log === '') {
            return [];
        }
        $rows = [];
        foreach (preg_split('/\R/', trim($log)) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        return $rows;
    }
}
