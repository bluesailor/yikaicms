<?php
/**
 * 产品目录的结构化参数筛选（2.3.3 Phase B step 7，设计 §7）：
 * spec_<代码> 的语法与规范网址、参数内 OR / 参数间 AND、数值区间相交、翻译组共用值、
 * 与关键词 / 品牌 / 标签 / 价格 / 分页组合、面板计数与上下界、缓存身份、面板链接。
 */

declare(strict_types=1);

namespace Yikai\Tests\Controllers;

use ProductCatalogRequest;
use ProductSpecDefs;
use ProductSpecValues;
use Yikai\Tests\TestCase;

require_once dirname(__DIR__, 2) . '/controllers/list/ProductController.php';
require_once __DIR__ . '/_fixtures/helpers.php';

final class ProductSpecFilterTest extends TestCase
{
    /** @var array<string,int> */
    private array $ids = [];

    protected function schemaSql(): array
    {
        return [
            "CREATE TABLE channels (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER DEFAULT 0, name TEXT, slug TEXT,
                type TEXT DEFAULT 'product', status INTEGER DEFAULT 1, lang TEXT DEFAULT 'zh-CN')",
            "CREATE TABLE product_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER DEFAULT 0, name TEXT, slug TEXT,
                status INTEGER DEFAULT 1, sort_order INTEGER DEFAULT 0, lang TEXT DEFAULT 'zh-CN')",
            "CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER NOT NULL DEFAULT 0, title TEXT NOT NULL,
                slug TEXT, summary TEXT, model TEXT, cover TEXT, price REAL DEFAULT 0, status INTEGER DEFAULT 1, is_top INTEGER DEFAULT 0,
                is_recommend INTEGER DEFAULT 0, is_hot INTEGER DEFAULT 0, is_new INTEGER DEFAULT 0, publish_time INTEGER DEFAULT 0,
                sort_order INTEGER DEFAULT 0, views INTEGER DEFAULT 0, tags TEXT, created_at TEXT, updated_at TEXT,
                lang TEXT DEFAULT 'zh-CN', translation_group_id INTEGER DEFAULT 0, deleted_at INTEGER DEFAULT NULL, brand_id INTEGER DEFAULT 0)",
            'CREATE TABLE brands (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, status INTEGER DEFAULT 1, sort_order INTEGER DEFAULT 0)',
            "CREATE TABLE product_tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, group_name TEXT DEFAULT '', status INTEGER DEFAULT 1, sort_order INTEGER DEFAULT 0)",
            'CREATE TABLE product_tag_map (product_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (product_id, tag_id))',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        (require ROOT_PATH . '/migrations/20261201_product_spec_tables.php')['php']();
        ProductSpecDefs::forget();
        $GLOBALS['_test_config']['site_lang'] = 'zh-CN';
        $_GET = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['_test_config']['site_lang']);
        ProductSpecDefs::forget();
        $_GET = [];
        parent::tearDown();
    }

    private function definitions(): void
    {
        ProductSpecDefs::create(['code' => 'material', 'value_type' => 'option', 'filterable' => 1, 'sort_order' => 1,
            'labels' => ['zh-CN' => '材质', 'en' => 'Material', 'ja' => '材質'],
            'options' => [['code' => 'ss304', 'labels' => ['zh-CN' => '304 不锈钢', 'en' => 'Stainless 304', 'ja' => 'ステンレス304']],
                ['code' => 'steel', 'labels' => ['zh-CN' => '碳钢', 'en' => 'Carbon steel', 'ja' => '炭素鋼']],
                ['code' => 'brass', 'labels' => ['zh-CN' => '黄铜', 'en' => 'Brass']]]]);
        ProductSpecDefs::create(['code' => 'length', 'value_type' => 'number', 'unit' => 'mm', 'filterable' => 1, 'sort_order' => 2,
            'labels' => ['zh-CN' => '长度', 'en' => 'Length']]);
        ProductSpecDefs::create(['code' => 'temp', 'value_type' => 'range', 'unit' => '℃', 'filterable' => 1, 'sort_order' => 3,
            'labels' => ['zh-CN' => '工作温度', 'en' => 'Operating temperature']]);
        ProductSpecDefs::create(['code' => 'sealed', 'value_type' => 'bool', 'filterable' => 1, 'sort_order' => 4, 'labels' => ['zh-CN' => '密封', 'en' => 'Sealed']]);
        ProductSpecDefs::create(['code' => 'grade', 'value_type' => 'option', 'filterable' => 0, 'sort_order' => 5, 'labels' => ['zh-CN' => '等级'],
            'options' => [['code' => 'a', 'labels' => ['zh-CN' => 'A']]]]);
        $off = ProductSpecDefs::create(['code' => 'colour', 'value_type' => 'option', 'filterable' => 1, 'sort_order' => 6, 'labels' => ['zh-CN' => '颜色'],
            'options' => [['code' => 'red', 'labels' => ['zh-CN' => '红']]]]);
        ProductSpecDefs::setStatus($off, false);
        ProductSpecDefs::forget();
    }

    /**
     * 五个中文产品（第 4 个在分类 2），值放在规范键上；$translation 时 P5 另有英文译本（同一翻译组）。
     * 测试桩里 isMultiLangEnabled() 为 false（不按语言过滤），语言范围由真实站点的浏览器检查覆盖。
     */
    private function catalog(bool $translation = false): void
    {
        $this->definitions();
        $this->insertRow('channels', ['name' => '产品', 'slug' => 'product', 'type' => 'product']);
        $this->insertRow('product_categories', ['name' => '泵', 'slug' => 'pumps']);
        $this->insertRow('product_categories', ['name' => '阀', 'slug' => 'valves']);
        $this->insertRow('brands', ['name' => 'Acme']);
        $add = function (string $name, int $category, int $brand = 0, float $price = 0, string $lang = 'zh-CN', int $group = 0): int {
            $id = $this->insertRow('products', ['category_id' => $category, 'title' => $name, 'slug' => strtolower($name), 'status' => 1,
                'lang' => $lang, 'translation_group_id' => $group, 'brand_id' => $brand, 'price' => $price]);
            if ($group === 0) db()->update('products', ['translation_group_id' => $id], 'id = ?', [$id]);
            return $this->ids[$name] = $id;
        };
        $e = static fn (string $def, string $key = '', ?string $min = null, ?string $max = null): array => ProductSpecValues::entry($def, '', $key, '', $min, $max);
        $p1 = $add('P1', 1, 1, 100);
        ProductSpecValues::replace($p1, 'zh-CN', [$e('material', 'ss304'), $e('length', '', '25', '25'), $e('temp', '', '-20', '80'), $e('sealed', '1')]);
        $p2 = $add('P2', 1, 0, 200);
        ProductSpecValues::replace($p2, 'zh-CN', [$e('material', 'steel'), $e('length', '', '60', '60'), $e('temp', '', '0', '40'), $e('sealed', '0')]);
        $p3 = $add('P3', 1, 1, 300);
        ProductSpecValues::replace($p3, 'zh-CN', [$e('material', 'ss304'), $e('material', 'brass'), $e('length', '', '10.5', '10.5')]);
        $p4 = $add('P4', 2, 0, 400);
        ProductSpecValues::replace($p4, 'zh-CN', [$e('material', 'steel'), $e('length', '', '40', '40'), $e('sealed', '1')]);
        $p5 = $add('P5', 1, 0, 500);
        ProductSpecValues::replace($p5, 'zh-CN', [$e('material', 'brass'), $e('temp', '', '100', '200')]);
        if ($translation) $add('P5-en', 1, 0, 500, 'en', $p5);
        $add('P6', 1);   // no structured values
    }

    /** @param array<string,mixed> $filters @return list<string> */
    private function titles(array $query, int $category = 0, array $extra = []): array
    {
        $normalized = ProductCatalogRequest::normalize($query);
        $where = array_merge(['spec_filters' => $normalized['spec_filters']], $extra);
        $rows = productModel()->getList($category, 50, 0, $where);
        $titles = array_map(static fn (array $r): string => (string) $r['title'], $rows);
        sort($titles);
        self::assertSame(count($titles), productModel()->getCount($category, $where), 'getCount mirrors getList');
        return $titles;
    }

    public function testCanonicalGrammarSortsDedupesAndDropsInvalidParameters(): void
    {
        $this->definitions();
        $n = ProductCatalogRequest::normalize([
            'spec_temp' => ' -20.50 ~ 080 ', 'spec_material' => 'steel,ss304,steel,bogus', 'spec_sealed' => '1',
            'spec_grade' => 'a', 'spec_colour' => 'red', 'spec_unknown' => 'x', 'spec_length' => '50~10', 'spec_Bad' => '1',
        ]);
        self::assertSame(['spec_material' => 'ss304,steel', 'spec_sealed' => '1', 'spec_temp' => '-20.5~80'], $n['spec'],
            'sorted by code, options sorted and deduplicated; not filterable / disabled / unknown / min>max dropped');
        self::assertSame(['material', 'sealed', 'temp'], array_column($n['spec_filters'], 'code'));
        self::assertSame(['ss304', 'steel'], $n['spec_filters'][0]['keys']);
        self::assertSame(['-20.5', '80'], [$n['spec_filters'][2]['min'], $n['spec_filters'][2]['max']]);

        foreach (['10~50' => '10~50', '-20~' => '-20~', '~100' => '~100', '1.50~2.000' => '1.5~2', '-0~0' => '0~0'] as $raw => $canonical) {
            self::assertSame($canonical, ProductCatalogRequest::normalize(['spec_length' => $raw])['spec']['spec_length'] ?? null, $raw);
        }
        foreach (['~', '', '10', '10-50', '1e3~', '10~50~', '1.1234567~', 'abc~1', '1234567890123~'] as $raw) {
            self::assertSame([], ProductCatalogRequest::normalize(['spec_length' => $raw])['spec'], 'invalid range ' . var_export($raw, true));
        }
        // the no-JS form posts spec_x[min] / spec_x[max]
        self::assertSame(['spec_length' => '10~'], ProductCatalogRequest::normalize(['spec_length' => ['min' => '10', 'max' => '']])['spec']);
        self::assertSame([], ProductCatalogRequest::normalize(['spec_length' => ['min' => '', 'max' => '']])['spec']);
        self::assertSame([], ProductCatalogRequest::normalize(['spec_length' => ['min' => '1', 'x' => '2']])['spec']);
        self::assertSame([], ProductCatalogRequest::normalize(['spec_material' => ['ss304']])['spec']);
        self::assertSame(['spec_sealed' => '0,1'], ProductCatalogRequest::normalize(['spec_sealed' => '1,0,2'])['spec']);
    }

    public function testParameterAndOptionLimits(): void
    {
        $options = [];
        for ($i = 1; $i <= 21; $i++) $options[] = ['code' => 'o' . $i, 'labels' => ['zh-CN' => 'O' . $i]];
        ProductSpecDefs::create(['code' => 'many', 'value_type' => 'option', 'filterable' => 1, 'labels' => ['zh-CN' => 'M'], 'options' => $options]);
        foreach (['p1', 'p2', 'p3', 'p4', 'p5', 'p6'] as $code) {
            ProductSpecDefs::create(['code' => $code, 'value_type' => 'number', 'filterable' => 1, 'labels' => ['zh-CN' => $code]]);
        }
        ProductSpecDefs::forget();
        $twenty = implode(',', array_map(static fn (int $i): string => 'o' . $i, range(1, 20)));
        self::assertCount(20, ProductCatalogRequest::normalize(['spec_many' => $twenty])['spec_filters'][0]['keys']);
        self::assertSame([], ProductCatalogRequest::normalize(['spec_many' => $twenty . ',o21'])['spec'], 'more than 20 options drops the parameter');
        $six = ['spec_p6' => '1~', 'spec_p5' => '1~', 'spec_p4' => '1~', 'spec_p3' => '1~', 'spec_p2' => '1~', 'spec_p1' => '1~'];
        self::assertSame(['spec_p1', 'spec_p2', 'spec_p3', 'spec_p4', 'spec_p5'], array_keys(ProductCatalogRequest::normalize($six)['spec']), 'at most five, by code');
        self::assertNull(ProductCatalogRequest::normalizeCacheQuery($six));
    }

    public function testFilterQueryOrderCacheIdentityAndCanonicalCheck(): void
    {
        $this->definitions();
        $input = ['sort' => 'newest', 'spec_temp' => '0~', 'keyword' => 'pump', 'spec_material' => 'steel,ss304', 'page' => '3', 'brand' => '2'];
        $n = ProductCatalogRequest::normalize($input);
        self::assertSame(['keyword', 'brand', 'spec_material', 'spec_temp', 'sort', 'page'], array_keys(ProductCatalogRequest::filterQuery($n, true)));
        self::assertFalse(ProductCatalogRequest::specIsCanonical($input, $n), 'unsorted option list');
        $canonical = ['spec_material' => 'ss304,steel', 'spec_temp' => '0~'];
        self::assertTrue(ProductCatalogRequest::specIsCanonical(['keyword' => 'x'] + $canonical, ProductCatalogRequest::normalize($canonical)));
        self::assertFalse(ProductCatalogRequest::specIsCanonical(['spec_temp' => '0~', 'spec_material' => 'ss304,steel'], ProductCatalogRequest::normalize($canonical)), 'parameter order');
        self::assertFalse(ProductCatalogRequest::specIsCanonical(['spec_length' => ['min' => '1']], ProductCatalogRequest::normalize(['spec_length' => ['min' => '1']])), 'array form');
        self::assertFalse(ProductCatalogRequest::specIsCanonical(['spec_bogus' => '1'], ProductCatalogRequest::normalize(['spec_bogus' => '1'])), 'invalid parameter');
        self::assertTrue(ProductCatalogRequest::specIsCanonical(['page' => '2'], ProductCatalogRequest::normalize(['page' => '2'])), 'no spec parameters');

        self::assertSame(['page' => '2', 'spec_material' => 'ss304,steel', 'spec_temp' => '-1.5~'],
            ProductCatalogRequest::normalizeCacheQuery(['spec_temp' => '-1.50~', 'spec_material' => 'steel,ss304', 'page' => '2']));
        self::assertNull(ProductCatalogRequest::normalizeCacheQuery(['spec_material' => 'bogus']), 'invalid value never shares the unfiltered identity');
        self::assertNull(ProductCatalogRequest::normalizeCacheQuery(['spec_grade' => 'a']), 'not filterable');
        self::assertSame(['keyword' => 'k', 'spec_aa' => '1', 'spec_bb' => '2', 'sort' => 'newest', 'page' => '2'],
            ProductCatalogRequest::orderQuery(['page' => '2', 'sort' => 'newest', 'spec_bb' => '2', 'keyword' => 'k', 'spec_aa' => '1']));
    }

    public function testOptionsMatchAnyWithinAParameterAndAllAcrossParameters(): void
    {
        $this->catalog();
        self::assertSame(['P1', 'P3'], $this->titles(['spec_material' => 'ss304']));
        self::assertSame(['P1', 'P2', 'P3', 'P4'], $this->titles(['spec_material' => 'ss304,steel']), 'OR within one parameter');
        self::assertSame(['P1', 'P4'], $this->titles(['spec_material' => 'ss304,steel', 'spec_sealed' => '1']), 'AND across parameters');
        self::assertSame(['P2'], $this->titles(['spec_sealed' => '0']));
        self::assertSame(['P3', 'P5'], $this->titles(['spec_material' => 'brass']), 'a product with two options matches either');
        self::assertSame([], $this->titles(['spec_material' => 'brass', 'spec_sealed' => '0,1']), 'missing value never matches');
    }

    public function testNumbersAndRangesMatchWhenTheyOverlapTheRequest(): void
    {
        $this->catalog();
        self::assertSame(['P1', 'P3', 'P4'], $this->titles(['spec_length' => '10~50']));
        self::assertSame(['P1', 'P3'], $this->titles(['spec_length' => '~25']), 'inclusive upper bound');
        self::assertSame(['P2', 'P4'], $this->titles(['spec_length' => '40~']));
        self::assertSame(['P3'], $this->titles(['spec_length' => '10.5~10.5']));
        self::assertSame(['P1', 'P2'], $this->titles(['spec_temp' => '30~35']), 'range overlap: -20…80 and 0…40 contain 30…35');
        self::assertSame(['P1', 'P5'], $this->titles(['spec_temp' => '75~']), '-20…80 overlaps 75…; 100…200 too');
        self::assertSame(['P1'], $this->titles(['spec_temp' => '~-10']), 'only -20…80 reaches below -10');
        self::assertSame(['P1'], $this->titles(['spec_temp' => '-30~-20']), 'touching bound counts');
        self::assertSame(['P1', 'P3'], $this->titles(['spec_length' => '~30', 'spec_material' => 'ss304']));
    }

    public function testTranslationsShareTheirGroupValues(): void
    {
        $this->catalog(true);
        self::assertSame(['P3', 'P5', 'P5-en'], $this->titles(['spec_material' => 'brass']), 'the English row matches through its translation group');
        self::assertSame(['P1', 'P5', 'P5-en'], $this->titles(['spec_temp' => '75~']));
        self::assertSame(['brass' => 3, 'ss304' => 2, 'steel' => 2], self::sorted(productModel()->facetSpecs(0, ProductSpecDefs::filterable())['options'][(int) ProductSpecDefs::filterable()['material']['id']]), 'facets count product rows');
    }

    public function testOtherCatalogFiltersAndPaginationStillApply(): void
    {
        $this->catalog();
        // keyword, brand, price, category and pagination combine with spec filters exactly as before
        self::assertSame(['P1', 'P3'], $this->titles(['spec_material' => 'ss304'], 0, ['brand_ids' => [1]]));
        self::assertSame(['P3'], $this->titles(['spec_material' => 'ss304'], 0, ['price_min' => '250']));
        self::assertSame(['P1'], $this->titles(['spec_material' => 'ss304'], 0, ['keyword' => 'P1']));
        self::assertSame(['P2'], $this->titles(['spec_material' => 'steel'], 1), 'category 1 only');
        self::assertSame(['P4'], $this->titles(['spec_material' => 'steel'], 2));
        $normalized = ProductCatalogRequest::normalize(['spec_material' => 'ss304,steel,brass']);
        $page2 = productModel()->getList(0, 2, 2, ['spec_filters' => $normalized['spec_filters'], 'sort' => 'default']);
        self::assertCount(2, $page2);
        self::assertSame(5, productModel()->getCount(0, ['spec_filters' => $normalized['spec_filters']]));
    }

    public function testFacetsCountPerCategoryAndLanguageAndGiveNumericBounds(): void
    {
        $this->catalog();
        $defs = ProductSpecDefs::filterable();
        self::assertSame(['material', 'length', 'temp', 'sealed'], array_keys($defs), 'enabled + filterable only, in definition order');
        $facets = productModel()->facetSpecs(0, $defs);
        $id = static fn (string $code): int => (int) $defs[$code]['id'];
        self::assertSame(['brass' => 2, 'ss304' => 2, 'steel' => 2], self::sorted($facets['options'][$id('material')]));
        self::assertSame(['0' => 1, '1' => 2], self::sorted($facets['options'][$id('sealed')]));
        self::assertSame(['min' => '10.5', 'max' => '60'], $facets['bounds'][$id('length')]);
        self::assertSame(['min' => '-20', 'max' => '200'], $facets['bounds'][$id('temp')]);
        $category = productModel()->facetSpecs(2, $defs);
        self::assertSame(['steel' => 1], $category['options'][$id('material')]);
        self::assertSame(['min' => '40', 'max' => '40'], $category['bounds'][$id('length')]);
        self::assertSame(['options' => [], 'bounds' => []], productModel()->facetSpecs(0, []));
    }

    public function testControllerPassesFiltersFacetsAndLocalisedLabels(): void
    {
        $this->catalog();
        $_GET = ['spec_material' => 'ss304', 'spec_length' => '~30'];
        $vars = (new \ProductController())->prepare(['id' => 1, 'type' => 'product', 'parent_id' => 0], $this->req());
        self::assertSame(['P1', 'P3'], self::sortedTitles($vars['contents']));
        self::assertSame(2, $vars['total']);
        self::assertTrue($vars['filterActive']);
        self::assertSame(['material', 'length', 'temp', 'sealed'], array_column($vars['facetSpecs'], 'code'));
        $material = $vars['facetSpecs'][0];
        self::assertSame('材质', $material['label']);
        self::assertSame([['code' => 'ss304', 'label' => '304 不锈钢', 'cnt' => 2, 'on' => true], ['code' => 'steel', 'label' => '碳钢', 'cnt' => 2, 'on' => false],
            ['code' => 'brass', 'label' => '黄铜', 'cnt' => 2, 'on' => false]], $material['options']);
        self::assertSame(['', '30', '10.5', '60', 'mm'], [$vars['facetSpecs'][1]['min'], $vars['facetSpecs'][1]['max'], $vars['facetSpecs'][1]['lo'], $vars['facetSpecs'][1]['hi'], $vars['facetSpecs'][1]['unit']]);
        self::assertSame(['yes', 'no'], array_column($vars['facetSpecs'][3]['options'], 'label'), 'translated through __(yes) / __(no); the test stub returns the key');

        $GLOBALS['_test_config']['site_lang'] = 'en';
        $_GET = [];
        $vars = (new \ProductController())->prepare(['id' => 1, 'type' => 'product', 'parent_id' => 0], $this->req());
        self::assertSame('Material', $vars['facetSpecs'][0]['label']);
        self::assertSame(['Stainless 304', 'Carbon steel', 'Brass'], array_column($vars['facetSpecs'][0]['options'], 'label'));
        self::assertSame(['Length', 'Operating temperature', 'Sealed'], array_column(array_slice($vars['facetSpecs'], 1), 'label'));
        self::assertFalse($vars['filterActive']);
    }

    public function testCatalogWorksWithoutTheSpecTables(): void
    {
        db()->execute('DROP TABLE ' . DB_PREFIX . 'product_spec_values');
        db()->execute('DROP TABLE ' . DB_PREFIX . 'product_spec_defs');
        ProductSpecDefs::forget();
        $this->insertRow('products', ['category_id' => 1, 'title' => 'Legacy', 'status' => 1]);
        $_GET = ['spec_material' => 'ss304'];
        $vars = (new \ProductController())->prepare(['id' => 1, 'type' => 'product', 'parent_id' => 0], $this->req());
        self::assertSame(['Legacy'], self::sortedTitles($vars['contents']), 'unknown spec parameter is ignored before the migration');
        self::assertSame([], $vars['facetSpecs']);
        self::assertSame([], ProductSpecDefs::filterable());
    }

    /** @param array<string,int> $a @return array<string,int> */
    private static function sorted(array $a): array
    {
        ksort($a, SORT_STRING);
        return $a;
    }

    /** @param list<array<string,mixed>> $rows @return list<string> */
    private static function sortedTitles(array $rows): array
    {
        $titles = array_map(static fn (array $r): string => (string) $r['title'], $rows);
        sort($titles);
        return $titles;
    }

    /** @return array<string,mixed> */
    private function req(): array
    {
        return ['channelId' => 1, 'perPage' => 24, 'page' => 1];
    }
}
