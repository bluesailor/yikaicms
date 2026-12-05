<?php
/**
 * Yikai CMS — admin sidebar menu definition.
 *
 * Returns the canonical default menu structure. Plugins extend it via
 * `register_admin_menu()` (see includes/hooks.php) or by hooking the
 * `admin_sidebar` filter directly:
 *
 *   add_filter('admin_sidebar', function (array $menu): array {
 *       $menu['my_group']['items'][] = [
 *           'key'   => 'my_thing',
 *           'label' => 'My Thing',
 *           'url'   => '/admin/myplugin/things.php',
 *           'icon'  => '<path stroke-linecap="round" ... />',
 *       ];
 *       return $menu;
 *   });
 *
 * Structure:
 *   $menu[<group_key>] = [
 *     'label'        => string,             // group heading (i18n)
 *     'icon'         => string,             // optional — raw <path/> SVG markup (24x24 viewBox)
 *     'priority'     => int,                // group order; ascending; default 100
 *     'super_only'   => bool,               // hide unless isSuperAdmin()
 *     'items'        => [
 *       [
 *         'key'         => string,          // matches $currentMenu for active state
 *         'label'       => string,          // anchor text (i18n)
 *         'url'         => string,
 *         'perm'        => string,          // optional — permission required to SEE this item
 *         'visible'     => bool,            // optional — 复杂可见性（单个 perm 键表达不了时）
 *                                           //   (must match the page's requirePermission();
 *                                           //    '*' = super admin only; absent = everyone)
 *         'icon'        => string,          // raw <path/> SVG markup (24x24 viewBox)
 *         'active_keys' => string[],        // optional — extra $currentMenu values that
 *                                           //            should also light this item up
 *         'priority'    => int,             // item order within group; ascending; default 100
 *       ],
 *       ...
 *     ],
 *   ];
 */

declare(strict_types=1);

if (!defined('ROOT_PATH')) {
    exit('Access Denied');
}

