<?php
/** ChannelModel::getNav() 给产品分类节点算地址用；测试只关心节点挂在哪，不关心地址长什么样。 */
declare(strict_types=1);

if (!function_exists('productCategoryUrl')) {
    function productCategoryUrl(array $category): string
    {
        return '/product-category/' . (int) ($category['id'] ?? 0) . '.html';
    }
}
