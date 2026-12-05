<?php
/**
 * 结构化产品参数（2.3.4）：参数定义与已发布参数值。
 *
 * - 定义全站一份（不分语言），名称与选项名称按语言存在 JSON 里。
 * - 值挂在产品的规范键上（translation_group_id 大于 0 用它，否则用产品 id）：
 *   选项 / 数值 / 范围 / 是否 由各语言版本共用（lang = ''），文本按语言各存一行。
 * - 草稿与历史快照里的值用「条目」表示（见 ProductSpecValues::entry()），按参数代码而不是定义 id 记录，
 *   参数代码一旦有值就不能再改。
 * - 旧的 products.specs 不在这里读写。
 */

declare(strict_types=1);

/** 校验失败：消息是语言键，$specCode 是出错的参数代码（定义级错误为空）。 */
final class ProductSpecError extends InvalidArgumentException
{
    public function __construct(string $key, public readonly string $specCode = '')
    {
        parent::__construct($key);
    }

    /** 给编辑者看的提示：「参数名：原因」，参数名按 $lang 取（没有定义时用代码） */
    public function display(string $lang): string
    {
        $message = __($this->getMessage());
        if ($this->specCode === '') return $message;
        $def = ProductSpecValues::ready() ? ProductSpecDefs::findByCode($this->specCode) : null;
        $name = $def ? ProductSpecDefs::label($def, $lang) : $this->specCode;
        // message first, so a user-entered label is never scanned for placeholders
        return __('pspec_named_error', ['message' => $message, 'name' => $name]);
    }
}

final class ProductSpecDefs
{
    public const TYPES = ['option', 'number', 'range', 'bool', 'text'];
    public const FILTERABLE_TYPES = ['option', 'number', 'range', 'bool'];
    /** 翻译规则（2.4.0，见 ProductSpecTranslation）：'' 未设置（与 2.3.4 相同）、keep 原样保留、label 只翻名称、value 翻译值 */
    public const TRANSLATE_RULES = ['', 'keep', 'label', 'value'];
    public const MAX_DEFINITIONS = 200;
    public const MAX_OPTIONS = 200;
    public const MAX_LABEL = 100;
    public const MAX_UNIT = 32;
    public const CODE_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/D';
    public const OPTION_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/D';
    private const LANG_PATTERN = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/D';

    /** @var array<int,array<string,mixed>>|null */
    private static ?array $cache = null;
    /** 本进程读定义表失败过（表还没建）：目录不再重试 */
    private static bool $unavailable = false;

