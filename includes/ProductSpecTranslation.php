<?php
/**
 * 按参数定义的规格翻译规则（2.4.0，路线图 §4.5 第 3 项）。规则存在参数定义的 translate_rule（2.3.4 预留）：
 *
 *   ''     未设置：与 2.3.4 相同。结构化文本值在译文里留空待填，名称不自动翻译；旧规格行照旧翻译（纯数值原样）
 *   keep   原样保留：名称不翻译；文本值逐字符照抄原文；对应到它的旧规格行名称和值都不送模型
 *   label  只翻名称：目标语言还没有名称时翻译名称；文本值照抄原文；旧规格行只翻名称
 *   value  翻译值：目标语言还没有名称时翻译名称；文本值送模型翻译（纯数值、型号仍照抄）；旧规格行名称和值都翻译
 *
 * 选项、数值、范围、是否是各语言共用的值，本来就不用翻译，规则只影响它们的名称。选项名称的翻译不在这一版。
 *
 * 写入规则（单条与批量同一处：TranslationWrite::apply / propose / accept）：
 * - 目标语言已有的值与名称一律不直接改：不同就进待审结果，由人逐项采用。
 * - 机器译文里数字、符号、单位与原文不一致的项不直接写，进待审结果并在审阅时标出变化（tokenDiff）。
 * - 已上线、人改过或审过的译文（T04 受保护）：所有规格项都只进待审结果。
 */

declare(strict_types=1);

require_once __DIR__ . '/ProductSpecs.php';

final class ProductSpecTranslation
{
    /** 待审结果与审阅表单里的字段名前缀（后面接参数代码） */
    public const TEXT = 'spec_text:';
    public const LABEL = 'spec_label:';

    /** 不带数字时也算单位的写法（区分大小写）；一两个字母的单位只在紧跟数字时才算（见 tokens） */
    private const UNITS = [
        'mm', 'cm', 'km', 'μm', 'µm', 'nm', 'kg', 'mg', 'Pa', 'kPa', 'MPa', 'GPa', 'bar', 'psi', 'rpm', 'kW', 'kV', 'mA', 'Hz', 'kHz', 'MHz',
        'kN', 'MN', 'Nm', 'kNm', 'r/min', 'HRC', 'HRB', 'HB', 'HV', 'dB', 'Ra', 'ml', 'mL', 'kWh', 'Wh', 'mAh', 'lb', 'lbs', 'ft', 'inch',
    ];