return [
    // 栏目 / 单页 / 内容模型属「站点搭建」范畴，已并入 site 组（见下）。
    // 本组保留为空壳：插件仍可 register_admin_menu('content', ...) 注册进来；
    // 无菜单项时侧栏自动不渲染该组。
    'content' => [
        'label'    => __('admin_group_content'),
        'icon'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>',
        'priority' => 10,
        'items'    => [],
    ],
    'product' => [
        'label'    => __('admin_group_product'),
        'icon'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>',
        'priority' => 20,
        'items'    => [
            [
                'key'         => 'product',
                'perm'  => 'edit_product',
                'label'       => __('admin_product'),
                'url'         => '/admin/product.php',
                'icon'        => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>',
                'active_keys' => ['product', 'product_setting', 'translation_tasks'],
            ],
            // 产品导入 / 导出（2.3.0 并入主程序；此前由插件 product-import 注册同一个 key）
            [
                'key'      => 'product_import',
                'perm'     => '*',
                'label'    => __('pimp_menu'),
                'url'      => '/admin/product_import.php',
                'icon'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/>',
                // 排在产品管理（默认 100）之后：分组标题链接到组里第一项，不能让「商品与展示」一点就进导入页
                'priority' => 120,
            ],
            // 翻译工作中心（2.3.0）：有产品权限的在产品组里看到；只有文章 / 单页权限的在文章组里看到（见下）
            [
                'key'      => 'translation_status',
                'visible'  => hasPermission('edit_product') && (!function_exists('isEnterpriseContentAdmin') || !isEnterpriseContentAdmin()),
                'label'    => __('tss_title'),
                'url'      => '/admin/translation_status.php',
                'icon'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5h12M9 3v2m1.048 9.5A18.022 18.022 0 016.412 9m6.088 9h7M11 21l5-10 5 10M12.751 5C11.783 10.77 8.07 15.61 3 18.129"></path>',
                'priority' => 150,
            ],
            [
                'key'   => 'case',
                'perm'  => 'edit_case',
                'label' => __('admin_case'),
                'url'   => '/admin/case.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path>',
            ],
        ],
    ],
    'article' => [
        'label'    => __('admin_group_article'),
        'icon'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 20H5a2 2 0 01-2-2V6a2 2 0 012-2h10a2 2 0 012 2v1m2 13a2 2 0 01-2-2V7m2 13a2 2 0 002-2V9a2 2 0 00-2-2h-2m-4-3H9M7 16h6M7 8h6v4H7V8z"></path>',
        'priority' => 30,
        'items'    => [
            [
                'key'   => 'article',
                'perm'  => 'edit_article',
                'label' => __('admin_article'),
                'url'   => '/admin/article.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 20H5a2 2 0 01-2-2V6a2 2 0 012-2h10a2 2 0 012 2v1m2 13a2 2 0 01-2-2V7m2 13a2 2 0 002-2V9a2 2 0 00-2-2h-2m-4-3H9M7 16h6M7 8h6v4H7V8z"></path>',
            ],
            [
                'key'      => 'translation_status',
                'visible'  => !hasPermission('edit_product') && (hasPermission('edit_article') || hasPermission('edit_page'))
                    && (!function_exists('isEnterpriseContentAdmin') || !isEnterpriseContentAdmin()),
                'label'    => __('tss_title'),
                'url'      => '/admin/translation_status.php',
                'icon'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5h12M9 3v2m1.048 9.5A18.022 18.022 0 016.412 9m6.088 9h7M11 21l5-10 5 10M12.751 5C11.783 10.77 8.07 15.61 3 18.129"></path>',
                'priority' => 150,
            ],
            [
                'key'   => 'download',
                'perm'  => 'edit_download',
                'label' => __('admin_download'),
                'url'   => '/admin/download.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>',
            ],
            [
                'key'   => 'job',
                'perm'  => 'edit_job',
                'label' => __('admin_job'),
                'url'   => '/admin/job.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 13.255A23.931 23.931 0 0112 15c-3.183 0-6.22-.62-9-1.745M16 6V4a2 2 0 00-2-2h-4a2 2 0 00-2 2v2m4 6h.01M5 20h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>',
            ],
        ],
    ],
    'media' => [
        'label'    => __('admin_group_media'),
        'icon'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>',
        'priority' => 40,
        'items'    => [
            [
                'key'   => 'media',
                'perm'  => 'media',
                'label' => __('admin_media'),
                'url'   => '/admin/media.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>',
            ],
            [
                'key'   => 'album',
                'perm'  => 'media',
                'label' => __('admin_album'),
                'url'   => '/admin/album.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path>',
            ],
            [
                'key'   => 'banner',
                'perm'  => 'banner',
                'label' => __('admin_banner'),
                'url'   => '/admin/banner.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>',
            ],
        ],
    ],
    'data' => [
        'label'    => __('admin_group_data'),
        'icon'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"></path>',
        'priority' => 50,
        'items'    => [
            [
                'key'         => 'form',
                'perm'  => 'form',
                'label'       => __('admin_form'),
                'url'         => '/admin/form.php',
                'icon'        => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"></path>',
                'active_keys' => ['form', 'form_design'],
            ],
            [
                'key'         => 'member',
                'perm'  => 'member',
                'label'       => __('admin_member'),
                'url'         => '/admin/member.php',
                'icon'        => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path>',
                'active_keys' => ['member', 'setting_member'],
            ],
        ],
    ],
    'site' => [
        'label'    => __('admin_group_site'),
        'icon'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9"></path>',
        'priority' => 60,
        'items'    => [
            [
                'key'   => 'channel',
                'perm'  => '*',
                'label' => __('admin_channel'),
                'url'   => '/admin/channel.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16"></path>',
            ],
            [
                'key'   => 'nav_menu',
                'perm'  => '*',
                'label' => __('admin_nav_menu'),
                'url'   => '/admin/nav_menu.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h10M4 18h6"></path>',
            ],
            [
                'key'   => 'setting',
                'perm'  => '*',
                'label' => __('admin_setting'),
                'url'   => '/admin/setting.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>',
            ],
            [
                'key'   => 'setting_contact',
                'perm'  => '*',
                'label' => __('admin_setting_contact'),
                'url'   => '/admin/setting_contact.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"></path>',
            ],
            [
                'key'   => 'setting_seo',
                'perm'  => '*',
                'label' => __('admin_setting_seo'),
                'url'   => '/admin/setting_seo.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>',
            ],
            [
                'key'   => 'redirects',
                'perm'  => '*',
                'label' => __('admin_redirects'),
                'url'   => '/admin/redirects.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 5l7 7-7 7M5 5l7 7-7 7"></path>',
            ],
            [
                'key'   => 'link',
                'perm'  => 'link',
                'label' => __('admin_link'),
                'url'   => '/admin/link.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"></path>',
            ],
            [
                'key'   => 'timeline',
                'perm'  => 'edit_timeline',
                'label' => __('admin_timeline'),
                'url'   => '/admin/timeline.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>',
            ],
            [
                'key'   => 'testimonial',
                'perm'  => 'edit_testimonial',
                'label' => __('admin_testimonial'),
                'url'   => '/admin/testimonial.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"></path>',
            ],
            [
                'key'   => 'setting_social',
                'perm'  => '*',
                'label' => __('admin_setting_social'),
                'url'   => '/admin/setting_social.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.684 13.342C8.886 12.938 9 12.482 9 12c0-.482-.114-.938-.316-1.342m0 2.684a3 3 0 110-2.684m0 2.684l6.632 3.316m-6.632-6l6.632-3.316m0 0a3 3 0 105.367-2.684 3 3 0 00-5.367 2.684zm0 9.316a3 3 0 105.368 2.684 3 3 0 00-5.368-2.684z"></path>',
            ],
            [
                'key'   => 'setting_customer_service',
                'perm'  => '*',
                'label' => __('admin_customer_service'),
                'url'   => '/admin/setting_customer_service.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"></path>',
            ],
            [
                'key'   => 'setting_lang',
                'perm'  => '*',
                'label' => __('admin_setting_lang'),
                'url'   => '/admin/setting_lang.php',
                // 圆形地球+经纬线 icon — 多语言入口的标准视觉
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>',
            ],
            // 翻译术语表（2.4.0）：全站 AI 翻译用的原文术语 → 译法
            [
                'key'   => 'translation_glossary',
                'perm'  => '*',
                'label' => __('tg_title'),
                'url'   => '/admin/translation_glossary.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path>',
            ],
        ],
    ],
    'design' => [
        'label'    => __('admin_group_design'),
        'icon'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v18m9-9H3m15.364-6.364L5.636 18.364m12.728 0L5.636 5.636"></path>',
        'priority' => 65,
        'items'    => [
            [
                'key'   => 'page',
                'perm'  => 'edit_page',
                'label' => __('website_pages_title'),
                'url'   => '/admin/page.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>',
            ],
            [
                'key'         => 'site_design',
                'visible'     => !function_exists('hasAnyBloxPermission') || hasAnyBloxPermission(),
                'label'       => __('website_layout_title'),
                'url'         => '/admin/site_design.php',
                'icon'        => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 5h16v14H4V5zm0 4h16M8 9v10"></path>',
                'active_keys' => ['site_design'],
            ],
            [
                'key'   => 'blox_design',
                'perm'  => 'blox_global',
                'label' => __('website_styles_title'),
                'url'   => '/admin/blox_design.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3a9 9 0 100 18h1.5a1.5 1.5 0 000-3H12a2 2 0 010-4h3a6 6 0 000-12h-3zM7.5 10h.01M9 6.5h.01M14.5 6.5h.01M17 10h.01"></path>',
                // 类管理器并入「全站样式」入口（v1.23 UX 修正：与样式预设同住一处，避免概念混淆）
                'active_keys' => ['blox_design', 'blox_classes'],
            ],
            [
                'key'     => 'blox_templates',
                'perm'    => 'blox_global',
                'visible' => !function_exists('bloxPageEditorEnabled') || bloxPageEditorEnabled(),
                'label'   => __('website_templates_title'),
                'url'     => '/admin/blox_templates.php',
                'icon'    => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4h6l2 2h8v14H4V4zm4 6h8m-8 4h6"></path>',
            ],
        ],
    ],
    'appearance' => [
        'label'    => __('admin_group_appearance'),
        'icon'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"></path>',
        'priority' => 70,
        'items'    => [
            [
                'key'   => 'site_setup',
                'perm'  => '*',
                'label' => __('setup_title'),
                'url'   => '/admin/site_setup.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4M4 4h16v16H4z"></path>',
            ],
            [
                'key'   => 'appearance',
                'perm'  => '*',
                'label' => __('appr_title'),
                'url'   => '/admin/appearance.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7V4h16v3M9 20h6M12 4v16"></path>',
            ],
            [
                'key'   => 'theme',
                'perm'  => '*',
                'label' => __('admin_theme'),
                'url'   => '/admin/theme.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"></path>',
            ],
            [
                'key'   => 'plugin',
                'perm'  => '*',
                'label' => __('admin_plugin'),
                'url'   => '/admin/plugin.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 4a2 2 0 114 0v1a1 1 0 001 1h3a1 1 0 011 1v3a1 1 0 01-1 1h-1a2 2 0 100 4h1a1 1 0 011 1v3a1 1 0 01-1 1h-3a1 1 0 01-1-1v-1a2 2 0 10-4 0v1a1 1 0 01-1 1H7a1 1 0 01-1-1v-3a1 1 0 00-1-1H4a2 2 0 110-4h1a1 1 0 001-1V7a1 1 0 011-1h3a1 1 0 001-1V4z"></path>',
            ],
            [
                'key'   => 'recipe',
                'perm'  => '*',
                'label' => __('admin_recipe'),
                'url'   => '/admin/recipe.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path>',
            ],
            [
                'key'   => 'content_model',
                'perm'  => '*',
                'label' => __('admin_content_model'),
                'url'   => '/admin/content_model.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4"></path>',
            ],
            [
                'key'   => 'extfield',
                'perm'  => '*',
                'label' => __('admin_extfield'),
                'url'   => '/admin/extfield.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h10"/>',
            ],
            [
                'key'   => 'site_fields',
                'perm'  => '*',
                'label' => __('ef_site_title'),
                'url'   => '/admin/site_fields.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 4h14a1 1 0 011 1v14a1 1 0 01-1 1H5a1 1 0 01-1-1V5a1 1 0 011-1zm3 5h8M8 12h8M8 15h5"/>',
            ],
            [
                'key'   => 'setting_ai',
                'perm'  => '*',
                'label' => __('admin_setting_ai'),
                'url'   => '/admin/setting_ai.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z"></path>',
            ],
            [
                'key'   => 'ai_assistant',
                'perm'  => '*',
                'label' => __('admin_ai_assistant'),
                'url'   => '/admin/ai_assistant.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"></path>',
            ],
            [
                'key'   => 'ai_access',
                'perm'  => 'ai_access',
                'label' => __('admin_ai_access'),
                'url'   => '/admin/ai_access.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path>',
            ],
            [
                'key'   => 'ai_proposals',
                'perm'  => 'ai_access',
                'label' => __('admin_ai_proposals'),
                'url'   => '/admin/ai_proposals.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path>',
            ],
        ],
    ],
    'system' => [
        'label'      => __('admin_group_system'),
        'icon'       => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065zM15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>',
        'priority'   => 80,
        'super_only' => true,
        'items'      => [
            [
                'key'         => 'user',
                'label'       => __('admin_user'),
                'url'         => '/admin/user.php',
                'icon'        => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path>',
                'active_keys' => ['user', 'role'],
            ],
            [
                'key'   => 'setting_security',
                'label' => __('admin_setting_security'),
                'url'   => '/admin/setting_security.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>',
            ],
            [
                // 后台品牌（名称 / Logo / 版权）：自基本设置独立，限注册码授权站点编辑
                'key'   => 'admin_brand',
                'perm'  => '*',
                'label' => __('admin_brand_page_title'),
                'url'   => '/admin/admin_brand.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"></path>',
            ],
            [
                'key'   => 'setting_email',
                'perm'  => '*',
                'label' => __('admin_setting_email'),
                'url'   => '/admin/setting_email.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>',
            ],
            [
                'key'   => 'site_health',
                'perm'  => 'system_maintenance',
                'label' => __('admin_site_health'),
                'url'   => '/admin/site_health.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6-2c0 5-3.438 9.74-9 11-5.562-1.26-9-6-9-11V5l9-3 9 3v5z"></path>',
            ],
            [
                'key'   => 'setting_api',
                'label' => __('admin_setting_api'),
                'url'   => '/admin/setting_api.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path>',
            ],
            [
                'key'         => 'system',
                'perm'        => 'system_maintenance',
                'label'       => __('admin_system_info'),
                'url'         => '/admin/system.php',
                'icon'        => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 3v2m6-2v2M9 19v2m6-2v2M5 9H3m2 6H3m18-6h-2m2 6h-2M7 19h10a2 2 0 002-2V7a2 2 0 00-2-2H7a2 2 0 00-2 2v10a2 2 0 002 2zM9 9h6v6H9V9z"></path>',
                'active_keys' => ['system', 'system_log'],
            ],
            [
                'key'   => 'database',
                'perm'  => 'system_maintenance',
                'label' => __('admin_database'),
                'url'   => '/admin/database.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4m0 5c0 2.21-3.582 4-8 4s-8-1.79-8-4"/>',
            ],
            [
                'key'   => 'recycle',
                // 回收站的可见性不是单个权限键能表达的（横跨五类内容），
                // 用 visible 布尔：一个分类也看不到的人不显示入口，
                // 免得点进去只收获一句「没有操作权限」。
                // function_exists 守卫：本文件在只加载菜单结构的场景（单测、
                // sidebar_menu_api）里不一定引入了 permissions.php
                'visible' => !function_exists('recycleVisibleTypes') || recycleVisibleTypes() !== [],
                'label' => __('admin_recycle_bin'),
                'url'   => '/admin/recycle.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>',
            ],
            [
                'key'   => 'cron',
                'label' => __('admin_cron'),
                'url'   => '/admin/cron.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>',
            ],
            [
                'key'   => 'static_html',
                'label' => __('sh_menu'),
                'url'   => '/admin/static_html.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>',
            ],
            [
                'key'         => 'upgrade',
                'perm'        => 'system_maintenance',
                'label'       => __('admin_upgrade'),
                'url'         => '/admin/upgrade_online.php',
                'icon'        => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path>',
                // 在线升级已并入本页「在线更新」标签；保留 online_upgrade 以兼容旧高亮逻辑
                'active_keys' => ['upgrade', 'online_upgrade'],
            ],
            [
                'key'   => 'support_access',
                'label' => __('support_title'),
                'url'   => '/admin/support_access.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 5.636l-3.536 3.536m0 5.656l3.536 3.536M9.172 9.172L5.636 5.636m3.536 9.192l-3.536 3.536M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-5 0a4 4 0 11-8 0 4 4 0 018 0z"></path>',
            ],
            [
                'key'   => 'license',
                'label' => __('admin_license'),
                'url'   => '/admin/license.php',
                'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path>',
            ],
        ],
    ],
];
