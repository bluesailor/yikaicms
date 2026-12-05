<?php

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use BlockRenderer;
use BloxAssetCollector;
use BuilderRegistry;
use HomeBannerItemElement;
use HomeBloxRenderContext;
use HomeBloxRenderer;
use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';

final class HomeBannerItemElementTest extends TestCase
{
    public function testNormalizeSanitizesTextUrlsAndTarget(): void
    {
        $item = HomeBannerItemElement::normalize([
            'title' => '<b>Launch</b>',
            'subtitle' => '<script>alert(1)</script>Welcome',
            'image' => '/uploads/banner.jpg',
            'image_mobile' => 'https://example.com/banner-mobile.jpg',
            'media_type' => 'video',
            'video' => '/uploads/videos/launch.mp4',
            'video_mobile_mode' => 'video',
            'btn1_url' => 'javascript:alert(1)',
            'btn2_url' => 'mailto:sales@example.com',
            'link_target' => 'popup',
            'content_motion' => 'javascript:alert(1)',
            'background_motion' => 'rotate',
        ]);

        $this->assertSame('Launch', $item['title']);
        $this->assertSame('alert(1)Welcome', $item['subtitle']);
        $this->assertSame('/uploads/banner.jpg', $item['image']);
        $this->assertSame('https://example.com/banner-mobile.jpg', $item['image_mobile']);
        $this->assertSame('video', $item['media_type']);
        $this->assertSame('/uploads/videos/launch.mp4', $item['video']);
        $this->assertSame('video', $item['video_mobile_mode']);
        $this->assertSame('', $item['btn1_url']);
        $this->assertSame('mailto:sales@example.com', $item['btn2_url']);
        $this->assertSame('_self', $item['link_target']);
        $this->assertSame('inherit', $item['content_motion']);
        $this->assertSame('inherit', $item['background_motion']);
    }

    public function testEachBannerItemCanOverrideOrInheritContentMotion(): void
    {
        $element = new HomeBannerItemElement();
        $controls = [];
        foreach ($element->controls() as $control) {
            $controls[$control['key']] = $control;
        }

        $this->assertSame('inherit', $controls['content_motion']['default']);
        $this->assertSame('inherit', $controls['background_motion']['default']);
        $this->assertSame('', $controls['image_mobile']['default']);
        $this->assertSame('image', $controls['media_type']['default']);
        $this->assertSame('', $controls['video']['default']);
        $this->assertSame('poster', $controls['video_mobile_mode']['default']);
        $this->assertSame('settings', $controls['content_motion']['option_icons']['inherit']);
        $this->assertArrayHasKey('clip-reveal', $controls['content_motion']['options']);
        $this->assertArrayHasKey('blur-up', $controls['content_motion']['options']);
        $this->assertArrayHasKey('pop-in', $controls['content_motion']['options']);
        $this->assertSame('', HomeBannerItemElement::contentMotionAttribute([]));
        $this->assertSame(
            ' data-blox-slide-content-motion="slide-left"',
            HomeBannerItemElement::contentMotionAttribute(['content_motion' => 'slide-left'])
        );
        $this->assertSame(
            ' data-blox-slide-content-motion="none"',
            HomeBannerItemElement::contentMotionAttribute(['content_motion' => 'none'])
        );
        $this->assertSame(
            ' data-blox-slide-content-motion="clip-reveal"',
            HomeBannerItemElement::contentMotionAttribute(['content_motion' => 'clip-reveal'])
        );
        $this->assertSame(
            ' data-blox-slide-content-motion="fade-up" data-blox-slide-background-motion="zoom-out"',
            HomeBannerItemElement::motionAttributes([
                'content_motion' => 'fade-up',
                'background_motion' => 'zoom-out',
            ])
        );
    }

    public function testResponsiveImageUsesMobileSourceWithSafeFallback(): void
    {
        $html = HomeBannerItemElement::responsiveImageHtml([
            'title' => 'Launch',
            'image' => '/uploads/desktop.jpg',
            'image_mobile' => '/uploads/mobile.jpg',
        ]);

        $this->assertStringContainsString('<picture class="block w-full h-full" data-blox-banner-bg>', $html);
        $this->assertStringContainsString('media="(max-width: 767px)"', $html);
        $this->assertStringContainsString('srcset="/uploads/mobile.jpg"', $html);
        $this->assertStringContainsString('src="/uploads/desktop.jpg"', $html);
        $this->assertStringNotContainsString('<source', HomeBannerItemElement::responsiveImageHtml([
            'image' => '/uploads/desktop.jpg',
        ]));
    }

