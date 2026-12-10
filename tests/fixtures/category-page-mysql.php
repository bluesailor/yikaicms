<?php
/**
 * 旧产品分类翻译页（admin/setting_product_cat_translate.php）的一次「保存」，由 category-translation-mysql.php 起子进程调用。
 * 只在一次性的 MySQL 站点里用。一个只在内存里的会话处理器交出已登录超级管理员的会话与 CSRF 令牌，然后原样 require 页面：
 * 页面自己定义 ROOT_PATH、读配置、做登录、CSRF 与权限检查，输出就是它的 JSON 响应。
 *
 *   php tests/fixtures/category-page-mysql.php <job.json>
 *   job: {admin_id, token, lang, names: {源分类编号: 新名称}, started}
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__, 2);
if (!str_starts_with(basename($root), 'yikai-e2e-') || !is_file($root . '/storage/product-mysql-baseline.json')) {
    throw new RuntimeException('Disposable MySQL site required');
}
$job = json_decode((string) file_get_contents((string) ($argv[1] ?? '')), true, 512, JSON_THROW_ON_ERROR);

final class CategoryPageSession implements SessionHandlerInterface
{
    public function __construct(private string $data)
    {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        return $this->data;
    }

    public function write(string $id, string $data): bool
    {
        return true;
    }

    public function destroy(string $id): bool
    {
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        return 0;
    }
}

$encoded = '';
foreach (['admin_id' => (int) $job['admin_id'], 'csrf_token' => (string) $job['token'], '_last_activity' => time()] as $key => $value) {
    $encoded .= $key . '|' . serialize($value);
}
ini_set('session.serialize_handler', 'php');
session_set_save_handler(new CategoryPageSession($encoded), true);

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['SCRIPT_NAME'] = '/admin/setting_product_cat_translate.php';
$_GET = ['lang' => (string) $job['lang']];
$_POST = ['action' => 'save', '_token' => (string) $job['token'], 'name' => array_map('strval', (array) $job['names'])];
file_put_contents((string) $job['started'], (string) getmypid());
chdir($root . '/admin');
require $root . '/admin/setting_product_cat_translate.php';
