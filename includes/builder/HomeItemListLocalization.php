<?php

declare(strict_types=1);

/**
 * 首页普通元素（常见问题、客户评价轮播、行动号召）的按语言文案。
 *
 * 首页只有一份 Blox 文档：布局、样式、头像、评分、链接与行为各语言共用，文案按语言存。
 *
 *   元素 data[KEY] = {
 *     lang:   源语言——文档里存的就是这种语言的文字；没有绑定的元素按站点默认语言算，
 *     texts:  {en: {settings: {title, subtitle}, data: {title, ...}, items: {<条目 _id>: {字段: {键: 文字}}}}}
 *             各语言自己的文字。条目按稳定的 _id 对应，排序、删除、源语言改字都不会让译文串到别的条目上，
 *     source/translations: 旧版绑定（按内容匹配），原样保留；还没记进 texts 的条目仍按旧规则匹配。
 *   }
 *
 * 取值顺序（非源语言）：本语言自己的文字 → 旧版译文（只在源文字未改时）→ 源语言文字（回落）。
 * 编辑器：
 *   - 源语言里改：改共享文档；各语言已有的译文不动（旧版译文在打开编辑器时先按条目 _id 固定下来）；
 *   - 其它语言里改（包括正在回落显示源语言文字的字段）：只写进这种语言，共享文档还原；
 *   - 新增条目：文字进共享文档作为各语言的回落；在非源语言里新增的同时记成这种语言自己的文字；
 *     复制出来的条目换新 _id，不抢原条目的译文。
 *
 * 子类声明：绑定键、编辑标记键、元素类型、条目字段组、区块设置字段、元素数据字段。
 */
abstract class HomeItemListLocalization
{
    /** 旧版条目编辑标记，保存时清掉 */
    public const ITEM_EDIT_KEY = '_i18n';
    /** 条目的稳定标识（跨语言共用，随条目移动） */
    public const ITEM_ID = '_id';
    private const ID_PATTERN = '/^[a-z0-9]{6,24}$/D';
    private const MAX_TEXT = 20000;

    abstract protected static function bindingKey(): string;

    abstract protected static function editKey(): string;

    abstract protected static function elementType(): string;

    /**
     * 条目里要按语言存的字段 => 一起存取的键（第一个是主字段；常见问题的答案连同 answer_format）。
     *
     * @return array<string,list<string>>
     */
    protected static function itemGroups(): array
    {
        return [];
    }

    /** 区块设置里的标题、副标题。 @return list<string> */
    protected static function settingsFields(): array
    {
        return ['title', 'subtitle'];
    }

    /** 元素数据里的文字字段（行动号召）。 @return list<string> */
    protected static function dataFields(): array
    {
        return [];
    }

    /**
     * 元素数据里决定「这种语言显示哪份文字」的开关（行动号召的「跟随首页 CTA 设置」）：按语言存，
     * 没存的语言跟共享值。源语言改了共享值时，还没有自己设置的语言固定在原来的值上，页面文字不变。
     *
     * @return list<string>
     */
    protected static function languageFlags(): array
    {
        return [];
    }

    /** 元素还没有条目数组时（模板默认条目）某语言显示的默认条目；null = 不适用。 @return list<array<string,mixed>>|null */
    protected static function seedItems(string $language): ?array
    {
        return null;
    }

    /** 清理一组按语言存的条目文字。 @param array<string,string> $group @return array<string,string> */
    protected static function cleanGroup(string $field, array $group): array
    {
        return array_map(static fn (string $value): string => mb_substr($value, 0, self::MAX_TEXT), $group);
    }

    /** 源语言：绑定里记录的语言；没有绑定（或语言已不存在）时是站点默认语言。 */
    public static function sourceLanguage(mixed $binding): string
    {
        $language = is_array($binding) && is_string($binding['lang'] ?? null) ? $binding['lang'] : '';
        return $language !== '' && LanguageRegistry::has($language) ? $language : (string) config('site_lang', 'zh-CN');
    }

