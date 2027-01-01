<?php
declare(strict_types=1);

/**
 * 产品列表筛选面板统计的跨请求缓存（2.4.3）。
 *
 * 品牌 / 标签 / 价格区间 / 结构化参数的统计只取决于分类与语言，此前却在每次打开列表页时重算；
 * 一万个产品时占整页 SQL 时间的三分之二以上。
 *
 *   - 每个「分类 + 语言」一份文件，文件名固定，改多少次内容都不会越积越多；
 *   - 内容里记着页面缓存代号（html_cache_generation）：产品、品牌、标签、参数、设置一改代号就换，旧统计不再使用；
 *   - 直接改数据库、不触发 data_changed 的写法换不了代号，由 TTL 兜底；
 *   - 缓存目录写不进去、文件损坏时当场计算，页面不受影响。
 */
final class ProductFacetCache
{
    public const TTL = 300;

    /** 测试用：换一个目录 */
    private static ?string $directory = null;

    /** @psalm-suppress PossiblyUnusedMethod 只供测试调用 */
    public static function useDirectory(?string $directory): void
    {
        self::$directory = $directory;
    }

    /**
     * @param array<string,array<string,mixed>> $specDefs ProductSpecDefs::filterable()
     * @return array{brands:list<array<string,mixed>>,tags:array<string,list<array<string,mixed>>>,price:array<string,float>,specs:array<string,mixed>}
     */
    public static function get(int $categoryId, array $specDefs): array
    {
        $compute = static fn (): array => productModel()->facets($categoryId, $specDefs);
        $file = self::file($categoryId);
        if ($file === null) return $compute();

        // 先读代号再统计：统计期间别人改了数据，这份结果记的是旧代号，下次自然作废
        $stamp = self::stamp($specDefs);
        if ($stamp === null) return $compute();
        $raw = is_file($file) ? @file_get_contents($file) : false;
        $saved = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($saved) && ($saved['stamp'] ?? null) === $stamp && self::valid($saved['facets'] ?? null)) {
            $age = time() - (int) ($saved['at'] ?? 0);
            if ($age >= 0 && $age < self::TTL) return $saved['facets'];
        }

        $facets = $compute();
        $json = json_encode(['stamp' => $stamp, 'at' => time(), 'facets' => $facets], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (is_string($json)) @file_put_contents($file, $json, LOCK_EX);
        return $facets;
    }

    private static function file(int $categoryId): ?string
    {
        if (self::$directory === null && !defined('STORAGE_PATH')) return null;
        $dir = self::$directory ?? rtrim((string) STORAGE_PATH, '/\\') . '/cache/facets';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return null;
        return $dir . '/' . md5($categoryId . '|' . siteLang() . '|' . (isMultiLangEnabled('products') ? '1' : '0')) . '.json';
    }

    /** 没有代号（刚装好、还没保存过任何内容）就没法判断新旧，返回 null，不用缓存。 @param array<string,array<string,mixed>> $specDefs */
    private static function stamp(array $specDefs): ?string
    {
        try {
            $generation = settingModel()->htmlCacheGeneration();
        } catch (\Throwable) {
            return null;
        }
        if ($generation === '') return null;
        $defs = array_map(static fn (array $def): array => [(int) ($def['id'] ?? 0), (string) ($def['value_type'] ?? '')], array_values($specDefs));
        return md5($generation . '|' . json_encode($defs));
    }

    private static function valid(mixed $facets): bool
    {
        return is_array($facets) && is_array($facets['brands'] ?? null) && is_array($facets['tags'] ?? null)
            && isset($facets['price']['min'], $facets['price']['max'])
            && is_array($facets['specs']['options'] ?? null) && is_array($facets['specs']['bounds'] ?? null);
    }
}
