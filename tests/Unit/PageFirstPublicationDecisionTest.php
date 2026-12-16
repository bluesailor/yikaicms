<?php
/**
 * 2.4.x：凡是对单页可见性的明确决定都清掉「等待首次发布」标记（PagePublication::decide）。
 * 这里覆盖浏览器测试不方便造的两类：
 *   - 译文中心批量发布审过的单页译文，走默认发布动作（不注入 publisher）；
 *   - decide() 的写入失败时整体回滚、标记保留；已有事务时并入、不自行提交。
 * 栏目管理与单页列表的真实请求在 tests/e2e/page-first-publication.spec.js。
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use PagePublication;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RuntimeException;
use TranslationState;
use Yikai\Tests\TestCase;

#[RunTestsInSeparateProcesses]
final class PageFirstPublicationDecisionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // getMeta / setMeta / delMeta 的替身走真实 MetaModel + 内存 SQLite（每个用例独立进程，不影响别的测试）
        require_once __DIR__ . '/../fixtures/ext-fields-stubs.php';
        require_once ROOT_PATH . '/includes/PagePublication.php';
        require_once ROOT_PATH . '/includes/TranslationPublish.php';
    }

    protected function schemaSql(): array
    {
        return [
            "CREATE TABLE channels (id INTEGER PRIMARY KEY AUTOINCREMENT, lang TEXT, translation_group_id INTEGER DEFAULT 0, parent_id INTEGER DEFAULT 0, name TEXT, description TEXT DEFAULT '', content TEXT DEFAULT '', type TEXT DEFAULT 'list', status INTEGER DEFAULT 1, updated_at INTEGER DEFAULT 0)",
            "CREATE TABLE contents (id INTEGER PRIMARY KEY AUTOINCREMENT, lang TEXT, translation_group_id INTEGER DEFAULT 0, channel_id INTEGER DEFAULT 0, type TEXT DEFAULT 'article', title TEXT, summary TEXT DEFAULT '', content TEXT DEFAULT '', status INTEGER DEFAULT 1, is_top INTEGER DEFAULT 0, deleted_at INTEGER DEFAULT NULL)",
            "CREATE TABLE translation_links (id INTEGER PRIMARY KEY AUTOINCREMENT, table_name TEXT NOT NULL, target_id INTEGER NOT NULL, source_id INTEGER NOT NULL, lang TEXT NOT NULL,
                source_fp TEXT NOT NULL DEFAULT '', target_fp TEXT NOT NULL DEFAULT '', state TEXT NOT NULL DEFAULT 'machine', reviewed_by INTEGER NOT NULL DEFAULT 0, reviewed_at INTEGER NOT NULL DEFAULT 0,
                proposal_json TEXT, proposal_source_fp TEXT NOT NULL DEFAULT '', proposal_target_fp TEXT NOT NULL DEFAULT '', proposal_at INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
                UNIQUE (table_name, target_id))",
            'CREATE TABLE metas (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_type TEXT NOT NULL, owner_id INTEGER NOT NULL DEFAULT 0, meta_key TEXT NOT NULL, meta_value TEXT, created_at INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0)',
        ];
    }

    /** @return array<string,mixed> */
    private static function channel(int $id): array
    {
        return (array) db()->fetchOne('SELECT * FROM ' . DB_PREFIX . 'channels WHERE id = ?', [$id]);
    }

    /** 中文原文单页 1（已上线）+ 英文译文单页 2（草稿），两边都有正文；$state 是译文来历 */
    private function seedPagePair(string $state, string $kindType = 'page'): void
    {
        db()->execute("INSERT INTO channels (id, lang, translation_group_id, name, type, status) VALUES
            (1, 'zh-CN', 1, '关于', ?, 1), (2, 'en', 1, 'About', ?, 0), (3, 'ja', 1, '概要', ?, 0)", [$kindType, $kindType, $kindType]);
        db()->execute("INSERT INTO contents (id, lang, channel_id, type, title, content, status) VALUES
            (1, 'zh-CN', 1, 'page', '关于', '<p>正文</p>', 1), (2, 'en', 2, 'page', 'About', '<p>Body</p>', 1), (3, 'ja', 3, 'page', '概要', '<p>本文</p>', 1)");
        // 只有单页把正文算进指纹（TranslationPublish::pageBody）
        $body = static fn (int $id): ?array => $kindType === 'page' ? (array) db()->fetchOne('SELECT * FROM ' . DB_PREFIX . 'contents WHERE channel_id = ?', [$id]) : null;
        foreach ([2 => 'en', 3 => 'ja'] as $target => $lang) {
            db()->insert('translation_links', ['table_name' => 'channels', 'target_id' => $target, 'source_id' => 1, 'lang' => $lang, 'state' => $state,
                'created_at' => 1, 'updated_at' => 1,
                'source_fp' => TranslationState::rowFingerprint(self::channel(1), 'name', 'description', $body(1)),
                'target_fp' => TranslationState::rowFingerprint(self::channel($target), 'name', 'description', $body($target))]);
        }
        // 防御性夹具：正常流程里新建的译文没有这个标记（翻译不复制 metas）；这里人为给每一行都打上，
        // 看发布只清被发布的那一行
        foreach ([1, 2, 3] as $id) {
            PagePublication::markNew($id);
        }
    }

    /** @return array<int,array{status:int,awaiting:bool}> */
    private static function states(): array
    {
        $out = [];
        foreach ([1, 2, 3] as $id) {
            $out[$id] = ['status' => (int) self::channel($id)['status'], 'awaiting' => PagePublication::awaitingFirstPublication($id)];
        }
        return $out;
    }

    public function testPublishingAReviewedPageTranslationSettlesOnlyThatRow(): void
    {
        $this->seedPagePair('reviewed');
        $result = (new \TranslationPublish(db()))->publishReviewed('pages', [2], 'zh-CN', ['en', 'ja'], 50);

        self::assertSame([[2], []], [$result['published'], $result['skipped']]);
        self::assertSame([
            1 => ['status' => 1, 'awaiting' => true],   // 原文：不动
            2 => ['status' => 1, 'awaiting' => false],  // 被发布的译文：已上线，标记清掉
            3 => ['status' => 0, 'awaiting' => true],   // 同组的另一语言：不动
        ], self::states());
        self::assertSame(50, (int) self::channel(2)['updated_at']);

        // 之后人为停用、再走构建器的第一次发布：页面保持隐藏
        PagePublication::decide(2, static fn (): int => channelModel()->updateById(2, ['status' => 0]));
        PagePublication::publishFirstTime(2, 60);
        self::assertSame(['status' => 0, 'awaiting' => false], self::states()[2]);
    }

    public function testTheChannelsKindTakesTheSameDefaultPublisher(): void
    {
        $this->seedPagePair('reviewed');
        $result = (new \TranslationPublish(db()))->publishReviewed('channels', [2], 'zh-CN', ['en', 'ja'], 50);
        self::assertSame([2], $result['published']);
        self::assertSame(['status' => 1, 'awaiting' => false], self::states()[2]);
        self::assertSame(['status' => 0, 'awaiting' => true], self::states()[3]);
    }

    public function testSkippedPublicationsKeepEveryMarker(): void
    {
        // 机器译文（未审）、已上线的目标、带待审提议的译文：一律跳过，状态与标记全都不动
        $this->seedPagePair('machine');
        $before = self::states();
        $service = new \TranslationPublish(db());
        self::assertSame([2 => 'not_reviewed'], $service->publishReviewed('pages', [2], 'zh-CN', ['en', 'ja'], 50)['skipped']);
        self::assertSame($before, self::states());

        db()->execute("UPDATE translation_links SET state = 'reviewed', proposal_json = '{\"name\":\"New\"}' WHERE target_id = 2");
        $skipped = $service->publishReviewed('pages', [2], 'zh-CN', ['en', 'ja'], 50)['skipped'];
        self::assertArrayHasKey(2, $skipped);
        self::assertSame($before, self::states());
    }

    public function testAFailingPublisherRollsBackAndKeepsTheMarker(): void
    {
        $this->seedPagePair('reviewed');
        $before = self::states();
        $service = new \TranslationPublish(db(), static function (): void {
            throw new RuntimeException('publish failed');
        });
        try {
            $service->publishReviewed('pages', [2], 'zh-CN', ['en', 'ja'], 50);
        } catch (RuntimeException) {
            // publishReviewed 可能把单条失败记成跳过，也可能抛出：两种都可以，关键是没有写入
        }
        self::assertSame($before, self::states());
    }

    public function testNonPageRowsGainNoMarkerAndAreLeftAsTheyWere(): void
    {
        $this->seedPagePair('reviewed', 'list');
        foreach ([1, 2, 3] as $id) {
            delMeta('channel', $id, '_yk_awaiting_first_publish');
        }
        $result = (new \TranslationPublish(db()))->publishReviewed('channels', [2], 'zh-CN', ['en', 'ja'], 50);
        self::assertSame([2], $result['published']);
        self::assertSame(['status' => 1, 'awaiting' => false], self::states()[2]);
        self::assertSame(0, (int) db()->fetchColumn('SELECT COUNT(*) FROM metas'));
    }

    public function testADecisionWhoseWriteFailsChangesNothing(): void
    {
        db()->execute("INSERT INTO channels (id, lang, name, type, status) VALUES (7, 'zh-CN', 'New', 'page', 0)");
        PagePublication::markNew(7);
        try {
            PagePublication::decide(7, static function (): never {
                channelModel()->updateById(7, ['status' => 1]);
                throw new RuntimeException('write failed');
            });
            self::fail('the failure must surface');
        } catch (RuntimeException $error) {
            self::assertSame('write failed', $error->getMessage());
        }
        self::assertSame(0, (int) self::channel(7)['status'], 'the half-done status write is rolled back');
        self::assertTrue(PagePublication::awaitingFirstPublication(7), 'the marker survives a failed write');
        self::assertFalse(db()->getPdo()->inTransaction());
    }

    public function testADecisionJoinsAnOuterTransaction(): void
    {
        db()->execute("INSERT INTO channels (id, lang, name, type, status) VALUES (7, 'zh-CN', 'New', 'page', 0)");
        PagePublication::markNew(7);
        db()->beginTransaction();
        PagePublication::decide(7, static fn (): int => channelModel()->updateById(7, ['status' => 1]));
        self::assertTrue(db()->getPdo()->inTransaction(), 'decide() does not commit a transaction it did not open');
        db()->rollback();
        self::assertSame(0, (int) self::channel(7)['status']);
        self::assertTrue(PagePublication::awaitingFirstPublication(7));

        // 单独调用：提交，状态与标记一起落定；已不在等待的页面再「停用」一次也没问题
        PagePublication::decide(7, static fn (): int => channelModel()->updateById(7, ['status' => 0]));
        self::assertSame(0, (int) self::channel(7)['status']);
        self::assertFalse(PagePublication::awaitingFirstPublication(7));
        PagePublication::decide(7, static fn (): int => channelModel()->updateById(7, ['status' => 0]));
        self::assertFalse(PagePublication::awaitingFirstPublication(7));
    }
}
