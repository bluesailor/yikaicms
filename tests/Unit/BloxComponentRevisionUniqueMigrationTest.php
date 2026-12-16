<?php
/** 2.4.x 迁移：组件修订 (component_uuid, version) 唯一——先清同号重复（留 id 最大的一份），再加唯一索引。 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use PDOException;
use Yikai\Tests\TestCase;

final class BloxComponentRevisionUniqueMigrationTest extends TestCase
{
    protected function schemaSql(): array
    {
        $table = DB_PREFIX . 'blox_component_revisions';
        return [
            "CREATE TABLE \"{$table}\" (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                component_uuid TEXT NOT NULL,
                version INTEGER NOT NULL DEFAULT 0,
                snapshot TEXT NOT NULL,
                admin_id INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL DEFAULT 0
            )",
            "CREATE INDEX \"idx_blox_component_rev_{$table}\" ON \"{$table}\" (\"component_uuid\", \"version\")",
        ];
    }

    /** @return array<string,mixed> */
    private function migration(): array
    {
        return require ROOT_PATH . '/migrations/20261212_blox_component_revision_unique.php';
    }

    private function revision(string $uuid, int $version, string $snapshot, int $admin): void
    {
        db()->insert('blox_component_revisions', [
            'component_uuid' => $uuid, 'version' => $version, 'snapshot' => $snapshot, 'admin_id' => $admin, 'created_at' => 1,
        ]);
    }

    public function testDuplicateVersionsKeepTheNewestRowAndTheIndexThenRefusesNewDuplicates(): void
    {
        $this->revision('cmp_aaaaaaaaaaaaaaaa', 1, 'a1', 1);
        $this->revision('cmp_aaaaaaaaaaaaaaaa', 2, 'a2-first', 101);   // 并发发布留下的同号一对
        $this->revision('cmp_aaaaaaaaaaaaaaaa', 2, 'a2-second', 102);
        $this->revision('cmp_bbbbbbbbbbbbbbbb', 2, 'b2', 1);           // 别的组件同号不算重复
        $migration = $this->migration();
        self::assertFalse(($migration['check'])());

        self::assertSame('已清理 1 份同号重复修订并加唯一索引', ($migration['php'])());
        self::assertTrue(($migration['check'])());
        self::assertSame(
            [['cmp_aaaaaaaaaaaaaaaa', 1, 'a1'], ['cmp_aaaaaaaaaaaaaaaa', 2, 'a2-second'], ['cmp_bbbbbbbbbbbbbbbb', 2, 'b2']],
            array_map(
                static fn (array $r): array => [(string) $r['component_uuid'], (int) $r['version'], (string) $r['snapshot']],
                db()->fetchAll('SELECT component_uuid, version, snapshot FROM ' . DB_PREFIX . 'blox_component_revisions ORDER BY component_uuid, version')
            ),
            '每组留 id 最大的一份：固定在 v2 的页面原本显示的就是它'
        );
        self::assertFalse(db()->fetchColumn(
            "SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = ?",
            ['idx_blox_component_rev_' . DB_PREFIX . 'blox_component_revisions']
        ), '旧普通索引被唯一索引取代');

        try {
            $this->revision('cmp_aaaaaaaaaaaaaaaa', 2, 'again', 1);
            self::fail('同一组件同一版本号不能再写第二份修订');
        } catch (PDOException $e) {
            self::assertStringContainsString('UNIQUE', $e->getMessage());
        }

        self::assertSame('唯一索引已存在', ($this->migration()['php'])(), '重复执行安全');
    }
}
