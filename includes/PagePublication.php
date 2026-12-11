<?php
/**
 * 新建单页在第一次明确发布之前不对外（2.4.0）。
 *
 * 「单页管理 → 新建」与构建器顶栏新建都走 admin/page.php：新页面以隐藏状态（status=0）建立，并在 metas 里
 * 记一个「等待首次发布」标记（不加列：channels 是整站模板的可移植表）。隐藏期间导航、站点地图和公开网址
 * 都不出现这个页面（它们只认 status=1），有权限的编辑仍可在构建器里编辑并用草稿预览查看。
 *
 * 第一次明确发布——构建器里点「发布」，或在单页列表里点「启用」——才把页面设为可见并清掉标记。之后的
 * 草稿保存只写 blox_page_drafts，访客继续看到上一次发布的版本。被人为隐藏的老页面没有这个标记，
 * 构建器发布不会把它重新打开。
 */

declare(strict_types=1);

final class PagePublication
{
    public const META_KEY = '_yk_awaiting_first_publish';
    private const OWNER = 'channel';

    /** 刚建好的单页：保持隐藏，等第一次发布 */
    public static function markNew(int $pageId): void
    {
        if ($pageId > 0) {
            setMeta(self::OWNER, $pageId, self::META_KEY, '1');
        }
    }

    public static function awaitingFirstPublication(int $pageId): bool
    {
        // 只加载了构建器、没加载站点函数库的调用方（部分单元测试与工具脚本）没有元数据可读：视为不在等待
        return $pageId > 0 && function_exists('getMeta')
            && (string) getMeta(self::OWNER, $pageId, self::META_KEY, '') === '1';
    }

    /**
     * 第一次发布：把仍在等待首次发布的单页设为可见。别的页面（含人为隐藏的老页面）不动。
     *
     * @return bool 这次是否是它的首次发布
     */
    public static function publishFirstTime(int $pageId, int $now): bool
    {
        if (!self::awaitingFirstPublication($pageId)) {
            return false;
        }
        channelModel()->updateById($pageId, ['status' => 1, 'updated_at' => $now]);
        delMeta(self::OWNER, $pageId, self::META_KEY);
        return true;
    }

    /** 在单页列表里明确启用或停用：之后由 status 本身决定可见性，不再等待首次发布 */
    public static function settle(int $pageId): void
    {
        if ($pageId > 0) {
            delMeta(self::OWNER, $pageId, self::META_KEY);
        }
    }
}
