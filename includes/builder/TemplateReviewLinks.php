<?php
/**
 * 产品详情模板的客户只读审阅链接（2.4.x 执行单第 12 项）。
 *
 * 一条链接固定三样东西：建链接那一刻的**模板草稿**（整份存下来）、一个**样品产品**、这个样品的**语言**。
 * 之后模板怎么改，这条链接打开的还是当时那份；到期或撤销后一律打不开。
 *
 * - 存在 content_revisions（target_type = tpl_review，target_id = 模板编号）：snapshot 列是草稿文档本身，
 *   summary 列是一小段 JSON（校验值、样品、到期、撤销、备注）。不加表、不加列；这张表不进整站模板导出。
 * - 令牌 = 「记录编号.随机串」，只在创建时给出一次；库里只存它的 HMAC，拿到数据库也还原不出链接。
 * - 链接只能打开 review.php 渲染出来的只读页面：没有后台会话、询价表单不可提交、不进整页缓存。
 * - 样品必须是已上架的产品（访客本来就能看到它的内容）；审阅期间下架了，链接也打不开。
 */

declare(strict_types=1);

final class TemplateReviewLinks
{
    public const TYPE = 'tpl_review';
    /** 可选的有效天数 */
    public const DAYS = [1, 3, 7, 14, 30];
    /** 每份模板同时有效的链接数上限 */
    public const MAX_ACTIVE = 20;
    /** 到期或撤销后还在列表里留多久 */
    private const KEEP_DEAD_SECONDS = 30 * 86400;

    /**
     * 用模板当前**已保存**的草稿建一条链接。
     *
     * @param array<string,mixed> $template 模板行（含 draft_data、published_data）
     * @param array<string,mixed> $product  样品产品行
     * @return array{id:int,token:string,expires_at:int}
     */
    public static function create(array $template, array $product, int $days, string $note = ''): array
    {
        $templateId = (int) ($template['id'] ?? 0);
        if ($templateId <= 0 || (string) ($template['type'] ?? '') !== 'product-detail' || !self::available()) {
            throw new RuntimeException(__('blox_tpl_not_found'));
        }
        if (!self::keyed()) {
            // 站点密钥缺失或太短：令牌的校验值没法可靠计算，宁可不建
            throw new RuntimeException(__('blox_tpl_review_failed'));
        }
        if (!self::productViewable($product)) {
            throw new RuntimeException(__('blox_tpl_review_sample_unpublished'));
        }
        $draft = trim((string) ($template['draft_data'] ?? ''));
        if ($draft === '') {
            $draft = trim((string) ($template['published_data'] ?? ''));
        }
        if ($draft === '') {
            throw new RuntimeException(__('blox_tpl_draft_missing'));
        }
        $now = time();
        self::purge($templateId, $now);
        $active = count(array_filter(self::listFor($templateId, $now), static fn (array $link): bool => $link['active']));
        if ($active >= self::MAX_ACTIVE) {
            throw new RuntimeException(__('blox_tpl_review_too_many', ['n' => (string) self::MAX_ACTIVE]));
        }
        $days = in_array($days, self::DAYS, true) ? $days : 7;
        $secret = bin2hex(random_bytes(24));
        $expiresAt = $now + $days * 86400;
        $id = (int) db()->insert('content_revisions', [
            'target_type' => self::TYPE,
            'target_id' => $templateId,
            'lang' => mb_substr((string) $product['lang'], 0, 10),
            'snapshot' => $draft,
            'summary' => self::encodeMeta([
                'v' => self::verifier($secret),
                'p' => (int) $product['id'],
                'exp' => $expiresAt,
                'rev' => 0,
                'note' => self::cleanNote($note),
            ]),
            'admin_id' => (int) ($_SESSION['admin_id'] ?? 0),
            'admin_name' => mb_substr((string) ($_SESSION['admin_username'] ?? ''), 0, 50),
            'created_at' => $now,
        ]);
        return ['id' => $id, 'token' => $id . '.' . $secret, 'expires_at' => $expiresAt];
    }

    /**
     * 令牌有效（存在、校验值相符、没撤销、没到期）时返回链接固定的内容；否则一律 null，不区分原因。
     *
     * @return array{id:int,template_id:int,product_id:int,lang:string,draft:string,expires_at:int}|null
     */
    public static function resolve(string $token, ?int $now = null): ?array
    {
        if (preg_match('/^([1-9][0-9]{0,9})\.([a-f0-9]{48})$/D', $token, $match) !== 1 || !self::keyed() || !self::available()) {
            return null;
        }
        $row = db()->fetchOne(
            'SELECT id, target_id, lang, snapshot, summary FROM ' . self::table() . ' WHERE id = ? AND target_type = ?',
            [(int) $match[1], self::TYPE]
        );
        $meta = $row === null ? null : self::decodeMeta((string) $row['summary']);
        if ($meta === null || !hash_equals($meta['v'], self::verifier($match[2]))) {
            return null;
        }
        if ($meta['rev'] > 0 || $meta['exp'] <= ($now ?? time()) || trim((string) $row['snapshot']) === '') {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'template_id' => (int) $row['target_id'],
            'product_id' => $meta['p'],
            'lang' => (string) $row['lang'],
            'draft' => (string) $row['snapshot'],
            'expires_at' => $meta['exp'],
        ];
    }

