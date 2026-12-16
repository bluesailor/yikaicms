<?php
/**
 * 产品详情模板的发布历史与恢复（2.4.x 执行单第 11 项）：A → B → 把 A 恢复到草稿（线上仍是 B）→ 再发布（线上是 A），
 * 升级前发布的模板补存上一版、相同内容不重复记、只留最近 10 条、各模板（各语言）的历史互不相干、导出包里没有历史。
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use BloxTemplateImporter;
use DetailTemplateHistory;
use Yikai\Tests\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';
require_once ROOT_PATH . '/includes/models/BloxTemplateModel.php';

final class DetailTemplateHistoryTest extends TestCase
{
    protected function schemaSql(): array
    {
        return [
            "CREATE TABLE blox_templates (
                id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL, name TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'user',
                source_ref TEXT NOT NULL DEFAULT '', schema_version INTEGER NOT NULL DEFAULT 1, draft_data TEXT NOT NULL,
                published_data TEXT, requirements TEXT, metadata TEXT, conditions TEXT, thumbnail TEXT NOT NULL DEFAULT '',
                status INTEGER NOT NULL DEFAULT 0, admin_id INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL DEFAULT 0,
                updated_at INTEGER NOT NULL DEFAULT 0, published_at INTEGER NOT NULL DEFAULT 0
            )",
            "CREATE TABLE content_revisions (
                id INTEGER PRIMARY KEY AUTOINCREMENT, target_type TEXT NOT NULL, target_id INTEGER NOT NULL, lang TEXT NOT NULL DEFAULT '',
                snapshot TEXT, summary TEXT NOT NULL DEFAULT '', admin_id INTEGER NOT NULL DEFAULT 0, admin_name TEXT NOT NULL DEFAULT '',
                created_at INTEGER NOT NULL DEFAULT 0
            )",
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['admin_id'] = 7;
        $_SESSION['admin_username'] = 'editor';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['admin_id'], $_SESSION['admin_username']);
        parent::tearDown();
    }

    private function document(string $heading, string $lang = 'zh-CN', string $source = 'custom'): string
    {
        return (string) json_encode([
            'schema' => 1,
            'settings' => ['detail_template' => [
                'content_type' => 'product', 'lang' => $lang, 'source' => $source, 'priority' => 0,
                'include' => [['kind' => 'all']], 'exclude' => [],
            ]],
            'sections' => [[
                'id' => 's1', 'type' => 'section', 'settings' => [],
                'columns' => [['id' => 'c1', 'elements' => [['id' => 'e1', 'type' => 'heading', 'data' => ['text' => $heading, 'level' => 'h2']]]]],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function template(string $document, string $type = 'product-detail'): int
    {
        return bloxTemplateModel()->createDraft($type, '轴承详情', $document);
    }

    private function publish(int $id, string $document): void
    {
        bloxTemplateModel()->updateDraft($id, $document, []);
        bloxTemplateModel()->publishDraft($id);
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        return (array) bloxTemplateModel()->findForExport($id);
    }

    /** @return list<array{0:bool,1:bool}> 每条记录的 [线上, 草稿] 标记，新的在前 */
    private function marks(int $id): array
    {
        return array_map(static fn (array $entry): array => [$entry['current'], $entry['draft']], DetailTemplateHistory::entries($this->row($id)));
    }

    public function testPublishAThenBRestoreAToDraftKeepsBLiveUntilRepublished(): void
    {
        $a = $this->document('版本 A');
        $b = $this->document('版本 B');
        $id = $this->template($a);
        bloxTemplateModel()->publishDraft($id);
        $this->publish($id, $b);

        $entries = DetailTemplateHistory::entries($this->row($id));
        self::assertCount(2, $entries);
        self::assertSame([[true, true], [false, false]], $this->marks($id), '新的在前：B 是线上也是草稿');
        self::assertSame('editor', $entries[0]['admin_name']);
        self::assertSame('zh-CN', $entries[0]['lang']);
        self::assertSame($a, DetailTemplateHistory::snapshot($id, $entries[1]['id']), '快照与当时发布的逐字节相同');

        // 恢复 A：只写草稿
        bloxTemplateModel()->updateDraft($id, (string) DetailTemplateHistory::snapshot($id, $entries[1]['id']), [], $b);
        $row = $this->row($id);
        self::assertSame($a, $row['draft_data']);
        self::assertSame($b, $row['published_data'], '恢复期间线上仍是 B');
        self::assertSame([[true, false], [false, true]], $this->marks($id));
        self::assertCount(2, DetailTemplateHistory::entries($row), '恢复到草稿不算一次发布');

        // 再发布：线上回到 A，历史多一条
        bloxTemplateModel()->publishDraft($id);
        $row = $this->row($id);
        self::assertSame($a, $row['published_data']);
        self::assertSame([[true, true], [false, false], [false, false]], $this->marks($id), 'A、B、A 三次发布都在；两条 A 内容相同，只标最新的一条');
    }

    public function testATemplatePublishedBeforeHistoryExistedKeepsItsOutgoingVersion(): void
    {
        $old = $this->document('升级前发布的版本');
        $id = $this->template($old);
        db()->execute('UPDATE blox_templates SET published_data = draft_data, status = 1, published_at = 1700000000 WHERE id = ?', [$id]);
        self::assertSame([], DetailTemplateHistory::entries($this->row($id)));

        $this->publish($id, $this->document('升级后的新版本'));
        $entries = DetailTemplateHistory::entries($this->row($id));
        self::assertCount(2, $entries);
        self::assertSame($old, DetailTemplateHistory::snapshot($id, $entries[1]['id']), '被替换掉的线上版本补存了一条');
        self::assertSame(1700000000, $entries[1]['created_at'], '时间是它当初发布的时间');
        self::assertSame('', $entries[1]['admin_name']);
    }

    public function testRepublishingTheSameContentAddsNothingAndOnlyTheLatestTenAreKept(): void
    {
        $id = $this->template($this->document('第 1 版'));
        bloxTemplateModel()->publishDraft($id);
        bloxTemplateModel()->publishDraft($id);
        self::assertCount(1, DetailTemplateHistory::entries($this->row($id)));

        for ($version = 2; $version <= 13; $version++) {
            $this->publish($id, $this->document("第 {$version} 版"));
        }
        $entries = DetailTemplateHistory::entries($this->row($id));
        self::assertCount(DetailTemplateHistory::KEEP, $entries);
        self::assertSame(DetailTemplateHistory::KEEP, (int) db()->fetchColumn(
            "SELECT COUNT(*) FROM content_revisions WHERE target_type = 'detail_template' AND target_id = ?",
            [$id]
        ));
        self::assertSame($this->document('第 13 版'), DetailTemplateHistory::snapshot($id, $entries[0]['id']));
        self::assertSame($this->document('第 4 版'), DetailTemplateHistory::snapshot($id, $entries[9]['id']));
    }

    public function testEachLanguageTemplateHasItsOwnHistory(): void
    {
        $zh = $this->template($this->document('中文 A'));
        $ja = $this->template($this->document('日本語 A', 'ja'));
        bloxTemplateModel()->publishDraft($zh);
        bloxTemplateModel()->publishDraft($ja);
        $this->publish($zh, $this->document('中文 B'));
        $jaBefore = $this->row($ja);

        $zhEntries = DetailTemplateHistory::entries($this->row($zh));
        $jaEntries = DetailTemplateHistory::entries($jaBefore);
        self::assertCount(2, $zhEntries);
        self::assertCount(1, $jaEntries);
        self::assertSame('ja', $jaEntries[0]['lang']);
        self::assertNull(DetailTemplateHistory::snapshot($ja, $zhEntries[1]['id']), '拿中文模板的记录恢复日文模板：不存在');

        bloxTemplateModel()->updateDraft($zh, (string) DetailTemplateHistory::snapshot($zh, $zhEntries[1]['id']), []);
        bloxTemplateModel()->publishDraft($zh);
        self::assertSame($jaBefore, $this->row($ja), '中文模板恢复并再发布，日文模板的草稿与线上都没动');
        self::assertCount(1, DetailTemplateHistory::entries($this->row($ja)));

        DetailTemplateHistory::forget($zh);
        self::assertSame([], DetailTemplateHistory::entries($this->row($zh)));
        self::assertCount(1, DetailTemplateHistory::entries($this->row($ja)), '删一份模板的历史不碰别的模板');
    }

    public function testSwitchingTheOutputSourceIsRecordedAndOtherTemplateTypesAreNot(): void
    {
        $id = $this->template($this->document('自定义布局'));
        bloxTemplateModel()->publishDraft($id);
        $published = (string) $this->row($id)['published_data'];
        bloxTemplateModel()->switchProductSource($id, 'native', hash('sha256', $published));
        $row = $this->row($id);
        self::assertNotSame($published, $row['published_data']);
        self::assertSame([[true, true], [false, false]], $this->marks($id), '切换输出源后的线上文档也有一条');

        $section = $this->template($this->document('普通区块'), 'section');
        bloxTemplateModel()->publishDraft($section);
        self::assertSame(0, (int) db()->fetchColumn('SELECT COUNT(*) FROM content_revisions WHERE target_id = ?', [$section]), '首期只做产品详情模板');
        self::assertSame([], DetailTemplateHistory::entries($this->row($section)));
    }

    public function testExportPackagesCarryNoHistoryAndAnImportedPackageStartsItsOwn(): void
    {
        $id = $this->template($this->document('导出前的版本'));
        bloxTemplateModel()->publishDraft($id);
        $before = BloxTemplateImporter::exportJson($this->row($id));
        $this->publish($id, $this->document('第二次发布'));
        $this->publish($id, $this->document('导出前的版本'));
        self::assertCount(3, DetailTemplateHistory::entries($this->row($id)));
        $after = BloxTemplateImporter::exportJson($this->row($id));
        self::assertSame(
            json_decode($before, true)['document'],
            json_decode($after, true)['document'],
            '同一份文档导出的内容不因历史而变'
        );
        self::assertStringNotContainsString('第二次发布', $after, '导出包里没有历史');

        // 用没有历史时导出的包建一份新模板：发布后从自己的第一条记起
        $prepared = BloxTemplateImporter::prepare($before);
        $imported = bloxTemplateModel()->createDraft($prepared['type'], $prepared['name'], $prepared['draft_json'], 'import');
        self::assertSame([], DetailTemplateHistory::entries($this->row($imported)));
        bloxTemplateModel()->publishDraft($imported);
        self::assertSame([[true, true]], $this->marks($imported));
        self::assertCount(3, DetailTemplateHistory::entries($this->row($id)));
    }
}
