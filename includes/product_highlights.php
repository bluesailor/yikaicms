<?php
/**
 * 产品详情首屏要点（2.4.0 路线图 4.5 第 6 项）：关键参数（读 2.3.4 的结构化参数）、最小起订量、价格区间。
 * 原生详情页与 Blox「关键参数与起订量」元素共用这一份输出。
 *
 *   - 关键参数从已显示的结构化参数行里取（只含启用的定义与有值的参数，见 ProductSpecValues::displayRows）：
 *     勾了「卡片显示」的定义排前面，其余按参数排序；数量由产品设置 product_key_specs 定（4–8，默认 6，0 = 不显示）。
 *     旧的文字规格不进首屏（没有定义就没有可靠的名称与顺序）；完整参数表不变。
 *   - 起订量、价格区间是可选的产品元数据（ProductOffer）；没填的不出；价格区间只在「显示产品价格」打开时出现。
 *   - 什么都没有时输出 ''：页面与升级前逐字节相同。
 */
declare(strict_types=1);

require_once __DIR__ . '/ProductOffer.php';

const PRODUCT_KEY_SPECS_DEFAULT = 6;
const PRODUCT_KEY_SPECS_MIN = 4;
const PRODUCT_KEY_SPECS_MAX = 8;

/** 首屏关键参数个数：0 = 不显示；其余落在 4–8；没有设置行（升级上来的站）= 6 */
function productKeySpecLimit(): int
{
    $raw = trim((string) config('product_key_specs', (string) PRODUCT_KEY_SPECS_DEFAULT));
    if ($raw === '0') return 0;
    if (preg_match('/^\d{1,2}$/D', $raw) !== 1) return PRODUCT_KEY_SPECS_DEFAULT;
    return max(PRODUCT_KEY_SPECS_MIN, min(PRODUCT_KEY_SPECS_MAX, (int) $raw));
}

/**
 * 关键参数行：卡片参数在前（各自保持参数排序），截到 $limit 个。
 *
 * @param list<array<string,mixed>> $specRows 已格式化的结构化参数行（code / label / value）
 * @return list<array{code:string,label:string,value:string}>
 */
function productKeySpecRows(array $specRows, int $limit): array
{
    if ($limit <= 0 || $specRows === []) return [];
    $cardCodes = [];
    try {
        foreach (ProductSpecDefs::cardDefs() as $def) $cardCodes[(string) $def['code']] = true;
    } catch (\Throwable) {
        $cardCodes = [];
    }
    $first = [];
    $rest = [];
    foreach ($specRows as $row) {
        if (!is_array($row)) continue;
        $label = trim((string) ($row['label'] ?? ''));
        $value = trim((string) ($row['value'] ?? ''));
        if ($label === '' || $value === '') continue;   // 缺值不出；「0」是值，照常显示
        $item = ['code' => (string) ($row['code'] ?? ''), 'label' => $label, 'value' => $value];
        if (isset($cardCodes[$item['code']])) $first[] = $item; else $rest[] = $item;
    }
    return array_slice(array_merge($first, $rest), 0, $limit);
}

/**
 * 首屏要点的 HTML。$offer 为 ProductOffer 的三项；$includePriceRange = 价格区间是否由这里输出（还要「显示产品价格」打开）。
 *
 * @param list<array<string,mixed>> $specRows
 * @param array<string,string> $offer
 */
function renderProductHighlights(array $specRows, array $offer, bool $includePriceRange = true, string $extraClass = ''): string
{
    $keyRows = productKeySpecRows($specRows, productKeySpecLimit());
    $moq = ProductOffer::moqText($offer);
    $priceRange = $includePriceRange && config('show_price', '0') === '1' ? trim((string) ($offer['price_range'] ?? '')) : '';
    if ($keyRows === [] && $moq === '' && $priceRange === '') return '';

    $html = productHighlightsStyles() . '<div class="yk-product-highlights mb-6' . ($extraClass !== '' ? ' ' . e($extraClass) : '') . '" data-yk-product-highlights>';
    if ($priceRange !== '' || $moq !== '') {
        $html .= '<dl class="yk-product-offer flex flex-wrap gap-x-6 gap-y-1 text-sm mb-3">';
        if ($priceRange !== '') {
            $html .= '<div class="flex gap-2" data-yk-price-range><dt class="text-gray-500">' . e(__('product_price_range')) . '</dt>'
                . '<dd class="text-dark font-medium yk-key-specs__value">' . e($priceRange) . '</dd></div>';
        }
        if ($moq !== '') {
            $html .= '<div class="flex gap-2" data-yk-moq><dt class="text-gray-500">' . e(__('product_moq')) . '</dt>'
                . '<dd class="text-dark font-medium">' . e($moq) . '</dd></div>';
        }
        $html .= '</dl>';
    }
    if ($keyRows !== []) {
        $html .= '<dl class="yk-key-specs" aria-label="' . e(__('product_key_specs')) . '">';
        foreach ($keyRows as $row) {
            $html .= '<div class="yk-key-specs__row flex justify-between gap-3 py-2 text-sm" data-spec="' . e($row['code']) . '">'
                . '<dt class="text-gray-500 shrink-0">' . e($row['label']) . '</dt>'
                . '<dd class="text-dark font-medium text-right yk-key-specs__value">' . e($row['value']) . '</dd></div>';
        }
        $html .= '</dl>';
    }
    return $html . '</div>';
}

/** 一页只输出一次的样式（站点的 Tailwind 是预编译的，网格与分隔线不依赖它有没有编进对应的工具类） */
function productHighlightsStyles(): string
{
    static $done = false;
    if ($done) return '';
    $done = true;
    return '<style>.yk-key-specs{display:grid;grid-template-columns:1fr;column-gap:1.5rem;margin:0;border-top:1px solid #e5e7eb}'
        . '.yk-key-specs__row{border-bottom:1px solid #e5e7eb;margin:0}'
        . '.yk-product-highlights dl{margin-top:0}.yk-product-highlights dt,.yk-product-highlights dd{margin:0;padding:0;font-weight:inherit}'
        . '.yk-product-highlights dd{font-weight:500}'
        . '.yk-key-specs__value{overflow-wrap:anywhere;min-width:0}'
        . '@media (min-width:640px){.yk-key-specs{grid-template-columns:repeat(2,minmax(0,1fr))}}</style>';
}
