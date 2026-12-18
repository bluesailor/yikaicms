<?php
/**
 * AI 提案「操作名」列加宽（2.4.x）：ai_proposal_items.operation 与 ai_change_log.operation 在 MySQL 上是 varchar(10)，
 * 产品文案提案写入的 product_update 有 14 个字符。严格模式下提案与应用都报 1406 Data too long；
 * 非严格模式下被截成 product_up，审核页认不出是产品提案。
 *
 * - 只动 MySQL：SQLite 与 PostgreSQL 原型这两列都是 TEXT，没有长度限制，check 直接视为已应用。
 * - 只加宽、不收窄：已经 >= 32 的列不动（站长手工改过的更宽定义保留）。字符集、排序规则、可否为空、默认值、注释照原样带上（取自 SHOW CREATE TABLE）。
 * - 两列各自判断，只加宽了一列时重跑会补另一列；整表数据保留。
 * - 非严格模式留下的截断值 product_up 改回 product_update（它只可能来自产品提案）。
 * - 不进整站模板的可移植表，不加列。
 */

declare(strict_types=1);

$aiOperationWidth = 32;
$aiOperationTables = ['ai_proposal_items', 'ai_change_log'];

/** @return array<string,mixed>|null 列定义；表或列不存在时为 null */
$aiOperationColumn = static function (string $table): ?array {
    return db()->fetchOne(
        'SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH'
        . ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [DB_PREFIX . $table, 'operation']
    );
};

$aiOperationReady = static function () use ($aiOperationColumn, $aiOperationTables, $aiOperationWidth): bool {
    if (!db()->isMysql()) {
        return true;
    }
    foreach ($aiOperationTables as $table) {
        $column = $aiOperationColumn($table);
        if ($column === null || (int) ($column['CHARACTER_MAXIMUM_LENGTH'] ?? 0) < $aiOperationWidth) {
            return false;
        }
        if (db()->fetchColumn('SELECT 1 FROM `' . DB_PREFIX . $table . "` WHERE `operation` = 'product_up' LIMIT 1") !== false) {
            return false;
        }
    }
    return true;
};

return [
    'id' => '20261219_ai_operation_width',
    'title' => 'AI 提案操作名列加宽',
    'desc' => '把 AI 提案项与 AI 变更日志的「操作名」列在 MySQL 上加宽到 32 个字符，修复外部 AI 客户端提交产品文案提案、以及在后台应用这类提案时的「Data too long」错误。只加宽不收窄，已有数据保留；以前被截断成 product_up 的记录改回 product_update。SQLite 站点无需改动。',
    'title_en' => 'Wider operation column for AI proposals',
    'title_ja' => 'AI 提案の操作名列を拡張',
    'desc_en' => 'Widens the operation column of AI proposal items and the AI change log to 32 characters on MySQL. This fixes the "Data too long" error when an external AI client proposes product copy, and when such a proposal is applied in the admin. Columns are only widened, never narrowed, and existing data is kept; records previously cut to product_up are restored to product_update. SQLite sites need no change.',
    'desc_ja' => 'MySQL で AI 提案項目と AI 変更ログの「操作名」列を 32 文字に拡張し、外部 AI クライアントが製品の文案を提案したときと、その提案を管理画面で適用したときの「Data too long」エラーを解消します。列は拡張のみで縮小はせず、既存のデータは保持します。以前 product_up に切り詰められたレコードは product_update に戻します。SQLite のサイトでは変更はありません。',
    'check' => $aiOperationReady,
    'php' => static function () use ($aiOperationReady, $aiOperationColumn, $aiOperationTables, $aiOperationWidth): string {
        if ($aiOperationReady()) {
            return '无需改动';
        }
        $done = [];
        foreach ($aiOperationTables as $table) {
            $column = $aiOperationColumn($table);
            if ($column === null) {
                throw new RuntimeException($table . '.operation 不存在，请先执行 20261031_ai_proposals');
            }
            if ((int) ($column['CHARACTER_MAXIMUM_LENGTH'] ?? 0) < $aiOperationWidth) {
                // 列的其余定义（字符集、排序规则、可否为空、默认值、注释）原样取自 SHOW CREATE TABLE，只换长度：
                // information_schema 的 COLUMN_DEFAULT 在 MariaDB 上带引号，在 MySQL 上不带，拼回去容易改坏默认值。
                $create = db()->fetchOne('SHOW CREATE TABLE `' . DB_PREFIX . $table . '`');
                $sql = is_array($create) ? (string) (array_values($create)[1] ?? '') : '';
                if (preg_match('/^\s*`operation`\s+((?:var)?char)\(\d+\)(.*?),?\s*$/mi', $sql, $m) !== 1) {
                    throw new RuntimeException($table . '.operation 的列定义无法识别');
                }
                $definition = strtolower($m[1]) . '(' . $aiOperationWidth . ')' . rtrim($m[2]);
                db()->execute('ALTER TABLE `' . DB_PREFIX . $table . '` MODIFY `operation` ' . $definition);
                $done[] = $table . '.operation → ' . $definition;
            }
            $restored = db()->execute('UPDATE `' . DB_PREFIX . $table . "` SET `operation` = 'product_update' WHERE `operation` = 'product_up'");
            if ($restored > 0) {
                $done[] = $table . ': ' . $restored . ' 条 product_up 改回 product_update';
            }
        }
        return $done === [] ? '无需改动' : implode('；', $done);
    },
];
