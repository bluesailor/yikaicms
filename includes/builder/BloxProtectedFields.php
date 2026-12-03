<?php
declare(strict_types=1);

/** Compare protected authoring fields against server-owned document data only. */
final class BloxProtectedFields
{
    // 站点数据绑定（site_field / site_image_field / site_text_field / site_url_field）自 v1.20.2 起为免费能力，
    // 不属于受保护字段；未授权站点同样可以新增、修改和删除。

    /**
     * 循环字段绑定：只在循环模板（list-dynamic / content-catalog）内部才生效，也只在那里受保护。
     * 标题、文本、按钮、图片的这些控件带默认值（如 loop_field = title），插入到循环外时数据里照样有，
     * 但渲染器只在循环里读取它们（DynamicLoopTemplateRenderer）；若在循环外也当绑定保护，
     * 未授权站点连普通标题都插不进去。
     */
    private const LOOP_BINDING_KEYS = ['loop_field', 'loop_url_field', 'loop_alt_field', 'loop_link_field', 'loop_text_field'];

    /**
     * @param array $converted 同一份可信文档经编辑器自动转换（BloxPresetClasses::migrateSections：
     *        已收编为全局类的样式预设改挂类）后的形态。编辑器打开文档时总会做这一步，
     *        所以每个受保护节点与原样或与转换后一致都算「保留」；其余差异照旧拒绝。
     */
    public static function forValidation(array $sections, array $trusted, array $denied, ?array $converted = null): array
    {
        $before = [];
        $after = [];
        self::project($trusted, $denied, $before, allowLegacyDuplicateIds: true);
        $submittedClasses = [];
        $stripped = self::project($sections, $denied, $after, $submittedClasses);
        $alternative = $before;
        $convertedClasses = [];
        if ($converted !== null && $converted !== $trusted) {
            $alternative = [];
            self::project($converted, $denied, $alternative, $convertedClasses, allowLegacyDuplicateIds: true);
        }
        foreach (array_keys($before + $alternative + $after) as $key) {
            $value = $after[$key] ?? null;
            if ($value === ($before[$key] ?? null)) {
                continue;
            }
            // The replacement class is part of the equivalent conversion, even though
            // classes are not part of the protected style-preset projection.
            if ($value !== ($alternative[$key] ?? null)
                || !isset($convertedClasses[$key])
                || ($submittedClasses[$key] ?? null) !== $convertedClasses[$key]) {
                throw new RuntimeException(__('blox_protected_fields_changed'));
            }
        }
        return $stripped;
    }

    private static function project(
        array $sections,
        array $denied,
        array &$protected,
        ?array &$classReferences = null,
        bool $allowLegacyDuplicateIds = false
    ): array {
        $seen = [];
        foreach ($sections as &$section) {
            $sectionId = self::identity($section, $seen);
            if (in_array('display_conditions', $denied, true) && !empty($section['settings']['_conditions'])) {
                if ($sectionId === '') throw new RuntimeException(__('blox_protected_fields_changed'));
                $protected['section:' . $sectionId] = $section['settings']['_conditions'];
                unset($section['settings']['_conditions']);
            }
            // 区块本身与区块标题 / 副标题的自定义 CSS 同样按权限保护
            foreach (in_array('custom_code', $denied, true) ? BloxCustomCode::sectionCssKeys() : [] as $cssKey) {
                if (($section['settings'][$cssKey] ?? '') === '') continue;
                if ($sectionId === '') throw new RuntimeException(__('blox_protected_fields_changed'));
                $protected['section-css:' . $sectionId . ($cssKey === '_custom_css' ? '' : ':' . $cssKey)] = $section['settings'][$cssKey];
                unset($section['settings'][$cssKey]);
            }
            foreach ($section['columns'] ?? [] as $ci => $column) {
                $columnId = (string) ($column['id'] ?? $ci);
                foreach ($column['elements'] ?? [] as $ei => $element) {
                    $section['columns'][$ci]['elements'][$ei] = self::element(
                        $element, $sectionId . '/' . $columnId, $denied, $protected, $seen, false, $classReferences
                    );
                }
            }
        }
        unset($section);

        // 旧草稿可能沿用重复 ID。仅在服务端基线没有受保护配置时，允许编辑器提交已去重的文档。
        if ((!$allowLegacyDuplicateIds || $protected !== []) && $seen !== [] && max($seen) > 1) {
            throw new RuntimeException(__('blox_protected_fields_changed'));
        }
        return $sections;
    }

