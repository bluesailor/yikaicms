<?php
/**
 * Yikai CMS - 前台头部
 *
 * PHP 8.0+
 */

declare(strict_types=1);

// 获取站点配置（多语言感知）
$siteName = configRawLang('site_name', 'Yikai CMS');
$siteLogo = SiteAsset::availableUrl((string) configRawLang('site_logo', ''));
// 前台 Logo 显示高度上限（px）：按原始比例、封顶该值；默认 40 与旧版 h-10 观感一致
$siteLogoMaxH = (int) config('site_logo_max_height', 40);
$siteLogoMaxH = max(16, min(200, $siteLogoMaxH ?: 40));
// alt 优先取专用设置（可就地编辑），空则回退站点名称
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

// 页面标题
// 首页支持独立 SEO 标题
$seoTitle = configJsonLang('seo_title') ?: config('seo_title', '');
if (empty($pageTitle) && !empty($seoTitle)) {
    $fullTitle = $seoTitle;
} else {
    $fullTitle = !empty($pageTitle) ? $pageTitle . ' - ' . $siteName : $siteName;
}

// SEO 变量（各页面可在 require header.php 前设置）
$siteUrl = siteBaseUrl();
$__ykCanonicalPath = trim((string) ($_SERVER['YK_CANONICAL_PATH'] ?? ''));
$canonicalUrl = $canonicalUrl ?? ($siteUrl . ($__ykCanonicalPath !== ''
    ? $__ykCanonicalPath
    : ($_SERVER['REQUEST_URI'] ?? '/')));
$ogType = $ogType ?? 'website';
$ogImage = $ogImage ?? config('seo_og_image', '') ?: (($ykHomeShareImage ?? '') ?: $siteLogo);   // 首页没设分享图时用第一张横幅（index.php）
if ($ogImage && !str_starts_with($ogImage, 'http')) {
    $ogImage = $siteUrl . $ogImage;
}
$ogDescription = $pageDescription ?? $siteDescription;

// 获取导航栏目（带子栏目）
$navChannels = getDefaultNavigation(isset($navChannels) && is_array($navChannels) ? $navChannels : null);

// 编辑入口：仅管理员显示，目标必须与当前页面实际渲染的 Header 来源一致。
$ykHeaderTemplateEditAttr = '';
if (!empty($_SESSION['admin_id']) && function_exists('bloxTemplateModel') && function_exists('db')) {
    $ykHeaderTemplateEditUrl = BloxAreaEditorTarget::url('header', [
        'home' => basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'index.php',
        'channel_id' => (int) ($GLOBALS['currentChannelId'] ?? 0),
        'page_id' => (int) ($GLOBALS['ykBloxPageId'] ?? 0),
    ]);
    $ykHeaderTemplateEditAttr = ' data-yk-edit="' . e($ykHeaderTemplateEditUrl) . '"'
        . ' data-yk-edit-label="' . e(__('fe_edit_layout')) . '"';
}

$nativeLanguageSwitcher = config('show_lang_switcher', '0') === '1'
    ? LanguageSwitcherElement::renderForLanguages(enabledLanguages(), displayLang(),
        (string) config('site_lang', 'zh-CN'), array_keys(availableLanguages()),
        (string) ($_SERVER['REQUEST_URI'] ?? '/'), ['layout' => 'dropdown', 'tone' => 'dark'])
    : '';

// 当前栏目
$currentChannelId = $currentChannelId ?? 0;
$currentSlug = $currentSlug ?? '';

// 当前位置判定交给 NavCurrent（Blox 导航元素与 {yk:nav} 共用同一来源）；
// 入口文件的这些变量在路由模式下不在全局作用域，只能由页头显式交给它
NavCurrent::capture((int) $currentChannelId, (string) $currentSlug, !empty($isHomePage));

// 获取栏目链接（SEO友好URL）—— 委托给通用 channelUrl()，保留动态注入分支
function getChannelUrl(array $channel): string {
    if (!empty($channel['_url'])) return $channel['_url'];
    return channelUrl($channel);
}


