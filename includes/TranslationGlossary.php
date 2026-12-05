<?php
declare(strict_types=1);

/**
 * 站点术语表（2.4.0 路线图 4.5 第 4 项）：每种目标语言一组「原文术语 → 首选译法 + 可接受的其他译法」。
 *
 * - 内置默认术语仍在 config/translation_terms.json（升级上来、没设过术语表的站照旧生效）。
 * - 站点条目存在设置 translation_glossary_<语言代码>（JSON 列表，每种语言一行设置：两种语言同时保存互不覆盖）。
 * - 生效的术语 = 站点条目 + 没被站点条目「碰到」的默认术语：原文相同、或一方包含另一方的默认术语让位给站点条目，
 *   免得同一段原文同时要求两种互相矛盾的译法。
 * - 单条与批量 AI 翻译都经 translateContentFields() → translationTerms()：同一套规则，提示词里只列原文里出现的术语，
 *   译文缺了术语的首选或其他译法就要求重译（与内置术语相同的强制方式）。写库规则不变：已发布、人改过、已审的
 *   译文照旧转待审。
 * - 术语表不进译文指纹：改术语表不会让已有译文变「过期」（指纹兼容规则不变）。
 * - 不是整站模板的可移植设置（SiteTemplateData::settingAllowed 不放行）：模板不带出、导入模板不覆盖也不删除站点术语。
 */
final class TranslationGlossary
{
    public const SETTING_PREFIX = 'translation_glossary_';
    public const MAX_ENTRIES = 300;
    public const MAX_LENGTH = 100;
    public const MAX_ALTERNATIVES = 10;

    /** @var array<string,array<string,list<string>>>|null */
    private static ?array $defaults = null;
    /** @var array<string,array{raw:string,terms:array<string,list<string>>}> */
    private static array $siteCache = [];

    /**
     * 内置默认术语：语言 => 原文 => 译法（第一个是首选）
     *
     * @return array<string,list<string>>
     */
    public static function defaults(string $language): array
    {
        if (self::$defaults === null) {
            $raw = json_decode((string) @file_get_contents(__DIR__ . '/../config/translation_terms.json'), true);
            self::$defaults = [];
            foreach (is_array($raw) ? $raw : [] as $lang => $terms) {
                if (!is_string($lang) || !is_array($terms)) continue;
                foreach ($terms as $original => $variants) {
                    if (!is_string($original) || $original === '') continue;
                    $variants = array_values(array_filter(is_array($variants) ? $variants : [$variants], static fn (mixed $v): bool => is_string($v) && $v !== ''));
                    if ($variants !== []) self::$defaults[$lang][$original] = $variants;
                }
            }
        }
        return self::$defaults[$language] ?? [];
    }