    private static function identity(array $node, array &$seen): string
    {
        $id = (string) ($node['id'] ?? '');
        if ($id === '') return '';
        $seen[$id] = ($seen[$id] ?? 0) + 1;
        return $id;
    }

    private static function element(array $element, string $parent, array $denied, array &$protected, array &$seen, bool $inLoop, ?array &$classReferences): array
    {
        $id = self::identity($element, $seen);
        $data = $element['data'] ?? [];
        if ($classReferences !== null && $id !== '' && is_array($data['_classes'] ?? null) && $data['_classes'] !== []) {
            $classReferences['element:' . $id] = [$parent, $element['type'] ?? '', $data['_classes']];
        }
        $fields = [];
        $keys = [];
        $loopHost = false;
        if (in_array('display_conditions', $denied, true)) $keys[] = '_conditions';
        if (in_array('interactions', $denied, true)) $keys[] = '_interactions'; // v1.28 交互
        if (in_array('style_presets', $denied, true)) $keys = array_merge($keys, ['_global_style', '_global_style_snapshot']);
        if (in_array('custom_code', $denied, true)) $keys[] = '_custom_css'; // 自定义 CSS 按权限保护
        if (in_array('query_loop', $denied, true)) {
            $keys = array_merge($keys, $inLoop ? self::LOOP_BINDING_KEYS : []);
            if (($element['type'] ?? '') === 'list-dynamic') {
                $keys = array_merge($keys, ['template', 'pagination_mode']);
                $loopHost = true;
            }
            // 内容目录的卡片模板与动态列表同属循环模板：结构同样受保护
            if (($element['type'] ?? '') === 'content-catalog') {
                $loopHost = true;
            }
            // v1.25 容器 Loop：挂 _query 的 container/div 是第三种循环宿主形态——
            // 查询配置与子树结构一并冻结（能力失效时不可增删改，已发布照常渲染）
            if (!empty($data['_query']) && in_array(($element['type'] ?? ''), ['container', 'div'], true)) {
                $keys[] = '_query';
                $loopHost = true;
            }
        }
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;
            if ($value !== null && $value !== '' && $value !== [] && $value !== 'none') $fields[$key] = $value;
            unset($data[$key]);
        }
        if (in_array('table', $denied, true) && ($element['type'] ?? '') === 'table') {
            // 表格归属 yikai-builder：能力未放行时整张表冻结（不能新增、修改或删除），已发布内容照常渲染
            $fields['table'] = $data;
            $data = [];
        }
        if (in_array('query_loop', $denied, true) && ($element['type'] ?? '') === 'query-filter') {
            // 查询筛选（2.0.3）归属 query_loop：能力未放行时整个元素冻结，已发布内容照常渲染
            $fields['query_filter'] = $data;
            $data = [];
        }
        if (in_array('pricing', $denied, true) && ($element['type'] ?? '') === 'pricing-table') {
            // 价格方案归属 yikai-builder：能力未放行时整个元素冻结（不能新增、修改或删除），已发布内容照常渲染
            $fields['pricing'] = $data;
            $data = [];
        }
        $children = is_array($data['children'] ?? null) ? $data['children'] : [];
        if ($loopHost && $children !== []) {
            // 循环模板只冻结结构（顺序、ID、类型）；子元素的字段绑定逐个比较，普通文案与样式可改。
            $fields['children'] = array_map(
                static fn(mixed $child): array => is_array($child) ? [(string) ($child['id'] ?? ''), (string) ($child['type'] ?? '')] : ['', ''],
                array_values($children)
            );
        }
        if ($fields !== []) {
            if ($id === '' || $parent === '' || str_starts_with($parent, '/')) throw new RuntimeException(__('blox_protected_fields_changed'));
            ksort($fields);
            $protected['element:' . $id] = ['parent' => $parent, 'type' => $element['type'], 'fields' => $fields];
        }
        foreach ($children as $index => $child) {
            if (is_array($child)) {
                $data['children'][$index] = self::element($child, $id, $denied, $protected, $seen, $inLoop || $loopHost, $classReferences);
            }
        }
        if ($loopHost) {
            // 结构与绑定已由上面的投影比较；校验副本移除未变的模板子树，避免旧模板被整体判为新增。
            unset($data['children']);
        }
        $element['data'] = $data;
        return $element;
    }
}
