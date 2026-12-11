<?php
/**
 * 发布确认框里的「影响了什么」（2.4.0 执行单第 03 项，只读、不落库）。
 *
 * 首页：只有一份共享文档，各语言文字存在元素 data 里的按语言映射中。把待发布文档与线上发布版本
 * 拆成「各语言自己的部分」与「共享部分」分别比较：
 *   - 某语言自己的部分变了 → 这种语言有改动；
 *   - 共享部分（版式、图片、链接、源语言文字、区块增删与顺序…）变了 → 所有语言都受影响，逐条列出字段。
 * 产品详情模板：一份模板按作用域服务一种或全部语言；列出作用域里的语言、各语言发布后会使用它的产品数
 * （复用影响预览的同一判定，有时间上限，没查完就标出），以及模板里引用的共享组件。
 */

declare(strict_types=1);

final class PublishImpactSummary
{
    /** 元素 data 里本身就是 {语言: …} 的键 */
    private const LANG_MAP_KEYS = ['_home_block_i18n', 'stats_labels', 'advantage_texts', 'product_selection'];
    /** 元素 data 里 {lang, texts: {语言: …}} 形态的键（HomeItemListLocalization 子类）：只有 texts 按语言 */
    private const LANG_TEXTS_KEYS = ['_home_faq_i18n', '_home_cta_i18n', '_home_testimonials_i18n'];
    private const MAX_SHARED_ITEMS = 8;
    private const MAX_FIELDS = 6;

    /**
     * @param array<int,mixed> $draftSections 将要发布的 sections（已经过与发布相同的整理）
     * @param array<int,mixed>|null $publishedSections 线上发布版本；null = 从未发布
     * @param array<string,string> $languages 已启用语言 code => 名称
     * @return array{first_publish:bool,scope:string,languages:list<array{code:string,label:string,own:bool}>,shared_changed:bool,shared:list<array{label:string,change:string,fields:list<string>}>,shared_more:int}
     * @psalm-api 调用方 admin/blox_home_api.php 不在 Psalm 检查范围内
     */
    public static function home(array $draftSections, ?array $publishedSections, array $languages): array
    {
        $draftLang = [];
        $publishedLang = [];
        $draftShared = self::splitLanguages($draftSections, '', $draftLang);
        $publishedShared = $publishedSections === null ? [] : self::splitLanguages($publishedSections, '', $publishedLang);

        $changedLanguages = [];
        foreach (array_unique(array_merge(array_keys($draftLang), array_keys($publishedLang))) as $code) {
            $code = (string) $code;
            if (self::canonical($draftLang[$code] ?? []) !== self::canonical($publishedLang[$code] ?? [])) {
                $changedLanguages[$code] = true;
            }
        }
        $shared = $publishedSections === null ? [] : self::sharedChanges(
            is_array($draftShared) ? $draftShared : [],
            is_array($publishedShared) ? $publishedShared : []
        );
        $sharedChanged = $publishedSections === null
            ? $draftSections !== []
            : self::canonical($draftShared) !== self::canonical($publishedShared);
        // 首次发布（所有语言都改用构建器首页）或共享部分有改动时，每种已启用语言的访客都会看到变化，
        // 没有自己文字的语言（例如只用默认文字的日文）也要列出；只改了某种语言自己的文字时只列那几种。
        $allEnabled = $publishedSections === null || $sharedChanged;

        $orderedLanguages = [];
        foreach ($languages as $code => $label) {
            $code = (string) $code;
            if ($allEnabled || isset($changedLanguages[$code])) {
                $orderedLanguages[] = ['code' => $code, 'label' => (string) $label, 'own' => isset($changedLanguages[$code])];
            }
            unset($changedLanguages[$code]);
        }
        // 文档里还存着已停用语言的改动：照样列出，别让它悄悄上线
        foreach (array_keys($changedLanguages) as $code) {
            $orderedLanguages[] = ['code' => (string) $code, 'label' => (string) $code, 'own' => true];
        }

        return [
            'first_publish' => $publishedSections === null,
            'scope' => $allEnabled ? 'all' : ($orderedLanguages === [] ? 'none' : 'languages'),
            'languages' => $orderedLanguages,
            'shared_changed' => $sharedChanged,
            'shared' => array_slice($shared, 0, self::MAX_SHARED_ITEMS),
            'shared_more' => max(0, count($shared) - self::MAX_SHARED_ITEMS),
        ];
    }

