<?php
/**
 * 整站模板里的结构化产品参数（2.3.3）：manifest 的 core_data.product_specs 区块。
 *
 * - 两张参数表不是可移植表（SiteTemplateData::TABLES 与 site-template-schema 不变），所以已有的整站模板照常导入。
 * - 站里有参数定义时才导出这个区块，manifest 版本记为 3；没有定义的站导出的包与 2.3.2 完全相同（版本 1 / 2）。
 * - 区块是带版本的契约 {contract, schema:{version, sha256}, payload}；sha256 是 payload 规范 JSON 的摘要。
 *   未知的区块、更高的契约版本拒绝（st_schema：后台显示「与本站版本或数据结构不一致……请更新本站」，即「由更新的 CMS 制作」）；
 *   摘要不符、引用不存在、值不合法拒绝（st_invalid：「模板包无法读取或内容不完整」）——都在任何写入之前。
 *   设计稿 §4.2 写的是 st_invalid 加「更新的 CMS 制作」提示；那条提示正是 st_schema 现有的文案，所以按提示的意图用 st_schema。
 * - 定义不带 id（也不带 created_at / updated_at）：按 code 识别，值用 def = code 引用，导入时由目标站分配新 id。
 *   设计稿 §4.1「all columns except id … plus "id"」前后矛盾，契约以这里为准。
 * - 值只导出包内产品（已发布、未删除）的值；product_key 是包内产品的规范键（导入保留产品 id）。
 *   旧规格行的对应关系（metas spec_legacy_map）随 metas 表走。
 * - 导入在整站导入的同一事务里先清空两张表再写入包里的参数：被替换的产品目录上的参数一并清掉，失败时与目录一起回滚。
 */

declare(strict_types=1);

require_once __DIR__ . '/ProductSpecs.php';

final class SiteTemplateProductSpecs
{
    public const KEY = 'product_specs';
    public const CONTRACT = 'yikaicms.product-specs';
    public const VERSION = 1;
    public const MANIFEST_VERSION = 3;
    public const MAX_VALUES = 200000;

    /**
     * 导出区块；站里没有任何参数定义（或表还没建）时返回 null，包保持原格式。
     *
     * @param array<string,mixed> $data SiteTemplateData::snapshot(true) 的导出数据（只含已发布、未删除的产品）
     * @return null|array{contract:string,schema:array{version:int,sha256:string},payload:array}
     */
    public static function export(array $data): ?array
    {
        if (!ProductSpecValues::ready()) return null;
        $prefix = DB_PREFIX;
        $defs = db()->fetchAll("SELECT * FROM {$prefix}product_spec_defs ORDER BY sort_order, id");
        if ($defs === []) return null;
        $codes = [];
        $definitions = [];
        foreach ($defs as $row) {
            $codes[(int) $row['id']] = (string) $row['code'];
            $definitions[] = [
                'code' => (string) $row['code'], 'value_type' => (string) $row['value_type'], 'unit' => (string) $row['unit'],
                'labels' => self::jsonObject($row['labels']), 'options' => self::jsonList($row['options'] ?? ''),
                'group_code' => (string) $row['group_code'], 'filterable' => (int) $row['filterable'], 'card' => (int) $row['card'],
                'translate_rule' => (string) $row['translate_rule'], 'sort_order' => (int) $row['sort_order'], 'status' => (int) $row['status'],
            ];
        }
        $groups = self::groups($data);
        $values = [];
        foreach (db()->fetchAll("SELECT * FROM {$prefix}product_spec_values ORDER BY product_key, def_id, lang, value_key") as $row) {
            $key = (int) $row['product_key'];
            if (!isset($groups[$key], $codes[(int) $row['def_id']])) continue;
            if ((string) $row['lang'] !== '' && !isset($groups[$key][(string) $row['lang']])) continue;
            $values[] = [
                'product_key' => $key, 'def' => $codes[(int) $row['def_id']], 'lang' => (string) $row['lang'],
                'value_key' => (string) $row['value_key'], 'value_text' => (string) $row['value_text'],
                'num_min' => $row['num_min'] === null ? null : ProductSpecValues::canonicalNumber($row['num_min']),
                'num_max' => $row['num_max'] === null ? null : ProductSpecValues::canonicalNumber($row['num_max']),
                'sort_order' => (int) $row['sort_order'],
            ];
        }
        $payload = ['definitions' => $definitions, 'values' => $values];
        return ['contract' => self::CONTRACT, 'schema' => ['version' => self::VERSION, 'sha256' => self::checksum($payload)], 'payload' => $payload];
    }

