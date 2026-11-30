<?php
/**
 * Blox 首页多语言（2026-11-30 交接单）：
 * - 本地恢复副本按首页编辑语言隔离，旧的不带语言的副本只在来源确定时迁移；
 * - 简体站点的繁体视图：画布与前台一样输出繁体、<html lang="zh-TW">，源文不变，画布不做内联改字；
 * - 关于区块自带的 CTA 渲染时留在当前语言（含繁体视图），自定义外链、锚点与明确指定的语言前缀不变。
 */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';
require_once ROOT_PATH . '/includes/lang_url.php';

final class BloxHomeMultilingualTest extends TestCase
{
    private mixed $previous;
    private bool $created = false;

    protected function setUp(): void
    {
        $this->previous = $GLOBALS['yikai_config_runtime_overrides'] ?? null;
        $GLOBALS['yikai_config_runtime_overrides'] = [
            'site_lang' => 'zh-CN', 'url_mode' => 'pretty',
            'home_about_title' => '关于我们', 'home_about_content' => '公司简介正文',
            'home_about_button' => '了解更多', 'home_about_link' => '/about.html',
        ];
        $this->created = !db()->tableExists('channels');
        if ($this->created) {
            db()->execute('CREATE TABLE channels (id INTEGER PRIMARY KEY, slug TEXT, status INTEGER)');
        }
    }

    protected function tearDown(): void
    {
        if ($this->created) {
            db()->execute('DROP TABLE channels');
        }
        if ($this->previous === null) {
            unset($GLOBALS['yikai_config_runtime_overrides']);
        } else {
            $GLOBALS['yikai_config_runtime_overrides'] = $this->previous;
        }
    }

    private function source(string $path): string
    {
        return (string) file_get_contents(ROOT_PATH . '/' . $path);
    }

    /** @param array<string,mixed> $section */
    private function aboutButtonUrl(array $section): string
    {
        foreach ($section['columns'][0]['elements'] as $element) {
            if (($element['type'] ?? '') === 'button') {
                return (string) $element['data']['url'];
            }
        }
        self::fail('About section has no button');
    }

