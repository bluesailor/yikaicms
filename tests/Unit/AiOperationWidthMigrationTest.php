<?php

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use Yikai\Tests\TestCase;

require_once ROOT_PATH . '/includes/Migrator.php';
require_once ROOT_PATH . '/includes/ai-access/AiPageContentRules.php';
require_once ROOT_PATH . '/includes/ai-access/AiProductContentRules.php';

/**
 * 2.4.x：ai_proposal_items.operation 与 ai_change_log.operation 在 MySQL 上曾是 varchar(10)，
 * 写入 product_update（14 字符）时严格模式报 1406，外部 AI 的产品文案提案与应用全部失败。
 * MySQL 上的真实加宽在本地 MySQL 5.7 沙箱验证；这里守住安装 SQL、迁移宽度与 SQLite 行为。
 */
final class AiOperationWidthMigrationTest extends TestCase
{
    private const ID = '20261219_ai_operation_width';

    protected function schemaSql(): array
    {
        return [
            "CREATE TABLE ai_proposal_items (id INTEGER PRIMARY KEY AUTOINCREMENT, operation TEXT NOT NULL)",
            "CREATE TABLE ai_change_log (id INTEGER PRIMARY KEY AUTOINCREMENT, operation TEXT NOT NULL DEFAULT '')",
        ];
    }

    /** 写进这两列的全部操作名：文章 create/update、单页、产品、后台 AI 助手 ability。 */
    private static function operationNames(): array
    {
        return ['create', 'update', \AiPageContentRules::OPERATION, \AiProductContentRules::OPERATION, 'ability'];
    }

    /** 经 Migrator::loadAll()（后台与命令行共用的加载入口）取到的本条迁移 */
    private static function loaded(): array
    {
        foreach (\Migrator::loadAll() as $migration) {
            if ($migration['id'] === self::ID) return $migration;
        }
        self::fail(self::ID . ' not loaded by Migrator::loadAll()');
    }

    private static function longestOperation(): int
    {
        return max(array_map('strlen', self::operationNames()));
    }

    /** install/sql/mysql.sql 里某表 operation 列的声明长度 */
    private static function mysqlInstallWidth(string $table): int
    {
        $sql = (string) file_get_contents(ROOT_PATH . '/install/sql/mysql.sql');
        self::assertSame(1, preg_match('/CREATE TABLE `yikai_' . $table . '` \((.*?)\n\)/s', $sql, $block), $table);
        self::assertSame(1, preg_match('/^\s*`operation` varchar\((\d+)\)/m', $block[1], $m), $table . '.operation');
        return (int) $m[1];
    }

    /** 新增一类提案（新的 OPERATION 常量）却没加进上面的清单时，这里先红，宽度检查才不会漏掉它。 */
    public function testOperationListCoversEveryProposalKind(): void
    {
        $found = [];
        foreach (glob(ROOT_PATH . '/includes/ai-access/*.php') ?: [] as $file) {
            preg_match_all("/const OPERATION = '([^']+)'/", (string) file_get_contents($file), $m);
            array_push($found, ...$m[1]);
        }
        self::assertNotSame([], $found);
        foreach ($found as $operation) {
            self::assertContains($operation, self::operationNames(), $operation);
        }
    }

    public function testMysqlInstallSqlFitsEveryOperationName(): void
    {
        self::assertSame(14, strlen(\AiProductContentRules::OPERATION));
        foreach (['ai_proposal_items', 'ai_change_log'] as $table) {
            self::assertGreaterThanOrEqual(self::longestOperation(), self::mysqlInstallWidth($table), $table);
        }
    }

    public function testMigrationWidensToTheInstallWidthAndIsLoaded(): void
    {
        $source = (string) file_get_contents(ROOT_PATH . '/migrations/' . self::ID . '.php');
        self::assertSame(1, preg_match('/\$aiOperationWidth = (\d+);/', $source, $m));
        self::assertGreaterThanOrEqual(self::longestOperation(), (int) $m[1]);
        foreach (['ai_proposal_items', 'ai_change_log'] as $table) {
            self::assertSame((int) $m[1], self::mysqlInstallWidth($table), '迁移与全新安装的宽度一致：' . $table);
        }
        // 只加宽：比较的是当前长度小于目标才改，不对更宽的列执行 MODIFY
        self::assertStringContainsString("< \$aiOperationWidth", $source);
        self::assertSame(self::ID . '.php', self::loaded()['_file']);
    }

    public function testSqliteSiteNeedsNoChangeAndKeepsRows(): void
    {
        db()->insert('ai_proposal_items', ['operation' => 'product_update']);
        db()->insert('ai_change_log', ['operation' => 'page_edit']);
        $migration = self::loaded();
        self::assertTrue(\Migrator::isApplied($migration));
        self::assertSame(['ok' => true, 'message' => '无需改动', 'ran_sqls' => 0], \Migrator::runOne($migration));
        self::assertSame(['product_update'], array_column(db()->fetchAll('SELECT operation FROM ai_proposal_items'), 'operation'));
        self::assertSame(['page_edit'], array_column(db()->fetchAll('SELECT operation FROM ai_change_log'), 'operation'));
    }
}
