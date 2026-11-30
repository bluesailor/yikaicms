<?php
/**
 * 首页数据统计、优势条目文字按语言存储（2026-11-30 交接单 P1）：在一种语言里改一条文字，
 * 只影响这一条、这一字段、这一种语言；其余条目、其它语言、共享数字与图标、旧的自定义文字都不变。
 */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';

final class HomeItemTextLocalizationTest extends TestCase
{
    private const LABELS = [
        'zh-CN' => ['年行业经验', '服务客户', '成功案例', '客户满意度'],
        'en' => ['Years Experience', 'Customers Served', 'Success Cases', 'Customer Satisfaction'],
        'ja' => ['年の業界経験', 'お客様実績', '成功事例', '顧客満足度'],
    ];

    private const ADVANTAGES = [
        'zh-CN' => [['品质保证', '严格把控质量'], ['技术领先', '持续研发创新'], ['快速交付', '准时交付订单'], ['贴心服务', '全程专人跟进']],
        'en' => [['Quality', 'Strict quality control'], ['Technology', 'Continuous R&D'], ['Fast delivery', 'Orders on time'], ['Service', 'Dedicated support']],
        'ja' => [['品質保証', '厳格な品質管理'], ['技術力', '継続的な研究開発'], ['迅速な納品', '納期厳守'], ['丁寧な対応', '専任担当者']],
    ];

    private mixed $previous;

    protected function setUp(): void
    {
        $this->previous = $GLOBALS['yikai_config_runtime_overrides'] ?? null;
        $settings = ['site_lang' => 'zh-CN', 'home_stats' => '', 'home_advantages' => ''];
        foreach (self::LABELS as $language => $labels) {
            foreach ($labels as $index => $label) {
                $settings['home_stat_' . ($index + 1) . '_text_' . $language] = $label;
            }
        }
        foreach (self::ADVANTAGES as $language => $pairs) {
            foreach ($pairs as $index => [$title, $description]) {
                $settings['home_adv_' . ($index + 1) . '_title_' . $language] = $title;
                $settings['home_adv_' . ($index + 1) . '_desc_' . $language] = $description;
            }
        }
        $GLOBALS['yikai_config_runtime_overrides'] = $settings;
        HomeItemTextLocalization::resetCache();
    }

    protected function tearDown(): void
    {
        HomeItemTextLocalization::resetCache();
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
        HomeItemTextLocalization::resetCache();
    }

