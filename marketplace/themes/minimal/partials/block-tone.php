<?php

declare(strict_types=1);

/**
 * Extra section class for a home block whose background is dark: the block's own colour or photo, or the one of the
 * builder section around it. Presentation only; nothing is written back to the document.
 */
function minimalBlockTone(array $block): string
{
    if (!empty($block['text_light'])) return ' minimal-on-dark';
    foreach (array_merge([$block], array_values((array) ($block['_blox_parent_backgrounds'] ?? []))) as $source) {
        if (!is_array($source)) continue;
        $color = AbstractElement::cssColor($source['bg_color'] ?? null) ?? '';
        $image = AbstractElement::cssImageUrl($source['bg_image'] ?? null) ?? '';
        if ($color === '' && $image === '') continue;
        return PageHeroStyleResolver::textTone(['background_color' => $color ?: '#ffffff'], $image) === 'light' ? ' minimal-on-dark' : '';
    }
    return '';
}
