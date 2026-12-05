<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/includes/i18n/LanguageRegistry.php';
require_once dirname(__DIR__, 2) . '/includes/content_translation.php';
require_once dirname(__DIR__, 2) . '/includes/ProductSpecTranslation.php';

/**
 * 按参数定义的规格翻译规则（2.4.0，路线图 §4.5 第 3 项）：原样保留、只翻名称、翻译值，未设置时与 2.3.4 相同；
 * 已有的译文与名称不被直接改；数字、符号、单位被改动的机器译文只进待审，审阅时标出变化。
 * 写库场景在独立进程里跑（完整表结构、按词典回答的假服务商），见 tests/fixtures/product-spec-translation-probe.php。
 */
final class ProductSpecTranslationTest extends TestCase
{
    public function testTokensCatchChangedNumbersSymbolsAndUnitsButNotSpacingOrWidth(): void
    {
        $same = static fn (string $a, string $b): bool => !ProductSpecTranslation::drifted(ProductSpecTranslation::tokenDiff($a, $b));
        self::assertTrue($same('额定载荷 25 kN', 'Rated load 25 kN'));
        self::assertTrue($same('额定载荷 25 kN', '定格荷重 25kN'), '数字与单位之间的空格不算改动');
        self::assertTrue($same('外径 320 mm', '外径 ３２０ ｍｍ'), '全角数字、字母按半角比');
        self::assertTrue($same('最大 35 kN·m（静态）', 'Max. 35 kN·m (static)'));
        self::assertTrue($same('型号 YKS-011.25.500', 'Model YKS-011.25.500'));
        self::assertTrue($same('42CrMo 合金钢', '42CrMo alloy steel'));
        self::assertTrue($same('转速 1500 r/min', 'Speed 1500 r/min'));

        self::assertSame(['missing' => ['kN', 'm', '·'], 'added' => ['kNm']], ProductSpecTranslation::tokenDiff('最大 35 kN·m', 'Max. 35 kNm'));
        self::assertSame(['missing' => ['±'], 'added' => []], ProductSpecTranslation::tokenDiff('公差 ±0.05 mm', 'Tolerance 0.05 mm'));
        self::assertSame(['missing' => ['×'], 'added' => ['x']], ProductSpecTranslation::tokenDiff('螺栓 M20×1.5', 'Bolt M20x1.5'));
        self::assertSame(['missing' => ['320'], 'added' => ['32']], ProductSpecTranslation::tokenDiff('外径 320 mm', 'Outer diameter 32 mm'));
        self::assertSame(['missing' => ['mm'], 'added' => ['cm']], ProductSpecTranslation::tokenDiff('长 25 mm', 'Length 25 cm'));
        self::assertSame(['missing' => ['℃'], 'added' => ['C', '°']], ProductSpecTranslation::tokenDiff('-20 ~ 70 ℃', '-20 ~ 70 °C'), '符号写法变了也标出来，由人决定');
        self::assertSame(['missing' => ['t'], 'added' => []], ProductSpecTranslation::tokenDiff('载荷 5 t', 'Load 5'), '紧跟数字的单字母单位也算');
        self::assertSame([], ProductSpecTranslation::tokens('A steel ring for heavy loads'), '普通英文单词不算单位');
    }

    public function testLegacyRowsOfValueRuleKeepTheSourceWhenTheModelChangesTokens(): void
    {
        $source = json_encode([['name' => '安装方式', 'value' => '螺栓连接 M20×1.5'], ['name' => '润滑', 'value' => '锂基润滑脂']], JSON_UNESCAPED_UNICODE);
        $model = json_encode([['name' => 'Mounting', 'value' => 'Bolted M20x1.5'], ['name' => 'Lubrication', 'value' => 'Lithium grease']]);
        $guarded = ProductSpecTranslation::guardLegacy($source, $model, ['安装方式' => 'value']);
        self::assertTrue($guarded['drift']);
        self::assertSame([['name' => '安装方式', 'value' => '螺栓连接 M20×1.5'], ['name' => 'Lubrication', 'value' => 'Lithium grease']],
            json_decode($guarded['specs'], true), '只换回改了数字符号单位的那一行');

        $flat = ProductSpecTranslation::guardLegacy('{"扭矩":"最大 35 kN·m"}', '{"Torque":"Max. 35 kNm"}', ['扭矩' => 'value']);
        self::assertSame(['扭矩' => '最大 35 kN·m'], json_decode($flat['specs'], true), '{名称: 值} 写法同样处理');

        $unset = ProductSpecTranslation::guardLegacy($source, $model, []);
        self::assertFalse($unset['drift'], '没设规则的行与 2.3.4 相同，不拦');
        self::assertSame($model, $unset['specs']);
        $fine = json_encode([['name' => 'Mounting', 'value' => 'Bolted M20×1.5'], ['name' => 'Lubrication', 'value' => 'Lithium grease']], JSON_UNESCAPED_UNICODE);
        self::assertFalse(ProductSpecTranslation::guardLegacy($source, $fine, ['安装方式' => 'value'])['drift']);
    }