    /** @return array<string,mixed> */
    private function aboutSectionWithUrl(string $url): array
    {
        $section = HomeAboutContent::toSection([], 'home_s_1');
        foreach ($section['columns'][0]['elements'] as $index => $element) {
            if (($element['type'] ?? '') === 'button') {
                $section['columns'][0]['elements'][$index]['data']['url'] = $url;
            }
        }
        return $section;
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAboutCtaKeepsTheTraditionalViewLocaleWithoutChangingStoredOrEditorValues(): void
    {
        define('SITE_LANG', 'zh-TW');
        $section = HomeAboutContent::toSection([], 'home_s_1');
        self::assertSame('/about.html', $this->aboutButtonUrl($section));
        $before = json_encode($section, JSON_THROW_ON_ERROR);

        self::assertSame('/zh-TW/about.html', $this->aboutButtonUrl(HomeAboutLocalization::localize($section)));
        // 面板与保存走存储值，不能把带前缀的地址写回共享文档
        self::assertSame('/about.html', $this->aboutButtonUrl(HomeAboutLocalization::localize($section, true)));
        self::assertSame($before, json_encode($section, JSON_THROW_ON_ERROR));
        // 已本地化的结果再处理一次不变
        $localized = HomeAboutLocalization::localize($section);
        self::assertSame($localized, HomeAboutLocalization::localize($localized));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAboutCtaPreservesExternalAnchorAndExplicitLanguageDestinations(): void
    {
        define('SITE_LANG', 'zh-TW');
        foreach (['https://example.com/about', '#contact', '/en/about.html', '//cdn.example.com/x.html', '/uploads/company.pdf', 'mailto:hi@example.com'] as $url) {
            self::assertSame($url, $this->aboutButtonUrl(HomeAboutLocalization::localize($this->aboutSectionWithUrl($url))), $url);
        }
        self::assertSame('/zh-TW/products.html?x=1#top', $this->aboutButtonUrl(
            HomeAboutLocalization::localize($this->aboutSectionWithUrl('/products.html?x=1#top'))
        ));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnlyTheBuiltInAboutButtonIsLocalized(): void
    {
        define('SITE_LANG', 'zh-TW');
        $section = $this->aboutSectionWithUrl('/about.html');
        $section['columns'][0]['id'] = 'customer-column';
        self::assertSame('/about.html', $this->aboutButtonUrl(HomeAboutLocalization::localize($section)));
    }

    public function testDefaultLanguageAboutCtaIsUnchanged(): void
    {
        if (defined('SITE_LANG')) {
            self::markTestSkipped('SITE_LANG already fixed in this process');
        }
        self::assertSame('/about.html', $this->aboutButtonUrl(HomeAboutLocalization::localize(HomeAboutContent::toSection([], 'home_s_1'))));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCanvasConvertsOnlyTheDerivedTraditionalView(): void
    {
        define('SITE_LANG', 'zh-TW');
        require_once ROOT_PATH . '/includes/builder/BloxCanvasPreview.php';
        require_once ROOT_PATH . '/includes/i18n/S2T.php';
        if (!S2T::available()) {
            self::markTestSkipped('Traditional Chinese conversion maps are not installed');
        }
        self::assertTrue(bloxCanvasTraditionalView());
        self::assertSame('zh-TW', displayLang());
        self::assertSame('zh-CN', siteLang());
        // 站点默认语言本身就是繁体：数据就是繁体，不转换
        $GLOBALS['yikai_config_runtime_overrides']['site_lang'] = 'zh-TW';
        self::assertFalse(bloxCanvasTraditionalView());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCanvasLeavesOtherLanguagesAndRtlDirectionAlone(): void
    {
        define('SITE_LANG', 'ar');
        require_once ROOT_PATH . '/includes/builder/BloxCanvasPreview.php';
        self::assertFalse(bloxCanvasTraditionalView());
        self::assertTrue(LanguageRegistry::isRtl(displayLang()));
    }

    public function testCanvasOutputFollowsTheVisitorLocaleAndNeverEditsConvertedText(): void
    {
        $canvas = $this->source('includes/builder/BloxCanvasPreview.php');
        self::assertStringContainsString('<html lang="\' . htmlspecialchars(displayLang()) . \'"\' . htmlDirAttr(displayLang())', $canvas);
        self::assertStringNotContainsString('htmlspecialchars(siteLang()) . \'"\' . htmlDirAttr(siteLang())', $canvas);
        // 转换只作用于页面内容与内容脚本，编辑器画布脚本（后台界面语言）不转
        self::assertMatchesRegularExpression('/if \(\$traditionalView\) \{\s*(?:\/\/[^\n]*\n\s*)*\$body = S2T::convert\(\$body\);\s*\$previewScripts = S2T::convert\(\$previewScripts\);\s*\}/', $canvas);
        self::assertStringNotContainsString('S2T::convert($bloxInject)', $canvas);
        // 繁体视图不进入画布内联编辑：转换后的文字不能写回简体源文
        self::assertStringContainsString('if (!node || traditionalView) return false;', $canvas);
        self::assertStringContainsString("'__YK_TRADITIONAL_VIEW__' => \$traditionalView ? 'true' : 'false'", $canvas);
    }

    public function testHomeRecoveryKeyIsScopedByEditingLanguage(): void
    {
        $editor = $this->source('admin/blox_editor.php');
        self::assertStringContainsString("\$recoveryScope = 'home:' . \$homeEditorLanguage;", $editor);
        self::assertStringContainsString("\$recoveryKey .= ':' . \$homeEditorLanguage;", $editor);
        // 旧键只在只启用一种语言、且就是当前编辑语言时才视为来源确定
        self::assertStringContainsString('count($homeRecoveryLanguages) === 1 && (string) $homeRecoveryLanguages[0] === $homeEditorLanguage', $editor);
        $methods = $this->source('admin/blox_editor/partials/editor-core-methods.php');
        self::assertStringContainsString('scope: this.recoveryScope || "",', $methods);
        self::assertStringContainsString('recovery.adoptLegacy(this.legacyRecoveryKey, this.legacyRecoveryScope || "");', $methods);
        $runtime = $this->source('assets/js/yikay-editor-runtime.js');
        self::assertStringContainsString('recovery.adoptLegacy(this.legacyRecoveryKey, this.legacyRecoveryScope || "");', $runtime);
    }
}
