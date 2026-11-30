<?php
/**
 * 首页数据统计文案按语言存储（2026-11-30 交接单 P1）：在一种语言里改一条文案，
 * 只影响这一条、这一种语言；其余条目、其它语言、共享数字与图标、旧的自定义文案都不变。
 */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';

final class HomeStatsLocalizationTest extends TestCase
{
    private const LABELS = [
        'zh-CN' => ['年行业经验', '服务客户', '成功案例', '客户满意度'],
        'en' => ['Years Experience', 'Customers Served', 'Success Cases', 'Customer Satisfaction'],
        'ja' => ['年の業界経験', 'お客様実績', '成功事例', '顧客満足度'],
    ];

    private mixed $previous;

    protected function setUp(): void
    {
        $this->previous = $GLOBALS['yikai_config_runtime_overrides'] ?? null;
        $settings = ['site_lang' => 'zh-CN', 'home_stats' => ''];
        foreach (self::LABELS as $language => $labels) {
            foreach ($labels as $index => $label) {
                $settings['home_stat_' . ($index + 1) . '_text_' . $language] = $label;
            }
        }
        $GLOBALS['yikai_config_runtime_overrides'] = $settings;
        HomeStatsLocalization::resetCache();
    }

    protected function tearDown(): void
    {
        HomeStatsLocalization::resetCache();
        if ($this->previous === null) {
            unset($GLOBALS['yikai_config_runtime_overrides']);
        } else {
            $GLOBALS['yikai_config_runtime_overrides'] = $this->previous;
        }
    }

    /** 不定义 SITE_LANG 的测试按 site_lang 切换当前语言（与 HomeAboutLocalizationTest 同法）。 */
    private function language(string $language): void
    {
        $GLOBALS['yikai_config_runtime_overrides']['site_lang'] = $language;
        HomeStatsLocalization::resetCache();
    }

    /** @param array<string,mixed> $data @return array<int,mixed> */
    private static function sections(array $data): array
    {
        return [['id' => 's', 'type' => 'section', 'settings' => [], 'columns' => [['id' => 'c', 'span' => 12, 'elements' => [
            ['id' => 'stats', 'type' => 'home-block', 'data' => array_merge(['block_type' => 'stats', 'enabled' => true], $data)],
        ]]]]];
    }

    /** @param array<int,mixed> $sections @return array<string,mixed> */
    private static function data(array $sections): array
    {
        return $sections[0]['columns'][0]['elements'][0]['data'];
    }

    /** @param array<string,mixed> $data @return list<string> */
    private static function rendered(array $data): array
    {
        return array_column(HomeBloxBlockSchema::normalize($data)['stats_items'], 'label');
    }

    /** @param array<string,mixed> $data @return list<string> */
    private static function numbers(array $data): array
    {
        return array_column(HomeBloxBlockSchema::normalize($data)['stats_items'], 'number');
    }

    /**
     * 模拟编辑器：forEditor 打开 → BloxHomeFieldStore.setValue() 首次改嵌套字段时把四条种子整组写进
     * stats_items → 改一条 → fromEditorJson 保存。
     *
     * @param array<int,mixed> $stored
     * @param array<int,array<string,string>> $edits 下标 => 字段 => 值
     * @return array<int,mixed>
     */
    private function editAndSave(array $stored, string $language, array $edits): array
    {
        $this->language($language);
        $seeds = HomeBloxBlockSchema::statsSeedItems();
        $view = HomeStatsLocalization::forEditor($stored, $language, array_column($seeds, 'label'));
        $data = self::data($view);
        if (!is_array($data['stats_items'] ?? null)) {
            $data['stats_items'] = $seeds;
        }
        foreach ($edits as $index => $fields) {
            foreach ($fields as $field => $value) {
                $data['stats_items'][$index][$field] = $value;
            }
        }
        $view[0]['columns'][0]['elements'][0]['data'] = $data;
        $saved = json_decode(HomeStatsLocalization::fromEditorJson((string) json_encode($view, JSON_UNESCAPED_UNICODE)), true);
        self::assertIsArray($saved);
        self::assertArrayNotHasKey(HomeStatsLocalization::EDIT_KEY, self::data($saved));
        return $saved;
    }

    public function testOneEnglishLabelIsStoredForThatItemAndLanguageOnly(): void
    {
        $saved = $this->editAndSave(self::sections([]), 'en', [1 => ['label' => 'EN-STATS-QA-1130']]);
        $data = self::data($saved);

        self::assertSame(['en' => [1 => 'EN-STATS-QA-1130']], $data[HomeStatsLocalization::KEY]);
        foreach ($data['stats_items'] as $item) {
            self::assertArrayNotHasKey('label', $item, 'materialized seed labels must not stay in the shared items');
        }
        self::assertStringContainsString('"stats_labels":{"en":{"1":"EN-STATS-QA-1130"}}', (string) json_encode($saved, JSON_UNESCAPED_UNICODE));

        $this->language('en');
        self::assertSame(['Years Experience', 'EN-STATS-QA-1130', 'Success Cases', 'Customer Satisfaction'], self::rendered($data));
        $this->language('ja');
        self::assertSame(self::LABELS['ja'], self::rendered($data));
        $this->language('zh-CN');
        self::assertSame(self::LABELS['zh-CN'], self::rendered($data));
    }

