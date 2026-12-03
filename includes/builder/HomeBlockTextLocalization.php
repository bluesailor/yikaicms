<?php

declare(strict_types=1);

/**
 * 首页动态区块（home-block：行动号召、关于、客户评价、优势、合作伙伴、栏目、自定义区块）的覆盖文字按语言存。
 *
 * 这些区块的文字本来就按语言来自首页设置（home_cta_title_<语言> 等）；区块里的 override_* 却只有一份，
 * 在英文编辑器里改了，中文首页也变英文（2026-12-03 复现）。经典首页转 Blox 时还会把当时语言的设置值
 * 抄进 override_*，别的语言首页就一直显示这一种语言。
 *
 * 现在：
 *   data[KEY] = {"<语言>": {"override_title": "...", ...}}   某语言自己的覆盖文字（空串 = 这种语言跟随首页设置）
 *   data[override_*]                                       旧的共享覆盖文字，仍是没有自己文字的语言的回落
 * 取值顺序：本语言的覆盖文字 → 共享覆盖文字（它恰好是另一种语言的首页设置值时视为旧转换抄来的，改用本语言设置）→ 首页设置。
 * 版式、颜色、图片、链接、电话、条目数量等各语言共用，不在这里。
 *
 * 编辑器：forEditor() 把编辑语言要显示的文字放进字段并打标记；保存前 fromEditorJson() 只把改过的字段
 * 写进这种语言，共享字段还原。在任何语言里改都只影响这一种语言。
 */
final class HomeBlockTextLocalization
{
    public const KEY = '_home_block_i18n';
    public const EDIT_KEY = '_home_block_edit';
    private const MAX_TEXT = 5000;

    /** 按语言存的文字字段（各区块类型用到其中一部分）。 */
    private const FIELDS = [
        'override_title', 'override_description', 'override_content', 'override_button_text', 'override_call_text',
        'override_tag_title', 'override_tag_description', 'custom_title', 'custom_subtitle',
    ];

    /** 区块类型 => 字段 => [首页设置键, 语言包兜底键]：用来认出旧转换抄进来的另一种语言的设置值。 */
    private const INHERITED = [
        'cta' => [
            'override_title' => ['home_cta_title', 'home_cta_title'],
            'override_description' => ['home_cta_desc', 'home_cta_desc'],
            'override_button_text' => ['home_cta_button', 'detail_consult'],
            'override_call_text' => ['home_cta_call_button', ''],
        ],
        'about' => [
            'override_title' => ['home_about_title', ''],
            'override_content' => ['home_about_content', 'home_about_default'],
            'override_button_text' => ['home_about_button', 'home_learn_more'],
            'override_tag_title' => ['home_about_tag_title', ''],
            'override_tag_description' => ['home_about_tag_desc', ''],
        ],
        'testimonials' => [
            'override_title' => ['home_testimonials_title', 'home_testimonials_title'],
            'override_description' => ['home_testimonials_desc', 'home_testimonials_desc'],
        ],
        'advantage' => [
            'override_title' => ['home_advantage_title', 'home_our_advantage'],
            'override_description' => ['home_advantage_desc', 'home_advantage_desc'],
        ],
        'partners' => [
            'override_title' => ['home_links_title', 'footer_partners'],
        ],
    ];

    /** @var array<string,string> */
    private static array $inheritedCache = [];

