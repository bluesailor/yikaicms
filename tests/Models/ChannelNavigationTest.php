<?php
/**
 * ChannelModel::getNav()：导航树里，产品栏目的下级是产品分类，其余栏目的下级是它们自己的子栏目。
 *
 * 2.0.5–2.3.6 里两处用了同一个变量名，走过产品栏目之后「按父级分好的栏目」被换成了「按父级分好的产品分类」：
 * 排在产品中心后面的栏目全都没有子栏目；栏目编号恰好等于某个有下级的产品分类编号时，那些下级分类还会挂到它下面
 * （分类行没有 type，前台算链接时报 Undefined array key "type"）。
 */

declare(strict_types=1);

namespace Yikai\Tests\Models;

use Yikai\Tests\TestCase;

require_once __DIR__ . '/_fixtures/navigation-stubs.php';

final class ChannelNavigationTest extends TestCase
{
    protected function schemaSql(): array
    {
        return [
            "CREATE TABLE channels (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                parent_id INTEGER DEFAULT 0,
                name TEXT NOT NULL,
                slug TEXT,
                type TEXT DEFAULT 'list',
                status INTEGER DEFAULT 1,
                is_nav INTEGER DEFAULT 1,
                is_home INTEGER DEFAULT 0,
                sort_order INTEGER DEFAULT 0,
                lang TEXT DEFAULT 'zh-CN'
            )",
            "CREATE TABLE product_categories (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                parent_id INTEGER DEFAULT 0,
                name TEXT NOT NULL,
                slug TEXT,
                status INTEGER DEFAULT 1,
                is_nav INTEGER DEFAULT 1,
                sort_order INTEGER DEFAULT 0,
                lang TEXT DEFAULT 'zh-CN'
            )",
        ];
    }

    /** @return array<string,list<string>> 顶级栏目名 => 下级名称 */
    private function navigation(): array
    {
        $out = [];
        foreach ((new \ChannelModel())->getNav() as $channel) {
            $out[(string) $channel['name']] = array_map(static fn (array $child): string => (string) $child['name'], $channel['children']);
        }
        return $out;
    }

    public function testChannelsListedAfterTheProductChannelKeepTheirOwnChildren(): void
    {
        $this->insertRow('channels', ['name' => 'About', 'slug' => 'about', 'type' => 'page', 'sort_order' => 1]);      // id 1
        $this->insertRow('channels', ['name' => 'Products', 'slug' => 'product', 'type' => 'product', 'sort_order' => 2]); // id 2
        $this->insertRow('channels', ['name' => 'News', 'slug' => 'news', 'type' => 'list', 'sort_order' => 3]);        // id 3
        $this->insertRow('channels', ['name' => 'Profile', 'slug' => 'profile', 'type' => 'page', 'parent_id' => 1]);
        $this->insertRow('channels', ['name' => 'Company news', 'slug' => 'company-news', 'parent_id' => 3, 'sort_order' => 1]);
        $this->insertRow('channels', ['name' => 'Industry news', 'slug' => 'industry-news', 'parent_id' => 3, 'sort_order' => 2]);
        $this->insertRow('product_categories', ['name' => 'Bearings', 'slug' => 'bearings']);

        $this->assertSame([
            'About' => ['Profile'],
            'Products' => ['Bearings'],
            'News' => ['Company news', 'Industry news'],
        ], $this->navigation());
    }

    public function testProductSubcategoriesNeverHangUnderAChannelWithTheSameId(): void
    {
        $this->insertRow('channels', ['name' => 'Products', 'slug' => 'product', 'type' => 'product', 'sort_order' => 1]); // id 1
        $this->insertRow('channels', ['name' => 'Downloads', 'slug' => 'download', 'type' => 'download', 'sort_order' => 2]); // id 2
        $this->insertRow('product_categories', ['name' => 'Sensors', 'slug' => 'sensors']);                              // id 1
        $this->insertRow('product_categories', ['name' => 'Bearings', 'slug' => 'bearings']);                            // id 2，与「Downloads」同号
        $this->insertRow('product_categories', ['name' => 'Four-point contact', 'slug' => 'four-point', 'parent_id' => 2]);

        $nav = (new \ChannelModel())->getNav();
        $this->assertSame(['Products', 'Downloads'], array_column($nav, 'name'));
        $this->assertSame([], $nav[1]['children'], '下载栏目没有子栏目，不能拿到同号产品分类的下级');
        $this->assertSame(['Sensors', 'Bearings'], array_column($nav[0]['children'], 'name'));
        $this->assertSame(['Four-point contact'], array_column($nav[0]['children'][1]['children'], 'name'));
        foreach ($nav[0]['children'] as $category) {
            $this->assertSame('product', $category['type'], '分类节点带 type，前台算链接时才不报错');
            $this->assertNotSame('', $category['_url']);
        }
    }

    public function testGrandchildrenAreStillAttachedAfterTheProductChannel(): void
    {
        $this->insertRow('channels', ['name' => 'Products', 'slug' => 'product', 'type' => 'product', 'sort_order' => 1]); // id 1
        $this->insertRow('channels', ['name' => 'Support', 'slug' => 'support', 'type' => 'page', 'sort_order' => 2]);     // id 2
        $this->insertRow('channels', ['name' => 'Service', 'slug' => 'service', 'type' => 'page', 'parent_id' => 2]);      // id 3
        $this->insertRow('channels', ['name' => 'Warranty', 'slug' => 'warranty', 'type' => 'page', 'parent_id' => 3]);

        $support = (new \ChannelModel())->getNav()[1];
        $this->assertSame(['Service'], array_column($support['children'], 'name'));
        $this->assertSame('support', $support['children'][0]['_parent_slug']);
        $this->assertSame(['Warranty'], array_column($support['children'][0]['children'], 'name'));
        $this->assertSame('service', $support['children'][0]['children'][0]['_parent_slug']);
    }
}
