<?php

declare(strict_types=1);

/**
 * Promote a legacy FAQ reference into ordinary, independently editable content, and keep each
 * language's FAQ text (title, subtitle, questions, answers) apart. Mechanism: HomeItemListLocalization.
 */
final class HomeFaqContent extends HomeItemListLocalization
{
    public const KEY = '_home_faq_i18n';
    /** Editor-only marker: shown/shared values of the editing language, so a save writes edits back to that language. */
    public const EDIT_KEY = '_home_faq_edit';

    protected static function bindingKey(): string
    {
        return self::KEY;
    }

    protected static function editKey(): string
    {
        return self::EDIT_KEY;
    }

    protected static function elementType(): string
    {
        return 'accordion';
    }

    /** The answer travels with its format: an HTML answer in one language may be plain text in another. */
    protected static function itemGroups(): array
    {
        return ['question' => ['question'], 'answer' => ['answer', 'answer_format']];
    }

    protected static function cleanGroup(string $field, array $group): array
    {
        $group = parent::cleanGroup($field, $group);
        if ($field === 'answer') {
            $item = AccordionElement::normalizeItems([['question' => '', 'answer' => $group['answer'], 'answer_format' => $group['answer_format']]])[0];
            $group = ['answer' => (string) $item['answer'], 'answer_format' => ($item['answer_format'] ?? '') === 'html' ? 'html' : ''];
        }
        return $group;
    }

    /** @param array<string,mixed> $block @param list<string>|null $languages @return array<string,mixed>|null */
    public static function toSection(array $block, string $prefix, ?array $languages = null): ?array
    {
        $type = $block['block_type'] ?? '';
        if (!is_string($type) || !preg_match('/^custom:([1-9][0-9]*)$/D', $type, $match)) {
            return null;
        }
        $key = 'home_custom_' . $match[1];
        $language = siteLang();
        $section = self::readSection($key, $block, $language);
        if ($section === null) {
            return null;
        }
        $structure = self::structure($section);
        $section['id'] = $prefix;
        $section['type'] = 'section';
        $section['name'] = (string) ($section['settings']['title'] ?? '') ?: __('blox_el_accordion');
        $section['columns'][0]['id'] = $prefix . '_column';
        $section['columns'][0]['elements'][0]['id'] = $prefix . '_faq';
        $binding = ['lang' => $language, 'source' => self::content($section), 'translations' => []];
        $languages ??= array_keys(function_exists('availableLanguages') ? availableLanguages() : []);
        foreach ($languages as $locale) {
            if ($locale === $language) {
                continue;
            }
            $translated = self::readSection($key, $block, $locale);
            if ($translated === null || self::structure($translated) !== $structure) {
                return null;
            }
            $binding['translations'][$locale] = self::content($translated);
        }
        // Keep translations in the document, not dependent on the old homepage settings.
        $section['columns'][0]['elements'][0]['data'][self::KEY] = $binding;
        if (array_key_exists('enabled', $block) && empty($block['enabled'])) {
            $section['settings']['hidden'] = true;
        }
        return $section;
    }

    /** @param array<string,mixed> $block @return array<string,mixed>|null */
    private static function readSection(string $key, array $block, string $language): ?array
    {
        $raw = (string) config($key . '_' . $language, '');
        $custom = json_decode($raw !== '' ? $raw : (string) config($key, ''), true);
        $blocks = is_array($custom) && is_array($custom['blocks'] ?? null) ? $custom['blocks'] : [];
        $blocks = HomeBloxBlockSchema::applyCustomOverrides($blocks, $block, $language);
        // Never drop additional sections, columns or elements from a mixed custom block.
        if (count($blocks) !== 1 || !is_array($blocks[0] ?? null)) {
            return null;
        }
        $section = $blocks[0];
        $columns = $section['columns'] ?? [];
        if (!is_array($columns) || count($columns) !== 1 || !is_array($columns[0] ?? null)) {
            return null;
        }
        $elements = $columns[0]['elements'] ?? [];
        if (!is_array($elements) || count($elements) !== 1 || !is_array($elements[0] ?? null)
            || ($elements[0]['type'] ?? '') !== 'accordion') {
            return null;
        }
        $section['settings'] = is_array($section['settings'] ?? null) ? $section['settings'] : [];
        $data = is_array($elements[0]['data'] ?? null) ? $elements[0]['data'] : [];
        $items = (new AccordionElement())->items($data);
        if (count($items) > 30) {
            return null;
        }
        $data['items'] = array_map(
            static fn(array $item): array => ['question' => $item[0], 'answer' => $item[1]]
                + (($item[2] ?? '') === 'html' ? ['answer_format' => 'html'] : []),
            $items
        );
        $section['columns'][0]['elements'][0]['data'] = $data;
        foreach (['title', 'subtitle'] as $field) {
            if (array_key_exists('custom_' . $field, $block)) {
                $section['settings'][$field] = (string) $block['custom_' . $field];
            }
        }
        return $section;
    }

    /** Content may differ by language, but a conversion must not erase localized layouts or behavior. @param array<string,mixed> $section @return array<string,mixed> */
    private static function structure(array $section): array
    {
        unset($section['id'], $section['name'], $section['settings']['title'], $section['settings']['subtitle']);
        unset($section['columns'][0]['id'], $section['columns'][0]['elements'][0]['id']);
        unset($section['columns'][0]['elements'][0]['data']['items']);
        return $section;
    }

    /** @param array<string,mixed> $section @return array<string,mixed> */
    private static function content(array $section): array
    {
        return [
            'title' => (string) ($section['settings']['title'] ?? ''),
            'subtitle' => (string) ($section['settings']['subtitle'] ?? ''),
            'items' => $section['columns'][0]['elements'][0]['data']['items'] ?? [],
        ];
    }
}