    /** @return array<int,array<string,mixed>> 全部定义（id => 定义），按 sort_order、id 排序 */
    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            $rows = db()->fetchAll('SELECT * FROM ' . DB_PREFIX . 'product_spec_defs ORDER BY sort_order, id');
            foreach ($rows as $row) {
                self::$cache[(int) $row['id']] = self::decode($row);
            }
        }
        return self::$cache;
    }

    /** @return array<string,array<string,mixed>> 代码 => 定义 */
    public static function byCode(): array
    {
        $out = [];
        foreach (self::all() as $def) {
            $out[$def['code']] = $def;
        }
        return $out;
    }

    /**
     * 产品目录可用的筛选参数（启用且勾了「可筛选」）：代码 => 定义，按定义顺序。
     * 目录每个请求都会走到这里：只读一次定义表（与 all() 共用缓存），不先查表是否存在（那是两条查询）；
     * 文件已更新、迁移还没跑时读表失败，按「没有筛选参数」处理，目录照 2.3.2 工作。
     *
     * @return array<string,array<string,mixed>>
     */
    public static function filterable(): array
    {
        if (self::$unavailable) return [];
        try {
            $out = [];
            foreach (self::all() as $def) {
                if ((int) $def['status'] === 1 && (int) $def['filterable'] === 1 && in_array($def['value_type'], self::FILTERABLE_TYPES, true)) {
                    $out[(string) $def['code']] = $def;
                }
            }
            return $out;
        } catch (\Throwable) {
            self::$unavailable = true;
            return [];
        }
    }

    /**
     * 产品卡片上显示的参数（启用且勾了「卡片显示」）：id => 定义，按定义顺序。与 filterable() 同一缓存与容错：
     * 表还没建时返回 []，卡片照 2.3.2 输出。
     *
     * @return array<int,array<string,mixed>>
     */
    public static function cardDefs(): array
    {
        if (self::$unavailable) return [];
        try {
            $out = [];
            foreach (self::all() as $id => $def) {
                if ((int) $def['status'] === 1 && (int) $def['card'] === 1) $out[$id] = $def;
            }
            return $out;
        } catch (\Throwable) {
            self::$unavailable = true;
            return [];
        }
    }

    public static function find(int $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    public static function findByCode(string $code): ?array
    {
        return self::byCode()[$code] ?? null;
    }

    /** 本进程缓存作废（定义改动后、或测试切换数据库时） */
    public static function forget(): void
    {
        self::$cache = null;
        self::$unavailable = false;
    }

    /**
     * 校验并规范化一条定义的输入，返回可写库的列（不含 id、时间）。不查库，不检查「已在使用」。
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function normalize(array $input): array
    {
        $code = is_string($input['code'] ?? null) ? trim($input['code']) : '';
        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new ProductSpecError('spec_def_code_invalid', $code);
        }
        $type = (string) ($input['value_type'] ?? '');
        if (!in_array($type, self::TYPES, true)) {
            throw new ProductSpecError('spec_def_type_invalid', $code);
        }
        $unit = self::cleanText($input['unit'] ?? '');
        if (mb_strlen($unit) > self::MAX_UNIT || ($unit !== '' && preg_match('/^[+\-.\d]/u', $unit) === 1)) {
            throw new ProductSpecError('spec_def_unit_invalid', $code);
        }
        $labels = self::labels($input['labels'] ?? [], $code);
        $options = null;
        if ($type === 'option') {
            $options = self::options($input['options'] ?? null, $code);
        } elseif (!empty($input['options'])) {
            throw new ProductSpecError('spec_def_options_invalid', $code);
        }
        $group = is_string($input['group_code'] ?? null) ? trim($input['group_code']) : '';
        if ($group !== '' && preg_match(self::CODE_PATTERN, $group) !== 1) {
            throw new ProductSpecError('spec_def_group_invalid', $code);
        }
        $filterable = self::flag($input['filterable'] ?? 0);
        if ($filterable === 1 && !in_array($type, self::FILTERABLE_TYPES, true)) {
            throw new ProductSpecError('spec_def_filterable_invalid', $code);
        }
        $rule = (string) ($input['translate_rule'] ?? '');
        if (!in_array($rule, self::TRANSLATE_RULES, true)) {
            throw new ProductSpecError('spec_def_translate_rule_invalid', $code);
        }
        $sort = $input['sort_order'] ?? 0;
        if (!is_int($sort) && !(is_string($sort) && preg_match('/^-?\d{1,9}$/D', $sort) === 1)) {
            throw new ProductSpecError('spec_def_sort_invalid', $code);
        }
        return [
            'code' => $code,
            'value_type' => $type,
            'unit' => $unit,
            'labels' => self::json($labels),
            'options' => $options === null ? null : self::json($options),
            'group_code' => $group,
            'filterable' => $filterable,
            'card' => self::flag($input['card'] ?? 0),
            'translate_rule' => $rule,
            'sort_order' => (int) $sort,
            'status' => self::flag($input['status'] ?? 1),
        ];
    }

    /** @param array<string,mixed> $input */
    public static function create(array $input): int
    {
        $row = self::normalize($input);
        $prefix = DB_PREFIX;
        if ((int) db()->fetchColumn("SELECT COUNT(*) FROM {$prefix}product_spec_defs") >= self::MAX_DEFINITIONS) {
            throw new ProductSpecError('spec_def_limit', $row['code']);
        }
        if (db()->fetchColumn("SELECT id FROM {$prefix}product_spec_defs WHERE code = ?", [$row['code']]) !== false) {
            throw new ProductSpecError('spec_def_code_taken', $row['code']);
        }
        $now = time();
        $id = (int) db()->insert('product_spec_defs', $row + ['created_at' => $now, 'updated_at' => $now]);
        self::changed();
        return $id;
    }

    /**
     * 改定义。名称、选项名称、单位、排序、可筛选、卡片显示都不碰值；
     * 有值时不能改代码、不能改类型、不能删正在用的选项。
     *
     * @param array<string,mixed> $input
     */
    public static function update(int $id, array $input): void
    {
        $prefix = DB_PREFIX;
        $current = db()->fetchOne("SELECT * FROM {$prefix}product_spec_defs WHERE id = ?", [$id]);
        if (!$current) {
            throw new ProductSpecError('spec_def_missing');
        }
        $current = self::decode($current);
        $row = self::normalize($input);
        $used = self::usage($id);
        if ($row['code'] !== $current['code']) {
            if ($used > 0) throw new ProductSpecError('spec_def_code_locked', $current['code']);
            if (db()->fetchColumn("SELECT id FROM {$prefix}product_spec_defs WHERE code = ? AND id <> ?", [$row['code'], $id]) !== false) {
                throw new ProductSpecError('spec_def_code_taken', $row['code']);
            }
        }
        if ($row['value_type'] !== $current['value_type'] && $used > 0) {
            throw new ProductSpecError('spec_def_type_locked', $current['code']);
        }
        if ($current['value_type'] === 'option' && $row['value_type'] === 'option') {
            $kept = array_column(json_decode((string) $row['options'], true), 'code');
            foreach (self::optionUsage($id) as $option => $count) {
                if ($count > 0 && !in_array((string) $option, $kept, true)) {
                    throw new ProductSpecError('spec_def_option_in_use', $current['code']);
                }
            }
        }
        db()->update('product_spec_defs', $row + ['updated_at' => time()], 'id = ?', [$id]);
        self::changed();
    }

    /** 停用 / 启用：只改 status，值一条不动 */
    public static function setStatus(int $id, bool $enabled): void
    {
        if (!self::find($id)) {
            throw new ProductSpecError('spec_def_missing');
        }
        db()->update('product_spec_defs', ['status' => $enabled ? 1 : 0, 'updated_at' => time()], 'id = ?', [$id]);
        self::changed();
    }

    /** 只有没有任何值时才能删；有值时请停用（status = 0），值保留 */
    public static function delete(int $id): void
    {
        $def = self::find($id);
        if (!$def) {
            throw new ProductSpecError('spec_def_missing');
        }
        if (self::usage($id) > 0) {
            throw new ProductSpecError('spec_def_in_use', $def['code']);
        }
        db()->delete('product_spec_defs', 'id = ?', [$id]);
        self::changed();
    }

    /** 用到这个定义的产品数（按规范键计，同一产品的各语言版本算一个） */
    public static function usage(int $id): int
    {
        return (int) db()->fetchColumn('SELECT COUNT(DISTINCT product_key) FROM ' . DB_PREFIX . 'product_spec_values WHERE def_id = ?', [$id]);
    }

    /** @return array<int,int> 定义 id => 用到它的产品数（一次查询，定义列表用） */
    public static function usageCounts(): array
    {
        $out = [];
        foreach (db()->fetchAll('SELECT def_id, COUNT(DISTINCT product_key) AS n FROM ' . DB_PREFIX . 'product_spec_values GROUP BY def_id') as $row) {
            $out[(int) $row['def_id']] = (int) $row['n'];
        }
        return $out;
    }

    /** @return array<string,int> 选项代码 => 产品数 */
    public static function optionUsage(int $id): array
    {
        $out = [];
        $rows = db()->fetchAll('SELECT value_key, COUNT(DISTINCT product_key) AS n FROM ' . DB_PREFIX
            . "product_spec_values WHERE def_id = ? AND lang = '' GROUP BY value_key", [$id]);
        foreach ($rows as $row) {
            $out[(string) $row['value_key']] = (int) $row['n'];
        }
        return $out;
    }

    /** 显示名：当前语言 → 站点默认语言 → 代码 */
    public static function label(array $def, string $lang): string
    {
        return self::pick($def['labels'] ?? [], $lang, (string) $def['code']);
    }

    public static function optionLabel(array $def, string $option, string $lang): string
    {
        foreach ($def['options'] ?? [] as $item) {
            if ($item['code'] === $option) {
                return self::pick($item['labels'], $lang, $option);
            }
        }
        return $option;
    }

    /** @return list<string> */
    public static function optionCodes(array $def): array
    {
        return array_column($def['options'] ?? [], 'code');
    }

    /** @param array<string,mixed> $row */
    private static function decode(array $row): array
    {
        $labels = json_decode((string) $row['labels'], true);
        $options = json_decode((string) ($row['options'] ?? ''), true);
        return [
            'id' => (int) $row['id'],
            'code' => (string) $row['code'],
            'value_type' => (string) $row['value_type'],
            'unit' => (string) $row['unit'],
            'labels' => is_array($labels) ? $labels : [],
            'options' => is_array($options) ? $options : [],
            'group_code' => (string) $row['group_code'],
            'filterable' => (int) $row['filterable'],
            'card' => (int) $row['card'],
            'translate_rule' => (string) $row['translate_rule'],
            'sort_order' => (int) $row['sort_order'],
            'status' => (int) $row['status'],
        ];
    }

    /** @return array<string,string> */
    private static function labels(mixed $raw, string $code): array
    {
        if (!is_array($raw)) {
            throw new ProductSpecError('spec_def_label_invalid', $code);
        }
        $out = [];
        foreach ($raw as $lang => $text) {
            if (!is_string($lang) || preg_match(self::LANG_PATTERN, $lang) !== 1 || !is_string($text)) {
                throw new ProductSpecError('spec_def_label_invalid', $code);
            }
            $text = self::cleanText($text);
            if (mb_strlen($text) > self::MAX_LABEL) {
                throw new ProductSpecError('spec_def_label_invalid', $code);
            }
            if ($text !== '') $out[$lang] = $text;
        }
        ksort($out);
        return $out;
    }

    /** @return list<array{code:string,labels:array<string,string>,sort:int}> */
    private static function options(mixed $raw, string $code): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw new ProductSpecError('spec_def_options_invalid', $code);
        }
        if (count($raw) > self::MAX_OPTIONS) {
            throw new ProductSpecError('spec_def_too_many_options', $code);
        }
        $out = [];
        $seen = [];
        foreach ($raw as $index => $item) {
            $option = is_array($item) && is_string($item['code'] ?? null) ? trim($item['code']) : '';
            if (preg_match(self::OPTION_PATTERN, $option) !== 1) {
                throw new ProductSpecError('spec_def_option_code_invalid', $code);
            }
            if (isset($seen[$option])) {
                throw new ProductSpecError('spec_def_option_duplicate', $code);
            }
            $seen[$option] = true;
            $sort = $item['sort'] ?? $index;
            $out[] = ['code' => $option, 'labels' => self::labels($item['labels'] ?? [], $code),
                'sort' => is_numeric($sort) ? (int) $sort : $index, '_i' => $index];
        }
        usort($out, static fn (array $a, array $b): int => [$a['sort'], $a['_i']] <=> [$b['sort'], $b['_i']]);
        return array_map(static function (array $item): array { unset($item['_i']); return $item; }, $out);
    }

    private static function pick(array $labels, string $lang, string $fallback): string
    {
        $default = (string) config('site_lang', 'zh-CN');
        return (string) ($labels[$lang] ?? $labels[$default] ?? $fallback);
    }

    private static function flag(mixed $value): int
    {
        return in_array($value, [1, '1', true, 'on'], true) ? 1 : 0;
    }

    private static function cleanText(mixed $value): string
    {
        return is_string($value) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)) : '';
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function changed(): void
    {
        self::forget();
        if (function_exists('do_action')) do_action('data_changed', 'product_spec_defs', null);
    }
}

