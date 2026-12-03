<?php

declare(strict_types=1);
require_once dirname(__DIR__) . '/i18n/LanguageRegistry.php';
require_once dirname(__DIR__) . '/lang_url.php';
require_once dirname(__DIR__) . '/i18n/LocalizedUrl.php';

/** Language provenance for ordinary elements created from a classic About block. */
final class HomeAboutLocalization
{
    public const KEY = '_home_about_i18n';
    public const EDIT_KEY = '_home_about_edit';
    private const ROLES = [
        'title' => ['heading', 'text', ['override_title']],
        'body' => ['text', 'html', ['override_content']],
        'button' => ['button', 'text', ['override_button_text']],
        'image' => ['image', 'alt', ['override_title']],
        'caption' => ['text', 'html', ['override_tag_title', 'override_tag_description']],
    ];

    /** @param array<string,mixed> $section @param array<string,string> $inherited @return array<string,mixed> */
    public static function bind(array $section, array $inherited): array
    {
        return self::map($section, static function (array $element) use ($inherited): array {
            $role = substr((string) ($element['id'] ?? ''), (int) strrpos((string) ($element['id'] ?? ''), '_') + 1);
            $rule = self::ROLES[$role] ?? null;
            if ($rule === null || ($element['type'] ?? '') !== $rule[0]) {
                return $element;
            }
            $data = $element['data'];
            $fields = [];
            $field = $rule[1];
            $original = (string) ($data[$field] ?? '');
            $parts = [];
            foreach ($rule[2] as $key) {
                $value = $inherited[$key] ?? '';
                if ($value === '') {
                    continue;
                }
                if ($field === 'html') {
                    // 必须与 HomeAboutContent 生成 HTML 时用的是同一个转义函数。
                    // 用生产 e() 会在非法 UTF-8 上返回空串，needle 退化成 '><'，
                    // 命中 </h3><p 这类标签缝隙，读取期把译文插成标签外裸文本（F1）。
                    $needle = self::needle($value);
                    // 退化或多处命中都不能建立绑定：宁可不翻译，也不要错翻或改写结构。
                    if ($needle === null || substr_count($original, $needle) !== 1) {
                        continue;
                    }
                    $parts[$key] = $value;
                    continue;
                }
                if ($original === $value) {
                    $parts[$key] = $value;
                }
            }
            if ($parts !== []) {
                $fields[$field] = ['source' => $original, 'parts' => $parts];
            }
            if ($role === 'button' && ($data['url'] ?? '') === ($inherited['override_button_url'] ?? '')
                && configJsonLang('home_about_link') === '') {
                $fields['url'] = ['source' => $data['url'], 'parts' => ['override_button_url' => $data['url']]];
            }
            if ($fields !== []) {
                $element['data'][self::KEY] = ['lang' => siteLang(), 'fields' => $fields];
            }
            return $element;
        });
    }