    /** @param array<string,mixed> $data @return array<int,mixed> */
    private static function sections(array $data, string $type = 'stats'): array
    {
        return [['id' => 's', 'type' => 'section', 'settings' => [], 'columns' => [['id' => 'c', 'span' => 12, 'elements' => [
            ['id' => 'b', 'type' => 'home-block', 'data' => array_merge(['block_type' => $type, 'enabled' => true], $data)],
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

    /** @param array<string,mixed> $data @return list<array{0:string,1:string}> */
    private static function advantages(array $data): array
    {
        return array_map(
            static fn (array $item): array => [$item['title'], $item['description']],
            HomeBloxBlockSchema::normalize($data)['advantage_items']
        );
    }

    /** @param array<string,mixed> $data @return list<string> */
    private static function numbers(array $data): array
    {
        return array_column(HomeBloxBlockSchema::normalize($data)['stats_items'], 'number');
    }

    /**
     * 模拟编辑器：forEditor 打开 → BloxHomeFieldStore.setValue() 首次改嵌套字段时把四条种子整组写进
     * 条目数组 → 改字段 → fromEditorJson 保存。
     *
     * @param array<int,mixed> $stored
     * @param array<int,array<string,string>> $edits 下标 => 字段 => 值
     * @return array<int,mixed>
     */
    private function editAndSave(array $stored, string $language, array $edits): array
    {
        $this->language($language);
        $seeds = ['stats' => HomeBloxBlockSchema::statsSeedItems(), 'advantage' => HomeBloxBlockSchema::advantageSeedItems()];
        $view = HomeItemTextLocalization::forEditor($stored, $language, $seeds);
        $data = self::data($view);
        $itemsKey = $data['block_type'] === 'advantage' ? 'advantage_items' : 'stats_items';
        if (!is_array($data[$itemsKey] ?? null)) {
            $data[$itemsKey] = $seeds[$data['block_type']];
        }
        foreach ($edits as $index => $fields) {
            foreach ($fields as $field => $value) {
                $data[$itemsKey][$index][$field] = $value;
            }
        }
        $view[0]['columns'][0]['elements'][0]['data'] = $data;
        $saved = json_decode(HomeItemTextLocalization::fromEditorJson((string) json_encode($view, JSON_UNESCAPED_UNICODE)), true);
        self::assertIsArray($saved);
        self::assertArrayNotHasKey(HomeItemTextLocalization::EDIT_KEY, self::data($saved));
        return $saved;
    }

    public function testOneEnglishLabelIsStoredForThatItemAndLanguageOnly(): void
    {
        $saved = $this->editAndSave(self::sections([]), 'en', [1 => ['label' => 'EN-STATS-QA-1130']]);
        $data = self::data($saved);

        self::assertSame(['en' => [1 => ['label' => 'EN-STATS-QA-1130']]], $data['stats_labels']);
        foreach ($data['stats_items'] as $item) {
            self::assertArrayNotHasKey('label', $item, 'materialized seed labels must not stay in the shared items');
        }
        self::assertStringContainsString('"stats_labels":{"en":{"1":{"label":"EN-STATS-QA-1130"}}}', (string) json_encode($saved, JSON_UNESCAPED_UNICODE));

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
        $jaView = self::data(HomeItemTextLocalization::forEditor($saved, 'ja', ['stats' => HomeBloxBlockSchema::statsSeedItems()]));
        foreach ($jaView['stats_items'] as $item) {
            self::assertArrayNotHasKey('label', $item, 'ja inherits all four labels');
        }
        $this->language('en');
        $enView = self::data(HomeItemTextLocalization::forEditor($saved, 'en', ['stats' => HomeBloxBlockSchema::statsSeedItems()]));
        self::assertSame('EN marker', $enView['stats_items'][1]['label']);
        self::assertSame('EN marker', $enView[HomeItemTextLocalization::EDIT_KEY]['shown'][1]['label']);
        self::assertNull($enView[HomeItemTextLocalization::EDIT_KEY]['shown'][0]['label']);

        $saved = $this->editAndSave($saved, 'ja', [3 => ['label' => 'JA marker']]);
        self::assertSame(['en' => [1 => ['label' => 'EN marker']], 'ja' => [3 => ['label' => 'JA marker']]], self::data($saved)['stats_labels']);

        // Saving English again without touching the label keeps the override; clearing it returns to inheritance.
        $again = $this->editAndSave($saved, 'en', [0 => ['number' => '12+']]);
        self::assertSame('EN marker', self::data($again)['stats_labels']['en'][1]['label']);
        self::assertSame('12+', self::data($again)['stats_items'][0]['number']);
        $cleared = $this->editAndSave($again, 'en', [1 => ['label' => '']]);
        self::assertSame(['ja' => [3 => ['label' => 'JA marker']]], self::data($cleared)['stats_labels']);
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
        self::assertSame('25+', self::numbers($data)[0]);
        self::assertSame('star', HomeBloxBlockSchema::normalize($data)['stats_items'][0]['icon']);
    }

    public function testAdvantageTitleAndDescriptionAreStoredPerFieldAndLanguage(): void
    {
        // Inherited advantage text comes from the per-language settings, not hard-coded language-pack strings.
        foreach (['zh-CN', 'en', 'ja'] as $language) {
            $this->language($language);
            self::assertSame(self::ADVANTAGES[$language], self::advantages(self::data(self::sections([], 'advantage'))), $language);
        }

        $saved = $this->editAndSave(self::sections([], 'advantage'), 'en', [2 => ['title' => 'EN title', 'description' => 'EN description']]);
        $data = self::data($saved);
        self::assertSame(['en' => [2 => ['title' => 'EN title', 'description' => 'EN description']]], $data['advantage_texts']);
        foreach ($data['advantage_items'] as $item) {
            self::assertArrayNotHasKey('title', $item);
            self::assertArrayNotHasKey('description', $item);
        }

        $this->language('en');
        $english = self::ADVANTAGES['en'];
        $english[2] = ['EN title', 'EN description'];
        self::assertSame($english, self::advantages($data));
        $this->language('ja');
        self::assertSame(self::ADVANTAGES['ja'], self::advantages($data));

        // Editing only the Japanese description keeps the inherited Japanese title and the English edit.
        $saved = $this->editAndSave($saved, 'ja', [0 => ['description' => 'JA description']]);
        self::assertSame([
            'en' => [2 => ['title' => 'EN title', 'description' => 'EN description']],
            'ja' => [0 => ['description' => 'JA description']],
        ], self::data($saved)['advantage_texts']);
        $this->language('ja');
        self::assertSame(['品質保証', 'JA description'], self::advantages(self::data($saved))[0]);
    }

    public function testEditorViewRendersTheTextsTheEditorShows(): void
    {
        $this->language('en');
        $data = self::data(self::sections([
            'stats_items' => [[], ['label' => 'Typed but unsaved']],
            'stats_labels' => ['en' => ['1' => ['label' => 'Saved override']]],
            HomeItemTextLocalization::EDIT_KEY => ['lang' => 'en'],
        ]));
        self::assertSame('Typed but unsaved', self::rendered($data)[1]);
    }

    public function testSubmittedOverridesAreSanitized(): void
    {
        $json = (string) json_encode(self::sections(['advantage_texts' => [
            'en' => ['1' => ['title' => '<b>Bold</b> title', 'icon' => 'not translatable'], '7' => ['title' => 'out of range'],
                'x' => ['title' => 'bad index'], '2' => ['title' => ''], '3' => 'not an object'],
            'xx-INVALID' => ['1' => ['title' => 'unknown language']],
        ]], 'advantage'));
        $data = self::data(json_decode(HomeItemTextLocalization::fromEditorJson($json), true));
        self::assertSame(['en' => [1 => ['title' => 'Bold title']]], $data['advantage_texts']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testInheritedCopiesFromTheOldDefectFollowEachLanguageAndAreCleanedOnSave(): void
    {
        if (!function_exists('enabledLanguages')) {
            /** @return array<string,string> */
            function enabledLanguages(): array { return ['zh-CN' => '中文', 'en' => 'English', 'ja' => '日本語']; }
        }
        // v2.3.2 saved the English editor's inherited texts into the shared items.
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
        self::assertSame(['ja' => [0 => ['label' => 'JA marker']]], $data['stats_labels']);
        $this->language('en');
        self::assertSame(self::LABELS['en'], self::rendered($data));

        $advantages = self::sections(['advantage_items' => array_map(
            static fn (array $pair): array => ['icon' => 'star', 'title' => $pair[0], 'description' => $pair[1]],
            self::ADVANTAGES['en']
        )], 'advantage');
        $this->language('ja');
        self::assertSame(self::ADVANTAGES['ja'], self::advantages(self::data($advantages)));
        self::assertSame('star', HomeBloxBlockSchema::normalize(self::data($advantages))['advantage_items'][0]['icon']);
    }
}