final class ProductSpecValues
{
    public const MAX_TEXT = 500;
    /** 15 位有效数字：SQLite 用 REAL 存数值，超过这个精度两种数据库读出来会不一样 */
    public const MAX_DIGITS = 15;
    /** 产品卡片最多显示的参数标签数（设计 §6） */
    public const MAX_CARD_LABELS = 3;
    /** 询盘参数快照的长度上限（字符，设计 §9） */
    public const MAX_INQUIRY = 1000;
    /** 询盘 extra 里的参数快照键 */
    public const INQUIRY_KEY = 'product_specs';

    /** 旧规格行 → 参数的对应（metas，owner product，按产品行各存一份）：{"旧规格名": "参数代码"} */
    public const LEGACY_MAP_META = 'spec_legacy_map';
    public const MAX_LEGACY_NAME = 200;

    private static bool $ready = false;

    /** 两张表都在（已跑 20261201 迁移）。文件已更新、迁移还没跑的那段时间里，编辑与预览照 2.3.2 工作 */
    public static function ready(): bool
    {
        if (!self::$ready) {
            try {
                self::$ready = db()->tableExists('product_spec_values') && db()->tableExists('product_spec_defs');
            } catch (\Throwable) {
                return false;
            }
        }
        return self::$ready;
    }

