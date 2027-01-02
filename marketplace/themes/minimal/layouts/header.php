<?php
/**
 * Minimal Theme - Header
 *
 * PHP 8.0+
 */

declare(strict_types=1);

// Site settings in the language being displayed.
$siteName = configRawLang('site_name', 'Yikai CMS');
$siteLogo = SiteAsset::availableUrl((string) configRawLang('site_logo', ''));
$siteLogoAlt = (string) (configRawLang('site_logo_alt', '') ?: $siteName);
$siteKeywords = configJsonLang('site_keywords') ?: config('site_keywords', '');
$siteDescription = configJsonLang('site_description') ?: config('site_description', '');

// 页头设置
$headerNavLayout = config('header_nav_layout', 'right');
$headerSticky = config('header_sticky', '1');
$headerBgColor = config('header_bg_color', '#ffffff');
$headerTextColor = config('header_text_color', '#4b5563');

// 顶部通栏设置
$topbarEnabled = config('topbar_enabled', '0') === '1';
$topbarBgColor = config('topbar_bg_color', '#f3f4f6');
$topbarLeft = configJsonLang('topbar_left') ?: config('topbar_left', '');

// 会员入口设置
$showMemberEntry = config('show_member_entry', '0') === '1';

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

// 获取导航栏目（带子栏目）
$navChannels = getDefaultNavigation(isset($navChannels) && is_array($navChannels) ? $navChannels : null);

$nativeLanguageSwitcher = config('show_lang_switcher', '0') === '1'
    ? LanguageSwitcherElement::renderForLanguages(enabledLanguages(), displayLang(),
        (string) config('site_lang', 'zh-CN'), array_keys(availableLanguages()),
        (string) ($_SERVER['REQUEST_URI'] ?? '/'), ['layout' => 'dropdown', 'tone' => 'dark'])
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
    <link rel="stylesheet" href="<?php echo theme_asset('css/style.css'); ?>">
    <style><?php echo ThemeSettings::css(); ?></style>
    <style>:root { --color-primary: <?php echo e(config('primary_color', '#3B82F6')); ?>; --color-secondary: <?php echo e(config('secondary_color', '#1D4ED8')); ?>; }</style>
    <?php if (!empty($extraCss)): ?>
    <?php echo $extraCss; ?>
    <?php endif; ?>
    <?php echo themeDeclaredStylesheetTags((string) ($extraCss ?? '')); ?>
    <?php do_action('ik_head'); ?>
    <?php do_action('render_head'); ?>
    <?php echo config('custom_head_code', ''); ?>