    /**
     * 渲染：把非源语言的文字换成这种语言的（只读）。编辑器画布预览带编辑标记，文字已是编辑语言，原样输出。
     *
     * @param array<string,mixed> $section
     * @return array<string,mixed>
     */
    public static function localize(array $section, ?string $language = null): array
    {
        $language ??= siteLang();
        return static::mapElements($section, static function (array $element, array &$settings) use ($language): array {
            $data = $element['data'];
            $binding = $data[static::bindingKey()] ?? null;
            if (array_key_exists(static::editKey(), $data) || !is_array($binding) || static::sourceLanguage($binding) === $language) {
                return $element;
            }
            $marker = null;
            return static::apply($element, $settings, $binding, $language, $marker);
        });
    }

    /**
     * 首页编辑器按 $language 打开：面板与画布显示这种语言的文字，带标记供保存时写回。
     *
     * @param array<int,mixed> $sections
     * @return array<int,mixed>
     */
    public static function forEditor(array $sections, string $language): array
    {
        foreach ($sections as $index => $section) {
            if (!is_array($section)) {
                continue;
            }
            $sections[$index] = static::mapElements($section, static function (array $element, array &$settings) use ($language): array {
                $data = $element['data'];
                $binding = is_array($data[static::bindingKey()] ?? null) ? $data[static::bindingKey()] : null;
                $source = static::sourceLanguage($binding);
                if (static::itemGroups() !== []) {
                    if (!is_array($data['items'] ?? null) && ($data['source'] ?? 'custom') !== 'library') {
                        // 模板默认条目：按源语言落进文档，其它语言的默认文字记成各自的文字，各语言显示不变
                        [$seeded, $binding] = static::materializeSeeds($binding, $source, $language);
                        if ($seeded !== null) {
                            $data['items'] = $seeded;
                        }
                    }
                    if (is_array($data['items'] ?? null)) {
                        $data['items'] = static::assignIds($data['items'])[0];
                    }
                }
                if ($binding !== null) {
                    $binding = static::freezeLegacy($binding, $settings, is_array($data['items'] ?? null) ? $data['items'] : []);
                    $data[static::bindingKey()] = $binding;
                }
                $element['data'] = $data;
                if ($language === $source) {
                    // 记下开关原值：源语言改了它，保存时把其它语言固定在原值上
                    $flags = [];
                    foreach (static::languageFlags() as $flag) {
                        $flags[$flag] = [!empty($data[$flag]), !empty($data[$flag])];
                    }
                    $element['data'][static::editKey()] = ['lang' => $language, 'src' => $source] + ($flags === [] ? [] : ['flags' => $flags]);
                    return $element;
                }
                $marker = ['settings' => [], 'data' => [], 'items' => []];
                $element = static::apply($element, $settings, $binding ?? ['lang' => $source], $language, $marker);
                $element['data'][static::editKey()] = ['lang' => $language, 'src' => $source] + $marker;
                return $element;
            });
        }
        return $sections;
    }

