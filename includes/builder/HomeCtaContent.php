<?php

declare(strict_types=1);

/**
 * 首页「行动号召」普通元素（cta）的按语言文案：标题、副文、按钮文字按语言存，
 * 按钮地址、背景、遮罩、动画各语言共用。机制见 HomeItemListLocalization。
 *
 * 开启「跟随首页 CTA 设置」时渲染取首页设置里当前语言的文字（CtaElement::render），存的文字不参与显示。
 * 这个开关决定的是「这种语言显示哪份文字」，所以也按语言存：在英文里改快捷面板的文字会关掉跟随
 * （yikay-cta-quick.js），只关英文的；中文仍跟随首页设置。
 */
final class HomeCtaContent extends HomeItemListLocalization
{
    public const KEY = '_home_cta_i18n';
    public const EDIT_KEY = '_home_cta_edit';

    protected static function bindingKey(): string
    {
        return self::KEY;
    }

    protected static function editKey(): string
    {
        return self::EDIT_KEY;
    }

    protected static function elementType(): string
    {
        return 'cta';
    }

    protected static function settingsFields(): array
    {
        return [];
    }

    protected static function dataFields(): array
    {
        return ['title', 'text', 'btn_text'];
    }

    protected static function languageFlags(): array
    {
        return ['use_home_text'];
    }
}
