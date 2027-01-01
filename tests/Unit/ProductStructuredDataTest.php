<?php
/** 产品结构化数据：只写真实公开的信息——价格开关、币种、品牌、图片（2.4.3）。 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use ProductStructuredData;
use Yikai\Tests\TestCase;

require_once ROOT_PATH . '/includes/hooks.php';
require_once ROOT_PATH . '/includes/ProductStructuredData.php';

final class ProductStructuredDataTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $config;

    protected function schemaSql(): array
    {
        return ['CREATE TABLE brands (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, status INTEGER DEFAULT 1)'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = $GLOBALS['_test_config'] ?? [];
        $GLOBALS['_test_config'] = ['site_lang' => 'zh-CN', 'site_name' => 'My Site', 'show_price' => '1', 'currency_symbol' => '¥'] + $this->config;
    }

    protected function tearDown(): void
    {
        $GLOBALS['_test_config'] = $this->config;
        parent::tearDown();
    }

    /** @param array<string,mixed> $product @return array<string,mixed> */
    private static function data(array $product = []): array
    {
        return ProductStructuredData::build($product + ['id' => 7, 'title' => 'Valve', 'model' => 'V-7', 'price' => '12.50', 'brand_id' => 0],
            'https://example.test/product/v.html', 'Desc', ['/uploads/a.jpg', 'https://cdn.test/b.jpg', '/uploads/a.jpg', ''], 'https://example.test');
    }

    public function testVisiblePriceUsesTheSiteCurrencyAndClaimsNoStock(): void
    {
        $data = self::data();
        self::assertSame(['@type' => 'Offer', 'url' => 'https://example.test/product/v.html', 'price' => '12.50', 'priceCurrency' => 'CNY'], $data['offers']);
        self::assertSame('V-7', $data['mpn']);
        self::assertSame(['https://example.test/uploads/a.jpg', 'https://cdn.test/b.jpg'], $data['image']);
        self::assertStringNotContainsString('InStock', (string) json_encode($data), '核心没有库存数据，不能声称有货');
    }

    public function testHiddenZeroOrUnknownCurrencyPricesAreNotPublished(): void
    {
        $GLOBALS['_test_config']['show_price'] = '0';
        self::assertArrayNotHasKey('offers', self::data(), '后台隐藏了价格，源代码里也不能有');
        $GLOBALS['_test_config']['show_price'] = '1';
        self::assertArrayNotHasKey('offers', self::data(['price' => '0.00']));
        $GLOBALS['_test_config']['currency_symbol'] = '$';
        self::assertArrayNotHasKey('offers', self::data(), '「$」可能是十几种货币，不猜');
        $GLOBALS['_test_config']['currency_code'] = 'AUD';
        self::assertSame('AUD', self::data()['offers']['priceCurrency']);
    }

    public function testBrandIsTheProductsOwnBrandOrAbsent(): void
    {
        self::assertArrayNotHasKey('brand', self::data(), '不再拿网站名称充当品牌');
        db()->execute("INSERT INTO brands (id, name, status) VALUES (1, 'Acme', 1), (2, 'Hidden', 0)");
        self::assertSame(['@type' => 'Brand', 'name' => 'Acme'], self::data(['brand_id' => 1])['brand']);
        self::assertArrayNotHasKey('brand', self::data(['brand_id' => 2]));
        self::assertArrayNotHasKey('brand', self::data(['brand_id' => 99]));
    }

    public function testCurrencySymbolsMapOnlyWhenUnambiguous(): void
    {
        $codes = array_map(static fn (array $pair): string => currencyCodeForSymbol(...$pair),
            [['¥', 'zh-CN'], ['¥', 'ja'], ['¥', 'en'], ['€', 'en'], ['£', 'en'], ['$', 'en'], ['R', 'en'], ['usd', 'en'], ['?', 'en'], ['', 'en']]);
        self::assertSame(['CNY', 'JPY', '', 'EUR', 'GBP', '', '', 'USD', '', ''], $codes);
    }

    public function testSavedCodeWinsAndInvalidCodesAreIgnored(): void
    {
        $GLOBALS['_test_config']['currency_code'] = 'usd';
        self::assertSame('USD', siteCurrencyCode());
        $GLOBALS['_test_config']['currency_code'] = 'XXX';
        self::assertSame('CNY', siteCurrencyCode());
    }
}
