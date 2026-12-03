<?php
/**
 * 产品多条件筛选面板（对标 PbootCMS 多条件筛选）。
 *
 * 由 views/list/sidebar.php 在产品类型左侧栏 require。用「切换链接」实现，
 * 选中即改 URL 查询串（?brand= ?tag= ?pmin= ?pmax= ?spec_<代码>=），无需 JS、天然可缓存/可分享。
 * 组间 AND、组内 OR（标签按 group_name 分组；结构化参数每个参数一组）。
 *
 * 作用域变量（来自 ProductController → list.php）：
 *   $channel, $productCategory,
 *   $facetBrands, $facetTagGroups, $facetPrice, $facetSpecs,
 *   $selBrandIds, $selTagIds, $filterPriceMin, $filterPriceMax, $filterActive
 * 可选：
 *   $productFilterMode  'sidebar'（默认：宽屏在侧栏，窄屏收进抽屉）/ 'drawer'（顶栏布局：任何宽度都是抽屉）
 *   $productFilterPart  'panel'（默认）/ 'button'（只输出打开抽屉的「筛选」按钮）；同一作用域里先后引入两次时调用方每次都设
 * 抽屉由 assets/js/product-catalog-filter.js 接管；没有脚本时面板照常显示在原位。
 */

$facetBrands    = $facetBrands    ?? [];
$facetTagGroups = $facetTagGroups ?? [];
$facetPrice     = $facetPrice     ?? ['min' => 0, 'max' => 0];
$facetSpecs     = $facetSpecs     ?? [];
$selBrandIds    = $selBrandIds    ?? [];
$selTagIds      = $selTagIds      ?? [];
$pfMode         = ($productFilterMode ?? 'sidebar') === 'drawer' ? 'drawer' : 'sidebar';
$pfPart         = ($productFilterPart ?? 'panel') === 'button' ? 'button' : 'panel';

// 无任何可筛项则不渲染
if (empty($facetBrands) && empty($facetTagGroups) && empty($facetSpecs)) {
    return;
}

// 控制器、分页、缓存键与 AJAX 共用同一份规范化参数；不回抄未知 GET 键。
$catalogQuery = $catalogQuery ?? ProductCatalogRequest::normalize($_GET);

if ($pfPart === 'button') {
    $pfActive = count($selBrandIds) + count($selTagIds) + count((array) ($catalogQuery['spec'] ?? []))
        + ((string) ($filterPriceMin ?? '') !== '' || (string) ($filterPriceMax ?? '') !== '' ? 1 : 0);
    ?>
<button type="button" hidden data-catalog-drawer-open data-mode="<?php echo e($pfMode); ?>" aria-controls="yk-catalog-filters" aria-expanded="false"
        class="mb-4 items-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm text-gray-700 hover:border-primary hover:text-primary">
    <i class="ti ti-adjustments-horizontal text-base" aria-hidden="true"></i>
    <span><?php echo e(__('filter_title')); ?></span>
    <?php if ($pfActive > 0): ?><span class="rounded-full bg-primary px-2 text-xs text-white"><?php echo $pfActive; ?></span><?php endif; ?>
</button>
    <?php
    return;
}

// 第 1 页基础路径（切换筛选时始终回到第 1 页）
$fbase = !empty($productCategory) ? productCategoryUrl($productCategory) : channelUrl($channel);

