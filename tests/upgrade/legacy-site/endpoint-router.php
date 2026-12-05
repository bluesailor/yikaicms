<?php
/**
 * 隔离更新端点的路由（php -S 用）：/api/update/check.php 走真实代码并按 HTTPS 处理；/packages/* 支持 Range（与线上静态文件服务一致，
 * 客户端按 1MB 分块续传）。其余一律 404。每次请求记一行到 ENDPOINT_LOG。
 */

declare(strict_types=1);

$root = (string) getenv('ENDPOINT_ROOT');
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$log = static function (int $status, string $extra = '') use ($path): void {
    $file = (string) getenv('ENDPOINT_LOG');
    if ($file !== '') file_put_contents($file, json_encode(['t' => time(), 'host' => $_SERVER['HTTP_HOST'] ?? '', 'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'path' => $path, 'query' => $_SERVER['QUERY_STRING'] ?? '', 'range' => $_SERVER['HTTP_RANGE'] ?? '', 'status' => $status, 'extra' => $extra]) . "\n", FILE_APPEND);
};

if ($path === '/api/update/check.php') {
    $_SERVER['HTTPS'] = 'on';
    $log(200);
    require $root . '/api/update/check.php';
    return true;
}
if (preg_match('#^/packages/([A-Za-z0-9._-]+\.zip)$#', $path, $m) === 1 && is_file($root . '/packages/' . $m[1])) {
    $file = $root . '/packages/' . $m[1];
    $size = filesize($file);
    header('Accept-Ranges: bytes');
    header('Content-Type: application/zip');
    $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
    if (preg_match('/^bytes=(\d+)-(\d*)$/', $range, $r) === 1) {
        $from = (int) $r[1];
        $to = $r[2] === '' ? $size - 1 : min((int) $r[2], $size - 1);
        if ($from > $to || $from >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */{$size}");
            $log(416, $range);
            return true;
        }
        http_response_code(206);
        header("Content-Range: bytes {$from}-{$to}/{$size}");
        header('Content-Length: ' . ($to - $from + 1));
        $log(206, $range);
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') return true;
        $fh = fopen($file, 'rb');
        fseek($fh, $from);
        echo fread($fh, $to - $from + 1);
        fclose($fh);
        return true;
    }
    header('Content-Length: ' . $size);
    $log(200, 'full');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') readfile($file);
    return true;
}
http_response_code(404);
$log(404);
return true;
