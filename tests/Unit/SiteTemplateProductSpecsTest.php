<?php
/**
 * 整站模板里的结构化产品参数（2.3.4 core_data.product_specs）：导出 → 全新安装 → 导入的往返、
 * 2.3.2 格式包照常导入、覆盖导入清空被替换目录的参数、坏摘要 / 不支持的契约版本 / 无效引用在写入前拒绝、
 * 导入中途失败时目录与参数一起回滚。完整流程在独立进程里跑（tests/fixtures/site-template-specs-probe.php，SQLite；
 * 设 SITE_TEMPLATE_MYSQL=1 可对一次性 MySQL 库跑同一脚本）。
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/SiteTemplateArchive.php';

final class SiteTemplateProductSpecsTest extends TestCase
{
    public function testRoundTripRejectionsAndRollbackInAFreshProcess(): void
    {
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT_PATH . '/tests/fixtures/site-template-specs-probe.php'));
        $result = json_decode(trim($output), true);
        self::assertIsArray($result, $output);
        self::assertTrue($result['passed'], ($result['error'] ?? '') . "\n" . implode("\n", $result['checks'] ?? []));
        self::assertGreaterThanOrEqual(40, count($result['checks']));
    }

    public function testFormatVersionsAndChecksumContract(): void
    {
        self::assertSame([1, 2, 3], SiteTemplateArchive::SUPPORTED_VERSIONS);
        $payload = ['values' => [], 'definitions' => [['labels' => ['zh-CN' => '材质', 'en' => 'Material'], 'code' => 'material']]];
        $reordered = ['definitions' => [['code' => 'material', 'labels' => ['en' => 'Material', 'zh-CN' => '材质']]], 'values' => []];
        self::assertSame(SiteTemplateProductSpecs::checksum($payload), SiteTemplateProductSpecs::checksum($reordered), 'object key order does not matter');
        self::assertSame(SiteTemplateProductSpecs::checksum(['a' => []]), SiteTemplateProductSpecs::checksum(json_decode('{"a":{}}', true)), '{} and [] hash alike');
        self::assertNotSame(SiteTemplateProductSpecs::checksum(['values' => [1, 2]]), SiteTemplateProductSpecs::checksum(['values' => [2, 1]]), 'list order matters');
        self::assertNull(SiteTemplateProductSpecs::validate(['version' => 1]), 'packages without core_data carry no specs');
        self::assertNull(SiteTemplateProductSpecs::validate(['version' => 2]));
    }
}
