<?php
/**
 * 产品导入里的结构化参数（2.3.4 Phase C，设计 §8）：导入包里的参数定义、每款产品的参数值、表格列与参数的对应关系。
 * 只做换算与比较，不写库；预览（ProductImportPlanner）与执行（ProductImportRunner）用同一套规则，两边结论一致。
 *
 * 值的写法（products.json 的 spec_values，或表格里对应到参数的列）：
 *   option  选项代码，或包语言里与选项名称完全相同的文字；多个用列表，或用 | ; 、 换行分隔
 *   number  25 / "25" / "25 mm"（单位必须与定义相同，绝不换算）
 *   range   {"min": -20, "max": 80} / [-20, 80] / "-20~80" / "-20 – 80 ℃"
 *   bool    true/false、1/0、yes/no、是/否、はい/いいえ
 *   text    这一语言的文字（只写进导入的这个语言）
 * 空值表示「这一项不改」（与旧规格、型号、摘要相同的规则），不会清掉本站已有的值。
 * 只改包里给了的参数；别的参数、别的语言的文本值保持原样。
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/ProductSpecs.php';

final class ProductImportSpecs
{
    public const MAX_VALUES = 200;
    /** 表格列名拿来猜参数时去掉的字符（与导入包列名归一化相同） */
    private const HEADER_STRIP = '/[\s_\-()（）]+/u';
    private const BOOL_TRUE = ['1', 'true', 'yes', 'y', 'on', '是', '有', 'はい', 'あり', 'oui', 'si', 'sí', 'ja', 'sim', 'evet', 'ya', 'có', 'да', 'نعم', 'بله', 'ใช่', '예'];
    private const BOOL_FALSE = ['0', 'false', 'no', 'n', 'off', '否', '无', '無', 'いいえ', 'なし', 'non', 'nein', 'não', 'hayır', 'tidak', 'không', 'нет', 'لا', 'خیر', 'ไม่', '아니오'];

    /**
     * 导入包里的参数定义 → 本次导入可用的定义，以及给预览看的定义清单。
     * 本站没有的定义：create（执行时新建）；本站已有、类型与单位都相同：existing（用本站的，不改它）；
     * 类型或单位不同：conflict（整包不能导入）；写法不对：invalid（整包不能导入）。
     *
     * @param list<array<string,mixed>> $packageDefs ProductImportPackage::$specDefinitions
     * @param array<string,array<string,mixed>> $siteDefs 代码 => 本站定义（ProductSpecDefs::byCode()）
     * @return array{defs:array<string,array<string,mixed>>,rows:list<array<string,mixed>>,errors:list<array{code:string,params:array<string,string>}>}
     */
    public static function definitions(array $packageDefs, array $siteDefs, string $lang): array
    {
        $defs = $siteDefs;
        $rows = [];
        $errors = [];
        $seen = [];
        foreach ($packageDefs as $raw) {
            $code = is_string($raw['code'] ?? null) ? trim($raw['code']) : '';
            try {
                $row = ProductSpecDefs::normalize($raw);
            } catch (ProductSpecError $e) {
                $errors[] = ['code' => 'spec_definition_invalid', 'params' => ['code' => $code, 'message' => __($e->getMessage())]];
                $rows[] = ['code' => $code, 'label' => $code, 'value_type' => (string) ($raw['value_type'] ?? ''), 'unit' => '', 'action' => 'invalid'];
                continue;
            }
            $code = (string) $row['code'];
            if (isset($seen[$code])) {
                $errors[] = ['code' => 'spec_definition_invalid', 'params' => ['code' => $code, 'message' => __('spec_def_code_taken')]];
                continue;
            }
            $seen[$code] = true;
            $def = self::decoded($row);
            $site = $siteDefs[$code] ?? null;
            $action = 'create';
            if ($site !== null) {
                $action = $site['value_type'] === $def['value_type'] && (string) $site['unit'] === (string) $def['unit'] ? 'existing' : 'conflict';
                if ($action === 'conflict') {
                    $errors[] = ['code' => 'spec_definition_conflict', 'params' => ['code' => $code,
                        'site' => $site['value_type'] . ($site['unit'] !== '' ? ' ' . $site['unit'] : ''),
                        'package' => $def['value_type'] . ($def['unit'] !== '' ? ' ' . $def['unit'] : '')]];
                }
            } else {
                $defs[$code] = $def;
            }
            $shown = $site ?? $def;
            $rows[] = ['code' => $code, 'label' => ProductSpecDefs::label($shown, $lang), 'value_type' => (string) $shown['value_type'],
                'unit' => (string) $shown['unit'], 'action' => $action];
        }
        if (count($packageDefs) > ProductSpecDefs::MAX_DEFINITIONS) {
            $errors[] = ['code' => 'spec_definition_invalid', 'params' => ['code' => '', 'message' => __('spec_def_limit')]];
        }
        return ['defs' => $defs, 'rows' => $rows, 'errors' => $errors];
    }

    /** 导入包里一条定义的输入（ProductSpecDefs::create() 收的格式） @param array<string,mixed> $raw */
    public static function createInput(array $raw): array
    {
        return array_intersect_key($raw, array_flip(['code', 'value_type', 'unit', 'labels', 'options', 'group_code', 'filterable', 'card', 'sort_order', 'status']));
    }

    /**
     * 一款产品包里给的参数值 → 每个参数的条目（未合并）。出错的参数记进 errors，不中断别的参数。
     *
     * @param array<string,mixed> $values 参数代码 => 原值
     * @param array<string,array<string,mixed>> $defs
     * @return array{patch:array<string,list<array<string,mixed>>>,errors:list<array{code:string,params:array<string,string>}>}
     */
    public static function patch(array $values, array $defs, string $lang): array
    {
        $patch = [];
        $errors = [];
        if (count($values) > self::MAX_VALUES) {
            return ['patch' => [], 'errors' => [['code' => 'spec_value', 'params' => ['name' => '', 'message' => __('spec_def_limit')]]]];
        }
        foreach ($values as $code => $raw) {
            $code = (string) $code;
            if (self::isEmpty($raw)) continue;
            $def = $defs[$code] ?? null;
            if ($def === null) {
                $errors[] = ['code' => 'spec_value', 'params' => ['name' => $code, 'message' => __('spec_unknown_definition')]];
                continue;
            }
            try {
                $entries = self::entries($def, $raw, $lang);
            } catch (ProductSpecError $e) {
                $errors[] = ['code' => 'spec_value', 'params' => ['name' => ProductSpecDefs::label($def, $lang), 'message' => __($e->getMessage())]];
                continue;
            }
            if ($entries !== []) $patch[$code] = $entries;
        }
        return ['patch' => $patch, 'errors' => $errors];
    }

    /**
     * 一个参数的原值 → 条目。在 ProductSpecValues::parse() 之上多认几种表格写法；出错抛 ProductSpecError。
     *
     * @param array<string,mixed> $def
     * @return list<array<string,mixed>>
     */
    public static function entries(array $def, mixed $raw, string $lang): array
    {
        $code = (string) $def['code'];
        switch ($def['value_type']) {
            case 'option':
                return ProductSpecValues::parse($def, self::optionCodes($def, $raw, $lang), $lang);
            case 'bool':
                return ProductSpecValues::parse($def, self::boolValue($raw, $code), $lang);
            case 'number':
                if (is_bool($raw) || is_array($raw)) throw new ProductSpecError('spec_number_invalid', $code);
                return ProductSpecValues::parse($def, $raw, $lang);
            case 'range':
                return ProductSpecValues::parse($def, self::rangeValue($raw, (string) $def['unit'], $code), $lang);
            case 'text':
                if (!is_string($raw) && !is_int($raw) && !is_float($raw)) throw new ProductSpecError('spec_text_invalid', $code);
                return ProductSpecValues::parse($def, (string) $raw, $lang);
        }
        throw new ProductSpecError('spec_def_type_invalid', $code);
    }

    /**
     * 现值 + 包里给的参数 → 导入后的值：给了的参数整个换掉（文本只换这个语言），别的原样保留。
     *
     * @param list<array<string,mixed>> $current
     * @param array<string,list<array<string,mixed>>> $patch
     * @param array<string,array<string,mixed>> $defs
     * @return list<array<string,mixed>>
     */
    public static function merge(array $current, array $patch, array $defs, string $lang): array
    {
        $out = [];
        foreach ($current as $item) {
            $code = (string) $item['def'];
            $text = ($defs[$code]['value_type'] ?? '') === 'text';
            if (isset($patch[$code]) && (!$text || (string) $item['lang'] === $lang)) continue;
            $out[] = $item;
        }
        foreach ($patch as $entries) {
            array_push($out, ...$entries);
        }
        return ProductSpecValues::canonicalList($out);
    }

    /**
     * 两份值之间变了的参数代码（预览的 spec:<代码>）。
     *
     * @param list<array<string,mixed>> $before @param list<array<string,mixed>> $after
     * @return list<string>
     */
    public static function changedCodes(array $before, array $after): array
    {
        $group = static function (array $list): array {
            $out = [];
            foreach (ProductSpecValues::canonicalList($list) as $item) $out[(string) $item['def']][] = $item;
            return $out;
        };
        $a = $group($before);
        $b = $group($after);
        $codes = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $code) {
            if (($a[$code] ?? []) !== ($b[$code] ?? [])) $codes[] = (string) $code;
        }
        sort($codes, SORT_STRING);
        return $codes;
    }

    /** 两份值是否相同（撤销时判断「导入后有没有人改过」） @param list<array<string,mixed>> $a @param list<array<string,mixed>> $b */
    public static function same(array $a, array $b): bool
    {
        return ProductSpecValues::canonicalList($a) === ProductSpecValues::canonicalList($b);
    }

    /**
     * 表格列名 → 建议的参数代码：列名就是参数代码，或与包语言里的参数名称完全相同。只给建议，不自动套用。
     *
     * @param array<string,array<string,mixed>> $defs
     */
    public static function suggest(string $header, array $defs, string $lang): string
    {
        $normalized = strtolower((string) preg_replace(self::HEADER_STRIP, '', $header));
        if (isset($defs[strtolower(trim($header))])) return strtolower(trim($header));
        foreach (array_keys($defs) as $code) {
            if ($normalized === strtolower((string) preg_replace(self::HEADER_STRIP, '', (string) $code))) return (string) $code;
        }
        $trimmed = trim($header);
        foreach ($defs as $code => $def) {
            $label = (string) ($def['labels'][$lang] ?? '');
            if ($label !== '' && $label === $trimmed) return (string) $code;
        }
        return '';
    }

    /**
     * 导出：已发布的条目 → products.json 里的 spec_values（参数代码 => 值），文本只导出这个语言的。
     *
     * @param list<array<string,mixed>> $entries
     * @param array<string,array<string,mixed>> $defs
     * @return array<string,mixed>
     */
    public static function exportValues(array $entries, array $defs, string $lang): array
    {
        $out = [];
        /** @var array<string,list<array{key:string,sort:int}>> $options */
        $options = [];
        foreach (ProductSpecValues::canonicalList($entries) as $item) {
            $code = (string) $item['def'];
            $def = $defs[$code] ?? null;
            if ($def === null) continue;
            switch ($def['value_type']) {
                case 'option':
                    $options[$code][] = ['key' => (string) $item['key'], 'sort' => (int) $item['sort']];
                    break;
                case 'bool':
                    $out[$code] = $item['key'] === '1';
                    break;
                case 'number':
                    $out[$code] = (string) $item['min'];
                    break;
                case 'range':
                    $out[$code] = ['min' => (string) $item['min'], 'max' => (string) $item['max']];
                    break;
                case 'text':
                    if ((string) $item['lang'] === $lang) $out[$code] = (string) $item['text'];
                    break;
            }
        }
        // 多个选项按录入的顺序导出
        foreach ($options as $code => $list) {
            usort($list, static fn (array $x, array $y): int => [$x['sort'], $x['key']] <=> [$y['sort'], $y['key']]);
            $out[$code] = array_column($list, 'key');
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /** 导出：一条定义写进 products.json 的 spec_definitions @param array<string,mixed> $def @return array<string,mixed> */
    public static function exportDefinition(array $def): array
    {
        $row = ['code' => (string) $def['code'], 'value_type' => (string) $def['value_type'], 'unit' => (string) $def['unit'],
            'labels' => (object) ($def['labels'] ?? []), 'group_code' => (string) $def['group_code'],
            'filterable' => (int) $def['filterable'], 'card' => (int) $def['card'], 'sort_order' => (int) $def['sort_order'], 'status' => (int) $def['status']];
        if ($def['value_type'] === 'option') {
            $row['options'] = array_map(static fn (array $o): array => ['code' => (string) $o['code'], 'labels' => (object) ($o['labels'] ?? []), 'sort' => (int) ($o['sort'] ?? 0)],
                array_values((array) ($def['options'] ?? [])));
        }
        return $row;
    }

    // ── 内部 ──

    /** normalize() 的结果（labels / options 是 JSON 字符串）→ 与 ProductSpecDefs::all() 相同的形状 @param array<string,mixed> $row */
    private static function decoded(array $row): array
    {
        $labels = json_decode((string) $row['labels'], true);
        $options = $row['options'] === null ? [] : json_decode((string) $row['options'], true);
        return ['id' => 0, 'labels' => is_array($labels) ? $labels : [], 'options' => is_array($options) ? $options : []] + $row;
    }

    private static function isEmpty(mixed $raw): bool
    {
        return $raw === null || (is_string($raw) && trim($raw) === '') || $raw === [];
    }

    /** @return list<string> 选项代码；认不出的原样交给 parse()，由它报 spec_option_unknown */
    private static function optionCodes(array $def, mixed $raw, string $lang): array
    {
        $byLabel = [];
        $codes = ProductSpecDefs::optionCodes($def);
        foreach ($def['options'] ?? [] as $option) {
            $label = trim((string) ($option['labels'][$lang] ?? ''));
            if ($label !== '') $byLabel[$label] ??= (string) $option['code'];
        }
        $resolve = static function (string $value) use ($codes, $byLabel): ?string {
            $value = trim($value);
            if (in_array($value, $codes, true)) return $value;
            if (in_array(strtolower($value), $codes, true)) return strtolower($value);
            return $byLabel[$value] ?? null;
        };
        $list = is_array($raw) ? array_values($raw) : [$raw];
        $out = [];
        foreach ($list as $value) {
            if (!is_string($value) && !is_int($value)) throw new ProductSpecError('spec_option_unknown', (string) $def['code']);
            $value = (string) $value;
            if (trim($value) === '') continue;
            $one = $resolve($value);
            if ($one !== null) {
                $out[] = $one;
                continue;
            }
            // 一格写了几个选项
            foreach (preg_split('/\s*(?:\||;|；|、|\r\n|\r|\n|,|，)\s*/u', $value) ?: [] as $part) {
                if (trim($part) === '') continue;
                $out[] = $resolve($part) ?? $part;
            }
        }
        return $out;
    }

    private static function boolValue(mixed $raw, string $code): string
    {
        if ($raw === true || $raw === 1) return '1';
        if ($raw === false || $raw === 0) return '0';
        if (!is_string($raw)) throw new ProductSpecError('spec_bool_invalid', $code);
        $value = mb_strtolower(trim($raw));
        if (in_array($value, self::BOOL_TRUE, true)) return '1';
        if (in_array($value, self::BOOL_FALSE, true)) return '0';
        throw new ProductSpecError('spec_bool_invalid', $code);
    }

    /** @return array{min:string,max:string} */
    private static function rangeValue(mixed $raw, string $unit, string $code): array
    {
        $str = static fn (mixed $v): string => is_int($v) || is_float($v) ? ProductSpecValues::canonicalNumber($v) : (is_string($v) ? trim($v) : '');
        if (is_array($raw)) {
            if (array_is_list($raw) && count($raw) === 2) return ['min' => $str($raw[0]), 'max' => $str($raw[1])];
            if (array_key_exists('min', $raw) || array_key_exists('max', $raw)) return ['min' => $str($raw['min'] ?? ''), 'max' => $str($raw['max'] ?? '')];
            throw new ProductSpecError('spec_range_invalid', $code);
        }
        if (is_int($raw) || is_float($raw)) {
            $n = $str($raw);
            return ['min' => $n, 'max' => $n];
        }
        if (!is_string($raw)) throw new ProductSpecError('spec_range_invalid', $code);
        $text = trim($raw);
        if ($unit !== '' && str_ends_with($text, $unit)) $text = rtrim(substr($text, 0, -strlen($unit)));
        $num = '[+-]?\d+(?:\.\d+)?(?:\s*' . preg_quote($unit, '/') . ')?';
        if ($unit === '') $num = '[+-]?\d+(?:\.\d+)?';
        if (preg_match('/^(' . $num . ')\s*(?:~|～|–|—|\.\.|\bto\b|-)\s*(' . $num . ')$/u', $text, $m) === 1) {
            return ['min' => trim($m[1]), 'max' => trim($m[2])];
        }
        if (preg_match('/^' . $num . '$/u', $text) === 1) {
            return ['min' => $text, 'max' => $text];
        }
        throw new ProductSpecError(preg_match('/\d/', $text) === 1 && preg_match('/[^\d\s.,+\-~～–—]/u', $text) === 1 ? 'spec_unit_mismatch' : 'spec_range_invalid', $code);
    }
}