    /** payload 规范 JSON 的摘要：键排序、空数组统一写成 []，与 JSON 往返无关 */
    public static function checksum(mixed $payload): string
    {
        return hash('sha256', json_encode(self::canonical($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * 校验 manifest 的 core_data 与版本号，返回包里的参数（没有区块时 null）。只读，不碰数据库里的参数表。
     *
     * @param array<string,mixed> $manifest
     * @return null|array{definitions:list<array<string,mixed>>,values:list<array<string,mixed>>}
     */
    public static function validate(array $manifest): ?array
    {
        $version = $manifest['version'] ?? 0;
        if (!array_key_exists('core_data', $manifest)) {
            if ($version === self::MANIFEST_VERSION) throw new RuntimeException('st_invalid');
            return null;
        }
        $core = $manifest['core_data'];
        if ($version !== self::MANIFEST_VERSION || !is_array($core) || $core === [] || array_is_list($core)) throw new RuntimeException('st_invalid');
        // 本版本只认识 product_specs：更新的 CMS 加的区块不能被静默丢掉
        if (array_keys($core) !== [self::KEY]) throw new RuntimeException('st_schema');
        $block = $core[self::KEY];
        if (!is_array($block) || ($block['contract'] ?? null) !== self::CONTRACT || !is_array($block['schema'] ?? null)) throw new RuntimeException('st_invalid');
        if (!is_int($block['schema']['version'] ?? null)) throw new RuntimeException('st_invalid');
        if ($block['schema']['version'] !== self::VERSION) throw new RuntimeException('st_schema');
        $payload = $block['payload'] ?? null;
        $digest = $block['schema']['sha256'] ?? null;
        if (!is_array($payload) || !is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1
            || !hash_equals($digest, self::checksum($payload))) throw new RuntimeException('st_invalid');
        if (array_keys($payload) !== ['definitions', 'values'] || !is_array($payload['definitions']) || !array_is_list($payload['definitions'])
            || !is_array($payload['values']) || !array_is_list($payload['values'])) throw new RuntimeException('st_invalid');
        if ($payload['definitions'] === [] || count($payload['definitions']) > ProductSpecDefs::MAX_DEFINITIONS
            || count($payload['values']) > self::MAX_VALUES) throw new RuntimeException('st_invalid');

        $definitions = [];
        foreach ($payload['definitions'] as $input) {
            if (!is_array($input)) throw new RuntimeException('st_invalid');
            try {
                $row = ProductSpecDefs::normalize($input);
            } catch (ProductSpecError) {
                throw new RuntimeException('st_invalid');
            }
            if (isset($definitions[$row['code']])) throw new RuntimeException('st_invalid');
            $definitions[$row['code']] = $row;
        }
        $groups = self::groups(is_array($manifest['data'] ?? null) ? $manifest['data'] : []);
        $values = [];
        $seen = [];
        foreach ($payload['values'] as $item) {
            if (!is_array($item) || !is_int($item['product_key'] ?? null) || !is_string($item['def'] ?? null)) throw new RuntimeException('st_invalid');
            $key = $item['product_key'];
            $def = $definitions[$item['def']] ?? null;
            $lang = $item['lang'] ?? null;
            // 引用：参数必须在包里定义，产品键必须是包内某个产品的规范键，文本值的语言必须是该产品组里的一个语言
            if ($def === null || !isset($groups[$key]) || !is_string($lang) || ($lang !== '' && !isset($groups[$key][$lang]))) {
                throw new RuntimeException('st_invalid');
            }
            $entry = ['def' => $item['def'], 'lang' => $lang, 'key' => $item['value_key'] ?? null, 'text' => $item['value_text'] ?? null,
                'min' => $item['num_min'] ?? null, 'max' => $item['num_max'] ?? null, 'sort' => $item['sort_order'] ?? null];
            if (!is_string($entry['key']) || !is_string($entry['text']) || !is_int($entry['sort'])
                || ($entry['min'] !== null && !is_string($entry['min'])) || ($entry['max'] !== null && !is_string($entry['max']))) {
                throw new RuntimeException('st_invalid');
            }
            try {
                $checked = ProductSpecValues::checkAgainst($def, $entry);
            } catch (ProductSpecError) {
                throw new RuntimeException('st_invalid');
            }
            $id = $key . "\0" . $item['def'] . "\0" . $lang . "\0" . $entry['key'];
            if (isset($seen[$id])) throw new RuntimeException('st_invalid');
            $seen[$id] = true;
            $values[] = ['product_key' => $key] + $checked;
        }
        // 单值类型（数值、范围、是否、某语言的文本）每个产品只能有一条
        $single = [];
        foreach ($values as $value) {
            if ($definitions[$value['def']]['value_type'] === 'option') continue;
            $id = $value['product_key'] . "\0" . $value['def'] . "\0" . $value['lang'];
            if (isset($single[$id])) throw new RuntimeException('st_invalid');
            $single[$id] = true;
        }
        return ['definitions' => array_values($definitions), 'values' => $values];
    }

    /** 两张表的现有行（导入前记入日志，撤销导入时原样放回） @return array{defs:list<array>,values:list<array>} */
    public static function backup(): array
    {
        if (!ProductSpecValues::ready()) return ['defs' => [], 'values' => []];
        $prefix = DB_PREFIX;
        return ['defs' => db()->fetchAll("SELECT * FROM {$prefix}product_spec_defs ORDER BY id"),
            'values' => db()->fetchAll("SELECT * FROM {$prefix}product_spec_values ORDER BY id")];
    }

    /** @param array{defs?:mixed,values?:mixed} $backup */
    public static function restoreBackup(array $backup): void
    {
        if (!ProductSpecValues::ready()) return;
        self::clear();
        foreach (['product_spec_defs' => $backup['defs'] ?? [], 'product_spec_values' => $backup['values'] ?? []] as $table => $rows) {
            foreach (is_array($rows) ? $rows : [] as $row) if (is_array($row)) db()->insert($table, $row);
        }
        ProductSpecDefs::forget();
    }

    /**
     * 在整站导入的事务里调用：清空两张表，再写入包里（已校验）的参数。没有区块的包（2.3.2 及更早做的）只清空。
     *
     * @param null|array{definitions:list<array<string,mixed>>,values:list<array<string,mixed>>} $specs validate() 的结果
     */
    public static function replace(?array $specs): void
    {
        if (!ProductSpecValues::ready()) {
            if ($specs !== null) throw new RuntimeException('st_schema');
            return;
        }
        self::clear();
        if ($specs === null) {
            ProductSpecDefs::forget();
            return;
        }
        $now = time();
        $ids = [];
        foreach ($specs['definitions'] as $row) {
            $ids[$row['code']] = (int) db()->insert('product_spec_defs', $row + ['created_at' => $now, 'updated_at' => $now]);
        }
        foreach ($specs['values'] as $value) {
            db()->insert('product_spec_values', [
                'product_key' => $value['product_key'], 'def_id' => $ids[$value['def']], 'lang' => $value['lang'],
                'value_key' => $value['key'], 'value_text' => $value['text'], 'num_min' => $value['min'], 'num_max' => $value['max'],
                'sort_order' => $value['sort'], 'updated_at' => $now,
            ]);
        }
        ProductSpecDefs::forget();
    }

    private static function clear(): void
    {
        db()->execute('DELETE FROM ' . DB_PREFIX . 'product_spec_values');
        db()->execute('DELETE FROM ' . DB_PREFIX . 'product_spec_defs');
    }

    /** @return array<int,array<string,true>> 包内产品的规范键 => 该组里出现的语言 */
    private static function groups(array $data): array
    {
        $groups = [];
        foreach (is_array($data['tables']['products'] ?? null) ? $data['tables']['products'] : [] as $product) {
            if (!is_array($product) || !isset($product['id'])) continue;
            $key = ProductSpecValues::productKey($product);
            $groups[$key][(string) ($product['lang'] ?? '')] = true;
        }
        return $groups;
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        return array_map(self::canonical(...), $value);
    }

    /** @return array<string,string> */
    private static function jsonObject(mixed $raw): array
    {
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @return list<array<string,mixed>> */
    private static function jsonList(mixed $raw): array
    {
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
    }
}