    /**
     * 测试切换数据库时用
     *
     * @psalm-suppress PossiblyUnusedMethod 调用方是 tests/fixtures 的 MySQL 草稿夹具（psalm.xml 未纳入）
     */
    public static function forget(): void
    {
        self::$ready = false;
    }

    /**
     * 编辑表单提交的参数控件：spec[代码]、__present_spec[代码]（表单里出现过的参数），
     * spec_map = {"旧规格名": "参数代码"} 的 JSON（也接受 spec_map[旧规格名] 数组；旧规格名里可能有方括号，编辑页用 JSON）
     * 与 __present_spec_map（整份对应关系随表单提交时才替换）。
     *
     * @return array{values:array<array-key,mixed>,present:array<array-key,mixed>,map:?array<array-key,mixed>}
     */
    public static function postedInput(): array
    {
        $values = $_POST['spec'] ?? [];
        $present = $_POST['__present_spec'] ?? [];
        $map = $_POST['spec_map'] ?? [];
        if (is_string($map)) {
            $map = $map === '' ? [] : json_decode($map, true);
            if (!is_array($map)) throw new ProductSpecError('spec_legacy_name_invalid');
        }
        return [
            'values' => is_array($values) ? $values : [],
            'present' => is_array($present) ? $present : [],
            'map' => isset($_POST['__present_spec_map']) ? (is_array($map) ? $map : []) : null,
        ];
    }