    public function testLegacyRowRulesDecideWhatIsSentToTheModel(): void
    {
        $sent = [];
        $chat = static function (string $prompt) use (&$sent): array {
            $input = json_decode(explode('Input: ', $prompt, 2)[1], true);
            array_push($sent, ...array_values($input));
            return ['success' => true, 'content' => json_encode(array_map(static fn (string $text): string => 'EN ' . crc32($text), $input))];
        };
        $source = ['title' => '回转支承', 'content' => '', 'specs' => json_encode([
            ['name' => '型号', 'value' => '单排球式'],
            ['name' => '齿数', 'value' => '外齿 96 齿'],
            ['name' => '安装方式', 'value' => '螺栓连接'],
            ['name' => '润滑', 'value' => '锂基润滑脂'],
        ], JSON_UNESCAPED_UNICODE), 'product_spec_rules' => ['型号' => 'keep', '齿数' => 'label', '安装方式' => 'value']];
        $result = translateContentFields($source, 'en', $chat);
        $specs = json_decode($result['specs'], true);
        self::assertSame(['name' => '型号', 'value' => '单排球式'], $specs[0], '原样保留：名称和值都不送模型');
        self::assertSame('外齿 96 齿', $specs[1]['value'], '只翻名称：值原样');
        self::assertSame('EN ' . crc32('齿数'), $specs[1]['name']);
        self::assertSame('EN ' . crc32('螺栓连接'), $specs[2]['value'], '翻译值');
        self::assertSame('EN ' . crc32('锂基润滑脂'), $specs[3]['value'], '没有对应的行与 2.3.4 相同');
        self::assertNotContains('型号', $sent);
        self::assertNotContains('单排球式', $sent);
        self::assertNotContains('外齿 96 齿', $sent);

        // 旧 CSV 导入的 [{key,value}] 行：名称在 key 里，只翻名称时也要翻它；{名称: 值} 写法同样按名称找规则
        $csv = translateContentFields(['title' => '标题', 'content' => '', 'product_spec_rules' => ['齿数' => 'label', '型号' => 'keep'],
            'specs' => json_encode([['key' => '齿数', 'value' => '外齿 96 齿'], ['key' => '型号', 'value' => '单排球式']], JSON_UNESCAPED_UNICODE)], 'en', $chat);
        self::assertSame([['key' => 'EN ' . crc32('齿数'), 'value' => '外齿 96 齿'], ['key' => '型号', 'value' => '单排球式']], json_decode($csv['specs'], true));
        $flat = translateContentFields(['title' => '标题', 'content' => '', 'product_spec_rules' => ['齿数' => 'label', '型号' => 'keep'],
            'specs' => json_encode(['齿数' => '外齿 96 齿', '型号' => '单排球式'], JSON_UNESCAPED_UNICODE)], 'en', $chat);
        self::assertSame(['EN ' . crc32('齿数') => '外齿 96 齿', '型号' => '单排球式'], json_decode($flat['specs'], true));

        // 结构化参数要翻译的名称与文本值：与原文一起带回，供写库时核对原文没变
        $texts = translateContentFields(['title' => '标题', 'content' => '', 'product_spec_texts' => ['spec_label:torque' => '扭矩', 'spec_text:torque' => '最大 35 kN·m']], 'en', $chat);
        self::assertSame(['spec_label:torque' => 'EN ' . crc32('扭矩'), 'spec_text:torque' => 'EN ' . crc32('最大 35 kN·m')], $texts['product_spec_texts']);
        self::assertSame(['spec_label:torque' => '扭矩', 'spec_text:torque' => '最大 35 kN·m'], $texts['product_spec_sources']);
        self::assertArrayNotHasKey('pspec_0', $texts);
    }

