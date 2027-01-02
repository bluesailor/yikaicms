<?php
/**
 * Aurora Theme - Header
 *
 * 现代科技风 / 深色 / 渐变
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
$headerSticky = config('header_sticky', '1');

// 顶部通栏
$topbarEnabled = config('topbar_enabled', '0') === '1';
$topbarLeft = configJsonLang('topbar_left') ?: config('topbar_left', '');

// 会员入口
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

// 导航数据
$navChannels = getDefaultNavigation(isset($navChannels) && is_array($navChannels) ? $navChannels : null);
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
<html lang="<?php echo getLang(); ?>"<?php echo function_exists('htmlDirAttr') ? htmlDirAttr() : ''; ?> class="aurora-theme">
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
    <style>:root { --color-primary: <?php echo e(config('primary_color', '#6366F1')); ?>; --color-secondary: <?php echo e(config('secondary_color', '#8B5CF6')); ?>; }</style>
    <?php if (!empty($extraCss)): ?>
    <?php echo $extraCss; ?>
    <?php endif; ?>
    <?php echo themeDeclaredStylesheetTags((string) ($extraCss ?? '')); ?>
    <?php do_action('ik_head'); ?>
    <?php do_action('render_head'); ?>
    <?php echo config('custom_head_code', ''); ?>
</head>
<body class="yk-site-body bg-slate-950 text-slate-300 min-h-screen flex flex-col antialiased">
    <a class="yk-skip-link" href="#main-content"><?php echo e(__('skip_to_content')); ?></a>

    <!-- Backdrop: gradient glow and grid -->
    <div class="fixed inset-0 pointer-events-none -z-10 overflow-hidden" aria-hidden="true">
        <div class="absolute -top-40 left-1/2 -translate-x-1/2 w-[1200px] h-[800px] bg-gradient-radial from-indigo-500/20 via-purple-500/10 to-transparent blur-3xl"></div>
        <div class="absolute inset-0 aurora-grid opacity-[0.04]"></div>
    </div>

    <?php // Aurora keeps its own header and footer; only the page setting that hides them applies. ?>
    <?php if (empty($GLOBALS['ykBloxPageFrame']['page_header_hidden'])): ?>
    <?php if ($topbarEnabled && $topbarLeft): ?>
    <!-- Topbar -->
    <div class="border-b border-slate-800/60 bg-slate-900/40 backdrop-blur-sm">
        <div class="container mx-auto px-6 lg:px-8 h-9 flex items-center text-xs text-slate-400">
            <span><?php echo e($topbarLeft); ?></span>
        </div>
    </div>
    <?php endif; ?>

    <!-- Header -->
    <header id="siteHeader" class="<?php echo $headerSticky === '1' ? 'sticky top-0' : 'relative'; ?> z-50 bg-slate-950/70 backdrop-blur-xl border-b border-slate-800/60">
        <div class="container mx-auto px-6 lg:px-8">
            <div class="flex items-center justify-between gap-4 h-16">
                <a href="<?php echo e(isDynamicUrlMode() ? dynamicUrl('home') : langPrefix() . '/'); ?>" class="flex min-h-11 shrink-0 items-center gap-2.5 group">
                    <?php if ($siteLogo): ?>
                    <img src="<?php echo e($siteLogo); ?>" alt="<?php echo e($siteLogoAlt); ?>" class="h-8 w-auto">
                    <?php else: ?>
                    <span aria-hidden="true" class="w-8 h-8 rounded-lg bg-gradient-to-br from-indigo-500 to-purple-600 flex items-center justify-center text-white text-sm font-bold shadow-lg shadow-indigo-500/30 group-hover:shadow-indigo-500/50 transition"><?php echo e(mb_substr($siteName, 0, 1)); ?></span>
                    <span class="text-base font-semibold tracking-tight text-slate-100"><?php echo e($siteName); ?></span>
                    <?php endif; ?>
                </a>

                <!-- Desktop navigation -->
                <nav class="hidden xl:flex items-center gap-1 whitespace-nowrap" aria-label="<?php echo e(__('menu_label')); ?>">
                    <?php foreach ($navChannels as $navItem):
                        $hasChildren = !empty($navItem['children']);
                        $navState = NavCurrent::state($navItem);
                        $navAttrs = NavCurrent::attr($navState)
                            . (($navItem['type'] ?? '') === 'link' ? ' target="' . e(($navItem['link_target'] ?? '') ?: '_self') . '"' : '');
                        $navClass = 'px-3 py-2 rounded-lg text-sm font-medium transition flex items-center gap-1 '
                            . ($navState !== '' ? 'text-white bg-white/5' : 'text-slate-400 hover:text-white hover:bg-white/5');
                    ?>
                    <?php if ($hasChildren): ?>
                    <div class="nav-dropdown">
                        <a href="<?php echo e(getChannelUrl($navItem)); ?>"<?php echo $navAttrs; ?> class="<?php echo $navClass; ?>">
                            <?php echo e($navItem['name']); ?>
                            <svg class="w-3.5 h-3.5 opacity-60" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                        </a>
                        <div class="nav-dropdown-menu"><?php echo renderNavDropdownItems($navItem['children']); ?></div>
                    </div>
                    <?php else: ?>
                    <a href="<?php echo e(getChannelUrl($navItem)); ?>"<?php echo $navAttrs; ?> class="<?php echo $navClass; ?>"><?php echo e($navItem['name']); ?></a>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </nav>

                <div class="flex items-center gap-2">
                    <?php if ($nativeLanguageSwitcher !== ''): ?>
                    <div class="aurora-lang hidden xl:block"><?php echo $nativeLanguageSwitcher; ?></div>
                    <?php endif; ?>
                    <?php if ($showMemberEntry): ?>
                    <?php if (isMemberLoggedIn()): ?>
                    <?php $memberInfo = $memberInfo ?? getMemberInfo(); ?>
                    <a href="<?php echo e(BasePath::url('/member/profile.php')); ?>" class="hidden md:inline-block px-3 py-1.5 rounded-lg text-xs text-slate-300 border border-slate-800 hover:border-slate-600 hover:text-white transition"><?php echo e($memberInfo['nickname']); ?></a>
                    <?php else: ?>
                    <a href="<?php echo e(BasePath::url('/member/login.php')); ?>" class="hidden md:inline-flex items-center px-4 py-1.5 rounded-lg text-xs font-medium bg-gradient-to-r from-indigo-600 to-purple-600 text-white shadow-lg shadow-indigo-500/30 hover:shadow-indigo-500/50 hover:-translate-y-0.5 transition-all"><?php echo e(__('login_button')); ?></a>
                    <?php endif; ?>
                    <?php endif; ?>
                    <button id="mobileMenuBtn" type="button" aria-controls="mobileMenu" aria-expanded="false"
                            class="xl:hidden inline-flex h-11 w-11 items-center justify-center rounded-lg text-slate-300 hover:text-white hover:bg-white/5"
                            aria-label="<?php echo e(__('menu_label')); ?>">
                        <svg class="w-6 h-6" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
                    </button>
                </div>
            </div>
        </div>

        <!-- Mobile menu -->
        <nav id="mobileMenu" class="aurora-mobile-menu xl:hidden hidden border-t border-slate-800/60 bg-slate-950/95 backdrop-blur-xl" aria-label="<?php echo e(__('menu_label')); ?>">
            <div class="container mx-auto px-6 py-4 space-y-1">
                <?php foreach ($navChannels as $navItem): ?>
                <?php $navState = NavCurrent::state($navItem); ?>
                <a href="<?php echo e(getChannelUrl($navItem)); ?>"<?php echo NavCurrent::attr($navState); ?><?php echo ($navItem['type'] ?? '') === 'link' ? ' target="' . e(($navItem['link_target'] ?? '') ?: '_self') . '"' : ''; ?>
                   class="flex min-h-11 items-center px-3 rounded-lg text-sm hover:text-white hover:bg-white/5 <?php echo $navState !== '' ? 'text-white bg-white/5 font-medium' : 'text-slate-300'; ?>"><?php echo e($navItem['name']); ?></a>
                <?php if (!empty($navItem['children'])): ?>
                <div class="pl-6"><?php echo renderNavMobileItems($navItem['children'], 0, '', 'aurora-mobile-sub flex min-h-11 items-center text-sm text-slate-400 hover:text-slate-200'); ?></div>
                <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($showMemberEntry): ?>
                <div class="border-t border-slate-800/60 pt-3 mt-3">
                    <?php if (isMemberLoggedIn()): ?>
                    <?php $memberInfo = $memberInfo ?? getMemberInfo(); ?>
                    <a href="<?php echo e(BasePath::url('/member/profile.php')); ?>" class="flex min-h-11 items-center px-3 rounded-lg text-sm text-slate-300 hover:text-white hover:bg-white/5"><?php echo e($memberInfo['nickname']); ?></a>
                    <a href="<?php echo e(BasePath::url('/member/logout.php')); ?>" class="flex min-h-11 items-center px-3 rounded-lg text-sm text-slate-400 hover:text-white hover:bg-white/5"><?php echo e(__('admin_logout')); ?></a>
                    <?php else: ?>
                    <a href="<?php echo e(BasePath::url('/member/login.php')); ?>" class="flex min-h-11 items-center px-3 rounded-lg text-sm text-slate-300 hover:text-white hover:bg-white/5"><?php echo e(__('login_button')); ?></a>
                    <?php if (config('allow_member_register') === '1'): ?>
                    <a href="<?php echo e(BasePath::url('/member/register.php')); ?>" class="flex min-h-11 items-center px-3 rounded-lg text-sm text-slate-300 hover:text-white hover:bg-white/5"><?php echo e(__('member_register')); ?></a>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if ($nativeLanguageSwitcher !== ''): ?>
                <div data-yk-mobile-language class="aurora-lang border-t border-slate-800/60 pt-4 mt-3 flex justify-end [&_summary]:min-h-11 [&_a]:min-h-11"><?php echo $nativeLanguageSwitcher; ?></div>
                <?php endif; ?>
            </div>
        </nav>
    </header>
    <?php endif; ?>

    <?php do_action('ik_header_after'); ?>

    <!-- Main Content -->
    <main id="main-content" tabindex="-1" class="flex-1">