    /**
     * 这份模板的链接，新的在前（不含令牌：令牌只在创建时给出一次）。
     *
     * @return list<array{id:int,product_id:int,lang:string,note:string,admin_name:string,created_at:int,expires_at:int,revoked_at:int,active:bool,current:bool}>
     */
    public static function listFor(int $templateId, ?int $now = null, string $currentDraft = ''): array
    {
        if ($templateId <= 0 || !self::available()) {
            return [];
        }
        $now ??= time();
        $links = [];
        foreach (db()->fetchAll(
            'SELECT id, lang, snapshot, summary, admin_name, created_at FROM ' . self::table()
            . ' WHERE target_type = ? AND target_id = ? ORDER BY id DESC',
            [self::TYPE, $templateId]
        ) as $row) {
            $meta = self::decodeMeta((string) $row['summary']);
            if ($meta === null) {
                continue;
            }
            $links[] = [
                'id' => (int) $row['id'],
                'product_id' => $meta['p'],
                'lang' => (string) $row['lang'],
                'note' => $meta['note'],
                'admin_name' => (string) $row['admin_name'],
                'created_at' => (int) $row['created_at'],
                'expires_at' => $meta['exp'],
                'revoked_at' => $meta['rev'],
                'active' => $meta['rev'] === 0 && $meta['exp'] > $now,
                // 链接固定的内容与模板现在的草稿是否还相同（不同就是「模板后来又改过」）
                'current' => $currentDraft !== '' && (string) $row['snapshot'] === $currentDraft,
            ];
        }
        return $links;
    }

    /** 撤销：立刻失效，不能恢复（要再给客户看就新建一条）。 */
    public static function revoke(int $templateId, int $linkId, ?int $now = null): bool
    {
        if ($templateId <= 0 || $linkId <= 0 || !self::available()) {
            return false;
        }
        $row = db()->fetchOne(
            'SELECT id, summary FROM ' . self::table() . ' WHERE id = ? AND target_type = ? AND target_id = ?',
            [$linkId, self::TYPE, $templateId]
        );
        $meta = $row === null ? null : self::decodeMeta((string) $row['summary']);
        if ($meta === null) {
            return false;
        }
        if ($meta['rev'] === 0) {
            $meta['rev'] = $now ?? time();
            db()->execute('UPDATE ' . self::table() . ' SET summary = ? WHERE id = ?', [self::encodeMeta($meta), $linkId]);
        }
        return true;
    }

    /** 模板删除时一并清掉它的链接。 */
    public static function forget(int $templateId): void
    {
        if ($templateId > 0 && self::available()) {
            db()->execute('DELETE FROM ' . self::table() . ' WHERE target_type = ? AND target_id = ?', [self::TYPE, $templateId]);
        }
    }

    /** 访客本来就能看到的产品才能当审阅样品：已上架、语言是本系统认得的。 @param array<string,mixed> $product */
    public static function productViewable(array $product): bool
    {
        return (int) ($product['id'] ?? 0) > 0 && (int) ($product['status'] ?? 0) === 1
            && LanguageRegistry::has((string) ($product['lang'] ?? ''));
    }

    /** 到期或撤销超过 30 天的记录连同快照一起删掉。 */
    private static function purge(int $templateId, int $now): void
    {
        foreach (self::listFor($templateId, $now) as $link) {
            $deadSince = $link['revoked_at'] > 0 ? min($link['revoked_at'], $link['expires_at']) : $link['expires_at'];
            if (!$link['active'] && $deadSince < $now - self::KEEP_DEAD_SECONDS) {
                db()->execute('DELETE FROM ' . self::table() . ' WHERE id = ? AND target_type = ?', [$link['id'], self::TYPE]);
            }
        }
    }

    private static function keyed(): bool
    {
        return strlen(self::siteKey()) >= 16;
    }

    /** 站点密钥；没有定义（安装不完整）时是空串，keyed() 据此拒绝建链接与验令牌。 */
    private static function siteKey(): string
    {
        return defined('ENCRYPT_KEY') ? (string) constant('ENCRYPT_KEY') : '';
    }

    private static function verifier(string $secret): string
    {
        return hash_hmac('sha256', 'tpl-review-v1|' . $secret, self::siteKey());
    }

    /**
     * 备注只留可见文字、最多 40 字。控制字符和 U+2028/U+2029 在 JSON 里各要转义成 6 个字符，
     * 不去掉的话 summary（varchar 255）在撤销写入 rev 时间戳后会超长：严格模式 MySQL 撤销报错，
     * 非严格模式截断后链接从列表里消失。去掉后最坏情况（40 个引号或反斜杠）整段约 213 字。
     */
    private static function cleanNote(string $note): string
    {
        $note = preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', $note);
        return mb_substr(trim((string) $note), 0, 40);
    }

    /** @param array{v:string,p:int,exp:int,rev:int,note:string} $meta */
    private static function encodeMeta(array $meta): string
    {
        return json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array{v:string,p:int,exp:int,rev:int,note:string}|null */
    private static function decodeMeta(string $summary): ?array
    {
        $meta = json_decode($summary, true);
        if (!is_array($meta) || !is_string($meta['v'] ?? null) || strlen($meta['v']) !== 64) {
            return null;
        }
        return [
            'v' => $meta['v'],
            'p' => (int) ($meta['p'] ?? 0),
            'exp' => (int) ($meta['exp'] ?? 0),
            'rev' => (int) ($meta['rev'] ?? 0),
            'note' => (string) ($meta['note'] ?? ''),
        ];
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
