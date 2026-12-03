<?php
declare(strict_types=1);
require_once __DIR__ . '/frontend_preview.php';
require_once __DIR__ . '/ProductSpecs.php';

/** One normalization contract for product queries, generated links and HTML cache identities. */
final class ProductCatalogRequest
{
    private const MAX_PAGE = 10000;
    private const MAX_IDS = 50;
    private const SORTS = ['default', 'recommend_first', 'newest', 'updated', 'views', 'price_asc', 'price_desc'];
    private const FILTER_KEYS = ['keyword', 'cat', 'sort', 'brand', 'tag', 'pmin', 'pmax', 'page'];
    /** 结构化参数筛选（2.3.4 设计 §7.1）：一次最多 5 个参数、每个参数最多 20 个选项 */
    public const MAX_SPEC_PARAMS = 5;
    public const MAX_SPEC_OPTIONS = 20;
    private const SPEC_KEY = '/^spec_([a-z][a-z0-9_]{1,63})$/D';
    private const SPEC_NUMBER = '-?\d{1,12}(?:\.\d{1,6})?';

    /**
     * @param array<array-key,mixed> $input
     * spec：规范化后的 spec_<代码> 查询参数（按代码排序，值已排序/规范）；spec_filters：给 ProductModel 的条件。
     * @return array{page:int,keyword:string,cat:string,sort:string,brand:string,tag:string,pmin:string,pmax:string,brand_ids:list<int>,tag_ids:list<int>,spec:array<string,string>,spec_filters:list<array<string,mixed>>}
     */
    public static function normalize(array $input): array
    {
        $page = self::positivePage($input['page'] ?? 1) ?? 1;
        $keyword = self::keyword($input['keyword'] ?? '') ?? '';
        $cat = self::slug($input['cat'] ?? '') ?? '';
        $sort = self::sort($input['sort'] ?? '') ?? 'default';
        $brandIds = self::ids($input['brand'] ?? '') ?? [];
        $tagIds = self::ids($input['tag'] ?? '') ?? [];
        $pmin = self::price($input['pmin'] ?? '') ?? '';
        $pmax = self::price($input['pmax'] ?? '') ?? '';
        [$spec, $specFilters] = self::specFilters($input);
        return [
            'page' => $page, 'keyword' => $keyword, 'cat' => $cat, 'sort' => $sort,
            'brand' => implode(',', $brandIds), 'tag' => implode(',', $tagIds), 'pmin' => $pmin, 'pmax' => $pmax,
            'brand_ids' => $brandIds, 'tag_ids' => $tagIds, 'spec' => $spec, 'spec_filters' => $specFilters,
        ];
    }

    /** @param array<array-key,mixed> $normalized @return array<string,string> */
    public static function filterQuery(array $normalized, bool $withPage = false): array
    {
        $query = [];
        foreach (['keyword', 'brand', 'tag', 'pmin', 'pmax'] as $key) {
            $value = (string) ($normalized[$key] ?? '');
            if ($value !== '') $query[$key] = $value;
        }
        foreach ((array) ($normalized['spec'] ?? []) as $key => $value) {
            if (is_string($key) && is_string($value) && $value !== '') $query[$key] = $value;
        }
        $sort = (string) ($normalized['sort'] ?? 'default');
        if ($sort !== '' && $sort !== 'default') $query['sort'] = $sort;
        if ($withPage && (int) ($normalized['page'] ?? 1) > 1) $query['page'] = (string) (int) $normalized['page'];
        return $query;
    }

    /**
     * Keep only documented route identity plus the normalized catalog query.
     * @param array<array-key,mixed> $source
     * @param array<array-key,mixed> $normalized
     * @return array<string,string>
     */
    public static function urlQuery(array $source, array $normalized, bool $withPage = true): array
    {
        $query = self::routeQuery($source);
        if (adminDraftPreviewQuery() !== []) $query = adminDraftPreviewQuery();
        if ((string) ($normalized['cat'] ?? '') !== '') $query['cat'] = (string) $normalized['cat'];
        return array_merge($query, self::filterQuery($normalized, $withPage));
    }

