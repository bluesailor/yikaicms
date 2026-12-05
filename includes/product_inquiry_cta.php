<?php
/**
 * 产品询价入口（2.4.0 路线图 4.5 第 6 项第一片）：产品卡片上的「询价」按钮、产品详情页常驻询价条。
 *
 * 不新造表单：两者都指向产品详情页上已有的询价表单（锚点 PRODUCT_INQUIRY_ANCHOR）。表单照旧在产品页上
 * 签发产品 ID 与页面语言（InquiryAttribution），所以从卡片点进来提交的询盘与直接在详情页提交的完全一样。
 * 卡片链接走 productUrl()：跟着产品行自己的语言前缀，日文卡片进日文详情页。
 *
 * 开关（产品设置）：product_card_inquiry、product_inquiry_bar，没有设置行时都按开启。站点没有可用的
 * product-inquiry 表单模板时两者都不出现。电话、邮箱是可选的：联系设置里填了才在询价条上显示。
 * 输出对所有访客相同（产品页与列表页有整页缓存），不含会话相关内容。
 */

declare(strict_types=1);

const PRODUCT_INQUIRY_ANCHOR = 'product-inquiry';

/** 站点有可用的产品询价表单模板（与 renderProductInquiryFields() 同一判断）；每个请求查一次。 */
function productInquiryFormAvailable(bool $refresh = false): bool
{
    static $available = null;
    if ($available === null || $refresh) {
        try {
            $available = formTemplateModel()->findBySlug('product-inquiry') !== null;
        } catch (Throwable $error) {
            $available = false;
        }
    }
    return $available;
}

/** 卡片询价链接：本地化的产品详情页 + 询价锚点；不该出现时返回空串（非产品、开关关闭、没有询价表单）。 */
function productCardInquiryUrl(array $item, bool $isProductType): string
{
    if (!$isProductType || (int) ($item['id'] ?? 0) <= 0 || (string) config('product_card_inquiry', '1') !== '1' || !productInquiryFormAvailable()) {
        return '';
    }
    return productUrl($item) . '#' . PRODUCT_INQUIRY_ANCHOR;
}

/** 卡片底部的询价按钮（与卡片链接是兄弟元素，不嵌在 <a> 里）。可见文字短，读屏名称带上产品名。 */
function renderProductCardInquiry(array $item, string $url, string $extraClass = ''): string
{
    $title = trim((string) ($item['title'] ?? ''));
    return '<a href="' . e($url) . '" class="yk-card-inquiry' . ($extraClass !== '' ? ' ' . e($extraClass) : '') . '"'
        . ' data-yk-card-inquiry="' . (int) ($item['id'] ?? 0) . '"'
        . ' aria-label="' . e((string) __('product_card_inquiry_aria', ['title' => $title])) . '">'
        . '<svg aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
        . '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>'
        . '<span>' . e((string) __('product_card_inquiry')) . '</span></a>';
}

/** 卡片询价按钮的样式（每页只输出一次）。用站点主色变量，主题没定义时退回中性色。 */
function productCardInquiryStyles(): string
{
    static $done = false;
    if ($done) {
        return '';
    }
    $done = true;
    return '<style>'
        . '.yk-card-with-inquiry{display:flex;flex-direction:column}'
        . '.yk-card-with-inquiry>.yk-card-link{flex:1 1 auto}'
        . '.yk-card-inquiry{display:flex;align-items:center;justify-content:center;gap:.375rem;min-height:44px;margin:0 1rem 1rem;padding:.5rem .75rem;'
        . 'border:1px solid var(--color-primary,#1f2937);border-radius:.375rem;color:var(--color-primary,#1f2937);font-size:.875rem;font-weight:600;line-height:1.25;text-decoration:none;'
        . 'background:#fff;transition:background-color .15s,color .15s}'
        . '.yk-card-inquiry:hover{background:var(--color-primary,#1f2937);color:#fff}'
        . '.yk-card-inquiry:focus-visible{outline:3px solid var(--color-primary,#1f2937);outline-offset:2px}'
        . '</style>';
}

/**
 * 产品详情页常驻询价条。$formOnPage = 本页确实有询价表单（原生页或 Blox 模板里的询价元素）；没有就不出条，
 * 只在有表单时输出锚点脚本（从卡片带锚点进来时把焦点放进表单）。
 */
