<?php
declare(strict_types=1);

// Site settings in the language being displayed.
$siteName = configRawLang('site_name', 'Yikai CMS');
$siteLogo = SiteAsset::availableUrl((string) configRawLang('site_logo', ''));
$siteLogoAlt = (string) (configRawLang('site_logo_alt', '') ?: $siteName);
$siteKeywords = configJsonLang('site_keywords') ?: config('site_keywords', '');
$siteDescription = configJsonLang('site_description') ?: config('site_description', '');
$siteLogoMaxHeight = max(32, min(64, (int) (config('site_logo_max_height', '48') ?: 48)));
$primaryColor = config('primary_color', '#3B6CF5');

$seoTitle = configJsonLang('seo_title') ?: config('seo_title', '');
if (empty($pageTitle) && !empty($seoTitle)) {
    $fullTitle = $seoTitle;
} else {
    $fullTitle = !empty($pageTitle) ? $pageTitle . ' - ' . $siteName : $siteName;
}

// Pages may set $canonicalUrl, $ogType, $ogImage, $metaRobots and $jsonLd before requiring this file.
$siteUrl = siteBaseUrl();
$__ykCanonicalPath = trim((string) ($_SERVER['YK_CANONICAL_PATH'] ?? ''));
$canonicalUrl = $canonicalUrl ?? ($siteUrl . ($__ykCanonicalPath !== ''
    ? $__ykCanonicalPath
    : ($_SERVER['REQUEST_URI'] ?? '/')));
$ogType = $ogType ?? 'website';
// Share image: the page's own, then the site setting, then the first home banner, then the logo.
$ogImage = SiteAsset::availableUrl((string) ($ogImage ?? config('seo_og_image', '') ?: (($ykHomeShareImage ?? '') ?: $siteLogo)));
if ($ogImage && !str_starts_with($ogImage, 'http')) {
    $ogImage = $siteUrl . $ogImage;
}
$ogDescription = $pageDescription ?? $siteDescription;

$navChannels = getDefaultNavigation(isset($navChannels) && is_array($navChannels) ? $navChannels : null);
$consultChannel = getChannelBySlug('contact', true);
$consultUrl = $consultChannel ? channelUrl($consultChannel)
    : (isDynamicUrlMode() ? dynamicUrl('contact') : langPrefix() . '/contact.html');
$nativeLanguageSwitcher = config('show_lang_switcher', '0') === '1'
    ? LanguageSwitcherElement::renderForLanguages(enabledLanguages(), displayLang(),
        (string) config('site_lang', 'zh-CN'), array_keys(availableLanguages()),
        (string) ($_SERVER['REQUEST_URI'] ?? '/'), ['layout' => 'dropdown', 'tone' => 'light'])
    : '';

$currentChannelId = $currentChannelId ?? 0;
$currentSlug = $currentSlug ?? '';
// One source for "where am I": the same rules the builder navigation uses, including detail pages and nested menus.
NavCurrent::capture((int) $currentChannelId, (string) $currentSlug, !empty($isHomePage));

function getChannelUrl(array $channel): string {
    if (!empty($channel['_url'])) return $channel['_url'];
    return channelUrl($channel);
}

