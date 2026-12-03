<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';

/**
 * 首页「公司介绍」转成普通元素后按语言编辑：一种语言的保存不能改动另一种语言显示的文字。
 * 两个已复现的覆盖：改源语言正文后英文绑定失效、改正在回落显示中文的英文时写进共享正文。
 */
final class HomeAboutCrossLanguageEditTest extends TestCase
{
    private mixed $previous;
    private bool $created;

    protected function setUp(): void
    {
        $this->previous = $GLOBALS['yikai_config_runtime_overrides'] ?? null;
        $GLOBALS['yikai_config_runtime_overrides'] = [
            'site_lang' => 'zh-CN', 'home_about_title' => '原始标题', 'home_about_content' => '原始正文',
            'home_about_tag_title' => '原始徽章', 'home_about_tag_desc' => '原始说明',
            'home_about_button' => '了解更多', 'home_about_link' => '/company.html',
            'home_about_title_en' => 'English title', 'home_about_content_en' => 'English body',
            'home_about_button_en' => 'Learn more', 'home_about_tag_desc_en' => 'English caption',
            'home_about_content_ja' => 'Japanese body',
        ];
        $this->created = !db()->tableExists('channels');
        if ($this->created) {
            db()->execute('CREATE TABLE channels (id INTEGER PRIMARY KEY, slug TEXT, status INTEGER)');
        }
    }

    protected function tearDown(): void
    {
        if ($this->created) { db()->execute('DROP TABLE channels'); }
        if ($this->previous === null) { unset($GLOBALS['yikai_config_runtime_overrides']); }
        else { $GLOBALS['yikai_config_runtime_overrides'] = $this->previous; }
    }

    /** 编辑器的整轮：按当前语言打开 → 改 → 经保存管线落库（与 HomeBloxDocument::prepareDocument 同序）。 */
    private static function edit(array $section, callable $change): array
    {
        $view = HomeAboutLocalization::forEditor([$section])[0];
        $change($view);
        return HomeAboutLocalization::fromEditor(BloxDocumentPipeline::process(
            HomeAboutLocalization::markEditorChanges(json_encode([$view], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))
        )['sections'])[0];
    }

    private static function lang(string $lang): void
    {
        $GLOBALS['yikai_config_runtime_overrides']['site_lang'] = $lang;
    }

    private static function body(array $section): string
    {
        return (string) $section['columns'][0]['elements'][2]['data']['html'];
    }

    private static function title(array $section): string
    {
        return (string) $section['columns'][0]['elements'][0]['data']['text'];
    }

    private static function converted(): array
    {
        return BloxDocumentPipeline::process(json_encode([HomeAboutContent::toSection([], 'home_s_1')], JSON_THROW_ON_ERROR))['sections'][0];
    }

    private static function legacy(): array
    {
        // 旧版本转换器存下的快照：已过保存管线，但元素上没有写作语言记录
        $section = BloxDocumentPipeline::process(json_encode([HomeAboutContent::toSection([], 'about_1f590307e82e')], JSON_THROW_ON_ERROR))['sections'][0];
        $strip = static function (array $element) use (&$strip): array {
            unset($element['data'][HomeAboutLocalization::KEY]);
            foreach ($element['data']['children'] ?? [] as $i => $child) {
                $element['data']['children'][$i] = $strip($child);
            }
            return $element;
        };
        foreach ($section['columns'] as &$column) { $column['elements'] = array_map($strip, $column['elements']); }
        unset($column);
        return $section;
    }

    public function testEditingTheSourceLanguageKeepsTranslationsAndOverridesOfOtherLanguages(): void
    {
        $section = self::converted();
        self::lang('en');
        $section = self::edit($section, static function (array &$view): void {
            $view['columns'][0]['elements'][0]['data']['text'] = 'Who we are';
        });
        self::assertSame('原始标题', self::title($section), '英文改标题只进英文覆盖');

        self::lang('zh-CN');
        $layout = [$section['settings'], array_column($section['columns'], 'span'), array_column($section['columns'], 'id')];
        $saved = self::edit($section, static function (array &$view): void {
            $view['columns'][0]['elements'][0]['data']['text'] = '新的中文标题';
            $view['columns'][0]['elements'][2]['data']['html'] = '<p class="text-lg leading-relaxed">新的中文正文</p>';
        });
        self::assertSame($layout, [$saved['settings'], array_column($saved['columns'], 'span'), array_column($saved['columns'], 'id')]);
        $zh = HomeAboutLocalization::localize($saved);
        self::assertSame('新的中文标题', self::title($zh));
        self::assertStringContainsString('>新的中文正文<', self::body($zh));

        self::lang('en');
        $en = HomeAboutLocalization::localize($saved);
        self::assertSame('Who we are', self::title($en), '英文覆盖不受中文编辑影响');
        self::assertStringContainsString('>English body<', self::body($en), '英文正文仍取英文译文');
        self::assertStringNotContainsString('新的中文正文', self::body($en));
        self::assertSame('Who we are', self::title(HomeAboutLocalization::forEditor([$saved])[0]), '英文编辑器显示的也不变');

        self::lang('ja');
        self::assertStringContainsString('>Japanese body<', self::body(HomeAboutLocalization::localize($saved)));

        // 之后再改英文：中文与共享正文都不动
        self::lang('en');
        $again = self::edit($saved, static function (array &$view): void {
            self::assertStringContainsString('English body', $view['columns'][0]['elements'][2]['data']['html']);
            $view['columns'][0]['elements'][2]['data']['html'] = '<p class="text-lg leading-relaxed">Our English story</p>';
        });
        self::assertSame(self::body($saved), self::body($again));
        self::assertStringContainsString('Our English story', self::body(HomeAboutLocalization::localize($again)));
        self::lang('zh-CN');
        self::assertStringContainsString('>新的中文正文<', self::body(HomeAboutLocalization::localize($again)));
        self::assertSame('新的中文标题', self::title(HomeAboutLocalization::localize($again)));

        // 中文再改一次（第二次源语言编辑）：英文仍不变
        $third = self::edit($again, static function (array &$view): void {
            $view['columns'][0]['elements'][2]['data']['html'] = '<p class="text-lg leading-relaxed">第三版中文</p>';
        });
        self::lang('en');
        self::assertStringContainsString('Our English story', self::body(HomeAboutLocalization::localize($third)));
    }

