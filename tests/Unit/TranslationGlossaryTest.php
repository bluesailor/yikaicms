<?php
/**
 * 站点术语表（2.4.0 路线图 4.5 第 4 项）：站点条目优先于相同或互相包含的内置术语；没设过的站照旧用内置术语；
 * 后台条目的校验（型号、尺寸、单位不能被术语改掉，不能带标记）；单条与批量共用的 translateContentFields()
 * 里，原文出现的术语进提示词、不出现的不进，译文用了其他可接受译法照收、没用术语的要求重译；
 * 日文译法夹在别的假名汉字中间也算用到了；保存时有人改过就拒绝、各语言互不覆盖；整站模板不带也不动站点术语。
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use SiteTemplateData;
use TranslationGlossary;
use TranslationGlossaryError;
use Yikai\Tests\TestCase;

require_once ROOT_PATH . '/includes/i18n/LanguageRegistry.php';
require_once ROOT_PATH . '/includes/content_translation.php';
require_once ROOT_PATH . '/includes/TranslationGlossary.php';
require_once ROOT_PATH . '/includes/SiteTemplateData.php';

final class TranslationGlossaryTest extends TestCase
{
    protected function schemaSql(): array
    {
        return ['CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, "group" TEXT NOT NULL DEFAULT \'basic\', "key" TEXT NOT NULL UNIQUE, value TEXT, name TEXT, tip TEXT, type TEXT)'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['_test_config'] = [];
        settingModel()->clearCache();
    }

    protected function tearDown(): void
    {
        $GLOBALS['_test_config'] = [];
        parent::tearDown();
    }

    /** @param list<array{term:string,preferred:string,alternatives:list<string>}> $entries */
    private function useSiteTerms(string $lang, array $entries): void
    {
        $GLOBALS['_test_config'][TranslationGlossary::SETTING_PREFIX . $lang] = json_encode($entries, JSON_UNESCAPED_UNICODE);
    }

    public function testUpgradedSitesWithoutSettingsKeepTheBuiltInDefaults(): void
    {
        self::assertNotSame([], TranslationGlossary::defaults('es'));
        self::assertSame(TranslationGlossary::defaults('es'), translationTerms('es'));
        self::assertSame([], translationTerms('en'));
        // 内置术语照旧强制
        self::assertTrue(translationNeedsRepair('精密零部件', 'componentes preciosos', 'es'));
        self::assertFalse(translationNeedsRepair('精密零部件', 'componentes de precisión', 'es'));
    }

    public function testSiteEntriesTakePrecedenceOverMatchingAndOverlappingDefaults(): void
    {
        $defaults = ['回转支承' => ['slewing bearing'], '精密零部件' => ['precision components'], '华东地区' => ['East China']];
        $merged = TranslationGlossary::merge($defaults, ['回转支承' => ['slewing ring'], '零部件' => ['parts']]);
        self::assertSame(['回转支承' => ['slewing ring'], '零部件' => ['parts'], '华东地区' => ['East China']], $merged, '相同原文与互相包含的默认术语让位，其余保留');
        self::assertSame(['回转支承' => ['旋回輪軸受']], TranslationGlossary::merge(['回转支'  => ['旋回']], ['回转支承' => ['旋回輪軸受']]));

        // 与真实内置术语冲突（西语「精密零部件」）：站点译法生效，内置译法不再算数；不相干的内置术语照旧
        $this->useSiteTerms('es', [['term' => '精密零部件', 'preferred' => 'piezas mecanizadas', 'alternatives' => []]]);
        $terms = translationTerms('es');
        self::assertSame(['piezas mecanizadas'], $terms['精密零部件']);
        self::assertArrayHasKey('华东地区', $terms);
        self::assertFalse(translationNeedsRepair('精密零部件', 'piezas mecanizadas', 'es'));
        self::assertTrue(translationNeedsRepair('精密零部件', 'componentes de precisión', 'es'));
        self::assertTrue(translationNeedsRepair('华东地区', 'noreste de China', 'es'));
    }

    public function testJapaneseRenderingsCountEvenWhenSurroundedByOtherKanaOrKanji(): void
    {
        $this->useSiteTerms('ja', [['term' => '回转支承', 'preferred' => '旋回ベアリング', 'alternatives' => ['旋回輪軸受']]]);
        self::assertFalse(translationNeedsRepair('大型回转支承选型', '大型旋回ベアリングの選び方', 'ja'));
        self::assertFalse(translationNeedsRepair('回转支承', '旋回輪軸受を交換', 'ja'));
        self::assertTrue(translationNeedsRepair('回转支承', 'ターンテーブル軸受', 'ja'));
        // 英文等仍按词边界：slewing bearings 里的 slewing bearing 不算错，bearingless 不算用到
        $this->useSiteTerms('en', [['term' => '轴承', 'preferred' => 'bearing', 'alternatives' => []]]);
        self::assertFalse(translationNeedsRepair('轴承', 'Main bearing', 'en'));
        self::assertTrue(translationNeedsRepair('轴承', 'Bearingless design', 'en'));
        // 第 07 项：英文末词的常规复数算用到了（分类名多用复数）；不规则写法、粘连词照旧拒收
        self::assertFalse(translationNeedsRepair('轴承', 'Main bearings', 'en'));
        $this->useSiteTerms('en', [['term' => '回转支承', 'preferred' => 'slewing bearing', 'alternatives' => ['slewing ring']],
            ['term' => '齿轮箱', 'preferred' => 'gearbox', 'alternatives' => []], ['term' => '滚针', 'preferred' => 'needle assembly', 'alternatives' => []]]);
        self::assertFalse(translationNeedsRepair('回转支承', 'Slewing Bearings', 'en'));
        self::assertFalse(translationNeedsRepair('回转支承的分类说明', 'Product category for slewing rings', 'en'));
        self::assertTrue(translationNeedsRepair('回转支承', 'Slewing ringes', 'en'), 'ring 的复数不是 ringes');
        self::assertTrue(translationNeedsRepair('回转支承', 'Slewing ringside seats', 'en'));
        self::assertTrue(translationNeedsRepair('回转支承', 'Turntable bearings', 'en'));
        self::assertFalse(translationNeedsRepair('齿轮箱', 'Gearboxes', 'en'));
        self::assertTrue(translationNeedsRepair('齿轮箱', 'Gearboxs', 'en'));
        self::assertFalse(translationNeedsRepair('滚针', 'Needle assemblies', 'en'));
        self::assertTrue(translationNeedsRepair('滚针', 'Needle assemblys', 'en'));
        // 其他语言不放宽：西语等照旧只认术语表里写的原样或备选
        $this->useSiteTerms('es', [['term' => '精密零部件', 'preferred' => 'pieza mecanizada', 'alternatives' => []]]);
        self::assertFalse(translationNeedsRepair('精密零部件', 'Una pieza mecanizada', 'es'));
        self::assertTrue(translationNeedsRepair('精密零部件', 'Piezas mecanizadas', 'es'), '西语复数没写进备选就不算');
        $this->useSiteTerms('fr', [['term' => '轴承', 'preferred' => 'roulement', 'alternatives' => []]]);
        self::assertTrue(translationNeedsRepair('轴承', 'Roulements', 'fr'));
    }

    public function testFormRowsAreNormalised(): void
    {
        $entries = TranslationGlossary::normalize([
            ['term' => ' 回转支承 ', 'preferred' => 'slewing bearing', 'alternatives' => "slewing ring\n\nSlewing Bearing\nslewing ring\nturntable bearing"],
            ['term' => '', 'preferred' => '', 'alternatives' => ''],
            ['term' => 'M20 螺栓', 'preferred' => 'M20 bolt', 'alternatives' => 'M20 screw'],
            ['term' => '扭矩 35 kN·m', 'preferred' => '35 kN·m torque', 'alternatives' => ''],
        ]);
        self::assertSame([
            ['term' => '回转支承', 'preferred' => 'slewing bearing', 'alternatives' => ['slewing ring', 'turntable bearing']],
            ['term' => 'M20 螺栓', 'preferred' => 'M20 bolt', 'alternatives' => ['M20 screw']],
            ['term' => '扭矩 35 kN·m', 'preferred' => '35 kN·m torque', 'alternatives' => []],
        ], $entries);
    }

    /** @return array<string,array{0:list<array<string,string>>,1:string}> */
    public static function invalidRows(): array
    {
        return [
            'no rendering' => [[['term' => '回转支承', 'preferred' => '', 'alternatives' => 'slewing ring']], 'tg_err_required'],
            'markup' => [[['term' => '回转支承', 'preferred' => '<b>slewing bearing</b>', 'alternatives' => '']], 'tg_err_markup'],
            'model number as term' => [[['term' => 'YKS-011.25.500', 'preferred' => 'YKS-011.25.500', 'alternatives' => '']], 'tg_err_measurement'],
            'unit as term' => [[['term' => '500 mm', 'preferred' => '500 mm', 'alternatives' => '']], 'tg_err_measurement'],
            'changed bolt size' => [[['term' => 'M20 螺栓', 'preferred' => 'M24 bolt', 'alternatives' => '']], 'tg_err_tokens'],
            'changed unit in alternative' => [[['term' => '扭矩 35 kN·m', 'preferred' => '35 kN·m torque', 'alternatives' => '35 kNm torque']], 'tg_err_tokens'],
            'duplicate' => [[['term' => '回转支承', 'preferred' => 'a', 'alternatives' => ''], ['term' => '回转支承', 'preferred' => 'b', 'alternatives' => '']], 'tg_err_duplicate'],
            'too long' => [[['term' => '回转支承', 'preferred' => str_repeat('a', 101), 'alternatives' => '']], 'tg_err_length'],
        ];
    }

    /** @dataProvider invalidRows */
    public function testInvalidRowsAreRejected(array $rows, string $key): void
    {
        try {
            TranslationGlossary::normalize($rows);
            self::fail('expected ' . $key);
        } catch (TranslationGlossaryError $e) {
            self::assertSame($key, $e->getMessage());
        }
    }

    /**
     * 单条与批量都经 translateContentFields()：中文 → 英文。原文里出现的术语进提示词，不出现的不进；
     * 标题用了其他可接受译法照收；正文一处没用术语，只把那一段要求重译；型号、尺寸、链接原样。
     */
    public function testTranslationPromptsAndChecksSiteTermsWithAlternativesAndIgnoresNonmatchingTerms(): void
    {
        $this->useSiteTerms('en', [
            ['term' => '回转支承', 'preferred' => 'slewing bearing', 'alternatives' => ['slewing ring']],
            ['term' => '交叉滚子', 'preferred' => 'crossed roller', 'alternatives' => []],
        ]);
        $first = ['回转支承选型' => 'Slewing ring selection', '型号 YKS-011.25.500 ' => 'Model YKS-011.25.500 ', '回转支承' => 'turntable bearing', '，外径 500 mm' => ', outer diameter 500 mm'];
        $calls = [];
        $result = translateContentFields(
            ['title' => '回转支承选型', 'content' => '<p>型号 YKS-011.25.500 <a href="/products/yks.html">回转支承</a>，外径 500 mm</p>'],
            'en',
            static function (string $prompt, string $system = '') use (&$calls, $first): array {
                $input = json_decode(explode('Input: ', $prompt, 2)[1] ?? '', true);
                $calls[] = ['prompt' => $prompt, 'system' => $system, 'input' => $input];
                if (count($calls) === 1) return ['success' => true, 'content' => json_encode(array_map(static fn (string $t): string => $first[$t] ?? $t, $input))];
                return ['success' => true, 'content' => json_encode(array_map(static fn (string $t): string => $t === '回转支承' ? 'slewing bearing' : $t, $input))];
            }
        );
        self::assertCount(2, $calls, '一次翻译 + 一次只针对没用术语那段的重译');
        self::assertStringContainsString('"回转支承":["slewing bearing","slewing ring"]', $calls[0]['system']);
        self::assertStringNotContainsString('交叉滚子', $calls[0]['system'], '原文没有的术语不进提示词');
        self::assertSame(['回转支承'], array_values($calls[1]['input']), '只重译没用术语的那一段');
        self::assertSame('Slewing ring selection', $result['title'], '其他可接受译法照收');
        self::assertSame('<p>Model YKS-011.25.500 <a href="/products/yks.html">slewing bearing</a>, outer diameter 500 mm</p>', $result['content']);
    }

    public function testJapaneseTranslationAcceptsTheAlternativeInsideLongerText(): void
    {
        $this->useSiteTerms('ja', [['term' => '回转支承', 'preferred' => '旋回ベアリング', 'alternatives' => ['旋回輪軸受']]]);
        $calls = 0;
        $result = translateContentFields(['title' => '大型回转支承选型'], 'ja', static function (string $prompt) use (&$calls): array {
            $calls++;
            $input = json_decode(explode('Input: ', $prompt, 2)[1] ?? '', true);
            return ['success' => true, 'content' => json_encode(array_map(static fn (string $t): string => $t === '' ? '' : '大型旋回輪軸受の選び方', $input), JSON_UNESCAPED_UNICODE)];
        });
        self::assertSame(1, $calls);
        self::assertSame('大型旋回輪軸受の選び方', $result['title']);
    }

    public function testSavingReplacesOneLanguageAndRejectsAStaleVersion(): void
    {
        $en = [['term' => '回转支承', 'preferred' => 'slewing bearing', 'alternatives' => ['slewing ring']]];
        $ja = [['term' => '回转支承', 'preferred' => '旋回ベアリング', 'alternatives' => []]];
        TranslationGlossary::save('en', $en, hash('sha256', ''));
        TranslationGlossary::save('ja', $ja, hash('sha256', ''));
        $stored = static fn (string $lang): string => (string) db()->fetchColumn('SELECT value FROM settings WHERE "key" = ?', [TranslationGlossary::SETTING_PREFIX . $lang]);
        self::assertSame($en, json_decode($stored('en'), true));
        self::assertSame($ja, json_decode($stored('ja'), true), '各语言一行设置，互不覆盖');
        self::assertSame('translation', db()->fetchColumn('SELECT "group" FROM settings WHERE "key" = ?', [TranslationGlossary::SETTING_PREFIX . 'en']));

        // 页面打开时是空表：别人存过之后再存，拒绝，存的值不变
        try {
            TranslationGlossary::save('en', [], hash('sha256', ''));
            self::fail('stale version accepted');
        } catch (TranslationGlossaryError $e) {
            self::assertSame('tg_err_conflict', $e->getMessage());
        }
        self::assertSame($en, json_decode($stored('en'), true));
        // 用当前版本：清空成功
        TranslationGlossary::save('en', [], hash('sha256', $stored('en')));
        self::assertSame('', $stored('en'));
    }

    public function testSiteTemplatesNeitherCarryNorReplaceSiteTerms(): void
    {
        foreach (['en', 'ja', 'zh-TW'] as $lang) {
            self::assertFalse(SiteTemplateData::settingAllowed(TranslationGlossary::SETTING_PREFIX . $lang), $lang);
        }
    }
}
