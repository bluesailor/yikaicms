<?php
/**
 * 子目录部署的后台跳转：后台 redirect() / Location 只传站内路径，由 BasePath::prefixLocationHeader 统一补一次挂载点；
 * 先套 BasePath::url() 就会补两次（/sub/sub/…，打开是 404）。静态约束见 MarketBuiltInPluginsTest（不许 redirect(BasePath::url(…))），
 * 这里在真实的子目录站上看实际发出的 Location。
 *
 * 现在覆盖（2.4.0 执行单第 07 项）：翻译任务「打开译文」进产品分类列表 ?review=<编号>（没带语言）→ 302 到该分类自己的语言。
 *
 * 用法（与 subdir-link-audit.js 同一套子目录夹具）：
 *   1. 站点工作树放在 <父目录>/sub，SMOKE_SITE_URL=http://127.0.0.1:8791/sub php tests/smoke/setup.php
 *   2. php -S 127.0.0.1:8791 tests/smoke/subdir-router.php
 *   3. php tests/smoke/subdir_admin_redirects.php http://127.0.0.1:8791/sub
 *   用完 php tests/smoke/setup.php --restore
 * 对根目录站也能跑（地址不带子目录），此时期望的 Location 不带前缀。用例自己插入两条分类，跑完删除。
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$site = rtrim((string) ($argv[1] ?? ''), '/');
$parts = parse_url($site);
if (!is_array($parts) || ($parts['host'] ?? '') !== '127.0.0.1' || !isset($parts['port'])) {
    fwrite(STDERR, "用法：php tests/smoke/subdir_admin_redirects.php http://127.0.0.1:<端口>[/子目录]\n");
    exit(2);
}
$origin = 'http://127.0.0.1:' . (int) $parts['port'];
$basePath = rtrim((string) ($parts['path'] ?? ''), '/');

define('ROOT_PATH', dirname(__DIR__, 2));
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/models/autoload.php';
// 只对冒烟装机的站（setup.php 写的 SITE_URL）动手：与命令行给的地址同一个
if (rtrim((string) SITE_URL, '/') !== $site) {
    fwrite(STDERR, '❌ 站点地址与冒烟站不一致：' . SITE_URL . "\n");
    exit(2);
}

$jar = sys_get_temp_dir() . '/smoke_subdir_redirects_' . getmypid() . '.txt';
$request = static function (string $url, array $post = []) use ($jar): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30] + ($post !== [] ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)] : []));
    $raw = (string) curl_exec($ch);
    $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $location = preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $size), $m) === 1 ? $m[1] : '';
    return ['code' => $code, 'location' => $location, 'body' => substr($raw, $size)];
};
$failed = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ✓ ' : '  ✗ ') . $label . ($ok || $detail === '' ? '' : "\n      " . $detail) . "\n";
    if (!$ok) $failed++;
};

$created = [];
try {
    $login = $request($site . '/admin/login.php');
    if (preg_match('/name="csrf-token"\s+content="([a-f0-9]+)"/', $login['body'], $m) !== 1
        && preg_match('/name="_token"[^>]*value="([a-f0-9]+)"/', $login['body'], $m) !== 1) {
        fwrite(STDERR, "❌ 拿不到登录 CSRF token（HTTP {$login['code']}）\n");
        exit(2);
    }
    $signedIn = $request($site . '/admin/login.php', ['username' => 'admin', 'password' => 'smoke@Test123', '_token' => $m[1]]);
    if ($signedIn['code'] !== 302) {
        fwrite(STDERR, "❌ 登录失败（HTTP {$signedIn['code']}）\n");
        exit(2);
    }

    $tag = bin2hex(random_bytes(4));
    $src = (int) productCategoryModel()->create(['name' => '子目录跳转分类-' . $tag, 'slug' => 'subdir-redirect-' . $tag, 'lang' => 'zh-CN', 'status' => 1, 'created_at' => time()]);
    $created[] = $src;
    db()->execute('UPDATE ' . DB_PREFIX . 'product_categories SET translation_group_id = id WHERE id = ?', [$src]);
    $en = (int) productCategoryModel()->create(['name' => 'Subdir redirect category ' . $tag, 'slug' => 'en-subdir-redirect-' . $tag, 'lang' => 'en',
        'translation_group_id' => $src, 'status' => 0, 'created_at' => time()]);
    $created[] = $en;

    $expected = $basePath . '/admin/product_category.php?' . http_build_query(['lang' => 'en', 'review' => $en]);
    $hop = $request($site . '/admin/product_category.php?review=' . $en);
    $check($hop['code'] === 302 && $hop['location'] === $expected,
        "产品分类 ?review= 跳到分类自己的语言，挂载点只补一次（{$expected}）", "HTTP {$hop['code']} Location: {$hop['location']}");
    if ($hop['location'] !== '') {
        $landed = $request(str_starts_with($hop['location'], '/') ? $origin . $hop['location'] : $hop['location']);
        $check($landed['code'] === 200, '跳转目标可以打开', "HTTP {$landed['code']} Location: {$landed['location']}");
    }
    $direct = $request($site . '/admin/product_category.php?' . http_build_query(['lang' => 'en', 'review' => $en]));
    $check($direct['code'] === 200 && $direct['location'] === '', '已带语言的地址不再跳转', "HTTP {$direct['code']} Location: {$direct['location']}");
} finally {
    foreach ($created as $id) db()->execute('DELETE FROM ' . DB_PREFIX . 'product_categories WHERE id = ?', [$id]);
    @unlink($jar);
}
echo $failed === 0 ? "✓ 子目录后台跳转通过\n" : "✗ 子目录后台跳转 {$failed} 项失败\n";
exit($failed === 0 ? 0 : 1);