    /** Read-time compatibility only: never save, publish or rebuild the layout. @param array<string,mixed> $section @return array<string,mixed> */
    public static function localize(array $section, bool $forEditor = false): array
    {
        $language = siteLang();
        $default = (string) config('site_lang', 'zh-CN');
        $target = null;
        $legacyByLanguage = [];
        $section = self::map($section, static function (array $element) use ($section, $language, $default, $forEditor, &$target, &$legacyByLanguage): array {
            $data = $element['data'];
            if (array_key_exists(self::EDIT_KEY, $data)) {
                // 编辑器提交的画布预览：字段已是编辑语言的显示值（含未保存的改动），不能再按存储值换一遍。
                return $element;
            }
            $synthesized = !array_key_exists(self::KEY, $data);
            if ($synthesized) {
                // Old converters did not retain provenance. Only recognize their exact IDs and field values.
                if (!preg_match('/^((?:about_[a-f0-9]{12}|home_s_[0-9]+))_(title|body|button|image|caption)$/D', (string) ($element['id'] ?? ''), $match)) {
                    return $element;
                }
                $prefix = $match[1];
                $columnIds = array_column($section['columns'] ?? [], 'id');
                if (!in_array($prefix . '_text', $columnIds, true) || !in_array($prefix . '_visual', $columnIds, true)) {
                    return $element;
                }
                $role = $match[2];
                $rule = self::ROLES[$role];
                if (($element['type'] ?? '') !== $rule[0]) {
                    return $element;
                }
                $original = $data[$rule[1]] ?? null;
                if (!is_string($original)) {
                    return $element;
                }
                // 旧快照没记录写作语言。不能假定是「当前默认语言」——站点换过默认语言后
                //（如中文内容、默认改成日语），按默认语言比对永远对不上，译文就再也不生效。
                // 依次按默认语言与其它语言的原始站点值比对，完全一致的那个才是写作语言。
                $authored = null;
                foreach (array_unique([$default, 'zh-CN', 'en', 'ja', 'zh-TW']) as $candidate) {
                    $legacyByLanguage[$candidate] ??= self::legacyValues($candidate);
                    if (self::legacyFieldMatches($role, $original, $legacyByLanguage[$candidate])) {
                        $authored = $candidate;
                        break;
                    }
                }
                // 写作语言本身的渲染不需要绑定；编辑器里仍要推断出来，保存时才能替其它语言记住译文锚点。
                if ($authored === null || ($authored === $language && !$forEditor)) {
                    return $element;
                }
                $legacy = $legacyByLanguage[$authored];
                $parts = array_intersect_key($legacy, array_flip($rule[2]));
                $data[self::KEY] = ['lang' => $authored, 'fields' => [$rule[1] => ['source' => $original, 'parts' => $parts]]];
                if ($role === 'button' && ($data['url'] ?? '') === $legacy['override_button_url']
                    && (string) config('home_about_link', '') === '') {
                    $data[self::KEY]['fields']['url'] = ['source' => $data['url'], 'parts' => ['override_button_url' => $data['url']]];
                }
            }
            $binding = $data[self::KEY] ?? null;
            if (!is_array($binding) || !is_string($binding['lang'] ?? null)
                || !LanguageRegistry::has($binding['lang']) || !is_array($binding['fields'] ?? null)) {
                return $element;
            }
            $allowed = match ($element['type'] ?? '') {
                'heading' => ['text'], 'text' => ['html'], 'button' => ['text', 'url'], 'image' => ['alt'], default => [],
            };
            $isSource = $binding['lang'] === $language;
            if ($isSource && !$forEditor) {
                return $element;
            }
            $target = $isSource ? $target : ($target ?? HomeAboutContent::resolve(channelModel()->findBySlugLang('about')));
            $shown = [];
            $shared = [];
            foreach ($binding['fields'] as $field => $entry) {
                if (!is_string($field) || !in_array($field, $allowed, true) || !is_array($entry)
                    || !is_string($entry['source'] ?? null) || !is_array($entry['parts'] ?? null)
                    || !is_string($data[$field] ?? null)) {
                    continue;
                }
                $value = $data[$field];
                // 仍跟着绑定的值：转换时的原文，或之后在写作语言编辑器里改出的新原文（current）。
                $linked = $value === $entry['source'] || (is_string($entry['current'] ?? null) && $value === $entry['current']);
                if ($isSource) {
                    // 写作语言编辑器只标记仍跟着绑定的字段；保存时记下新原文，其它语言继续按旧原文取译文。
                    if ($linked) {
                        $shown[$field] = $value;
                        $shared[$field] = $value;
                    }
                    continue;
                }
                // 在该语言编辑器里改过的值（已过保存管线净化）优先：写作语言之后怎么改都不影响它。
                $override = $binding['overrides'][$language][$field] ?? null;
                $display = is_string($override) ? $override
                    : ($linked ? self::translate((string) ($element['type'] ?? ''), $field, $entry, (array) $target, $value) : $value);
                $data[$field] = $display;
                // 编辑器里每个绑定字段都带标记——包括回落显示原文的：在这里的改动只属于这一种语言。
                $shown[$field] = $display;
                $shared[$field] = $value;
            }
            if ($forEditor) {
                if ($shown === []) {
                    return $element;
                }
                if ($synthesized) {
                    // 旧快照的推断绑定只放进编辑标记：未改动保存时共享文档保持原样。
                    unset($data[self::KEY]);
                }
                $data[self::EDIT_KEY] = ['lang' => $language, 'binding' => $binding, 'shown' => $shown, 'shared' => $shared];
            }
            $element['data'] = $data;
            return $element;
        });
        // 编辑器面板显示、保存的是存储值；只有渲染输出才换成当前语言的地址。
        return $forEditor ? $section : self::localizeButtonLink($section);
    }