    /**
     * One route builder for canonical URLs and every product-catalog pagination surface.
     * @param array<string,mixed> $channel
     * @param array<string,mixed>|null $category
     * @param array<array-key,mixed> $normalized
     */
    public static function pageUrl(array $channel, ?array $category, int $page, array $normalized): string
    {
        $filters = self::filterQuery($normalized);
        if (adminDraftPreviewQuery() !== []) return '/admin/draft_preview.php?' . http_build_query(array_merge(adminDraftPreviewQuery(), $filters, ['page' => $page]));
        if ($category !== null) return customProductCategoryPageUrl($category, $page, $filters);
        if (isDynamicUrlMode()) {
            return dynamicChannelPageUrl($channel, $page, $filters)
                ?? dynamicUrl('list', ['id' => (int) ($channel['id'] ?? 0), 'page' => $page]);
        }
        // 登记网址：产品标签页（/product-tag/x/）与栏目自己的网址
        $tagIds = $normalized['tag_ids'] ?? [];
        $tagPath = is_array($tagIds) && count($tagIds) === 1 ? productRouteModel()->pathFor('product_tag', (int) $tagIds[0]) : '';
        if ($tagPath !== '') unset($filters['tag']);
        $registered = $tagPath !== '' ? $tagPath : productRouteModel()->pathFor('channel', (int) ($channel['id'] ?? 0));
        $query = $filters !== [] ? '?' . http_build_query($filters, '', '&', PHP_QUERY_RFC3986) : '';
        if ($registered !== '') return pagedUrl($registered, $page) . $query;
        $prefix = langPrefix();
        $slug = (string) ($channel['slug'] ?? '');
        $encodedSlug = $slug !== '' ? rawurlencode($slug) : '';
        $path = $page === 1
            ? ($encodedSlug !== ''
                ? $prefix . '/' . $encodedSlug . '.html'
                : $prefix . '/list/' . (int) ($channel['id'] ?? 0) . '.html')
            : ($encodedSlug !== ''
                ? $prefix . '/' . $encodedSlug . '/page/' . $page . '.html'
                : $prefix . '/list/' . (int) ($channel['id'] ?? 0) . '/page/' . $page . '.html');
        return $path . $query;
    }

    /** @param array<array-key,mixed> $source @return array<string,string> */
    public static function routeQuery(array $source): array
    {
        $query = [];
        foreach (['yk_route', 'id', 'slug', 'parent', 'lang', '_lang'] as $key) {
            $raw = $source[$key] ?? null;
            if (!is_scalar($raw)) continue;
            $value = trim((string) $raw);
            $valid = match ($key) {
                'yk_route' => preg_match('/^[a-z][a-z0-9_]{0,49}$/D', $value) === 1,
                'id' => preg_match('/^[1-9][0-9]{0,9}$/D', $value) === 1 && (int) $value <= 2147483647,
                'slug', 'parent' => self::slug($value) === $value && $value !== '',
                'lang', '_lang' => preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/D', $value) === 1,
                default => false,
            };
            if ($valid) $query[$key] = $value;
        }
        return $query;
    }

    /**
     * Cache normalization is strict: invalid or unknown parameters disable caching instead of aliasing another result.
     * @param array<array-key,mixed> $input
     * @return array<string,string>|null
     */
    public static function normalizeCacheQuery(array $input): ?array
    {
        $allowed = array_merge(self::FILTER_KEYS, ['yk_route', 'id', 'slug', 'parent', 'lang', '_lang', 'q', 's']);
        $specKeys = 0;
        foreach (array_keys($input) as $key) {
            if (preg_match(self::SPEC_KEY, (string) $key) === 1) { $specKeys++; continue; }
            if (!in_array((string) $key, $allowed, true)) return null;
        }
        if ($specKeys > self::MAX_SPEC_PARAMS) return null;
        $query = [];
        foreach ($input as $key => $raw) {
            if (preg_match(self::SPEC_KEY, (string) $key) === 1) {
                // 无效的参数不能与「没筛选」共用一个缓存身份：整串作废
                $one = self::specFilters([(string) $key => $raw])[0];
                if (!isset($one[(string) $key])) return null;
                $query[(string) $key] = $one[(string) $key];
                continue;
            }
            if (is_array($raw) || is_object($raw)) return null;
            $value = match ((string) $key) {
                'page' => ($page = self::positivePage($raw)) === null ? null : (string) $page,
                'sort' => self::sort($raw),
                'brand', 'tag' => ($ids = self::ids($raw)) === null ? null : implode(',', $ids),
                'pmin', 'pmax' => self::price($raw),
                'keyword', 'q', 's' => self::keyword($raw),
                'slug', 'parent', 'cat' => self::slug($raw),
                'yk_route' => preg_match('/^[a-z][a-z0-9_]{0,49}$/D', trim((string) $raw)) === 1 ? trim((string) $raw) : null,
                'id' => preg_match('/^[1-9][0-9]{0,9}$/D', trim((string) $raw)) === 1
                    && (int) $raw <= 2147483647 ? trim((string) $raw) : null,
                'lang', '_lang' => preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/D', trim((string) $raw)) === 1
                    ? trim((string) $raw) : null,
                default => null,
            };
            if ($value === null) return null;
            if ($value === '' || ($key === 'page' && $value === '1') || ($key === 'sort' && $value === 'default')) continue;
            $query[(string) $key] = $value;
        }
        ksort($query);
        return $query;
    }