</head>
<body class="yk-site-body minimal-theme bg-white min-h-screen flex flex-col text-gray-800">
    <a class="yk-skip-link" href="#main-content"><?php echo e(__('skip_to_content')); ?></a>

    <?php if (empty($GLOBALS['ykBloxPageFrame']['page_header_hidden'])): ?>
    <!-- Header -->
    <?php $ykBloxHeader = function_exists('bloxAreaHtml') ? bloxAreaHtml('header') : ''; ?>
    <?php if ($ykBloxHeader !== ''): ?>
    <?php echo $ykBloxHeader; // Blox 页眉接管；未发布或未命中时保留主题原生页眉 ?>
    <?php else: ?>
    <header id="siteHeader" class="<?php echo $headerSticky === '1' ? 'sticky top-0' : ''; ?> z-50 bg-white border-b border-gray-200">
        <div class="container mx-auto px-6 lg:px-8">
            <div class="flex items-center justify-between gap-6 h-20">
                <!-- Logo -->
                <a href="<?php echo e(isDynamicUrlMode() ? dynamicUrl('home') : langPrefix() . '/'); ?>" class="flex shrink-0 items-center gap-3">
                    <?php if ($siteLogo): ?>
                    <img src="<?php echo e($siteLogo); ?>" alt="<?php echo e($siteLogoAlt); ?>" class="h-8 w-auto">
                    <?php else: ?>
                    <span class="text-lg font-light tracking-wide text-gray-900"><?php echo e($siteName); ?></span>
                    <?php endif; ?>
                </a>

                <!-- Desktop Navigation -->
                <nav class="hidden xl:flex items-center gap-4 whitespace-nowrap" aria-label="<?php echo e(__('menu_label')); ?>">
                    <?php foreach ($navChannels as $navItem): ?>
                    <?php
                    $hasChildren = !empty($navItem['children']);
                    $navState = NavCurrent::state($navItem);
                    $isActive = $navState !== '';
                    $navUrl = getChannelUrl($navItem);
                    $linkTarget = NavCurrent::attr($navState)
                        . (($navItem['type'] ?? '') === 'link' ? ' target="' . e(($navItem['link_target'] ?? '') ?: '_self') . '"' : '');
                    $navCls = 'minimal-nav-link text-sm tracking-wide transition ' . ($isActive ? 'is-current text-gray-900 font-medium' : 'text-gray-500 hover:text-gray-900');
                    ?>
                    <?php if ($hasChildren): ?>
                    <div class="nav-dropdown">
                        <a href="<?php echo e($navUrl); ?>"<?php echo $linkTarget; ?> class="<?php echo $navCls; ?> inline-flex items-center gap-1">
                            <?php echo e($navItem['name']); ?>
                            <svg class="w-3 h-3 opacity-50" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg>
                        </a>
                        <div class="nav-dropdown-menu">
                            <?php echo renderNavDropdownItems($navItem['children']); ?>
                        </div>
                    </div>
                    <?php else: ?>
                    <a href="<?php echo e($navUrl); ?>"<?php echo $linkTarget; ?> class="<?php echo $navCls; ?>"><?php echo e($navItem['name']); ?></a>
                    <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if ($showMemberEntry): ?>
                    <span class="w-px h-4 bg-gray-200" aria-hidden="true"></span>
                    <?php if (isMemberLoggedIn()): ?>
                    <?php $memberInfo = $memberInfo ?? getMemberInfo(); ?>
                    <a href="<?php echo e(BasePath::url('/member/profile.php')); ?>" class="text-sm text-gray-500 hover:text-gray-900 transition"><?php echo e($memberInfo['nickname']); ?></a>
                    <?php else: ?>
                    <a href="<?php echo e(BasePath::url('/member/login.php')); ?>" class="text-sm text-gray-500 hover:text-gray-900 transition"><?php echo e(__('login_button')); ?></a>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php echo $nativeLanguageSwitcher; ?>
                </nav>

                <!-- Mobile Hamburger -->
                <button id="mobileMenuBtn" type="button" aria-controls="mobileMenu" aria-expanded="false"
                        class="xl:hidden inline-flex h-11 w-11 items-center justify-center rounded-md text-gray-600 transition hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gray-400/50"
                        aria-label="<?php echo e(__('menu_label')); ?>">
                    <div class="hamburger" id="hamburgerIcon">
                        <span></span>
                        <span></span>
                        <span></span>
                    </div>
                </button>
            </div>
        </div>

        <!-- Mobile Menu -->
        <nav id="mobileMenu" class="xl:hidden hidden border-t border-gray-100 bg-white" aria-label="<?php echo e(__('menu_label')); ?>">
            <div class="container mx-auto px-6 py-4 space-y-1">
                <?php foreach ($navChannels as $navItem): ?>
                <?php $navState = NavCurrent::state($navItem); ?>
                <a href="<?php echo e(getChannelUrl($navItem)); ?>"<?php echo NavCurrent::attr($navState); ?><?php echo ($navItem['type'] ?? '') === 'link' ? ' target="' . e(($navItem['link_target'] ?? '') ?: '_self') . '"' : ''; ?>
                   class="flex min-h-11 items-center text-sm tracking-wide hover:text-gray-900 <?php echo $navState !== '' ? 'text-gray-900 font-medium' : 'text-gray-600'; ?>">
                    <?php echo e($navItem['name']); ?>
                </a>
                <?php if (!empty($navItem['children'])): ?>
                <div class="pl-4 border-l border-gray-200">
                    <?php echo renderNavMobileItems($navItem['children'], 0, '', 'minimal-mobile-sub flex min-h-11 items-center text-sm tracking-wide text-gray-600 hover:text-gray-900'); ?>
                </div>
                <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($showMemberEntry): ?>
                <div class="border-t border-gray-100 pt-4">
                    <?php if (isMemberLoggedIn()): ?>
                    <?php $memberInfo = $memberInfo ?? getMemberInfo(); ?>
                    <a href="<?php echo e(BasePath::url('/member/profile.php')); ?>" class="flex min-h-11 items-center text-sm text-gray-600 hover:text-gray-900"><?php echo e($memberInfo['nickname']); ?></a>
                    <a href="<?php echo e(BasePath::url('/member/logout.php')); ?>" class="flex min-h-11 items-center text-sm text-gray-600 hover:text-gray-900"><?php echo e(__('admin_logout')); ?></a>
                    <?php else: ?>
                    <a href="<?php echo e(BasePath::url('/member/login.php')); ?>" class="flex min-h-11 items-center text-sm text-gray-600 hover:text-gray-900"><?php echo e(__('login_button')); ?></a>
                    <?php if (config('allow_member_register') === '1'): ?>
                    <a href="<?php echo e(BasePath::url('/member/register.php')); ?>" class="flex min-h-11 items-center text-sm text-gray-600 hover:text-gray-900"><?php echo e(__('member_register')); ?></a>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if ($nativeLanguageSwitcher !== ''): ?>
                <div data-yk-mobile-language class="border-t border-gray-100 pt-4 flex justify-end [&_summary]:min-h-11 [&_a]:min-h-11">
                    <?php echo $nativeLanguageSwitcher; ?>
                </div>
                <?php endif; ?>
            </div>
        </nav>
    </header>
    <?php endif; ?>
    <?php endif; ?>

    <?php do_action('ik_header_after'); ?>

    <!-- Main Content -->
    <main id="main-content" tabindex="-1" class="flex-1">