    /**
     * 渲染时让关于区块自带的 CTA 留在访客正在看的语言（含简体站点的繁体视图——它读简体数据，上面的
     * 译文绑定按数据语言判断，不会替换地址，/about.html 就落回简体页）。走与轮播、CTA 同一个
     * LocalizedUrl::siteLink：未带语言前缀的站内页面地址换成当前语言的地址；外链、锚点、
     * 已带语言前缀（明确指定另一语言）的地址和默认语言原样返回。
     * @param array<string,mixed> $section @return array<string,mixed>
     */
    private static function localizeButtonLink(array $section): array
    {
        $columnIds = array_column(array_filter($section['columns'] ?? [], 'is_array'), 'id');
        return self::map($section, static function (array $element) use ($columnIds): array {
            $url = $element['data']['url'] ?? null;
            $id = (string) ($element['id'] ?? '');
            $prefix = str_ends_with($id, '_button') ? substr($id, 0, -strlen('_button')) : '';
            if (($element['type'] ?? '') !== 'button' || !is_string($url) || $url === '' || $prefix === ''
                || !in_array($prefix . '_text', $columnIds, true) || !in_array($prefix . '_visual', $columnIds, true)) {
                return $element;
            }
            $element['data']['url'] = LocalizedUrl::siteLink($url);
            return $element;
        });
    }

    /** Homepage editor view: panel fields show the editing language, like the canvas. @param array<int,mixed> $sections @return array<int,mixed> */
    public static function forEditor(array $sections): array
    {
        foreach ($sections as $index => $section) {
            if (is_array($section)) {
                $sections[$index] = self::localize($section, true);
            }
        }
        return $sections;
    }

    /** Before the save pipeline: record which shown translations were actually edited (raw input vs shown value). */
    public static function markEditorChanges(string $json): string
    {
        if (!str_contains($json, self::EDIT_KEY)) {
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
            if (!is_array($section)) {
                continue;
            }
            $sections[$index] = self::map($section, static function (array $element): array {
                $edit = $element['data'][self::EDIT_KEY] ?? null;
                if (!is_array($edit)) {
                    return $element;
                }
                /** @var array<array-key,mixed> $shown */
                $shown = is_array($edit['shown'] ?? null) ? $edit['shown'] : [];
                $edit['fields'] = array_map('strval', array_keys($shown));
                $changed = [];
                foreach ($shown as $field => $value) {
                    if (($element['data'][$field] ?? null) !== $value) {
                        $changed[] = (string) $field;
                    }
                }
                $edit['changed'] = $changed;
                unset($edit['shown']);
                $element['data'][self::EDIT_KEY] = $edit;
                return $element;
            });
        }
        if ($isList) {
            $decoded = $sections;
        } else {
            $decoded['sections'] = $sections;
        }
        return json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $json;
    }

    /**
     * After the save pipeline, by editing language:
     * - another language: edited fields become that language's overrides (already sanitized) and the shared
     *   document keeps its own text, so editing English never overwrites Chinese — also when English was
     *   showing the Chinese text as a fallback;
     * - the authoring language: the edited text stays in the shared document and is recorded as the binding's
     *   current source, so other languages keep their translation (anchored to the original) and overrides.
     * @param array<int,mixed> $sections @return array<int,mixed>
     */
    public static function fromEditor(array $sections): array
    {
        foreach ($sections as $index => $section) {
            if (!is_array($section)) {
                continue;
            }
            $sections[$index] = self::map($section, static function (array $element): array {
                $data = $element['data'];
                if (!array_key_exists(self::EDIT_KEY, $data)) {
                    return $element;
                }
                $edit = $data[self::EDIT_KEY];
                unset($data[self::EDIT_KEY]);
                $element['data'] = $data;
                $language = is_array($edit) && is_string($edit['lang'] ?? null) ? $edit['lang'] : '';
                $binding = is_array($data[self::KEY] ?? null) ? $data[self::KEY] : ($edit['binding'] ?? null);
                if (!LanguageRegistry::has($language) || !is_array($binding) || !is_string($binding['lang'] ?? null)
                    || !LanguageRegistry::has($binding['lang']) || !is_array($binding['fields'] ?? null)) {
                    return $element;
                }
                $isSource = $binding['lang'] === $language;
                $changed = (array) ($edit['changed'] ?? []);
                $shared = is_array($edit['shared'] ?? null) ? $edit['shared'] : [];
                $edited = false;
                foreach ((array) ($edit['fields'] ?? []) as $field) {
                    $source = is_string($field) ? ($binding['fields'][$field]['source'] ?? null) : null;
                    if (!is_string($field) || !is_string($source) || !array_key_exists($field, $data)) {
                        continue;
                    }
                    $isChanged = in_array($field, $changed, true) && is_string($data[$field]);
                    if ($isSource) {
                        if ($isChanged) {
                            if ($data[$field] === $source) {
                                unset($binding['fields'][$field]['current']);
                            } else {
                                $binding['fields'][$field]['current'] = $data[$field];
                            }
                            $edited = true;
                        }
                        continue;
                    }
                    if ($isChanged) {
                        $binding['overrides'][$language][$field] = $data[$field];
                        $edited = true;
                    }
                    // 共享文档放回打开编辑器时存的值（标记来自客户端，再过一遍同一套净化）；旧标记没有它时用绑定原文。
                    $data[$field] = self::sanitizeField($element, $field, $shared[$field] ?? $source);
                }
                if ($edited) {
                    $data[self::KEY] = $binding;
                }
                $element['data'] = $data;
                return $element;
            });
        }
        return $sections;
    }

