<?php

declare(strict_types=1);

/**
 * 首页「数据统计」区块（home-block，block_type=stats）四个条目文案的按语言存储。
 *
 * 首页只有一份共享的 Blox 文档。统计条目 data.stats_items 的数字与图标各语言共用；文案以前也
 * 只存这一份：在英文编辑器里改一条，编辑器先把四条「英文继承值」整组写进 stats_items，
 * 保存后日文、简体首页的四条文案全变成英文（2026-11-30 交接单 P1）。
 *
 * 现在：
 *   data.stats_labels = {"<语言>": {"<条目下标>": "文案"}}   只记某语言、某一条的改动
 *   data.stats_items[i].label                                  旧版不分语言的自定义文案，仍对所有
 *                                                               没有本语言改动的语言生效
 * 取值顺序：本语言改动 → 不分语言的自定义文案 → 本语言的继承值（站点设置 / 语言包）。
 *
 * 旧缺陷留下的副本：stats_items[i].label 恰好等于某个已启用语言第 i 条的继承值时，它是编辑器
 * 整组复制进来的继承值，不是站长写的自定义文案——渲染时按继承处理，编辑器保存时清掉。
 *
 * 编辑器（与关于、常见问题同一模式）：forEditor() 把本语言要显示的文案放进 stats_items 并打标记，
 * 保存前 fromEditorJson() 只把真正改过的条目写进本语言的 stats_labels，共享文档还原。
 * 简体站点的繁体视图读写简体数据（siteLang），画布输出时整页转繁体。
 */
final class HomeStatsLocalization
{
    public const KEY = 'stats_labels';
    public const EDIT_KEY = '_home_stats_edit';
    private const COUNT = 4;

    /** 与 HomeBloxBlockSchema::normalize() 的文案清理一致。 */
    public static function clean(mixed $value): ?string
    {
        return is_string($value) ? mb_substr(trim(strip_tags($value)), 0, 100) : null;
    }

    /**
     * 某语言保存过的改动（已清理；空串不算改动）。
     *
     * @param array<string,mixed> $data
     * @return array<int,string>
     */
    public static function overridesFor(array $data, string $language): array
    {
        $map = is_array($data[self::KEY] ?? null) ? ($data[self::KEY][$language] ?? null) : null;
        if (!is_array($map)) {
            return [];
        }
        $labels = [];
        foreach ($map as $index => $label) {
            if (!is_int($index) && !(is_string($index) && ctype_digit($index))) {
                continue;
            }
            $index = (int) $index;
            $label = self::clean($label);
            if ($index >= 0 && $index < self::COUNT && $label !== null && $label !== '') {
                $labels[$index] = $label;
            }
        }
        ksort($labels);
        return $labels;
    }

    /** 不分语言的旧文案是否只是某个语言第 $index 条继承值的副本（旧缺陷的特征）。 */
    public static function isInheritedCopy(int $index, string $label): bool
    {
        return $label !== '' && in_array($label, self::inheritedLabels()[$index] ?? [], true);
    }

    /**
     * 渲染用：$data 是文档里的统计区块数据，$inherited 是本语言第 $index 条的继承值。
     * 编辑器视图（带标记）里的文案已经按编辑语言放好，原样使用。
     *
     * @param array<string,mixed> $data
     */
    public static function resolve(array $data, int $index, string $inherited): string
    {
        $item = is_array($data['stats_items'] ?? null) && is_array($data['stats_items'][$index] ?? null)
            ? $data['stats_items'][$index] : [];
        $stored = self::clean($item['label'] ?? null);
        if (isset($data[self::EDIT_KEY])) {
            return $stored ?? $inherited;
        }
        $overrides = self::overridesFor($data, siteLang());
        if (isset($overrides[$index])) {
            return $overrides[$index];
        }
        return $stored !== null && !self::isInheritedCopy($index, $stored) ? $stored : $inherited;
    }

