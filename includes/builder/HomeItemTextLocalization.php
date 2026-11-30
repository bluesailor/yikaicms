<?php

declare(strict_types=1);

/**
 * 首页「数据统计」「我们的优势」两个 home-block 区块里四个条目文字的按语言存储。
 *
 * 首页只有一份共享的 Blox 文档。条目数组（stats_items / advantage_items）里的数字与图标各语言共用；
 * 文字以前也只存这一份：在英文编辑器里改一条，编辑器先把四条「英文继承值」整组写进条目数组，
 * 保存后日文、简体首页的文字全变成英文（2026-11-30 交接单 P1）。
 *
 * 现在：
 *   data[<存储键>] = {"<语言>": {"<条目下标>": {"<字段>": "文字"}}}   只记某语言、某一条、某字段的改动
 *   data[<条目数组>][i][<字段>]                                         旧版不分语言的自定义文字，仍对所有
 *                                                                        没有本语言改动的语言生效
 * 取值顺序：本语言改动 → 不分语言的自定义文字 → 本语言的继承值（站点设置 / 语言包）。
 *
 * 旧缺陷留下的副本：不分语言的文字恰好等于某个已启用语言同一条、同一字段的继承值时，它是编辑器
 * 整组复制进来的继承值，不是站长写的自定义文字——渲染时按继承处理，编辑器保存时清掉。
 *
 * 编辑器（与关于、常见问题同一模式）：forEditor() 把本语言要显示的文字放进条目数组并打标记，
 * 保存前 fromEditorJson() 只把真正改过的字段写进本语言的存储，共享条目还原。
 * 简体站点的繁体视图读写简体数据（siteLang），画布输出时整页转繁体。
 */
final class HomeItemTextLocalization
{
    public const EDIT_KEY = '_home_items_edit';
    private const COUNT = 4;

    /**
     * 区块类型 => 条目数组键、按语言存储键、可翻译字段（最大长度、站点设置键、语言包键、旧 JSON 设置）。
     * {n} 是 1 起的条目序号。
     */
    private const SPECS = [
        'stats' => [
            'items' => 'stats_items',
            'store' => 'stats_labels',
            'legacy' => 'home_stats',
            'fields' => [
                'label' => ['max' => 100, 'config' => 'home_stat_{n}_text', 'packs' => ['home_stat_{n}', 'home_stat_{n}_text'], 'legacy' => ['label']],
            ],
        ],
        'advantage' => [
            'items' => 'advantage_items',
            'store' => 'advantage_texts',
            'legacy' => 'home_advantages',
            'fields' => [
                'title' => ['max' => 100, 'config' => 'home_adv_{n}_title', 'packs' => ['home_adv_{n}_title'], 'legacy' => ['title']],
                'description' => ['max' => 300, 'config' => 'home_adv_{n}_desc', 'packs' => ['home_adv_{n}_desc'], 'legacy' => ['description', 'desc']],
            ],
        ],
    ];

    public static function storeKey(string $type): string
    {
        return self::SPECS[$type]['store'] ?? '';
    }

    /** @return list<string> */
    public static function fields(string $type): array
    {
        return array_keys(self::SPECS[$type]['fields'] ?? []);
    }

    /** 与 HomeBloxBlockSchema::normalize() 的文字清理一致。 */
    public static function clean(string $type, string $field, mixed $value): ?string
    {
        $max = self::SPECS[$type]['fields'][$field]['max'] ?? 100;
        return is_string($value) ? mb_substr(trim(strip_tags($value)), 0, $max) : null;
    }

    /**
     * 某语言保存过的改动（已清理；空串不算改动）。
     *
     * @param array<string,mixed> $data
     * @return array<int,array<string,string>>
     */
    public static function overridesFor(string $type, array $data, string $language): array
    {
        $store = self::storeKey($type);
        $map = $store !== '' && is_array($data[$store] ?? null) ? ($data[$store][$language] ?? null) : null;
        if (!is_array($map)) {
            return [];
        }
        $result = [];
        foreach ($map as $index => $fields) {
            if ((!is_int($index) && !(is_string($index) && ctype_digit($index))) || !is_array($fields)) {
                continue;
            }
            $index = (int) $index;
            if ($index < 0 || $index >= self::COUNT) {
                continue;
            }
            foreach (self::fields($type) as $field) {
                $value = self::clean($type, $field, $fields[$field] ?? null);
                if ($value !== null && $value !== '') {
                    $result[$index][$field] = $value;
                }
            }
        }
        ksort($result);
        return $result;
    }

