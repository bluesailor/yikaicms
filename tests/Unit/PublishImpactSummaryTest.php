<?php
/**
 * 2.4.0 执行单第 03 项：首页发布确认框列出「有自己改动的语言」与「所有语言共用的改动」。
 * 首页只有一份文档，各语言文字在元素 data 的按语言映射里（HomeBlockTextLocalization 等）。
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublishImpactSummary;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';
require_once ROOT_PATH . '/includes/builder/PublishImpactSummary.php';

final class PublishImpactSummaryTest extends TestCase
{
    private const LANGUAGES = ['zh-CN' => '中文', 'en' => 'English', 'ja' => '日本語'];

    /** @return list<array<string,mixed>> */
    private function home(array $ctaI18n, string $image = '/uploads/a.jpg', array $faqTexts = [], string $faqShared = 'Q'): array
    {
        return [
            ['id' => 'sec_cta', 'settings' => [], 'columns' => [['id' => 'col_cta', 'elements' => [[
                'id' => 'el_cta', 'type' => 'home-block',
                'data' => ['block_type' => 'cta', 'image' => $image, '_home_block_i18n' => $ctaI18n],
            ]]]]],
            ['id' => 'sec_faq', 'settings' => [], 'columns' => [['id' => 'col_faq', 'elements' => [[
                'id' => 'el_faq', 'type' => 'faq',
                'data' => ['title' => $faqShared, '_home_faq_i18n' => ['lang' => 'zh-CN', 'texts' => $faqTexts]],
            ]]]]],
        ];
    }

    public function testChineseAndJapanesePendingChangesAreListedTogetherWithSharedFields(): void
    {
        $published = $this->home(['zh-CN' => ['override_title' => '旧'], 'ja' => ['override_title' => '旧い'], 'en' => ['override_title' => 'Old']]);
        $draft = $this->home(['zh-CN' => ['override_title' => '新'], 'ja' => ['override_title' => '新しい'], 'en' => ['override_title' => 'Old']], '/uploads/b.jpg');

        $summary = PublishImpactSummary::home($draft, $published, self::LANGUAGES);

        $this->assertFalse($summary['first_publish']);
        $this->assertSame(['zh-CN', 'ja'], array_column($summary['languages'], 'code'), 'English text is unchanged');
        $this->assertSame(['中文', '日本語'], array_column($summary['languages'], 'label'));
        $this->assertTrue($summary['shared_changed']);
        $this->assertCount(1, $summary['shared']);
        $this->assertSame('changed', $summary['shared'][0]['change']);
        $this->assertSame(['image'], $summary['shared'][0]['fields'], 'only the shared field is named; per-language maps are not shared changes');
    }

    public function testListLocalizationTextsCountPerLanguageWhileTheSourceTextIsShared(): void
    {
        $published = $this->home([], '/a.jpg', ['en' => ['data' => ['title' => 'Old Q']]]);
        $englishOnly = $this->home([], '/a.jpg', ['en' => ['data' => ['title' => 'New Q']]]);
        $summary = PublishImpactSummary::home($englishOnly, $published, self::LANGUAGES);
        $this->assertSame(['en'], array_column($summary['languages'], 'code'));
        $this->assertFalse($summary['shared_changed']);
        $this->assertSame([], $summary['shared']);

        $sourceText = $this->home([], '/a.jpg', ['en' => ['data' => ['title' => 'Old Q']]], '新问题');
        $summary = PublishImpactSummary::home($sourceText, $published, self::LANGUAGES);
        $this->assertSame([], $summary['languages']);
        $this->assertTrue($summary['shared_changed']);
        $this->assertSame(['title'], $summary['shared'][0]['fields']);
    }

    public function testNoChangesAndKeyOrderDifferencesReportNothing(): void
    {
        $published = $this->home(['zh-CN' => ['override_title' => 'A', 'override_description' => 'B']]);
        $reordered = $this->home(['zh-CN' => ['override_description' => 'B', 'override_title' => 'A']]);
        $summary = PublishImpactSummary::home($reordered, $published, self::LANGUAGES);
        $this->assertSame([], $summary['languages']);
        $this->assertFalse($summary['shared_changed']);
    }

    public function testAnEmptySharedOverrideFromTheEditorIsNotAChange(): void
    {
        // 编辑器提交时，打开前没有共享值的覆盖文字存成空串（= 跟随首页设置），访客看到的不变
        $published = $this->home(['zh-CN' => ['override_title' => 'A']]);
        $roundTrip = $published;
        $roundTrip[0]['columns'][0]['elements'][0]['data']['override_title'] = '';
        $roundTrip[0]['columns'][0]['elements'][0]['data']['override_button_text'] = '';
        $summary = PublishImpactSummary::home($roundTrip, $published, self::LANGUAGES);
        $this->assertFalse($summary['shared_changed']);
        $this->assertSame([], $summary['shared']);

        $roundTrip[0]['columns'][0]['elements'][0]['data']['override_title'] = 'Shared now';
        $summary = PublishImpactSummary::home($roundTrip, $published, self::LANGUAGES);
        $this->assertSame(['override_title'], $summary['shared'][0]['fields']);
    }

    public function testSectionReorderAdditionAndRemovalAreSharedChanges(): void
    {
        $published = $this->home(['zh-CN' => ['override_title' => 'A']]);
        $reordered = array_reverse($published);
        $summary = PublishImpactSummary::home($reordered, $published, self::LANGUAGES);
        $this->assertTrue($summary['shared_changed']);
        $this->assertContains('order', array_column($summary['shared'], 'change'));

        $removed = [$published[0]];
        $summary = PublishImpactSummary::home($removed, $published, self::LANGUAGES);
        $this->assertContains('removed', array_column($summary['shared'], 'change'));
    }

    public function testFirstPublicationAffectsEveryLanguageThroughTheSharedDocument(): void
    {
        $draft = $this->home(['ja' => ['override_title' => 'X']]);
        $summary = PublishImpactSummary::home($draft, null, self::LANGUAGES);
        $this->assertTrue($summary['first_publish']);
        $this->assertTrue($summary['shared_changed']);
        $this->assertSame(['ja'], array_column($summary['languages'], 'code'));
    }
}
