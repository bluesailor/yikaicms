<?php
/**
 * 首页按语言编辑互不干扰（2026-12-03，v2.3.3 与 2.3.4 候选版都能复现）：
 * 常见问题、客户评价、行动号召元素，以及行动号召、关于、客户评价等动态区块的覆盖文字。
 * 在一种语言里改字只影响这一种语言；布局、样式、头像、评分、链接各语言共用；旧数据作为回落保留。
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use BloxDocumentPipeline;
use BloxUnknownKeys;
use HomeBlockTextLocalization;
use HomeCtaContent;
use HomeFaqContent;
use HomeTestimonialsContent;
use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';

final class HomeLanguageIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_test_config'] = [
            'site_lang' => 'zh-CN',
            'enabled_languages' => json_encode(['zh-CN', 'en']),
            'home_cta_title_zh-CN' => '中文行动标题', 'home_cta_title_en' => 'English CTA title',
            'home_cta_desc_zh-CN' => '中文行动描述', 'home_cta_desc_en' => 'English CTA description',
            'home_testimonials_zh-CN' => json_encode([['name' => '王总', 'content' => '中文评价']], JSON_UNESCAPED_UNICODE),
            'home_testimonials_en' => json_encode([['name' => 'Mr Wang', 'content' => 'English review']]),
        ];
        HomeBlockTextLocalization::resetCache();
    }

    protected function tearDown(): void
    {
        $GLOBALS['_test_config'] = [];
        HomeBlockTextLocalization::resetCache();
    }

    /** @param list<array<string,mixed>> $elements @param array<string,mixed> $settings @return array<string,mixed> */
    private static function section(array $elements, array $settings = []): array
    {
        return ['id' => 's', 'type' => 'section', 'settings' => $settings, 'columns' => [['id' => 'c', 'elements' => $elements]]];
    }

    /** @param array<string,mixed> $section @return array<string,mixed> */
    private static function data(array $section, int $index = 0): array
    {
        return $section['columns'][0]['elements'][$index]['data'];
    }

    /** 编辑器的保存链路：各类反转 + 保存管线。 @param array<string,mixed> $view @return array<string,mixed> */
    private static function save(array $view): array
    {
        $json = json_encode([$view], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $json = HomeBlockTextLocalization::fromEditorJson($json);
        $json = HomeCtaContent::fromEditorJson($json);
        $json = HomeTestimonialsContent::fromEditorJson($json);
        $json = HomeFaqContent::fromEditorJson($json);
        return BloxDocumentPipeline::process($json, 'home')['sections'][0];
    }

    public function testUnboundFaqEditedInEnglishOnlyChangesEnglish(): void
    {
        $shared = self::section([['id' => 'f', 'type' => 'accordion', 'data' => ['items' => [
            ['question' => '中文问题', 'answer' => '中文答案'], ['question' => '第二个', 'answer' => '第二答'],
        ]]]]);

        // 未改动保存：不建绑定，只补条目 _id
        $view = HomeFaqContent::forEditor([$shared], 'en')[0];
        self::assertSame('中文问题', self::data($view)['items'][0]['question'], '没有英文时回落显示中文');
        $untouched = self::data(self::save($view));
        self::assertArrayNotHasKey(HomeFaqContent::KEY, $untouched);
        self::assertSame('中文问题', $untouched['items'][0]['question']);

        $view['columns'][0]['elements'][0]['data']['items'][0]['question'] = 'English question';
        $view['columns'][0]['elements'][0]['data']['items'][1]['answer'] = '<p>English <b>answer</b></p><script>x</script>';
        $view['columns'][0]['elements'][0]['data']['items'][1]['answer_format'] = 'html';
        $saved = self::save($view);
        $data = self::data($saved);
        self::assertSame(['中文问题', '中文答案'], [$data['items'][0]['question'], $data['items'][0]['answer']]);
        self::assertSame('第二答', $data['items'][1]['answer']);
        self::assertArrayNotHasKey('answer_format', $data['items'][1], '英文答案的格式不影响中文');
        self::assertSame('zh-CN', $data[HomeFaqContent::KEY]['lang']);

        $en = self::data(HomeFaqContent::localize($saved, 'en'))['items'];
        self::assertSame('English question', $en[0]['question']);
        self::assertSame('<p>English <b>answer</b></p>', $en[1]['answer'], '按语言存的 HTML 答案同样过 HtmlPolicy');
        self::assertSame('html', $en[1]['answer_format']);
        self::assertSame('中文问题', self::data(HomeFaqContent::localize($saved, 'zh-CN'))['items'][0]['question']);
        self::assertSame('中文问题', self::data(HomeFaqContent::localize($saved, 'ja'))['items'][0]['question'], '其它语言仍回落到中文');

        // 再打开英文：显示英文；清空恢复不了中文以外的东西，但在中文里改字不碰英文
        $zh = HomeFaqContent::forEditor([$saved], 'zh-CN')[0];
        $zh['columns'][0]['elements'][0]['data']['items'][0]['question'] = '中文改过的问题';
        $saved = self::save($zh);
        self::assertSame('English question', self::data(HomeFaqContent::localize($saved, 'en'))['items'][0]['question']);
        self::assertSame('中文改过的问题', self::data(HomeFaqContent::localize($saved, 'zh-CN'))['items'][0]['question']);
    }

    public function testCtaElementTextIsPerLanguageAndLinkStaysShared(): void
    {
        $shared = self::section([['id' => 'cta', 'type' => 'cta', 'data' => [
            'title' => '中文标题', 'text' => '中文副文', 'btn_url' => '/contact.html', 'use_home_text' => false,
        ]]]);
        $view = HomeCtaContent::forEditor([$shared], 'en')[0];
        $view['columns'][0]['elements'][0]['data']['title'] = 'English title';
        $view['columns'][0]['elements'][0]['data']['btn_text'] = 'Contact us';   // 共享文档里原本没有
        $view['columns'][0]['elements'][0]['data']['btn_url'] = '/quote.html';  // 链接各语言共用
        $saved = self::save($view);
        $data = self::data($saved);
        self::assertSame(['中文标题', '中文副文', '/quote.html'], [$data['title'], $data['text'], $data['btn_url']]);
        self::assertArrayNotHasKey('btn_text', $data, '英文新填的按钮文字不进共享文档');
        self::assertSame(['title' => 'English title', 'btn_text' => 'Contact us'], $data[HomeCtaContent::KEY]['texts']['en']['data']);

        $en = self::data(HomeCtaContent::localize($saved, 'en'));
        self::assertSame(['English title', '中文副文', 'Contact us'], [$en['title'], $en['text'], $en['btn_text']]);
        self::assertSame($data, self::data(HomeCtaContent::localize($saved, 'zh-CN')));

        // 中文改标题：英文保留自己的标题，副文仍回落中文
        $zh = HomeCtaContent::forEditor([$saved], 'zh-CN')[0];
        $zh['columns'][0]['elements'][0]['data']['title'] = '新的中文标题';
        $zh['columns'][0]['elements'][0]['data']['text'] = '新的中文副文';
        $saved = self::save($zh);
        $en = self::data(HomeCtaContent::localize($saved, 'en'));
        self::assertSame(['English title', '新的中文副文'], [$en['title'], $en['text']]);

        // 画布预览带编辑标记：按编辑语言的显示值原样渲染，不再替换
        $preview = HomeCtaContent::forEditor([$saved], 'en')[0];
        $preview['columns'][0]['elements'][0]['data']['title'] = 'Unsaved English edit';
        self::assertSame('Unsaved English edit', self::data(HomeCtaContent::localize($preview, 'en'))['title']);
    }

    public function testAllDigitItemIdKeepsItsTranslation(): void
    {
        // json_decode 把全数字的键变成整数；这样的 _id 仍要对得上（约 1% 的旧随机 _id 是全数字）
        $shared = self::section([['id' => 'f', 'type' => 'accordion', 'data' => ['items' => [
            ['question' => '中文问题', 'answer' => '中文答案', '_id' => '3933903183'],
        ]]]]);
        $view = HomeFaqContent::forEditor([$shared], 'en')[0];
        self::assertSame('3933903183', self::data($view)['items'][0]['_id']);
        $view['columns'][0]['elements'][0]['data']['items'][0]['answer'] = 'English answer';
        $saved = self::save($view);
        self::assertSame('中文答案', self::data($saved)['items'][0]['answer']);
        self::assertSame('English answer', self::data(HomeFaqContent::localize($saved, 'en'))['items'][0]['answer']);
        self::assertSame('English answer', self::data(HomeFaqContent::forEditor([$saved], 'en')[0])['items'][0]['answer'], '再打开英文仍在');

        // 新生成的 _id 以字母开头
        $fresh = self::data(HomeFaqContent::forEditor([self::section([['id' => 'g', 'type' => 'accordion', 'data' => ['items' => [
            ['question' => 'q', 'answer' => 'a'],
        ]]]])], 'zh-CN')[0])['items'][0]['_id'];
        self::assertMatchesRegularExpression('/^i[0-9a-f]{10}$/', $fresh);
    }

    public function testFollowHomepageCtaIsPerLanguage(): void
    {
        $shared = self::section([['id' => 'cta', 'type' => 'cta', 'data' => [
            'use_home_text' => true, 'title' => '', 'text' => '', 'btn_text' => '', 'btn_url' => '/contact.html',
        ]]]);

        // 英文快捷面板改字 = 关掉跟随并填入英文首页设置（yikay-cta-quick.js）：只关英文的
        $view = HomeCtaContent::forEditor([$shared], 'en')[0];
        self::assertTrue((bool) self::data($view)['use_home_text']);
        $view['columns'][0]['elements'][0]['data'] = array_merge(self::data($view), [
            'use_home_text' => false, 'title' => 'English own CTA', 'text' => 'English CTA description', 'btn_text' => 'Contact',
        ]);
        $saved = self::save($view);
        $data = self::data($saved);
        self::assertTrue((bool) $data['use_home_text'], '中文仍跟随首页设置（保存管线把勾选存成 "1"）');
        self::assertSame('', $data['title']);
        self::assertSame(['use_home_text' => false], $data[HomeCtaContent::KEY]['texts']['en']['flags']);
        $en = self::data(HomeCtaContent::localize($saved, 'en'));
        self::assertSame([false, 'English own CTA'], [(bool) $en['use_home_text'], $en['title']]);
        self::assertTrue((bool) self::data(HomeCtaContent::localize($saved, 'zh-CN'))['use_home_text']);

        // 英文重新打开显示自己的设置；改回跟随 = 和共享值一样，不再单独存
        $view = HomeCtaContent::forEditor([$saved], 'en')[0];
        self::assertFalse((bool) self::data($view)['use_home_text']);
        $view['columns'][0]['elements'][0]['data']['use_home_text'] = true;
        $data = self::data(self::save($view));
        self::assertArrayNotHasKey('flags', $data[HomeCtaContent::KEY]['texts']['en']);

        // 中文（源语言）关掉跟随：英文还没有自己的设置，固定在原来的「跟随」上，英文页面文字不变
        $zh = HomeCtaContent::forEditor([$shared], 'zh-CN')[0];
        $zh['columns'][0]['elements'][0]['data'] = array_merge(self::data($zh), [
            'use_home_text' => false, 'title' => '中文自己的标题', 'text' => '中文副文', 'btn_text' => '咨询',
        ]);
        $saved = self::save($zh);
        $data = self::data($saved);
        self::assertFalse((bool) $data['use_home_text']);
        self::assertSame('中文自己的标题', $data['title']);
        self::assertTrue((bool) self::data(HomeCtaContent::localize($saved, 'en'))['use_home_text'], '英文仍跟随首页设置');

        // 客户端提交的开关值只收布尔
        $tampered = $saved;
        $tampered['columns'][0]['elements'][0]['data'][HomeCtaContent::KEY]['texts']['en']['flags'] = ['use_home_text' => 'yes', 'other' => true];
        self::assertArrayNotHasKey('flags', self::data(self::save($tampered))[HomeCtaContent::KEY]['texts']['en'] ?? []);
    }

    public function testTemplateSeedItemsKeepEachLanguagesDefaultsWhenOneLanguageEdits(): void
    {
        // 与 HomeTestimonialsContent 同一机制；默认条目按语言不同（单测里 __() 只返回键名，这里自带种子）
        $carousel = new class extends \HomeItemListLocalization {
            protected static function bindingKey(): string { return '_qa_seed_i18n'; }
            protected static function editKey(): string { return '_qa_seed_edit'; }
            protected static function elementType(): string { return 'testimonial-carousel'; }
            protected static function itemGroups(): array { return ['name' => ['name'], 'content' => ['content']]; }
            protected static function seedItems(string $language): ?array
            {
                return [
                    ['avatar' => '/a1.svg', 'name' => $language . ' name 1', 'content' => $language . ' review 1', 'rating' => '5'],
                    ['avatar' => '/a2.svg', 'name' => $language . ' name 2', 'content' => $language . ' review 2', 'rating' => '4'],
                ];
            }
        };
        $shared = self::section([['id' => 't', 'type' => 'testimonial-carousel', 'data' => ['layout' => 'grid']]]);
        $view = $carousel::forEditor([$shared], 'en')[0];
        self::assertSame(['en name 1', 'en name 2'], array_column(self::data($view)['items'], 'name'), '英文编辑器显示英文默认条目');
        $view['columns'][0]['elements'][0]['data']['items'][0]['name'] = 'EN edited name';
        $saved = json_decode($carousel::fromEditorJson(json_encode([$view], JSON_THROW_ON_ERROR)), true)[0];

        $data = self::data($saved);
        self::assertSame(['zh-CN name 1', 'zh-CN name 2'], array_column($data['items'], 'name'), '共享文档按源语言（默认语言）落地');
        self::assertSame(['/a1.svg', '/a2.svg'], array_column($data['items'], 'avatar'));
        self::assertSame(['zh-CN name 1', 'zh-CN name 2'], array_column(self::data($carousel::localize($saved, 'zh-CN'))['items'], 'name'));
        self::assertSame(['EN edited name', 'en name 2'], array_column(self::data($carousel::localize($saved, 'en'))['items'], 'name'));
        self::assertSame(['en review 1', 'en review 2'], array_column(self::data($carousel::localize($saved, 'en'))['items'], 'content'));
        self::assertSame(['ja name 1', 'ja name 2'], array_column(self::data($carousel::localize($saved, 'ja'))['items'], 'name'), '其它语言保留自己的默认文字');
    }

    public function testStoredTextsFromTheClientAreCleaned(): void
    {
        $element = ['id' => 'f', 'type' => 'accordion', 'data' => [
            'items' => [['question' => '问', 'answer' => '答', '_id' => 'abcdef12']],
            HomeFaqContent::KEY => ['lang' => 'zh-CN', 'texts' => [
                'en' => ['items' => [
                    'abcdef12' => ['answer' => ['answer' => '<p>ok</p><script>alert(1)</script>', 'answer_format' => 'html'], 'question' => ['question' => ['array']]],
                    '../bad' => ['question' => ['question' => 'x']],
                ], 'settings' => ['title' => ['no'], 'padding' => 'lg']],
                'xx-XX' => ['settings' => ['title' => 'nope']],
            ]],
        ]];
        $saved = self::save(HomeFaqContent::forEditor([self::section([$element])], 'zh-CN')[0]);
        $texts = self::data($saved)[HomeFaqContent::KEY]['texts'];
        self::assertSame(['en' => ['items' => ['abcdef12' => ['answer' => ['answer' => '<p>ok</p>', 'answer_format' => 'html']]]]], $texts);
    }

    public function testDynamicBlockOverridesArePerLanguageWithSharedFallback(): void
    {
        $block = ['id' => 'b', 'type' => 'home-block', 'data' => ['block_type' => 'cta', 'enabled' => true, 'override_button_url' => '/contact.html']];

        // 英文改标题：只记英文；中文仍跟随中文首页设置（覆盖为空）
        $view = HomeBlockTextLocalization::forEditor([self::section([$block])], 'en')[0];
        $view['columns'][0]['elements'][0]['data']['override_title'] = 'English override';
        $view['columns'][0]['elements'][0]['data']['override_button_url'] = '/quote.html';
        $saved = self::save($view);
        $data = self::data($saved);
        self::assertSame('', $data['override_title'], '共享层只留空串（跟随首页设置），英文文字不进去');
        self::assertSame('/quote.html', $data['override_button_url'], '链接各语言共用');
        self::assertSame(['en' => ['override_title' => 'English override']], $data[HomeBlockTextLocalization::KEY]);
        self::assertSame('English override', HomeBlockTextLocalization::resolve($data, 'en')['override_title']);
        self::assertSame('', HomeBlockTextLocalization::resolve($data, 'zh-CN')['override_title'], '中文跟随中文首页设置');

        // 中文改标题：英文保留自己的
        $zh = HomeBlockTextLocalization::forEditor([$saved], 'zh-CN')[0];
        $zh['columns'][0]['elements'][0]['data']['override_title'] = '中文覆盖';
        $data = self::data(self::save($zh));
        self::assertSame('中文覆盖', HomeBlockTextLocalization::resolve($data, 'zh-CN')['override_title']);
        self::assertSame('English override', HomeBlockTextLocalization::resolve($data, 'en')['override_title']);

        // 英文清空：回到英文首页设置
        $en = HomeBlockTextLocalization::forEditor([self::section([['id' => 'b', 'type' => 'home-block', 'data' => $data]])], 'en')[0];
        self::assertSame('English override', self::data($en)['override_title']);
        $en['columns'][0]['elements'][0]['data']['override_title'] = '';
        $data = self::data(self::save($en));
        self::assertSame(['zh-CN' => ['override_title' => '中文覆盖']], $data[HomeBlockTextLocalization::KEY]);
        self::assertSame('', HomeBlockTextLocalization::resolve($data, 'en')['override_title'], '英文回到英文首页设置');
    }

    public function testInheritedFieldsWithoutSharedValueStayEmptyAfterSave(): void
    {
        // 旧文档没有这些字段；编辑器清成空串（跟随首页设置）后只改标题：其它字段仍是空串，不被删、不被写进共享层
        $block = ['id' => 'b', 'type' => 'home-block', 'data' => ['block_type' => 'about', 'enabled' => true]];
        $view = HomeBlockTextLocalization::forEditor([self::section([$block])], 'zh-CN')[0];
        $edited = &$view['columns'][0]['elements'][0]['data'];
        $edited['override_content'] = '';
        $edited['override_button_text'] = '';
        $edited['override_title'] = '只在草稿里的标题';
        unset($edited);
        $data = self::data(self::save($view));
        self::assertSame('', $data['override_content']);
        self::assertSame('', $data['override_button_text']);
        self::assertSame('', $data['override_title'], '本语言的文字不进共享层');
        self::assertArrayNotHasKey('override_description', $data, '没提交的字段不凭空出现');
        self::assertSame(['zh-CN' => ['override_title' => '只在草稿里的标题']], $data[HomeBlockTextLocalization::KEY]);
        self::assertSame('', HomeBlockTextLocalization::resolve($data, 'en')['override_title']);

        $reopened = self::data(HomeBlockTextLocalization::forEditor([self::section([['id' => 'b', 'type' => 'home-block', 'data' => $data]])], 'zh-CN')[0]);
        self::assertSame('只在草稿里的标题', $reopened['override_title']);
        self::assertSame('', $reopened['override_content']);
    }

    public function testSharedOverrideStaysTheFallbackButAConvertedCopyOfAnotherLanguageIsNot(): void
    {
        // 共享覆盖文字是站长写的：没有自己文字的语言照旧显示它；清空则只这一种语言改回首页设置
        $own = ['block_type' => 'cta', 'override_description' => 'Shared wording'];
        self::assertSame('Shared wording', HomeBlockTextLocalization::resolve($own, 'en')['override_description']);
        $view = HomeBlockTextLocalization::forEditor([self::section([['id' => 'b', 'type' => 'home-block', 'data' => $own]])], 'en')[0];
        $view['columns'][0]['elements'][0]['data']['override_description'] = '';
        $data = self::data(self::save($view));
        self::assertSame('Shared wording', $data['override_description']);
        self::assertSame('', HomeBlockTextLocalization::resolve($data, 'en')['override_description']);
        self::assertSame('Shared wording', HomeBlockTextLocalization::resolve($data, 'zh-CN')['override_description']);

        // 经典首页转换时抄进来的中文设置值：英文用英文设置，中文不变
        $baked = ['block_type' => 'cta', 'override_title' => '中文行动标题', 'override_description' => '中文行动描述'];
        self::assertSame('', HomeBlockTextLocalization::resolve($baked, 'en')['override_title']);
        self::assertSame('', HomeBlockTextLocalization::resolve($baked, 'en')['override_description']);
        self::assertSame('中文行动标题', HomeBlockTextLocalization::resolve($baked, 'zh-CN')['override_title']);
        $editor = self::data(HomeBlockTextLocalization::forEditor([self::section([['id' => 'b', 'type' => 'home-block', 'data' => $baked]])], 'en')[0]);
        self::assertSame('', $editor['override_title'], '英文面板不显示抄来的中文');

        $testimonials = ['block_type' => 'testimonials', 'testimonial_items' => [['name' => '王总', 'content' => '中文评价']]];
        self::assertArrayNotHasKey('testimonial_items', HomeBlockTextLocalization::resolve($testimonials, 'en'));
        self::assertSame($testimonials, HomeBlockTextLocalization::resolve($testimonials, 'zh-CN'));
        $custom = ['block_type' => 'testimonials', 'testimonial_items' => [['name' => 'Someone', 'content' => 'Hand-picked']]];
        self::assertSame($custom, HomeBlockTextLocalization::resolve($custom, 'en'), '站长自己的列表仍各语言共用');
    }

    public function testWiring(): void
    {
        foreach ([HomeCtaContent::KEY, HomeCtaContent::EDIT_KEY, HomeBlockTextLocalization::KEY, HomeBlockTextLocalization::EDIT_KEY] as $key) {
            self::assertContains($key, BloxUnknownKeys::RESERVED);
        }
        $renderer = (string) file_get_contents(ROOT_PATH . '/includes/builder/HomeBloxRenderer.php');
        self::assertStringContainsString('$section = HomeCtaContent::localize($section);', $renderer);
        $context = (string) file_get_contents(ROOT_PATH . '/includes/builder/HomeBloxRenderContext.php');
        self::assertStringContainsString('HomeBlockTextLocalization::resolve(', $context);
        $document = (string) file_get_contents(ROOT_PATH . '/includes/builder/HomeBloxDocument.php');
        foreach (['HomeCtaContent::forEditor(', 'HomeBlockTextLocalization::forEditor(', 'HomeCtaContent::fromEditorJson(', 'HomeBlockTextLocalization::fromEditorJson('] as $call) {
            self::assertStringContainsString($call, $document);
        }
    }
}