    /** 不分语言的旧文字是否只是某个语言同一条、同一字段继承值的副本（旧缺陷的特征）。 */
    public static function isInheritedCopy(string $type, int $index, string $field, string $value): bool
    {
        return $value !== '' && in_array($value, self::inheritedValues($type)[$index][$field] ?? [], true);
    }

    /**
     * 渲染用：$data 是文档里的区块数据，$inherited 是本语言这一条这一字段的继承值。
     * 编辑器视图（带标记）里的文字已经按编辑语言放好，原样使用。
     *
     * @param array<string,mixed> $data
     */
    public static function resolve(string $type, array $data, int $index, string $field, string $inherited): string
    {
        $itemsKey = self::SPECS[$type]['items'] ?? '';
        $item = $itemsKey !== '' && is_array($data[$itemsKey] ?? null) && is_array($data[$itemsKey][$index] ?? null)
            ? $data[$itemsKey][$index] : [];
        $stored = self::clean($type, $field, $item[$field] ?? null);
        if (isset($data[self::EDIT_KEY])) {
            return $stored ?? $inherited;
        }
        $override = self::overridesFor($type, $data, siteLang())[$index][$field] ?? null;
        if ($override !== null) {
            return $override;
        }
        return $stored !== null && !self::isInheritedCopy($type, $index, $field, $stored) ? $stored : $inherited;
    }

    /**
     * 首页编辑器按 $language（数据语言）打开：面板与画布显示本语言的文字，带标记供保存时还原。
     *
     * @param array<int,mixed> $sections
     * @param array<string,list<array<string,mixed>>> $seeds 区块类型 => 本语言四条继承值（与编辑器种子同一来源）
     * @return array<int,mixed>
     */
    public static function forEditor(array $sections, string $language, array $seeds): array
    {
        return self::mapBlocks($sections, static function (string $type, array $data) use ($language, $seeds): array {
            $spec = self::SPECS[$type];
            $itemsKey = $spec['items'];
            $hadItems = is_array($data[$itemsKey] ?? null);
            $items = $hadItems ? array_values($data[$itemsKey]) : [];
            $overrides = self::overridesFor($type, $data, $language);
            $orig = [];
            $shown = [];
            $seed = [];
            for ($index = 0; $index < self::COUNT; $index++) {
                foreach (self::fields($type) as $field) {
                    $raw = is_array($items[$index] ?? null) && is_string($items[$index][$field] ?? null) ? $items[$index][$field] : null;
                    $orig[$index][$field] = $raw;
                    $seed[$index][$field] = (string) self::clean($type, $field, $seeds[$type][$index][$field] ?? '');
                    $cleanRaw = self::clean($type, $field, $raw);
                    if (isset($overrides[$index][$field])) {
                        $value = $overrides[$index][$field];
                    } elseif ($cleanRaw !== null && !self::isInheritedCopy($type, $index, $field, $cleanRaw)) {
                        $value = $raw;
                    } else {
                        $value = null;
                    }
                    $shown[$index][$field] = $value;
                    if ($value !== null) {
                        for ($pad = count($items); $pad <= $index; $pad++) {
                            $items[$pad] = [];
                        }
                        $items[$index] = is_array($items[$index]) ? $items[$index] : [];
                        $items[$index][$field] = $value;
                    } elseif (is_array($items[$index] ?? null)) {
                        // 继承：不放文字，面板与画布显示本语言的继承值
                        unset($items[$index][$field]);
                    }
                }
            }
            if ($hadItems || $items !== []) {
                $data[$itemsKey] = $items;
            }
            $data[self::EDIT_KEY] = ['lang' => $language, 'had_items' => $hadItems, 'orig' => $orig, 'shown' => $shown, 'seed' => $seed];
            return $data;
        });
    }

