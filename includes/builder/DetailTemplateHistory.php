<?php
/**
 * 产品详情模板的发布历史（2.4.x 执行单第 11 项）。
 *
 * - 每次发布把**刚发布的那份文档**原样存一条（content_revisions，target_type = detail_template）；
 *   模板第一次留历史时，把被替换掉的线上版本也补存一条（升级前发布的模板不至于没有上一版可恢复）。
 * - 恢复 = 把某一条写回**草稿**，不动线上；作者看过再发布（发布又是一条新的历史）。
 * - 每份模板留最近 KEEP 条。连续两次发布内容相同不重复记。
 * - 不加表、不加列：content_revisions 是站点私有表，不进整站模板导出，模板导出包里也没有历史。
 *
 * 快照列里放的就是文档 JSON 本身（不再包一层），恢复出来与当时发布的逐字节相同。
 */

declare(strict_types=1);

final class DetailTemplateHistory
{
    public const TYPE = 'detail_template';
    public const KEEP = 10;

    /** 首期只做产品详情模板 */
    public static function supports(string $templateType): bool
    {
        return $templateType === 'product-detail';
    }

    /**
     * 发布后调用（与发布同一事务；失败就让发布一起失败，不留下没有历史的发布）。
     *
     * @param array<string,mixed> $before 发布前的模板行
     */
    public static function recordPublish(array $before, string $published, int $publishedAt): void
    {
        $id = (int) ($before['id'] ?? 0);
        if ($id <= 0 || !self::supports((string) ($before['type'] ?? '')) || trim($published) === '' || !self::available()) {
            return;
        }
        $name = (string) ($before['name'] ?? '');
        $newest = db()->fetchOne(
            'SELECT id, snapshot FROM ' . self::table() . ' WHERE target_type = ? AND target_id = ? ORDER BY id DESC LIMIT 1',
            [self::TYPE, $id]
        );
        if ($newest === null) {
            $outgoing = (string) ($before['published_data'] ?? '');
            if ((int) ($before['status'] ?? 0) === 1 && trim($outgoing) !== '' && $outgoing !== $published) {
                self::insert($id, $outgoing, $name, 0, '', (int) ($before['published_at'] ?? 0) ?: $publishedAt);
            }
        } elseif ((string) $newest['snapshot'] === $published) {
            return;
        }
        self::insert($id, $published, $name, (int) ($_SESSION['admin_id'] ?? 0), (string) ($_SESSION['admin_username'] ?? ''), $publishedAt);
        $keep = db()->fetchAll(
            'SELECT id FROM ' . self::table() . ' WHERE target_type = ? AND target_id = ? ORDER BY id DESC LIMIT ' . self::KEEP,
            [self::TYPE, $id]
        );
        if (count($keep) === self::KEEP) {
            db()->execute(
                'DELETE FROM ' . self::table() . ' WHERE target_type = ? AND target_id = ? AND id < ?',
                [self::TYPE, $id, (int) end($keep)['id']]
            );
        }
    }

    /**
     * 最近的发布记录，新的在前。current：与线上版本相同；draft：与当前草稿相同。
     *
     * @param array<string,mixed> $row 模板行（含 draft_data、published_data）
     * @return list<array{id:int,created_at:int,admin_name:string,lang:string,current:bool,draft:bool}>
     */
    public static function entries(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0 || !self::supports((string) ($row['type'] ?? '')) || !self::available()) {
            return [];
        }
        $live = (int) ($row['status'] ?? 0) === 1 ? (string) ($row['published_data'] ?? '') : '';
        $draft = (string) ($row['draft_data'] ?? '');
        $entries = [];
        // 同一份内容发布过不止一次时，只有最新的那条标成「线上版本」「当前草稿」
        $liveMarked = false;
        $draftMarked = false;
        foreach (db()->fetchAll(
            'SELECT id, lang, snapshot, admin_name, created_at FROM ' . self::table()
            . ' WHERE target_type = ? AND target_id = ? ORDER BY id DESC LIMIT ' . self::KEEP,
            [self::TYPE, $id]
        ) as $entry) {
            $snapshot = (string) $entry['snapshot'];
            $isLive = !$liveMarked && $live !== '' && $snapshot === $live;
            $isDraft = !$draftMarked && $draft !== '' && $snapshot === $draft;
            $liveMarked = $liveMarked || $isLive;
            $draftMarked = $draftMarked || $isDraft;
            $entries[] = [
                'id' => (int) $entry['id'],
                'created_at' => (int) $entry['created_at'],
                'admin_name' => (string) $entry['admin_name'],
                'lang' => (string) $entry['lang'],
                'current' => $isLive,
                'draft' => $isDraft,
            ];
        }
        return $entries;
    }

    /** 某一条的文档 JSON；不是这份模板的记录就当不存在。 */
    public static function snapshot(int $templateId, int $entryId): ?string
    {
        if ($templateId <= 0 || $entryId <= 0 || !self::available()) {
            return null;
        }
        $snapshot = db()->fetchColumn(
            'SELECT snapshot FROM ' . self::table() . ' WHERE id = ? AND target_type = ? AND target_id = ?',
            [$entryId, self::TYPE, $templateId]
        );
        return is_string($snapshot) && trim($snapshot) !== '' ? $snapshot : null;
    }

    /** 模板删除时一并清掉它的历史。 */
    public static function forget(int $templateId): void
    {
        if ($templateId > 0 && self::available()) {
            db()->execute('DELETE FROM ' . self::table() . ' WHERE target_type = ? AND target_id = ?', [self::TYPE, $templateId]);
        }
    }

    private static function insert(int $templateId, string $document, string $name, int $adminId, string $adminName, int $at): void
    {
        db()->insert('content_revisions', [
            'target_type' => self::TYPE,
            'target_id' => $templateId,
            'lang' => mb_substr(self::scopeLanguage($document), 0, 10),
            'snapshot' => $document,
            'summary' => mb_substr($name, 0, 200),
            'admin_id' => $adminId,
            'admin_name' => mb_substr($adminName, 0, 50),
            'created_at' => $at,
        ]);
    }

    /** 文档作用域里的语言（列表上显示用；取不到就留空）。 */
    private static function scopeLanguage(string $document): string
    {
        $decoded = json_decode($document, true);
        $settings = is_array($decoded) && is_array($decoded['settings'] ?? null) ? $decoded['settings'] : [];
        foreach (['detail_template', 'product_template'] as $key) {
            if (is_array($settings[$key] ?? null) && is_string($settings[$key]['lang'] ?? null) && $settings[$key]['lang'] !== '') {
                return $settings[$key]['lang'];
            }
        }
        return '';
    }

    private static function available(): bool
    {
        return db()->tableExists('content_revisions');
    }

    private static function table(): string
    {
        return DB_PREFIX . 'content_revisions';
    }
}
