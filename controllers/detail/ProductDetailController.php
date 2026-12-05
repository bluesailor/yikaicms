<?php
/**
 * Yikai CMS — product.php 的数据装配控制器（产品详情）。
 *
 * 载入已发布产品、自增浏览量、解析分类 / 相关 / 上一个下一个产品，
 * 并把图片组（JSON 或换行分隔）、规格参数（JSON 或 key:value 行）解析成数组。
 * id<=0 或产品不存在/未发布时返回 null，由 product.php 决定 404。
 *
 * 与 detail.php / article.php 同款 controller 模式，由 ProductDetailControllerTest 守护。
 */

declare(strict_types=1);

require_once __DIR__ . '/DetailController.php';
require_once dirname(__DIR__, 2) . '/includes/ProductSpecs.php';
require_once dirname(__DIR__, 2) . '/includes/ProductOffer.php';

final class ProductDetailController extends DetailController
{
    /**
     * @return array<string,mixed>|null
     */
    public function prepare(int $id, bool $countView = true): ?array
    {
        if ($id <= 0) {
            return null;
        }

        $preview = adminDraftPreviewRow('products', $id);
        $product = $preview ? productModel()->getDetail($id) : productModel()->getPublishedForLanguage($id);
        if (!$product) {
            return null;
        }
        if ($preview) $product = array_replace($product, $preview);
        $id = (int) $product['id'];

        // 副作用：每次渲染自增一次浏览量。
        if ($countView && !$preview) addProductViews($id);

        $categoryId = (int) $product['category_id'];

        $productCategory = $categoryId > 0 ? getProductCategory($categoryId) : null;
        if ($preview && $categoryId > 0) {
            $categorySource = productCategoryModel()->find($categoryId);
            if ($categorySource) {
                $productCategory = productCategoryModel()->findWhere([
                    'translation_group_id' => (int) ($categorySource['translation_group_id'] ?: $categorySource['id']),
                    'lang' => siteLang(),
                ]) ?: $productCategory;
            }
        }
        $relatedProducts = $categoryId > 0 ? productModel()->getRelated($categoryId, $id) : [];
        $prevProduct     = productModel()->getPrev($categoryId, $id);
        $nextProduct     = productModel()->getNext($categoryId, $id);
        $specRows        = ProductSpecValues::displayRows($product, (string) ($product['lang'] ?? ''));

        return [
            'product'         => $product,
            'productCategory' => $productCategory,
            'relatedProducts' => $relatedProducts,
            'prevProduct'     => $prevProduct,
            'nextProduct'     => $nextProduct,
            'productImages'   => $this->parseImages($product),
            // 2.3.4：结构化参数行在前（spec_rows），旧规格行在后（specs）。对应到参数的旧规格行只在那个参数真的显示时才隐藏
            'specs'           => $this->legacySpecs((string) ($product['specs'] ?? ''), $specRows, ProductSpecValues::legacyMapFor($product)),
            'spec_rows'       => $specRows,
            // 2.4.0：可选的起订量与价格区间（产品元数据，私有预览读正在预览的版本）
            'offer'           => ProductOffer::forDisplay($product),
        ];
    }

    /**
     * 图片组：兼容 JSON 数组与换行分隔两种格式；封面图补到开头。
     * @param array<string,mixed> $product
     * @return list<string>
     */
    private function parseImages(array $product): array
    {
        $images = [];
        if (!empty($product['images'])) {
            $decoded = json_decode((string) $product['images'], true);
            if (is_array($decoded)) {
                $images = $decoded;
            } else {
                $images = array_filter(array_map('trim', explode("\n", (string) $product['images'])));
            }
        }
        if (!empty($product['cover']) && !in_array($product['cover'], $images, true)) {
            array_unshift($images, $product['cover']);
        }
        return array_values($images);
    }

    /**
     * 旧规格行（products.specs）→ [{name, value}]，去掉已由结构化参数代替的行。
     *
     * @param list<array{code:string,label:string,value:string,unit:string,group:string}> $specRows
     * @param array<string,string> $legacyMap 旧规格名 => 参数代码
     * @return array<int,array{name:string,value:string}>
     */
    private function legacySpecs(string $raw, array $specRows, array $legacyMap): array
    {
        $shown = array_fill_keys(array_column($specRows, 'code'), true);
        $out = [];
        foreach ($this->parseSpecs($raw) as $row) {
            $code = $legacyMap[$row['stored']] ?? null;
            if ($code !== null && isset($shown[$code])) continue;   // 被显示中的参数代替；参数没值、停用或删了就照旧显示
            $out[] = ['name' => $row['name'], 'value' => $row['value']];
        }
        return $out;
    }

    /**
     * 规格参数 → [{name, value, stored}] 统一结构（stored = 存储里的名字，旧规格行与参数的对应关系按它记）。
     * 支持四种存储格式：
     *   1. [{name,value}] 列表：直接用
     *   2. [{key,value}] 列表（旧 CSV 导入）：key 作名称（2.3.4 修正：以前名称是空的）
     *   3. {key: value} 平面对象（产品编辑器格式）：键映射为预置显示名（缺省用键名），空值跳过
     *   4. 纯文本每行 key:value：按行解析
     * @return array<int,array{name:string,value:string,stored:string}>
     */
    private function parseSpecs(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        $specsData = json_decode($raw, true);
        if (is_array($specsData)) {
            if (isset($specsData[0]) && is_array($specsData[0])) {
                $out = [];
                foreach ($specsData as $item) {
                    if (!is_array($item)) continue;
                    $name = isset($item['name']) ? (string) $item['name'] : (string) ($item['key'] ?? '');
                    $value = $item['value'] ?? '';
                    $out[] = ['name' => $name, 'value' => is_scalar($value) ? (string) $value : '', 'stored' => $name];
                }
                return $out;
            }
            $labels = self::presetSpecLabels();
            $out = [];
            foreach ($specsData as $k => $v) {
                $v = trim((string) $v);
                if ($v === '') {
                    continue;   // 未填写的预置参数不上前台
                }
                $out[] = ['name' => $labels[(string) $k] ?? (string) $k, 'value' => $v, 'stored' => (string) $k];
            }
            return $out;
        }
        $specs = [];
        foreach (explode("
", $raw) as $line) {
            $line = trim($line);
            if (strpos($line, ':') !== false) {
                [$key, $value] = explode(':', $line, 2);
                $specs[] = ['name' => trim($key), 'value' => trim($value), 'stored' => trim($key)];
            }
        }
        return $specs;
    }

    /**
     * 预置规格参数的 键→显示名 映射（产品设置 product_spec_presets，每行 键|显示名|默认值）。
     * @return array<string,string>
     */
    private static function presetSpecLabels(): array
    {
        $labels = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) config('product_spec_presets', '')) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [$k, $lbl] = array_pad(explode('|', $line, 3), 2, '');
            $k = trim($k);
            if ($k !== '') {
                $labels[$k] = trim($lbl) !== '' ? trim($lbl) : $k;
            }
        }
        return $labels;
    }
}