?>
<!DOCTYPE html>
<html lang="<?php echo getLang(); ?>"<?php echo function_exists('htmlDirAttr') ? htmlDirAttr() : ''; ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="keywords" content="<?php echo e($pageKeywords ?? $siteKeywords); ?>">
    <meta name="description" content="<?php echo e($pageDescription ?? $siteDescription); ?>">
    <?php if ($baiduVerify = config('seo_baidu_verify')): ?>
    <meta name="baidu-site-verification" content="<?php echo e($baiduVerify); ?>">
    <?php endif; ?>
    <?php if ($googleVerify = config('seo_google_verify')): ?>
    <meta name="google-site-verification" content="<?php echo e($googleVerify); ?>">
    <?php endif; ?>
    <?php if ($bingVerify = config('seo_bing_verify')): ?>
    <meta name="msvalidate.01" content="<?php echo e($bingVerify); ?>">
    <?php endif; ?>
    <title><?php echo e($fullTitle); ?></title>
    <link rel="canonical" href="<?php echo e($canonicalUrl); ?>">
    <?php if (!empty($metaRobots)): ?><meta name="robots" content="<?php echo e((string) $metaRobots); ?>"><?php endif; ?>
    <?php echo renderHreflangs(); ?>
    <?php // No icon is configured and none exists in the web root: leave the tag out. ?>
    <?php $__fav = function_exists('siteFaviconUrl') ? siteFaviconUrl() : (string) config('site_favicon', ''); ?>
    <?php if ($__fav !== ''): ?><link rel="icon" href="<?php echo e($__fav); ?>"><?php endif; ?>
    <?php /* OpenGraph */ ?>
    <meta property="og:title" content="<?php echo e($fullTitle); ?>">
    <meta property="og:description" content="<?php echo e($ogDescription); ?>">
    <meta property="og:type" content="<?php echo e($ogType); ?>">
    <meta property="og:url" content="<?php echo e($canonicalUrl); ?>">
    <meta property="og:site_name" content="<?php echo e($siteName); ?>">
    <?php if ($ogImage): ?>
    <meta property="og:image" content="<?php echo e($ogImage); ?>">
    <?php endif; ?>
    <?php /* Twitter Card */ ?>
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?php echo e($fullTitle); ?>">
    <meta name="twitter:description" content="<?php echo e($ogDescription); ?>">
    <?php if ($ogImage): ?>
    <meta name="twitter:image" content="<?php echo e($ogImage); ?>">
    <?php endif; ?>
    <?php /* JSON-LD Structured Data */ ?>
    <script type="application/ld+json">
    <?php echo json_encode(array_filter([
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        'name' => $siteName,
        'url' => $siteUrl,
        // The organisation logo is the site logo only: the share image can be a banner photo.
        'logo' => $siteLogo ? (str_starts_with($siteLogo, 'http') ? $siteLogo : $siteUrl . $siteLogo) : null,
    ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG); ?>
    </script>
    <?php if (!empty($jsonLd)): ?>
    <script type="application/ld+json">
    <?php echo json_encode($jsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG); ?>
    </script>
    <?php endif; ?>
    <link rel="stylesheet" href="<?php echo assetVer('/assets/css/tailwind.css'); ?>">
    <link rel="stylesheet" href="<?php echo assetVer('/assets/icons/site-icons.min.css'); ?>">
    <link rel="stylesheet" href="<?php echo assetVer('/assets/css/style.css'); ?>">
    <link rel="stylesheet" href="<?php echo theme_asset('css/theme.css'); ?>">
    <style>
    :root { --color-primary: <?php echo e($primaryColor); ?>; --color-secondary: <?php echo e(config('secondary_color', '#2554d4')); ?>; --yk-content-max-width:1280px; }
    .business-theme .container { max-width:var(--yk-content-max-width); }
    <?php echo ThemeSettings::css(); ?>
    .nav-transparent { background: transparent; position: absolute; top: 0; left: 0; right: 0; z-index: 50; }
    .nav-transparent a, .nav-transparent button { color: #fff; }
    .nav-transparent .nav-link:hover { color: rgba(255,255,255,0.7); }
    /* 下拉菜单始终白底 → 文字必须深色（否则白底白字看不见）；
       两条规则更具体（多一个层级）所以会覆盖上一行的 #fff */
    .nav-transparent .nav-dropdown-menu a,
    .nav-transparent .nav-submenu a { color: #4b5563; }
    .nav-transparent .nav-dropdown-menu a:hover,
    .nav-transparent .nav-submenu a:hover { color: var(--color-primary, #3B6CF5); }
    .nav-solid { background: #1e293b; position: sticky; top: 0; z-index: 50; }
    .nav-solid > div > div > nav > a,
    .nav-solid > div > div > nav > div > a { color: #d1d5db; }
    .nav-solid > div > div > nav > a:hover,
    .nav-solid > div > div > nav > div > a:hover { color: #fff; }
    /* 同理：solid 状态下也确保下拉菜单文字深色 */
    .nav-solid .nav-dropdown-menu a,
    .nav-solid .nav-submenu a { color: #4b5563; }
    .nav-solid .nav-dropdown-menu a:hover,
    .nav-solid .nav-submenu a:hover { color: var(--color-primary, #3B6CF5); }
    #siteHeader [data-yk-language-menu] a { color: #374151; }
    #siteHeader [data-yk-language-menu] a[aria-current] { color: #1f2937; }
    .hero-overlay { background: linear-gradient(to bottom, rgba(0,0,0,0.5), rgba(0,0,0,0.7)); }
    .section-dark { background: #1e293b; color: #e2e8f0; }
    .cta-gradient { background: linear-gradient(135deg, #3B6CF5, #2554d4); }
    @media (min-width: 1024px) {
        .business-download-sidebar { margin-top: 4rem; }
    }
    </style>
    <?php if (!empty($extraCss)): ?><?php echo $extraCss; ?><?php endif; ?>
    <?php echo themeDeclaredStylesheetTags((string) ($extraCss ?? '')); ?>
    <?php do_action('ik_head'); ?>
    <?php do_action('render_head'); ?>
    <?php echo config('custom_head_code', ''); ?>
</head>
<body class="yk-site-body business-theme bg-gray-50 min-h-screen flex flex-col">
    <a class="yk-skip-link" href="#main-content"><?php echo e(__('skip_to_content')); ?></a>

    <?php if (empty($GLOBALS['ykBloxPageFrame']['page_header_hidden'])): ?>
    <!-- Navigation bar -->
    <?php $ykBloxHeader = function_exists('bloxAreaHtml') ? bloxAreaHtml('header') : ''; ?>
    <?php if ($ykBloxHeader !== ''): ?>
    <?php echo $ykBloxHeader; // Blox 页眉接管；未发布时保留主题原生页眉 ?>
    <?php else: ?>
    <header id="siteHeader" class="nav-solid shadow-lg transition-all duration-300"<?php echo !empty($isHomePage) ? ' data-business-home-header' : ''; ?>>
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between gap-4 h-16 md:h-20">
                <!-- Logo -->
                <a href="<?php echo e(isDynamicUrlMode() ? dynamicUrl('home') : langPrefix() . '/'); ?>" class="flex shrink-0 items-center gap-2">
                    <?php if ($siteLogo): ?>
                    <img src="<?php echo e($siteLogo); ?>" alt="<?php echo e($siteLogoAlt); ?>" class="w-auto" style="height:<?php echo $siteLogoMaxHeight; ?>px;max-height:64px;">
                    <?php else: ?>
                    <span class="text-xl font-bold"><?php echo e($siteName); ?></span>
                    <?php endif; ?>
                </a>

                <!-- Desktop navigation -->
                <nav class="hidden xl:flex items-center gap-1 whitespace-nowrap" aria-label="<?php echo e(__('menu_label')); ?>">
                    <?php foreach ($navChannels as $navItem):
                        $hasChildren = !empty($navItem['children']);
                        $navState = NavCurrent::state($navItem);
                        $isActive = $navState !== '';
                        $navUrl = getChannelUrl($navItem);
                        $navAttrs = NavCurrent::attr($navState)
                            . (($navItem['type'] ?? '') === 'link' ? ' target="' . e(($navItem['link_target'] ?? '') ?: '_self') . '"' : '');
                    ?>
                    <?php if ($hasChildren): ?>
                    <!-- 改用 default 主题同款的 .nav-dropdown / .nav-dropdown-menu 钩子，
                         走 assets/css/style.css 里现成的纯 CSS hover 规则；
                         之前的 Tailwind `group-hover:opacity-100/visible` 没被编译进
                         tailwind.css，导致下拉永远 opacity-0 / invisible 的空白 bug。 -->
                    <div class="nav-dropdown">
                        <a href="<?php echo e($navUrl); ?>"<?php echo $navAttrs; ?> class="nav-link px-2 py-2 text-sm font-medium transition inline-flex items-center gap-1 <?php echo $isActive ? 'font-bold is-current' : ''; ?>">
                            <?php echo e($navItem['name']); ?>
                            <svg class="w-3 h-3 opacity-60" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                        </a>
                        <div class="nav-dropdown-menu">
                            <?php echo renderNavDropdownItems($navItem['children']); ?>
                        </div>
                    </div>
                    <?php else: ?>
                    <a href="<?php echo e($navUrl); ?>"<?php echo $navAttrs; ?> class="nav-link px-2 py-2 text-sm font-medium transition <?php echo $isActive ? 'font-bold is-current' : ''; ?>">
                        <?php echo e($navItem['name']); ?>
                    </a>
                    <?php endif; ?>
                    <?php endforeach; ?>

                    <!-- CTA button -->
                    <a data-testid="theme-header-consult" href="<?php echo e($consultUrl); ?>" class="business-nav-cta ml-3 bg-primary hover:bg-secondary text-white px-5 py-2 rounded-full text-sm font-medium transition">
                        <?php echo __('detail_consult'); ?>
                    </a>
                    <?php echo $nativeLanguageSwitcher; ?>
                </nav>

                <!-- mobile menu button -->
                <button id="mobileMenuBtn" type="button" aria-controls="mobileMenu" aria-expanded="false"
                        class="xl:hidden inline-flex h-11 w-11 items-center justify-center rounded-md text-white transition hover:bg-white/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/60"
                        aria-label="<?php echo e(__('menu_label')); ?>">
                    <svg class="w-6 h-6" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
                </button>
            </div>
        </div>

        <!-- Mobile menu -->
        <nav id="mobileMenu" class="xl:hidden hidden bg-slate-800 border-t border-slate-700" aria-label="<?php echo e(__('menu_label')); ?>">
            <div class="container mx-auto px-4 py-4">
                <?php $hasConsultLink = false; ?>
                <?php foreach ($navChannels as $navItem): ?>
                <?php
                $navState = NavCurrent::state($navItem);
                $mobileUrl = getChannelUrl($navItem);
                if ($mobileUrl === $consultUrl) $hasConsultLink = true;
                ?>
                <a href="<?php echo e($mobileUrl); ?>"<?php echo NavCurrent::attr($navState); ?><?php echo ($navItem['type'] ?? '') === 'link' ? ' target="' . e(($navItem['link_target'] ?? '') ?: '_self') . '"' : ''; ?> class="flex min-h-11 items-center hover:text-white <?php echo $navState !== '' ? 'text-white font-medium' : 'text-gray-300'; ?>"><?php echo e($navItem['name']); ?></a>
                <?php if (!empty($navItem['children'])): ?>
                <div class="pl-4">
                    <?php echo renderNavMobileItems($navItem['children'], 0, '', 'business-mobile-link flex min-h-11 items-center text-gray-300 hover:text-white text-sm'); ?>
                </div>
                <?php endif; ?>
                <?php endforeach; ?>
                <?php if (!$hasConsultLink): ?>
                <a href="<?php echo e($consultUrl); ?>" class="mt-3 mb-4 flex min-h-11 items-center justify-center rounded-full bg-primary hover:bg-secondary text-white text-sm font-medium transition"><?php echo __('detail_consult'); ?></a>
                <?php endif; ?>
                <?php if ($nativeLanguageSwitcher !== ''): ?>
                <div data-yk-mobile-language class="border-t border-slate-700 pt-4 flex justify-end [&_summary]:min-h-11 [&_a]:min-h-11">
                    <?php echo $nativeLanguageSwitcher; ?>
                </div>
                <?php endif; ?>
            </div>
        </nav>
    </header>
    <?php endif; ?>
    <?php endif; ?>

    <?php do_action('ik_header_after'); ?>

    <!-- Main content -->
    <main id="main-content" tabindex="-1" class="flex-1">