    /**
     * 首页编辑器按 $language（数据语言）打开：面板与画布显示本语言的文案，带标记供保存时还原。
     *
     * @param array<int,mixed> $sections
     * @param list<string> $seedLabels 本语言四条继承值（与编辑器种子同一来源）
     * @return array<int,mixed>
     */
    public static function forEditor(array $sections, string $language, array $seedLabels): array
    {
        return self::mapStats($sections, static function (array $data) use ($language, $seedLabels): array {
            $hadItems = is_array($data['stats_items'] ?? null);
            $items = $hadItems ? array_values($data['stats_items']) : [];
            $overrides = self::overridesFor($data, $language);
            $orig = [];
            $shown = [];
            for ($index = 0; $index < self::COUNT; $index++) {
                $raw = is_array($items[$index] ?? null) && is_string($items[$index]['label'] ?? null)
                    ? $items[$index]['label'] : null;
                $orig[$index] = $raw;
                $cleanRaw = self::clean($raw);
                if (isset($overrides[$index])) {
                    $shown[$index] = $overrides[$index];
                } elseif ($cleanRaw !== null && !self::isInheritedCopy($index, $cleanRaw)) {
                    $shown[$index] = $raw;
                } else {
                    $shown[$index] = null;
                }
                if ($shown[$index] !== null) {
                    for ($pad = count($items); $pad <= $index; $pad++) {
                        $items[$pad] = [];
                    }
                    $items[$index] = is_array($items[$index]) ? $items[$index] : [];
                    $items[$index]['label'] = $shown[$index];
                } elseif (is_array($items[$index] ?? null)) {
                    // 继承：不放文案，面板与画布显示本语言的继承值
                    unset($items[$index]['label']);
                }
            }
            if ($hadItems || $items !== []) {
                $data['stats_items'] = $items;
            }
            $data[self::EDIT_KEY] = [
                'lang' => $language,
                'had_items' => $hadItems,
                'orig' => $orig,
                'shown' => $shown,
                'seed' => array_map(static fn (mixed $label): string => (string) self::clean($label), array_slice(array_pad($seedLabels, self::COUNT, ''), 0, self::COUNT)),
            ];
            return $data;
        });
    }