    /** 保存前反转 forEditor()：非源语言的改动写进该语言，共享文档还原成源语言文字。 */
    public static function fromEditorJson(string $json): string
    {
        if (!str_contains($json, static::editKey()) && !str_contains($json, static::bindingKey())) {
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
        foreach ($sections as $index => $section) {
            if (is_array($section)) {
                $sections[$index] = static::mapElements($section, static function (array $element, array &$settings): array {
                    return static::fromEditorElement($element, $settings);
                });
            }
        }
        if ($isList) {
            $decoded = $sections;
        } else {
            $decoded['sections'] = $sections;
        }
        return json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $json;
    }

    /**
     * @param array<string,mixed> $element
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private static function fromEditorElement(array $element, array &$settings): array
    {
        $data = $element['data'];
        $edit = $data[static::editKey()] ?? null;
        unset($data[static::editKey()]);
        $edit = is_array($edit) ? $edit : [];
        $binding = is_array($data[static::bindingKey()] ?? null) ? $data[static::bindingKey()] : null;
        $language = is_string($edit['lang'] ?? null) && LanguageRegistry::has($edit['lang']) ? $edit['lang'] : '';
        $source = static::sourceLanguage($binding ?? ['lang' => $edit['src'] ?? '']);
        $texts = static::cleanTexts($binding['texts'] ?? null);

        $originals = [];
        if (static::itemGroups() !== [] && is_array($data['items'] ?? null)) {
            [$data['items'], $originals] = static::assignIds($data['items']);
        }
        if ($language !== '' && $language !== $source) {
            $own = $texts[$language] ?? [];
            foreach (static::pairs($edit['settings'] ?? null, static::settingsFields()) as $field => [$shown, $shared]) {
                $submitted = $settings[$field] ?? null;
                if (is_string($submitted) && $submitted !== $shown && ($shared !== null || $submitted !== '')) {
                    $own['settings'][$field] = mb_substr($submitted, 0, self::MAX_TEXT);
                }
                if ($shared === null) {
                    unset($settings[$field]);
                } else {
                    $settings[$field] = $shared;
                }
            }
            foreach (static::pairs($edit['data'] ?? null, static::dataFields()) as $field => [$shown, $shared]) {
                $submitted = $data[$field] ?? null;
                if (is_string($submitted) && $submitted !== $shown && ($shared !== null || $submitted !== '')) {
                    $own['data'][$field] = mb_substr($submitted, 0, self::MAX_TEXT);
                }
                if ($shared === null) {
                    unset($data[$field]);
                } else {
                    $data[$field] = $shared;
                }
            }
            foreach (static::flagPairs($edit['flags'] ?? null) as $flag => [$shown, $shared]) {
                $submitted = !empty($data[$flag]);
                if ($submitted !== $shown) {
                    if ($submitted === $shared) {
                        unset($own['flags'][$flag]);
                    } else {
                        $own['flags'][$flag] = $submitted;
                    }
                }
                if ($shared || array_key_exists($flag, $data)) {
                    $data[$flag] = $shared;
                }
            }
            if (($own['flags'] ?? null) === []) {
                unset($own['flags']);
            }
            $marks = is_array($edit['items'] ?? null) ? $edit['items'] : [];
            foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $index => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $id = $originals[$index] ?? null;
                if ($id === null || !is_array($marks[$id] ?? null)) {
                    // 新增或复制出来的条目：文字留在共享文档里作为各语言的回落，同时记成这种语言自己的——
                    // 之后源语言把它译成源语言文字，这种语言仍保留自己写的
                    $newId = is_string($item[self::ITEM_ID] ?? null) ? $item[self::ITEM_ID] : '';
                    foreach (static::itemGroups() as $field => $keys) {
                        $value = static::cleanGroup($field, static::stringMap($item, $keys));
                        if ($newId !== '' && $value[$keys[0]] !== '') {
                            $own['items'][$newId][$field] = $value;
                        }
                    }
                    continue;
                }
                foreach (static::itemGroups() as $field => $keys) {
                    $pair = $marks[$id][$field] ?? null;
                    if (!is_array($pair) || !is_array($pair[0] ?? null) || !is_array($pair[1] ?? null)) {
                        continue;
                    }
                    $submitted = static::cleanGroup($field, static::stringMap($item, $keys));
                    if ($submitted !== static::cleanGroup($field, static::stringMap($pair[0], $keys))) {
                        $own['items'][$id][$field] = $submitted;
                    }
                    $item = static::writeGroup($item, $keys, static::stringMap($pair[1], $keys));
                }
                $data['items'][$index] = $item;
            }
            if ($own !== []) {
                $texts[$language] = $own;
            } else {
                unset($texts[$language]);
            }
        } elseif ($language === $source) {
            foreach (static::flagPairs($edit['flags'] ?? null) as $flag => [$before]) {
                if (!empty($data[$flag]) === $before) {
                    continue;
                }
                // 源语言改了开关：还没有自己设置的语言固定在原值上，它们的页面文字不跟着变
                foreach (static::installedLanguages($source) as $other) {
                    if ($other !== $source && !isset($texts[$other]['flags'][$flag])) {
                        $texts[$other]['flags'][$flag] = $before;
                    }
                }
            }
        }
        if (is_array($data['items'] ?? null)) {
            foreach ($data['items'] as $index => $item) {
                if (is_array($item)) {
                    unset($data['items'][$index][self::ITEM_EDIT_KEY]);
                }
            }
        }
        if ($texts !== [] || $binding !== null) {
            $binding ??= [];
            $binding['lang'] = $source;
            if ($texts === []) {
                unset($binding['texts']);
            } else {
                $binding['texts'] = $texts;
            }
            $data[static::bindingKey()] = $binding;
        }
        $element['data'] = $data;
        return $element;
    }

    /**
     * 编辑标记里的 [显示值, 共享值]（客户端提交，只认本类声明的字段）。
     *
     * @param list<string> $fields
     * @return array<string,array{0:string,1:?string}>
     */
    private static function pairs(mixed $marks, array $fields): array
    {
        $result = [];
        foreach ($fields as $field) {
            $pair = is_array($marks) ? ($marks[$field] ?? null) : null;
            if (is_array($pair) && is_string($pair[0] ?? null)) {
                $result[$field] = [$pair[0], is_string($pair[1] ?? null) ? $pair[1] : null];
            }
        }
        return $result;
    }

    /**
     * 编辑标记里开关的 [显示值, 共享值]。
     *
     * @return array<string,array{0:bool,1:bool}>
     */
    private static function flagPairs(mixed $marks): array
    {
        $result = [];
        foreach (static::languageFlags() as $flag) {
            $pair = is_array($marks) ? ($marks[$flag] ?? null) : null;
            if (is_array($pair) && is_bool($pair[0] ?? null) && is_bool($pair[1] ?? null)) {
                $result[$flag] = [$pair[0], $pair[1]];
            }
        }
        return $result;
    }

    /**
     * 装了语言包的语言（没装的按语言包回落规则显示）加上 $including。
     *
     * @return list<string>
     */
    private static function installedLanguages(string $including): array
    {
        $languages = function_exists('availableLanguages') ? array_map('strval', array_keys(availableLanguages())) : LanguageRegistry::codes();
        return array_values(array_filter(
            array_unique(array_merge($languages, [$including])),
            static fn (string $language): bool => LanguageRegistry::has($language)
        ));
    }

    /**
     * 按 $language 换上显示文字；$marker 不为 null 时记下每个字段的 [显示值, 共享值]。
     *
     * @param array<string,mixed> $element
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $binding
     * @param array<string,mixed>|null $marker
     * @return array<string,mixed>
     */
    private static function apply(array $element, array &$settings, array $binding, string $language, ?array &$marker): array
    {
        $own = static::cleanTexts($binding['texts'] ?? null)[$language] ?? [];
        $legacySource = is_array($binding['source'] ?? null) ? $binding['source'] : [];
        $legacy = is_array($binding['translations'][$language] ?? null) ? $binding['translations'][$language] : [];
        foreach (static::settingsFields() as $field) {
            $shared = is_string($settings[$field] ?? null) ? $settings[$field] : null;
            $shown = $own['settings'][$field] ?? null;
            if ($shown === null && $shared !== null && is_string($legacy[$field] ?? null) && ($legacySource[$field] ?? null) === $shared) {
                $shown = $legacy[$field];
            }
            $shown ??= $shared;
            if ($shown === null) {
                // 还没有这个字段：在这种语言里新填的也只属于这种语言
                if ($marker !== null) {
                    $marker['settings'][$field] = ['', null];
                }
                continue;
            }
            $settings[$field] = $shown;
            if ($marker !== null) {
                $marker['settings'][$field] = [$shown, $shared];
            }
        }
        foreach (static::dataFields() as $field) {
            $shared = is_string($element['data'][$field] ?? null) ? $element['data'][$field] : null;
            $shown = $own['data'][$field] ?? $shared;
            if ($shown === null) {
                if ($marker !== null) {
                    $marker['data'][$field] = ['', null];
                }
                continue;
            }
            $element['data'][$field] = $shown;
            if ($marker !== null) {
                $marker['data'][$field] = [$shown, $shared];
            }
        }
        foreach (static::languageFlags() as $flag) {
            $shared = !empty($element['data'][$flag]);
            $shown = $own['flags'][$flag] ?? $shared;
            if ($shown !== $shared || array_key_exists($flag, $element['data'])) {
                $element['data'][$flag] = $shown;
            }
            if ($marker !== null) {
                $marker['flags'][$flag] = [$shown, $shared];
            }
        }
        $groups = static::itemGroups();
        if ($groups === [] || !is_array($element['data']['items'] ?? null)) {
            return $element;
        }
        $legacyItems = is_array($legacySource['items'] ?? null) && is_array($legacy['items'] ?? null)
            ? [$legacySource['items'], $legacy['items']] : null;
        foreach ($element['data']['items'] as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = is_string($item[self::ITEM_ID] ?? null) ? $item[self::ITEM_ID] : null;
            $match = $legacyItems === null ? null : static::legacyMatch($item, $legacyItems[0]);
            foreach ($groups as $field => $keys) {
                $shared = static::stringMap($item, $keys);
                $shown = $id !== null && is_array($own['items'][$id][$field] ?? null) ? $own['items'][$id][$field] : null;
                if ($shown === null && $legacyItems !== null && $match !== null && is_array($legacyItems[0][$match] ?? null)
                    && is_array($legacyItems[1][$match] ?? null) && is_string($legacyItems[1][$match][$keys[0]] ?? null)
                    && static::stringMap($legacyItems[0][$match], $keys) === $shared) {
                    $shown = static::stringMap($legacyItems[1][$match], $keys);
                }
                $shown ??= $shared;
                $item = static::writeGroup($item, $keys, $shown);
                if ($marker !== null && $id !== null) {
                    $marker['items'][$id][$field] = [$shown, $shared];
                }
            }
            $element['data']['items'][$index] = $item;
        }
        return $element;
    }

    /**
     * 旧版绑定按内容匹配，源语言一改字就对不上。打开编辑器时把此刻还对得上的旧译文按条目 _id 记进 texts，
     * 之后源语言怎么改、条目怎么排，各语言都保留自己的文字。已有的 texts 不覆盖；旧版数据原样保留。
     *
     * @param array<string,mixed> $binding
     * @param array<string,mixed> $settings
     * @param array<int|string,mixed> $items
     * @return array<string,mixed>
     */
    private static function freezeLegacy(array $binding, array $settings, array $items): array
    {
        $translations = $binding['translations'] ?? null;
        if (!is_array($translations) || !is_array($binding['source'] ?? null)) {
            return $binding;
        }
        $source = static::sourceLanguage($binding);
        $texts = static::cleanTexts($binding['texts'] ?? null);
        $legacyOnly = $binding;
        unset($legacyOnly['texts']);
        foreach ($translations as $code => $_) {
            $language = (string) $code;
            if ($language === $source || !LanguageRegistry::has($language)) {
                continue;
            }
            $probe = ['id' => 'probe', 'type' => static::elementType(), 'data' => ['items' => $items]];
            $probeSettings = $settings;
            $marker = ['settings' => [], 'data' => [], 'items' => []];
            static::apply($probe, $probeSettings, $legacyOnly, $language, $marker);
            foreach ($marker['settings'] as $field => [$shown, $shared]) {
                if ($shared !== null && $shown !== $shared && !isset($texts[$language]['settings'][$field])) {
                    $texts[$language]['settings'][$field] = $shown;
                }
            }
            foreach ($marker['items'] as $id => $fields) {
                foreach ($fields as $field => [$shown, $shared]) {
                    if ($shown !== $shared && !isset($texts[$language]['items'][$id][$field])) {
                        $texts[$language]['items'][$id][$field] = static::cleanGroup($field, $shown);
                    }
                }
            }
        }
        if ($texts !== []) {
            $binding['texts'] = $texts;
        }
        return $binding;
    }

    /**
     * @param array<string,mixed>|null $binding
     * @return array{0:list<array<string,mixed>>|null,1:array<string,mixed>|null}
     */
    private static function materializeSeeds(?array $binding, string $source, string $editing): array
    {
        $seeds = static::seedItems($source);
        if ($seeds === null || $seeds === []) {
            return [null, $binding];
        }
        $items = static::assignIds($seeds)[0];
        $texts = static::cleanTexts($binding['texts'] ?? null);
        foreach (static::installedLanguages($editing) as $language) {
            if ($language === $source) {
                continue;
            }
            foreach (static::seedItems($language) ?? [] as $index => $seed) {
                $id = $items[$index][self::ITEM_ID] ?? null;
                if (!is_string($id)) {
                    continue;
                }
                foreach (static::itemGroups() as $field => $keys) {
                    $value = static::cleanGroup($field, static::stringMap($seed, $keys));
                    if ($value !== static::cleanGroup($field, static::stringMap($items[$index], $keys))) {
                        $texts[$language]['items'][$id][$field] = $value;
                    }
                }
            }
        }
        $binding ??= ['lang' => $source];
        if ($texts !== []) {
            $binding['texts'] = $texts;
        }
        return [$items, $binding];
    }

    /**
     * 给条目补上稳定 _id：缺失、格式不对或重复（复制出来的条目）就换新的。
     *
     * @param array<int|string,mixed> $items
     * @return array{0:list<array<string,mixed>>,1:array<int,string>} 条目、下标 => 原有 _id（只记第一次出现的）
     */
    private static function assignIds(array $items): array
    {
        $seen = [];
        $originals = [];
        $result = [];
        foreach (array_values($items) as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = $item[self::ITEM_ID] ?? null;
            if (is_string($id) && preg_match(self::ID_PATTERN, $id) === 1 && !isset($seen[$id])) {
                $originals[count($result)] = $id;
            } else {
                do {
                    // 以字母开头：全数字的键经 json_decode 会变成整数
                    $id = 'i' . bin2hex(random_bytes(5));
                } while (isset($seen[$id]));
                $item[self::ITEM_ID] = $id;
            }
            $seen[$id] = true;
            $result[] = $item;
            unset($index);
        }
        return [$result, $originals];
    }

    /**
     * 旧版：条目按内容找源条目，所有有值字段都相同为精确匹配，部分相同为部分匹配；恰好一条才算数。
     *
     * @param array<string,mixed> $item
     * @param array<int|string,mixed> $source
     */
    private static function legacyMatch(array $item, array $source): ?int
    {
        $exact = [];
        $partial = [];
        foreach ($source as $index => $original) {
            if (!is_array($original) || !is_int($index)) {
                continue;
            }
            $same = 0;
            $compared = 0;
            foreach (static::itemGroups() as $keys) {
                $value = static::stringMap($original, $keys);
                if ($value[$keys[0]] === '') {
                    continue;
                }
                $compared++;
                if (static::stringMap($item, $keys) === $value) {
                    $same++;
                }
            }
            if ($compared > 0 && $same === $compared) {
                $exact[] = $index;
            } elseif ($same > 0) {
                $partial[] = $index;
            }
        }
        $matches = $exact !== [] ? $exact : $partial;
        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * 存储里的 texts 由客户端连同文档提交，不可信：只留已注册语言、本类字段的字符串值、合法的条目 _id。
     *
     * @return array<string,array{settings?:array<string,string>,data?:array<string,string>,items?:array<string,array<string,array<string,string>>>}>
     */
    private static function cleanTexts(mixed $texts): array
    {
        $result = [];
        foreach (is_array($texts) ? $texts : [] as $language => $entry) {
            if (!is_string($language) || !LanguageRegistry::has($language) || !is_array($entry)) {
                continue;
            }
            foreach (['settings' => static::settingsFields(), 'data' => static::dataFields()] as $scope => $fields) {
                foreach ($fields as $field) {
                    $value = is_array($entry[$scope] ?? null) ? ($entry[$scope][$field] ?? null) : null;
                    if (is_string($value)) {
                        $result[$language][$scope][$field] = mb_substr($value, 0, self::MAX_TEXT);
                    }
                }
            }
            foreach (static::languageFlags() as $flag) {
                $value = is_array($entry['flags'] ?? null) ? ($entry['flags'][$flag] ?? null) : null;
                if (is_bool($value)) {
                    $result[$language]['flags'][$flag] = $value;
                }
            }
            foreach (is_array($entry['items'] ?? null) ? $entry['items'] : [] as $key => $fields) {
                // json_decode 把全数字的 _id 键变成整数（旧条目可能有），按字符串认
                $id = (string) $key;
                if (preg_match(self::ID_PATTERN, $id) !== 1 || !is_array($fields)) {
                    continue;
                }
                foreach (static::itemGroups() as $field => $keys) {
                    $group = $fields[$field] ?? null;
                    if (is_array($group) && is_string($group[$keys[0]] ?? null)) {
                        $result[$language]['items'][$id][$field] = static::cleanGroup($field, static::stringMap($group, $keys));
                    }
                }
            }
        }
        return $result;
    }

    /** @param array<array-key,mixed> $values @param list<string> $keys @return array<string,string> */
    private static function stringMap(array $values, array $keys): array
    {
        $group = [];
        foreach ($keys as $key) {
            $group[$key] = is_scalar($values[$key] ?? null) ? (string) $values[$key] : '';
        }
        return $group;
    }

    /**
     * 写回一组字段；附属键（如 answer_format）为空串时移除。
     *
     * @param array<string,mixed> $item @param list<string> $keys @param array<string,string> $group
     * @return array<string,mixed>
     */
    private static function writeGroup(array $item, array $keys, array $group): array
    {
        foreach ($keys as $position => $key) {
            $value = $group[$key] ?? '';
            if ($position > 0 && $value === '') {
                unset($item[$key]);
            } else {
                $item[$key] = $value;
            }
        }
        return $item;
    }

    /**
     * 对区块里每个本类型元素（含容器里的子元素）调用 $visit；$visit 的第二个参数按引用传入区块设置。
     *
     * @param array<string,mixed> $section
     * @param callable $visit
     * @return array<string,mixed>
     */
    private static function mapElements(array $section, callable $visit): array
    {
        $hadSettings = array_key_exists('settings', $section);
        $settings = is_array($section['settings'] ?? null) ? $section['settings'] : [];
        $walk = static function (array $element) use (&$walk, $visit, &$settings): array {
            if (is_array($element['data']['children'] ?? null)) {
                foreach ($element['data']['children'] as $index => $child) {
                    if (is_array($child)) {
                        $element['data']['children'][$index] = $walk($child);
                    }
                }
            }
            if (($element['type'] ?? '') !== static::elementType()) {
                return $element;
            }
            $element['data'] = is_array($element['data'] ?? null) ? $element['data'] : [];
            return $visit($element, $settings);
        };
        foreach (is_array($section['columns'] ?? null) ? $section['columns'] : [] as $ci => $column) {
            foreach (is_array($column['elements'] ?? null) ? $column['elements'] : [] as $ei => $element) {
                if (is_array($element)) {
                    $section['columns'][$ci]['elements'][$ei] = $walk($element);
                }
            }
        }
        if ($hadSettings || $settings !== []) {
            $section['settings'] = $settings;
        }
        return $section;
    }
}