    /** 保存前反转 forEditor()：只把改过的字段写进该语言的存储，共享条目还原。 */
    public static function fromEditorJson(string $json): string
    {
        $touched = str_contains($json, self::EDIT_KEY);
        foreach (self::SPECS as $spec) {
            $touched = $touched || str_contains($json, $spec['store']);
        }
        if (!$touched) {
            return $json;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return $json;
        }
        $isList = array_is_list($decoded);
        $sections = $isList ? $decoded : ($decoded['sections'] ?? null);
        if (!is_array($sections)) {
            return $json;
        }
        $sections = self::mapBlocks($sections, static fn (string $type, array $data): array => self::fromEditorData($type, $data));
        if ($isList) {
            $decoded = $sections;
        } else {
            $decoded['sections'] = $sections;
        }
        return json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $json;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function fromEditorData(string $type, array $data): array
    {
        $spec = self::SPECS[$type];
        $store = $spec['store'];
        $itemsKey = $spec['items'];
        // 只保留已注册语言、清理过的改动（文档由客户端提交，不信任其形状）
        $all = [];
        foreach (is_array($data[$store] ?? null) ? $data[$store] : [] as $language => $_) {
            if (is_string($language) && LanguageRegistry::has($language)) {
                $values = self::overridesFor($type, $data, $language);
                if ($values !== []) {
                    $all[$language] = $values;
                }
            }
        }
        $edit = $data[self::EDIT_KEY] ?? null;
        unset($data[self::EDIT_KEY]);
        $language = is_array($edit) && is_string($edit['lang'] ?? null) ? $edit['lang'] : '';
        if ($language !== '' && LanguageRegistry::has($language) && is_array($edit)) {
            $values = $all[$language] ?? [];
            $items = is_array($data[$itemsKey] ?? null) ? array_values($data[$itemsKey]) : null;
            for ($index = 0; $index < self::COUNT; $index++) {
                $item = is_array($items) && is_array($items[$index] ?? null) ? $items[$index] : null;
                foreach (self::fields($type) as $field) {
                    $submitted = $item !== null ? self::clean($type, $field, $item[$field] ?? null) : null;
                    $shown = self::clean($type, $field, $edit['shown'][$index][$field] ?? null);
                    $seed = (string) self::clean($type, $field, $edit['seed'][$index][$field] ?? '');
                    if ($submitted !== null && $submitted !== ($shown ?? $seed)) {
                        if ($submitted === '') {
                            unset($values[$index][$field]);   // 清空 = 本语言回到继承
                        } else {
                            $values[$index][$field] = $submitted;
                        }
                    }
                    if ($item !== null && $items !== null) {
                        // 共享条目还原成打开编辑器前的不分语言文字；旧缺陷留下的继承值副本顺手清掉
                        $original = self::clean($type, $field, $edit['orig'][$index][$field] ?? null);
                        if ($original !== null && !self::isInheritedCopy($type, $index, $field, $original)) {
                            $items[$index][$field] = $original;
                        } else {
                            unset($items[$index][$field]);
                        }
                    }
                }
                if (($values[$index] ?? null) === []) {
                    unset($values[$index]);
                }
            }
            if ($items !== null) {
                $empty = array_filter($items, static fn (mixed $item): bool => is_array($item) && $item !== []) === [];
                if (empty($edit['had_items']) && $empty) {
                    unset($data[$itemsKey]);
                } else {
                    $data[$itemsKey] = $items;
                }
            }
            ksort($values);
            if ($values === []) {
                unset($all[$language]);
            } else {
                $all[$language] = $values;
            }
        }
        // 存成对象（{"1": {...}}）：下标恰好从 0 连续时 PHP 数组会编码成 JSON 数组，读写两边形状就不一致了
        unset($data[$store]);
        if ($all !== []) {
            $stored = [];
            foreach ($all as $code => $byIndex) {
                $object = new stdClass();
                foreach ($byIndex as $index => $fields) {
                    $object->{(string) $index} = $fields;
                }
                $stored[$code] = $object;
            }
            $data[$store] = $stored;
        }
        return $data;
    }

    /**
     * 对文档里每个支持的 home-block 的 data 调用 $visit（含容器里的子元素）。
     *
     * @param array<int,mixed> $sections
     * @param callable(string,array<string,mixed>):array<string,mixed> $visit
     * @return array<int,mixed>
     */
    private static function mapBlocks(array $sections, callable $visit): array
    {
        $walk = static function (array $element) use (&$walk, $visit): array {
            $data = is_array($element['data'] ?? null) ? $element['data'] : null;
            if ($data === null) {
                return $element;
            }
            $type = (string) ($data['block_type'] ?? '');
            if (($element['type'] ?? '') === 'home-block' && isset(self::SPECS[$type])) {
                $data = $visit($type, $data);
            }
            if (is_array($data['children'] ?? null)) {
                foreach ($data['children'] as $index => $child) {
                    if (is_array($child)) {
                        $data['children'][$index] = $walk($child);
                    }
                }
            }
            $element['data'] = $data;
            return $element;
        };
        foreach ($sections as $si => $section) {
            if (!is_array($section) || !is_array($section['columns'] ?? null)) {
                continue;
            }
            foreach ($section['columns'] as $ci => $column) {
                if (!is_array($column) || !is_array($column['elements'] ?? null)) {
                    continue;
                }
                foreach ($column['elements'] as $ei => $element) {
                    if (is_array($element)) {
                        $sections[$si]['columns'][$ci]['elements'][$ei] = $walk($element);
                    }
                }
            }
        }
        return $sections;
    }

    /** @var array<string,array<int,array<string,list<string>>>> */
    private static array $inherited = [];

    /**
     * 每个已启用语言第 i 条各字段的继承值（站点设置、旧 JSON 设置、语言包），用于识别旧缺陷留下的副本。
     *
     * @return array<int,array<string,list<string>>>
     */
    private static function inheritedValues(string $type): array
    {
        if (isset(self::$inherited[$type])) {
            return self::$inherited[$type];
        }
        $spec = self::SPECS[$type] ?? null;
        if ($spec === null) {
            return [];
        }
        $languages = function_exists('enabledLanguages') ? array_map('strval', array_keys(enabledLanguages())) : [];
        $languages = array_values(array_unique(array_merge($languages, [siteLang(), (string) config('site_lang', 'zh-CN')])));
        $packs = [];
        if (function_exists('langDataFor')) {
            foreach ($languages as $language) {
                $packs[$language] = langDataFor($language);
            }
        }
        $legacy = json_decode((string) config($spec['legacy'], ''), true);
        $result = [];
        for ($index = 0; $index < self::COUNT; $index++) {
            $number = (string) ($index + 1);
            foreach ($spec['fields'] as $field => $rule) {
                $configKey = str_replace('{n}', $number, $rule['config']);
                $values = [(string) config($configKey, '')];
                foreach ($rule['legacy'] as $legacyField) {
                    if (is_array($legacy) && is_array($legacy[$index] ?? null)) {
                        $values[] = (string) ($legacy[$index][$legacyField] ?? '');
                    }
                }
                foreach ($languages as $language) {
                    $values[] = (string) config($configKey . '_' . $language, '');
                    // configLang() 的语言包兜底与设置页的按语言默认值
                    foreach ($rule['packs'] as $packKey) {
                        $values[] = (string) ($packs[$language][str_replace('{n}', $number, $packKey)] ?? '');
                    }
                }
                $result[$index][$field] = array_values(array_unique(array_filter(
                    array_map(static fn (string $value): string => (string) self::clean($type, $field, $value), $values),
                    static fn (string $value): bool => $value !== ''
                )));
            }
        }
        return self::$inherited[$type] = $result;
    }

    /**
     * 测试用：设置变化后重新计算继承值。
     *
     * @psalm-suppress PossiblyUnusedMethod 只由 tests/Unit/HomeItemTextLocalizationTest 调用
     */
    public static function resetCache(): void
    {
        self::$inherited = [];
    }
}