    /** @return array<string,mixed> */
    private function probe(string $scenario): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT_PATH . '/tests/fixtures/product-spec-translation-probe.php') . ' ' . escapeshellarg($scenario);
        $lines = [];
        $exit = 0;
        exec($cmd . ' 2>&1', $lines, $exit);
        self::assertSame(0, $exit, "探针执行失败：\n" . implode("\n", $lines));
        $decoded = json_decode(implode("\n", $lines), true);
        self::assertIsArray($decoded, '探针输出不是 JSON：' . implode("\n", $lines));
        self::assertFalse($decoded['in_transaction'], '事务必须收尾');
        return $decoded;
    }

    public function testBatchTranslationIntoEnglishAndJapaneseFollowsEachDefinitionsRule(): void
    {
        $r = $this->probe('batch_new');
        self::assertSame([['lang' => 'en', 'status' => 'applied', 'error' => ''], ['lang' => 'ja', 'status' => 'applied', 'error' => '']], $r['items']);
        foreach (['en', 'ja'] as $lang) {
            // 原样保留：型号、公差与原文逐字符一致，没送模型
            self::assertSame('YKS-011.25.500', $r[$lang]['texts']['model_no'], $lang);
            self::assertSame('±0.05 mm', $r[$lang]['texts']['tolerance'], $lang);
            self::assertNotContains('YKS-011.25.500', $r['sent'][$lang]);
            self::assertNotContains('±0.05 mm', $r['sent'][$lang]);
            self::assertNotContains('型号', $r['sent'][$lang], '原样保留的名称不送模型');
            // 未设置规则的参数与 2.3.4 相同：值留空、名称不翻；停用的定义不处理
            self::assertArrayNotHasKey('note', $r[$lang]['texts']);
            self::assertNotContains('出厂前逐件检测', $r['sent'][$lang]);
            self::assertNotContains('检验', $r['sent'][$lang]);
            self::assertArrayNotHasKey('old_grade', $r[$lang]['texts']);
            self::assertNotContains('A 级', $r['sent'][$lang]);
            self::assertSame(0, $r[$lang]['status'], '机器译文仍是草稿');
            self::assertSame('machine', $r[$lang]['link_state']);
            // 旧规格：原样保留的行名称和值不变，只翻名称的行值不变
            self::assertSame(['name' => '型号', 'value' => '011.25.500'], $r[$lang]['specs'][0]);
            self::assertSame('Z=96', $r[$lang]['specs'][1]['value']);
            self::assertSame('-20 ~ 70 ℃', $r[$lang]['specs'][3]['value']);
        }
        self::assertTrue($r['shared_unchanged'], '数值、范围是各语言共用的值，翻译不碰');
        self::assertArrayHasKey('note', $r['source_texts']);

        // 名称：只翻名称、翻译值的定义补上目标语言名称；人填好的英文名称不送模型、不改；原样保留的不补
        self::assertSame(['en' => 'Outer diameter', 'ja' => '外径', 'zh-CN' => '外径'], $r['labels']['outer_dia']);
        self::assertSame(['en' => 'Rated load', 'ja' => '定格荷重', 'zh-CN' => '额定载荷'], $r['labels']['rated_load']);
        self::assertNotContains('额定载荷', $r['sent']['en']);
        self::assertSame(['zh-CN' => '型号'], $r['labels']['model_no']);
        self::assertSame(['zh-CN' => '检验'], $r['labels']['note']);

        // 翻译值：日文数字符号单位一致，直接写；英文把 kN·m 改成 kNm，不写，进待审
        self::assertSame('最大 35 kN·m（静的）', $r['ja']['texts']['torque']);
        self::assertSame('42CrMo 合金鋼', $r['ja']['texts']['material']);
        self::assertSame('42CrMo alloy steel', $r['en']['texts']['material']);
        self::assertArrayNotHasKey('torque', $r['en']['texts'], '数字符号单位变了的机器译文不直接写');
        self::assertNull($r['ja']['proposal'], '日文没有要审的项');
        self::assertSame([['field' => 'spec_text:torque', 'kind' => 'text', 'code' => 'torque', 'source' => '最大 35 kN·m（静态）',
            'value' => 'Max. 35 kNm (static)', 'before' => '']], $r['en']['proposal']['product_specs']);
        // 旧规格「翻译值」的行：英文把 × 改成 x，先照抄原文，机器译文待审；日文没改，直接写
        self::assertSame(['name' => '安装方式', 'value' => '螺栓连接 M20×1.5'], $r['en']['specs'][2]);
        self::assertSame('Bolted M20x1.5', json_decode($r['en']['proposal']['specs'], true)[2]['value']);
        self::assertSame(['name' => '取付方式', 'value' => 'ボルト締結 M20×1.5'], $r['ja']['specs'][2]);

        // 逐项采用：期间有人填了英文扭矩就整笔不写；之后采用写入，历史里先存一版
        self::assertSame('target_changed', $r['accept_after_human_edit']);
        self::assertSame('Max. 35 kN·m (static, typed)', $r['torque_after_refused']);
        self::assertSame('nothing_selected', $r['accept_unknown_only']);
        self::assertSame('', $r['accept']);
        self::assertSame('Max. 35 kNm (static)', $r['after_accept']['texts']['torque'], '人看过之后决定采用');
        self::assertSame(['name' => '安装方式', 'value' => '螺栓连接 M20×1.5'], $r['after_accept']['specs'][2], '没勾选的旧规格不变');
        self::assertSame(['state' => 'reviewed', 'proposal_json' => null], $r['after_accept']['link']);
        self::assertSame(1, $r['revisions']);
    }

    public function testDefinitionsWithoutARuleTranslateExactlyAsBefore(): void
    {
        $r = $this->probe('unset_rules');
        self::assertSame(['applied'], $r['items']);
        self::assertSame(['en' => [[]]], $r['sources'], '提示词里不加任何结构化参数');
        self::assertSame([], $r['texts'], '译文的文本值留空待填');
        self::assertTrue($r['labels_unchanged']);
        self::assertNull($r['proposal']);
        self::assertContains('型号', $r['sent'], '旧规格照旧翻译名称');
        self::assertSame('Bolted M20x1.5', $r['specs'][2]['value'], '没设规则的旧规格行不拦（与 2.3.4 相同）');
        self::assertSame('-20 ~ 70 ℃', $r['specs'][3]['value']);
    }

    public function testPublishedHumanEditedTranslationGetsAProposalAndFieldsAreAcceptedOneByOne(): void
    {
        $r = $this->probe('protected');
        self::assertSame('proposed', $r['retranslate']['mode']);
        self::assertSame('', $r['retranslate']['conflict']);
        self::assertSame($r['ja_before'], $r['ja_after_proposal'], '线上日文值一个都不动（含原来没有的扭矩）');
        self::assertSame('旋回ベアリング', $r['title_after_proposal']);
        self::assertTrue($r['labels_unchanged']);
        self::assertSame([
            ['field' => 'spec_text:torque', 'value' => '最大 35 kN·m（静的）', 'before' => ''],
            ['field' => 'spec_text:material', 'value' => '42CrMo 調質鋼', 'before' => '42CrMo 合金鋼（人による訳）'],
        ], $r['proposal_specs']);
        self::assertSame(['spec_text:torque', 'spec_text:material'], array_column($r['review_rows'], 'field'));
        self::assertSame('42CrMo 合金鋼（人による訳）', $r['review_rows'][1]['current']);

        self::assertSame('', $r['accept']);
        self::assertSame('42CrMo 調質鋼', $r['ja_after_accept']['material'], '只写选中的材质');
        self::assertArrayNotHasKey('torque', $r['ja_after_accept'], '没选的扭矩不写');
        self::assertSame('旋回ベアリング', $r['title_after_accept'], '没选的标题不写');
        self::assertSame(1, $r['status_after_accept'], '采用不改发布状态');
    }

    public function testSourceValueChangedAfterGenerationWritesNothing(): void
    {
        $r = $this->probe('source_changed');
        self::assertSame(['id' => 0, 'conflict' => 'source_changed'], $r['apply']);
        self::assertSame(0, $r['en_rows']);
        self::assertSame([], $r['en_texts']);
        self::assertSame('Rated load', $r['labels_en']['rated_load']);
        self::assertNull($r['labels_en']['outer_dia'], '名称也不写');
    }
}
