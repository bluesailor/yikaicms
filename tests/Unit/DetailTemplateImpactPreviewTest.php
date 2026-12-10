<?php
/**
 * 第四轮影响范围预览的纯函数部分：分组与分页合并。真实扫描、权限与链接由 e2e 覆盖。
 */
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DetailTemplateImpactPreviewTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once ROOT_PATH . '/includes/builder/detail-editor-bootstrap.php';
    }

    public function testGroupsSeparateWinningTiedLosingAndExcludedContent(): void
    {
        $this->assertSame('won', DetailTemplateImpactPreview::group('matched', 'won'));
        $this->assertSame('won', DetailTemplateImpactPreview::group('matched', 'native'), '命中但输出主题默认也是本模板决定的');
        $this->assertSame('conflicted', DetailTemplateImpactPreview::group('matched', 'conflicted'));
        $this->assertSame('lost', DetailTemplateImpactPreview::group('matched', 'lost'), '条件包含但由更具体的模板胜出');
        $this->assertSame('excluded', DetailTemplateImpactPreview::group('excluded', 'no_match'));
        $this->assertSame('untouched', DetailTemplateImpactPreview::group('not_included', 'lost'));
        $this->assertSame('untouched', DetailTemplateImpactPreview::group('not_considered', 'not_considered'));
    }

    /** 预览给出的前台链接只带一个内容语言前缀（产品地址已自带行语言前缀时曾成 /en/en/…） */
    public function testSampleLinksCarryExactlyOneLanguagePrefix(): void
    {
        $path = '/product/smart-device-en/iot-gateway-100-en.html';
        // 后台在默认语言：地址已带 /en（rowLangPrefix）→ 不再重复
        $this->assertSame('/en' . $path, DetailTemplateImpactPreview::withLanguagePrefix('/en' . $path, '', '/en'));
        // 地址没带前缀（登记网址等）→ 补上内容语言
        $this->assertSame('/en' . $path, DetailTemplateImpactPreview::withLanguagePrefix($path, '', '/en'));
        // 后台处在另一种语言视图：去掉那一个，换成内容语言
        $this->assertSame('/en' . $path, DetailTemplateImpactPreview::withLanguagePrefix('/ja' . $path, '/ja', '/en'));
        // 默认语言内容：不加前缀；当前视图的前缀去掉
        $this->assertSame('/product/a/b.html', DetailTemplateImpactPreview::withLanguagePrefix('/product/a/b.html', '', ''));
        $this->assertSame('/product/a/b.html', DetailTemplateImpactPreview::withLanguagePrefix('/ja/product/a/b.html', '/ja', ''));
        // 只认整段前缀：/english-guide 不是 /en
        $this->assertSame('/en/english-guide.html', DetailTemplateImpactPreview::withLanguagePrefix('/english-guide.html', '', '/en'));
        $this->assertSame('/en/', DetailTemplateImpactPreview::withLanguagePrefix('/en', '', '/en'));
    }
}
