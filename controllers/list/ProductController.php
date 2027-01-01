<?php
/**
 * Yikai CMS — list.php controller for `type=product` channels.
 *
 * Carved from list.php's most complex inline branch (≈30 lines). Adds:
 *   - resolves productCategoryId from channel parent_id and ?cat= slug
 *   - validates ?sort= against ProductModel::SORT_MAP whitelist
 *   - exposes enabledSorts so the view can render the sort dropdown
 */

declare(strict_types=1);

require_once __DIR__ . '/ListController.php';
require_once dirname(__DIR__, 2) . '/includes/ProductCatalogRequest.php';
require_once dirname(__DIR__, 2) . '/includes/ProductFacetCache.php';

final class ProductController extends ListController
{
    public function prepare(array $channel, array $request): array
    {
        $channelId = (int) ($channel['id'] ?? $request['channelId']);
        // 原始 GET 最后合并，结构化/越界值会由规范化器拒绝，不能被上游 string cast 成 "Array"。
        $catalogQuery = ProductCatalogRequest::normalize(array_merge($request, $_GET));
        $page      = $catalogQuery['page'];
        $perPage   = (int) $request['perPage'];
        $offset    = ($page - 1) * $perPage;
        $keyword   = $catalogQuery['keyword'];
        $catSlug   = $catalogQuery['cat'];

        // Top-level product channel → list all products.
        // Sub-channel → use that channel's id as the product category id.
        $productCategoryId = ((int) ($channel['parent_id'] ?? 0) === 0) ? 0 : $channelId;

        // ?cat=<slug> overrides the channel-derived category.
        $productCategory = adminDraftPreviewRow('product_categories');
        if ($productCategory) $productCategoryId = (int) $productCategory['id'];
        if (!empty($GLOBALS['yk_custom_product_category_id'])) {
            $productCategory = getProductCategory((int) $GLOBALS['yk_custom_product_category_id']);   // 只取已启用的
            if ($productCategory) $productCategoryId = (int) $productCategory['id'];
        }
        // 未启用的分类对访客不存在（2.3.0）：此前按别名（?cat= / 分类页地址）仍能打开停用分类的页面，
        // 与导航、分类树、登记网址（都只取 status = 1）以及后台显示的「草稿」不一致。后台预览不受影响。
        $enabled = static fn (?array $category): ?array => $category !== null && (int) ($category['status'] ?? 1) === 1 ? $category : null;
        if ($catSlug !== '' && $productCategory === null) {
            // 没有别名的分类，链接里带的是 id（productCategoryUrl）
            $productCategory = $enabled(getProductCategoryBySlug($catSlug))
                ?? (ctype_digit($catSlug) ? getProductCategory((int) $catSlug) : null);
            if ($productCategory) {
                $productCategoryId = (int) $productCategory['id'];
                redirectToRegisteredUrl('category', $productCategoryId);   // 旧地址 301 到登记网址
            } else {
                // 「子栏目即分类」的迁移站：别名是产品型子栏目的，产品按栏目 id 归类（ProductModel::categoryTreeIds）
                $categoryChannel = getChannelBySlug($catSlug, true);
                if ($categoryChannel !== null && ($categoryChannel['type'] ?? '') === 'product' && (int) ($categoryChannel['status'] ?? 1) === 1) {
                    $productCategoryId = (int) ($categoryChannel['parent_id'] ?? 0) === 0 ? 0 : (int) $categoryChannel['id'];
                } else {
                    // 2.4.3：没有这个分类就是 404。此前照样列出全部产品并返回 200，搜索引擎会收录无数个重复页
                    return ['notFound' => true];
                }
            }
        }

        // 2.3.4：spec_* 不是规范写法（顺序、写法、无效项、不带脚本的 [min]/[max] 表单）时 302 到规范网址，
        // 同样的筛选在地址栏、分享链接、分页与缓存键里都是同一个网址。后台预览与命令行不跳。
        if (!ProductCatalogRequest::specIsCanonical($_GET, $catalogQuery) && PHP_SAPI !== 'cli' && !headers_sent()
            && adminDraftPreviewQuery() === [] && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            header('Cache-Control: no-store');
            header('Location: ' . ProductCatalogRequest::pageUrl($channel, $productCategory, $page, $catalogQuery), true, 302);
            exit;
        }
        // 参数代码与选项代码不分语言：切换语言时把结构化参数筛选（和排序）带到另一种语言的目录页
        if ($catalogQuery['spec'] !== [] && class_exists('LocalizedUrl')) {
            LocalizedUrl::carryQuery(ProductCatalogRequest::filterQuery(['spec' => $catalogQuery['spec'], 'sort' => $catalogQuery['sort']]));
        }

        // 2.1：产品分类页按分类的翻译组给 hreflang / 语言切换（覆盖 list.php 登记的栏目）。
        // 与列表栏目一样不做跳转：分类不是本语言时不登记，仍按路径
        if ($productCategory !== null && class_exists('LocalizedUrl')
            && in_array((string) ($productCategory['lang'] ?? ''), ['', siteLang()], true)) {
            LocalizedUrl::enter('product_category', $productCategory, isset($_GET['preview']), $page);
        }

        // Sort param — validated against the ProductModel whitelist so a
        // crafted query string can't sneak unsupported SQL through.
        $currentSort = $catalogQuery['sort'] !== 'default'
            ? $catalogQuery['sort']
            : (string) config('product_default_sort', 'default');
        if (!isset(ProductModel::SORT_MAP[$currentSort])) {
            $currentSort = 'default';
        }

        $where = [];
        if ($keyword !== '') {
            $where['keyword'] = $keyword;
        }
        $where['sort'] = $currentSort;

        // 多条件筛选参数与视图、缓存键共用同一份规范化结果。
        $brandIds  = $catalogQuery['brand_ids'];
        $selTagIds = $catalogQuery['tag_ids'];
        $priceMin  = $catalogQuery['pmin'];
        $priceMax  = $catalogQuery['pmax'];

        if ($brandIds) {
            $where['brand_ids'] = $brandIds;
        }
        if ($priceMin !== '' && is_numeric($priceMin)) {
            $where['price_min'] = $priceMin;
        }
        if ($priceMax !== '' && is_numeric($priceMax)) {
            $where['price_max'] = $priceMax;
        }
        // 选中的标签按 group_name 分组（组间 AND、组内 OR）
        if ($selTagIds) {
            $ph   = implode(',', array_fill(0, count($selTagIds), '?'));
            $rows = db()->fetchAll('SELECT id, group_name FROM ' . DB_PREFIX . "product_tags WHERE id IN ({$ph})", $selTagIds);
            $byGroup = [];
            foreach ($rows as $r) {
                $byGroup[$r['group_name']][] = (int) $r['id'];
            }
            $tagGroups = array_values($byGroup);
            if ($tagGroups) {
                $where['tag_groups'] = $tagGroups;
            }
        }

        // 筛选面板数据（限当前分类，避免出现零结果的筛选项）
        // 统计不随已选条件变化，同一分类、同一语言的结果跨请求复用（2.4.3）
        $specDefs       = ProductSpecDefs::filterable();
        $facets         = ProductFacetCache::get($productCategoryId, $specDefs);
        $facetBrands    = $facets['brands'];
        $facetTagGroups = $facets['tags'];
        $facetPrice     = $facets['price'];
        $filterActive   = (bool) ($brandIds || $selTagIds || $priceMin !== '' || $priceMax !== '' || $catalogQuery['spec'] !== []);
        // 2.3.4 结构化参数（设计 §7）：参数之间 AND、参数内 OR；面板数据按当前分类与语言统计
        if ($catalogQuery['spec_filters'] !== []) {
            $where['spec_filters'] = $catalogQuery['spec_filters'];
        }
        $facetSpecs = $specDefs !== [] ? self::specFacets($specDefs, $facets['specs'], $catalogQuery['spec_filters']) : [];

        // Sort options enabled in the admin settings, used by the view.
        $sortOptionsJson = (string) config('product_sort_options', '["default","newest","views"]');
        $sortCandidates = json_decode($sortOptionsJson, true);
        $sortCandidates = is_array($sortCandidates) ? $sortCandidates : ['default', 'newest', 'views'];
        $enabledSorts = array_values(array_filter($sortCandidates,
            static fn(mixed $sort): bool => is_string($sort) && isset(ProductModel::SORT_MAP[$sort])));
        if ($enabledSorts === []) {
            $enabledSorts = ['default'];
        }

        $catalogQuery['sort'] = $currentSort;

        return [
            'facetBrands'     => $facetBrands,
            'facetTagGroups'  => $facetTagGroups,
            'facetPrice'      => $facetPrice,
            'facetSpecs'      => $facetSpecs,
            'filterActive'    => $filterActive,
            'selBrandIds'     => $brandIds,
            'selTagIds'       => $selTagIds,
            'filterPriceMin'  => $priceMin,
            'filterPriceMax'  => $priceMax,
            'catalogQuery'    => $catalogQuery,
            'channel'           => $channel,
            'channelId'         => $channelId,
            'page'              => $page,
            'perPage'           => $perPage,
            'keyword'           => $keyword,
            'productCategoryId' => $productCategoryId,
            'productCategory'   => $productCategory,
            'currentSort'       => $currentSort,
            'enabledSorts'      => $enabledSorts,
            'whereConditions'   => $where,           // legacy var name preserved
            // 2.3.4：卡片参数标签（「卡片显示」的参数，最多 3 个），整页一次查询；没有卡片参数时不查库
            'contents'          => ProductSpecValues::withCardLabels(getProducts($productCategoryId, $perPage, $offset, $where)),
            'total'             => getProductsCount($productCategoryId, $where),
        ];
    }

