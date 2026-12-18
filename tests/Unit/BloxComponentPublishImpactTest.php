<?php
/**
 * 组件母版发布影响与实例覆盖值保护（2.4.x 执行单第 10 项）：
 * 两页各填各的值、属性改显示名称与调顺序、固定版本、会让已填的值失效的变化要先确认、线上版本补修订快照。
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use BlockRenderer;
use BloxComponentOverrideRisk;
use BloxComponentPublishImpact;
use BloxComponents;
use BloxDocumentPipeline;
use Yikai\Tests\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';
require_once ROOT_PATH . '/includes/models/BloxTemplateModel.php';

final class BloxComponentPublishImpactTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        BloxComponents::resetForTests();
    }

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
            "CREATE TABLE blox_component_refs (id INTEGER PRIMARY KEY AUTOINCREMENT, component_uuid TEXT NOT NULL, doc_key TEXT NOT NULL, ref_count INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0)",
            "CREATE TABLE blox_page_drafts (id INTEGER PRIMARY KEY AUTOINCREMENT, page_id INTEGER NOT NULL, draft_data TEXT NOT NULL, published_data TEXT, admin_id INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0, published_at INTEGER NOT NULL DEFAULT 0)",
            "CREATE TABLE contents (id INTEGER PRIMARY KEY AUTOINCREMENT, channel_id INTEGER DEFAULT 0, content_type TEXT DEFAULT 'html', status INTEGER DEFAULT 1, deleted_at INTEGER, blocks_data TEXT)",
            "CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, \"key\" TEXT NOT NULL, value TEXT)",
            "CREATE TABLE channels (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'page')",
            "CREATE TABLE blox_component_revisions (id INTEGER PRIMARY KEY AUTOINCREMENT, component_uuid TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 0, snapshot TEXT NOT NULL, admin_id INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL DEFAULT 0)",
            "CREATE UNIQUE INDEX uk_blox_component_rev ON blox_component_revisions (component_uuid, version)",
            "INSERT INTO channels (id, name, type) VALUES (7, '关于我们', 'page'), (8, '联系我们', 'page'), (9, '产品中心', 'list')",
        ];
    }

    /** @return list<array<string,mixed>> */
    private function props(): array
    {
        return [
            ['key' => 'title', 'type' => 'text', 'label' => '标题', 'default' => '产品名', 'localizable' => true, 'targets' => [['node' => 'e_title', 'field' => 'text']]],
            ['key' => 'size', 'type' => 'select', 'label' => '标题级别', 'default' => 'h3', 'options' => ['h2' => 'H2', 'h3' => 'H3', 'h4' => 'H4'], 'targets' => [['node' => 'e_title', 'field' => 'level']]],
            ['key' => 'link', 'type' => 'url', 'label' => '链接', 'default' => '/contact', 'targets' => [['node' => 'e_btn', 'field' => 'url']]],
            ['key' => 'cta', 'type' => 'text', 'label' => '按钮文字', 'default' => '了解更多', 'targets' => [['node' => 'e_btn', 'field' => 'text']]],
        ];
    }

    /** @param list<array<string,mixed>> $props */
    private function masterJson(array $props, string $title = '产品名'): string
    {
        // 标题属性的默认值跟着这一版的标题走：没填标题的实例渲染出来就能看出是哪一版
        foreach ($props as $index => $prop) {
            if ($prop['key'] === 'title') {
                $props[$index]['default'] = $title;
            }
        }
        return (string) json_encode([
            'schema' => 1,
            'settings' => ['component' => ['props' => $props]],
            'sections' => [[
                'id' => 's_card', 'type' => 'section', 'settings' => [],
                'columns' => [['id' => 'c_card', 'elements' => [[
                    'id' => 'e_root', 'type' => 'container', 'data' => ['children' => [
                        ['id' => 'e_title', 'type' => 'heading', 'data' => ['text' => $title, 'level' => 'h3']],
                        ['id' => 'e_btn', 'type' => 'button', 'data' => ['text' => '了解更多', 'url' => '/contact']],
                    ]],
                ]]]],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @param list<array<string,mixed>> $props @return array{id:int,uuid:string} */
    private function publishMaster(array $props, string $title = '产品名'): array
    {
        $model = bloxTemplateModel();
        $id = $model->createDraft('component', '产品卡片', BloxComponents::processMaster($this->masterJson($props, $title), 'tpl0')['json']);
        $model->publishDraft($id);
        BloxComponents::resetForTests();
        return ['id' => $id, 'uuid' => (string) json_decode((string) $model->find($id)['metadata'], true)['component']['uuid']];
    }

    /** @param list<array<string,mixed>> $props */
    private function draftMaster(int $id, array $props, string $title = '产品名'): void
    {
        bloxTemplateModel()->updateDraft($id, BloxComponents::processMaster($this->masterJson($props, $title), 'tpl' . $id)['json'], []);
        BloxComponents::resetForTests();
    }

    /** @param array<string,mixed> $data 实例 data 里 component 之外的键 @return array<int,mixed> */
    private function page(string $uuid, array $data = [], string $instanceId = 'e_inst'): array
    {
        return [[
            'id' => 's1', 'type' => 'section', 'settings' => [],
            'columns' => [['id' => 'c1', 'elements' => [['id' => $instanceId, 'type' => 'component', 'data' => ['component' => $uuid] + $data]]]],
        ]];
    }

    /** 走一遍页面保存管线再存成草稿（保存时会按母版定义筛属性）。 @param array<int,mixed> $sections @return array<int,mixed> */
    private function savePage(int $pageId, array $sections): array
    {
        $processed = BloxDocumentPipeline::process((string) json_encode(['schema' => 1, 'settings' => [], 'sections' => $sections], JSON_UNESCAPED_UNICODE), 'pg' . $pageId);
        db()->execute('DELETE FROM blox_page_drafts WHERE page_id = ?', [$pageId]);
        db()->insert('blox_page_drafts', ['page_id' => $pageId, 'draft_data' => $processed['json'], 'published_data' => '']);
        return $processed['sections'];
    }

    /** @param array<int,mixed> $sections */
    private function render(array $sections): string
    {
        return BlockRenderer::render((string) json_encode(['schema' => 1, 'settings' => [], 'sections' => $sections], JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string,mixed> */
    private function summary(int $id): array
    {
        return BloxComponentPublishImpact::summary((array) bloxTemplateModel()->findForExport($id));
    }

    private function revisionCount(string $uuid): int
    {
        return (int) db()->fetchColumn('SELECT COUNT(*) FROM blox_component_revisions WHERE component_uuid = ?', [$uuid]);
    }

    public function testOnlyChangesThatInvalidateStoredValuesCountAsBreaking(): void
    {
        $old = BloxComponents::processMaster($this->masterJson($this->props()), 'tpl0')['settings']['component']['props'];
        $renamed = $this->props();
        $renamed[0]['label'] = '主标题';
        $renamed[0]['default'] = '新默认';
        $renamed[] = ['key' => 'note', 'type' => 'text', 'label' => '备注', 'default' => '', 'targets' => [['node' => 'e_btn', 'field' => 'text']]];
        $reordered = array_reverse($renamed);
        $new = BloxComponents::processMaster($this->masterJson($reordered), 'tpl0')['settings']['component']['props'];
        self::assertSame([], BloxComponentPublishImpact::breakingChanges($old, $new), '改显示名称、改默认值、加属性、调顺序都不算');

        $changed = $this->props();
        $changed[0]['localizable'] = false;                                   // title：不再按语言
        $changed[1]['options'] = ['h2' => 'H2', 'h3' => 'H3'];                 // size：删掉 h4
        $changed[2] = ['key' => 'link', 'type' => 'text', 'label' => '链接文字', 'default' => '', 'targets' => [['node' => 'e_btn', 'field' => 'text']]];   // link：url → text
        unset($changed[3]);                                                   // cta：删除
        $new = BloxComponents::processMaster($this->masterJson(array_values($changed)), 'tpl0')['settings']['component']['props'];
        self::assertSame([
            'title' => ['change' => 'language', 'label' => '标题', 'options' => []],
            'size' => ['change' => 'options', 'label' => '标题级别', 'options' => ['h4']],
            'link' => ['change' => 'retyped', 'label' => '链接文字', 'options' => []],
            'cta' => ['change' => 'removed', 'label' => '按钮文字', 'options' => []],
        ], BloxComponentPublishImpact::breakingChanges($old, $new));
    }

    public function testTwoPagesKeepTheirOwnValuesWhenPropsAreRenamedAndReordered(): void
    {
        $master = $this->publishMaster($this->props());
        $about = $this->savePage(7, $this->page($master['uuid'], ['props' => ['title' => '关于页的标题', 'cta' => '联系销售']]));
        $contact = $this->savePage(8, $this->page($master['uuid'], ['props' => ['title' => '联系页的标题', 'link' => '/quote']]));

        $props = $this->props();
        $props[0]['label'] = '主标题';
        $props[3]['label'] = '按钮上的字';
        $this->draftMaster($master['id'], array_reverse($props), '第二版');

        $summary = $this->summary($master['id']);
        self::assertFalse($summary['first_publish']);
        self::assertSame(1, $summary['version']);
        self::assertSame(['documents' => 2, 'following' => 2, 'pinned' => 0], $summary['totals']);
        self::assertSame(['page:7', 'page:8'], array_column($summary['documents'], 'doc_key'));
        self::assertSame('blox_editor.php?id=7', $summary['documents'][0]['edit_url']);
        self::assertStringContainsString('关于我们', $summary['documents'][0]['label']);
        self::assertSame([], $summary['overrides']);
        self::assertSame('', $summary['ack'], '没有会失效的值，不需要确认');

        bloxTemplateModel()->publishDraft($master['id']);   // 不带确认也能发布
        BloxComponents::resetForTests();
        self::assertSame(2, BloxComponents::find($master['uuid'])['version']);

        $aboutHtml = $this->render($about);
        $contactHtml = $this->render($contact);
        self::assertStringContainsString('关于页的标题', $aboutHtml);
        self::assertStringContainsString('联系销售', $aboutHtml);
        self::assertStringNotContainsString('联系页的标题', $aboutHtml);
        self::assertStringContainsString('联系页的标题', $contactHtml);
        self::assertStringContainsString('/quote', $contactHtml);
        self::assertStringContainsString('了解更多', $contactHtml, '没填的属性用母版默认');

        // 母版改过之后再保存页面：按键存的值原样留着
        $resaved = $this->savePage(7, $about);
        self::assertEquals(['title' => '关于页的标题', 'cta' => '联系销售'], $resaved[0]['columns'][0]['elements'][0]['data']['props']);
    }

    public function testRemovingAPropThatInstancesFilledInNeedsTheCurrentAcknowledgement(): void
    {
        $master = $this->publishMaster($this->props());
        $about = $this->savePage(7, $this->page($master['uuid'], ['props' => ['cta' => '联系销售']]));
        $this->savePage(8, $this->page($master['uuid'], ['props' => ['title' => '只改了标题']]));
        $published = (string) bloxTemplateModel()->find($master['id'])['published_data'];

        $props = $this->props();
        unset($props[3]);   // 删掉 cta
        $this->draftMaster($master['id'], array_values($props), '第二版');

        $summary = $this->summary($master['id']);
        self::assertSame([['key' => 'cta', 'label' => '按钮文字', 'change' => 'removed', 'instances' => 1, 'documents' => 1]], $summary['overrides']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $summary['ack']);
        $oldAck = substr(hash('sha256', json_encode($summary['overrides'], JSON_THROW_ON_ERROR)), 0, 16);

        foreach ([null, '', $oldAck] as $ack) {
            try {
                bloxTemplateModel()->publishDraft($master['id'], $ack);
                self::fail('没有确认当前清单不能发布');
            } catch (BloxComponentOverrideRisk $e) {
                self::assertSame(__('blox_component_override_risk'), $e->getMessage());
                self::assertSame($summary['overrides'], $e->summary['overrides']);
            }
        }
        self::assertFalse(db()->getPdo()->inTransaction());
        BloxComponents::resetForTests();
        self::assertSame(1, BloxComponents::find($master['uuid'])['version'], '被拒绝的发布不动版本号');
        self::assertSame($published, (string) bloxTemplateModel()->find($master['id'])['published_data']);
        self::assertSame(1, $this->revisionCount($master['uuid']));
        self::assertStringContainsString('联系销售', $this->render($about), '线上仍是第一版，实例的值照常生效');

        // 确认之后别的页面又填了这个属性：清单变了，旧确认作废
        $this->savePage(8, $this->page($master['uuid'], ['props' => ['title' => '只改了标题', 'cta' => '马上询价']]));
        try {
            bloxTemplateModel()->publishDraft($master['id'], $summary['ack']);
            self::fail('清单变了要重新确认');
        } catch (BloxComponentOverrideRisk $e) {
            self::assertSame(2, $e->summary['overrides'][0]['instances']);
            self::assertSame(2, $e->summary['overrides'][0]['documents']);
            self::assertNotSame($summary['ack'], $e->summary['ack']);
            $ack = $e->summary['ack'];
        }

        bloxTemplateModel()->publishDraft($master['id'], $ack);
        BloxComponents::resetForTests();
        self::assertSame(2, BloxComponents::find($master['uuid'])['version']);
        self::assertSame(2, $this->revisionCount($master['uuid']));
        self::assertStringNotContainsString('联系销售', $this->render($about), '确认发布后被删属性的值不再生效');
    }

    public function testAcknowledgementExpiresWhenTheSameRiskCountCoversDifferentValuesOrInstances(): void
    {
        $master = $this->publishMaster($this->props());
        $props = $this->props();
        unset($props[3]);
        $this->draftMaster($master['id'], array_values($props), '第二版');
        $model = bloxTemplateModel();
        $published = $model->find($master['id'])['published_data'];

        $affected = ['props' => ['cta' => '联系销售']];
        $this->savePage(7, $this->page($master['uuid'], $affected));
        $this->savePage(8, $this->page($master['uuid']));
        $summary = $this->summary($master['id']);

        // 只改无风险的值，不应让同一份风险清单失效。
        $this->savePage(7, $this->page($master['uuid'], ['props' => ['cta' => '联系销售', 'title' => '新标题']]));
        self::assertSame($summary['ack'], $this->summary($master['id'])['ack']);

        $changes = [
            fn (): array => $this->savePage(7, $this->page($master['uuid'], ['props' => ['cta' => '马上询价']])),
            fn (): array => $this->savePage(7, $this->page($master['uuid'], ['props' => ['cta' => '马上询价']], 'e_replaced')),
            function () use ($master): void {
                $this->savePage(7, $this->page($master['uuid']));
                $this->savePage(8, $this->page($master['uuid'], ['props' => ['cta' => '马上询价']], 'e_replaced'));
            },
            function () use ($master, $props): void {
                $this->draftMaster($master['id'], array_values($props), '再次修改草稿');
            },
        ];

        foreach ($changes as $change) {
            $change();
            try {
                $model->publishDraft($master['id'], $summary['ack']);
                self::fail('风险数量相同，旧确认也应失效');
            } catch (BloxComponentOverrideRisk $e) {
                self::assertSame($summary['overrides'], $e->summary['overrides']);
                self::assertNotSame($summary['ack'], $e->summary['ack']);
                self::assertSame($published, $model->find($master['id'])['published_data']);
                self::assertSame(1, $this->revisionCount($master['uuid']));
                self::assertFalse(db()->getPdo()->inTransaction());
                $summary = $e->summary;
            }
        }

        $model->publishDraft($master['id'], $summary['ack']);
        self::assertSame([2, 1], BloxComponents::availableVersions($master['uuid']));
    }

    public function testPinnedInstancesStayOutOfTheRiskListAndKeepTheirVersion(): void
    {
        $master = $this->publishMaster($this->props(), '第一版');
        $pinned = $this->savePage(7, $this->page($master['uuid'], ['pin' => 1, 'props' => ['cta' => '固定页的按钮']]));
        $following = $this->savePage(8, $this->page($master['uuid']));

        $props = $this->props();
        unset($props[3]);
        $this->draftMaster($master['id'], array_values($props), '第二版');

        $summary = $this->summary($master['id']);
        self::assertSame(['documents' => 2, 'following' => 1, 'pinned' => 1], $summary['totals']);
        self::assertSame([['page:7', 0, 1], ['page:8', 1, 0]], array_map(
            static fn (array $place): array => [$place['doc_key'], $place['following'], $place['pinned']],
            $summary['documents']
        ));
        self::assertSame([], $summary['overrides'], '固定版本的实例继续用它那一版的定义，值不会失效');

        bloxTemplateModel()->publishDraft($master['id']);
        BloxComponents::resetForTests();
        $pinnedHtml = $this->render($pinned);
        self::assertStringContainsString('第一版', $pinnedHtml);
        self::assertStringContainsString('固定页的按钮', $pinnedHtml);
        self::assertStringContainsString('第二版', $this->render($following));

        // 固定的版本已经不在：前台显示的本来就是最新版，算跟随，填的值也进清单
        db()->execute('DELETE FROM blox_component_revisions WHERE component_uuid = ? AND version = 1', [$master['uuid']]);
        $this->draftMaster($master['id'], [$this->props()[0]], '第三版');
        $summary = $this->summary($master['id']);
        self::assertSame(['documents' => 2, 'following' => 2, 'pinned' => 0], $summary['totals']);
    }

    public function testRemovedOptionsAndPerLanguageValuesAreCountedOnlyWhereTheyAreUsed(): void
    {
        $master = $this->publishMaster($this->props());
        $this->savePage(7, $this->page($master['uuid'], ['props' => ['size' => 'h4'], 'props_i18n' => ['en' => ['title' => 'About us']]]));
        $this->savePage(8, $this->page($master['uuid'], ['props' => ['size' => 'h2', 'title' => '不分语言的标题']]));

        $props = $this->props();
        $props[0]['localizable'] = false;
        $props[1]['options'] = ['h2' => 'H2', 'h3' => 'H3'];
        $this->draftMaster($master['id'], $props);

        self::assertSame([
            ['key' => 'title', 'label' => '标题', 'change' => 'language', 'instances' => 1, 'documents' => 1],
            ['key' => 'size', 'label' => '标题级别', 'change' => 'options', 'instances' => 1, 'documents' => 1],
        ], $this->summary($master['id'])['overrides'], '选了还在的选项、没填语言值的实例不算');
    }

    public function testLiveCopiesCountEvenAfterTheDraftDroppedTheInstanceAndCopiesAreNotAddedUp(): void
    {
        $master = $this->publishMaster($this->props());
        $live = (string) json_encode(['schema' => 1, 'settings' => [], 'sections' => $this->page($master['uuid'], ['props' => ['cta' => '线上的按钮']])], JSON_UNESCAPED_UNICODE);
        // 单页 7：线上正文里有实例，草稿里已经删掉（用量索引只跟草稿，会说没人用）
        db()->insert('contents', ['channel_id' => 7, 'content_type' => 'blocks', 'status' => 1, 'blocks_data' => $live]);
        db()->insert('blox_page_drafts', ['page_id' => 7, 'draft_data' => '{"schema":1,"settings":[],"sections":[]}', 'published_data' => '']);
        // 栏目落地页 9：草稿与发布版各有同一个实例，只算一份
        db()->insert('blox_page_drafts', ['page_id' => 9, 'draft_data' => $live, 'published_data' => $live]);
        // 首页与另一份模板
        db()->insert('settings', ['key' => 'home_blox_data', 'value' => $live]);
        db()->insert('settings', ['key' => 'home_blox_history', 'value' => $live]);   // 历史快照不算
        $other = bloxTemplateModel()->createDraft('section', '用到卡片的区块', $live);
        self::assertSame([], BloxComponents::usedIn($master['uuid']));

        $props = $this->props();
        unset($props[3]);
        $this->draftMaster($master['id'], array_values($props));
        $summary = $this->summary($master['id']);
        self::assertSame(['channel:9', 'home', 'page:7', 'template:' . $other], array_column($summary['documents'], 'doc_key'));
        self::assertSame(['documents' => 4, 'following' => 4, 'pinned' => 0], $summary['totals']);
        self::assertSame(4, $summary['overrides'][0]['instances']);
        self::assertSame(4, $summary['overrides'][0]['documents']);
    }

    public function testFirstPublishHasNothingToConfirm(): void
    {
        $model = bloxTemplateModel();
        $id = $model->createDraft('component', '新组件', BloxComponents::processMaster($this->masterJson($this->props()), 'tpl0')['json']);
        $summary = $this->summary($id);
        self::assertTrue($summary['first_publish']);
        self::assertSame(0, $summary['version']);
        self::assertSame([], $summary['documents']);
        self::assertSame('', $summary['ack']);
    }

    public function testTheLiveVersionGetsARevisionBeforeItIsReplacedSoInstancesPinnedToItStay(): void
    {
        $master = $this->publishMaster($this->props(), '导入时的版本');
        // 整站模板导入后的样子：母版带着版本号，修订表是空的
        db()->execute('DELETE FROM blox_component_revisions');
        $pinned = $this->page($master['uuid'], ['pin' => 1]);
        $this->savePage(7, $pinned);
        self::assertStringContainsString('导入时的版本', $this->render($pinned));

        $this->draftMaster($master['id'], $this->props(), '导入后的新版本');
        self::assertSame(['documents' => 1, 'following' => 0, 'pinned' => 1], $this->summary($master['id'])['totals']);
        bloxTemplateModel()->publishDraft($master['id']);
        BloxComponents::resetForTests();

        self::assertSame([2, 1], BloxComponents::availableVersions($master['uuid']));
        self::assertFalse(BloxComponents::pinMissing($master['uuid'], 1));
        self::assertStringContainsString('导入时的版本', $this->render($pinned), '固定在导入版本的实例发布后不变');
        self::assertStringContainsString('导入后的新版本', $this->render($this->page($master['uuid'])));
        self::assertSame(['instances' => 0, 'documents' => 0], BloxComponents::missingPins());

        // 已有这一版的修订就不再补
        $this->draftMaster($master['id'], $this->props(), '第三版');
        bloxTemplateModel()->publishDraft($master['id']);
        self::assertSame(3, $this->revisionCount($master['uuid']));
    }
}