    public function testResponsiveVideoKeepsPosterAndRejectsUnsafeOrNonVideoUrls(): void
    {
        $html = HomeBannerItemElement::responsiveMediaHtml([
            'title' => 'Launch',
            'media_type' => 'video',
            'video' => '/uploads/videos/launch.mp4',
            'image' => '/uploads/launch.jpg',
            'image_mobile' => '/uploads/launch-mobile.jpg',
            'video_mobile_mode' => 'poster',
        ]);

        $this->assertStringContainsString('data-blox-banner-poster', $html);
        $this->assertStringContainsString('data-blox-banner-video', $html);
        $this->assertStringContainsString('data-blox-mobile-video="poster"', $html);
        $this->assertStringContainsString('poster="/uploads/launch.jpg"', $html);
        $this->assertStringContainsString('data-blox-video-src="/uploads/videos/launch.mp4"', $html);
        $this->assertStringNotContainsString(' src="/uploads/videos/launch.mp4"', $html);
        $this->assertStringContainsString('preload="none"', $html);
        $this->assertStringNotContainsString('autoplay', $html);

        foreach (['javascript:alert(1)', 'https://www.youtube.com/watch?v=x', '/uploads/readme.txt'] as $unsafe) {
            $fallback = HomeBannerItemElement::responsiveMediaHtml([
                'media_type' => 'video',
                'video' => $unsafe,
                'image' => '/uploads/fallback.jpg',
            ]);
            $this->assertStringNotContainsString('<video', $fallback);
            $this->assertStringContainsString('/uploads/fallback.jpg', $fallback);
        }
    }

    public function testLinkedMediaUsesNormalizedSafeLink(): void
    {
        $linked = HomeBannerItemElement::responsiveLinkedMediaHtml([
            'media_type' => 'video',
            'video' => '/uploads/videos/launch.mp4',
            'image' => '/uploads/launch.jpg',
            'link_url' => 'https://example.com/launch?from=banner&amp;lang=en',
            'link_target' => '_blank',
        ]);
        $unsafe = HomeBannerItemElement::responsiveLinkedMediaHtml([
            'image' => '/uploads/launch.jpg',
            'link_url' => 'javascript:alert(1)',
        ]);

        $this->assertStringStartsWith('<a href="https://example.com/launch?', $linked);
        $this->assertStringContainsString('target="_blank"', $linked);
        $this->assertStringContainsString('data-blox-banner-video', $linked);
        $this->assertStringNotContainsString('<a ', $unsafe);
    }

    public function testAllBundledBannerTemplatesRenderVideoMedia(): void
    {
        $banner = [
            'title' => 'Launch',
            'subtitle' => 'Video banner',
            'media_type' => 'video',
            'video' => '/uploads/videos/launch.webm',
            'image' => '/uploads/launch.jpg',
            'image_mobile' => '',
            'video_mobile_mode' => 'poster',
            'btn1_text' => '',
            'btn1_url' => '',
            'btn2_text' => '',
            'btn2_url' => '',
            'link_url' => '',
            'link_target' => '_self',
        ];

        foreach ([
            'default' => ROOT_PATH . '/themes/default/blocks/banner.php',
            'aurora' => ROOT_PATH . '/marketplace/themes/aurora/blocks/banner.php',
            'business' => ROOT_PATH . '/marketplace/themes/business/blocks/banner.php',
            'minimal' => ROOT_PATH . '/marketplace/themes/minimal/blocks/banner.php',
            'trade' => ROOT_PATH . '/marketplace/themes/trade/blocks/banner.php',
            'legacy-fallback' => ROOT_PATH . '/includes/blocks/banner.php',
        ] as $name => $template) {
            BloxAssetCollector::reset();
            $banners = [$banner];
            $block = [];
            $siteName = 'YikaiCMS';
            ob_start();
            include $template;
            $html = (string) ob_get_clean();

            $this->assertStringContainsString('data-blox-banner-video', $html, $name);
            $this->assertStringContainsString(
                'data-blox-video-src="/uploads/videos/launch.webm"',
                $html,
                $name
            );
            $this->assertStringContainsString('data-blox-banner-poster', $html, $name);
            $this->assertContains('/assets/css/yikay-banner.css', BloxAssetCollector::styles(), $name);
            $this->assertContains('/assets/js/yikay-video-policy.js', BloxAssetCollector::scripts(), $name);
            $this->assertContains('/assets/js/yikay-banner.js', BloxAssetCollector::scripts(), $name);
        }
    }

