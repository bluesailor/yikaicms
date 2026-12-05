<?php
/**
 * 首页产品手动选择（2.4.0 路线图 4.5 第 7 项，移植自 7840cf88）的两个查询：
 * 按给定顺序取已发布产品（草稿、回收站、不存在的别名跳过）；选择器搜索只列已发布产品、每页 20 个。
 * 按语言过滤由 tests/e2e/blox-home-product-order.spec.js 在真实站点上证明（测试引导里的 isMultiLangEnabled 是桩）。
 */

declare(strict_types=1);

namespace Yikai\Tests\Models;

use Yikai\Tests\TestCase;

final class ProductHomeSelectionModelTest extends TestCase
{
    protected function schemaSql(): array
    {
        return [
            'CREATE TABLE product_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL)',
            "CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER DEFAULT 0, title TEXT NOT NULL,
                slug TEXT DEFAULT '', model TEXT DEFAULT '', status INTEGER DEFAULT 1, lang TEXT DEFAULT 'zh-CN',
                sort_order INTEGER DEFAULT 0, deleted_at INTEGER NULL)",
        ];
    }

    public function testSelectionKeepsTheGivenOrderAndOnlyPublishedProducts(): void
    {
        $category = $this->insertRow('product_categories', ['name' => '分类', 'slug' => 'cat']);
        $this->insertRow('products', ['title' => 'Alpha', 'slug' => 'alpha', 'category_id' => $category]);
        $this->insertRow('products', ['title' => 'Beta', 'slug' => 'beta']);
        $this->insertRow('products', ['title' => 'Draft', 'slug' => 'draft', 'status' => 0]);
        $this->insertRow('products', ['title' => 'Deleted', 'slug' => 'deleted', 'deleted_at' => time()]);

        $rows = productModel()->getPublishedHomeSelection(['beta', 'missing', 'draft', 'alpha', 'deleted']);
        self::assertSame(['Beta', 'Alpha'], array_column($rows, 'title'), '按选择顺序，不按 id 或排序值');
        self::assertSame('分类', $rows[1]['category_name'], '卡片需要的分类字段一起带出');
        self::assertSame([], productModel()->getPublishedHomeSelection([]));
    }

    public function testPickerSearchListsPublishedProductsTwentyPerPage(): void
    {
        foreach (range(1, 22) as $i) {
            $this->insertRow('products', ['title' => 'Item ' . $i, 'slug' => 'item-' . $i, 'model' => 'M-' . $i]);
        }
        $this->insertRow('products', ['title' => 'Item draft', 'slug' => 'item-draft', 'status' => 0]);
        $this->insertRow('products', ['title' => 'Item deleted', 'slug' => 'item-deleted', 'deleted_at' => time()]);
        $this->insertRow('products', ['title' => 'Item without slug', 'slug' => '']);

        $first = productModel()->searchPublishedHomeChoices('', 1);
        self::assertCount(20, $first['items']);
        self::assertTrue($first['more']);
        self::assertSame(['slug' => 'item-22', 'title' => 'Item 22'], $first['items'][0], '新产品在前，只给别名与标题');
        $second = productModel()->searchPublishedHomeChoices('', 2);
        self::assertSame(['item-2', 'item-1'], array_column($second['items'], 'slug'));
        self::assertFalse($second['more'], '草稿、回收站与没有别名的产品不列出');

        self::assertSame(['item-17'], array_column(productModel()->searchPublishedHomeChoices('M-17', 1)['items'], 'slug'), '按型号搜');
        self::assertSame([], productModel()->searchPublishedHomeChoices('draft', 1)['items']);
    }
}
