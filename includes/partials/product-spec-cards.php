<?php
/**
 * 产品卡片的参数标签（2.3.4）：经典目录卡片与 Blox 产品目录卡片共用。
 * 数据来自 ProductSpecValues::withCardLabels()（已发布的值，最多 3 个，已按语言格式化）；没有标签时返回空串。
 * 调用方：require_once 本文件后 echo renderProductSpecCards($item['spec_cards'] ?? [])。
 */

declare(strict_types=1);

if (!function_exists('renderProductSpecCards')) {
    /** @param mixed $cards list<array{code:string,label:string,value:string}> */
    function renderProductSpecCards(mixed $cards, string $extraClass = ''): string
    {
        if (!is_array($cards) || $cards === []) {
            return '';
        }
        $html = '<ul class="yk-spec-cards mt-2 flex flex-wrap gap-1' . ($extraClass !== '' ? ' ' . e($extraClass) : '') . '">';
        foreach ($cards as $card) {
            if (!is_array($card)) continue;
            $html .= "\n    " . '<li class="text-xs bg-gray-100 text-gray-600 rounded px-2 py-0.5" data-spec="' . e((string) ($card['code'] ?? '')) . '">'
                . '<span class="text-gray-400">' . e((string) ($card['label'] ?? '')) . '</span> ' . e((string) ($card['value'] ?? '')) . '</li>';
        }
        return $html . "\n</ul>\n";
    }
}
