<?php
/** v2.1 组件（RFC-2）：母版形状、属性定义、发布版本与修订、实例渲染 / 覆盖 / 重置、用量索引、脱离。 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use BloxComponents;
use BloxDocumentIndexes;
use BloxDocumentPipeline;
use BloxLoopQuery;
use BlockRenderer;
use RuntimeException;
use Yikai\Tests\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';
require_once ROOT_PATH . '/includes/models/BloxTemplateModel.php';

final class BloxComponentsTest extends TestCase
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
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                type TEXT NOT NULL,
                name TEXT NOT NULL,
                source TEXT NOT NULL DEFAULT 'user',
                source_ref TEXT NOT NULL DEFAULT '',
                schema_version INTEGER NOT NULL DEFAULT 1,
                draft_data TEXT NOT NULL,
                published_data TEXT,
                requirements TEXT,
                metadata TEXT,
                conditions TEXT,
                thumbnail TEXT NOT NULL DEFAULT '',
                status INTEGER NOT NULL DEFAULT 0,
                admin_id INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL DEFAULT 0,
                updated_at INTEGER NOT NULL DEFAULT 0,
                published_at INTEGER NOT NULL DEFAULT 0
            )",
            "CREATE TABLE blox_component_refs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                component_uuid TEXT NOT NULL,
                doc_key TEXT NOT NULL,
                ref_count INTEGER NOT NULL DEFAULT 0,
                updated_at INTEGER NOT NULL DEFAULT 0
            )",
            "CREATE TABLE blox_page_drafts (id INTEGER PRIMARY KEY AUTOINCREMENT, page_id INTEGER NOT NULL, draft_data TEXT NOT NULL, published_data TEXT, admin_id INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0, published_at INTEGER NOT NULL DEFAULT 0)",
            "CREATE TABLE contents (id INTEGER PRIMARY KEY AUTOINCREMENT, channel_id INTEGER DEFAULT 0, content_type TEXT DEFAULT 'html', status INTEGER DEFAULT 1, deleted_at INTEGER, blocks_data TEXT)",
            "CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, \"key\" TEXT NOT NULL, value TEXT)",
            "CREATE TABLE channels (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'page')",
            "CREATE TABLE blox_component_revisions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                component_uuid TEXT NOT NULL,
                version INTEGER NOT NULL DEFAULT 0,
                snapshot TEXT NOT NULL,
                admin_id INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL DEFAULT 0
            )",
            // 与安装结构一致（2.4.x 迁移 20261212）：同一组件同一版本号只能有一份修订
            "CREATE UNIQUE INDEX uk_blox_component_rev ON blox_component_revisions (component_uuid, version)",
        ];
    }

    /** @param list<array<string,mixed>> $props */
    private function masterJson(string $title = '产品名', string $buttonUrl = '/contact', array $props = []): string
    {
        $props = $props !== [] ? $props : [
            ['key' => 'title', 'type' => 'text', 'label' => '标题', 'default' => $title, 'targets' => [['node' => 'e_title', 'field' => 'text']]],
            ['key' => 'link', 'type' => 'url', 'label' => '链接', 'default' => $buttonUrl, 'targets' => [['node' => 'e_btn', 'field' => 'url']]],
            ['key' => 'cta', 'type' => 'text', 'label' => '按钮文字', 'default' => '了解更多', 'targets' => [['node' => 'e_btn', 'field' => 'text']]],
        ];
        return json_encode([
            'schema' => 1,
            'settings' => ['component' => ['props' => $props]],
            'sections' => [[
                'id' => 's_card', 'type' => 'section', 'settings' => [],
                'columns' => [['id' => 'c_card', 'elements' => [[
                    'id' => 'e_root', 'type' => 'container', 'data' => ['children' => [
                        ['id' => 'e_title', 'type' => 'heading', 'data' => ['text' => $title, 'level' => 'h3']],
                        ['id' => 'e_btn', 'type' => 'button', 'data' => ['text' => '了解更多', 'url' => $buttonUrl]],
                    ]],
                ]]]],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return array{id:int,uuid:string} */
    private function publishComponent(string $json): array
    {
        $processed = BloxComponents::processMaster($json, 'tpl0');
        $model = bloxTemplateModel();
        $id = $model->createDraft('component', '产品卡片', $processed['json']);
        $model->publishDraft($id);
        $row = $model->find($id);
        $meta = json_decode((string) $row['metadata'], true)['component'];
        BloxComponents::resetForTests();
        return ['id' => $id, 'uuid' => (string) $meta['uuid']];
    }

    /** @param array<string,mixed> $props @return array<int,mixed> */
    private function pageWith(string $uuid, array $props = [], array $extra = []): array
    {
        return [[
            'id' => 's1', 'type' => 'section', 'settings' => [],
            'columns' => [['id' => 'c1', 'elements' => [[
                'id' => 'e_inst', 'type' => 'component', 'data' => ['component' => $uuid, 'props' => $props] + $extra,
            ]]]],
        ]];
    }

    private function renderPage(array $sections): string
    {
        return BlockRenderer::render((string) json_encode(['schema' => 1, 'settings' => [], 'sections' => $sections], JSON_UNESCAPED_UNICODE));
    }

    // ── 母版形状与属性定义 ──────────────────────────────────────────

    public function testMasterMustHaveExactlyOneRootElementAndNoInstances(): void
    {
        $twoRoots = json_decode($this->masterJson(), true);
        $twoRoots['sections'][0]['columns'][0]['elements'][] = ['id' => 'e_extra', 'type' => 'heading', 'data' => ['text' => 'x']];
        try {
            BloxComponents::processMaster(json_encode($twoRoots, JSON_UNESCAPED_UNICODE), 'tpl0');
            self::fail('两个根元素应被拒绝');
        } catch (RuntimeException $e) {
            self::assertSame(__('blox_component_shape'), $e->getMessage());
        }

        // 2.1.0：根元素之下可以放组件；根元素本身不能是组件
        $nested = json_decode($this->masterJson(), true);
        $nested['sections'][0]['columns'][0]['elements'][0]['data']['children'][] = [
            'id' => 'e_inner', 'type' => 'component', 'data' => ['component' => 'cmp_0123456789abcdef'],
        ];
        BloxComponents::processMaster(json_encode($nested, JSON_UNESCAPED_UNICODE), 'tpl0');
        $rootInstance = json_decode($this->masterJson(), true);
        $rootInstance['sections'][0]['columns'][0]['elements'][0] = ['id' => 'e_root', 'type' => 'component', 'data' => ['component' => 'cmp_0123456789abcdef']];
        try {
            BloxComponents::processMaster(json_encode($rootInstance, JSON_UNESCAPED_UNICODE), 'tpl0');
            self::fail('根元素是组件应被拒绝');
        } catch (RuntimeException $e) {
            self::assertSame(__('blox_component_root_instance'), $e->getMessage());
        }
    }

    /** 外层母版：根容器里一个标题 + 一个内层组件实例 */
    private function outerMasterJson(string $innerUuid, string $innerTitle = ''): string
    {
        return json_encode([
            'schema' => 1,
            'settings' => ['component' => ['props' => [
                ['key' => 'heading', 'type' => 'text', 'label' => '标题', 'default' => '外层', 'targets' => [['node' => 'o_title', 'field' => 'text']]],
            ]]],
            'sections' => [[
                'id' => 's_o', 'type' => 'section', 'settings' => [],
                'columns' => [['id' => 'c_o', 'elements' => [[
                    'id' => 'o_root', 'type' => 'container', 'data' => ['children' => [
                        ['id' => 'o_title', 'type' => 'heading', 'data' => ['text' => '外层', 'level' => 'h2']],
                        ['id' => 'o_inner', 'type' => 'component', 'data' => ['component' => $innerUuid, 'props' => $innerTitle !== '' ? ['title' => $innerTitle] : []]],
                    ]],
                ]]]],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function testNestedComponentsRenderAndDetachAllLevels(): void
    {
        $inner = $this->publishComponent($this->masterJson('内层卡片'));
        $outer = $this->publishComponent($this->outerMasterJson($inner['uuid'], '母版里改过的内层标题'));

        $html = $this->renderPage($this->pageWith($outer['uuid'], ['heading' => '页面上的外层']));
        self::assertStringContainsString('页面上的外层', $html);
        self::assertStringContainsString('母版里改过的内层标题', $html, '外层母版里给内层实例填的属性生效');
        self::assertStringContainsString('data-yk-component="' . $inner['uuid'] . '"', $html);

        $detached = BloxComponents::detachAll($this->pageWith($outer['uuid']));
        self::assertSame(2, $detached['expanded'], '外层与里面的内层都脱离');
        self::assertSame([], BloxComponents::directDependencies($detached['sections'][0]['columns'][0]['elements']));
        $count = 0;
        $tree = BloxComponents::detachInTree(['sections' => $this->pageWith($outer['uuid'])], $count);
        self::assertSame(2, $count);
        self::assertStringNotContainsString('"component"', (string) json_encode($tree));

        self::assertSame([$inner['uuid']], BloxComponents::directDependencies([BloxComponents::find($outer['uuid'])['root']]));
    }

    public function testPublishingRefusesCyclesAndTooDeepNesting(): void
    {
        $a = $this->publishComponent($this->masterJson('A'));
        $b = $this->publishComponent($this->outerMasterJson($a['uuid']));
        // A 改成包含 B：B 已经包含 A，发布 A 会成环
        $model = bloxTemplateModel();
        $model->updateDraft($a['id'], BloxComponents::processMaster($this->outerMasterJson($b['uuid']), 'tpl' . $a['id'])['json'], []);
        try {
            $model->publishDraft($a['id']);
            self::fail('成环的母版不能发布');
        } catch (RuntimeException $e) {
            self::assertSame(__('blox_component_cycle'), $e->getMessage());
        }
        self::assertStringNotContainsString($b['uuid'], (string) $model->find($a['id'])['published_data'], '发布版没变');

        // 层数：一条 MAX_NESTING 层的链，再套一层就超了
        $chain = $this->publishComponent($this->masterJson('底层'));
        for ($i = 1; $i < BloxComponents::MAX_NESTING; $i++) {
            $chain = $this->publishComponent($this->outerMasterJson($chain['uuid']));
        }
        try {
            $this->publishComponent($this->outerMasterJson($chain['uuid']));
            self::fail('超过层数不能发布');
        } catch (RuntimeException $e) {
            self::assertSame(__('blox_component_too_deep', ['max' => (string) BloxComponents::MAX_NESTING]), $e->getMessage());
        }
    }

    public function testANewMasterIsRefusedOnceTheCatalogIsFull(): void
    {
        $existing = $this->publishComponent($this->masterJson('已有'));
        // 目录只取 MAX_COMPONENTS 个已发布母版：填满（直接写行，省得逐个发布）
        for ($i = 1; $i < BloxComponents::MAX_COMPONENTS; $i++) {
            db()->insert('blox_templates', ['type' => 'component', 'name' => 'c' . $i, 'draft_data' => '[]', 'published_data' => '[]', 'status' => 1]);
        }
        $model = bloxTemplateModel();
        $fresh = $model->createDraft('component', '第 201 个', BloxComponents::processMaster($this->masterJson('新'), 'tpl0')['json']);
        try {
            $model->publishDraft($fresh);
            self::fail('目录满了还发布，新母版会悄悄显示成不可用');
        } catch (RuntimeException $e) {
            self::assertSame(__('blox_component_too_many', ['max' => (string) BloxComponents::MAX_COMPONENTS]), $e->getMessage());
        }
        self::assertSame(0, (int) $model->find($fresh)['status']);

        $model->updateDraft($existing['id'], BloxComponents::processMaster($this->masterJson('已有·改'), 'tpl' . $existing['id'])['json'], []);
        $model->publishDraft($existing['id']);   // 已在目录里的母版照常重新发布
        self::assertStringContainsString('已有·改', (string) $model->find($existing['id'])['published_data']);
    }

    public function testPinnedInstancesKeepTheirVersionUntilUpdated(): void
    {
        $component = $this->publishComponent($this->masterJson('第一版'));
        $model = bloxTemplateModel();
        $model->updateDraft($component['id'], BloxComponents::processMaster($this->masterJson('第二版'), 'tpl' . $component['id'])['json'], []);
        $model->publishDraft($component['id']);
        BloxComponents::resetForTests();

        $pinned = BloxDocumentPipeline::process((string) json_encode(['schema' => 1, 'settings' => [], 'sections' => $this->pageWith($component['uuid'], [], ['pin' => '1'])]), 'pg1');
        self::assertSame(1, $pinned['sections'][0]['columns'][0]['elements'][0]['data']['pin'], '保存时归一成整数');
        self::assertStringContainsString('第一版', $this->renderPage($pinned['sections']));
        self::assertStringContainsString('第二版', $this->renderPage($this->pageWith($component['uuid'])), '不固定就跟随最新');
        self::assertStringContainsString('第二版', $this->renderPage($this->pageWith($component['uuid'], [], ['pin' => 2])), '固定在最新版');

        $detached = BloxComponents::detach(['id' => 'e_inst', 'type' => 'component', 'data' => ['component' => $component['uuid'], 'pin' => 1]]);
        self::assertStringContainsString('第一版', (string) json_encode($detached, JSON_UNESCAPED_UNICODE), '脱离用固定的那一版');
        self::assertSame([2, 1], BloxComponents::availableVersions($component['uuid']));

        // 固定的版本已被清出修订记录（2.1.1 前的清理）：前台退回最新版，但标记为缺失（编辑器与站点健康会提示）
        db()->execute('DELETE FROM blox_component_revisions WHERE version = 1');
        BloxComponents::resetForTests();
        self::assertStringContainsString('第二版', $this->renderPage($this->pageWith($component['uuid'], [], ['pin' => 1])));
        self::assertTrue(BloxComponents::pinMissing($component['uuid'], 1));
        self::assertFalse(BloxComponents::pinMissing($component['uuid'], 2), '固定在最新版不算缺失');
        self::assertFalse(BloxComponents::pinMissing($component['uuid'], 0));
    }

    /** @param array<int,mixed> $sections */
    private function savePageDraft(int $pageId, array $sections): void
    {
        db()->insert('blox_page_drafts', [
            'page_id' => $pageId,
            'draft_data' => (string) json_encode(['schema' => 1, 'settings' => [], 'sections' => $sections], JSON_UNESCAPED_UNICODE),
            'published_data' => '',
        ]);
    }

    private function republish(int $id, string $json, int $times): void
    {
        $model = bloxTemplateModel();
        for ($i = 0; $i < $times; $i++) {
            $model->updateDraft($id, BloxComponents::processMaster($json, 'tpl' . $id)['json'], []);
            $model->publishDraft($id);
        }
        BloxComponents::resetForTests();
    }

    public function testPinnedVersionsSurviveRevisionPruning(): void
    {
        $component = $this->publishComponent($this->masterJson('第一版'));
        $this->savePageDraft(7, $this->pageWith($component['uuid'], [], ['pin' => 1]));
        $this->republish($component['id'], $this->masterJson('后来的版本'), BloxComponents::KEEP_REVISIONS + 2);

        $versions = BloxComponents::availableVersions($component['uuid']);
        self::assertContains(1, $versions, '页面固定的 v1 发布再多次也不清');
        self::assertNotContains(2, $versions, '没人固定的旧版本照常清');
        self::assertCount(BloxComponents::KEEP_REVISIONS + 1, $versions);
        self::assertSame([1], BloxComponents::pinnedVersions($component['uuid']));
        self::assertStringContainsString('第一版', $this->renderPage($this->pageWith($component['uuid'], [], ['pin' => 1])));
        self::assertSame(['instances' => 0, 'documents' => 0], BloxComponents::missingPins());
    }

    public function testInnerVersionsPinnedInsideAPinnedOuterVersionAreKept(): void
    {
        $inner = $this->publishComponent($this->masterJson('内层第一版'));
        $outerJson = json_decode($this->outerMasterJson($inner['uuid']), true);
        $outerJson['sections'][0]['columns'][0]['elements'][0]['data']['children'][1]['data']['pin'] = 1;
        $outer = $this->publishComponent((string) json_encode($outerJson, JSON_UNESCAPED_UNICODE));
        // 外层后来改成内层跟随最新；页面固定在外层 v1——v1 的快照里固定着内层 v1
        $this->republish($outer['id'], $this->outerMasterJson($inner['uuid']), 1);
        $this->savePageDraft(8, $this->pageWith($outer['uuid'], [], ['pin' => 1]));
        $this->republish($inner['id'], $this->masterJson('内层新版'), BloxComponents::KEEP_REVISIONS + 2);

        self::assertContains(1, BloxComponents::availableVersions($inner['uuid']), '外层留下来的版本里固定的内层版本也留着');
        self::assertStringContainsString('内层第一版', $this->renderPage($this->pageWith($outer['uuid'], [], ['pin' => 1])));
    }

    public function testPinningIsShallowInnerComponentsFollowTheirOwnSetting(): void
    {
        $inner = $this->publishComponent($this->masterJson('内层第一版'));
        $outer = $this->publishComponent($this->outerMasterJson($inner['uuid']));
        $this->republish($outer['id'], $this->outerMasterJson($inner['uuid']), 1);   // 外层 v2：页面固定的 v1 早于最新
        $this->republish($inner['id'], $this->masterJson('内层第二版'), 1);

        $html = $this->renderPage($this->pageWith($outer['uuid'], [], ['pin' => 1]));
        self::assertStringContainsString('内层第二版', $html, '外层固定不冻结里面没单独固定的内层');
    }

    public function testSavingKeepsOverridesWhenThePinnedVersionIsGone(): void
    {
        $component = $this->publishComponent($this->masterJson('第一版'));
        // 新版删掉了「按钮文字」这个属性
        $this->republish($component['id'], $this->masterJson('第二版', '/contact', [
            ['key' => 'title', 'type' => 'text', 'label' => '标题', 'default' => '第二版', 'targets' => [['node' => 'e_title', 'field' => 'text']]],
        ]), 1);
        db()->execute('DELETE FROM blox_component_revisions WHERE version = 1');
        BloxComponents::resetForTests();

        $page = $this->pageWith($component['uuid'], ['title' => '页面标题', 'cta' => '立即询价'], ['pin' => 1, 'variant' => 'dark']);
        $saved = BloxDocumentPipeline::process((string) json_encode(['schema' => 1, 'settings' => [], 'sections' => $page], JSON_UNESCAPED_UNICODE), 'pg1');
        $data = $saved['sections'][0]['columns'][0]['elements'][0]['data'];
        self::assertSame(['title' => '页面标题', 'cta' => '立即询价'], $data['props'], '快照没了也不按最新版删覆盖');
        self::assertSame(1, $data['pin']);
        self::assertSame('dark', $data['variant']);

        $this->savePageDraft(9, $page);
        self::assertSame(['instances' => 1, 'documents' => 1], BloxComponents::missingPins());
    }

    public function testVariantsSitBetweenInstanceOverridesAndMasterDefaults(): void
    {
        $master = json_decode($this->masterJson('卡片'), true);
        $master['settings']['component']['variants'] = [
            ['key' => 'dark', 'label' => '深色', 'values' => ['title' => '深色标题', 'cta' => '深色按钮', 'ghost' => 'x']],
            ['key' => 'dark', 'label' => '重复的键', 'values' => []],
            ['key' => 'Bad Key', 'label' => 'x', 'values' => []],
            ['key' => 'compact', 'label' => '', 'values' => ['link' => 'javascript:alert(1)']],
        ];
        $processed = BloxComponents::processMaster((string) json_encode($master, JSON_UNESCAPED_UNICODE), 'tpl0');
        $variants = $processed['settings']['component']['variants'];
        self::assertSame(['dark', 'compact'], array_column($variants, 'key'), '重复键、非法键丢掉');
        self::assertSame(['title' => '深色标题', 'cta' => '深色按钮'], $variants[0]['values'], '只收已声明的属性');
        self::assertSame('compact', $variants[1]['label'], '没名字用键名');
        self::assertStringNotContainsString('javascript:', (string) json_encode($variants[1]['values']), '值按属性类型清洗');

        $component = $this->publishComponent($processed['json']);
        $html = $this->renderPage($this->pageWith($component['uuid'], ['cta' => '页面上的按钮'], ['variant' => 'dark']));
        self::assertStringContainsString('深色标题', $html, '变体的值');
        self::assertStringContainsString('页面上的按钮', $html, '实例自己的覆盖优先于变体');
        self::assertStringContainsString('卡片', $this->renderPage($this->pageWith($component['uuid'])), '不选变体用母版默认');

        $saved = BloxDocumentPipeline::process((string) json_encode(['schema' => 1, 'settings' => [], 'sections' => $this->pageWith($component['uuid'], [], ['variant' => 'gone'])]), 'pg1');
        self::assertArrayNotHasKey('variant', $saved['sections'][0]['columns'][0]['elements'][0]['data'], '母版里没有的变体不保留');
    }

    public function testRenderStopsOnACycleThatSlippedIn(): void
    {
        // 发布检查之外直接改库造出环（如旧数据、手工导入）：渲染不会无限递归，前台不输出该层
        $a = $this->publishComponent($this->masterJson('A'));
        $b = $this->publishComponent($this->outerMasterJson($a['uuid']));
        $cyclic = BloxComponents::processMaster($this->outerMasterJson($b['uuid']), 'tpl' . $a['id'])['json'];
        db()->update('blox_templates', ['published_data' => $cyclic, 'draft_data' => $cyclic], 'id = ?', [$a['id']]);
        BloxComponents::resetForTests();
        $html = $this->renderPage($this->pageWith($a['uuid']));
        self::assertSame(2, substr_count($html, 'data-yk-component='), 'A → B → (A 停住)');
    }

    public function testBooleanVariantValuesCanTurnAPropOff(): void
    {
        $variants = BloxComponents::normalizeVariants([
            ['key' => 'plain', 'label' => '普通', 'values' => ['featured' => false, 'title' => '']],
            ['key' => 'zero', 'values' => ['featured' => '0']],
            ['key' => 'on', 'values' => ['featured' => true, 'title' => false]],
            ['key' => 'blank', 'values' => ['featured' => '  ']],
        ], [
            ['key' => 'featured', 'type' => 'boolean', 'default' => '1'],
            ['key' => 'title', 'type' => 'text', 'default' => 'A'],
        ]);
        self::assertSame(['featured' => '0'], $variants[0]['values'], '开关的 false 是「关」；空文本仍是用默认值');
        self::assertSame(['featured' => '0'], $variants[1]['values']);
        self::assertSame(['featured' => '1'], $variants[2]['values'], '文本属性给布尔值不算设了');
        self::assertSame([], $variants[3]['values']);
    }

    public function testPropsSchemaKeepsOnlyValidKeysTypesAndDeclaredTargets(): void
    {
        $processed = BloxComponents::processMaster($this->masterJson('卡片', '/x', [
            ['key' => 'title', 'type' => 'text', 'default' => 'A', 'targets' => [['node' => 'e_title', 'field' => 'text']]],
            ['key' => 'title', 'type' => 'text', 'targets' => [['node' => 'e_title', 'field' => 'text']]],       // 重复键
            ['key' => 'Bad-Key', 'type' => 'text', 'targets' => [['node' => 'e_title', 'field' => 'text']]],     // 非法键
            ['key' => 'video', 'type' => 'video', 'targets' => [['node' => 'e_title', 'field' => 'text']]],      // 非 P0 类型
            ['key' => 'ghost', 'type' => 'text', 'targets' => [['node' => 'e_none', 'field' => 'text']]],        // 节点不存在
            ['key' => 'hack', 'type' => 'text', 'targets' => [['node' => 'e_title', 'field' => '_custom_css']]], // 未声明 / 内部字段
            ['key' => 'link', 'type' => 'url', 'default' => 'javascript:alert(1)', 'targets' => [['node' => 'e_btn', 'field' => 'url']]],
        ]), 'tpl0');

        $props = $processed['settings']['component']['props'];
        self::assertSame(['title', 'link'], array_column($props, 'key'));
        self::assertSame('', $props[1]['default'], '默认值同样按类型清洗，伪协议清空');
    }

    // ── 发布：版本号与修订 ──────────────────────────────────────────

    public function testPublishingAssignsStableUuidBumpsVersionAndKeepsRevisions(): void
    {
        $component = $this->publishComponent($this->masterJson());
        self::assertMatchesRegularExpression(BloxComponents::UUID_PATTERN, $component['uuid']);
        self::assertSame(1, BloxComponents::find($component['uuid'])['version']);

        $model = bloxTemplateModel();
        $model->updateDraft($component['id'], BloxComponents::processMaster($this->masterJson('第二版'), 'tpl0')['json'], []);
        $model->publishDraft($component['id']);
        BloxComponents::resetForTests();

        $definition = BloxComponents::find($component['uuid']);
        self::assertSame(2, $definition['version'], 'uuid 不变、版本 +1');
        self::assertSame(2, (int) db()->fetchColumn('SELECT COUNT(*) FROM blox_component_revisions WHERE component_uuid = ?', [$component['uuid']]));

        // 目录元数据表单保存不带组件块，也不能把 uuid 丢掉
        $model->saveMetadata($component['id'], ['purpose' => 'general']);
        BloxComponents::resetForTests();
        self::assertNotNull(BloxComponents::find($component['uuid']));
    }

    public function testNewVersionsSkipPastRevisionsEvenWhenMetadataCarriesAnOlderVersion(): void
    {
        $component = $this->publishComponent($this->masterJson('一'));
        $model = bloxTemplateModel();
        $model->updateDraft($component['id'], BloxComponents::processMaster($this->masterJson('二'), 'tpl0')['json'], []);
        $model->publishDraft($component['id']);
        // 导入包把母版元数据带回 v1（同 uuid 重新导入），修订表里还留着 v1、v2
        $metadata = json_decode((string) $model->find($component['id'])['metadata'], true);
        $metadata['component']['version'] = 1;
        db()->execute('UPDATE blox_templates SET metadata = ? WHERE id = ?', [json_encode($metadata), $component['id']]);

        $model->updateDraft($component['id'], BloxComponents::processMaster($this->masterJson('三'), 'tpl0')['json'], []);
        $model->publishDraft($component['id']);
        BloxComponents::resetForTests();

        self::assertSame(3, BloxComponents::find($component['uuid'])['version'], '新版本号越过已有修订，不和 v2 重号');
        self::assertSame([1, 2, 3], array_map('intval', array_column(db()->fetchAll(
            'SELECT version FROM blox_component_revisions WHERE component_uuid = ? ORDER BY id',
            [$component['uuid']]
        ), 'version')));
    }

    public function testARefusedPublishRollsBackItsOwnTransactionAndJoinsACallersTransaction(): void
    {
        $a = $this->publishComponent($this->masterJson('A'));
        $b = $this->publishComponent($this->outerMasterJson($a['uuid']));
        $model = bloxTemplateModel();
        $model->updateDraft($a['id'], BloxComponents::processMaster($this->outerMasterJson($b['uuid']), 'tpl' . $a['id'])['json'], []);
        try {
            $model->publishDraft($a['id']);
            self::fail('成环的母版不能发布');
        } catch (RuntimeException $e) {
            self::assertSame(__('blox_component_cycle'), $e->getMessage());
        }
        self::assertFalse(db()->getPdo()->inTransaction(), '自开的事务在拒绝后回滚，不留着锁');

        // 调用方（编辑器发布接口）已开事务：并入它，提交与否由调用方决定
        $model->updateDraft($b['id'], BloxComponents::processMaster($this->masterJson('B 独立'), 'tpl' . $b['id'])['json'], []);
        db()->beginTransaction();
        $model->publishDraft($b['id']);
        self::assertTrue(db()->getPdo()->inTransaction(), '发布不替调用方提交');
        db()->rollback();
        BloxComponents::resetForTests();
        self::assertSame(1, BloxComponents::find($b['uuid'])['version'], '调用方回滚后发布与修订一起撤销');
        self::assertSame(1, (int) db()->fetchColumn('SELECT COUNT(*) FROM blox_component_revisions WHERE component_uuid = ?', [$b['uuid']]));
    }

    // ── 实例渲染：默认、覆盖、重置、母版更新 ─────────────────────────

    public function testInstanceRendersDefaultsOverridesAndFollowsMasterUpdates(): void
    {
        $component = $this->publishComponent($this->masterJson());

        $default = $this->renderPage($this->pageWith($component['uuid']));
        self::assertStringContainsString('产品名', $default);
        self::assertStringContainsString('href="/contact"', $default);
        self::assertStringContainsString('data-yk-component="' . $component['uuid'] . '"', $default);

        $overridden = $this->renderPage($this->pageWith($component['uuid'], ['cta' => '立即询价']));
        self::assertStringContainsString('立即询价', $overridden);
        self::assertStringNotContainsString('了解更多', $overridden);

        // 母版改默认值并发布：没覆盖的跟着变，覆盖过的保持
        $model = bloxTemplateModel();
        $model->updateDraft($component['id'], BloxComponents::processMaster($this->masterJson('新品名'), 'tpl0')['json'], []);
        $model->publishDraft($component['id']);
        BloxComponents::resetForTests();
        $after = $this->renderPage($this->pageWith($component['uuid'], ['cta' => '立即询价']));
        self::assertStringContainsString('新品名', $after);
        self::assertStringContainsString('立即询价', $after);

        // 重置 = 删掉键，回到母版默认
        $reset = $this->renderPage($this->pageWith($component['uuid'], []));
        self::assertStringContainsString('了解更多', $reset);
    }

    public function testMissingComponentRendersNothingOnTheSite(): void
    {
        self::assertSame('', trim(strip_tags($this->renderPage($this->pageWith('cmp_ffffffffffffffff')))));
    }

    public function testDynamicTagsInPropsResolveFromTheLoopRow(): void
    {
        $component = $this->publishComponent($this->masterJson());
        // loop.url 由行的 id / 类型推导，这里用管道兜底验证「先解析标签、再按 url 清洗」
        BloxLoopQuery::pushRow(['title' => '循环里的产品']);
        try {
            $html = $this->renderPage($this->pageWith($component['uuid'], ['title' => '{{loop.title}}', 'link' => '{{loop.no_such_field | /product/42.html}}']));
        } finally {
            BloxLoopQuery::popRow();
        }
        self::assertStringContainsString('循环里的产品', $html);
        self::assertStringContainsString('href="/product/42.html"', $html);
    }

    public function testResolvedTagValuesAreSanitizedByPropType(): void
    {
        $component = $this->publishComponent($this->masterJson());
        // 存储时整串是合法标签所以保留；解析出来的伪协议必须在渲染时按 url 规则清掉
        $html = $this->renderPage($this->pageWith($component['uuid'], ['link' => '{{loop.no_such_field | javascript:alert(1)}}']));
        self::assertStringNotContainsString('javascript:', $html);
    }

    public function testInstanceNodeIdsAreSaltedPerInstance(): void
    {
        $component = $this->publishComponent($this->masterJson());
        $definition = BloxComponents::find($component['uuid']);
        $a = BloxComponents::expand($definition, [], 'e_one');
        $b = BloxComponents::expand($definition, [], 'e_two');
        self::assertNotSame($a['id'], $b['id']);
        self::assertStringStartsWith('e_one-', $a['id']);
    }

    // ── 保存：实例属性的清洗 ────────────────────────────────────────

    public function testSavingAPageKeepsOnlyDeclaredPropsAndSanitizesThem(): void
    {
        $component = $this->publishComponent($this->masterJson());
        $json = json_encode(['schema' => 1, 'settings' => [], 'sections' => $this->pageWith($component['uuid'], [
            'link' => 'javascript:alert(1)',
            'cta' => '询价',
            'undeclared' => 'x',
        ])], JSON_UNESCAPED_UNICODE);
        $processed = BloxDocumentPipeline::process((string) $json, 'pg1');
        $data = $processed['sections'][0]['columns'][0]['elements'][0]['data'];
        self::assertSame($component['uuid'], $data['component']);
        self::assertSame(['link' => '', 'cta' => '询价'], $data['props']);

        $tag = json_encode(['schema' => 1, 'settings' => [], 'sections' => $this->pageWith($component['uuid'], ['link' => '{{loop.url}}'])]);
        $kept = BloxDocumentPipeline::process((string) $tag, 'pg1')['sections'][0]['columns'][0]['elements'][0]['data']['props'];
        self::assertSame(['link' => '{{loop.url}}'], $kept, 'url 属性允许整串是一个动态标签');
    }

    // ── 用量索引 ────────────────────────────────────────────────────

    public function testDocumentIndexesTrackComponentUsage(): void
    {
        $component = $this->publishComponent($this->masterJson());
        $sections = $this->pageWith($component['uuid']);
        $sections[0]['columns'][0]['elements'][] = ['id' => 'e_inst2', 'type' => 'component', 'data' => ['component' => $component['uuid']]];
        BloxDocumentIndexes::update('page:7', $sections);
        BloxDocumentIndexes::update('home', $this->pageWith($component['uuid']));

        self::assertSame(['docs' => 2, 'refs' => 3], BloxComponents::usage()[$component['uuid']]);
        self::assertSame(['home', 'page:7'], BloxComponents::usedIn($component['uuid']));

        BloxDocumentIndexes::update('page:7', []);
        self::assertSame(['home'], BloxComponents::usedIn($component['uuid']));
    }

    // ── 脱离 ────────────────────────────────────────────────────────

    public function testDetachReplacesTheInstanceWithPlainElementsCarryingProps(): void
    {
        $component = $this->publishComponent($this->masterJson());
        $result = BloxComponents::detachAll($this->pageWith(
            $component['uuid'],
            ['cta' => '询价', 'title' => '{{loop.title}}'],
            ['_classes' => ['gc_0123456789ab'], '_hide_on' => ['m']]
        ));

        self::assertSame(1, $result['expanded']);
        $root = $result['sections'][0]['columns'][0]['elements'][0];
        self::assertSame('container', $root['type']);
        self::assertSame(['gc_0123456789ab'], $root['data']['_classes']);
        self::assertSame(['m'], $root['data']['_hide_on']);
        self::assertSame('{{loop.title}}', $root['data']['children'][0]['data']['text'], '脱离后保留标签原文，循环里照常解析');
        self::assertSame('询价', $root['data']['children'][1]['data']['text']);
        self::assertNotSame('e_title', $root['data']['children'][0]['id'], '节点 id 重新生成');
        self::assertSame([], BloxComponents::directDependencies([$root]));

        // 母版之后再改，脱离出来的结构不受影响
        self::assertStringContainsString('询价', $this->renderPage($result['sections']));
    }

    // ── 全部脱离 / 修订 / 使用位置 ──────────────────────────────────

    public function testDetachSiteExpandsInstancesInEveryStoreButLeavesMastersAlone(): void
    {
        $component = $this->publishComponent($this->masterJson());
        $page = json_encode(['schema' => 1, 'settings' => [], 'sections' => $this->pageWith($component['uuid'], ['cta' => '询价'])], JSON_UNESCAPED_UNICODE);
        db()->insert('blox_page_drafts', ['page_id' => 3, 'draft_data' => $page, 'published_data' => $page]);
        db()->insert('contents', ['blocks_data' => $page]);
        // 首页用自己的格式、历史快照是数组的数组：按节点形状识别，照样展开
        db()->insert('settings', ['key' => 'home_blox_history', 'value' => json_encode([['sections' => $this->pageWith($component['uuid'])]], JSON_UNESCAPED_UNICODE)]);
        db()->insert('settings', ['key' => 'site_name', 'value' => '"type":"component" 只是文字']);
        BloxDocumentIndexes::update('page:3', $this->pageWith($component['uuid']));

        $result = BloxComponents::detachSite();

        self::assertSame(['documents' => 4, 'instances' => 4], $result);
        foreach (['SELECT draft_data FROM blox_page_drafts', 'SELECT published_data FROM blox_page_drafts', 'SELECT blocks_data FROM contents', "SELECT value FROM settings WHERE \"key\" = 'home_blox_history'"] as $sql) {
            $json = (string) db()->fetchColumn($sql);
            self::assertStringNotContainsString('"type":"component"', $json, $sql);
        }
        self::assertStringContainsString('询价', (string) db()->fetchColumn('SELECT blocks_data FROM contents'));
        self::assertSame('"type":"component" 只是文字', db()->fetchColumn("SELECT value FROM settings WHERE \"key\" = 'site_name'"));
        self::assertSame([], BloxComponents::usedIn($component['uuid']));
        BloxComponents::resetForTests();
        self::assertNotNull(BloxComponents::find($component['uuid']), '母版本身不动');
    }

    public function testRevisionsListNewestFirstAndSnapshotsRestoreEarlierVersions(): void
    {
        $component = $this->publishComponent($this->masterJson('初版'));
        $model = bloxTemplateModel();
        $model->updateDraft($component['id'], BloxComponents::processMaster($this->masterJson('二版'), 'tpl0')['json'], []);
        $model->publishDraft($component['id']);

        self::assertSame([2, 1], array_column(BloxComponents::revisions($component['uuid']), 'version'));
        $snapshot = (string) BloxComponents::revisionSnapshot($component['uuid'], 1);
        self::assertStringContainsString('初版', $snapshot);
        self::assertNull(BloxComponents::revisionSnapshot($component['uuid'], 9));
    }

    public function testUsagePlacesAreDescribedWithEditorLinks(): void
    {
        db()->insert('channels', ['name' => '关于我们']);
        $page = BloxComponents::describeDocKey('page:1');
        self::assertSame('blox_editor.php?id=1', $page['edit_url']);
        self::assertStringContainsString('关于我们', $page['label']);
        self::assertSame('blox_editor.php?home=1', BloxComponents::describeDocKey('home')['edit_url']);
    }

    public function testLoopBindingSuggestionsMatchKeysAndTypes(): void
    {
        $suggestions = BloxComponents::suggestLoopBindings([
            ['key' => 'title', 'type' => 'text'],
            ['key' => 'product_image', 'type' => 'image'],
            ['key' => 'link', 'type' => 'url'],
            ['key' => 'button_text', 'type' => 'text'],   // 没有合适字段：不建议
            ['key' => 'cover', 'type' => 'text'],         // 文本属性不吃图片路径
            ['key' => 'featured', 'type' => 'boolean'],
        ]);
        self::assertSame([
            'title' => '{{loop.title}}',
            'product_image' => '{{loop.cover}}',
            'link' => '{{loop.url}}',
        ], $suggestions);
    }

    // ── 导出 / 整站模板导入 ─────────────────────────────────────────

    /** @return array{inner:array{id:int,uuid:string},outer:array{id:int,uuid:string},package:array<string,mixed>} */
    private function exportNestedSectionPackage(): array
    {
        $inner = $this->publishComponent($this->masterJson('内层'));
        $outer = $this->publishComponent($this->outerMasterJson($inner['uuid']));
        $package = \BloxTemplateImporter::exportPackage([
            'type' => 'section', 'name' => 'With component',
            'draft_data' => (string) json_encode(['sections' => $this->pageWith($outer['uuid'], ['heading' => '询价'], ['pin' => 1])], JSON_UNESCAPED_UNICODE),
        ]);
        return ['inner' => $inner, 'outer' => $outer, 'package' => $package];
    }

    public function testTemplatePackagesCarryTheMastersTheyUse(): void
    {
        ['inner' => $inner, 'outer' => $outer, 'package' => $package] = $this->exportNestedSectionPackage();
        $json = (string) json_encode($package, JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('"type":"component"', $json, '实例保持引用');
        self::assertStringContainsString('询价', $json);
        self::assertStringNotContainsString('"pin"', $json, '锁定的版本号只在本站有意义');
        self::assertContains('component', $package['requires']['elements'], '旧版本导入端会因缺这个元素而明确拒绝');
        self::assertSame([$inner['uuid'], $outer['uuid']], array_map(static fn (array $c): string => $c['component']['uuid'], $package['components']), '被依赖的在前');
        self::assertArrayNotHasKey('components', $package['components'][1], '每一层都在外层清单里，子包不再重复带');
    }

    /** @param array<int,mixed> $sections @return array<string,mixed> */
    private function exportSection(array $sections): array
    {
        return \BloxTemplateImporter::exportPackage([
            'type' => 'section', 'name' => 'Pinned',
            'draft_data' => (string) json_encode(['sections' => $sections], JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** 标题可按语言给值的母版（多语言共享文档里实例会带 props_i18n） */
    private function localizedMasterJson(string $title): string
    {
        return $this->masterJson($title, '/contact', [
            ['key' => 'title', 'type' => 'text', 'label' => '标题', 'default' => $title, 'localizable' => true, 'targets' => [['node' => 'e_title', 'field' => 'text']]],
            ['key' => 'cta', 'type' => 'text', 'label' => '按钮文字', 'default' => '了解更多', 'targets' => [['node' => 'e_btn', 'field' => 'text']]],
        ]);
    }

    public function testExportKeepsWhatAPinnedOlderVersionShowsInEveryLanguage(): void
    {
        $component = $this->publishComponent($this->localizedMasterJson('第一版'));
        $this->republish($component['id'], $this->localizedMasterJson('第二版'), 1);
        $frozenUuid = BloxComponents::frozenUuid($component['uuid'], 1);

        $package = $this->exportSection($this->pageWith($component['uuid'], ['cta' => '询价'], [
            'pin' => 1, 'props_i18n' => ['en' => ['title' => 'Old card in English']],
        ]));
        $instance = $package['document'][0]['columns'][0]['elements'][0]['data'];
        self::assertSame($frozenUuid, $instance['component'], '改指向「那一版」的独立母版');
        self::assertArrayNotHasKey('pin', $instance);
        self::assertSame(['cta' => '询价'], $instance['props']);
        self::assertSame(['en' => ['title' => 'Old card in English']], $instance['props_i18n'], '其他语言的覆盖不丢（展开成普通元素就会丢）');
        self::assertSame([$frozenUuid], array_map(static fn (array $c): string => $c['component']['uuid'], $package['components']), '只带那一版，不带用不到的最新版');
        self::assertSame('产品卡片 v1', $package['components'][0]['name']);
        self::assertStringContainsString('第一版', (string) json_encode($package['components'][0]['document'], JSON_UNESCAPED_UNICODE));
        self::assertSame($frozenUuid, $this->exportSection($this->pageWith($component['uuid'], [], ['pin' => 1]))['components'][0]['component']['uuid'], '同一版每次导出同一个 uuid');

        // 导入有组件授权的站：装上那一版的母版，页面照旧是第一版，按语言的覆盖还在
        $imported = \BloxFeaturePolicy::asTrustedWrite(static fn (): array => \BloxTemplateImporter::importJson((string) json_encode($package, JSON_UNESCAPED_UNICODE)));
        BloxComponents::resetForTests();
        $definition = BloxComponents::find($frozenUuid);
        self::assertNotNull($definition);
        $draft = json_decode((string) bloxTemplateModel()->find($imported['id'])['draft_data'], true);
        $sections = BloxDocumentPipeline::extractSections($draft);
        self::assertStringContainsString('第一版', $this->renderPage($sections));
        $data = $sections[0]['columns'][0]['elements'][0]['data'];
        self::assertSame('Old card in English', BloxComponents::effectiveProps($definition, $data, 'en')['title']);

        $latest = $this->exportSection($this->pageWith($component['uuid'], [], ['pin' => 2]));
        $json = (string) json_encode($latest, JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('"pin"', $json, '固定在最新版：仍是原引用，去掉版本号');
        self::assertSame([$component['uuid']], array_map(static fn (array $c): string => $c['component']['uuid'], $latest['components']));
    }

    public function testExportFreezesPinnedVersionsInsideAPinnedVersion(): void
    {
        $inner = $this->publishComponent($this->masterJson('内层第一版'));
        $outerJson = json_decode($this->outerMasterJson($inner['uuid']), true);
        $outerJson['sections'][0]['columns'][0]['elements'][0]['data']['children'][1]['data']['pin'] = 1;
        $outer = $this->publishComponent((string) json_encode($outerJson, JSON_UNESCAPED_UNICODE));
        $this->republish($inner['id'], $this->masterJson('内层第二版'), 1);
        $this->republish($outer['id'], $this->outerMasterJson($inner['uuid']), 1);

        $package = $this->exportSection($this->pageWith($outer['uuid'], [], ['pin' => 1]));
        $frozenInner = BloxComponents::frozenUuid($inner['uuid'], 1);
        $frozenOuter = BloxComponents::frozenUuid($outer['uuid'], 1);
        self::assertSame([$frozenInner, $frozenOuter], array_map(static fn (array $c): string => $c['component']['uuid'], $package['components']), '被依赖的在前');
        $outerDoc = (string) json_encode($package['components'][1]['document'], JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString($frozenInner, $outerDoc, '那一版外层里固定的内层也指向它那一版');
        self::assertStringNotContainsString('"pin"', $outerDoc);
        self::assertStringContainsString('内层第一版', (string) json_encode($package['components'][0]['document'], JSON_UNESCAPED_UNICODE));
    }

    public function testLicensedImportInstallsMissingMastersAndKeepsExistingOnes(): void
    {
        ['inner' => $inner, 'outer' => $outer, 'package' => $package] = $this->exportNestedSectionPackage();
        $json = (string) json_encode($package, JSON_UNESCAPED_UNICODE);
        // 目标站：外层母版已经有（作者改过），内层没有
        db()->execute('DELETE FROM blox_templates WHERE id = ?', [$inner['id']]);
        db()->execute("UPDATE blox_templates SET published_data = REPLACE(published_data, '外层', '本站改过') WHERE id = ?", [$outer['id']]);
        BloxComponents::resetForTests();

        $imported = \BloxFeaturePolicy::asTrustedWrite(static fn (): array => \BloxTemplateImporter::importJson($json));
        BloxComponents::resetForTests();
        self::assertNotNull(BloxComponents::find($inner['uuid']), '缺的内层母版按包新建并发布');
        self::assertStringContainsString('本站改过', (string) bloxTemplateModel()->find($outer['id'])['published_data'], '已有的母版不覆盖');
        self::assertSame(1, (int) db()->fetchColumn("SELECT COUNT(*) FROM blox_templates WHERE type = 'component' AND metadata LIKE ?", ['%' . $outer['uuid'] . '%']), '不重复建');
        $draft = (string) bloxTemplateModel()->find($imported['id'])['draft_data'];
        self::assertStringContainsString($outer['uuid'], $draft, '模板里的实例仍是引用');
    }

    public function testUnlicensedImportExpandsInstancesWithTheBundledMasters(): void
    {
        ['inner' => $inner, 'outer' => $outer, 'package' => $package] = $this->exportNestedSectionPackage();
        $json = (string) json_encode($package, JSON_UNESCAPED_UNICODE);
        db()->execute("DELETE FROM blox_templates WHERE type = 'component'");
        BloxComponents::resetForTests();

        $imported = \BloxTemplateImporter::importJson($json);   // 测试环境没有组件授权
        $draft = (string) bloxTemplateModel()->find($imported['id'])['draft_data'];
        self::assertStringNotContainsString('"type":"component"', $draft, '实例按包里的母版展开成普通结构');
        self::assertStringContainsString('询价', $draft);
        self::assertStringContainsString('内层', $draft, '组件里的组件也展开');
        self::assertSame(0, (int) db()->fetchColumn("SELECT COUNT(*) FROM blox_templates WHERE type = 'component'"), '不装母版');
        self::assertNull(BloxComponents::find($outer['uuid']), '展开用的临时目录不留下');
    }

    public function testReindexSiteRebuildsUsageFromImportedDocuments(): void
    {
        $component = $this->publishComponent($this->masterJson());
        db()->insert('channels', ['name' => '关于']);
        $page = (string) json_encode(['schema' => 1, 'sections' => $this->pageWith($component['uuid'])]);
        db()->insert('blox_page_drafts', ['page_id' => 1, 'draft_data' => $page]);
        db()->insert('settings', ['key' => 'home_blox_data', 'value' => (string) json_encode(['sections' => $this->pageWith($component['uuid'])])]);
        db()->insert('blox_component_refs', ['component_uuid' => 'cmp_ffffffffffffffff', 'doc_key' => 'page:99', 'ref_count' => 1]);

        self::assertSame(2, BloxComponents::reindexSite());
        self::assertSame(['home', 'page:1'], BloxComponents::usedIn($component['uuid']));
        self::assertSame([], BloxComponents::usedIn('cmp_ffffffffffffffff'), '旧站残留的用量清掉');
    }

    public function testPublishedPageFallbackDoesNotResurrectReferencesRemovedByADraft(): void
    {
        $published = $this->publishComponent($this->masterJson('Published'));
        $draft = $this->publishComponent($this->masterJson('Draft'));
        db()->insert('channels', ['id' => 1, 'name' => 'Imported page']);
        db()->insert('contents', ['channel_id' => 1, 'content_type' => 'blocks', 'blocks_data' => json_encode(['schema'=>1,'sections'=>$this->pageWith($published['uuid'])])]);
        BloxComponents::reindexSite();
        self::assertSame(['page:1'], BloxComponents::usedIn($published['uuid']));

        db()->insert('blox_page_drafts', ['page_id'=>1,'draft_data'=>json_encode(['schema'=>1,'sections'=>$this->pageWith($draft['uuid'])])]);
        BloxComponents::reindexSite();
        self::assertSame([], BloxComponents::usedIn($published['uuid']));
        self::assertSame(['page:1'], BloxComponents::usedIn($draft['uuid']));

        db()->execute('UPDATE blox_page_drafts SET draft_data = ?', ['{"schema":1,"sections":[]}']);
        BloxComponents::reindexSite();
        self::assertSame([], BloxComponents::usedIn($published['uuid']), 'An explicit empty draft takes precedence over published content');
        self::assertSame([], BloxComponents::usedIn($draft['uuid']));

        db()->execute('DELETE FROM blox_page_drafts');
        db()->execute('UPDATE contents SET deleted_at = 1');
        BloxComponents::reindexSite();
        self::assertSame([], BloxComponents::usedIn($published['uuid']), 'Deleted content is not a published fallback');
    }

    // ── 多语言属性 ──────────────────────────────────────────────────

    public function testLocalizablePropsResolvePerLanguageWithFallbacks(): void
    {
        $component = $this->publishComponent($this->masterJson('联系我们', '/contact', [
            ['key' => 'title', 'type' => 'text', 'label' => '标题', 'default' => '联系我们', 'localizable' => true,
                'default_i18n' => ['en' => 'Contact us', 'ja' => 'お問い合わせ', 'xx-bad' => 'nope'],
                'targets' => [['node' => 'e_title', 'field' => 'text']]],
            ['key' => 'link', 'type' => 'url', 'label' => '链接', 'default' => '/contact',
                'default_i18n' => ['en' => '/en/contact'],   // 没开 localizable：按语言默认值不收
                'targets' => [['node' => 'e_btn', 'field' => 'url']]],
        ]));
        $definition = BloxComponents::find($component['uuid']);
        self::assertSame(['en' => 'Contact us', 'ja' => 'お問い合わせ'], $definition['props'][0]['default_i18n']);
        self::assertArrayNotHasKey('default_i18n', $definition['props'][1]);

        // 母版按语言默认
        self::assertSame(['title' => 'Contact us'], BloxComponents::effectiveProps($definition, [], 'en'));
        self::assertSame([], BloxComponents::effectiveProps($definition, [], 'zh-CN'), '没有该语言的默认：用母版默认');
        // 实例值优先于母版按语言默认；实例本语言值再优先
        $data = ['props' => ['title' => '实例标题'], 'props_i18n' => ['ja' => ['title' => '実例']]];
        self::assertSame(['title' => '実例'], BloxComponents::effectiveProps($definition, $data, 'ja'));
        self::assertSame(['title' => '实例标题'], BloxComponents::effectiveProps($definition, $data, 'en'));
    }

    public function testSavingKeepsOnlyLocalizablePerLanguageOverrides(): void
    {
        $component = $this->publishComponent($this->masterJson('标题', '/x', [
            ['key' => 'title', 'type' => 'text', 'default' => 'T', 'localizable' => true, 'targets' => [['node' => 'e_title', 'field' => 'text']]],
            ['key' => 'link', 'type' => 'url', 'default' => '/x', 'targets' => [['node' => 'e_btn', 'field' => 'url']]],
        ]));
        $json = json_encode(['schema' => 1, 'settings' => [], 'sections' => $this->pageWith($component['uuid'], [], [
            'props_i18n' => ['en' => ['title' => 'Hello', 'link' => '/en'], 'bad lang' => ['title' => 'x']],
        ])], JSON_UNESCAPED_UNICODE);
        $data = BloxDocumentPipeline::process((string) $json, 'pg1')['sections'][0]['columns'][0]['elements'][0]['data'];
        self::assertSame(['en' => ['title' => 'Hello']], $data['props_i18n']);
    }

    public function testComponentPackagesKeepTheUuidAndUpdateTheSameMasterOnReimport(): void
    {
        $component = $this->publishComponent($this->masterJson('导出版'));
        $row = bloxTemplateModel()->find($component['id']);
        $json = \BloxTemplateImporter::exportJson($row);
        $package = json_decode($json, true);
        self::assertSame($component['uuid'], $package['component']['uuid']);

        // 目标站没有这个母版：按包里的 uuid 新建（草稿，属性目标仍指得到节点）
        db()->execute('DELETE FROM blox_templates');
        BloxComponents::resetForTests();
        try {
            \BloxTemplateImporter::importJson($json);
            self::fail('没有组件授权不能导入母版');
        } catch (RuntimeException $e) {
            self::assertSame(__('blox_component_license_required'), $e->getMessage());
        }
        $import = static fn (): array => \BloxFeaturePolicy::asTrustedWrite(static fn (): array => \BloxTemplateImporter::importJson($json));
        $imported = $import();
        $created = bloxTemplateModel()->find($imported['id']);
        self::assertSame($component['uuid'], json_decode((string) $created['metadata'], true)['component']['uuid']);
        bloxTemplateModel()->publishDraft($imported['id']);
        BloxComponents::resetForTests();
        self::assertSame(['title', 'link', 'cta'], array_column(BloxComponents::find($component['uuid'])['props'], 'key'));

        // 再导一次：写进同一母版的草稿，不另建
        $again = $import();
        self::assertTrue($again['merged'] ?? false);
        self::assertSame($imported['id'], $again['id']);
        self::assertSame(1, (int) db()->fetchColumn("SELECT COUNT(*) FROM blox_templates WHERE type = 'component'"));
    }
}