    /**
     * 筛选面板用的结构化参数块（按定义顺序）：标签与选项名按本站内容语言取，选中的选项即使计数为 0 也显示（可取消）。
     *
     * @param array<string,array<string,mixed>> $defs
     * @param array{options:array<int,array<string,int>>,bounds:array<int,array{min:string,max:string}>} $facets
     * @param list<array<string,mixed>> $selected
     * @return list<array<string,mixed>>
     */
    private static function specFacets(array $defs, array $facets, array $selected): array
    {
        $lang = siteLang();
        $chosen = [];
        foreach ($selected as $filter) $chosen[(string) $filter['code']] = $filter;
        $blocks = [];
        foreach ($defs as $code => $def) {
            $id = (int) $def['id'];
            $type = (string) $def['value_type'];
            $pick = $chosen[$code] ?? null;
            $block = ['code' => $code, 'param' => 'spec_' . $code, 'type' => $type, 'label' => ProductSpecDefs::label($def, $lang),
                'unit' => (string) $def['unit'], 'active' => $pick !== null];
            if ($type === 'option' || $type === 'bool') {
                $counts = $facets['options'][$id] ?? [];
                $keys = (array) ($pick['keys'] ?? []);
                $choices = $type === 'bool' ? ['1' => __('yes'), '0' => __('no')] : [];
                if ($type === 'option') foreach (ProductSpecDefs::optionCodes($def) as $option) $choices[$option] = ProductSpecDefs::optionLabel($def, $option, $lang);
                $options = [];
                foreach ($choices as $option => $label) {
                    $on = in_array((string) $option, $keys, true);
                    $count = (int) ($counts[(string) $option] ?? 0);
                    if ($count > 0 || $on) $options[] = ['code' => (string) $option, 'label' => $label, 'cnt' => $count, 'on' => $on];
                }
                if ($options === []) continue;
                $block['options'] = $options;
            } else {
                $bounds = $facets['bounds'][$id] ?? null;
                if ($bounds === null && $pick === null) continue;
                $block['lo'] = $bounds['min'] ?? '';
                $block['hi'] = $bounds['max'] ?? '';
                $block['min'] = (string) ($pick['min'] ?? '');
                $block['max'] = (string) ($pick['max'] ?? '');
            }
            $blocks[] = $block;
        }
        return $blocks;
    }
}