?>
<!DOCTYPE html>
<html lang="<?php echo getLang(); ?>"<?php echo htmlDirAttr(); ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
<?php if ((int) config('expose_generator', 1) === 1): ?>    <meta name="generator" content="YikaiCMS">
<?php endif; ?>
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
    <?php // 没设置且根目录无 favicon.ico 时整条省略：不给客户官网塞厂商图标，
          // 浏览器默认图标比显示别人的品牌好。 ?>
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
        // logo 只用站点 Logo：分享图可能是横幅照片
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
    <link rel="stylesheet" href="<?php echo e(assetVer('/themes/' . basename(dirname(__DIR__)) . '/assets/css/theme.css')); ?>">
    <style>:root { --color-primary: <?php echo e(config('primary_color', '#2563EB')); ?>; --color-secondary: <?php echo e(config('secondary_color', '#1D4ED8')); ?>; }<?php echo ThemeSettings::css(); ?></style>
    <?php if (!empty($extraCss)): ?>
    <?php echo $extraCss; ?>
    <?php endif; ?>
    <?php echo themeDeclaredStylesheetTags((string) ($extraCss ?? '')); ?>
    <?php do_action('ik_head'); ?>
    <?php do_action('render_head'); ?>
    <?php echo config('custom_head_code', ''); ?>