    /**
     * 站点条目（已校验过的存储格式）
     *
     * @return list<array{term:string,preferred:string,alternatives:list<string>}>
     */
    public static function entries(string $language): array
    {
        $raw = self::rawSetting($language);
        $decoded = $raw === '' ? [] : json_decode($raw, true);
        $out = [];
        foreach (is_array($decoded) ? $decoded : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['term'] ?? null) || !is_string($entry['preferred'] ?? null)) continue;
            if ($entry['term'] === '' || $entry['preferred'] === '') continue;
            $alternatives = array_values(array_filter(is_array($entry['alternatives'] ?? null) ? $entry['alternatives'] : [], static fn (mixed $v): bool => is_string($v) && $v !== ''));
            $out[] = ['term' => $entry['term'], 'preferred' => $entry['preferred'], 'alternatives' => $alternatives];
        }
        return $out;
    }

    /** 当前存储值的版本（页面打开时的那一份）：保存时比对，期间别人改过就拒绝 */
    public static function version(string $language): string
    {
        return hash('sha256', self::rawSetting($language));
    }

    /**
     * 这种语言生效的术语：原文 => 译法（第一个是首选）。站点条目在前。
     *
     * @return array<string,list<string>>
     */
    public static function terms(string $language): array
    {
        $raw = self::rawSetting($language);
        if (!isset(self::$siteCache[$language]) || self::$siteCache[$language]['raw'] !== $raw) {
            $site = [];
            foreach (self::entries($language) as $entry) {
                $site[$entry['term']] = array_values(array_unique(array_merge([$entry['preferred']], $entry['alternatives'])));
            }
            self::$siteCache[$language] = ['raw' => $raw, 'terms' => $site];
        }
        return self::merge(self::defaults($language), self::$siteCache[$language]['terms']);
    }

    /**
     * 站点条目优先：原文相同、或一方包含另一方的默认术语不再生效。
     *
     * @param array<string,list<string>> $defaults @param array<string,list<string>> $site
     * @return array<string,list<string>>
     */
    public static function merge(array $defaults, array $site): array
    {
        $out = $site;
        foreach ($defaults as $term => $variants) {
            $term = (string) $term;
            foreach (array_keys($site) as $siteTerm) {
                $siteTerm = (string) $siteTerm;
                if (str_contains($term, $siteTerm) || str_contains($siteTerm, $term)) continue 2;
            }
            $out[$term] = $variants;
        }
        return $out;
    }

    /**
     * 后台表单 → 存储格式。逐条校验，任何一条不合格整份不存（TranslationGlossaryError 带语言键与参数）。
     * 规则：原文与首选译法必填；原文不能是纯数值 / 型号；原文、译法都不能带标记（< > { }）；
     * 每个译法里的数字、符号、单位必须与原文一致（术语表不能改型号、尺寸、单位）；同一语言原文不重复。
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array{term:string,preferred:string,alternatives:list<string>}>
     */
    public static function normalize(array $rows): array
    {
        if (!function_exists('translationIsMeasurement')) require_once __DIR__ . '/content_translation.php';
        require_once __DIR__ . '/ProductSpecTranslation.php';
        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            $term = self::clean((string) ($row['term'] ?? ''));
            $preferred = self::clean((string) ($row['preferred'] ?? ''));
            $alternatives = [];
            foreach (preg_split('/\R/u', (string) ($row['alternatives'] ?? '')) ?: [] as $line) {
                $line = self::clean($line);
                if ($line !== '' && mb_strtolower($line) !== mb_strtolower($preferred) && !in_array(mb_strtolower($line), array_map('mb_strtolower', $alternatives), true)) $alternatives[] = $line;
            }
            if ($term === '' && $preferred === '' && $alternatives === []) continue;   // 空行
            if ($term === '' || $preferred === '') throw new TranslationGlossaryError('tg_err_required', ['term' => $term !== '' ? $term : $preferred]);
            foreach (array_merge([$term, $preferred], $alternatives) as $text) {
                if (mb_strlen($text) > self::MAX_LENGTH) throw new TranslationGlossaryError('tg_err_length', ['term' => $term, 'max' => (string) self::MAX_LENGTH]);
                if (preg_match('/[<>{}]/u', $text) === 1) throw new TranslationGlossaryError('tg_err_markup', ['term' => $term]);
            }
            if (preg_match('/\p{L}/u', $term) !== 1 || translationIsMeasurement($term)) throw new TranslationGlossaryError('tg_err_measurement', ['term' => $term]);
            foreach (array_merge([$preferred], $alternatives) as $rendering) {
                if (ProductSpecTranslation::drifted(ProductSpecTranslation::tokenDiff($term, $rendering))) {
                    throw new TranslationGlossaryError('tg_err_tokens', ['term' => $term, 'rendering' => $rendering]);
                }
            }
            if (count($alternatives) > self::MAX_ALTERNATIVES) throw new TranslationGlossaryError('tg_err_alternatives', ['term' => $term, 'max' => (string) self::MAX_ALTERNATIVES]);
            if (isset($seen[$term])) throw new TranslationGlossaryError('tg_err_duplicate', ['term' => $term]);
            $seen[$term] = true;
            $out[] = ['term' => $term, 'preferred' => $preferred, 'alternatives' => $alternatives];
        }
        if (count($out) > self::MAX_ENTRIES) throw new TranslationGlossaryError('tg_err_too_many', ['max' => (string) self::MAX_ENTRIES]);
        return $out;
    }

    /**
     * 保存一种语言的条目（整组替换）。$expectedVersion 是页面打开时的 version()：之后有人改过就拒绝（tg_err_conflict）。
     *
     * @param list<array{term:string,preferred:string,alternatives:list<string>}> $entries
     */
    public static function save(string $language, array $entries, string $expectedVersion): void
    {
        $key = self::SETTING_PREFIX . $language;
        $value = $entries === [] ? '' : json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $db = db();
        $db->beginTransaction();
        try {
            $id = (int) $db->fetchColumn('SELECT id FROM ' . DB_PREFIX . 'settings WHERE `key` = ?', [$key]);
            $current = '';
            if ($id > 0) {
                $row = $db->lockRow('settings', $id);
                $current = (string) ($row['value'] ?? '');
            }
            if (!hash_equals(hash('sha256', $current), $expectedVersion)) throw new TranslationGlossaryError('tg_err_conflict');
            if ($current !== $value) settingModel()->set($key, $value, 'translation');
            $db->commit();
        } catch (Throwable $e) {
            if ($db->getPdo()->inTransaction()) $db->rollback();
            throw $e;
        }
        unset(self::$siteCache[$language]);
    }

    private static function rawSetting(string $language): string
    {
        if (!function_exists('config') || preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})?$/', $language) !== 1) return '';
        try {
            return (string) config(self::SETTING_PREFIX . $language, '');
        } catch (Throwable) {
            return '';   // 没有数据库（单元测试、安装前）：只用内置默认术语
        }
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text)));
    }
}

/** 术语表校验失败：message 是语言键，params 给 __() 的命名参数 */
final class TranslationGlossaryError extends InvalidArgumentException
{
    /** @param array<string,string> $params */
    public function __construct(string $key, public readonly array $params = [])
    {
        parent::__construct($key);
    }
}