    /** 保存前反转 forEditor()：只把改过的条目写进该语言的 stats_labels，共享条目还原。 */
    public static function fromEditorJson(string $json): string
    {
        if (!str_contains($json, self::EDIT_KEY) && !str_contains($json, self::KEY)) {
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
        $sections = self::mapStats($sections, static fn (array $data): array => self::fromEditorData($data));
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
    private static function fromEditorData(array $data): array
    {
        // 只保留已注册语言、清理过的改动（文档由客户端提交，不信任其形状）
        $all = [];
        foreach (is_array($data[self::KEY] ?? null) ? $data[self::KEY] : [] as $language => $_) {
            if (is_string($language) && LanguageRegistry::has($language)) {
                $labels = self::overridesFor($data, $language);
                if ($labels !== []) {
                    $all[$language] = $labels;
                }
            }
        }
        $edit = $data[self::EDIT_KEY] ?? null;
        unset($data[self::EDIT_KEY]);
        $language = is_array($edit) && is_string($edit['lang'] ?? null) ? $edit['lang'] : '';
        if ($language !== '' && LanguageRegistry::has($language) && is_array($edit)) {
            $labels = $all[$language] ?? [];
            $items = is_array($data['stats_items'] ?? null) ? array_values($data['stats_items']) : null;
            for ($index = 0; $index < self::COUNT; $index++) {
                $item = is_array($items) && is_array($items[$index] ?? null) ? $items[$index] : null;
                $submitted = $item !== null ? self::clean($item['label'] ?? null) : null;
                $shown = self::clean($edit['shown'][$index] ?? null);
                $seed = (string) self::clean($edit['seed'][$index] ?? '');
                if ($submitted !== null && $submitted !== ($shown ?? $seed)) {
                    if ($submitted === '') {
                        unset($labels[$index]);   // 清空 = 本语言回到继承
                    } else {
                        $labels[$index] = $submitted;
                    }
                }
                if ($item !== null && $items !== null) {
                    // 共享条目还原成打开编辑器前的不分语言文案；旧缺陷留下的继承值副本顺手清掉
                    $original = self::clean($edit['orig'][$index] ?? null);
                    if ($original !== null && !self::isInheritedCopy($index, $original)) {
                        $items[$index]['label'] = $original;
                    } else {
                        unset($items[$index]['label']);
                    }
                }
            }
            if ($items !== null) {
                $empty = array_filter($items, static fn (mixed $item): bool => is_array($item) && $item !== []) === [];
                if (empty($edit['had_items']) && $empty) {
                    unset($data['stats_items']);
                } else {
                    $data['stats_items'] = $items;
                }
            }
            ksort($labels);
            if ($labels === []) {
                unset($all[$language]);
            } else {
                $all[$language] = $labels;
            }
        }
        // 存成对象（{"1": "…"}）：下标恰好从 0 连续时 PHP 数组会编码成 JSON 数组，读写两边形状就不一致了
        unset($data[self::KEY]);
        if ($all !== []) {
            $stored = [];
            foreach ($all as $code => $labels) {
                $object = new stdClass();
                foreach ($labels as $index => $label) {
                    $object->{(string) $index} = $label;
                }
                $stored[$code] = $object;
            }
            $data[self::KEY] = $stored;
        }
        return $data;
    }

    /**
     * 对文档里每个统计区块的 data 调用 $visit（含容器里的子元素）。
     *
     * @param array<int,mixed> $sections
     * @param callable(array<string,mixed>):array<string,mixed> $visit
     * @return array<int,mixed>
     */
    private static function mapStats(array $sections, callable $visit): array
    {
        $walk = static function (array $element) use (&$walk, $visit): array {
            $data = is_array($element['data'] ?? null) ? $element['data'] : null;
            if ($data === null) {
                return $element;
            }
            if (($element['type'] ?? '') === 'home-block' && ($data['block_type'] ?? '') === 'stats') {
                $data = $visit($data);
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

    /** @var array<int,list<string>>|null */
    private static ?array $inherited = null;

    /** 每个已启用语言第 i 条的继承值（站点设置、语言包），用于识别旧缺陷留下的副本。 @return array<int,list<string>> */
    private static function inheritedLabels(): array
    {
        if (self::$inherited !== null) {
            return self::$inherited;
        }
        $languages = function_exists('enabledLanguages') ? array_map('strval', array_keys(enabledLanguages())) : [];
        $languages = array_values(array_unique(array_merge($languages, [siteLang(), (string) config('site_lang', 'zh-CN')])));
        $packs = [];
        if (function_exists('langDataFor')) {
            foreach ($languages as $language) {
                $packs[$language] = langDataFor($language);
            }
        }
        $legacy = json_decode((string) config('home_stats', ''), true);
        $result = [];
        for ($index = 0; $index < self::COUNT; $index++) {
            $number = $index + 1;
            $values = [(string) config('home_stat_' . $number . '_text', '')];
            if (is_array($legacy) && is_array($legacy[$index] ?? null)) {
                $values[] = (string) ($legacy[$index]['label'] ?? '');
            }
            foreach ($languages as $language) {
                $values[] = (string) config('home_stat_' . $number . '_text_' . $language, '');
                // configLang() 的语言包兜底（home_stat_N）与设置页的按语言默认值（home_stat_N_text）
                $values[] = (string) ($packs[$language]['home_stat_' . $number] ?? '');
                $values[] = (string) ($packs[$language]['home_stat_' . $number . '_text'] ?? '');
            }
            $result[$index] = array_values(array_unique(array_filter(
                array_map(static fn (string $value): string => (string) self::clean($value), $values),
                static fn (string $value): bool => $value !== ''
            )));
        }
        return self::$inherited = $result;
    }

    /**
     * 测试用：设置变化后重新计算继承值。
     *
     * @psalm-suppress PossiblyUnusedMethod 只由 tests/Unit/HomeStatsLocalizationTest 调用
     */
    public static function resetCache(): void
    {
        self::$inherited = null;
    }
}
