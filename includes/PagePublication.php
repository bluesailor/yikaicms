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
 *
 * 2.4.x：凡是人对单页可见性做的明确决定，都要清掉标记，否则之后构建器的第一次发布会把人为停用的页面重新打开：
 *   - 单页列表的「启用 / 停用」（admin/page.php toggle_status）；
 *   - 栏目管理的状态开关（admin/channel.php toggle，field=status，含对仍在等待的页面再点一次「停用」）；
 *   - 栏目设置表单里**改变了**状态（admin/channel.php save）；状态没变的保存（改名、改 SEO……）不算决定，
 *     仍在等待的页面继续等第一次发布；把单页改成别的类型也清掉标记，改回单页时不会残留；
 *   - 译文中心批量发布审过的单页译文（TranslationPublish 的默认发布动作）。
 * 导航、首页开关不是可见性决定；自动翻译写草稿（status=0）也不是。决定走 decide()：与构建器发布锁同一栏目行，
 * 状态写入与清标记在同一事务里，写失败时标记不动。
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

    /** 第一次发布：把仍在等待首次发布的单页设为可见。别的页面（含人为隐藏的老页面）不动。 */
    public static function publishFirstTime(int $pageId, int $now): void
    {
        if (!self::awaitingFirstPublication($pageId)) {
            return;
        }
        channelModel()->updateById($pageId, ['status' => 1, 'updated_at' => $now]);
        delMeta(self::OWNER, $pageId, self::META_KEY);
    }

    /** 在单页列表里明确启用或停用：之后由 status 本身决定可见性，不再等待首次发布 */
    public static function settle(int $pageId): void
    {
        if ($pageId > 0) {
            delMeta(self::OWNER, $pageId, self::META_KEY);
        }
    }

    /**
     * 一次明确的可见性决定：锁住栏目行，执行 $write（写 status），再清掉标记，三者同一事务。
     *
     * 构建器发布（PageBloxDocument::saveAndPublish → publishFirstTime）锁的是同一行（BloxDocumentWriteLock::channel），
     * 两者因此串行：先停用后发布，发布在锁内读到的已是「没有标记」，不会把页面重新打开；先发布后停用，停用是最后的决定。
     * $write 抛错时整体回滚，标记保留。调用方已开事务时并入（PDO 不支持嵌套事务）。
     *
     * @template T
     * @param callable():T $write
     * @return T
     */
    public static function decide(int $pageId, callable $write): mixed
    {
        $database = db();
        $own = !$database->getPdo()->inTransaction();
        if ($own) {
            $database->beginTransaction();
        }
        try {
            self::lockChannel($pageId);
            $result = $write();
            // 不走 delMeta()：它吞掉异常，清标记失败时这里必须回滚，不能留下「状态已改、标记还在」
            if ($pageId > 0 && $database->tableExists('metas')) {
                metaModel()->del(self::OWNER, $pageId, self::META_KEY);
            }
            if ($own) {
                $database->commit();
            }
            return $result;
        } catch (Throwable $error) {
            if ($own && $database->getPdo()->inTransaction()) {
                $database->rollback();
            }
            throw $error;
        }
    }

    /** 与 BloxDocumentWriteLock::lockRow('channels', 'id', …) 同一把锁（同样的语句），两边才会串行 */
    private static function lockChannel(int $pageId): void
    {
        if ($pageId <= 0) {
            return;
        }
        if (db()->isSqlite()) {
            // SQLite 延迟事务的读取不加锁；一次无害写入拿到保留锁，其它写事务在此等待
            db()->execute('UPDATE ' . DB_PREFIX . 'channels SET id = id WHERE id = ?', [$pageId]);
            return;
        }
        db()->fetchAll('SELECT id FROM ' . DB_PREFIX . 'channels WHERE id = ? FOR UPDATE', [$pageId]);
    }
}
