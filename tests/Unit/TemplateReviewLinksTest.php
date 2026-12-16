<?php
/**
 * 产品详情模板的客户只读审阅链接（2.4.x 执行单第 12 项）：链接固定建链接时的草稿、一个已上架样品和它的语言；
 * 之后编辑、发布都不改它；到期、撤销、令牌不对、样品不合适一律打不开；库里不存令牌；不与发布历史相混。
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use DetailTemplateHistory;
use ProductTemplateDocument;
use RuntimeException;
use TemplateReviewLinks;
use Yikai\Tests\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';
require_once ROOT_PATH . '/includes/models/BloxTemplateModel.php';

final class TemplateReviewLinksTest extends TestCase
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
        if (!defined('ENCRYPT_KEY')) define('ENCRYPT_KEY', 'review-link-test-key-32-characters');
        $_SESSION['admin_id'] = 7;
        $_SESSION['admin_username'] = 'editor';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['admin_id'], $_SESSION['admin_username']);
        parent::tearDown();
    }

    private function document(string $heading): string
    {
        return (string) json_encode([
            'schema' => 1,
            'settings' => ['detail_template' => [
                'content_type' => 'product', 'lang' => 'en', 'source' => 'custom', 'priority' => 0,
                'include' => [['kind' => 'all']], 'exclude' => [],
            ]],
            'sections' => [[
                'id' => 's1', 'type' => 'section', 'settings' => [],
                'columns' => [['id' => 'c1', 'elements' => [['id' => 'e1', 'type' => 'heading', 'data' => ['text' => $heading, 'level' => 'h2']]]]],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed> */
    private function template(string $document, string $type = 'product-detail'): array
    {
        $id = bloxTemplateModel()->createDraft($type, 'Bearing detail', $document);
        return (array) bloxTemplateModel()->findForExport($id);
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        return (array) bloxTemplateModel()->findForExport($id);
    }

    private const PRODUCT = ['id' => 31, 'lang' => 'en', 'status' => 1, 'title' => 'Slewing bearing'];

    public function testLinkKeepsTheDraftItWasMadeFromThroughLaterEditsAndPublishes(): void
    {
        $template = $this->template($this->document('Draft under review'));
        $id = (int) $template['id'];
        $now = time();
        $created = TemplateReviewLinks::create($template, self::PRODUCT, 7, 'For Mr. Tanaka');

        self::assertMatchesRegularExpression('/^' . $created['id'] . '\.[a-f0-9]{48}$/', $created['token']);
        self::assertEqualsWithDelta($now + 7 * 86400, $created['expires_at'], 5);
        $resolved = TemplateReviewLinks::resolve($created['token']);
        self::assertNotNull($resolved);
        self::assertSame($id, $resolved['template_id']);
        self::assertSame(31, $resolved['product_id']);
        self::assertSame('en', $resolved['lang']);
        self::assertSame($template['draft_data'], $resolved['draft']);

        // 之后改草稿、发布、再改：链接打开的仍是建链接时那一份
        bloxTemplateModel()->updateDraft($id, $this->document('Edited later'), []);
        bloxTemplateModel()->publishDraft($id);
        bloxTemplateModel()->updateDraft($id, $this->document('Edited again'), []);
        self::assertSame($template['draft_data'], TemplateReviewLinks::resolve($created['token'])['draft'] ?? null);

        $links = TemplateReviewLinks::listFor($id, null, (string) $this->row($id)['draft_data']);
        self::assertCount(1, $links);
        self::assertTrue($links[0]['active']);
        self::assertFalse($links[0]['current'], 'the template has moved on from what the link shows');
        self::assertSame('For Mr. Tanaka', $links[0]['note']);
        self::assertSame('editor', $links[0]['admin_name']);
        self::assertArrayNotHasKey('token', $links[0]);

        // 审阅链接不是发布记录：发布历史里只有那一次发布
        self::assertCount(1, DetailTemplateHistory::entries($this->row($id)));
        // 审阅上下文不靠后台会话
        unset($_SESSION['admin_id']);
        self::assertNotNull(TemplateReviewLinks::resolve($created['token']));
        self::assertNull(ProductTemplateDocument::reviewContext(), 'only review.php defines the constant');
    }

    public function testTokenIsNotStoredAndWrongTokensFailTheSameWay(): void
    {
        $template = $this->template($this->document('Draft'));
        $created = TemplateReviewLinks::create($template, self::PRODUCT, 3);
        [$linkId, $secret] = explode('.', $created['token']);

        $stored = (array) db()->fetchOne('SELECT * FROM ' . DB_PREFIX . 'content_revisions WHERE id = ?', [(int) $linkId]);
        self::assertSame(TemplateReviewLinks::TYPE, $stored['target_type']);
        self::assertStringNotContainsString($secret, (string) $stored['summary']);
        self::assertStringNotContainsString($secret, (string) $stored['snapshot']);
        self::assertLessThanOrEqual(255, strlen((string) $stored['summary']), 'summary is varchar(255) on MySQL');

        $other = TemplateReviewLinks::create($template, self::PRODUCT, 3);
        $otherSecret = explode('.', $other['token'])[1];
        foreach ([
            '', 'abc', $linkId, $linkId . '.', $linkId . '.' . str_repeat('0', 48), $linkId . '.' . strtoupper($secret),
            $linkId . '.' . $otherSecret, '0.' . $secret, '999999.' . $secret, $created['token'] . 'a', ' ' . $created['token'],
            "{$linkId}.{$secret}\n", '-1.' . $secret, $linkId . '.' . substr($secret, 0, 47),
        ] as $token) {
            self::assertNull(TemplateReviewLinks::resolve($token), 'refused: ' . json_encode($token));
        }
        self::assertNotNull(TemplateReviewLinks::resolve($created['token']));

        // 发布历史的记录（同一张表）不能当审阅链接用
        bloxTemplateModel()->publishDraft((int) $template['id']);
        $historyId = DetailTemplateHistory::entries($this->row((int) $template['id']))[0]['id'];
        self::assertNull(TemplateReviewLinks::resolve($historyId . '.' . $secret));
        self::assertNull(DetailTemplateHistory::snapshot((int) $template['id'], (int) $linkId), 'a review link is not a publish entry');
    }

    public function testExpiryAndRevocationCloseTheLink(): void
    {
        $template = $this->template($this->document('Draft'));
        $id = (int) $template['id'];
        $created = TemplateReviewLinks::create($template, self::PRODUCT, 1);

        self::assertNotNull(TemplateReviewLinks::resolve($created['token'], $created['expires_at'] - 1));
        self::assertNull(TemplateReviewLinks::resolve($created['token'], $created['expires_at']));
        self::assertNull(TemplateReviewLinks::resolve($created['token'], $created['expires_at'] + 86400));
        self::assertFalse(TemplateReviewLinks::listFor($id, $created['expires_at'])[0]['active']);

        $second = TemplateReviewLinks::create($template, self::PRODUCT, 30);
        self::assertFalse(TemplateReviewLinks::revoke($id + 1, $second['id']), 'another template cannot revoke it');
        self::assertFalse(TemplateReviewLinks::revoke($id, 999999));
        self::assertNotNull(TemplateReviewLinks::resolve($second['token']));
        self::assertTrue(TemplateReviewLinks::revoke($id, $second['id'], 1000));
        self::assertNull(TemplateReviewLinks::resolve($second['token']));
        self::assertTrue(TemplateReviewLinks::revoke($id, $second['id'], 2000), 'revoking twice is harmless');
        $links = TemplateReviewLinks::listFor($id);
        self::assertSame($second['id'], $links[0]['id']);
        self::assertSame(1000, $links[0]['revoked_at'], 'the first revocation time is kept');
        self::assertFalse($links[0]['active']);
        self::assertNotNull(TemplateReviewLinks::resolve($created['token']), 'other links are untouched');

        TemplateReviewLinks::forget($id);
        self::assertNull(TemplateReviewLinks::resolve($created['token']));
        self::assertSame([], TemplateReviewLinks::listFor($id));
    }

    public function testOnlyProductDetailTemplatesAndPublishedSamplesGetLinks(): void
    {
        $page = $this->template($this->document('Header'), 'header');
        try {
            TemplateReviewLinks::create($page, self::PRODUCT, 7);
            self::fail('other template types have no review links');
        } catch (RuntimeException $e) {
            self::assertSame(__('blox_tpl_not_found'), $e->getMessage());
        }

        $template = $this->template($this->document('Draft'));
        foreach ([['status' => 0], ['lang' => 'xx'], ['id' => 0]] as $change) {
            try {
                TemplateReviewLinks::create($template, $change + self::PRODUCT, 7);
                self::fail('sample refused: ' . json_encode($change));
            } catch (RuntimeException $e) {
                self::assertSame(__('blox_tpl_review_sample_unpublished'), $e->getMessage());
            }
        }
        self::assertSame([], TemplateReviewLinks::listFor((int) $template['id']));

        // 天数只认给定的几档，别的值按 7 天
        $created = TemplateReviewLinks::create($template, self::PRODUCT, 365);
        self::assertEqualsWithDelta(time() + 7 * 86400, $created['expires_at'], 5);
        // 备注截到 40 字，summary 仍放得进 255
        $long = TemplateReviewLinks::create($template, self::PRODUCT, 30, str_repeat('审', 200));
        self::assertSame(40, mb_strlen(TemplateReviewLinks::listFor((int) $template['id'])[0]['note']));
        self::assertLessThanOrEqual(255, mb_strlen((string) db()->fetchColumn(
            'SELECT summary FROM ' . DB_PREFIX . 'content_revisions WHERE id = ?', [$long['id']])));

        // JSON 会把控制字符与行分隔符转义成 6 个字符：这类备注撤销后（rev 变成 10 位时间戳）也必须放得进 255
        $tricky = TemplateReviewLinks::create($template, self::PRODUCT, 30,
            str_repeat("\x01\u{2028}", 20) . str_repeat('"\\', 20));
        self::assertTrue(TemplateReviewLinks::revoke((int) $template['id'], $tricky['id'], 9999999999));
        $summary = (string) db()->fetchColumn('SELECT summary FROM ' . DB_PREFIX . 'content_revisions WHERE id = ?', [$tricky['id']]);
        self::assertLessThanOrEqual(255, mb_strlen($summary));
        $revoked = TemplateReviewLinks::listFor((int) $template['id'])[0];
        self::assertSame($tricky['id'], $revoked['id']);
        self::assertSame(9999999999, $revoked['revoked_at']);
        self::assertStringNotContainsString("\x01", $revoked['note']);
        self::assertStringNotContainsString("\u{2028}", $revoked['note']);
    }

    public function testActiveLinksAreCappedAndDeadOnesAreClearedLater(): void
    {
        $template = $this->template($this->document('Draft'));
        $id = (int) $template['id'];
        $tokens = [];
        for ($i = 0; $i < TemplateReviewLinks::MAX_ACTIVE; $i++) {
            $tokens[] = TemplateReviewLinks::create($template, self::PRODUCT, 7);
        }
        try {
            TemplateReviewLinks::create($template, self::PRODUCT, 7);
            self::fail('the cap holds');
        } catch (RuntimeException $e) {
            self::assertSame(__('blox_tpl_review_too_many', ['n' => (string) TemplateReviewLinks::MAX_ACTIVE]), $e->getMessage());
        }
        // 撤销一条就能再建；撤销的那条还在列表里（刚撤销）
        TemplateReviewLinks::revoke($id, $tokens[0]['id']);
        TemplateReviewLinks::create($template, self::PRODUCT, 7);
        self::assertCount(TemplateReviewLinks::MAX_ACTIVE + 1, TemplateReviewLinks::listFor($id));

        // 撤销超过 30 天的记录在下次建链接时清掉，快照一起删
        db()->execute('UPDATE ' . DB_PREFIX . 'content_revisions SET summary = REPLACE(summary, ?, ?) WHERE id = ?', [
            '"rev":' . TemplateReviewLinks::listFor($id)[TemplateReviewLinks::MAX_ACTIVE]['revoked_at'],
            '"rev":' . (time() - 31 * 86400),
            $tokens[0]['id'],
        ]);
        TemplateReviewLinks::revoke($id, $tokens[1]['id']);
        TemplateReviewLinks::create($template, self::PRODUCT, 7);
        $ids = array_column(TemplateReviewLinks::listFor($id), 'id');
        self::assertNotContains($tokens[0]['id'], $ids);
        self::assertContains($tokens[1]['id'], $ids);

        // 清理只动审阅链接，不动发布历史
        bloxTemplateModel()->publishDraft($id);
        TemplateReviewLinks::forget($id);
        self::assertCount(1, DetailTemplateHistory::entries($this->row($id)));
        DetailTemplateHistory::forget($id);
        self::assertSame(0, (int) db()->fetchColumn('SELECT COUNT(*) FROM ' . DB_PREFIX . 'content_revisions'));
    }
}