    /** 译文：按转换时的原文定位站点值，换成当前语言的站点译文；没有可用译文时返回当前值。 @param array<string,mixed> $entry @param array<string,string> $target */
    private static function translate(string $type, string $field, array $entry, array $target, string $value): string
    {
        $replacements = [];
        $collisions = [];
        $translated = $entry['source'];
        foreach ($entry['parts'] as $key => $source) {
            $allowedKeys = match ($field) {
                'url' => ['override_button_url'], 'alt' => ['override_title'],
                'html' => ['override_content', 'override_tag_title', 'override_tag_description'],
                default => $type === 'button' ? ['override_button_text'] : ['override_title'],
            };
            if (!in_array($key, $allowedKeys, true) || !is_string($source) || $source === '' || !isset($target[$key]) || $target[$key] === '') {
                continue;
            }
            if ($field === 'html') {
                $needle = self::needle($source);
                if ($needle === null || substr_count($entry['source'], $needle) !== 1) {
                    // 退化串或多处命中：跳过，不做替换。
                    continue;
                }
                if (isset($replacements[$needle]) && $replacements[$needle] !== '>' . self::escape($target[$key]) . '<') {
                    // 标题与描述文本相同，但译文不同：strtr 无法按位置区分，
                    // 两边都撤掉而不是让后者覆盖前者（F4）。
                    $collisions[$needle] = true;
                    continue;
                }
                $replacements[$needle] = '>' . self::escape($target[$key]) . '<';
            } elseif ($entry['source'] === $source) {
                $translated = $target[$key];
            }
        }
        if ($field === 'html') {
            foreach (array_keys($collisions) as $needle) {
                unset($replacements[$needle]);
            }
            $translated = $replacements === [] ? $entry['source'] : strtr($entry['source'], $replacements);
        }
        // A missing translation never erases the saved content: it falls back to the current text.
        return $translated !== $entry['source'] ? $translated : $value;
    }

    /** 与保存管线同一套元素净化，只取一个字段。 @param array<string,mixed> $element */
    private static function sanitizeField(array $element, string $field, mixed $value): mixed
    {
        $probe = ['id' => 'probe', 'type' => (string) ($element['type'] ?? ''), 'data' => [$field => $value]];
        $normalized = BloxDocumentPipeline::normalizeSections([['columns' => [['elements' => [$probe]]]]], 'home_about');
        return $normalized[0]['columns'][0]['elements'][0]['data'][$field] ?? '';
    }

    /**
     * 与 HomeAboutContent 生成 HTML 时**同一个**转义。
     * 单独留一个入口，避免两端再次漂开（v1.19.9 审计 F1 的根因就是漂开了）。
     */
    private static function escape(string $text): string
    {
        return HomeAboutContent::escape($text);
    }

    /**
     * 构造用于在生成 HTML 里定位某个继承值的匹配串。
     *
     * 转义后为空说明这个值无法在 HTML 里被可靠定位（例如含非法 UTF-8），
     * 此时返回 null —— 绝不能退化成 '><'，那会命中标签缝隙。
     */
    private static function needle(string $value): ?string
    {
        $escaped = self::escape($value);
        return $escaped === '' ? null : '>' . $escaped . '<';
    }

