<?php
/**
 * 结构化产品参数（2.3.4）：参数定义表与已发布参数值表。只建表，不改 products.specs、不转换旧数据、不动角色。
 *
 * - product_spec_defs：全站一份参数定义（代码、类型、单位、各语言名称、选项）。
 * - product_spec_values：只存已发布的值，挂在产品的「规范键」上（translation_group_id 大于 0 用它，否则用产品 id），
 *   选项 / 数值 / 范围 / 是否 由同一产品的各语言版本共用（lang = ''），文本按语言各存一行。
 * - 两张表都不进整站模板的可移植表（site-template-schema 不变），已有整站模板照常导入。
 * - 重复执行安全：已有的表不重建；SQLite 普通索引用 IF NOT EXISTS 补齐（建表中途被打断时也能接着跑）。
 */

declare(strict_types=1);

$specTablesReady = static function (): bool {
    return db()->tableExists('product_spec_defs') && db()->tableExists('product_spec_values');
};

return [
    'id' => '20261201_product_spec_tables',
    'title' => '结构化产品参数',
    'desc' => '新增 product_spec_defs（参数定义）与 product_spec_values（已发布的参数值）两张表，供产品参数表、目录筛选与询盘使用。只建表：原有的产品规格参数（products.specs）不改写、不转换，产品页照旧显示。',
    'title_en' => 'Structured product specifications',
    'title_ja' => '構造化された製品仕様',
    'desc_en' => 'Adds the product_spec_defs (parameter definitions) and product_spec_values (published parameter values) tables used by the product specification table, catalog filters and inquiries. Creates tables only: existing product specifications (products.specs) are not rewritten or converted, and product pages look the same.',
    'desc_ja' => '製品の仕様表・カタログの絞り込み・お問い合わせで使う product_spec_defs（パラメーター定義）と product_spec_values（公開済みのパラメーター値）の 2 テーブルを追加します。テーブルを追加するだけで、既存の製品仕様（products.specs）は書き換え・変換せず、製品ページの表示も変わりません。',
    'check' => $specTablesReady,
    'php' => static function (): string {
        $defs = DB_PREFIX . 'product_spec_defs';
        $values = DB_PREFIX . 'product_spec_values';
        $created = [];
        if (db()->isSqlite()) {
            if (!db()->tableExists('product_spec_defs')) {
                db()->execute("CREATE TABLE \"{$defs}\" (
                    \"id\" INTEGER PRIMARY KEY AUTOINCREMENT, \"code\" TEXT NOT NULL, \"value_type\" TEXT NOT NULL,
                    \"unit\" TEXT NOT NULL DEFAULT '', \"labels\" TEXT NOT NULL, \"options\" TEXT,
                    \"group_code\" TEXT NOT NULL DEFAULT '', \"filterable\" INTEGER NOT NULL DEFAULT 0, \"card\" INTEGER NOT NULL DEFAULT 0,
                    \"translate_rule\" TEXT NOT NULL DEFAULT '', \"sort_order\" INTEGER NOT NULL DEFAULT 0, \"status\" INTEGER NOT NULL DEFAULT 1,
                    \"created_at\" INTEGER NOT NULL DEFAULT 0, \"updated_at\" INTEGER NOT NULL DEFAULT 0)");
                $created[] = 'product_spec_defs';
            }
            db()->execute("CREATE UNIQUE INDEX IF NOT EXISTS \"uk_spec_code_{$defs}\" ON \"{$defs}\" (\"code\")");
            db()->execute("CREATE INDEX IF NOT EXISTS \"idx_spec_status_sort_{$defs}\" ON \"{$defs}\" (\"status\", \"sort_order\")");
            if (!db()->tableExists('product_spec_values')) {
                db()->execute("CREATE TABLE \"{$values}\" (
                    \"id\" INTEGER PRIMARY KEY AUTOINCREMENT, \"product_key\" INTEGER NOT NULL, \"def_id\" INTEGER NOT NULL,
                    \"lang\" TEXT NOT NULL DEFAULT '', \"value_key\" TEXT NOT NULL DEFAULT '', \"value_text\" TEXT NOT NULL DEFAULT '',
                    \"num_min\" REAL, \"num_max\" REAL, \"sort_order\" INTEGER NOT NULL DEFAULT 0, \"updated_at\" INTEGER NOT NULL DEFAULT 0)");
                $created[] = 'product_spec_values';
            }
            db()->execute("CREATE UNIQUE INDEX IF NOT EXISTS \"uk_spec_value_{$values}\" ON \"{$values}\" (\"product_key\", \"def_id\", \"lang\", \"value_key\")");
            db()->execute("CREATE INDEX IF NOT EXISTS \"idx_spec_filter_{$values}\" ON \"{$values}\" (\"def_id\", \"value_key\", \"product_key\")");
            db()->execute("CREATE INDEX IF NOT EXISTS \"idx_spec_num_{$values}\" ON \"{$values}\" (\"def_id\", \"num_min\", \"num_max\")");
            return 'created: ' . ($created === [] ? 'none' : implode(', ', $created));
        }
        // MySQL 的 CREATE TABLE 带全部索引，一条语句建完；IF NOT EXISTS 让重复执行无副作用
        db()->execute("CREATE TABLE IF NOT EXISTS `{$defs}` (
            `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
            `code` varchar(64) NOT NULL,
            `value_type` varchar(16) NOT NULL,
            `unit` varchar(32) NOT NULL DEFAULT '',
            `labels` text NOT NULL,
            `options` mediumtext NULL,
            `group_code` varchar(64) NOT NULL DEFAULT '',
            `filterable` tinyint(1) NOT NULL DEFAULT 0,
            `card` tinyint(1) NOT NULL DEFAULT 0,
            `translate_rule` varchar(16) NOT NULL DEFAULT '',
            `sort_order` int(11) NOT NULL DEFAULT 0,
            `status` tinyint(1) NOT NULL DEFAULT 1,
            `created_at` int(11) UNSIGNED NOT NULL DEFAULT 0,
            `updated_at` int(11) UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_spec_code` (`code`),
            KEY `idx_spec_status_sort` (`status`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='产品参数定义'");
        db()->execute("CREATE TABLE IF NOT EXISTS `{$values}` (
            `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
            `product_key` int(11) UNSIGNED NOT NULL,
            `def_id` int(11) UNSIGNED NOT NULL,
            `lang` varchar(10) NOT NULL DEFAULT '',
            `value_key` varchar(64) NOT NULL DEFAULT '',
            `value_text` varchar(500) NOT NULL DEFAULT '',
            `num_min` decimal(20,6) NULL,
            `num_max` decimal(20,6) NULL,
            `sort_order` int(11) NOT NULL DEFAULT 0,
            `updated_at` int(11) UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_spec_value` (`product_key`, `def_id`, `lang`, `value_key`),
            KEY `idx_spec_filter` (`def_id`, `value_key`, `product_key`),
            KEY `idx_spec_num` (`def_id`, `num_min`, `num_max`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='产品参数值（已发布）'");
        return 'ok';
    },
];