    /**
     * @param array<string,mixed>|null $scope 草稿的有效条件（DetailTemplateProvider::scopeFromSettings）
     * @param array<int,mixed> $sections 草稿 sections
     * @param array<string,string> $languages availableLanguages()
     * @return array<string,mixed>
     */
    public static function productTemplate(int $templateId, ?array $scope, array $sections, array $languages, bool $canReadContent): array
    {
        $normalized = $scope === null ? null : DetailTemplateResolver::normalizeScope($scope);
        $allLanguages = $normalized !== null && (string) $normalized['lang'] === '';
        $domain = DetailTemplatePublishGuard::domainFor('product', [$scope]);
        $counts = null;
        $complete = true;
        if ($canReadContent && $scope !== null) {
            $page = DetailTemplateImpactPreview::scan('product', $templateId, $scope, 0, DetailTemplatePublishGuard::pageRowLimit() * 4, 2.0);
            $counts = is_array($page['won_by_lang'] ?? null) ? $page['won_by_lang'] : [];
            $complete = (bool) $page['complete'];
        }
        $languageRows = [];
        foreach ($domain['langs'] as $code) {
            $languageRows[] = [
                'code' => (string) $code,
                'label' => (string) ($languages[$code] ?? $code),
                'products' => $counts === null ? null : (int) ($counts[$code] ?? 0),
            ];
        }

        $components = [];
        $usage = BloxComponents::usage();
        foreach (array_keys(BloxComponents::collectReferences($sections)) as $uuid) {
            $definition = BloxComponents::find((string) $uuid);
            $docs = (int) ($usage[$uuid]['docs'] ?? 0);
            $usedHere = in_array('template:' . $templateId, BloxComponents::usedIn((string) $uuid), true);
            $components[] = [
                'name' => is_array($definition) ? (string) ($definition['name'] ?? $uuid) : (string) $uuid,
                // 本模板之外还有几处在用同一个组件（引用索引按保存更新，本模板已保存过就要扣掉自己）
                'elsewhere' => max(0, $docs - ($usedHere ? 1 : 0)),
            ];
        }

        return [
            'all_languages' => $allLanguages,
            'languages' => $languageRows,
            'counts_complete' => $complete,
            'components' => $components,
        ];
    }