    /** @param array<string,mixed> $section @param callable(array<string,mixed>):array<string,mixed> $visit @return array<string,mixed> */
    private static function map(array $section, callable $visit): array
    {
        $walk = static function (array $element) use (&$walk, $visit): array {
            $element['data'] = is_array($element['data'] ?? null) ? $element['data'] : [];
            if (is_array($element['data']['children'] ?? null)) {
                foreach ($element['data']['children'] as $index => $child) {
                    if (is_array($child)) {
                        $element['data']['children'][$index] = $walk($child);
                    }
                }
            }
            return $visit($element);
        };
        foreach ($section['columns'] ?? [] as $columnIndex => $column) {
            foreach ($column['elements'] ?? [] as $elementIndex => $element) {
                if (is_array($element)) {
                    $section['columns'][$columnIndex]['elements'][$elementIndex] = $walk($element);
                }
            }
        }
        return $section;
    }

    /** Old snapshots can only be attributed while their original site values still agree. @return array<string,string> */
    private static function legacyValues(string $language): array
    {
        if (!LanguageRegistry::has($language)) {
            return [];
        }
        // 语言包未装或未译全时按 langDataFor 的回落顺序补齐（中文兜底 + 英文垫层）
        $source = $language === 'zh-TW' ? 'zh-CN' : $language;
        $pack = function_exists('langDataFor') ? langDataFor($source)
            : require ROOT_PATH . '/lang/' . (is_file(ROOT_PATH . '/lang/' . $source . '.php') ? $source : 'zh-CN') . '.php';
        $read = static fn(string $key, string $fallback = ''): string => (string) (config($key . '_' . $language, '') ?: config($key, $fallback));
        $site = $read('site_name');
        $channel = channelModel()->findBySlug('about');
        if ($channel !== null && !empty($channel['lang']) && $channel['lang'] !== $language) {
            $channel = channelModel()->siblingForLang((int) $channel['id'], $language);
        }
        return [
            'override_title' => $read('home_about_title') ?: ($site === '' ? $pack['home_about_title'] : str_replace(':site', $site, $pack['home_about_title_site'])),
            'override_content' => $read('home_about_content', $pack['home_about_default']),
            'override_tag_title' => $read('home_about_tag_title'),
            'override_tag_description' => $read('home_about_tag_desc'),
            'override_button_text' => $read('home_about_button') ?: $pack['home_learn_more'],
            'override_button_url' => $read('home_about_link') ?: ($channel === null ? '' : self::channelUrlInLanguage($channel, $language)),
        ];
    }

    /** channelUrl uses the request language, even when passed a translated row. @param array<string,mixed> $channel */
    private static function channelUrlInLanguage(array $channel, string $language): string
    {
        $url = channelUrl($channel);
        if (($channel['type'] ?? '') === 'link') {
            return $url;
        }
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (isset($query['yk_route']) && is_string($query['yk_route'])) {
            if ($language === (string) config('site_lang', 'zh-CN')) {
                unset($query['lang']);
            } else {
                $query['lang'] = $language;
            }
            return (string) parse_url($url, PHP_URL_PATH) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $prefix = langPrefix();
        if ($prefix !== '' && str_starts_with($url, $prefix . '/')) {
            $url = substr($url, strlen($prefix));
        }
        return langPrefix($language) . $url;
    }

    /** @param array<string,string> $values */
    private static function legacyFieldMatches(string $role, string $original, array $values): bool
    {
        if ($values === []) {
            return false;
        }
        if ($role === 'body') {
            foreach (['', ' text-white'] as $tone) {
                if ($original === '<p class="text-lg leading-relaxed' . $tone . '">' . self::escape($values['override_content']) . '</p>') {
                    return true;
                }
            }
            return false;
        }
        if ($role === 'caption') {
            // Both shipped badge variants, including the first converter's missing paragraph margin reset.
            foreach (['', ' m-0'] as $margin) {
                $html = '<div class="bg-primary text-white rounded-lg p-6">';
                if ($values['override_tag_title'] !== '') {
                    $html .= '<h3 class="text-xl font-bold text-white m-0">' . self::escape($values['override_tag_title']) . '</h3>';
                }
                if ($values['override_tag_description'] !== '') {
                    $html .= '<p class="text-white' . $margin . '">' . self::escape($values['override_tag_description']) . '</p>';
                }
                if ($original === $html . '</div>') {
                    return true;
                }
            }
            return false;
        }
        return $original === ($values[self::ROLES[$role][2][0]] ?? null);
    }
}