function renderProductInquiryBar(array $product, bool $formOnPage): string
{
    if (!$formOnPage) {
        return '';
    }
    $script = productInquiryAnchorScript();
    if ((string) config('product_inquiry_bar', '1') !== '1') {
        return $script;
    }
    $title = trim((string) ($product['title'] ?? ''));
    $model = trim((string) ($product['model'] ?? ''));
    $phone = trim((string) configRawLang('contact_phone'));
    $tel = preg_replace('/[^0-9+]/', '', $phone) ?? '';
    $email = trim((string) configRawLang('contact_email'));
    $email = filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';

    $actions = '';
    if (strlen($tel) >= 3) {
        $actions .= '<a class="yk-inquiry-bar__contact" href="tel:' . e($tel) . '" data-yk-inquiry-bar-phone'
            . ' aria-label="' . e((string) __('product_bar_call_aria', ['phone' => $phone])) . '">'
            . '<svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
            . '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.8 19.8 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.12 4.18 2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.9.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z"/></svg>'
            . '<span class="yk-inquiry-bar__contact-text">' . e($phone) . '</span></a>';
    }
    if ($email !== '') {
        $actions .= '<a class="yk-inquiry-bar__contact" href="mailto:' . e($email) . '" data-yk-inquiry-bar-email'
            . ' aria-label="' . e((string) __('product_bar_email_aria', ['email' => $email])) . '">'
            . '<svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
            . '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/></svg>'
            . '<span class="yk-inquiry-bar__contact-text">' . e($email) . '</span></a>';
    }

    return '<div class="yk-inquiry-bar" id="ykInquiryBar" role="region" aria-label="' . e((string) __('product_inquiry_bar')) . '"'
        . ' data-yk-inquiry-bar="' . (int) ($product['id'] ?? 0) . '" data-state="shown">'
        . '<div class="yk-inquiry-bar__inner">'
        . '<p class="yk-inquiry-bar__product"><span class="yk-inquiry-bar__title">' . e($title) . '</span>'
        . ($model !== '' ? '<span class="yk-inquiry-bar__model">' . e($model) . '</span>' : '') . '</p>'
        . '<div class="yk-inquiry-bar__actions">' . $actions
        . '<a class="yk-inquiry-bar__cta" href="#' . PRODUCT_INQUIRY_ANCHOR . '" data-yk-inquiry-jump>' . e((string) __('product_inquire_now')) . '</a>'
        . '</div></div></div>'
        . '<style>'
        . 'body.yk-has-inquiry-bar{padding-bottom:4.5rem}'
        . 'body.yk-has-inquiry-bar #backToTop{bottom:5.5rem!important}'
        . '.yk-inquiry-bar{position:fixed;left:0;right:0;bottom:0;z-index:900;background:#fff;border-top:1px solid #e5e7eb;box-shadow:0 -4px 16px rgba(15,23,42,.08);'
        . 'padding:.625rem 1rem calc(.625rem + env(safe-area-inset-bottom,0px));transition:transform .2s ease,visibility .2s}'
        . '.yk-inquiry-bar[data-state="hidden"]{transform:translateY(110%);visibility:hidden}'
        . '.yk-inquiry-bar__inner{max-width:80rem;margin:0 auto;display:flex;align-items:center;gap:.75rem}'
        . '.yk-inquiry-bar__product{flex:1 1 auto;min-width:0;margin:0;display:flex;flex-direction:column;line-height:1.3}'
        . '.yk-inquiry-bar__title{font-weight:700;color:#111827;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
        . '.yk-inquiry-bar__model{font-size:.75rem;color:#4b5563;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
        . '.yk-inquiry-bar__actions{display:flex;align-items:center;gap:.5rem;flex:0 0 auto}'
        . '.yk-inquiry-bar__contact,.yk-inquiry-bar__cta{display:inline-flex;align-items:center;justify-content:center;gap:.375rem;min-height:44px;min-width:44px;'
        . 'border-radius:.375rem;font-size:.875rem;font-weight:600;text-decoration:none;white-space:nowrap}'
        . '.yk-inquiry-bar__contact{padding:0 .75rem;border:1px solid #d1d5db;color:#1f2937;background:#fff}'
        . '.yk-inquiry-bar__cta{padding:0 1.25rem;background:var(--color-primary,#1f2937);color:#fff}'
        . '.yk-inquiry-bar a:focus-visible{outline:3px solid var(--color-primary,#1f2937);outline-offset:2px}'
        . '@media (max-width:767px){.yk-inquiry-bar__contact{padding:0}.yk-inquiry-bar__contact-text{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}}'
        . '@media (prefers-reduced-motion:reduce){.yk-inquiry-bar{transition:none}}'
        . '#' . PRODUCT_INQUIRY_ANCHOR . '{scroll-margin-top:6rem}'
        . '</style>'
        . '<script>(function(){var bar=document.getElementById("ykInquiryBar");var target=document.getElementById("' . PRODUCT_INQUIRY_ANCHOR . '");'
        . 'if(!bar||!target)return;document.body.classList.add("yk-has-inquiry-bar");'
        . 'function set(hidden){bar.setAttribute("data-state",hidden?"hidden":"shown");if(hidden){bar.setAttribute("aria-hidden","true");bar.inert=true;}'
        . 'else{bar.removeAttribute("aria-hidden");bar.inert=false;}}'
        . 'if("IntersectionObserver" in window){new IntersectionObserver(function(entries){set(entries[0].isIntersecting);},{threshold:0.15}).observe(target);}'
        . '})();</script>'
        . $script;
}

/** 锚点行为：点询价条按钮、或从卡片带 #product-inquiry 进来时，滚到表单并把焦点放在第一个可填字段上。 */
function productInquiryAnchorScript(): string
{
    return '<script>(function(){var id="' . PRODUCT_INQUIRY_ANCHOR . '";'
        . 'function field(t){return t.querySelector("input:not([type=hidden]):not([disabled]):not([tabindex=\'-1\']),textarea:not([disabled]),select:not([disabled])");}'
        . 'function go(smooth){var t=document.getElementById(id);if(!t)return false;'
        . 'var reduce=window.matchMedia&&window.matchMedia("(prefers-reduced-motion: reduce)").matches;'
        . 't.scrollIntoView({behavior:smooth&&!reduce?"smooth":"auto",block:"start"});var f=field(t)||t;f.focus({preventScroll:true});return true;}'
        . 'document.addEventListener("click",function(e){var a=e.target.closest&&e.target.closest("[data-yk-inquiry-jump]");'
        . 'if(a&&go(true)){e.preventDefault();if(history.replaceState)history.replaceState(null,"","#"+id);}});'
        // 带锚点进来：浏览器在 load 前后自己滚到锚点并把焦点给 tabindex=-1 的外框，所以等 load 之后再把焦点放进第一个字段
        . 'if(location.hash==="#"+id){if(document.readyState==="complete")go(false);else window.addEventListener("load",function(){setTimeout(function(){go(false);},0);});}'
        . '})();</script>';
}