    /**
     * 渲染：区块数据换成 $language 的文字。编辑器画布预览带标记，字段已是编辑语言的值，原样使用。
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function resolve(array $data, ?string $language = null): array
    {
        if (array_key_exists(self::EDIT_KEY, $data)) {
            return $data;
        }
        $language ??= siteLang();
        $type = (string) ($data['block_type'] ?? '');
        $own = self::store($data[self::KEY] ?? null)[$language] ?? [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $own)) {
                $data[$field] = $own[$field];
            } elseif (is_string($data[$field] ?? null) && self::isOtherLanguageCopy($type, $field, $data[$field], $language)) {
                $data[$field] = '';
            }
        }
        if ($type === 'testimonials' && is_array($data['testimonial_items'] ?? null)
            && self::isOtherLanguageTestimonials($data['testimonial_items'], $language)) {
            // 转换时抄进来的是另一种语言的评价列表：这种语言用自己的（首页设置）
            unset($data['testimonial_items']);
        }
        return $data;
    }

    /**
     * 首页编辑器按 $language 打开：面板与画布显示这种语言的文字。
     *
     * @param array<int,mixed> $sections
     * @return array<int,mixed>
     */
    public static function forEditor(array $sections, string $language): array
    {
        return self::mapBlocks($sections, static function (array $data) use ($language): array {
            $type = (string) ($data['block_type'] ?? '');
            $own = self::store($data[self::KEY] ?? null)[$language] ?? [];
            $marks = [];
            foreach (self::FIELDS as $field) {
                $shared = is_string($data[$field] ?? null) ? $data[$field] : null;
                if (array_key_exists($field, $own)) {
                    $shown = $own[$field];
                } elseif ($shared !== null && !self::isOtherLanguageCopy($type, $field, $shared, $language)) {
                    $shown = $shared;
                } else {
                    $shown = '';
                }
                $marks[$field] = [$shown, $shared];
                if ($shown !== '' || $shared !== null) {
                    $data[$field] = $shown;
                }
            }
            $data[self::EDIT_KEY] = ['lang' => $language, 'fields' => $marks];
            return $data;
        });
    }