    public function testReopeningShowsEachLanguageAndASecondLanguageEditKeepsTheFirst(): void
    {
        $saved = $this->editAndSave(self::sections([]), 'en', [1 => ['label' => 'EN marker']]);

        $this->language('ja');
        $jaView = self::data(HomeStatsLocalization::forEditor($saved, 'ja', self::LABELS['ja']));
        foreach ($jaView['stats_items'] as $item) {
            self::assertArrayNotHasKey('label', $item, 'ja inherits all four labels');
        }
        $this->language('en');
        $enView = self::data(HomeStatsLocalization::forEditor($saved, 'en', self::LABELS['en']));
        self::assertSame('EN marker', $enView['stats_items'][1]['label']);
        self::assertSame([null, 'EN marker', null, null], $enView[HomeStatsLocalization::EDIT_KEY]['shown']);

        $saved = $this->editAndSave($saved, 'ja', [3 => ['label' => 'JA marker']]);
        self::assertSame(['en' => [1 => 'EN marker'], 'ja' => [3 => 'JA marker']], self::data($saved)[HomeStatsLocalization::KEY]);

        // Saving English again without touching the label keeps the override; clearing it returns to inheritance.
        $again = $this->editAndSave($saved, 'en', [0 => ['number' => '12+']]);
        self::assertSame('EN marker', self::data($again)[HomeStatsLocalization::KEY]['en'][1]);
        self::assertSame('12+', self::data($again)['stats_items'][0]['number']);
        $cleared = $this->editAndSave($again, 'en', [1 => ['label' => '']]);
        self::assertSame(['ja' => [3 => 'JA marker']], self::data($cleared)[HomeStatsLocalization::KEY]);
    }

    public function testSharedNumbersIconsAndUnscopedCustomLabelsArePreserved(): void
    {
        $stored = self::sections(['stats_items' => [
            ['number' => '25+', 'icon' => 'star'], [], [], ['label' => 'Custom for all languages'],
        ]]);
        foreach (['zh-CN', 'en', 'ja'] as $language) {
            $this->language($language);
            self::assertSame('Custom for all languages', self::rendered(self::data($stored))[3], $language);
            self::assertSame('25+', self::numbers(self::data($stored))[0], $language);
        }

        // A locale-specific edit of the custom label wins only in that language.
        $saved = $this->editAndSave($stored, 'en', [3 => ['label' => 'EN custom']]);
        $data = self::data($saved);
        self::assertSame('Custom for all languages', $data['stats_items'][3]['label']);
        self::assertSame(['number' => '25+', 'icon' => 'star'], $data['stats_items'][0]);
        $this->language('en');
        self::assertSame('EN custom', self::rendered($data)[3]);
        $this->language('ja');
        self::assertSame(['年の業界経験', 'お客様実績', '成功事例', 'Custom for all languages'], self::rendered($data));
        self::assertSame(['25+', '1000+', '50+', '100%'], self::numbers($data));
        self::assertSame('star', HomeBloxBlockSchema::normalize($data)['stats_items'][0]['icon']);
    }

    public function testEditorViewRendersTheLabelsTheEditorShows(): void
    {
        $this->language('en');
        $data = self::data(self::sections([
            'stats_items' => [[], ['label' => 'Typed but unsaved']],
            HomeStatsLocalization::KEY => ['en' => ['1' => 'Saved override']],
            HomeStatsLocalization::EDIT_KEY => ['lang' => 'en'],
        ]));
        self::assertSame('Typed but unsaved', self::rendered($data)[1]);
    }

    public function testSubmittedOverridesAreSanitized(): void
    {
        $json = (string) json_encode(self::sections([HomeStatsLocalization::KEY => [
            'en' => ['1' => '<b>Bold</b> label', '7' => 'out of range', 'x' => 'bad index', '2' => ''],
            'xx-INVALID' => ['1' => 'unknown language'],
        ]]));
        $data = self::data(json_decode(HomeStatsLocalization::fromEditorJson($json), true));
        self::assertSame(['en' => [1 => 'Bold label']], $data[HomeStatsLocalization::KEY]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testInheritedLabelCopiesFromTheOldDefectFollowEachLanguageAndAreCleanedOnSave(): void
    {
        if (!function_exists('enabledLanguages')) {
            /** @return array<string,string> */
            function enabledLanguages(): array { return ['zh-CN' => '中文', 'en' => 'English', 'ja' => '日本語']; }
        }
        // v2.3.2 saved the English editor's four inherited labels into the shared items.
        $stored = self::sections(['stats_items' => array_map(
            static fn (string $label): array => ['label' => $label],
            self::LABELS['en']
        )]);
        $this->language('ja');
        self::assertSame(self::LABELS['ja'], self::rendered(self::data($stored)));
        $this->language('zh-CN');
        self::assertSame(self::LABELS['zh-CN'], self::rendered(self::data($stored)));

        $saved = $this->editAndSave($stored, 'ja', [0 => ['label' => 'JA marker']]);
        $data = self::data($saved);
        foreach ($data['stats_items'] as $item) {
            self::assertArrayNotHasKey('label', $item);
        }
        self::assertSame(['ja' => [0 => 'JA marker']], $data[HomeStatsLocalization::KEY]);
        $this->language('en');
        self::assertSame(self::LABELS['en'], self::rendered($data));
    }
}
