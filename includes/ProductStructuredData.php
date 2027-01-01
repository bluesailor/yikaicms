<?php
declare(strict_types=1);

require_once __DIR__ . '/currencies.php';

/**
 * 产品页的 Product 结构化数据（JSON-LD，2.4.3）。
 *
 * 只写页面上真实公开、后台真实填过的信息：
 *   - 价格只在「显示产品价格」打开时输出。此前后台隐藏了价格，源代码里照样带着；
 *   - 币种取「产品设置 → 货币」。认不出是哪种货币就不输出价格，不猜；
 *   - 品牌取产品自己的品牌，没设就不写（此前一律写网站名称）；
 *   - 不写库存状态：核心没有库存数据。有库存的插件（商城）用过滤器 product_structured_data 补。
 */
final class ProductStructuredData
{
    /**
     * @param array<string,mixed> $product 产品行
     * @param list<string> $images 图片组（站内路径或完整地址）
     * @return array<string,mixed>
     */
    public static function build(array $product, string $canonicalUrl, string $description, array $images, string $siteUrl): array
    {
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => (string) ($product['title'] ?? ''),
            'description' => $description,
            'url' => $canonicalUrl,
            // sku 用站内唯一 id；型号是厂家编号，写 mpn
            'sku' => 'p-' . (int) ($product['id'] ?? 0),
        ];
        $model = trim((string) ($product['model'] ?? ''));
        if ($model !== '') $data['mpn'] = $model;
        $brand = self::brandName((int) ($product['brand_id'] ?? 0));
        if ($brand !== '') $data['brand'] = ['@type' => 'Brand', 'name' => $brand];

        $urls = [];
        foreach ($images as $image) {
            $url = self::absoluteUrl((string) $image, $siteUrl);
            if ($url !== '') $urls[$url] = true;
        }
        if ($urls !== []) $data['image'] = array_keys($urls);

        $price = (float) ($product['price'] ?? 0);
        if ((string) config('show_price', '0') === '1' && $price > 0) {
            $currency = siteCurrencyCode();
            if ($currency !== '') {
                $data['offers'] = [
                    '@type' => 'Offer',
                    'url' => $canonicalUrl,
                    'price' => (string) $product['price'],
                    'priceCurrency' => $currency,
                ];
            }
        }
        $filtered = apply_filters('product_structured_data', $data, $product);
        return is_array($filtered) ? $filtered : $data;
    }

    private static function brandName(int $brandId): string
    {
        if ($brandId <= 0) return '';
        try {
            return trim((string) db()->fetchColumn('SELECT name FROM ' . DB_PREFIX . 'brands WHERE id = ? AND status = 1', [$brandId]));
        } catch (\Throwable) {
            return '';   // 没有品牌表的旧站
        }
    }

    private static function absoluteUrl(string $url, string $siteUrl): string
    {
        $url = trim($url);
        if ($url === '') return '';
        if (preg_match('#^https?://#i', $url) === 1) return $url;
        if (str_starts_with($url, '//')) return 'https:' . $url;
        return $siteUrl . '/' . ltrim($url, '/');
    }
}
