<?php
/** 2.4.3：分类树一次查询、筛选统计跨请求复用、价格区间按语言、不存在的分类 404。 */

declare(strict_types=1);

namespace Yikai\Tests\Controllers;

use ProductFacetCache;
use Yikai\Tests\TestCase;

require_once dirname(__DIR__, 2) . '/controllers/list/ProductController.php';
require_once __DIR__ . '/_fixtures/helpers.php';

final class ProductCatalogPerformanceTest extends TestCase
{
    private string $dir = '';

    protected function schemaSql(): array
    {
        return [
            "CREATE TABLE channels (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER DEFAULT 0, name TEXT, slug TEXT, type TEXT DEFAULT 'product', status INTEGER DEFAULT 1, lang TEXT DEFAULT 'zh-CN')",
            "CREATE TABLE product_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER DEFAULT 0, name TEXT, slug TEXT, status INTEGER DEFAULT 1, sort_order INTEGER DEFAULT 0, lang TEXT DEFAULT 'zh-CN')",
            "CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER NOT NULL, title TEXT NOT NULL, slug TEXT, summary TEXT, model TEXT, cover TEXT, price REAL DEFAULT 0, status INTEGER DEFAULT 1,
                is_top INTEGER DEFAULT 0, is_recommend INTEGER DEFAULT 0, is_hot INTEGER DEFAULT 0, is_new INTEGER DEFAULT 0, publish_time INTEGER DEFAULT 0, sort_order INTEGER DEFAULT 0, views INTEGER DEFAULT 0,
                tags TEXT, created_at TEXT, updated_at TEXT, lang TEXT DEFAULT 'zh-CN', deleted_at INTEGER DEFAULT NULL, brand_id INTEGER DEFAULT 0)",
            'CREATE TABLE brands (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, status INTEGER DEFAULT 1, sort_order INTEGER DEFAULT 0)',
            "CREATE TABLE product_tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, group_name TEXT DEFAULT '', status INTEGER DEFAULT 1, sort_order INTEGER DEFAULT 0)",
            'CREATE TABLE product_tag_map (product_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (product_id, tag_id))',
            'CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, "key" TEXT NOT NULL UNIQUE, "value" TEXT, "group" TEXT DEFAULT \'\', name TEXT DEFAULT \'\', tip TEXT DEFAULT \'\')',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/yk-facets-' . bin2hex(random_bytes(6));
        ProductFacetCache::useDirectory($this->dir);
        $this->insertRow('channels', ['name' => 'Products', 'slug' => 'products']);
        $this->insertRow('product_categories', ['name' => 'B', 'slug' => 'b', 'sort_order' => 2]);
        $this->insertRow('product_categories', ['name' => 'A', 'slug' => 'a', 'sort_order' => 1]);
        $this->insertRow('product_categories', ['name' => 'B1', 'slug' => 'b1', 'parent_id' => 1]);
        $this->insertRow('product_categories', ['name' => 'B1a', 'slug' => '', 'parent_id' => 3]);
        $this->insertRow('product_categories', ['name' => 'Off', 'slug' => 'off', 'status' => 0]);
        $this->insertRow('brands', ['name' => 'Acme']);
        $this->insertRow('products', ['category_id' => 1, 'title' => 'P1', 'price' => 10, 'brand_id' => 1]);
        $this->insertRow('products', ['category_id' => 4, 'title' => 'P2', 'price' => 30, 'brand_id' => 1]);
    }

