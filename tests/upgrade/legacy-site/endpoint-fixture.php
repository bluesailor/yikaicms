<?php
/**
 * 隔离的更新服务器副本（真实 check.php 与签名代码），登记目标版本并用一次性测试密钥签名。
 * Copied unchanged from the v2.3.6 upgrade rehearsal harness (shared by every rehearsal since v2.3.2).
 *
 *   php endpoint-fixture.php <update-server-src> <fixture-dir> <releases-dir> <test-public-b64-file> <test-private.pem> <version>
 *
 * - 签名用一次性测试密钥：只改副本里的公钥常量与私钥文件，不碰正式密钥，不产生正式签名的新版本元数据。
 * - 版本目录取本机更新服务器当前的 releases.json / release-registry.json / update-routes.json（线上同步件），
 *   在副本里加新版本条目，用副本自己的 bin/sign-release.php 签名，再用 updateSignatureReleaseArtifactErrors 复核。
 * - 不复制客户授权数据；升级权限策略文件缺失＝闸门关闭（与线上旧客户端兼容口径相同）。
 */

declare(strict_types=1);

[$self, $src, $root, $releases, $pubFile, $privFile, $version] = $argv + array_fill(0, 7, '');
if (preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) throw new RuntimeException('version required');
foreach ([$src, $releases] as $dir) if (!is_dir($dir)) throw new RuntimeException('missing ' . $dir);
if (is_dir($root)) throw new RuntimeException('fixture exists');
$paths = [
    'api/update/check.php', 'api/update/_access.php', 'api/update/_channel.php', 'api/update/_routing.php',
    'api/update/_targeting.php', 'api/update/_signature.php', 'api/update/_runtime.php',
    'api/update/_installs.php', 'api/update/_install-domain.php', 'api/license/_licenses.php',
    'bin/sign-release.php', 'data/releases.json', 'data/release-registry.json', 'data/update-routes.json',
];
// 线上 check.php 另外引用的模块（大版本保护、分批升级、邮件、远程修复）：源目录里有就一并复制
foreach (['_major_guard.php', '_rollout.php', '_mail.php', '_repair.php', '_directive.php'] as $optional) {
    if (is_file($src . '/api/update/' . $optional)) $paths[] = 'api/update/' . $optional;
}
foreach ($paths as $path) {
    $target = $root . '/' . $path;
    if (!is_dir(dirname($target))) mkdir(dirname($target), 0700, true);
    if (!copy($src . '/' . $path, $target)) throw new RuntimeException('copy ' . $path);
}
$guard = "<?php http_response_code(403); exit; ?>\n";
file_put_contents($root . '/data/licenses.php', $guard . '{}');

// 测试密钥：副本公钥常量换成测试公钥；私钥文件格式与线上相同（首行 PHP 守卫 + PEM）
$public = trim((string) file_get_contents($pubFile));
$signature = (string) file_get_contents($root . '/api/update/_signature.php');
$patched = preg_replace("/const UPDATE_SIGNATURE_PUBKEY_B64 = '[A-Za-z0-9+\\/=]+';/", "const UPDATE_SIGNATURE_PUBKEY_B64 = '{$public}';", $signature, 1, $count);
if ($count !== 1) throw new RuntimeException('public key constant not found');
file_put_contents($root . '/api/update/_signature.php', $patched);
file_put_contents($root . '/data/license_rsa.php', "<?php exit; ?>\n" . file_get_contents($privFile));

// 新版本条目：完整包 + 增量包（取构建产物的 deltas-v<版本>.json），包复制到 packages/
mkdir($root . '/packages', 0700);
$full = 'yikaicms-v' . $version . '.zip';
copy($releases . '/' . $full, $root . '/packages/' . $full);
$manifest = json_decode('{' . file_get_contents($releases . '/deltas-v' . $version . '.json') . '}', true, 512, JSON_THROW_ON_ERROR);
$deltas = [];
foreach ($manifest['deltas'] as $delta) {
    copy($releases . '/' . $delta['package'], $root . '/packages/' . $delta['package']);
    $deltas[] = ['from' => $delta['from'], 'package' => $delta['package'], 'hash' => '', 'size' => $delta['size'], 'sig' => ''];
}
$catalogFile = $root . '/data/releases.json';
$catalog = json_decode((string) file_get_contents($catalogFile), true, 512, JSON_THROW_ON_ERROR);
$previous = $catalog['latest'];
array_unshift($catalog['releases'], [
    'version' => $version, 'channel' => 'stable', 'release_date' => gmdate('Y-m-d'), 'level' => 'feature', 'min_php' => '8.2',
    'size' => round(filesize($root . '/packages/' . $full) / 1048576, 2) . 'MB', 'package' => $full, 'hash' => '', 'sig' => '',
    'changelog' => 'v' . $version . ' local candidate (isolated rehearsal)', 'deltas' => $deltas,
]);
$catalog['latest'] = $version;
file_put_contents($catalogFile, json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
$registryFile = $root . '/data/release-registry.json';
$registry = json_decode((string) file_get_contents($registryFile), true, 512, JSON_THROW_ON_ERROR);
$registry['versions'][$version] = ['channel' => 'stable', 'registered_at' => gmdate('Y-m-d\TH:i:s\Z'), 'note' => 'isolated rehearsal'];
file_put_contents($registryFile, json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

$sign = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/sign-release.php') . ' ' . escapeshellarg($version) . ' 2>&1', $sign, $code);
if ($code !== 0) throw new RuntimeException('sign-release failed: ' . implode("\n", $sign));
require $root . '/api/update/_signature.php';
$catalog = json_decode((string) file_get_contents($catalogFile), true, 512, JSON_THROW_ON_ERROR);
$release = $catalog['releases'][0];
$errors = updateSignatureReleaseArtifactErrors($release, $root . '/packages');
echo json_encode([
    'previous_latest' => $previous, 'latest' => $catalog['latest'], 'signed' => count(array_filter($sign, static fn (string $l): bool => str_starts_with($l, 'signed:'))),
    'artifact_errors' => $errors, 'full_hash' => $release['hash'], 'delta_from' => array_column($release['deltas'], 'from'),
    'routes' => json_decode((string) file_get_contents($root . '/data/update-routes.json'), true),
    'api_files' => array_map(static fn (string $f): string => basename($f) . ' ' . substr((string) hash_file('sha256', $f), 0, 12), glob($root . '/api/update/*.php') ?: []),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