    /** @return array<string,string> 存在 metas 里的对应关系（损坏或旧格式一律当作没有） */
    public static function legacyMap(mixed $raw): array
    {
        $map = is_string($raw) && $raw !== '' ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
        $out = [];
        foreach (is_array($map) ? $map : [] as $name => $code) {
            if (is_string($name) && $name !== '' && is_string($code) && preg_match(ProductSpecDefs::CODE_PATTERN, $code) === 1) {
                $out[$name] = $code;
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * 校验提交的对应关系：旧规格名不为空且不超长，参数代码必须是已有定义；参数代码为空 = 取消对应。
     *
     * @param array<mixed> $map
     * @return array<string,string>
     */
    public static function normalizeMap(array $map): array
    {
        $defs = ProductSpecDefs::byCode();
        $out = [];
        foreach ($map as $name => $code) {
            $name = trim((string) $name);
            $code = is_string($code) ? trim($code) : '';
            if ($code === '') continue;
            if ($name === '' || mb_strlen($name) > self::MAX_LEGACY_NAME) throw new ProductSpecError('spec_legacy_name_invalid', $code);
            if (!isset($defs[$code])) throw new ProductSpecError('spec_unknown_definition', $code);
            $out[$name] = $code;
        }
        if (count($out) > ProductSpecDefs::MAX_DEFINITIONS) throw new ProductSpecError('spec_legacy_name_invalid');
        ksort($out, SORT_STRING);
        return $out;
    }

    /** @param array<string,string> $map */
    public static function saveLegacyMap(int $productId, array $map): void
    {
        if ($map === []) {
            metaModel()->del('product', $productId, self::LEGACY_MAP_META);
            return;
        }
        metaModel()->set('product', $productId, self::LEGACY_MAP_META, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * 快照里的条目列表收成固定形状并排序（指纹、比较都用它）。
     *
     * @return list<array<string,mixed>>
     */
    public static function canonicalList(mixed $entries): array
    {
        return is_array($entries) ? self::sort(array_map(self::clean(...), $entries)) : [];
    }

    /** 规范键：同一产品的各语言版本共用 */
    public static function productKey(array $product): int
    {
        $group = (int) ($product['translation_group_id'] ?? 0);
        return $group > 0 ? $group : (int) $product['id'];
    }

    /**
     * 一个快照条目。快照（草稿、历史）里的 specv 是条目列表，按 def、lang、key 排序。
     *
     * @return array{def:string,lang:string,key:string,text:string,min:?string,max:?string,sort:int}
     */
    public static function entry(string $def, string $lang = '', string $key = '', string $text = '', ?string $min = null, ?string $max = null, int $sort = 0): array
    {
        return ['def' => $def, 'lang' => $lang, 'key' => $key, 'text' => $text, 'min' => $min, 'max' => $max, 'sort' => $sort];
    }

    /**
     * 产品已发布的值：共用的值 + 本语言的文本值，含已停用定义的值（快照必须完整，否则发布时会被删掉）。
     *
     * @return list<array<string,mixed>>
     */
    public static function forProduct(int $productKey, string $lang): array
    {
        if ($productKey <= 0) return [];
        $prefix = DB_PREFIX;
        $rows = db()->fetchAll("SELECT d.code, v.lang, v.value_key, v.value_text, v.num_min, v.num_max, v.sort_order
            FROM {$prefix}product_spec_values v JOIN {$prefix}product_spec_defs d ON d.id = v.def_id
            WHERE v.product_key = ? AND (v.lang = '' OR v.lang = ?)", [$productKey, $lang]);
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::entry((string) $row['code'], (string) $row['lang'], (string) $row['value_key'], (string) $row['value_text'],
                $row['num_min'] === null ? null : self::canonicalNumber($row['num_min']),
                $row['num_max'] === null ? null : self::canonicalNumber($row['num_max']), (int) $row['sort_order']);
        }
        return self::sort($out);
    }

    /**
     * 显示用的值：管理员预览这个产品的草稿 / 历史版本时用快照里的值，其余一律读已发布表（与 getMeta() 同一规则）。
     *
     * @return list<array<string,mixed>>
     */
    public static function forDisplay(array $product): array
    {
        $preview = defined('YK_ADMIN_DRAFT_PREVIEW') ? constant('YK_ADMIN_DRAFT_PREVIEW') : null;
        if (is_array($preview) && !empty($_SESSION['admin_id']) && ($preview['table'] ?? '') === 'products'
            && (int) ($preview['row']['id'] ?? 0) === (int) $product['id'] && is_array($preview['product_specv'] ?? null)) {
            return $preview['product_specv'];
        }
        try {
            return self::forProduct(self::productKey($product), (string) ($product['lang'] ?? ''));
        } catch (\Throwable) {
            return [];   // 还没升级到 2.3.4 的库（表不存在）：没有结构化参数
        }
    }

    /**
     * 产品详情的结构化参数行（2.3.4 Phase B）：按定义顺序，只含启用的定义；值已格式化（选项名称、数值加单位、范围、是 / 否、
     * 本语言文本）。数据来自 forDisplay()：前台读已发布的值，管理员私有预览读正在预览的版本（只对那个产品）。
     * 表不存在或出错时返回 []，产品页照旧只显示旧规格。
     *
     * @return list<array{code:string,label:string,value:string,unit:string,group:string}>
     */
    public static function displayRows(array $product, string $lang = ''): array
    {
        try {
            if (!self::ready() || !isset($product['id'])) return [];
            return self::rows(self::forDisplay($product), $lang !== '' ? $lang : (string) ($product['lang'] ?? ''));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * 询盘里的参数快照（2.3.4 Phase B，设计 §9）：提交询盘时这个产品**已发布**的参数，按产品行的语言写成一行纯文本
     * （「材质：304 不锈钢；长度：25 mm」/「Material: Stainless 304; Length: 25 mm」），只含启用的定义，最多 MAX_INQUIRY 个字符。
     * 存进 forms.extra.product_specs 之后不再随产品变化。草稿、私有预览一律不读（这里不走 forDisplay()）。
     * 没有值、表不存在或出错时返回 ''（询盘照 2.3.2 保存）。
     */
    public static function inquirySnapshot(array $product): string
    {
        try {
            if (!isset($product['id']) || !self::ready()) return '';
            $lang = (string) ($product['lang'] ?? '');
            $entries = self::forProduct(self::productKey($product), $lang);
            if ($entries === []) return '';
            // 是 / 否按产品语言（不是提交请求的界面语言）
            $rows = function_exists('withLanguageStrings') && $lang !== ''
                ? withLanguageStrings($lang, static fn (): array => self::rows($entries, $lang))
                : self::rows($entries, $lang);
            $cjk = preg_match('/^(zh|ja)/', $lang) === 1;
            $parts = array_map(static fn (array $row): string => $row['label'] . ($cjk ? '：' : ': ') . $row['value'], $rows);
            $text = implode($cjk ? '；' : '; ', $parts);
            return mb_strlen($text) > self::MAX_INQUIRY ? mb_substr($text, 0, self::MAX_INQUIRY - 1) . '…' : $text;
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 条目 → 显示行：按定义顺序，只含启用的定义与非空的值。
     *
     * @param list<array<string,mixed>> $entries
     * @return list<array{code:string,label:string,value:string,unit:string,group:string}>
     */
    private static function rows(array $entries, string $lang): array
    {
        if ($entries === []) return [];
        $byDef = [];
        foreach ($entries as $entry) $byDef[(string) $entry['def']][] = $entry;
        $rows = [];
        foreach (ProductSpecDefs::all() as $def) {
            if ((int) $def['status'] !== 1 || !isset($byDef[$def['code']])) continue;
            $value = self::formatValue($def, $byDef[$def['code']], $lang);
            if ($value === '') continue;
            $rows[] = ['code' => (string) $def['code'], 'label' => ProductSpecDefs::label($def, $lang), 'value' => $value,
                'unit' => (string) $def['unit'], 'group' => (string) $def['group_code']];
        }
        return $rows;
    }

    /**
     * 产品卡片的参数标签（2.3.4 Phase B）：给一页产品各加 spec_cards = [{code,label,value}]，最多 MAX_CARD_LABELS 个，
     * 按定义顺序取「卡片显示」且有值的参数。整页只查一次值表；没有卡片参数时不查库、产品数组原样返回（卡片输出与 2.3.2 相同）。
     * 只读已发布的值（与筛选、询盘同一份数据）：草稿与私有预览不影响卡片。出错时不加标签。
     *
     * @param list<array<string,mixed>> $products
     * @return list<array<string,mixed>>
     */
    public static function withCardLabels(array $products): array
    {
        if ($products === []) return $products;
        $defs = ProductSpecDefs::cardDefs();
        if ($defs === []) return $products;
        $keys = [];
        $langs = ['' => true];
        foreach ($products as $product) {
            if (!isset($product['id'])) continue;
            $keys[self::productKey($product)] = true;
            $langs[(string) ($product['lang'] ?? '')] = true;
        }
        if ($keys === []) return $products;
        $langs = array_map('strval', array_keys($langs));
        try {
            $defIds = array_keys($defs);
            $keyIds = array_keys($keys);
            $sql = 'SELECT product_key, def_id, lang, value_key, value_text, num_min, num_max, sort_order FROM ' . DB_PREFIX . 'product_spec_values'
                . ' WHERE def_id IN (' . implode(',', array_fill(0, count($defIds), '?')) . ')'
                . ' AND product_key IN (' . implode(',', array_fill(0, count($keyIds), '?')) . ')'
                . ' AND lang IN (' . implode(',', array_fill(0, count($langs), '?')) . ')';
            $rows = db()->fetchAll($sql, array_merge($defIds, $keyIds, $langs));
        } catch (\Throwable) {
            return $products;
        }
        $byKey = [];
        foreach ($rows as $row) {
            $def = $defs[(int) $row['def_id']] ?? null;
            if ($def === null) continue;
            $byKey[(int) $row['product_key']][(string) $def['code']][] = self::entry((string) $def['code'], (string) $row['lang'],
                (string) $row['value_key'], (string) $row['value_text'],
                $row['num_min'] === null ? null : self::canonicalNumber($row['num_min']),
                $row['num_max'] === null ? null : self::canonicalNumber($row['num_max']), (int) $row['sort_order']);
        }
        foreach ($products as $i => $product) {
            if (!isset($product['id'])) continue;
            $lang = (string) ($product['lang'] ?? '');
            $values = $byKey[self::productKey($product)] ?? [];
            $labels = [];
            foreach ($defs as $def) {
                if (count($labels) >= self::MAX_CARD_LABELS) break;
                $entries = $values[$def['code']] ?? [];
                if ($def['value_type'] === 'text') {
                    $entries = array_values(array_filter($entries, static fn (array $e): bool => $e['lang'] === $lang));
                } else {
                    $entries = array_values(array_filter($entries, static fn (array $e): bool => $e['lang'] === ''));
                }
                if ($entries === []) continue;
                $value = self::formatValue($def, $entries, $lang);
                if ($value === '') continue;
                $labels[] = ['code' => (string) $def['code'], 'label' => ProductSpecDefs::label($def, $lang), 'value' => $value];
            }
            if ($labels !== []) $products[$i]['spec_cards'] = $labels;
        }
        return $products;
    }

    /**
     * 一个参数的显示文本：选项按选择顺序用本语言名称（中日文用「、」，其它用「, 」）；数值「25 mm」；
     * 范围「-20 – 80 ℃」（上下限相同时只写一个）；是 / 否用界面语言；文本用本语言的值。数字不加千分位、不补零。
     *
     * @param list<array<string,mixed>> $entries
     */
    public static function formatValue(array $def, array $entries, string $lang): string
    {
        $unit = (string) $def['unit'] !== '' ? ' ' . $def['unit'] : '';
        switch ($def['value_type']) {
            case 'option':
                usort($entries, static fn (array $a, array $b): int => [(int) $a['sort'], (string) $a['key']] <=> [(int) $b['sort'], (string) $b['key']]);
                $labels = array_map(static fn (array $entry): string => ProductSpecDefs::optionLabel($def, (string) $entry['key'], $lang), $entries);
                return implode(preg_match('/^(zh|ja)/', $lang) === 1 ? '、' : ', ', $labels);
            case 'bool':
                return __((string) $entries[0]['key'] === '1' ? 'yes' : 'no');
            case 'number':
                return $entries[0]['min'] === null ? '' : $entries[0]['min'] . $unit;
            case 'range':
                $min = $entries[0]['min'];
                $max = $entries[0]['max'];
                if ($min === null || $max === null) return '';
                return ($min === $max ? $min : $min . ' – ' . $max) . $unit;
            case 'text':
                foreach ($entries as $entry) if ($entry['lang'] === $lang) return (string) $entry['text'];
                return '';
        }
        return '';
    }

    /**
     * 产品行的旧规格对应关系，私有预览时用正在预览的版本（与 getMeta() 同一规则）。
     *
     * @return array<string,string>
     */
    public static function legacyMapFor(array $product): array
    {
        $id = (int) ($product['id'] ?? 0);
        $preview = defined('YK_ADMIN_DRAFT_PREVIEW') ? constant('YK_ADMIN_DRAFT_PREVIEW') : null;
        if (is_array($preview) && !empty($_SESSION['admin_id']) && ($preview['table'] ?? '') === 'products' && (int) ($preview['row']['id'] ?? 0) === $id
            && is_array($preview['product_meta'] ?? null) && array_key_exists(self::LEGACY_MAP_META, $preview['product_meta'])) {
            return self::legacyMap($preview['product_meta'][self::LEGACY_MAP_META]);
        }
        try {
            return $id > 0 ? self::legacyMap(metaModel()->get('product', $id, self::LEGACY_MAP_META, '')) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param list<array<string,mixed>> $entries */
    public static function sort(array $entries): array
    {
        usort($entries, static fn (array $a, array $b): int => [$a['def'], $a['lang'], $a['key']] <=> [$b['def'], $b['lang'], $b['key']]);
        return array_values($entries);
    }

    /**
     * 把编辑表单提交的参数控件并进条目列表。只处理表单里出现过的参数（__present_spec[代码]），其余条目原样保留。
     * 提交格式：spec[代码] = 选项代码 / 选项代码列表 / 数值 / {min,max} / '1' '0' / 文本；空值 = 清除这个参数的值。
     *
     * @param list<array<string,mixed>> $entries
     * @param array<string,mixed> $posted spec[...]
     * @param array<string,mixed> $present __present_spec[...]
     * @return list<array<string,mixed>>
     */
    public static function mergeInput(array $entries, array $posted, array $present, string $lang): array
    {
        $defs = ProductSpecDefs::byCode();
        foreach (array_keys($present) as $code) {
            $code = (string) $code;
            $def = $defs[$code] ?? null;
            if (!$def) {
                throw new ProductSpecError('spec_unknown_definition', $code);
            }
            $entries = array_values(array_filter($entries, static fn (array $item): bool => $item['def'] !== $code
                || ($def['value_type'] === 'text' && $item['lang'] !== $lang)));
            array_push($entries, ...self::parse($def, $posted[$code] ?? null, $lang));
        }
        return self::sort($entries);
    }

    /**
     * 一个参数的提交值 → 条目。
     *
     * @return list<array<string,mixed>>
     */
    public static function parse(array $def, mixed $raw, string $lang): array
    {
        $code = (string) $def['code'];
        switch ($def['value_type']) {
            case 'option':
                $list = is_array($raw) ? array_values($raw) : [$raw];
                $out = [];
                $allowed = ProductSpecDefs::optionCodes($def);
                foreach ($list as $value) {
                    if ($value === null || (is_string($value) && trim($value) === '')) continue;
                    if (!is_string($value) || !in_array(trim($value), $allowed, true)) {
                        throw new ProductSpecError('spec_option_unknown', $code);
                    }
                    $value = trim($value);
                    if (!isset($out[$value])) $out[$value] = self::entry($code, '', $value, '', null, null, count($out));
                }
                return array_values($out);
            case 'bool':
                if ($raw === null || $raw === '') return [];
                if (!in_array($raw, ['1', '0', 1, 0, true, false], true)) {
                    throw new ProductSpecError('spec_bool_invalid', $code);
                }
                return [self::entry($code, '', in_array($raw, ['1', 1, true], true) ? '1' : '0')];
            case 'number':
                if ($raw === null || (is_string($raw) && trim($raw) === '')) return [];
                $number = self::parseNumber($raw, (string) $def['unit'], $code);
                return [self::entry($code, '', '', '', $number, $number)];
            case 'range':
                if ($raw === null || $raw === '') return [];
                if (!is_array($raw)) throw new ProductSpecError('spec_range_invalid', $code);
                $min = trim((string) ($raw['min'] ?? ''));
                $max = trim((string) ($raw['max'] ?? ''));
                if ($min === '' && $max === '') return [];
                if ($min === '' || $max === '') throw new ProductSpecError('spec_range_invalid', $code);
                $min = self::parseNumber($min, (string) $def['unit'], $code);
                $max = self::parseNumber($max, (string) $def['unit'], $code);
                if ((float) $min > (float) $max) throw new ProductSpecError('spec_range_invalid', $code);
                return [self::entry($code, '', '', '', $min, $max)];
            case 'text':
                if ($raw === null) return [];
                if (!is_string($raw)) throw new ProductSpecError('spec_text_invalid', $code);
                $text = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $raw));
                if ($text === '') return [];
                if (mb_strlen($text) > self::MAX_TEXT || preg_match('//u', $text) !== 1) {
                    throw new ProductSpecError('spec_text_too_long', $code);
                }
                if ($lang === '') throw new ProductSpecError('spec_text_invalid', $code);
                return [self::entry($code, $lang, '', $text)];
        }
        throw new ProductSpecError('spec_def_type_invalid', $code);
    }

    /**
     * 数值：. 作小数点、可带正负号、最多 6 位小数、最多 15 位有效数字；末尾可带与定义相同的单位（去掉），别的单位报错，绝不换算。
     */
    public static function parseNumber(mixed $raw, string $unit, string $code = ''): string
    {
        if (is_int($raw) || is_float($raw)) $raw = self::canonicalNumber($raw);
        if (!is_string($raw)) throw new ProductSpecError('spec_number_invalid', $code);
        $text = trim($raw);
        if ($unit !== '' && str_ends_with($text, $unit)) {
            $text = rtrim(substr($text, 0, -strlen($unit)));
        }
        if (preg_match('/^[+-]?\d{1,12}(\.\d{1,6})?$/D', $text) !== 1) {
            throw new ProductSpecError(preg_match('/^[+-]?\d+(\.\d+)?\s*(?![eE][+-]?\d)[^\d\s.,+-]/u', $text) === 1 ? 'spec_unit_mismatch' : 'spec_number_invalid', $code);
        }
        $number = self::canonicalNumber($text);
        if (strlen(ltrim(str_replace(['-', '.'], '', $number), '0')) > self::MAX_DIGITS) {
            throw new ProductSpecError('spec_number_invalid', $code);
        }
        return $number;
    }

    /** 同一个数在两种数据库、表单与快照里写法一致：去掉多余的 0、正号与 -0 */
    public static function canonicalNumber(mixed $value): string
    {
        if (is_float($value)) {
            $value = sprintf('%.6F', round($value, 6));
        }
        $text = trim((string) $value);
        if (preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/D', $text, $m) !== 1) {
            return $text;
        }
        $int = ltrim($m[2], '0');
        $frac = rtrim($m[3] ?? '', '0');
        $int = $int === '' ? '0' : $int;
        $number = $int . ($frac !== '' ? '.' . $frac : '');
        return ($m[1] === '-' && $number !== '0') ? '-' . $number : $number;
    }

    /**
     * 发布前按当前定义逐条复核。已停用定义的值只能原样保留（与已发布的相同），改了就报错；
     * 定义被删、选项被删、类型不符都中止整次发布。
     *
     * @param list<array<string,mixed>> $entries 要发布的条目
     * @param list<array<string,mixed>> $published 当前已发布的条目
     * @return list<array<string,mixed>> 规范化后的条目
     */
    public static function validate(array $entries, array $published, string $lang): array
    {
        $defs = ProductSpecDefs::byCode();
        $group = static function (array $list): array {
            $out = [];
            foreach ($list as $item) $out[(string) $item['def']][] = $item;
            return $out;
        };
        $next = $group($entries);
        $live = $group($published);
        $out = [];
        foreach ($next as $code => $items) {
            $def = $defs[$code] ?? null;
            if (!$def) throw new ProductSpecError('spec_unknown_definition', (string) $code);
            $items = array_map(self::clean(...), $items);
            $mine = array_values(array_filter($items, static fn (array $item): bool => $def['value_type'] !== 'text' || $item['lang'] === $lang));
            if ((int) $def['status'] !== 1) {
                $liveItems = array_values(array_filter(array_map(self::clean(...), $live[$code] ?? []),
                    static fn (array $item): bool => $def['value_type'] !== 'text' || $item['lang'] === $lang));
                if (self::sort($mine) !== self::sort($liveItems)) throw new ProductSpecError('spec_def_disabled', (string) $code);
                array_push($out, ...$mine);
                continue;
            }
            if (count($mine) !== count($items)) throw new ProductSpecError('spec_text_invalid', (string) $code);
            if ($def['value_type'] !== 'option' && count($mine) > 1) throw new ProductSpecError('spec_value_duplicate', (string) $code);
            $keys = [];
            foreach ($mine as $item) {
                self::checkEntry($def, $item, $lang);
                if (isset($keys[$item['key']])) throw new ProductSpecError('spec_value_duplicate', (string) $code);
                $keys[$item['key']] = true;
                $out[] = $item;
            }
        }
        return self::sort($out);
    }

    /**
     * 用条目替换产品的已发布值：删掉这个规范键的共用值与本语言的文本值，再写入。与已发布的相同就不写。
     * 调用方负责事务和锁（ProductEditDraft::save 锁了编辑的行与规范行）。
     *
     * @param list<array<string,mixed>> $entries 已经过 validate()
     * @return bool 是否写了库（相同就不写）
     * @psalm-suppress PossiblyUnusedReturnValue 返回值由 tests/Unit/ProductSpecsTest 断言（psalm.xml 未纳入 tests/）
     */
    public static function replace(int $productKey, string $lang, array $entries): bool
    {
        if (self::sort(array_map(self::clean(...), $entries)) === self::forProduct($productKey, $lang)) {
            return false;
        }
        $prefix = DB_PREFIX;
        db()->execute("DELETE FROM {$prefix}product_spec_values WHERE product_key = ? AND (lang = '' OR lang = ?)", [$productKey, $lang]);
        $defs = ProductSpecDefs::byCode();
        $now = time();
        foreach ($entries as $item) {
            $item = self::clean($item);
            db()->insert('product_spec_values', [
                'product_key' => $productKey, 'def_id' => (int) $defs[$item['def']]['id'], 'lang' => $item['lang'],
                'value_key' => $item['key'], 'value_text' => $item['text'], 'num_min' => $item['min'], 'num_max' => $item['max'],
                'sort_order' => $item['sort'], 'updated_at' => $now,
            ]);
        }
        if (function_exists('do_action')) do_action('data_changed', 'product_spec_values', $productKey);
        return true;
    }

    /** 快照里的条目（可能来自旧快照或被改过的 JSON）收成固定形状 */
    private static function clean(mixed $item): array
    {
        if (!is_array($item) || !is_string($item['def'] ?? null)) throw new ProductSpecError('spec_unknown_definition');
        $num = static fn (mixed $value): ?string => $value === null || $value === '' ? null : self::canonicalNumber($value);
        return self::entry($item['def'], (string) ($item['lang'] ?? ''), (string) ($item['key'] ?? ''), (string) ($item['text'] ?? ''),
            $num($item['min'] ?? null), $num($item['max'] ?? null), (int) ($item['sort'] ?? 0));
    }

    /**
     * 按给定定义（不查库）校验一个条目：整站模板导入时定义还在包里、没写进库。
     *
     * @param array<string,mixed> $def ProductSpecDefs::normalize() 的结果（options 可以是 JSON 字符串）
     * @return array<string,mixed> 规范化后的条目
     */
    public static function checkAgainst(array $def, mixed $item): array
    {
        if (is_string($def['options'] ?? null)) $def['options'] = json_decode($def['options'], true) ?: [];
        $def['options'] = is_array($def['options'] ?? null) ? $def['options'] : [];
        $entry = self::clean($item);
        if ($entry['def'] !== (string) $def['code']) throw new ProductSpecError('spec_unknown_definition', $entry['def']);
        self::checkEntry($def, $entry, $entry['lang']);
        return $entry;
    }

    private static function checkEntry(array $def, array $item, string $lang): void
    {
        $code = (string) $def['code'];
        $type = $def['value_type'];
        $neutral = $item['lang'] === '' && $item['text'] === '';
        $valid = match ($type) {
            'option' => $neutral && in_array($item['key'], ProductSpecDefs::optionCodes($def), true) && $item['min'] === null && $item['max'] === null,
            'bool' => $neutral && in_array($item['key'], ['0', '1'], true) && $item['min'] === null && $item['max'] === null,
            'number' => $neutral && $item['key'] === '' && $item['min'] !== null && $item['min'] === $item['max'],
            'range' => $neutral && $item['key'] === '' && $item['min'] !== null && $item['max'] !== null && (float) $item['min'] <= (float) $item['max'],
            'text' => $item['lang'] === $lang && $lang !== '' && $item['key'] === '' && $item['text'] !== ''
                && mb_strlen($item['text']) <= self::MAX_TEXT && $item['min'] === null && $item['max'] === null,
            default => false,
        };
        if (!$valid) {
            throw new ProductSpecError(match ($type) {
                'option' => 'spec_option_unknown', 'bool' => 'spec_bool_invalid', 'range' => 'spec_range_invalid',
                'text' => 'spec_text_invalid', default => 'spec_number_invalid',
            }, $code);
        }
        foreach (['min', 'max'] as $side) {
            if ($item[$side] !== null) self::parseNumber($item[$side], '', $code);
        }
    }
}