    protected function tearDown(): void
    {
        ProductFacetCache::useDirectory(null);
        foreach (glob($this->dir . '/*') ?: [] as $file) unlink($file);
        if (is_dir($this->dir)) rmdir($this->dir);
        parent::tearDown();
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    private function catalog(array $input = []): array
    {
        return (new \ProductController())->prepare(['id' => 1, 'type' => 'product', 'parent_id' => 0], $input + ['page' => 1, 'perPage' => 12, 'keyword' => '', 'sort' => '', 'cat' => '']);
    }

    public function testTreeKeepsOrderAndNestingAndSurvivesCycles(): void
    {
        $shape = static function (array $items) use (&$shape): array {
            $out = [];
            foreach ($items as $item) $out[$item['name']] = $shape($item['children']);
            return $out;
        };
        self::assertSame(['A' => [], 'B' => ['B1' => ['B1a' => []]]], $shape(productCategoryModel()->getTree()));
        self::assertSame(['B1a' => []], $shape(productCategoryModel()->getTree(3)));
        self::assertSame([1, 3, 4], productCategoryModel()->getChildIds(1));

        db()->execute('UPDATE product_categories SET parent_id = 4 WHERE id = 3');
        self::assertSame([3, 4], productCategoryModel()->getChildIds(3), '循环上级不会无限递归');
        self::assertSame(['A' => [], 'B' => []], $shape(productCategoryModel()->getTree()));
        self::assertSame(['B1a' => ['B1' => []]], $shape(productCategoryModel()->getTree(3)));
    }

    public function testUnknownCategoriesAreNotFoundButKnownFormsStillResolve(): void
    {
        self::assertSame(['notFound' => true], $this->catalog(['cat' => 'nope']));
        self::assertSame(['notFound' => true], $this->catalog(['cat' => 'off']), '停用的分类');
        self::assertSame(['notFound' => true], $this->catalog(['cat' => '999']));
        self::assertSame(1, $this->catalog(['cat' => 'b'])['productCategoryId']);
        self::assertSame(4, $this->catalog(['cat' => '4'])['productCategoryId'], '没有别名的分类用 id 访问');
        self::assertSame(2, $this->catalog()['total']);

        // 「子栏目即分类」的迁移站：产品的 category_id 就是子栏目 id
        $this->insertRow('channels', ['name' => 'Sub', 'slug' => 'sub', 'parent_id' => 1]);
        $channel = (int) db()->fetchColumn("SELECT id FROM channels WHERE slug = 'sub'");
        self::assertSame($channel, $this->catalog(['cat' => 'sub'])['productCategoryId']);
    }

    public function testFilterCountsAreReusedUntilTheSiteGenerationChanges(): void
    {
        self::assertSame(2, (int) ProductFacetCache::get(0, [])['brands'][0]['cnt']);
        self::assertSame([], glob($this->dir . '/*') ?: [], '还没有代号时不写缓存');

        settingModel()->rotateHtmlCacheGeneration();
        $first = ProductFacetCache::get(0, []);
        self::assertCount(1, glob($this->dir . '/*') ?: []);
        $this->insertRow('products', ['category_id' => 1, 'title' => 'P3', 'price' => 50, 'brand_id' => 1]);
        self::assertEquals($first, ProductFacetCache::get(0, []), '代号没变：复用');

        settingModel()->rotateHtmlCacheGeneration();
        $fresh = ProductFacetCache::get(0, []);
        self::assertSame(3, (int) $fresh['brands'][0]['cnt']);
        self::assertSame(50.0, $fresh['price']['max']);
        self::assertSame($fresh, ProductFacetCache::get(0, []), '读回来的类型与当场计算一致');
        self::assertCount(1, glob($this->dir . '/*') ?: [], '改多少次都只占一份文件');
        ProductFacetCache::get(1, []);
        self::assertCount(2, glob($this->dir . '/*') ?: [], '分类各一份');
    }

    public function testDamagedFilesAndUnwritableFoldersFallBackToCounting(): void
    {
        settingModel()->rotateHtmlCacheGeneration();
        ProductFacetCache::get(0, []);
        foreach (glob($this->dir . '/*') ?: [] as $file) file_put_contents($file, '{"stamp":');
        self::assertSame(2, (int) ProductFacetCache::get(0, [])['brands'][0]['cnt']);

        ProductFacetCache::useDirectory(__FILE__ . '/not-a-folder');
        self::assertSame(2, (int) ProductFacetCache::get(0, [])['brands'][0]['cnt']);
    }
}