    /**
     * 文本里的数字、符号、单位与型号片段（排序后的列表，同一片段出现几次就有几个）。
     * 全角字母数字先转半角；「320 mm」「320mm」「３２０ｍｍ」得到同样的片段，「±0.05」与「0.05」、「×」与「x」、「kN·m」与「kNm」不同。
     *
     * @return list<string>
     */
    public static function tokens(string $text): array
    {
        $text = mb_convert_kana($text, 'as', 'UTF-8');
        preg_match_all('/[A-Za-z0-9.,+\-±Øø⌀×·\/%°℃℉μµΩ′″²³≤≥<>=~≈:_()\[\]#]+/u', $text, $matches);
        $out = [];
        $afterNumber = false;
        foreach ($matches[0] as $chunk) {
            $chunk = trim($chunk, '.,:;()[]');
            if ($chunk === '') continue;
            if (preg_match('/\d|[±Øø⌀×·%°℃℉μµΩ′″²³≤≥≈~<>=]/u', $chunk) !== 1) {
                // 不带数字和符号的字母：只认单位（「320 mm」里的 mm；紧跟数字的一两个字母如「5 t」「20 m」）
                if (in_array($chunk, self::UNITS, true) || ($afterNumber && preg_match('/^[A-Za-z]{1,2}$/D', $chunk) === 1)) $out[] = $chunk;
                $afterNumber = false;
                continue;
            }
            preg_match_all('/\d+(?:[.,]\d+)*|[A-Za-zμµΩ]+|[^A-Za-z0-9\s]/u', $chunk, $atoms);
            array_push($out, ...$atoms[0]);
            $afterNumber = preg_match('/\d$/', $chunk) === 1;
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * 译文与原文的数字、符号、单位差异：原文有译文没有的（missing）、译文多出的（added）。都为空表示一致。
     *
     * @return array{missing:list<string>,added:list<string>}
     */
    public static function tokenDiff(string $source, string $translation): array
    {
        $count = static function (array $tokens): array {
            $out = [];
            foreach ($tokens as $token) $out[$token] = ($out[$token] ?? 0) + 1;
            return $out;
        };
        $from = $count(self::tokens($source));
        $to = $count(self::tokens($translation));
        $missing = [];
        $added = [];
        foreach ($from as $token => $n) for ($i = $to[$token] ?? 0; $i < $n; $i++) $missing[] = (string) $token;
        foreach ($to as $token => $n) for ($i = $from[$token] ?? 0; $i < $n; $i++) $added[] = (string) $token;
        return ['missing' => $missing, 'added' => $added];
    }

    /** @param array{missing:list<string>,added:list<string>} $diff */
    public static function drifted(array $diff): bool
    {
        return $diff['missing'] !== [] || $diff['added'] !== [];
    }

    /**
     * 产品这一次翻译要处理的规格项（按定义顺序）。只看启用、设了规则、且这个产品有值的定义。
     * 每项：field（spec_text:代码 / spec_label:代码）、code、rule、source（原文）、translate（是否送模型）。
     * 名称项只在目标语言还没有名称时才有（已有的名称一律不动）。
     *
     * @param array<string,mixed> $src 源产品行
     * @return list<array{field:string,kind:string,code:string,rule:string,source:string,translate:bool}>
     */
    public static function plan(array $src, string $toLang, int $productKey): array
    {
        if (!ProductSpecValues::ready() || $productKey <= 0) return [];
        require_once ROOT_PATH . '/includes/content_translation.php';
        $srcLang = (string) ($src['lang'] ?? '');
        $values = [];
        foreach (ProductSpecValues::forProduct($productKey, $srcLang) as $entry) $values[(string) $entry['def']][] = $entry;
        $out = [];
        foreach (ProductSpecDefs::all() as $def) {
            $rule = (string) $def['translate_rule'];
            $code = (string) $def['code'];
            if ($rule === '' || (int) $def['status'] !== 1 || !isset($values[$code])) continue;
            if ($rule !== 'keep' && !isset($def['labels'][$toLang])) {
                $label = (string) ($def['labels'][$srcLang] ?? ProductSpecDefs::label($def, $srcLang));
                if ($label !== '' && $label !== $code) {
                    $out[] = ['field' => self::LABEL . $code, 'kind' => 'label', 'code' => $code, 'rule' => $rule, 'source' => $label, 'translate' => true];
                }
            }
            if ($def['value_type'] !== 'text') continue;
            foreach ($values[$code] as $entry) {
                if ($entry['lang'] !== $srcLang || (string) $entry['text'] === '') continue;
                $text = (string) $entry['text'];
                $out[] = ['field' => self::TEXT . $code, 'kind' => 'text', 'code' => $code, 'rule' => $rule, 'source' => $text,
                    'translate' => $rule === 'value' && !translationIsMeasurement($text)];
            }
        }
        return $out;
    }

    /**
     * 交给模型前补上规格项：要翻译的名称与文本值（product_spec_texts），以及旧规格行名 => 规则（product_spec_rules，
     * 按这个产品的「旧规格行 → 参数」对应关系）。没有设规则的定义什么都不加，提示词与 2.3.4 完全相同。
     *
     * @param array<string,mixed> $source TranslationWrite::source() 的结果 @param array<string,mixed> $src 源产品行
     * @return array<string,mixed>
     */
    public static function augment(array $source, array $src, string $toLang): array
    {
        try {
            if (!ProductSpecValues::ready()) return $source;
            $texts = [];
            foreach (self::plan($src, $toLang, ProductSpecValues::productKey($src)) as $item) {
                if ($item['translate']) $texts[$item['field']] = $item['source'];
            }
            if ($texts !== []) $source['product_spec_texts'] = $texts;
            $rules = self::legacyRules((int) ($src['id'] ?? 0));
            if ($rules !== []) $source['product_spec_rules'] = $rules;
        } catch (ProductSpecError) {
            // 定义表读不了：照 2.3.4 翻译
        }
        return $source;
    }

    /** @return array<string,string> 旧规格行名 => 规则（只含对应到设了规则、启用的定义的行） */
    public static function legacyRules(int $productId): array
    {
        if ($productId <= 0) return [];
        $map = ProductSpecValues::legacyMap(metaModel()->get('product', $productId, ProductSpecValues::LEGACY_MAP_META, ''));
        $defs = ProductSpecDefs::byCode();
        $out = [];
        foreach ($map as $name => $code) {
            $def = $defs[$code] ?? null;
            if ($def !== null && (int) $def['status'] === 1 && (string) $def['translate_rule'] !== '') $out[$name] = (string) $def['translate_rule'];
        }
        return $out;
    }

    /**
     * 旧规格（products.specs）里「翻译值」规则的行：译文的数字、符号、单位与原文不一致时，这一行先照抄原文写入，
     * 整份机器译文交给审阅。其余规则与未设规则的行不动（与 2.3.4 相同）。
     *
     * @return array{specs:string,drift:bool} specs = 可以直接写入的参数表
     */
    public static function guardLegacy(string $sourceSpecs, string $translatedSpecs, array $rules): array
    {
        $src = json_decode($sourceSpecs, true);
        $out = json_decode($translatedSpecs, true);
        if (!in_array('value', $rules, true) || !is_array($src) || !is_array($out) || count($src) !== count($out)) {
            return ['specs' => $translatedSpecs, 'drift' => false];
        }
        $srcKeys = array_keys($src);
        $outKeys = array_keys($out);
        $safe = [];
        $drift = false;
        foreach ($srcKeys as $i => $key) {
            $row = $src[$key];
            $name = is_string($key) ? $key : (is_array($row) ? (string) ($row['name'] ?? $row['key'] ?? '') : '');
            $newKey = $outKeys[$i];
            $newRow = $out[$newKey];
            if (($rules[$name] ?? '') === 'value' && self::drifted(self::tokenDiff(self::flatten([$key => $row]), self::flatten([$newKey => $newRow])))) {
                $drift = true;
                [$newKey, $newRow] = [$key, $row];
            }
            if (is_string($newKey) && array_key_exists($newKey, $safe)) return ['specs' => $translatedSpecs, 'drift' => false];
            if (is_string($newKey)) $safe[$newKey] = $newRow;
            else $safe[] = $newRow;
        }
        if (!$drift) return ['specs' => $translatedSpecs, 'drift' => false];
        return ['specs' => json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'drift' => true];
    }

    /** 参数表里所有键名与字符串值（id、code 等标识除外）连成一段文字，用来比数字、符号、单位 */
    public static function flatten(mixed $value): string
    {
        $parts = [];
        $walk = static function (mixed $node, string|int|null $key) use (&$walk, &$parts): void {
            if (is_array($node)) {
                foreach ($node as $k => $child) {
                    if (is_string($k) && !in_array($k, ['name', 'label', 'value', 'values', 'group', 'items', 'id', 'key', 'code', 'unit', 'type'], true)) $parts[] = $k;
                    $walk($child, $k);
                }
            } elseif ((is_string($node) || is_int($node) || is_float($node)) && !in_array($key, ['id', 'code'], true)) {
                $parts[] = (string) $node;
            }
        };
        $walk(is_string($value) ? (json_decode($value, true) ?? $value) : $value, null);
        return implode("\n", $parts);
    }

    /**
     * 写库这一刻的规格项：按当前原文重新列出，填上译文（照抄的项就是原文）与目标语言现有的值。
     * 生成以来原文的名称或文本值改过（与送模型的不一致）返回 null：调用方按「原文已改」整笔不写。
     *
     * @param array<string,mixed> $translated 模型结果（含 product_spec_texts / product_spec_sources）
     * @return list<array{field:string,kind:string,code:string,rule:string,source:string,translate:bool,value:string,current:string,drift:array{missing:list<string>,added:list<string>}}>|null
     */
    public static function resolve(array $src, array $translated, string $toLang, int $productKey): ?array
    {
        $texts = is_array($translated['product_spec_texts'] ?? null) ? $translated['product_spec_texts'] : [];
        /** @var array<array-key,mixed> $sources */
        $sources = is_array($translated['product_spec_sources'] ?? null) ? $translated['product_spec_sources'] : [];
        foreach ($sources as $text) {
            if (!is_string($text)) return null;
        }
        $out = [];
        foreach (self::plan($src, $toLang, $productKey) as $item) {
            $value = $item['source'];
            if ($item['translate']) {
                if (!isset($texts[$item['field']]) || !is_string($texts[$item['field']])) {
                    // 生成时还没有这一项（之后才设规则或补了值）：这次不处理，下次翻译再说；生成时有、原文变了才算冲突
                    if (array_key_exists($item['field'], $sources)) return null;
                    continue;
                }
                if (($sources[$item['field']] ?? null) !== $item['source']) return null;
                $value = trim($texts[$item['field']]);
                if ($value === '') continue;
            }
            $max = $item['kind'] === 'label' ? ProductSpecDefs::MAX_LABEL : ProductSpecValues::MAX_TEXT;
            if (mb_strlen($value) > $max) continue;   // 模型回了超长的名称或值：不写也不提，下次翻译再生成
            $out[] = $item + ['value' => $value, 'current' => self::current($item, $toLang, $productKey),
                'drift' => $item['translate'] ? self::tokenDiff($item['source'], $value) : ['missing' => [], 'added' => []]];
        }
        foreach (array_keys($sources) as $field) {
            // 生成时要翻译的项现在没了：原文的值被清掉或改成纯数值、定义停用或改了规则
            $still = array_filter($out, static fn (array $item): bool => $item['field'] === $field);
            if ($still === [] && !self::labelFilled((string) $field, $toLang)) return null;
        }
        return $out;
    }

    /** 名称项在生成后被人填上了：不算冲突，这一项不再处理 */
    private static function labelFilled(string $field, string $toLang): bool
    {
        if (!str_starts_with($field, self::LABEL)) return false;
        $def = ProductSpecDefs::findByCode(substr($field, strlen(self::LABEL)));
        return $def !== null && isset($def['labels'][$toLang]);
    }

    /** @param array<string,mixed> $item 规格项（kind、code）：目标语言现在的名称或文本值（没有为空串） */
    public static function current(array $item, string $toLang, int $productKey): string
    {
        $def = ProductSpecDefs::findByCode((string) ($item['code'] ?? ''));
        if ($def === null) return '';
        if ($item['kind'] === 'label') return (string) ($def['labels'][$toLang] ?? '');
        $text = db()->fetchColumn('SELECT value_text FROM ' . DB_PREFIX . "product_spec_values WHERE product_key = ? AND def_id = ? AND lang = ? ORDER BY id LIMIT 1",
            [$productKey, (int) $def['id'], $toLang]);
        return $text === false ? '' : (string) $text;
    }

    /**
     * 机器译文可写时（新建或没人碰过的草稿译文）：目标语言没有值、数字符号单位也一致的项直接写；
     * 其余（已有不同的值、或数字符号单位变了）交给审阅。
     *
     * @param list<array<string,mixed>> $items resolve() 的结果
     * @return list<array<string,mixed>> 要审阅的项
     */
    public static function writeSafe(array $items, string $toLang, int $productKey): array
    {
        $review = [];
        foreach ($items as $item) {
            if ($item['value'] === $item['current']) continue;
            if ($item['current'] === '' && !self::drifted($item['drift'])) {
                self::write($item, $toLang, $productKey);
                continue;
            }
            $review[] = self::forReview($item);
        }
        return $review;
    }

    /**
     * 受保护译文：所有与现有不同的项都只进待审结果。
     *
     * @param list<array<string,mixed>> $items @return list<array<string,mixed>>
     */
    public static function reviewAll(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if ($item['value'] !== $item['current']) $out[] = self::forReview($item);
        }
        return $out;
    }

    /** 待审结果里存的一项：before = 生成时目标语言的值，采用时必须仍是它（期间有人改过就不覆盖） */
    private static function forReview(array $item): array
    {
        return ['field' => $item['field'], 'kind' => $item['kind'], 'code' => $item['code'], 'source' => $item['source'],
            'value' => $item['value'], 'before' => $item['current']];
    }

    /**
     * 写一项：文本值写目标语言那一行（替换已有的），名称写进定义的目标语言名称。
     * 调用方负责事务与锁（TranslationWrite 已锁原文与译文产品行，与产品编辑保存同一把锁）。
     *
     * @param array{kind:string,code:string,value:string} $item
     */
    public static function write(array $item, string $toLang, int $productKey, string $expected = ''): void
    {
        $def = ProductSpecDefs::findByCode($item['code']);
        if ($def === null) throw new ProductSpecError('spec_unknown_definition', $item['code']);
        $prefix = DB_PREFIX;
        if ($item['kind'] === 'label') {
            // 名称是全站共用的：锁住定义行重读，只在目标语言名称仍是预期值（直接写时为空）时才写，其余语言的名称原样保留
            $row = db()->lockRow('product_spec_defs', (int) $def['id']);
            $labels = json_decode((string) ($row['labels'] ?? ''), true);
            $labels = is_array($labels) ? $labels : [];
            if ((string) ($labels[$toLang] ?? '') !== $expected) return;
            $labels[$toLang] = $item['value'];
            ksort($labels);
            db()->update('product_spec_defs', ['labels' => json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'updated_at' => time()],
                'id = ?', [(int) $def['id']]);
            ProductSpecDefs::forget();
            if (function_exists('do_action')) do_action('data_changed', 'product_spec_defs', null);
            return;
        }
        $entry = ProductSpecValues::parse($def, $item['value'], $toLang);
        db()->execute("DELETE FROM {$prefix}product_spec_values WHERE product_key = ? AND def_id = ? AND lang = ?", [$productKey, (int) $def['id'], $toLang]);
        foreach ($entry as $row) {
            db()->insert('product_spec_values', ['product_key' => $productKey, 'def_id' => (int) $def['id'], 'lang' => $toLang, 'value_key' => '',
                'value_text' => $row['text'], 'num_min' => null, 'num_max' => null, 'sort_order' => 0, 'updated_at' => time()]);
        }
        if (function_exists('do_action')) do_action('data_changed', 'product_spec_values', $productKey);
    }

    /**
     * 审阅页上的规格项：待审结果里与目标语言现在的值仍不同的项，带名称与数字、符号、单位的变化。
     *
     * @param array<string,mixed> $proposal
     * @return list<array{field:string,name:string,kind:string,current:string,new:string,drift:array{missing:list<string>,added:list<string>}}>
     */
    public static function reviewRows(array $proposal, string $toLang, int $productKey, string $uiLang): array
    {
        $out = [];
        foreach (is_array($proposal['product_specs'] ?? null) ? $proposal['product_specs'] : [] as $item) {
            if (!is_array($item) || !is_string($item['field'] ?? null) || !is_string($item['value'] ?? null)) continue;
            $def = ProductSpecDefs::findByCode((string) ($item['code'] ?? ''));
            if ($def === null) continue;
            $current = self::current(['kind' => (string) $item['kind'], 'code' => (string) $item['code']], $toLang, $productKey);
            if ($current === $item['value']) continue;
            $out[] = ['field' => $item['field'], 'name' => ProductSpecDefs::label($def, $uiLang), 'kind' => (string) $item['kind'],
                'current' => $current, 'new' => $item['value'], 'drift' => self::tokenDiff((string) ($item['source'] ?? ''), $item['value'])];
        }
        return $out;
    }

    /**
     * 采用选中的规格项。每项必须仍是生成时看到的值（before），否则整笔不写（返回 target_changed）。
     *
     * @param array<string,mixed> $proposal @param list<string> $fields
     * @return array{chosen:list<string>,conflict:string}
     */
    public static function accept(array $proposal, array $fields, string $toLang, int $productKey, bool $write): array
    {
        ProductSpecDefs::forget();
        $chosen = [];
        foreach (is_array($proposal['product_specs'] ?? null) ? $proposal['product_specs'] : [] as $item) {
            if (!is_array($item) || !in_array($item['field'] ?? null, $fields, true)) continue;
            if (self::current(['kind' => (string) $item['kind'], 'code' => (string) $item['code']], $toLang, $productKey) !== (string) ($item['before'] ?? '')) {
                return ['chosen' => [], 'conflict' => 'target_changed'];
            }
            if ($write) self::write(['kind' => (string) $item['kind'], 'code' => (string) $item['code'], 'value' => (string) $item['value']], $toLang, $productKey, (string) ($item['before'] ?? ''));
            $chosen[] = (string) $item['field'];
        }
        return ['chosen' => $chosen, 'conflict' => ''];
    }
}