    /** @param array<array-key,mixed> $normalized HTML attributes shared by every classic/Blox product-catalog root. */
    public static function rootAttributes(array $normalized): string
    {
        $canonical = class_exists('HtmlCache') ? HtmlCache::canonicalRequest() : [
            'path' => (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH),
            'query' => self::filterQuery($normalized, true),
        ];
        $attributes = [
            'data-product-catalog' => '',
            'data-catalog-ajax' => '1',
            'data-catalog-request-key' => hash('sha256', serialize($canonical)),
            'data-catalog-loading' => __('catalog_ajax_loading'),
            'data-catalog-updated' => __('catalog_ajax_updated'),
            'data-catalog-error' => __('catalog_ajax_error'),
            'data-catalog-retry' => __('catalog_ajax_retry'),
            'tabindex' => '-1',
        ];
        $html = [];
        foreach ($attributes as $name => $value) $html[] = $name . '="' . e($value) . '"';
        return implode(' ', $html);
    }

    /**
     * spec_<代码> 参数：定义必须存在、启用、可筛选；选项 / 是否给逗号列表（去重、排序），数值 / 范围给「最小~最大」
     * （一侧可省略；表单不带脚本时也接受 spec_x[min] / spec_x[max]）。无效的参数整个丢掉（与品牌、标签一致），
     * 按代码排序后最多留 5 个——同样的筛选得出同样的网址。
     *
     * @param array<array-key,mixed> $input
     * @return array{0:array<string,string>,1:list<array<string,mixed>>} [查询参数, 给 ProductModel 的条件]
     */
    public static function specFilters(array $input): array
    {
        $found = [];
        foreach ($input as $key => $raw) {
            if (preg_match(self::SPEC_KEY, (string) $key, $m) === 1) $found[$m[1]] = $raw;
        }
        if ($found === []) return [[], []];
        $defs = ProductSpecDefs::filterable();
        ksort($found, SORT_STRING);
        $query = [];
        $filters = [];
        foreach ($found as $code => $raw) {
            $def = $defs[$code] ?? null;
            if ($def === null || count($query) >= self::MAX_SPEC_PARAMS) continue;
            $type = (string) $def['value_type'];
            if ($type === 'option' || $type === 'bool') {
                $keys = self::specOptions($raw, $type === 'bool' ? ['0', '1'] : ProductSpecDefs::optionCodes($def));
                if ($keys === null) continue;
                $query['spec_' . $code] = implode(',', $keys);
                $filters[] = ['code' => $code, 'def_id' => (int) $def['id'], 'type' => $type, 'keys' => $keys];
                continue;
            }
            $range = self::specRange($raw);
            if ($range === null) continue;
            $query['spec_' . $code] = ($range[0] ?? '') . '~' . ($range[1] ?? '');
            $filters[] = ['code' => $code, 'def_id' => (int) $def['id'], 'type' => $type, 'min' => $range[0], 'max' => $range[1]];
        }
        return [$query, $filters];
    }

    /**
     * 筛选查询参数按规范顺序排列：keyword、brand、tag、pmin、pmax、spec_*（按代码）、sort，其余在后。
     * 面板里切换一个选项时用它，切换出来的链接与分页、规范网址一字不差。
     * @param array<string,string> $query
     * @return array<string,string>
     */
    public static function orderQuery(array $query): array
    {
        $out = [];
        foreach (['keyword', 'brand', 'tag', 'pmin', 'pmax'] as $key) {
            if (isset($query[$key])) $out[$key] = $query[$key];
        }
        $spec = array_filter($query, static fn (string $key): bool => preg_match(self::SPEC_KEY, $key) === 1, ARRAY_FILTER_USE_KEY);
        ksort($spec, SORT_STRING);
        $tail = array_intersect_key($query, ['sort' => 1]) + array_intersect_key($query, ['page' => 1]);
        return $out + $spec + $tail + $query;
    }

    /**
     * 请求里写的 spec_* 是不是规范写法（顺序、排序、去重、数值写法都一致，没有无效项）。
     * 不是的话目录页 302 到规范网址，地址栏里的筛选链接总是同一个。
     *
     * @param array<array-key,mixed> $input 原始 GET
     * @param array<array-key,mixed> $normalized
     */
    public static function specIsCanonical(array $input, array $normalized): bool
    {
        $raw = [];
        foreach ($input as $key => $value) {
            if (preg_match(self::SPEC_KEY, (string) $key) !== 1) continue;
            if (!is_scalar($value)) return false;
            $raw[(string) $key] = (string) $value;
        }
        return $raw === (array) ($normalized['spec'] ?? []);
    }