    /**
     * 递归拆出按语言存的映射：返回去掉这些映射后的共享部分，按语言的部分按「路径 => 值」收进 $byLang。
     *
     * @param array<string,array<string,mixed>> $byLang
     */
    private static function splitLanguages(mixed $node, string $path, array &$byLang): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        $out = [];
        foreach ($node as $key => $value) {
            $childPath = $path . '/' . $key;
            if (is_string($key) && in_array($key, self::LANG_MAP_KEYS, true) && is_array($value) && !array_is_list($value)) {
                foreach ($value as $code => $slice) {
                    $byLang[(string) $code][$childPath] = $slice;
                }
                continue;
            }
            if (is_string($key) && in_array($key, self::LANG_TEXTS_KEYS, true) && is_array($value)) {
                $texts = $value['texts'] ?? null;
                if (is_array($texts) && !array_is_list($texts)) {
                    foreach ($texts as $code => $slice) {
                        $byLang[(string) $code][$childPath] = $slice;
                    }
                }
                unset($value['texts']);
                $out[$key] = $value;
                continue;
            }
            $out[$key] = self::splitLanguages($value, $childPath, $byLang);
        }
        return $out;
    }

    /**
     * 共享部分逐区块、逐元素比较（按 id 对应，没有 id 退回位置）。
     *
     * @param array<int,mixed> $draft
     * @param array<int,mixed> $published
     * @return list<array{label:string,change:string,fields:list<string>}>
     */
    private static function sharedChanges(array $draft, array $published): array
    {
        $changes = [];
        $draftById = self::keyed($draft, 's');
        $publishedById = self::keyed($published, 's');
        if (array_keys(array_intersect_key($draftById, $publishedById)) !== array_keys(array_intersect_key($publishedById, $draftById))) {
            $changes[] = ['label' => __('blox_publish_impact_sections'), 'change' => 'order', 'fields' => []];
        }
        foreach ($draftById as $id => $section) {
            if (!isset($publishedById[$id])) {
                $changes[] = ['label' => self::sectionLabel($section), 'change' => 'added', 'fields' => []];
                continue;
            }
            $before = $publishedById[$id];
            if (self::canonical($section) === self::canonical($before)) {
                continue;
            }
            $draftElements = self::elementsOf($section);
            $publishedElements = self::elementsOf($before);
            $elementChanged = false;
            foreach ($draftElements as $elementId => $element) {
                $old = $publishedElements[$elementId] ?? null;
                if ($old === null) {
                    $changes[] = ['label' => self::elementLabel($element), 'change' => 'added', 'fields' => []];
                    $elementChanged = true;
                    continue;
                }
                if (self::canonical($element) === self::canonical($old)) {
                    continue;
                }
                $changes[] = ['label' => self::elementLabel($element), 'change' => 'changed', 'fields' => self::changedFields($element, $old)];
                $elementChanged = true;
            }
            foreach ($publishedElements as $elementId => $element) {
                if (!isset($draftElements[$elementId])) {
                    $changes[] = ['label' => self::elementLabel($element), 'change' => 'removed', 'fields' => []];
                    $elementChanged = true;
                }
            }
            if (!$elementChanged) {
                // 区块自身的设置（背景、间距、列宽…）
                $changes[] = ['label' => self::sectionLabel($section), 'change' => 'changed', 'fields' => self::changedFields(
                    ['data' => is_array($section['settings'] ?? null) ? $section['settings'] : [], 'columns' => $section['columns'] ?? []],
                    ['data' => is_array($before['settings'] ?? null) ? $before['settings'] : [], 'columns' => $before['columns'] ?? []]
                )];
            }
        }
        foreach ($publishedById as $id => $section) {
            if (!isset($draftById[$id])) {
                $changes[] = ['label' => self::sectionLabel($section), 'change' => 'removed', 'fields' => []];
            }
        }
        return $changes;
    }

    /** @return list<string> */
    private static function changedFields(array $element, array $old): array
    {
        $fields = [];
        $data = is_array($element['data'] ?? null) ? $element['data'] : [];
        $oldData = is_array($old['data'] ?? null) ? $old['data'] : [];
        foreach (array_unique(array_merge(array_keys($data), array_keys($oldData))) as $key) {
            if (self::canonical($data[$key] ?? null) !== self::canonical($oldData[$key] ?? null)) {
                $fields[] = (string) $key;
            }
        }
        foreach ($element as $key => $value) {
            if ($key === 'data' || $key === 'id' || $key === 'type') continue;
            if (self::canonical($value) !== self::canonical($old[$key] ?? null)) {
                $fields[] = (string) $key;
            }
        }
        $fields = array_values(array_unique($fields));
        return count($fields) > self::MAX_FIELDS ? array_merge(array_slice($fields, 0, self::MAX_FIELDS), ['…']) : $fields;
    }

    /** @return array<string,array<string,mixed>> */
    private static function keyed(array $items, string $prefix): array
    {
        $out = [];
        foreach (array_values($items) as $index => $item) {
            if (!is_array($item)) continue;
            $id = isset($item['id']) && is_string($item['id']) && $item['id'] !== '' ? $item['id'] : $prefix . $index;
            $out[$id] = $item;
        }
        return $out;
    }

    /**
     * 区块里所有元素（含嵌套子元素），按 id 收集
     * @param array<array-key,mixed> $section
     * @return array<string,array<string,mixed>>
     */
    private static function elementsOf(array $section): array
    {
        $out = [];
        $columns = $section['columns'] ?? null;
        if (!is_array($columns)) return $out;
        $walk = static function (array $elements, string $path) use (&$walk, &$out): void {
            foreach (array_values($elements) as $index => $element) {
                if (!is_array($element)) continue;
                $id = isset($element['id']) && is_string($element['id']) && $element['id'] !== '' ? $element['id'] : $path . $index;
                $children = is_array($element['children'] ?? null) ? $element['children'] : [];
                unset($element['children']);
                $out[$id] = $element;
                $walk($children, $id . '/');
            }
        };
        foreach (array_values($columns) as $ci => $column) {
            $elements = is_array($column) ? ($column['elements'] ?? null) : null;
            if (is_array($elements)) $walk($elements, 'c' . $ci . '/');
        }
        return $out;
    }

    private static function elementLabel(array $element): string
    {
        $type = (string) ($element['type'] ?? '');
        $data = is_array($element['data'] ?? null) ? $element['data'] : [];
        if ($type === 'home-block' && class_exists(HomeBloxDocument::class)) {
            $label = HomeBloxDocument::legacyLabel((string) ($data['block_type'] ?? ''));
            if ($label !== '') return $label;
        }
        $registered = class_exists(BuilderRegistry::class) ? BuilderRegistry::get($type) : null;
        return $registered !== null ? $registered->label() : $type;
    }

    private static function sectionLabel(array $section): string
    {
        foreach (self::elementsOf($section) as $element) {
            return self::elementLabel($element);
        }
        return __('blox_publish_impact_section');
    }

    /**
     * 与键序无关的比较值。键值对里的空串与缺这个键视为相同：编辑器把「没有共享值」的覆盖文字存成空串
     * （HomeBlockTextLocalization::fromEditorData，空串 = 跟随首页设置），访客看到的并没有变，不能列成改动。
     */
    private static function canonical(mixed $value): string
    {
        if ($value === '') $value = null;
        $sort = static function (mixed $node) use (&$sort): mixed {
            if (!is_array($node)) return $node;
            if (!array_is_list($node)) {
                $node = array_filter($node, static fn (mixed $item): bool => $item !== '');
                ksort($node);
            }
            return array_map($sort, $node);
        };
        return (string) json_encode($sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
