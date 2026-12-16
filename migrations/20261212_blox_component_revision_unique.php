<?php
/**
 * 组件修订版本号唯一（2.4.x）：同一组件的同一版本号只能有一份修订快照。
 *
 * - 2.4.0 以前两个管理员同时发布同一母版，可能写出两份同号修订；发布现已串行（BloxComponents::lockForPublish），
 *   这里给 (component_uuid, version) 加唯一索引兜底。
 * - 加索引前先清掉已有的同号重复：每组只留 id 最大的一份——固定在该版本的页面原本取的就是它
 *   （BloxComponents::revisionSnapshot 按 id 倒序取一份），页面显示不变。
 * - 不改表结构、不进整站模板的可移植表（site-template-schema 不变）。
 * - 重复执行安全：已有唯一索引就跳过；旧普通索引被唯一索引取代后删除。
 */

declare(strict_types=1);

$revisionUniqueReady = static function (): bool {
    if (!db()->tableExists('blox_component_revisions')) {
        return false;
    }
    $table = DB_PREFIX . 'blox_component_revisions';
    if (db()->isSqlite()) {
        return db()->fetchColumn(
            "SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = ?",
            ['uk_blox_component_rev_' . $table]
        ) !== false;
    }
    if (!db()->isMysql()) {
        throw new RuntimeException('20261212_blox_component_revision_unique: unsupported database driver ' . db()->getDriver());
    }
    return db()->fetchAll("SHOW INDEX FROM `{$table}` WHERE Key_name = 'uk_blox_component_rev'") !== [];
};

return [
    'id' => '20261212_blox_component_revision_unique',
    'title' => '组件修订版本号唯一',
    'desc' => '给组件修订表的「组件 + 版本号」加唯一索引，防止同一版本号出现两份快照。加索引前清理以往并发发布留下的同号重复修订，每组保留最新写入的一份（固定在该版本的页面本来显示的就是这份），页面显示不变。',
    'title_en' => 'Unique component revision versions',
    'title_ja' => 'コンポーネントのリビジョン番号を一意に',
    'desc_en' => 'Adds a unique index on component + version in the component revision table so one version number can never hold two snapshots. Before adding it, duplicate revisions left by earlier concurrent publishing are cleaned up, keeping the most recently written one in each group (the one pages pinned to that version already show), so pages look the same.',
    'desc_ja' => 'コンポーネントのリビジョンテーブルの「コンポーネント + バージョン番号」に一意インデックスを追加し、同じバージョン番号に 2 つのスナップショットができないようにします。追加の前に、以前の同時公開で残った同じ番号の重複リビジョンを整理し、各組で最後に書き込まれたもの（そのバージョンに固定されたページがすでに表示しているもの）を残すため、ページの表示は変わりません。',
    'check' => $revisionUniqueReady,
    'php' => static function () use ($revisionUniqueReady): string {
        if ($revisionUniqueReady()) {
            return '唯一索引已存在';
        }
        if (!db()->tableExists('blox_component_revisions')) {
            throw new RuntimeException('blox_component_revisions 表不存在，请先执行 20261007_blox_components');
        }
        $table = DB_PREFIX . 'blox_component_revisions';
        if (db()->isSqlite()) {
            $removed = db()->execute(
                "DELETE FROM \"{$table}\" WHERE EXISTS (SELECT 1 FROM \"{$table}\" AS newer"
                . " WHERE newer.component_uuid = \"{$table}\".component_uuid AND newer.version = \"{$table}\".version"
                . " AND newer.id > \"{$table}\".id)"
            );
            db()->execute("CREATE UNIQUE INDEX IF NOT EXISTS \"uk_blox_component_rev_{$table}\" ON \"{$table}\" (\"component_uuid\", \"version\")");
            db()->execute("DROP INDEX IF EXISTS \"idx_blox_component_rev_{$table}\"");
        } else {
            // 只支持 MySQL（check 已拒绝其它驱动）。MySQL 不允许 DELETE 的子查询引用目标表，改用自连接
            $removed = db()->execute(
                "DELETE older FROM `{$table}` older JOIN `{$table}` newer"
                . ' ON newer.component_uuid = older.component_uuid AND newer.version = older.version AND newer.id > older.id'
            );
            $hasOld = db()->fetchAll("SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_blox_component_rev'") !== [];
            db()->execute(
                "ALTER TABLE `{$table}` ADD UNIQUE KEY `uk_blox_component_rev` (`component_uuid`, `version`)"
                . ($hasOld ? ', DROP INDEX `idx_blox_component_rev`' : '')
            );
        }
        return $removed > 0 ? '已清理 ' . $removed . ' 份同号重复修订并加唯一索引' : '已加唯一索引';
    },
];
