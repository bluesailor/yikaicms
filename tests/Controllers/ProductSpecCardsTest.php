<?php
/**
 * 产品卡片的参数标签（2.3.4 Phase B，设计 §6「Product cards」）：
 * 勾了「卡片显示」且启用的参数，按定义顺序最多 3 个；整页一次查询；只读已发布的值；
 * 翻译行用共用值与本语言名称 / 文本；没有卡片参数时不查库、卡片输出不变。
 */

declare(strict_types=1);

namespace Yikai\Tests\Controllers;

use PDO;
use ProductSpecDefs;
use ProductSpecValues;
use Yikai\Tests\TestCase;

require_once dirname(__DIR__, 2) . '/controllers/list/ProductController.php';
require_once __DIR__ . '/_fixtures/helpers.php';

final class ProductSpecCardsTest extends TestCase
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
        db()->getPdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        unset($GLOBALS['_test_config']['site_lang']);
        ProductSpecDefs::forget();
        $_GET = [];
        parent::tearDown();
    }

    /** material (option, card)、length (number, card)、temp (range, card)、note (text, card)、grade (option, 不上卡片)、colour (card, 已停用) */
    private function catalog(): void
    {
        ProductSpecDefs::create(['code' => 'material', 'value_type' => 'option', 'card' => 1, 'sort_order' => 1,
            'labels' => ['zh-CN' => '材质', 'en' => 'Material'],
            'options' => [['code' => 'ss304', 'labels' => ['zh-CN' => '304 不锈钢', 'en' => 'Stainless 304']],
                ['code' => 'steel', 'labels' => ['zh-CN' => '碳钢', 'en' => 'Carbon steel']]]]);
        ProductSpecDefs::create(['code' => 'grade', 'value_type' => 'option', 'card' => 0, 'sort_order' => 2, 'labels' => ['zh-CN' => '等级'],
            'options' => [['code' => 'a', 'labels' => ['zh-CN' => 'A']]]]);
        ProductSpecDefs::create(['code' => 'length', 'value_type' => 'number', 'unit' => 'mm', 'card' => 1, 'sort_order' => 3,
            'labels' => ['zh-CN' => '长度', 'en' => 'Length']]);
        $off = ProductSpecDefs::create(['code' => 'colour', 'value_type' => 'option', 'card' => 1, 'sort_order' => 4, 'labels' => ['zh-CN' => '颜色'],
            'options' => [['code' => 'red', 'labels' => ['zh-CN' => '红']]]]);
        ProductSpecDefs::setStatus($off, false);
        ProductSpecDefs::create(['code' => 'temp', 'value_type' => 'range', 'unit' => '℃', 'card' => 1, 'sort_order' => 5,
            'labels' => ['zh-CN' => '工作温度', 'en' => 'Operating temperature']]);
        ProductSpecDefs::create(['code' => 'note', 'value_type' => 'text', 'card' => 1, 'sort_order' => 6, 'labels' => ['zh-CN' => '备注', 'en' => 'Note']]);
        ProductSpecDefs::forget();

        $this->insertRow('channels', ['name' => '产品', 'slug' => 'product', 'type' => 'product']);
        $this->insertRow('product_categories', ['name' => '泵', 'slug' => 'pumps']);
        $add = function (string $name, string $lang = 'zh-CN', int $group = 0): int {
            $id = $this->insertRow('products', ['category_id' => 1, 'title' => $name, 'slug' => strtolower($name), 'status' => 1,
                'lang' => $lang, 'translation_group_id' => $group]);
            if ($group === 0) db()->update('products', ['translation_group_id' => $id], 'id = ?', [$id]);
            return $this->ids[$name] = $id;
        };
        $e = static fn (string $def, string $key = '', ?string $min = null, ?string $max = null): array => ProductSpecValues::entry($def, '', $key, '', $min, $max);
        $p1 = $add('P1');
        ProductSpecValues::replace($p1, 'zh-CN', [$e('material', 'steel', null, null), $e('material', 'ss304'), $e('grade', 'a'), $e('colour', 'red'),
            $e('length', '', '25', '25'), $e('temp', '', '-20', '80'), ProductSpecValues::entry('note', 'zh-CN', '', '食品级')]);
        $add('P1-en', 'en', $p1);
        ProductSpecValues::replace($p1, 'en', [$e('material', 'steel'), $e('material', 'ss304'), $e('grade', 'a'), $e('colour', 'red'),
            $e('length', '', '25', '25'), $e('temp', '', '-20', '80'), ProductSpecValues::entry('note', 'en', '', 'Food grade')]);
        $p2 = $add('P2');
        ProductSpecValues::replace($p2, 'zh-CN', [$e('grade', 'a'), $e('temp', '', '0', '40'), ProductSpecValues::entry('note', 'zh-CN', '', '耐腐蚀')]);
        $add('P3');   // 没有结构化参数
    }

    private function countQueries(callable $fn): array
    {
        $pdo = db()->getPdo();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [\CountingStatement::class, []]);
        \CountingStatement::$count = 0;
        try {
            $result = $fn();
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }
        return [$result, \CountingStatement::$count];
    }

    /** @return list<array<string,mixed>> */
    private function page(): array
    {
        return db()->fetchAll('SELECT * FROM ' . DB_PREFIX . 'products ORDER BY id');
    }

    public function testUpToThreeEnabledCardParametersInDefinitionOrderWithOneQuery(): void
    {
        $this->catalog();
        $rows = $this->page();
        ProductSpecDefs::all();   // 目录请求里定义表已被筛选面板读过（同一缓存）
        [$out, $queries] = $this->countQueries(static fn (): array => ProductSpecValues::withCardLabels($rows));
        self::assertSame(1, $queries, 'one value query for the whole page');

        $byTitle = array_column($out, null, 'title');
        // P1：material、length、temp（第 4 个 note 超过 3 个上限；grade 没勾卡片；colour 已停用）
        self::assertSame([
            ['code' => 'material', 'label' => '材质', 'value' => '304 不锈钢、碳钢'],
            ['code' => 'length', 'label' => '长度', 'value' => '25 mm'],
            ['code' => 'temp', 'label' => '工作温度', 'value' => '-20 – 80 ℃'],
        ], $byTitle['P1']['spec_cards']);
        // 英文译本：共用值、英文名称与选项名、逗号分隔
        self::assertSame([
            ['code' => 'material', 'label' => 'Material', 'value' => 'Stainless 304, Carbon steel'],
            ['code' => 'length', 'label' => 'Length', 'value' => '25 mm'],
            ['code' => 'temp', 'label' => 'Operating temperature', 'value' => '-20 – 80 ℃'],
        ], $byTitle['P1-en']['spec_cards']);
        // P2：缺 material / length 时顺延到 temp、note（本语言文本）
        self::assertSame([
            ['code' => 'temp', 'label' => '工作温度', 'value' => '0 – 40 ℃'],
            ['code' => 'note', 'label' => '备注', 'value' => '耐腐蚀'],
        ], $byTitle['P2']['spec_cards']);
        self::assertArrayNotHasKey('spec_cards', $byTitle['P3'], 'no structured values → product array untouched');
        self::assertSame(array_diff_key($byTitle['P1'], ['spec_cards' => true]), array_column($rows, null, 'title')['P1'], 'other columns untouched');
    }

    public function testTextValuesComeFromTheProductLanguageOnly(): void
    {
        $this->catalog();
        // 只留 note 一个卡片参数：英文行显示英文文本，中文行显示中文文本
        foreach (ProductSpecDefs::all() as $id => $def) {
            if ($def['code'] !== 'note') db()->update('product_spec_defs', ['card' => 0], 'id = ?', [$id]);
        }
        ProductSpecDefs::forget();
        $out = array_column(ProductSpecValues::withCardLabels($this->page()), null, 'title');
        self::assertSame('食品级', $out['P1']['spec_cards'][0]['value']);
        self::assertSame('Food grade', $out['P1-en']['spec_cards'][0]['value']);
        self::assertSame('Note', $out['P1-en']['spec_cards'][0]['label']);
    }

    public function testNoCardDefinitionMeansNoQueryAndNoChange(): void
    {
        $this->catalog();
        db()->execute('UPDATE ' . DB_PREFIX . 'product_spec_defs SET card = 0');
        ProductSpecDefs::forget();
        ProductSpecDefs::all();
        $rows = $this->page();
        [$out, $queries] = $this->countQueries(static fn (): array => ProductSpecValues::withCardLabels($rows));
        self::assertSame(0, $queries);
        self::assertSame($rows, $out);
        self::assertSame([], ProductSpecValues::withCardLabels([]));
    }

    /** @runInSeparateProcess */
    public function testCardsReadPublishedValuesOnlyEvenInsideAnAdminPreview(): void
    {
        $this->catalog();
        $p1 = $this->ids['P1'];
        // 私有预览的快照只影响详情（forDisplay），卡片与筛选、询盘一样只读已发布表
        define('YK_ADMIN_DRAFT_PREVIEW', ['table' => 'products', 'row' => ['id' => $p1],
            'product_specv' => [ProductSpecValues::entry('material', '', 'steel')]]);
        $_SESSION = ['admin_id' => 1];
        self::assertSame('碳钢', ProductSpecValues::displayRows(db()->fetchOne('SELECT * FROM ' . DB_PREFIX . 'products WHERE id = ?', [$p1]), 'zh-CN')[0]['value'],
            'the detail preview does see the draft');
        $out = array_column(ProductSpecValues::withCardLabels($this->page()), null, 'title');
        self::assertSame('304 不锈钢、碳钢', $out['P1']['spec_cards'][0]['value']);
    }

    public function testCatalogControllerAttachesLabelsAndSurvivesMissingTables(): void
    {
        $this->catalog();
        $vars = (new \ProductController())->prepare(['id' => 1, 'type' => 'product', 'parent_id' => 0], ['channelId' => 1, 'perPage' => 24, 'page' => 1]);
        $byTitle = array_column($vars['contents'], null, 'title');
        self::assertSame(['material', 'length', 'temp'], array_column($byTitle['P1']['spec_cards'], 'code'));

        db()->execute('DROP TABLE ' . DB_PREFIX . 'product_spec_values');
        db()->execute('DROP TABLE ' . DB_PREFIX . 'product_spec_defs');
        ProductSpecDefs::forget();
        $vars = (new \ProductController())->prepare(['id' => 1, 'type' => 'product', 'parent_id' => 0], ['channelId' => 1, 'perPage' => 24, 'page' => 1]);
        foreach ($vars['contents'] as $row) self::assertArrayNotHasKey('spec_cards', $row);
    }

    public function testPartialRendersEscapedLabelsAndNothingWithoutThem(): void
    {
        require_once ROOT_PATH . '/includes/partials/product-spec-cards.php';
        self::assertSame('', renderProductSpecCards([]));
        self::assertSame('', renderProductSpecCards(null));
        $html = renderProductSpecCards([['code' => 'material', 'label' => '材质', 'value' => '<b>304</b>']], 'justify-center');
        self::assertStringContainsString('<ul class="yk-spec-cards mt-2 flex flex-wrap gap-1 justify-center">', $html);
        self::assertStringContainsString('data-spec="material"><span class="text-gray-400">材质</span> &lt;b&gt;304&lt;/b&gt;</li>', $html);
    }
}
