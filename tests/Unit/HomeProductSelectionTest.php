<?php
/**
 * 首页产品手动选择与排序（2.4.0 路线图 4.5 第 7 项，移植自 7840cf88）与首页按语言编辑（HomeLanguageIsolationTest）放在一起：
 * 选品按语言各存一份，改一种语言不碰别的语言的选择，也不碰行动号召、常见问题等按语言存的文字；
 * 没有选品的旧区块、别的区块类型、不认识的语言都按自动展示处理。前台顺序见 tests/e2e/blox-home-product-order.spec.js。
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use BloxDocumentPipeline;
use BloxUnknownKeys;
use HomeBlockTextLocalization;
use HomeBloxBlockSchema;
use HomeCtaContent;
use HomeFaqContent;
use HomeTestimonialsContent;
use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';

final class HomeProductSelectionTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_test_config'] = [
            'site_lang' => 'zh-CN',
            'enabled_languages' => json_encode(['zh-CN', 'en']),
            'home_cta_title_zh-CN' => '中文行动标题', 'home_cta_title_en' => 'English CTA title',
        ];
        HomeBlockTextLocalization::resetCache();
    }

    protected function tearDown(): void
    {
        $GLOBALS['_test_config'] = [];
        HomeBlockTextLocalization::resetCache();
    }

    public function testSelectionIsNormalizedPerRegisteredLanguage(): void
    {
        $many = array_map(static fn (int $i): string => 'p-' . $i, range(1, HomeBloxBlockSchema::MAX_ITEMS + 5));
        $block = HomeBloxBlockSchema::normalize(['block_type' => 'channel:5', 'enabled' => true, 'product_selection' => [
            'zh-CN' => ['manual' => true, 'slugs' => ['beta', 'alpha', 'beta', '', 'has space', 7, str_repeat('x', 256)]],
            'en' => ['manual' => false, 'slugs' => []],          // 自动且没选：不留
            'ja' => ['manual' => 'yes', 'slugs' => $many],        // manual 只认 true；选过的顺序保留、截到上限
            'xx' => ['manual' => true, 'slugs' => ['alpha']],     // 不认识的语言
        ]]);
        self::assertSame([
            'zh-CN' => ['manual' => true, 'slugs' => ['beta', 'alpha']],
            'ja' => ['manual' => false, 'slugs' => array_slice($many, 0, HomeBloxBlockSchema::MAX_ITEMS)],
        ], $block['product_selection']);

        $empty = HomeBloxBlockSchema::normalize(['block_type' => 'channel:5', 'product_selection' => ['en' => ['manual' => false]]]);
        self::assertArrayNotHasKey('product_selection', $empty);
        $other = HomeBloxBlockSchema::normalize(['block_type' => 'cta', 'product_selection' => ['zh-CN' => ['manual' => true, 'slugs' => ['a']]]]);
        self::assertArrayNotHasKey('product_selection', $other, '只有栏目区块有选品');
        $legacy = HomeBloxBlockSchema::normalize(['block_type' => 'channel:5', 'sort' => 'recommend', 'limit' => 4]);
        self::assertArrayNotHasKey('product_selection', $legacy, '旧区块不会凭空多出选品');
        self::assertSame(['recommend', 4], [$legacy['sort'], $legacy['limit']], '旧的自动配置原样');
    }

    public function testEditingOneLanguageKeepsTheOtherSelectionAndPerLanguageText(): void
    {
        $shared = ['id' => 's', 'type' => 'section', 'settings' => [], 'columns' => [['id' => 'c', 'elements' => [
            ['id' => 'p', 'type' => 'home-block', 'data' => ['block_type' => 'channel:5', 'enabled' => true,
                'product_selection' => ['zh-CN' => ['manual' => true, 'slugs' => ['beta', 'alpha']]]]],
            ['id' => 'cta', 'type' => 'home-block', 'data' => ['block_type' => 'cta', 'enabled' => true, 'override_title' => '中文共享标题',
                HomeBlockTextLocalization::KEY => ['en' => ['override_title' => 'English own title']]]],
            ['id' => 'f', 'type' => 'accordion', 'data' => ['items' => [['_id' => 'q1', 'question' => '中文问题', 'answer' => '中文答案']]]],
        ]]]];
        $before = self::save($shared);

        // 英文编辑器：显示英文文字；改英文的选品与英文标题
        $view = HomeBlockTextLocalization::forEditor(HomeFaqContent::forEditor([$before], 'en'), 'en')[0];
        self::assertSame('English own title', $view['columns'][0]['elements'][1]['data']['override_title']);
        $view['columns'][0]['elements'][0]['data']['product_selection']['en'] = ['manual' => true, 'slugs' => ['beta-en']];
        $view['columns'][0]['elements'][1]['data']['override_title'] = 'English edited title';
        $after = self::save($view);

        $product = $after['columns'][0]['elements'][0]['data'];
        self::assertSame([
            'zh-CN' => ['manual' => true, 'slugs' => ['beta', 'alpha']],
            'en' => ['manual' => true, 'slugs' => ['beta-en']],
        ], $product['product_selection']);
        $cta = $after['columns'][0]['elements'][1]['data'];
        self::assertSame('中文共享标题', $cta['override_title'], '中文共享标题不变');
        self::assertSame('English edited title', HomeBlockTextLocalization::resolve($cta, 'en')['override_title']);
        self::assertSame('中文共享标题', HomeBlockTextLocalization::resolve($cta, 'zh-CN')['override_title']);
        $faq = $after['columns'][0]['elements'][2]['data'];
        self::assertSame(['中文问题', '中文答案'], [$faq['items'][0]['question'], $faq['items'][0]['answer']], '常见问题原样');
        self::assertArrayNotHasKey(HomeFaqContent::KEY, $faq, '没改常见问题就不建按语言的副本');

        // 再在简中里把选品改回自动：英文的选择留着，简中只留「自动」不留旧顺序以外的东西
        $zh = HomeBlockTextLocalization::forEditor(HomeFaqContent::forEditor([$after], 'zh-CN'), 'zh-CN')[0];
        $zh['columns'][0]['elements'][0]['data']['product_selection']['zh-CN']['manual'] = false;
        $final = self::save($zh)['columns'][0]['elements'][0]['data']['product_selection'];
        self::assertSame(['manual' => false, 'slugs' => ['beta', 'alpha']], $final['zh-CN'], '切回自动时保留选过的顺序，再切手动可以接着用');
        self::assertSame(['manual' => true, 'slugs' => ['beta-en']], $final['en']);
    }

    public function testWiring(): void
    {
        self::assertContains('product_selection', BloxUnknownKeys::RESERVED, '核心键：不记进未知键观测日志');
        $context = (string) file_get_contents(ROOT_PATH . '/includes/builder/HomeBloxRenderContext.php');
        self::assertStringContainsString("\$block['product_selection'][siteLang()]", $context, '前台按当前语言取选品');
        self::assertStringContainsString('productModel()->getPublishedHomeSelection($selection[\'slugs\'])', $context);
        $model = (string) file_get_contents(ROOT_PATH . '/includes/models/ProductModel.php');
        self::assertSame(2, substr_count($model, "isMultiLangEnabled('products')) {\n            \$where .= "), '搜索与取数都按语言过滤，与 getList 同一规则');
        $panel = (string) file_get_contents(ROOT_PATH . '/assets/js/yikay-home-content-panel.js');
        self::assertStringContainsString('[lang]: { manual: manual, slugs: slugs }', $panel, '编辑器只写编辑语言那一份');
        $editor = (string) file_get_contents(ROOT_PATH . '/admin/blox_editor.php');
        self::assertStringContainsString("homeProductLanguage: <?= json_encode(\$isHomeBlox ? siteLang() : ''", $editor, '编辑语言与 editorSections() 同为 siteLang()');
    }

    /** 编辑器的保存链路（与 HomeLanguageIsolationTest 相同）。 @param array<string,mixed> $view @return array<string,mixed> */
    private static function save(array $view): array
    {
        $json = json_encode([$view], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $json = HomeBlockTextLocalization::fromEditorJson($json);
        $json = HomeCtaContent::fromEditorJson($json);
        $json = HomeTestimonialsContent::fromEditorJson($json);
        $json = HomeFaqContent::fromEditorJson($json);
        // 保存管线本身不碰 product_selection（见 testPipelineKeepsTheSelectionAsSubmitted）；这里只走按语言的反转。
        // 不走管线是因为无数据库的单测里没有栏目，block_type 下拉会把 channel:5 收回默认值。
        $section = json_decode($json, true, 512, JSON_THROW_ON_ERROR)[0];
        // 存盘时不归一选品（与移植前相同），渲染时归一：这里按渲染同一规则看结果
        foreach ($section['columns'][0]['elements'] as &$element) {
            if (($element['type'] ?? '') === 'home-block' && isset($element['data']['product_selection'])) {
                $element['data']['product_selection'] = HomeBloxBlockSchema::normalize($element['data'])['product_selection'] ?? null;
            }
        }
        unset($element);
        return $section;
    }

    public function testPipelineKeepsTheSelectionAsSubmitted(): void
    {
        $selection = ['zh-CN' => ['manual' => true, 'slugs' => ['beta', 'alpha']], 'en' => ['manual' => false, 'slugs' => ['beta-en']]];
        $json = json_encode([['id' => 's', 'type' => 'section', 'settings' => [], 'columns' => [['id' => 'c', 'elements' => [
            ['id' => 'p', 'type' => 'home-block', 'data' => ['block_type' => 'channel:5', 'enabled' => true, 'product_selection' => $selection]],
        ]]]]], JSON_THROW_ON_ERROR);
        $data = BloxDocumentPipeline::process($json, 'home')['sections'][0]['columns'][0]['elements'][0]['data'];
        self::assertSame($selection, $data['product_selection']);
    }
}
