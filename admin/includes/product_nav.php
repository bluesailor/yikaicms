<?php
declare(strict_types=1);
require_once __DIR__ . '/module_nav.php';

$productNavItems = [];
// A sub-page of a tab (product_specs.php under Settings) names the tab it belongs to.
$productNavCurrent = $productNavActiveRoute ?? basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
foreach ([
    'product' => ['product_tab_list', 'package'],
    'product_category' => ['product_tab_category', 'category'],
    'product_brand' => ['product_tab_brand', 'building-store'],
    'product_tag' => ['product_tab_tag', 'tags'],
    'product_setting' => ['product_tab_setting', 'settings'],
] as $route => [$key, $icon]) {
    if ($route !== 'product' && isEnterpriseContentAdmin()) continue;
    $productNavItems[] = [
        'label' => __($key),
        'url' => '/admin/' . $route . '.php?lang=' . rawurlencode((string) ($_viewLang ?? siteLang())),
        'icon' => $icon,
        'active' => $productNavCurrent === $route . '.php',
        'testid' => 'admin-module-' . $route,
    ];
}
adminModuleStart($productNavItems, __('admin_product'));
