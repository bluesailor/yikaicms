<?php
/**
 * 产品详情的结构化参数显示（2.3.4 Phase B step 6）：
 * 结构化行在前、旧规格行在后；对应到参数的旧规格行只在那个参数真的显示时隐藏；停用的参数不显示（对应的旧行恢复）；
 * 本语言名称与单位；只有旧规格的产品输出不变（仅 shape C 名称修正）；Blox「产品参数」表格 / 定义列表。
 */

declare(strict_types=1);

namespace Yikai\Tests\Controllers;

use ProductSpecDefs;
use ProductSpecValues;
use ProductTemplateDocument;
use ProductFieldElement;
use Yikai\Tests\TestCase;

require_once dirname(__DIR__, 2) . '/controllers/detail/ProductDetailController.php';
require_once __DIR__ . '/_fixtures/helpers.php';

final class ProductSpecRenderingTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once ROOT_PATH . '/includes/hooks.php';
        require_once ROOT_PATH . '/includes/builder/bootstrap.php';
    }

    protected function schemaSql(): array
    {
        return [
            'CREATE TABLE product_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, slug TEXT, status INTEGER DEFAULT 1)',
            "CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER NOT NULL DEFAULT 0, title TEXT NOT NULL, slug TEXT,
                summary TEXT, content TEXT, cover TEXT, images TEXT, specs TEXT, tags TEXT, price REAL DEFAULT 0, status INTEGER DEFAULT 1,
                is_recommend INTEGER DEFAULT 0, sort_order INTEGER DEFAULT 0, views INTEGER DEFAULT 0, publish_time INTEGER DEFAULT 0,
                lang TEXT DEFAULT 'zh-CN', translation_group_id INTEGER DEFAULT 0, deleted_at INTEGER DEFAULT NULL)",
            'CREATE TABLE metas (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_type TEXT, owner_id INTEGER, meta_key TEXT, meta_value TEXT,
                created_at INTEGER DEFAULT 0, updated_at INTEGER DEFAULT 0)',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        (require ROOT_PATH . '/migrations/20261201_product_spec_tables.php')['php']();
        ProductSpecDefs::forget();
        $GLOBALS['_test_config']['site_lang'] = 'zh-CN';
        $GLOBALS['_test_config']['product_spec_presets'] = "size|尺寸|\nweight|重量|";
        $this->insertRow('product_categories', ['name' => 'Pumps', 'slug' => 'pumps']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['_test_config']['product_spec_presets'], $GLOBALS['_test_config']['site_lang']);
        ProductSpecDefs::forget();
        parent::tearDown();
    }

    private function product(string $specs, int $group = 0, string $lang = 'zh-CN'): int
    {
        return $this->insertRow('products', ['category_id' => 1, 'title' => 'P', 'slug' => 'p' . mt_rand(), 'status' => 1,
            'publish_time' => 1, 'specs' => $specs, 'lang' => $lang, 'translation_group_id' => $group]);
    }

    private function definitions(): void
    {
        ProductSpecDefs::create(['code' => 'material', 'value_type' => 'option', 'labels' => ['zh-CN' => '材质', 'en' => 'Material'],
            'options' => [['code' => 'ss304', 'labels' => ['zh-CN' => '304 不锈钢', 'en' => 'Stainless 304']], ['code' => 'steel', 'labels' => ['zh-CN' => '碳钢', 'en' => 'Steel']]]]);
        ProductSpecDefs::create(['code' => 'length', 'value_type' => 'number', 'unit' => 'mm', 'labels' => ['zh-CN' => '长度', 'en' => 'Length']]);
        ProductSpecDefs::create(['code' => 'temp', 'value_type' => 'range', 'unit' => '℃', 'labels' => ['zh-CN' => '工作温度', 'en' => 'Operating temperature']]);
        ProductSpecDefs::create(['code' => 'sealed', 'value_type' => 'bool', 'labels' => ['zh-CN' => '密封']]);
        ProductSpecDefs::create(['code' => 'note', 'value_type' => 'text', 'labels' => ['zh-CN' => '备注', 'en' => 'Note']]);
    }

    public function testLegacyOnlyProductsKeepTheirRowsWithTheShapeCNameFix(): void
    {
        $controller = new \ProductDetailController();
        $cases = [
            'A' => ['{"size":"100×60mm","weight":"","Colour":"red"}', [['name' => '尺寸', 'value' => '100×60mm'], ['name' => 'Colour', 'value' => 'red']]],
            'B' => ['[{"name":"Voltage","value":"220V"},{"name":"Power","value":"1.5 kW"}]', [['name' => 'Voltage', 'value' => '220V'], ['name' => 'Power', 'value' => '1.5 kW']]],
            'C' => ['[{"key":"Voltage","value":"380V"}]', [['name' => 'Voltage', 'value' => '380V']]],
            'D' => ["Material:SS304\nGrade: A2-70", [['name' => 'Material', 'value' => 'SS304'], ['name' => 'Grade', 'value' => 'A2-70']]],
        ];
        foreach ($cases as $shape => [$raw, $expected]) {
            $vars = $controller->prepare($this->product($raw), false);
            self::assertSame($expected, $vars['specs'], 'shape ' . $shape);
            self::assertSame([], $vars['spec_rows'], 'shape ' . $shape . ' has no structured rows');
        }
    }

    public function testStructuredRowsComeFirstAndOnlyDisplayedParametersReplaceMappedRows(): void
    {
        $this->definitions();
        $id = $this->product('{"材质":"304 不锈钢","长度":"25 mm","备注":"食品级","压力":"PN16"}');
        $e = static fn (string $def, string $lang = '', string $key = '', string $text = '', ?string $min = null, ?string $max = null, int $sort = 0): array
            => ProductSpecValues::entry($def, $lang, $key, $text, $min, $max, $sort);
        ProductSpecValues::replace($id, 'zh-CN', [$e('material', '', 'steel', '', null, null, 1), $e('material', '', 'ss304'), $e('length', '', '', '', '25.5', '25.5'),
            $e('temp', '', '', '', '-20', '80'), $e('sealed', '', '1')]);
        // 备注 is mapped but has no value: its legacy row must stay
        $this->insertRow('metas', ['owner_type' => 'product', 'owner_id' => $id, 'meta_key' => 'spec_legacy_map', 'meta_value' => '{"材质":"material","长度":"length","备注":"note"}']);
        $vars = (new \ProductDetailController())->prepare($id, false);
        self::assertSame([
            ['code' => 'material', 'label' => '材质', 'value' => '304 不锈钢、碳钢', 'unit' => '', 'group' => ''],
            ['code' => 'length', 'label' => '长度', 'value' => '25.5 mm', 'unit' => 'mm', 'group' => ''],
            ['code' => 'temp', 'label' => '工作温度', 'value' => '-20 – 80 ℃', 'unit' => '℃', 'group' => ''],
            ['code' => 'sealed', 'label' => '密封', 'value' => 'yes', 'unit' => '', 'group' => ''],
        ], $vars['spec_rows'], 'definition order, option order as selected, zh list separator, unit, range dash');
        self::assertSame([['name' => '备注', 'value' => '食品级'], ['name' => '压力', 'value' => 'PN16']], $vars['specs'],
            'mapped rows replaced by displayed parameters are hidden; a mapped row without a value and unmapped rows stay');

        $material = ProductSpecDefs::findByCode('material');
        ProductSpecDefs::setStatus($material['id'], false);
        $vars = (new \ProductDetailController())->prepare($id, false);
        self::assertNotContains('material', array_column($vars['spec_rows'], 'code'), 'disabled definition is not displayed');
        self::assertSame('材质', $vars['specs'][0]['name'], 'its mapped legacy row is shown again');

        $this->insertRow('metas', ['owner_type' => 'product', 'owner_id' => $id, 'meta_key' => 'x', 'meta_value' => '']);
        db()->execute("UPDATE metas SET meta_value = '{}' WHERE meta_key = 'spec_legacy_map'");
        $vars = (new \ProductDetailController())->prepare($id, false);
        self::assertSame(['材质', '长度', '备注', '压力'], array_column($vars['specs'], 'name'), 'unmapping shows every legacy row again');
        self::assertSame(['length', 'temp', 'sealed'], array_column($vars['spec_rows'], 'code'));
    }

    public function testLabelsUnitsAndTextFollowTheProductLanguage(): void
    {
        $this->definitions();
        $zh = $this->product('', 0);
        db()->execute('UPDATE products SET translation_group_id = id WHERE id = ?', [$zh]);
        $en = $this->product('', $zh, 'en');
        $e = static fn (string $def, string $lang = '', string $key = '', string $text = '', ?string $min = null, ?string $max = null): array
            => ProductSpecValues::entry($def, $lang, $key, $text, $min, $max);
        ProductSpecValues::replace($zh, 'zh-CN', [$e('material', '', 'ss304'), $e('length', '', '', '', '12', '12'), $e('note', 'zh-CN', '', '中文备注')]);
        ProductSpecValues::replace($zh, 'en', [$e('material', '', 'ss304'), $e('length', '', '', '', '12', '12'), $e('note', 'en', '', 'English note')]);
        $rows = ProductSpecValues::displayRows(productModel()->find($en));
        self::assertSame([['Material', 'Stainless 304'], ['Length', '12 mm'], ['Note', 'English note']],
            array_map(static fn (array $r): array => [$r['label'], $r['value']], $rows), 'English labels, option names and text; shared values');
        $rows = ProductSpecValues::displayRows(productModel()->find($zh));
        self::assertSame([['材质', '304 不锈钢'], ['长度', '12 mm'], ['备注', '中文备注']], array_map(static fn (array $r): array => [$r['label'], $r['value']], $rows));
        $sealed = ProductSpecDefs::findByCode('sealed');
        self::assertSame('sealed', ProductSpecDefs::label(array_replace($sealed, ['labels' => []]), 'en'), 'no label at all falls back to the code');
        self::assertSame('密封', ProductSpecDefs::label($sealed, 'en'), 'missing language falls back to the default site language');
    }

    public function testBloxElementKeepsLegacyMarkupAndOffersADefinitionList(): void
    {
        $element = new ProductFieldElement('specs');
        $render = static fn (array $vars, array $data): string => ProductTemplateDocument::withProduct(
            ProductTemplateDocument::normalizeContext($vars), static fn (): string => $element->render($data));
        $legacy = ['product' => ['id' => 9, 'title' => 'T'], 'specs' => [['name' => '材质', 'value' => '钢'], ['name' => 'A&B', 'value' => '<x>']]];
        self::assertSame('<div class="prose prose-lg max-w-none"><table class="w-full"><tbody class="divide-y">'
            . '<tr><td class="py-2 w-1/4 text-gray-500 font-medium">材质</td><td class="py-2">钢</td></tr>'
            . '<tr><td class="py-2 w-1/4 text-gray-500 font-medium">A&amp;B</td><td class="py-2">&lt;x&gt;</td></tr>'
            . '</tbody></table></div>', $render($legacy, []), 'legacy-only output is unchanged (default markup = table)');

        $both = $legacy + ['spec_rows' => [['code' => 'length', 'label' => '长度', 'value' => '25 mm', 'unit' => 'mm', 'group' => '']]];
        $table = $render($both, ['spec_markup' => 'table']);
        self::assertStringContainsString('<tbody class="divide-y"><tr data-spec="length"><td class="py-2 w-1/4 text-gray-500 font-medium">长度</td><td class="py-2">25 mm</td></tr><tr><td', $table,
            'structured row first, then legacy rows');
        $dl = $render($both, ['spec_markup' => 'dl']);
        self::assertStringContainsString('<dl class="yk-product-specs divide-y"><div class="flex gap-4 py-2" data-spec="length"><dt class="w-1/4 text-gray-500 font-medium">长度</dt><dd>25 mm</dd></div>', $dl);
        self::assertStringContainsString('<dt class="w-1/4 text-gray-500 font-medium">A&amp;B</dt><dd>&lt;x&gt;</dd>', $dl);
        self::assertStringNotContainsString('<table', $dl);
        self::assertSame('', $render(['product' => ['id' => 9, 'title' => 'T']], ['spec_markup' => 'dl']), 'nothing to show: no empty list');
        $controls = array_column($element->controls(), null, 'key');
        self::assertSame('table', $controls['spec_markup']['default']);
        self::assertSame(['table', 'dl'], array_keys($controls['spec_markup']['options']));
    }
}