    public function testEditingALanguageThatFallsBackToTheSourceSavesThatLanguageOnly(): void
    {
        unset($GLOBALS['yikai_config_runtime_overrides']['home_about_content_en']);
        $section = self::converted();
        self::lang('en');
        $view = HomeAboutLocalization::forEditor([$section])[0];
        self::assertStringContainsString('>原始正文<', self::body($view), '没有英文正文时回落显示中文');
        self::assertSame($section, self::edit($section, static function (): void {}), '未改动保存不改文档');

        $saved = self::edit($section, static function (array &$view): void {
            $view['columns'][0]['elements'][2]['data']['html'] = '<p class="text-lg leading-relaxed">First English body</p>';
        });
        self::assertSame(self::body($section), self::body($saved), '共享正文仍是中文');
        self::assertStringContainsString('First English body', self::body(HomeAboutLocalization::localize($saved)));
        self::assertStringContainsString('First English body', self::body(HomeAboutLocalization::forEditor([$saved])[0]));

        self::lang('zh-CN');
        self::assertStringContainsString('>原始正文<', self::body(HomeAboutLocalization::localize($saved)));
        self::lang('ja');
        self::assertStringContainsString('>Japanese body<', self::body(HomeAboutLocalization::localize($saved)));
    }

    public function testEnglishEditOfAFieldTheSourceAlreadyRewroteStaysEnglish(): void
    {
        // 旧版本里中文改过的正文（与绑定原文不同）：英文回落显示这段中文；英文编辑不能写回共享正文。
        $section = self::converted();
        $section['columns'][0]['elements'][2]['data']['html'] = '<p class="text-lg leading-relaxed">客户改过的中文</p>';
        self::lang('en');
        self::assertStringContainsString('客户改过的中文', self::body(HomeAboutLocalization::localize($section)));
        $saved = self::edit($section, static function (array &$view): void {
            $view['columns'][0]['elements'][2]['data']['html'] = '<p class="text-lg leading-relaxed">Customer English</p>';
        });
        self::assertSame(self::body($section), self::body($saved));
        self::assertStringContainsString('Customer English', self::body(HomeAboutLocalization::localize($saved)));
        self::lang('zh-CN');
        self::assertStringContainsString('客户改过的中文', self::body(HomeAboutLocalization::localize($saved)));
    }

    public function testEditorRoundTripCannotSmuggleUnsanitizedSharedHtml(): void
    {
        $section = self::converted();
        self::lang('en');
        $saved = self::edit($section, static function (array &$view): void {
            $view['columns'][0]['elements'][2]['data'][HomeAboutLocalization::EDIT_KEY]['shared']['html'] = '<p onclick="alert(1)">x</p><script>alert(1)</script>';
        });
        self::assertStringNotContainsString('<script', self::body($saved));
        self::assertStringNotContainsString('onclick', self::body($saved));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testUpgradedHomepageSourceEditKeepsTheEnglishTranslation(): void
    {
        $section = self::legacy();
        $saved = self::edit($section, static function (array &$view): void {
            $view['columns'][0]['elements'][2]['data']['html'] = '<p class="text-lg leading-relaxed">升级后改的中文</p>';
        });
        self::assertStringContainsString('升级后改的中文', self::body($saved));
        self::assertArrayNotHasKey(HomeAboutLocalization::KEY, $saved['columns'][0]['elements'][0]['data'], '未改的元素保持旧快照原样');
        $unchanged = self::edit($section, static function (): void {});
        self::assertSame($section, $unchanged, '旧快照未改动保存不改文档');
        define('SITE_LANG', 'en');
        $en = HomeAboutLocalization::localize($saved);
        self::assertStringContainsString('>English body<', self::body($en));
        self::assertSame('English title', self::title($en));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testUpgradedHomepageEnglishFallbackEditDoesNotTouchTheSharedBody(): void
    {
        unset($GLOBALS['yikai_config_runtime_overrides']['home_about_content_en']);
        $section = self::legacy();
        define('SITE_LANG', 'en');
        self::assertStringContainsString('>原始正文<', self::body(HomeAboutLocalization::forEditor([$section])[0]));
        self::assertSame($section, self::edit($section, static function (): void {}), '未改动保存不改文档');
        $saved = self::edit($section, static function (array &$view): void {
            $view['columns'][0]['elements'][2]['data']['html'] = '<p class="text-lg leading-relaxed">English after upgrade</p>';
        });
        self::assertSame(self::body($section), self::body($saved), '共享正文仍是中文');
        self::assertSame('zh-CN', $saved['columns'][0]['elements'][2]['data'][HomeAboutLocalization::KEY]['lang']);
        self::assertStringContainsString('English after upgrade', self::body(HomeAboutLocalization::localize($saved)));
    }
}