</head>
<body class="yk-site-body bg-gray-50 min-h-screen flex flex-col">
    <a class="yk-skip-link" href="#main-content"><?php echo e(__('skip_to_content')); ?></a>
    <?php if (empty($GLOBALS['ykBloxPageFrame']['page_header_hidden'])): ?>
    <?php /* top banner */ ?>
    <?php if ($topbarEnabled): ?>
    <div class="text-sm <?php echo $headerSticky === '1' ? 'sticky top-0' : ''; ?> z-50" style="background-color: <?php echo e($topbarBgColor); ?>" data-yk-topbar>
        <div class="container mx-auto px-4 flex items-center justify-between h-8 text-gray-600">
            <div class="topbar-left text-xs"><?php echo $topbarLeft; ?></div>
            <div class="flex items-center gap-3">
                <?php if ($showMemberEntry): ?>
                <?php if (isMemberLoggedIn()): ?>
                <?php $memberInfo = getMemberInfo(); ?>
                <a href="/member/profile.php" class="hover:text-primary transition inline-flex items-center gap-1">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                    <?php echo e($memberInfo['nickname']); ?>
                </a>
                <a href="/member/logout.php" class="hover:text-primary transition opacity-70"><?php echo __('member_logout'); ?></a>
                <?php else: ?>
                <a href="/member/login.php" class="hover:text-primary transition"><?php echo __('member_login'); ?></a>
                <?php if (config('allow_member_register') === '1'): ?>
                <span class="text-gray-300">|</span>
                <a href="/member/register.php" class="hover:text-primary transition"><?php echo __('member_register'); ?></a>
                <?php endif; ?>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php /* Top navigation */ ?>
    <?php $ykBloxHeader = function_exists('bloxAreaHtml') ? bloxAreaHtml('header') : ''; ?>
    <?php $GLOBALS['ykBloxHeaderActive'] = $ykBloxHeader !== ''; // 页脚据此不再输出旧头部的移动菜单脚本 ?>
    <?php if ($ykBloxHeader !== ''): ?>
    <?php echo $ykBloxHeader; // Blox 头模板接管；区域壳自身携带实际模板编辑地址 ?>
    <?php else: ?>
    <header id="siteHeader" class="shadow-sm <?php echo $headerSticky === '1' ? ($topbarEnabled ? 'sticky top-8' : 'sticky top-0') : ''; ?> z-50" style="background-color: <?php echo e($headerBgColor); ?>"<?php echo $ykHeaderTemplateEditAttr; ?>>
        <style>#siteHeader [data-yk-language-trigger] { color: <?php echo e($headerTextColor); ?>; }</style>
        <?php if ($headerNavLayout === 'below'): ?>
        <?php /* Layout: Logo on top, full-width banner below navigation */ ?>
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between min-h-16">
                <a href="<?php echo e(isDynamicUrlMode() ? dynamicUrl('home') : langPrefix() . '/'); ?>" class="flex items-center gap-2"<?php if (!empty($_SESSION['admin_id'])) echo ' data-yk-logo'; ?>>
                    <?php if ($siteLogo): ?>
                    <img src="<?php echo e($siteLogo); ?>" alt="<?php echo e($siteLogoAlt); ?>" class="w-auto max-w-full" style="max-height: <?php echo $siteLogoMaxH; ?>px">
                    <?php else: ?>
                    <span class="text-xl font-bold text-primary"><?php echo e($siteName); ?></span>
                    <?php endif; ?>
                </a>
                <?php /* Member Access (Navigation Bar Mode) */ ?>
                <?php if ($showMemberEntry && !$topbarEnabled): ?>
                <div class="hidden md:flex items-center gap-3 text-sm" style="color: <?php echo e($headerTextColor); ?>">
                    <?php if (isMemberLoggedIn()): ?>
                    <?php $memberInfo = getMemberInfo(); ?>
                    <a href="/member/profile.php" class="hover:text-primary transition"><?php echo e($memberInfo['nickname']); ?></a>
                    <a href="/member/logout.php" class="hover:text-primary transition opacity-60"><?php echo __('member_logout'); ?></a>
                    <?php else: ?>
                    <a href="/member/login.php" class="hover:text-primary transition"><?php echo __('member_login'); ?></a>
                    <?php if (config('allow_member_register') === '1'): ?>
                    <a href="/member/register.php" class="hover:text-primary transition"><?php echo __('member_register'); ?></a>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <div class="hidden xl:block"><?php echo $nativeLanguageSwitcher; ?></div>
                <button id="mobileMenuBtn" type="button" aria-controls="mobileMenu" aria-expanded="false"
                        class="xl:hidden inline-flex h-11 w-11 items-center justify-center rounded-md transition hover:bg-black/5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                        style="color: <?php echo e($headerTextColor); ?>" aria-label="<?php echo __('menu_label'); ?>">
                    <div class="hamburger" id="hamburgerIcon">
                        <span></span>
                        <span></span>
                        <span></span>
                    </div>
                </button>
            </div>
        </div>
        <nav class="hidden xl:block border-t" aria-label="<?php echo e(__('menu_label')); ?>" style="border-color: rgba(0,0,0,0.06)"<?php if (!empty($_SESSION['admin_id'])) echo ' data-yk-nav'; ?>>
            <div class="container mx-auto px-4">
                <div class="flex flex-nowrap items-center gap-1 whitespace-nowrap">
                    <?php foreach ($navChannels as $navItem): ?>
                    <?php
                    $hasChildren = !empty($navItem['children']);
                    $navState = NavCurrent::state($navItem);
                    $isActive = $navState !== '';
                    $navUrl = getChannelUrl($navItem);
                    $linkTarget = $navItem['type'] === 'link' ? ' target="' . e($navItem['link_target'] ?: '_self') . '"' : '';
                    ?>
                    <?php if ($hasChildren): ?>
                    <div class="nav-dropdown">
                        <a href="<?php echo $navUrl; ?>"<?php echo $linkTarget . NavCurrent::attr($navState); ?>
                           class="flex items-center gap-1 px-2 py-3 hover:text-primary transition <?php echo $isActive ? 'text-primary font-medium' : ''; ?>" style="color: <?php echo $isActive ? '' : e($headerTextColor); ?>">
                            <?php echo e($navItem['name']); ?>
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </a>
                        <div class="nav-dropdown-menu">
                            <?php echo renderNavDropdownItems($navItem['children']); ?>
                        </div>
                    </div>
                    <?php else: ?>
                    <a href="<?php echo $navUrl; ?>"<?php echo $linkTarget . NavCurrent::attr($navState); ?>
                       class="px-2 py-3 hover:text-primary transition <?php echo $isActive ? 'text-primary font-medium' : ''; ?>" style="color: <?php echo $isActive ? '' : e($headerTextColor); ?>">
                        <?php echo e($navItem['name']); ?>
                    </a>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </div>
        </nav>
        <?php else: ?>
        <?php /* Layout: Logo left + Navigation right (default) */ ?>
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between min-h-16">
                <a href="<?php echo e(isDynamicUrlMode() ? dynamicUrl('home') : langPrefix() . '/'); ?>" class="flex items-center gap-2"<?php if (!empty($_SESSION['admin_id'])) echo ' data-yk-logo'; ?>>
                    <?php if ($siteLogo): ?>
                    <img src="<?php echo e($siteLogo); ?>" alt="<?php echo e($siteLogoAlt); ?>" class="w-auto max-w-full" style="max-height: <?php echo $siteLogoMaxH; ?>px">
                    <?php else: ?>
                    <span class="text-xl font-bold text-primary"><?php echo e($siteName); ?></span>
                    <?php endif; ?>
                </a>
                <nav class="hidden xl:flex flex-nowrap items-center gap-1 min-w-0 whitespace-nowrap" aria-label="<?php echo e(__('menu_label')); ?>"<?php if (!empty($_SESSION['admin_id'])) echo ' data-yk-nav'; ?>>
                    <?php foreach ($navChannels as $navItem): ?>
                    <?php
                    $hasChildren = !empty($navItem['children']);
                    $navState = NavCurrent::state($navItem);
                    $isActive = $navState !== '';
                    $navUrl = getChannelUrl($navItem);
                    $linkTarget = $navItem['type'] === 'link' ? ' target="' . e($navItem['link_target'] ?: '_self') . '"' : '';
                    ?>
                    <?php if ($hasChildren): ?>
                    <div class="nav-dropdown">
                        <a href="<?php echo $navUrl; ?>"<?php echo $linkTarget . NavCurrent::attr($navState); ?>
                           class="flex items-center gap-1 px-2 py-2 hover:text-primary transition <?php echo $isActive ? 'text-primary font-medium' : ''; ?>" style="color: <?php echo $isActive ? '' : e($headerTextColor); ?>">
                            <?php echo e($navItem['name']); ?>
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </a>
                        <div class="nav-dropdown-menu">
                            <?php echo renderNavDropdownItems($navItem['children']); ?>
                        </div>
                    </div>
                    <?php else: ?>
                    <a href="<?php echo $navUrl; ?>"<?php echo $linkTarget . NavCurrent::attr($navState); ?>
                       class="px-2 py-2 hover:text-primary transition <?php echo $isActive ? 'text-primary font-medium' : ''; ?>" style="color: <?php echo $isActive ? '' : e($headerTextColor); ?>">
                        <?php echo e($navItem['name']); ?>
                    </a>
                    <?php endif; ?>
                    <?php endforeach; ?>
                    <?php /* Member Access (Navigation Bar Mode) */ ?>
                    <?php if ($showMemberEntry && !$topbarEnabled): ?>
                    <span class="w-px h-4 bg-gray-300 mx-1"></span>
                    <?php if (isMemberLoggedIn()): ?>
                    <?php $memberInfo = $memberInfo ?? getMemberInfo(); ?>
                    <a href="/member/profile.php" class="px-3 py-2 hover:text-primary transition text-sm" style="color: <?php echo e($headerTextColor); ?>"><?php echo e($memberInfo['nickname']); ?></a>
                    <a href="/member/logout.php" class="px-2 py-2 hover:text-primary transition text-sm opacity-60" style="color: <?php echo e($headerTextColor); ?>"><?php echo __('member_logout'); ?></a>
                    <?php else: ?>
                    <a href="/member/login.php" class="px-3 py-2 hover:text-primary transition text-sm" style="color: <?php echo e($headerTextColor); ?>"><?php echo __('member_login'); ?></a>
                    <?php if (config('allow_member_register') === '1'): ?>
                    <a href="/member/register.php" class="px-2 py-2 hover:text-primary transition text-sm" style="color: <?php echo e($headerTextColor); ?>"><?php echo __('member_register'); ?></a>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php echo $nativeLanguageSwitcher; ?>
                </nav>
                <button id="mobileMenuBtn" type="button" aria-controls="mobileMenu" aria-expanded="false"
                        class="xl:hidden inline-flex h-11 w-11 items-center justify-center rounded-md transition hover:bg-black/5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                        style="color: <?php echo e($headerTextColor); ?>" aria-label="<?php echo __('menu_label'); ?>">
                    <div class="hamburger" id="hamburgerIcon">
                        <span></span>
                        <span></span>
                        <span></span>
                    </div>
                </button>
            </div>
        </div>
        <?php endif; ?>

        <?php /* Mobile menu */ ?>
        <nav id="mobileMenu" class="xl:hidden hidden border-t shadow-[0_12px_24px_rgba(15,23,42,0.08)]" aria-label="<?php echo e(__('menu_label')); ?>" style="background-color: <?php echo e($headerBgColor); ?>">
            <div class="container mx-auto px-4 py-3">
                <?php foreach ($navChannels as $navItem): ?>
                <?php $hasChildren = !empty($navItem['children']); $navState = NavCurrent::state($navItem); ?>
                <div class="<?php echo $hasChildren ? 'border-b border-gray-100 pb-2 mb-2' : ''; ?>">
                    <a href="<?php echo getChannelUrl($navItem); ?>"<?php echo NavCurrent::attr($navState); ?>
                       <?php echo $navItem['type'] === 'link' ? 'target="' . e($navItem['link_target'] ?: '_self') . '"' : ''; ?>
                       class="flex min-h-11 items-center rounded-md px-2 font-medium transition hover:bg-black/5 hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 <?php echo $navState !== '' ? 'bg-black/5 text-primary' : ''; ?>" style="color: <?php echo $navState !== '' ? '' : e($headerTextColor); ?>">
                        <?php echo e($navItem['name']); ?>
                    </a>
                    <?php if ($hasChildren): ?>
                    <div class="pl-4">
                        <?php echo renderNavMobileItems($navItem['children'], 0, $headerTextColor, 'flex min-h-11 items-center rounded-md px-2 text-sm transition hover:bg-black/5 hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40'); ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php /* Mobile Member Portal */ ?>
                <?php if ($showMemberEntry): ?>
                <div class="border-t border-gray-100 pt-2 mt-2">
                    <?php if (isMemberLoggedIn()): ?>
                    <?php $memberInfo = $memberInfo ?? getMemberInfo(); ?>
                    <a href="/member/profile.php" class="flex min-h-11 items-center rounded-md px-2 transition hover:bg-black/5 hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40" style="color: <?php echo e($headerTextColor); ?>"><?php echo __('member_center'); ?> (<?php echo e($memberInfo['nickname']); ?>)</a>
                    <a href="/member/logout.php" class="flex min-h-11 items-center rounded-md px-2 transition hover:bg-black/5 hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40" style="color: <?php echo e($headerTextColor); ?>; opacity: 0.7"><?php echo __('member_logout_full'); ?></a>
                    <?php else: ?>
                    <a href="/member/login.php" class="flex min-h-11 items-center rounded-md px-2 transition hover:bg-black/5 hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40" style="color: <?php echo e($headerTextColor); ?>"><?php echo __('member_login_full'); ?></a>
                    <?php if (config('allow_member_register') === '1'): ?>
                    <a href="/member/register.php" class="flex min-h-11 items-center rounded-md px-2 transition hover:bg-black/5 hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40" style="color: <?php echo e($headerTextColor); ?>"><?php echo __('member_register_full'); ?></a>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if (config('show_lang_switcher', '0') === '1' && count(enabledLanguages()) > 1): ?>
                <div data-yk-mobile-language class="mt-2 border-t border-gray-100 pt-3 flex justify-end [&_summary]:min-h-11 [&_a]:min-h-11">
                    <?php echo $nativeLanguageSwitcher; ?>
                </div>
                <?php endif; ?>
            </div>
        </nav>
    </header>
    <?php endif; ?>
    <?php endif; ?>

    <?php do_action('ik_header_after'); ?>

    <?php /* Main content */ ?>
    <main id="main-content" tabindex="-1" class="flex-1">