    /**
     * 左右滑入必须走「内容宽度 + 50% 起始透明度」这套参数。
     *
     * 原先写死 44px，在 1920 宽的大图上几乎看不出文字在动；起始透明度 0 又让文字
     * 像是凭空出现。位移改为按元素自身宽度（translate3d 的百分比语义），两个值都
     * 抽成 CSS 变量，站点可覆盖。
     */
    /**
     * inherit 模式：文字图片按语言取自 banners 表，逐条动效取文档里同位置的子项。
     *
     * 过去前台只拿表里的行，表里没有动效字段，编辑器里给每张设的入场动效在前台全部丢失。
     */
    public function testInheritModeKeepsPerSlideMotionsFromTheDocument(): void
    {
        $child = static fn (string $content, string $background = 'inherit'): array => [
            'type' => 'home-banner-item',
            'data' => ['title' => '只是预览', 'content_motion' => $content, 'background_motion' => $background],
        ];
        $banners = [
            ['id' => 11, 'title' => 'EN slide 1'],
            ['id' => 12, 'title' => 'EN slide 2'],
            ['id' => 13, 'title' => 'EN slide 3', 'content_motion' => 'zoom-in'],
            ['id' => 14, 'title' => 'EN slide 4'],
        ];
        $children = [
            $child('slide-right', 'zoom-out'),
            $child('slide-left'),
            $child('fade-up'),
            ['type' => 'not-a-slide', 'data' => []],   // 非轮播子项不占位
        ];

        $out = HomeBannerItemElement::applyChildMotions($banners, $children);

        // 内容始终来自表行，动效按位置补上
        self::assertSame(['EN slide 1', 'EN slide 2', 'EN slide 3', 'EN slide 4'], array_column($out, 'title'));
        self::assertSame('slide-right', $out[0]['content_motion']);
        self::assertSame('zoom-out', $out[0]['background_motion']);
        self::assertSame('slide-left', $out[1]['content_motion']);
        self::assertArrayNotHasKey('background_motion', $out[1], '子项写 inherit 的不覆盖');
        self::assertSame('zoom-in', $out[2]['content_motion'], '表行自带动效时以表行为准');
        self::assertArrayNotHasKey('content_motion', $out[3], '没有对应子项的行保持原样');

        // 渲染出来的属性就是前台 CSS 认的那个
        self::assertSame(
            ' data-blox-slide-content-motion="slide-right" data-blox-slide-background-motion="zoom-out"',
            HomeBannerItemElement::motionAttributes($out[0])
        );
    }

    public function testInheritModeWiringInTheRenderContext(): void
    {
        $context = str_replace("\r\n", "\n", (string) file_get_contents(ROOT_PATH . '/includes/builder/HomeBloxRenderContext.php'));
        self::assertStringContainsString(
            "} elseif (\$type === 'banner' && is_array(\$data['children'] ?? null)) {",
            $context
        );
        self::assertStringContainsString('HomeBannerItemElement::applyChildMotions($banners, $data[\'children\']);', $context);
    }

    /** 自下而上：位移取两倍自身高度，起手同样 50% 不透明度。 */
    public function testFadeUpRisesItsOwnHeightFromHalfOpacity(): void
    {
        $css = (string) file_get_contents(ROOT_PATH . '/assets/css/yikay-banner.css');
        self::assertMatchesRegularExpression('/--blox-banner-rise-distance:\s*200%;/', $css);
        self::assertMatchesRegularExpression(
            '/@keyframes blox-banner-fade-up \{\s*from \{\s*opacity: var\(--blox-banner-slide-opacity, \.5\);\s*transform: translate3d\(0, var\(--blox-banner-rise-distance, 200%\), 0\);/s',
            $css
        );
        self::assertStringNotContainsString('translate3d(0, 28px, 0)', $css);
    }