    /** 保存前反转 forEditor()：改过的字段只写进编辑语言，共享字段还原。 */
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
        $sections = self::mapBlocks($sections, static fn (array $data): array => self::fromEditorData($data));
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
        $type = (string) ($data['block_type'] ?? '');
        $store = self::store($data[self::KEY] ?? null);
        $edit = $data[self::EDIT_KEY] ?? null;
        unset($data[self::EDIT_KEY]);
        $language = is_array($edit) && is_string($edit['lang'] ?? null) && LanguageRegistry::has($edit['lang']) ? $edit['lang'] : '';
        $marks = is_array($edit) && is_array($edit['fields'] ?? null) ? $edit['fields'] : [];
        foreach (self::FIELDS as $field) {
            $pair = $marks[$field] ?? null;
            if ($language === '' || !is_array($pair) || !is_string($pair[0] ?? null)) {
                continue;
            }
            [$shown, $shared] = [$pair[0], is_string($pair[1] ?? null) ? $pair[1] : null];
            $submitted = $data[$field] ?? null;
            if (is_string($submitted) && $submitted !== $shown) {
                $submitted = mb_substr($submitted, 0, self::MAX_TEXT);
                $inherits = $shared === null || $shared === '' || self::isOtherLanguageCopy($type, $field, $shared, $language);
                if ($submitted === '' && $inherits) {
                    unset($store[$language][$field]);   // 清空 = 这种语言回到首页设置
                } else {
                    $store[$language][$field] = $submitted;
                }
            }
            if ($shared === null) {
                // 打开时没有共享值：编辑器提交了这个字段就留空串（= 跟随首页设置），不把这种语言的文字写进共享层
                if (array_key_exists($field, $data)) {
                    $data[$field] = '';
                }
            } else {
                $data[$field] = $shared;
            }
        }
        $store = array_filter($store, static fn (array $fields): bool => $fields !== []);
        if ($store === []) {
            unset($data[self::KEY]);
        } else {
            $data[self::KEY] = $store;
        }
        return $data;
    }

    /**
     * 存储由客户端连同文档提交，不可信：只留已注册语言、本类字段的字符串值。
     *
     * @return array<string,array<string,string>>
     */
    private static function store(mixed $raw): array
    {
        $result = [];
        foreach (is_array($raw) ? $raw : [] as $language => $fields) {
            if (!is_string($language) || !LanguageRegistry::has($language) || !is_array($fields)) {
                continue;
            }
            foreach (self::FIELDS as $field) {
                if (is_string($fields[$field] ?? null)) {
                    $result[$language][$field] = mb_substr($fields[$field], 0, self::MAX_TEXT);
                }
            }
        }
        return $result;
    }

    /**
     * 共享覆盖文字是不是旧转换从另一种语言的首页设置里抄来的：等于另一种语言的设置值，且与本语言的不同。
     */
    private static function isOtherLanguageCopy(string $type, string $field, string $value, string $language): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        $inheritedHere = self::inherited($type, $field, $language);
        if ($inheritedHere === null || $inheritedHere === $value) {
            return false;
        }
        foreach (self::languages() as $other) {
            if ($other !== $language && self::inherited($type, $field, $other) === $value) {
                return true;
            }
        }
        return false;
    }

    /** 某语言这个字段的首页设置值（与 configLang() 同一顺序）；null = 这个字段没有可继承的设置。 */
    private static function inherited(string $type, string $field, string $language): ?string
    {
        if (str_starts_with($type, 'channel:') && $field === 'override_title') {
            return self::channelName((int) substr($type, 8), $language);
        }
        $rule = self::INHERITED[$type][$field] ?? null;
        if ($rule === null) {
            return null;
        }
        $cacheKey = $type . '|' . $field . '|' . $language;
        if (!isset(self::$inheritedCache[$cacheKey])) {
            $value = (string) config($rule[0] . '_' . $language, '');
            if ($value === '' && $language === (string) config('site_lang', 'zh-CN')) {
                $value = (string) config($rule[0], '');
            }
            if ($value === '' && $rule[1] !== '' && function_exists('langDataFor')) {
                $value = (string) (langDataFor($language)[$rule[1]] ?? '');
            }
            self::$inheritedCache[$cacheKey] = trim($value);
        }
        return self::$inheritedCache[$cacheKey];
    }

    private static function channelName(int $id, string $language): ?string
    {
        if ($id < 1 || !function_exists('channelModel')) {
            return null;
        }
        $cacheKey = 'channel|' . $id . '|' . $language;
        if (!isset(self::$inheritedCache[$cacheKey])) {
            try {
                $channel = channelModel()->find($id);
                if (is_array($channel) && !empty($channel['lang']) && $channel['lang'] !== $language) {
                    $channel = channelModel()->siblingForLang($id, $language);
                }
                self::$inheritedCache[$cacheKey] = is_array($channel) ? trim((string) ($channel['name'] ?? '')) : '';
            } catch (Throwable) {
                self::$inheritedCache[$cacheKey] = '';
            }
        }
        return self::$inheritedCache[$cacheKey] === '' ? null : self::$inheritedCache[$cacheKey];
    }

    /**
     * 区块里的评价列表等于另一种语言首页设置里的评价列表，且本语言有自己的列表。
     *
     * @param array<int|string,mixed> $items
     */
    private static function isOtherLanguageTestimonials(array $items, string $language): bool
    {
        $signature = static function (mixed $list): string {
            $rows = [];
            foreach (is_array($list) ? $list : [] as $row) {
                if (is_array($row)) {
                    $rows[] = [trim((string) ($row['name'] ?? '')), trim((string) ($row['content'] ?? ''))];
                }
            }
            return $rows === [] ? '' : (string) json_encode($rows, JSON_UNESCAPED_UNICODE);
        };
        $listFor = static fn (string $code): string => $signature(json_decode((string) config('home_testimonials_' . $code, ''), true));
        $mine = $signature($items);
        $here = $listFor($language);
        if ($mine === '' || $here === '' || $here === $mine) {
            return false;
        }
        foreach (self::languages() as $other) {
            if ($other !== $language && $listFor($other) === $mine) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private static function languages(): array
    {
        $languages = function_exists('enabledLanguages') ? array_map('strval', array_keys(enabledLanguages())) : [];
        return array_values(array_unique(array_merge($languages, [(string) config('site_lang', 'zh-CN')])));
    }

    /**
     * 对文档里每个 home-block 的 data 调用 $visit（含容器里的子元素）。
     *
     * @param array<int,mixed> $sections
     * @param callable(array<string,mixed>):array<string,mixed> $visit
     * @return array<int,mixed>
     */
    private static function mapBlocks(array $sections, callable $visit): array
    {
        $walk = static function (array $element) use (&$walk, $visit): array {
            $data = is_array($element['data'] ?? null) ? $element['data'] : null;
            if ($data === null) {
                return $element;
            }
            if (($element['type'] ?? '') === 'home-block') {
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

    /**
     * 测试用：设置变化后重新读取继承值。
     *
     * @psalm-suppress PossiblyUnusedMethod 只由单元测试调用
     */
    public static function resetCache(): void
    {
        self::$inheritedCache = [];
    }
}