$curFilters = ProductCatalogRequest::filterQuery($catalogQuery);
$fbaseParts = parse_url($fbase);
$fbaseQuery = [];
parse_str((string) ($fbaseParts['query'] ?? ''), $fbaseQuery);
$fbaseAction = (string) ($fbaseParts['path'] ?? $fbase);
$fbaseRoute = ProductCatalogRequest::routeQuery($fbaseQuery);
// RFC 3986：数值区间的「~」原样出现在链接里，与分页、规范网址写法一致
$buildUrl = static function (array $params) use ($fbase): string {
    return $params ? $fbase . (str_contains($fbase, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : $fbase;
};
// 在逗号列表参数里切换一个 id（选中↔取消），返回目标 URL
$toggleUrl = static function (string $param, int $id) use ($curFilters, $buildUrl): string {
    $ids = array_filter(array_map('intval', explode(',', (string) ($curFilters[$param] ?? ''))));
    $ids = in_array($id, $ids, true) ? array_diff($ids, [$id]) : array_merge($ids, [$id]);
    $p = $curFilters;
    if ($ids) {
        $p[$param] = implode(',', $ids);
    } else {
        unset($p[$param]);
    }
    return $buildUrl($p);
};
// 结构化参数的选项（选中↔取消）：选项按代码排序、参数按代码排序——与规范网址一字不差
$specToggleUrl = static function (string $param, string $option) use ($curFilters, $buildUrl): string {
    $values = (string) ($curFilters[$param] ?? '') !== '' ? explode(',', (string) $curFilters[$param]) : [];
    $values = in_array($option, $values, true) ? array_values(array_diff($values, [$option])) : array_merge($values, [$option]);
    sort($values, SORT_STRING);
    $p = $curFilters;
    unset($p[$param]);
    if ($values) $p[$param] = implode(',', $values);
    return $buildUrl(ProductCatalogRequest::orderQuery($p));
};
// 清空全部筛选（保留搜索词/排序）
$clearParams = array_intersect_key($curFilters, ['keyword' => 1, 'sort' => 1]);
$chipClass = static fn (bool $on): string => 'inline-flex items-center px-3 py-1 rounded-full text-sm border transition '
    . ($on ? 'bg-primary text-white border-primary' : 'bg-white text-gray-600 border-gray-200 hover:border-primary hover:text-primary');
?>
<div class="bg-white rounded-lg shadow overflow-hidden" id="yk-catalog-filters" data-catalog-facets data-catalog-filter-panel data-mode="<?php echo e($pfMode); ?>"
     role="region" aria-label="<?php echo e(__('filter_title')); ?>">
    <div class="flex items-center justify-between bg-white text-gray-900 px-4 py-4 text-lg font-semibold border-b border-gray-200">
        <span><?php echo __('filter_title'); ?></span>
        <span class="flex items-center gap-3">
            <?php if (!empty($filterActive)): ?>
            <a href="<?php echo e($buildUrl($clearParams)); ?>" class="text-sm font-normal text-primary hover:underline">
                <?php echo __('filter_clear'); ?>
            </a>
            <?php endif; ?>
            <button type="button" hidden data-catalog-drawer-close class="items-center p-1 text-gray-500 hover:text-primary" aria-label="<?php echo e(__('close')); ?>">
                <i class="ti ti-x text-lg" aria-hidden="true"></i>
            </button>
        </span>
    </div>

    <div class="divide-y">
        <?php // ---- 标签组（材质/颜色/规格…）---- ?>
        <?php foreach ($facetTagGroups as $groupName => $tags): ?>
        <div class="px-4 py-3">
            <div class="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-2"><?php echo e($groupName); ?></div>
            <div class="flex flex-wrap gap-2">
                <?php foreach ($tags as $t): $on = in_array((int) $t['id'], $selTagIds, true); ?>
                <a href="<?php echo e($toggleUrl('tag', (int) $t['id'])); ?>"
                   class="<?php echo $chipClass($on); ?>">
                    <?php echo e($t['name']); ?><span class="ml-1 opacity-60">(<?php echo (int) $t['cnt']; ?>)</span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>

        <?php // ---- 结构化参数（2.3.4）：选项 / 是否为切换链接，数值 / 范围为最小–最大 ---- ?>
        <?php foreach ($facetSpecs as $spec): ?>
        <div class="px-4 py-3" data-catalog-spec="<?php echo e((string) $spec['code']); ?>">
            <div class="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-2" id="yk-spec-<?php echo e((string) $spec['code']); ?>">
                <?php echo e((string) $spec['label']); ?><?php if (!isset($spec['options']) && (string) $spec['unit'] !== ''): ?> <span style="text-transform:none">(<?php echo e((string) $spec['unit']); ?>)</span><?php endif; ?>
            </div>
            <?php if (isset($spec['options'])): ?>
            <div class="flex flex-wrap gap-2">
                <?php foreach ($spec['options'] as $opt): ?>
                <a href="<?php echo e($specToggleUrl((string) $spec['param'], (string) $opt['code'])); ?>" data-spec-option="<?php echo e((string) $opt['code']); ?>"
                   class="<?php echo $chipClass((bool) $opt['on']); ?>"<?php echo $opt['on'] ? ' aria-current="true"' : ''; ?>>
                    <?php echo e((string) $opt['label']); ?><span class="ml-1 opacity-60">(<?php echo (int) $opt['cnt']; ?>)</span>
                </a>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <form method="get" action="<?php echo e($fbaseAction); ?>" class="flex items-center gap-1.5" aria-labelledby="yk-spec-<?php echo e((string) $spec['code']); ?>">
                <?php foreach (array_diff_key(array_merge($fbaseRoute, $curFilters), [(string) $spec['param'] => 1]) as $hk => $hv): ?>
                <input type="hidden" name="<?php echo e($hk); ?>" value="<?php echo e($hv); ?>">
                <?php endforeach; ?>
                <input type="number" name="<?php echo e((string) $spec['param']); ?>[min]" value="<?php echo e((string) $spec['min']); ?>" step="any"
                       aria-label="<?php echo e(__('catalog_spec_min', ['name' => (string) $spec['label']])); ?>"
                       placeholder="<?php echo e((string) $spec['lo']); ?>"
                       class="w-full min-w-0 border rounded px-2 py-1 text-sm focus:outline-none focus:ring-1 focus:ring-primary">
                <span class="text-gray-400">-</span>
                <input type="number" name="<?php echo e((string) $spec['param']); ?>[max]" value="<?php echo e((string) $spec['max']); ?>" step="any"
                       aria-label="<?php echo e(__('catalog_spec_max', ['name' => (string) $spec['label']])); ?>"
                       placeholder="<?php echo e((string) $spec['hi']); ?>"
                       class="w-full min-w-0 border rounded px-2 py-1 text-sm focus:outline-none focus:ring-1 focus:ring-primary">
                <button type="submit" class="shrink-0 bg-primary text-white text-sm px-3 py-1 rounded hover:bg-secondary transition">
                    <?php echo __('filter_go'); ?>
                </button>
            </form>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>

        <?php // ---- 品牌 ---- ?>
        <?php if (!empty($facetBrands)): ?>
        <div class="px-4 py-3">
            <div class="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-2"><?php echo __('filter_brand'); ?></div>
            <div class="flex flex-wrap gap-2">
                <?php foreach ($facetBrands as $b): $on = in_array((int) $b['id'], $selBrandIds, true); ?>
                <a href="<?php echo e($toggleUrl('brand', (int) $b['id'])); ?>"
                   class="<?php echo $chipClass($on); ?>">
                    <?php echo e($b['name']); ?><span class="ml-1 opacity-60">(<?php echo (int) $b['cnt']; ?>)</span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php // ---- 价格区间 ---- ?>
        <?php if (($facetPrice['max'] ?? 0) > 0): ?>
        <div class="px-4 py-3">
            <div class="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-2"><?php echo __('filter_price'); ?></div>
            <form method="get" action="<?php echo e($fbaseAction); ?>" class="flex items-center gap-1.5">
                <?php foreach (array_diff_key(array_merge($fbaseRoute, $curFilters), ['pmin' => 1, 'pmax' => 1]) as $hk => $hv): ?>
                <input type="hidden" name="<?php echo e($hk); ?>" value="<?php echo e($hv); ?>">
                <?php endforeach; ?>
                <input type="number" name="pmin" value="<?php echo e($filterPriceMin ?? ''); ?>" min="0" step="any"
                       aria-label="<?php echo e(__('catalog_price_min')); ?>"
                       placeholder="<?php echo (int) floor($facetPrice['min']); ?>"
                       class="w-full min-w-0 border rounded px-2 py-1 text-sm focus:outline-none focus:ring-1 focus:ring-primary">
                <span class="text-gray-400">-</span>
                <input type="number" name="pmax" value="<?php echo e($filterPriceMax ?? ''); ?>" min="0" step="any"
                       aria-label="<?php echo e(__('catalog_price_max')); ?>"
                       placeholder="<?php echo (int) ceil($facetPrice['max']); ?>"
                       class="w-full min-w-0 border rounded px-2 py-1 text-sm focus:outline-none focus:ring-1 focus:ring-primary">
                <button type="submit" class="shrink-0 bg-primary text-white text-sm px-3 py-1 rounded hover:bg-secondary transition">
                    <?php echo __('filter_go'); ?>
                </button>
            </form>
        </div>
        <?php endif; ?>
    </div>
</div>