    /**
     * 不带任何筛选的目录第 1 页（结构化参数筛选页的 canonical，设计 D5）。只留路由本身的身份：分类、登记的标签页。
     * @param array<string,mixed> $channel
     * @param array<string,mixed>|null $category
     * @param array<array-key,mixed> $normalized
     */
    public static function unfilteredUrl(array $channel, ?array $category, array $normalized): string
    {
        $base = ['cat' => (string) ($normalized['cat'] ?? '')];
        $tagIds = (array) ($normalized['tag_ids'] ?? []);
        if ($category === null && count($tagIds) === 1 && !isDynamicUrlMode()
            && productRouteModel()->pathFor('product_tag', (int) $tagIds[0]) !== '') {
            $base['tag'] = (string) (int) $tagIds[0];
            $base['tag_ids'] = [(int) $tagIds[0]];
        }
        return self::pageUrl($channel, $category, 1, $base);
    }

    /**
     * @param list<string> $allowed
     * @return list<string>|null
     */
    private static function specOptions(mixed $raw, array $allowed): ?array
    {
        if (!is_scalar($raw)) return null;
        $keys = [];
        foreach (explode(',', trim((string) $raw)) as $part) {
            $part = trim($part);
            if ($part !== '' && in_array($part, $allowed, true)) $keys[$part] = $part;
        }
        if ($keys === [] || count($keys) > self::MAX_SPEC_OPTIONS) return null;
        $keys = array_values($keys);
        sort($keys, SORT_STRING);
        return $keys;
    }

    /** @return array{0:?string,1:?string}|null 规范化的 [最小, 最大]，至少一侧有值且最小 ≤ 最大 */
    private static function specRange(mixed $raw): ?array
    {
        if (is_array($raw)) {
            $min = $raw['min'] ?? '';
            $max = $raw['max'] ?? '';
            if (!is_scalar($min) || !is_scalar($max) || array_diff(array_keys($raw), ['min', 'max']) !== []) return null;
            $raw = trim((string) $min) . '~' . trim((string) $max);
        }
        if (!is_scalar($raw)) return null;
        $text = str_replace(' ', '', (string) $raw);
        if (preg_match('/^(' . self::SPEC_NUMBER . ')?~(' . self::SPEC_NUMBER . ')?$/D', $text, $m) !== 1) return null;
        $min = ($m[1] ?? '') !== '' ? ProductSpecValues::canonicalNumber($m[1]) : null;
        $max = ($m[2] ?? '') !== '' ? ProductSpecValues::canonicalNumber($m[2]) : null;
        if ($min === null && $max === null) return null;
        if ($min !== null && $max !== null && (float) $min > (float) $max) return null;
        return [$min, $max];
    }

    /** @return list<int>|null */
    private static function ids(mixed $value): ?array
    {
        if (!is_scalar($value)) return null;
        $raw = trim((string) $value);
        if ($raw === '') return [];
        if (preg_match('/^[0-9]+(?:,[0-9]+)*$/D', $raw) !== 1) return null;
        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $id = (int) $part;
            if ($id < 1 || $id > 2147483647) return null;
            $ids[$id] = $id;
            if (count($ids) > self::MAX_IDS) return null;
        }
        ksort($ids, SORT_NUMERIC);
        return array_values($ids);
    }

    private static function positivePage(mixed $value): ?int
    {
        if (!is_scalar($value) || preg_match('/^[0-9]{1,5}$/D', trim((string) $value)) !== 1) return null;
        $page = (int) $value;
        return $page >= 1 && $page <= self::MAX_PAGE ? $page : null;
    }

    private static function keyword(mixed $value): ?string
    {
        if (!is_scalar($value)) return null;
        $keyword = trim((string) $value);
        if (!mb_check_encoding($keyword, 'UTF-8')) return null;
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $keyword) === 1) return null;
        return mb_strlen($keyword) <= 100 ? $keyword : null;
    }

    private static function slug(mixed $value): ?string
    {
        if (!is_scalar($value)) return null;
        $slug = trim((string) $value);
        if ($slug === '') return '';
        return preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $slug) === 1 ? $slug : null;
    }

    private static function sort(mixed $value): ?string
    {
        if (!is_scalar($value)) return null;
        $sort = trim((string) $value);
        if ($sort === '') return 'default';
        return in_array($sort, self::SORTS, true) ? $sort : null;
    }

    private static function price(mixed $value): ?string
    {
        if (!is_scalar($value)) return null;
        $price = trim((string) $value);
        if ($price === '') return '';
        if (preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,4})?$/D', $price) !== 1) return null;
        [$whole, $fraction] = array_pad(explode('.', $price, 2), 2, '');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = rtrim($fraction, '0');
        return $fraction === '' ? $whole : $whole . '.' . $fraction;
    }
}