    public function testSlideMotionsTravelContentWidthFromHalfOpacity(): void
    {
        $css = (string) file_get_contents(ROOT_PATH . '/assets/css/yikay-banner.css');

        self::assertMatchesRegularExpression(
            '/\[data-blox-banner\]\s*\{[^}]*--blox-banner-slide-distance:\s*100%;/s',
            $css,
            '滑入距离应默认为内容宽度（100%）'
        );
        self::assertMatchesRegularExpression(
            '/\[data-blox-banner\]\s*\{[^}]*--blox-banner-slide-opacity:\s*\.5;/s',
            $css,
            '滑入起始透明度应为 50%'
        );

        foreach (['left' => '', 'right' => 'calc(-1 * '] as $direction => $prefix) {
            self::assertMatchesRegularExpression(
                '/@keyframes blox-banner-slide-' . $direction . ' \{\s*from \{\s*opacity: var\(--blox-banner-slide-opacity, \.5\);/s',
                $css,
                "slide-{$direction} 的起始透明度没走变量"
            );
            self::assertStringContainsString(
                'translate3d(' . $prefix . 'var(--blox-banner-slide-distance, 100%)',
                $css,
                "slide-{$direction} 的位移没走变量"
            );
        }

        // 老的固定像素位移不该再出现
        self::assertStringNotContainsString('translate3d(44px, 0, 0)', $css);
        self::assertStringNotContainsString('translate3d(-44px, 0, 0)', $css);

        // 减少动效偏好仍然整体关掉动画
        self::assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);
    }

    public function testBundledBannerTemplatesKeepContentAndPrimaryAction(): void
    {
        $banner = [
            'title' => 'A focused launch',
            'subtitle' => 'Clear supporting copy',
            'media_type' => 'image',
            'image' => '/uploads/launch.jpg',
            'image_mobile' => '',
            'video' => '',
            'video_mobile_mode' => 'poster',
            'btn1_text' => 'Explore now',
            'btn1_url' => '/contact.html',
            'btn2_text' => '',
            'btn2_url' => '',
            'link_url' => '',
            'link_target' => '_self',
        ];

        foreach ([
            'default' => ROOT_PATH . '/themes/default/blocks/banner.php',
            'business' => ROOT_PATH . '/marketplace/themes/business/blocks/banner.php',
            'minimal' => ROOT_PATH . '/marketplace/themes/minimal/blocks/banner.php',
        ] as $name => $template) {
            BloxAssetCollector::reset();
            $banners = [$banner];
            $block = [];
            $siteName = 'YikaiCMS';
            ob_start();
            include $template;
            $html = (string) ob_get_clean();

            if ($name === 'minimal') {
                $this->assertStringContainsString('data-blox-banner-content', $html, $name);
            }
            $this->assertStringContainsString('A focused launch', $html, $name);
            $this->assertStringContainsString('Clear supporting copy', $html, $name);
            $this->assertStringContainsString('href="/contact.html"', $html, $name);
            $this->assertStringContainsString('Explore now', $html, $name);
        }
    }

    public function testThemeMarketplaceBannerCompatibilityChecklistMatchesSources(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(ROOT_PATH . '/marketplace/banner-media-compatibility.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $marketThemes = array_map(
            'basename',
            glob(ROOT_PATH . '/marketplace/themes/*', GLOB_ONLYDIR) ?: []
        );
        sort($marketThemes);
        $listedThemes = array_values(array_diff(array_keys($manifest['themes']), ['default']));
        sort($listedThemes);

        $this->assertSame($marketThemes, $listedThemes);
        $this->assertSame(
            'HomeBannerItemElement responsive media',
            $manifest['contract']
        );

        foreach ($manifest['themes'] as $slug => $entry) {
            $template = ROOT_PATH . '/' . $entry['template'];
            $this->assertFileExists($template, $slug);
            if ($slug !== 'default') {
                $meta = json_decode(
                    (string) file_get_contents(ROOT_PATH . '/marketplace/themes/' . $slug . '/theme.json'),
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );
                $this->assertSame($meta['version'], $entry['version'], $slug);
                $this->assertTrue($meta['capabilities']['banner_video'] ?? false, $slug);
            }
            if ($entry['mode'] === 'default-fallback') {
                $this->assertFileDoesNotExist(
                    ROOT_PATH . '/marketplace/themes/' . $slug . '/blocks/banner.php',
                    $slug
                );
                continue;
            }
            $source = (string) file_get_contents($template);
            $this->assertStringContainsString('HomeBannerItemElement::registerRuntimeAssets()', $source, $slug);
            $renderer = (string) ($entry['renderer'] ?? '');
            $this->assertContains($renderer, ['responsiveMediaHtml', 'responsiveLinkedMediaHtml'], $slug);
            $this->assertStringContainsString('HomeBannerItemElement::' . $renderer . '(', $source, $slug);
        }
    }

    public function testBannerShortcodeUsesTheSharedVideoRenderer(): void
    {
        $source = (string) file_get_contents(ROOT_PATH . '/includes/functions.php');
        $start = strpos($source, 'function renderBannerShortcode');
        $end = strpos($source, 'function isJsonFields', $start === false ? 0 : $start);

        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $shortcode = substr($source, (int) $start, (int) $end - (int) $start);
        $this->assertStringContainsString('HomeBannerItemElement::responsiveLinkedMediaHtml($b)', $shortcode);
        $this->assertStringNotContainsString('HomeBannerItemElement::responsiveImageHtml($b)', $shortcode);
    }

    public function testLocalizedContentKeepsCustomPresentationAndMatchesTranslationGroups(): void
    {
        $customItems = [
            HomeBannerItemElement::normalize([
                'title' => '中文第二张',
                'image' => '/custom-second.jpg',
                'content_motion' => 'clip-reveal',
                'translation_group_id' => 20,
            ]),
            HomeBannerItemElement::normalize([
                'title' => '中文第一张',
                'image' => '/custom-first.jpg',
                'background_motion' => 'zoom-out',
                'translation_group_id' => 10,
            ]),
        ];
        $localized = [
            ['id' => 101, 'translation_group_id' => 10, 'lang' => 'en', 'title' => 'First', 'subtitle' => 'First subtitle'],
            ['id' => 102, 'translation_group_id' => 20, 'lang' => 'en', 'title' => 'Second', 'btn1_text' => 'Learn more'],
        ];

        $items = HomeBannerItemElement::applyLocalizedContent($customItems, $localized);

        $this->assertSame(['Second', 'First'], array_column($items, 'title'));
        $this->assertSame('/custom-second.jpg', $items[0]['image']);
        $this->assertSame('clip-reveal', $items[0]['content_motion']);
        $this->assertSame('/custom-first.jpg', $items[1]['image']);
        $this->assertSame('zoom-out', $items[1]['background_motion']);
        $this->assertSame('Learn more', $items[0]['btn1_text']);
    }

    public function testEditorShowsLanguageBannersAndSavesEditsAsThatLanguageOnly(): void
    {
        $host = static fn (array $children, string $mode = 'custom'): array => [[
            'id' => 's', 'columns' => [['id' => 'c', 'elements' => [[
                'id' => 'e', 'type' => 'home-block',
                'data' => ['block_type' => 'banner', 'items_mode' => $mode, 'children' => $children],
            ]]]],
        ]];
        $children = static fn (array $sections): array => $sections[0]['columns'][0]['elements'][0]['data']['children'];
        $shared = $host([
            ['id' => 'a', 'type' => 'home-banner-item', 'data' => ['title' => '中文一', 'btn1_text' => '了解', 'image' => '/one.jpg', 'translation_group_id' => 10]],
        ]);
        $english = [['id' => 101, 'translation_group_id' => 10, 'lang' => 'en', 'title' => 'First', 'btn1_text' => 'More']];

        $view = HomeBannerItemElement::forEditor($shared, $english, 'en');
        $this->assertSame('First', $children($view)[0]['data']['title']);
        $this->assertSame('More', $children($view)[0]['data']['btn1_text']);
        $this->assertSame($shared, HomeBannerItemElement::fromEditor(HomeBannerItemElement::markEditorChanges($view)));

        $view[0]['columns'][0]['elements'][0]['data']['children'][0]['data']['title'] = 'Edited';
        $saved = HomeBannerItemElement::fromEditor(HomeBannerItemElement::markEditorChanges($view));
        $data = $children($saved)[0]['data'];
        $this->assertSame('中文一', $data['title']);
        $this->assertSame('了解', $data['btn1_text']);
        $this->assertSame(['en' => ['title' => 'Edited']], $data[HomeBannerItemElement::I18N_KEY]);
        $this->assertArrayNotHasKey(HomeBannerItemElement::EDIT_KEY, $data);

        $items = HomeBannerItemElement::applyLocalizedContent(HomeBannerItemElement::normalizeChildren($children($saved)), $english, 'en');
        $this->assertSame(['Edited', 'More', '/one.jpg'], [$items[0]['title'], $items[0]['btn1_text'], $items[0]['image']]);
        $this->assertArrayNotHasKey(HomeBannerItemElement::I18N_KEY, $items[0]);
        $this->assertSame('Edited', $children(HomeBannerItemElement::forEditor($saved, $english, 'en'))[0]['data']['title']);
        // 编辑中尚未保存：画布显示正在编辑的值
        $live = HomeBannerItemElement::applyLocalizedContent(HomeBannerItemElement::normalizeChildren($children($view)), $english, 'en');
        $this->assertSame('Edited', $live[0]['title']);

        // 默认语言：自定义轮播就是共享内容本身；继承模式显示该语言记录但不加标记
        $this->assertSame($shared, HomeBannerItemElement::forEditor($shared, $english, 'en', true));
        $inherit = HomeBannerItemElement::forEditor($host($children($shared), 'inherit'), $english, 'en', true);
        $this->assertSame('First', $children($inherit)[0]['data']['title']);
        $this->assertArrayNotHasKey(HomeBannerItemElement::EDIT_KEY, $children($inherit)[0]['data']);
    }

    /**
     * A non-default language editor saves a slide's text and button URLs as that language's own values even when it
     * shows the same value as the shared document: a slide added on this page that has no English banner record (the
     * editor shows the Chinese text), and a button URL that Chinese and English share. Those used to be written into the
     * shared document, so they replaced the Chinese value and English never got its own.
     */
    public function testNonDefaultEditorNeverOverwritesTheDefaultLanguage(): void
    {
        $slides = $this->bannerSections([
            ['id' => 'one', 'type' => 'home-banner-item', 'data' => ['title' => '中文一', 'btn1_text' => '了解更多', 'btn1_url' => '/about.html', 'image' => '/one.jpg', 'image_mobile' => '/one-m.jpg', 'translation_group_id' => 10]],
            ['id' => 'own', 'type' => 'home-banner-item', 'data' => ['title' => '本页幻灯', 'subtitle' => '本页副标题', 'btn1_text' => '查看', 'btn1_url' => '/zh-own.html', 'image' => '/own.jpg']],
        ]);
        $english = [['id' => 101, 'translation_group_id' => 10, 'lang' => 'en', 'title' => 'First', 'btn1_text' => 'Learn more', 'btn1_url' => '/about.html']];

        $view = HomeBannerItemElement::forEditor($slides, $english, 'en');
        $this->assertSame(['First', '/about.html'], [$this->slide($view, 0)['title'], $this->slide($view, 0)['btn1_url']]);
        $this->assertSame(['本页幻灯', '/zh-own.html'], [$this->slide($view, 1)['title'], $this->slide($view, 1)['btn1_url']], 'no English record: the Chinese text shows');
        $this->assertSame($slides, $this->save($view), 'opening and saving without edits changes nothing');

        $view = $this->edit($view, 0, ['btn1_url' => '/en-one.html']);
        $view = $this->edit($view, 1, ['title' => 'Own slide', 'btn1_url' => '/en-own.html']);
        $saved = $this->save($view);
        $this->assertSame(['中文一', '/about.html', '/one.jpg', '/one-m.jpg'], $this->fields($saved, 0, ['title', 'btn1_url', 'image', 'image_mobile']));
        $this->assertSame(['本页幻灯', '/zh-own.html', '本页副标题'], $this->fields($saved, 1, ['title', 'btn1_url', 'subtitle']));
        $this->assertSame(['en' => ['btn1_url' => '/en-one.html']], $this->slide($saved, 0)[HomeBannerItemElement::I18N_KEY]);
        $this->assertSame(['en' => ['title' => 'Own slide', 'btn1_url' => '/en-own.html']], $this->slide($saved, 1)[HomeBannerItemElement::I18N_KEY]);
        $this->assertArrayNotHasKey(HomeBannerItemElement::EDIT_KEY, $this->slide($saved, 1));

        // Chinese (default language) edits the same fields afterwards: English keeps what it saved.
        $chinese = $this->edit(HomeBannerItemElement::forEditor($saved, [], 'zh-CN', true), 0, ['btn1_url' => '/zh-one.html']);
        $chinese = $this->edit($chinese, 1, ['title' => '本页幻灯（改）', 'btn1_url' => '/zh-own-2.html', 'subtitle' => '新的副标题']);
        $saved = $this->save($chinese);
        $this->assertSame(['/zh-one.html', '本页幻灯（改）', '/zh-own-2.html'], [$this->slide($saved, 0)['btn1_url'], $this->slide($saved, 1)['title'], $this->slide($saved, 1)['btn1_url']]);
        $front = HomeBannerItemElement::applyLocalizedContent(HomeBannerItemElement::normalizeChildren($this->children($saved)), $english, 'en');
        $this->assertSame(['First', '/en-one.html', 'Learn more'], [$front[0]['title'], $front[0]['btn1_url'], $front[0]['btn1_text']]);
        $this->assertSame(['Own slide', '/en-own.html'], [$front[1]['title'], $front[1]['btn1_url']]);
        // Fallback is unchanged until English saves a value of its own: the record, else the Chinese value.
        $this->assertSame(['新的副标题', '查看'], [$front[1]['subtitle'], $front[1]['btn1_text']]);
        $this->assertSame(['/one.jpg', '/one-m.jpg'], [$front[0]['image'], $front[0]['image_mobile']], 'images stay shared');
        $reopened = HomeBannerItemElement::forEditor($saved, $english, 'en');
        $this->assertSame(['/en-one.html', 'Own slide', '/en-own.html', '新的副标题'], [$this->slide($reopened, 0)['btn1_url'], $this->slide($reopened, 1)['title'], $this->slide($reopened, 1)['btn1_url'], $this->slide($reopened, 1)['subtitle']]);
    }

    /**
     * 同步轮播图管理 → editing a slide copies the listed banner records into the page (本页独立轮播). In the English editor
     * those are the English records: the shared document must get the Chinese records of the same translation group,
     * and only the fields English changed become English values.
     */
    public function testEnglishEditorSeedsKeepTheChineseRecordsAsSharedContent(): void
    {
        $chinese = [
            ['id' => 1, 'translation_group_id' => 1, 'lang' => 'zh-CN', 'title' => '中文一', 'btn1_text' => '了解更多', 'btn1_url' => '/about.html', 'image' => '/zh-one.jpg', 'image_mobile' => '/zh-one-m.jpg'],
        ];
        $english = [
            ['id' => 4, 'translation_group_id' => 1, 'lang' => 'en', 'title' => 'First', 'btn1_text' => 'Learn more', 'btn1_url' => '/about.html', 'image' => '/en-one.jpg'],
            ['id' => 5, 'translation_group_id' => 5, 'lang' => 'en', 'title' => 'English only', 'btn1_url' => '/en-only.html', 'image' => '/en-only.jpg'],
        ];
        $this->assertSame(array_map([HomeBannerItemElement::class, 'fromLegacy'], $chinese), HomeBannerItemElement::editorSeeds($chinese, [], 'zh-CN', true));

        $seeds = HomeBannerItemElement::editorSeeds($english, $chinese, 'en', false);
        $this->assertSame(['First', '/en-one.jpg'], [$seeds[0]['title'], $seeds[0]['image']], 'the editor lists the English records');
        $adopted = $this->bannerSections(array_map(static fn (array $seed, int $i): array => ['id' => 's' . $i, 'type' => 'home-banner-item', 'data' => $seed], $seeds, array_keys($seeds)));
        $saved = $this->save($this->edit($adopted, 0, ['title' => 'First (edited)']));

        $this->assertSame(['中文一', '了解更多', '/about.html'], $this->fields($saved, 0, ['title', 'btn1_text', 'btn1_url']));
        $this->assertSame(['en' => ['title' => 'First (edited)']], $this->slide($saved, 0)[HomeBannerItemElement::I18N_KEY]);
        $this->assertSame('/en-one.jpg', $this->slide($saved, 0)['image'], 'image storage unchanged: the copied record\'s image, one value for every language');
        $this->assertSame(['English only', '/en-only.html'], $this->fields($saved, 1, ['title', 'btn1_url']), 'no Chinese record: the English record is the shared value');
        $this->assertArrayNotHasKey(HomeBannerItemElement::I18N_KEY, $this->slide($saved, 1));
        $front = HomeBannerItemElement::applyLocalizedContent(HomeBannerItemElement::normalizeChildren($this->children($saved)), $english, 'en');
        $this->assertSame(['First (edited)', 'Learn more'], [$front[0]['title'], $front[0]['btn1_text']]);
    }

    /** A slide added in the English editor keeps its English text when Chinese later edits the slide. */
    public function testSlideAddedInEnglishEditorKeepsItsEnglishText(): void
    {
        $this->assertNull(HomeBannerItemElement::newItemEditMark('zh-CN', true));
        $mark = HomeBannerItemElement::newItemEditMark('en', false);
        $added = $this->bannerSections([['id' => 'n', 'type' => 'home-banner-item', 'data' => [
            'title' => 'New slide', 'btn1_url' => '/en-new.html', 'image' => '/new.jpg', HomeBannerItemElement::EDIT_KEY => $mark,
        ]]]);
        $live = HomeBannerItemElement::applyLocalizedContent(HomeBannerItemElement::normalizeChildren($this->children($added)),
            [['id' => 9, 'translation_group_id' => 9, 'lang' => 'en', 'title' => 'Record at the same position']], 'en');
        $this->assertSame('New slide', $live[0]['title'], 'before saving, the canvas shows what was typed');

        $saved = $this->save($added);
        $this->assertSame(['New slide', '/en-new.html'], $this->fields($saved, 0, ['title', 'btn1_url']));
        $this->assertSame(['en' => ['title' => 'New slide', 'btn1_url' => '/en-new.html']], $this->slide($saved, 0)[HomeBannerItemElement::I18N_KEY]);
        $this->assertArrayNotHasKey(HomeBannerItemElement::EDIT_KEY, $this->slide($saved, 0));
        $chinese = $this->save($this->edit(HomeBannerItemElement::forEditor($saved, [], 'zh-CN', true), 0, ['title' => '新幻灯', 'btn1_url' => '/zh-new.html']));
        $front = HomeBannerItemElement::applyLocalizedContent(HomeBannerItemElement::normalizeChildren($this->children($chinese)), [], 'en');
        $this->assertSame(['New slide', '/en-new.html', '/new.jpg'], [$front[0]['title'], $front[0]['btn1_url'], $front[0]['image']]);
    }

    /** @param list<array<string,mixed>> $children @return array<int,mixed> */
    private function bannerSections(array $children): array
    {
        return [['id' => 's', 'columns' => [['id' => 'c', 'elements' => [[
            'id' => 'e', 'type' => 'home-block', 'data' => ['block_type' => 'banner', 'items_mode' => 'custom', 'children' => $children],
        ]]]]]];
    }

    /** @param array<int,mixed> $sections @return array<int,mixed> */
    private function children(array $sections): array
    {
        return $sections[0]['columns'][0]['elements'][0]['data']['children'];
    }

    /** @param array<int,mixed> $sections @return array<string,mixed> */
    private function slide(array $sections, int $index): array
    {
        return $this->children($sections)[$index]['data'];
    }

    /** @param array<int,mixed> $sections @param list<string> $keys @return list<mixed> */
    private function fields(array $sections, int $index, array $keys): array
    {
        return array_map(fn (string $key): mixed => $this->slide($sections, $index)[$key] ?? null, $keys);
    }

    /** The sidebar: the editor changes the values of the slide it shows. @param array<int,mixed> $sections @param array<string,string> $values @return array<int,mixed> */
    private function edit(array $sections, int $index, array $values): array
    {
        foreach ($values as $key => $value) {
            $sections[0]['columns'][0]['elements'][0]['data']['children'][$index]['data'][$key] = $value;
        }
        return $sections;
    }

    /** What HomeBloxDocument::prepareDocument does around the save pipeline. @param array<int,mixed> $sections @return array<int,mixed> */
    private function save(array $sections): array
    {
        return HomeBannerItemElement::fromEditor(HomeBannerItemElement::markEditorChanges($sections));
    }

    public function testLocalizedContentFallsBackToDocumentOrderForLegacyChildren(): void
    {
        $customItems = [
            HomeBannerItemElement::normalize(['title' => '中文一', 'image' => '/one.jpg']),
            HomeBannerItemElement::normalize(['title' => '中文二', 'image' => '/two.jpg']),
        ];
        $localized = [
            ['id' => 101, 'translation_group_id' => 10, 'lang' => 'ja', 'title' => '日本語一'],
            ['id' => 102, 'translation_group_id' => 20, 'lang' => 'ja', 'title' => '日本語二'],
        ];

        $items = HomeBannerItemElement::applyLocalizedContent($customItems, $localized);

        $this->assertSame(['日本語一', '日本語二'], array_column($items, 'title'));
        $this->assertSame(['/one.jpg', '/two.jpg'], array_column($items, 'image'));
    }

    public function testCustomChildrenReplaceLiveBannersInDocumentOrder(): void
    {
        $fixture = tempnam(sys_get_temp_dir(), 'yk-home-banner-');
        $this->assertNotFalse($fixture);
        file_put_contents((string) $fixture, '<?php echo json_encode($banners, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);');

        $children = [
            ['type' => 'home-banner-item', 'data' => [
                'title' => 'Second',
                'image' => '/second.jpg',
                'image_mobile' => '/second-mobile.jpg',
                'content_motion' => 'zoom-in',
                'background_motion' => 'zoom-out',
            ]],
            ['type' => 'heading', 'data' => ['text' => 'Ignored']],
            ['type' => 'home-banner-item', 'data' => ['title' => 'First', 'image' => '/first.jpg']],
        ];

        try {
            $context = HomeBloxRenderContext::fromHomePageData(
                [['type' => 'banner', 'enabled' => true]],
                ['banner' => (string) $fixture],
                [],
                [['title' => 'Live banner']],
                null,
                [],
                false
            );
            $html = $context->renderLegacyBlock([
                'data' => [
                    'block_type' => 'banner',
                    'enabled' => true,
                    'items_mode' => 'custom',
                    'children' => $children,
                    '_blox_path' => '2.1.3',
                ],
            ]);
            $items = json_decode($html, true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(['Second', 'First'], array_column($items, 'title'));
            $this->assertSame('zoom-in', $items[0]['content_motion']);
            $this->assertSame('zoom-out', $items[0]['background_motion']);
            $this->assertSame('/second-mobile.jpg', $items[0]['image_mobile']);
            $this->assertSame('inherit', $items[1]['content_motion']);
            $this->assertSame('inherit', $items[1]['background_motion']);
            $this->assertArrayNotHasKey('_blox_path', $items[0]);

            $editContext = HomeBloxRenderContext::fromHomePageData(
                [['type' => 'banner', 'enabled' => true]],
                ['banner' => (string) $fixture],
                [],
                [],
                null,
                [],
                true
            );
            $editItems = json_decode($editContext->renderLegacyBlock([
                'data' => [
                    'block_type' => 'banner',
                    'enabled' => true,
                    'items_mode' => 'custom',
                    'children' => $children,
                    '_blox_path' => '2.1.3',
                ],
            ]), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame('2.1.3.0', $editItems[0]['_blox_path']);
            $this->assertSame('2.1.3.2', $editItems[1]['_blox_path']);
        } finally {
            @unlink((string) $fixture);
        }
    }

    public function testHomeRendererCarriesOriginalElementPathToDynamicCallback(): void
    {
        $capturedPath = '';
        HomeBloxRenderer::render([[
            'columns' => [[
                'elements' => [
                    ['type' => 'home-block', 'data' => ['block_type' => 'about', 'enabled' => false]],
                    ['type' => 'home-block', 'data' => ['block_type' => 'banner', 'enabled' => true]],
                ],
            ]],
        ]], static function (array $element) use (&$capturedPath): string {
            $capturedPath = (string) ($element['data']['_blox_path'] ?? '');
            return '<section>Banner</section>';
        });

        $this->assertSame('0.0.1', $capturedPath);
    }

    public function testRegistryMarksHomeBlockAsSelfRenderingContainer(): void
    {
        $homeBlock = BuilderRegistry::get('home-block');

        $this->assertNotNull(BuilderRegistry::get('home-banner-item'));
        $this->assertNotNull($homeBlock);
        $this->assertTrue($homeBlock->isContainer());
        $this->assertTrue($homeBlock->rendersOwnChildren());

        $html = BlockRenderer::renderElementNode(
            ['type' => 'code', 'data' => ['html' => '<span>Banner</span>', '_blox_path' => '0.0.4']],
            0,
            true,
            [0, 0, 0]
        );
        $this->assertStringContainsString('data-yk-el="0.0.4"', $html);
    }
}
