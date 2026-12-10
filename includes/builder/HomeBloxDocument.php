<?php
/**
 * 首页 Blox 文档。
 *
 * P0 只保存首页布局草稿，不改变线上首页的旧渲染链路。首页动态区块先以
 * home-block 引用节点进入 Blox 树，后续阶段再把这些引用替换为真正的动态元素。
 */

declare(strict_types=1);

final class HomeBloxDocument
{
    public const DATA_KEY = 'home_blox_data';
    public const ACTIVE_KEY = 'home_blox_active';
    public const PUBLISHED_KEY = 'home_blox_published';
    public const HISTORY_KEY = 'home_blox_history';
    private const VERSION = 1;
    private const MAX_JSON_BYTES = 2_000_000;

    /** @return array{schema:int,settings:array<string,mixed>,version:int,source:string,active:bool,updated_at:int,sections:array<int,array<string,mixed>>} */
    public static function load(): array
    {
        $raw = trim((string) config(self::DATA_KEY, ''));
        if ($raw !== '' && strlen($raw) <= self::MAX_JSON_BYTES) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $migrated = BloxDocumentPipeline::decode($raw);
                $hasDocumentSections = isset($decoded['sections']) && is_array($decoded['sections']);
                if ($hasDocumentSections || array_is_list($decoded)) {
                    return [
                        'schema'     => $migrated['schema'],
                        'settings'   => $migrated['settings'],
                        'version'    => (int) ($decoded['version'] ?? self::VERSION),
                        'source'     => (string) ($decoded['source'] ?? 'blox'),
                        'active'     => self::isActive(),
                        'updated_at' => (int) ($decoded['updated_at'] ?? 0),
                        'sections'   => self::normalizeSections($migrated['sections']),
                    ];
                }
            }
        }

        return [
            'schema'     => BloxDocumentPipeline::SCHEMA_VERSION,
            'settings'   => [],
            'version'    => self::VERSION,
            'source'     => 'legacy',
            'active'     => self::isActive(),
            'updated_at' => 0,
            'sections'   => self::legacySections(),
        ];
    }
public static function isActive(): bool
    {
        return (string) config(self::ACTIVE_KEY, '0') === '1';
    }

    public static function hasPublished(): bool
    {
        return self::readStoredDocument(self::PUBLISHED_KEY) !== null;
    }

    public static function hasDraft(): bool
    {
        return self::readStoredDocument(self::DATA_KEY) !== null;
    }

    /**
     * 将当前经典首页固化为 Blox 草稿，不启用 Blox，也不覆盖已有草稿。
     *
     * @psalm-suppress PossiblyUnusedReturnValue 返回值由 migrations/ 与隔离测试消费（不在 Psalm projectFiles 内）
     * @return array{schema:int,settings:array<string,mixed>,version:int,source:string,active:bool,updated_at:int,sections:array<int,array<string,mixed>>}
     */
    public static function createDraftFromLegacy(): array
    {
        $existing = self::readStoredDocument(self::DATA_KEY);
        if ($existing !== null) {
            return $existing;
        }

        $payload = json_encode([
            'schema' => BloxDocumentPipeline::SCHEMA_VERSION,
            'settings' => [],
            'sections' => self::legacySections(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $document = self::prepareDocument($payload, false);
        $document['source'] = 'legacy-import';

        settingModel()->set(
            self::DATA_KEY,
            json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'home'
        );

        return $document;
    }

    /**
     * Whether the automatic legacy draft can still be rebuilt without
     * overwriting user work or an existing publication.
     */
    public static function canRefreshLegacyImportDraft(): bool
    {
        $draft = self::readStoredDocument(self::DATA_KEY);

        return $draft !== null
            && in_array((string) ($draft['source'] ?? ''), ['legacy-import', 'legacy-import-complete'], true)
            && !self::isActive()
            && !self::hasPublished();
    }

    /**
     * Rebuilds only an untouched automatic import from the current classic
     * homepage settings. Returns null once the user has saved or published.
     *
     * @return array{schema:int,settings:array<string,mixed>,version:int,source:string,active:bool,updated_at:int,sections:array<int,array<string,mixed>>}|null
     */
    public static function refreshLegacyImportDraft(): ?array
    {
        if (!self::canRefreshLegacyImportDraft()) {
            return null;
        }

        $payload = json_encode([
            'schema' => BloxDocumentPipeline::SCHEMA_VERSION,
            'settings' => [],
            'sections' => self::legacySections(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $document = self::prepareDocument($payload, false);
        $document['source'] = 'legacy-import-complete-v2';

        settingModel()->set(
            self::DATA_KEY,
            json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'home'
        );

        return $document;
    }

    /** @return array{schema:int,settings:array<string,mixed>,version:int,source:string,active:bool,updated_at:int,sections:array<int,array<string,mixed>>} */
    /** @psalm-suppress PossiblyUnusedMethod The public homepage entry point is invoked from the root index script. */
    public static function loadPublished(): array
    {
        return self::readStoredDocument(self::PUBLISHED_KEY) ?? self::load();
    }

    /**
     * 发布确认框用（2.4.0 第 03 项）：编辑器当前内容按发布同一条整理路径（含按语言写回）得到将要上线的
     * sections，**不写库**。基线版本对不上时与发布一样抛冲突。
     *
     * @return array<int,array<string,mixed>>
     */
    public static function sectionsForPublish(string $blocksJson, string $baseRevision = ''): array
    {
        [, $trustedJson] = self::trustedBaseline($baseRevision);
        return self::prepareDocument($blocksJson, true, $trustedJson)['sections'];
    }

    /** 线上的发布版本；从未发布过返回 null（与 loadPublished() 不同，不回退到草稿）。 @return array<int,array<string,mixed>>|null */
    public static function publishedSections(): ?array
    {
        $published = self::readStoredDocument(self::PUBLISHED_KEY);
        return $published === null ? null : $published['sections'];
    }
/**
     * Publishes the current draft atomically and keeps the previous publication
     * as a bounded rollback point.
     *
     * @return array{active:bool,has_published:bool,sections:int}
     */
    public static function publishDraft(): array
    {
        $draft = self::load();
        $previous = self::readStoredDocument(self::PUBLISHED_KEY);
        $history = self::readHistory();

        if ($previous !== null) {
            array_unshift($history, $previous);
            $history = array_slice($history, 0, 10);
        }

        $db = db();
        $db->beginTransaction();
        try {
            settingModel()->set(
                self::PUBLISHED_KEY,
                json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'home'
            );
            settingModel()->set(
                self::HISTORY_KEY,
                json_encode($history, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'home'
            );
            settingModel()->set(self::ACTIVE_KEY, '1', 'home');
            if (class_exists(HomeLayoutDocument::class)) {
                settingModel()->set(HomeLayoutDocument::ACTIVE_KEY, '0', 'home');
            }
            $db->commit();
            do_action('data_changed', 'settings', 0);
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }

        return [
            'active' => true,
            'has_published' => true,
            'sections' => count($draft['sections']),
        ];
    }

    /**
     * 校验当前编辑内容，并在同一事务中更新草稿、发布快照和回滚历史。
     *
     * @return array{active:bool,has_published:bool,sections:int,base_revision:string}
     */
    public static function saveAndPublish(string $blocksJson, string $baseRevision = ''): array
    {
        [$raw, $trustedJson] = self::trustedBaseline($baseRevision);
        $document = self::prepareDocument($blocksJson, true, $trustedJson);
        $documentJson = json_encode(
            $document,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        BloxDocumentWriteLock::settings(self::ACTIVE_KEY, $raw, static function () use ($documentJson): void {
            // 锁内读取上一份发布，回滚历史不会漏掉并发发布的版本。
            $previous = self::readStoredDocument(self::PUBLISHED_KEY);
            $history = self::readHistory();
            if ($previous !== null) {
                array_unshift($history, $previous);
                $history = array_slice($history, 0, 10);
            }
            settingModel()->set(self::DATA_KEY, $documentJson, 'home');
            settingModel()->set(self::PUBLISHED_KEY, $documentJson, 'home');
            settingModel()->set(
                self::HISTORY_KEY,
                json_encode($history, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'home'
            );
            settingModel()->set(self::ACTIVE_KEY, '1', 'home');
            if (class_exists(HomeLayoutDocument::class)) {
                settingModel()->set(HomeLayoutDocument::ACTIVE_KEY, '0', 'home');
            }
        });
        // 用量反向索引（全局类/全局查询）：保存即整体替换本文档的引用行
        BloxDocumentIndexes::update('home', $document['sections']);
        do_action('data_changed', 'settings', 0);

        $revisionJson = json_encode([
            'schema' => $document['schema'],
            'settings' => $document['settings'],
            'sections' => $document['sections'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return [
            'active' => true,
            'has_published' => true,
            'sections' => count($document['sections']),
            'base_revision' => BloxDocumentPipeline::fingerprint($revisionJson),
        ];
    }

    /**
     * Disables the Blox homepage publication and restores the legacy homepage
     * without deleting the draft or the last published document.
     *
     * @return array{active:bool,has_published:bool,sections:int}
     */
    public static function rollbackToLegacy(): array
    {
        $db = db();
        $db->beginTransaction();
        try {
            settingModel()->set(self::ACTIVE_KEY, '0', 'home');
            $db->commit();
            do_action('data_changed', 'settings', 0);
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }

        return [
            'active' => false,
            'has_published' => self::hasPublished(),
            'sections' => count(self::load()['sections']),
        ];
    }

    /**
     * 保存编辑器提交的 sections。P0 不启用首页，只写入草稿。
     *
     * @return array{schema:int,settings:array<string,mixed>,version:int,source:string,active:bool,updated_at:int,sections:array<int,array<string,mixed>>}
     */
    public static function saveDraft(string $blocksJson, string $baseRevision = ''): array
    {
        [$raw, $trustedJson] = self::trustedBaseline($baseRevision);
        $document = self::prepareDocument($blocksJson, self::isActive(), $trustedJson);
        $documentJson = json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        BloxDocumentWriteLock::settings(self::ACTIVE_KEY, $raw, static function () use ($documentJson): void {
            settingModel()->set(self::DATA_KEY, $documentJson, 'home');
        });
        BloxDocumentIndexes::update('home', $document['sections']);

        return $document;
    }

    /**
     * 先取库内原始值再读可信文档：两次读取之间若有并发写入，锁内比较必然失败而不会漏检。
     *
     * @return array{0:array<string,?string>,1:string}
     */
    private static function trustedBaseline(string $baseRevision): array
    {
        $raw = BloxDocumentWriteLock::rawSettings([self::DATA_KEY, self::PUBLISHED_KEY]);
        if (function_exists('settingModel')) {
            settingModel()->clearCache();
        }
        // 未保存过草稿时经典首页回退不含专业字段；只有要比对 revision 才需要展开整份经典布局。
        $current = self::readStoredDocument(self::DATA_KEY) ?? ($baseRevision !== '' ? self::load() : null);
        $trustedJson = json_encode([
            'schema' => $current['schema'] ?? BloxDocumentPipeline::SCHEMA_VERSION,
            'settings' => $current['settings'] ?? [],
            'sections' => $current['sections'] ?? [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        BloxDocumentWriteLock::assertRevision($trustedJson, $baseRevision);
        return [$raw, $trustedJson];
    }

    /**
     * 首页编辑器按当前语言（siteLang）显示关于与 FAQ 文字，与画布一致；带编辑标记，保存时由 prepareDocument 还原。
     * @param array<int,mixed> $sections @return array<int,mixed>
     */
    public static function editorSections(array $sections): array
    {
        $sections = HomeAboutLocalization::forEditor(HomeFaqContent::forEditor($sections, siteLang()));
        $sections = HomeTestimonialsContent::forEditor($sections, siteLang());
        $sections = HomeCtaContent::forEditor($sections, siteLang());
        // 动态区块的覆盖文字（标题、描述、按钮…）按语言存，见 HomeBlockTextLocalization
        $sections = HomeBlockTextLocalization::forEditor($sections, siteLang());
        // 数据统计、优势条目的文字按语言存（见 HomeItemTextLocalization）；继承值取数据语言，与编辑器种子同一来源
        $itemSeeds = static fn (): array => [
            'stats' => HomeBloxBlockSchema::statsSeedItems(),
            'advantage' => HomeBloxBlockSchema::advantageSeedItems(),
        ];
        $itemSeeds = function_exists('withLanguageStrings') ? withLanguageStrings(siteLang(), $itemSeeds) : $itemSeeds();
        $sections = HomeItemTextLocalization::forEditor($sections, siteLang(), $itemSeeds);
        // 轮播文字来自该语言的轮播图记录（见 HomeBloxRenderContext）
        if (function_exists('getBanners')) {
            $sections = HomeBannerItemElement::forEditor(
                $sections, getBanners('home', 5), siteLang(), siteLang() === (string) config('site_lang', 'zh-CN')
            );
        }
        return $sections;
    }

    private static function markBannerEditorChanges(string $json): string
    {
        if (!str_contains($json, HomeBannerItemElement::EDIT_KEY)) {
            return $json;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return $json;
        }
        if (array_is_list($decoded)) {
            $decoded = HomeBannerItemElement::markEditorChanges($decoded);
        } elseif (is_array($decoded['sections'] ?? null)) {
            $decoded['sections'] = HomeBannerItemElement::markEditorChanges($decoded['sections']);
        }
        return json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $json;
    }

    /** @return array{schema:int,settings:array<string,mixed>,version:int,source:string,active:bool,updated_at:int,sections:array<int,array<string,mixed>>} */
    private static function prepareDocument(string $blocksJson, bool $active, ?string $trustedJson = null): array
    {
        // 按语言编辑（见 editorSections）：改动写回对应语言，共享文档保留原文。
        // 与 editorSections() 相反的顺序还原：同一区块里两个元素都换过标题时，各自还原到自己看到的共享值
        $blocksJson = HomeBlockTextLocalization::fromEditorJson($blocksJson);
        $blocksJson = HomeCtaContent::fromEditorJson($blocksJson);
        $blocksJson = HomeTestimonialsContent::fromEditorJson($blocksJson);
        $blocksJson = HomeAboutLocalization::markEditorChanges(HomeFaqContent::fromEditorJson($blocksJson));
        $blocksJson = HomeItemTextLocalization::fromEditorJson($blocksJson);
        $blocksJson = self::markBannerEditorChanges($blocksJson);
        $processed = BloxDocumentPipeline::process($blocksJson, 'home', trustedJson: $trustedJson);
        $processed['sections'] = HomeBannerItemElement::fromEditor(HomeAboutLocalization::fromEditor($processed['sections']));

        return [
            'schema' => $processed['schema'],
            'settings' => $processed['settings'],
            'version' => self::VERSION,
            'source' => 'blox',
            'active' => $active,
            'updated_at' => time(),
            'sections' => $processed['sections'],
        ];
    }

    /** @return array<string,mixed>|null */
    private static function readStoredDocument(string $key): ?array
    {
        $raw = trim((string) config($key, ''));
        if ($raw === '' || strlen($raw) > self::MAX_JSON_BYTES) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $migrated = BloxDocumentPipeline::decode($raw);
        if (!isset($decoded['sections']) && !array_is_list($decoded)) {
            return null;
        }

        return [
            'schema' => $migrated['schema'],
            'settings' => $migrated['settings'],
            'version' => (int) ($decoded['version'] ?? self::VERSION),
            'source' => (string) ($decoded['source'] ?? 'blox'),
            'active' => self::isActive(),
            'updated_at' => (int) ($decoded['updated_at'] ?? 0),
            'sections' => self::normalizeSections($migrated['sections']),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private static function readHistory(): array
    {
        $raw = trim((string) config(self::HISTORY_KEY, ''));
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(
            $decoded,
            static fn (mixed $item): bool => is_array($item) && isset($item['sections']) && is_array($item['sections'])
        ));
    }


    /** @param array<int,array<string,mixed>> $sections @return array<int,array<string,mixed>> */
    private static function normalizeSections(array $sections): array
    {
        $out = [];
        $channelSiblingIds = [];
        foreach ($sections as $si => $section) {
            $columns = is_array($section['columns'] ?? null) ? $section['columns'] : [];
            $normalizedColumns = [];
            foreach ($columns as $ci => $column) {
                if (!is_array($column)) {
                    continue;
                }
                $elements = is_array($column['elements'] ?? null) ? $column['elements'] : [];
                $normalizedElements = [];
                foreach ($elements as $ei => $element) {
                    if (!is_array($element)) {
                        continue;
                    }
                    $elementData = is_array($element['data'] ?? null) ? $element['data'] : [];
                    $normalizedElements[] = [
                        'id'   => (string) ($element['id'] ?? 'home_e_' . $si . '_' . $ci . '_' . $ei),
                        'type' => (string) ($element['type'] ?? 'home-block'),
                        'data' => self::normalizeChannelSourceForCurrentLanguage($elementData, $channelSiblingIds),
                    ];
                }
                $normalizedColumn = [
                    'id'       => (string) ($column['id'] ?? 'home_c_' . $si . '_' . $ci),
                    'elements' => $normalizedElements,
                ];
                if (isset($column['span'])) {
                    $normalizedColumn['span'] = BloxResponsiveValue::normalizeStored(
                        $column['span'],
                        array_fill_keys(range(0, 12), true),
                        0
                    );
                }
                $normalizedColumns[] = $normalizedColumn + BloxDocumentPipeline::normalizeColumnExtras($column);
            }

            $settings = is_array($section['settings'] ?? null) ? $section['settings'] : [];
            if (!array_key_exists('container_gutter', $settings)
                && self::isLegacyFullWidthDynamicSection($section, $settings, $normalizedColumns)) {
                $settings['container_gutter'] = 'none';
            }

            $normalizedSection = [
                'id'       => (string) ($section['id'] ?? 'home_s_' . $si),
                'type'     => (string) ($section['type'] ?? 'section'),
                'settings' => $settings,
                'columns'  => $normalizedColumns,
            ];
            if (array_key_exists('name', $section)) {
                $sectionName = BloxDocumentPipeline::normalizeSectionName($section['name']);
                if ($sectionName !== '') {
                    $normalizedSection['name'] = $sectionName;
                }
            }
            $out[] = $normalizedSection;
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $data
     * @param array<int,int> $channelSiblingIds
     * @return array<string,mixed>
     */
    private static function normalizeChannelSourceForCurrentLanguage(array $data, array &$channelSiblingIds): array
    {
        $type = trim((string) ($data['block_type'] ?? ''));
        if (!str_starts_with($type, 'channel:')) {
            return $data;
        }

        $channelId = (int) substr($type, 8);
        if ($channelId < 1) {
            return $data;
        }

        if (!array_key_exists($channelId, $channelSiblingIds)) {
            try {
                $sibling = channelModel()->siblingForLang($channelId);
                $channelSiblingIds[$channelId] = (int) ($sibling['id'] ?? 0);
            } catch (Throwable) {
                $channelSiblingIds[$channelId] = 0;
            }
        }
        $siblingId = $channelSiblingIds[$channelId];
        if ($siblingId > 0) {
            $data['block_type'] = 'channel:' . $siblingId;
        }

        return $data;
    }

    /**
     * 识别由旧首页配置懒生成的单区块包装层，为已保存草稿补齐无左右留白设置。
     *
     * @param array<string,mixed> $section
     * @param array<string,mixed> $settings
     * @param array<int,array<string,mixed>> $columns
     */
    private static function isLegacyFullWidthDynamicSection(array $section, array $settings, array $columns): bool
    {
        if (!str_starts_with((string) ($section['id'] ?? ''), 'home_s_')
            || ($settings['max_width'] ?? '') !== 'full'
            || ($settings['padding'] ?? '') !== 'none'
            || trim((string) ($settings['title'] ?? '')) !== ''
            || trim((string) ($settings['subtitle'] ?? '')) !== ''
            || count($columns) !== 1) {
            return false;
        }

        $elements = $columns[0]['elements'] ?? [];
        return count($elements) === 1
            && ($elements[0]['type'] ?? '') === 'home-block'
            && str_starts_with((string) ($elements[0]['id'] ?? ''), 'home_e_');
    }

    /** @return array<int,array<string,mixed>> */
    private static function legacySections(): array
    {
        return HomeLayoutDocument::legacySectionsForImport();
    }

    public static function legacyLabel(string $type): string
    {
        $labels = [
            'banner'       => __('blox_hb_banner'),
            'about'        => __('blox_hb_about'),
            'stats'        => __('blox_hb_stats'),
            'channels'     => __('blox_hb_channels'),
            'testimonials' => __('blox_hb_testimonials'),
            'advantage'    => __('blox_hb_advantage'),
            'cta'          => __('blox_el_cta'),
            'partners'     => __('blox_hb_partners'),
            'product_categories' => __('blox_hb_product_categories'),
        ];
        if (isset($labels[$type])) {
            return $labels[$type];
        }
        if (str_starts_with($type, 'channel:')) {
            return __('blox_hb_channels') . ' #' . substr($type, 8);
        }
        if (str_starts_with($type, 'custom:')) {
            return __('blox_hb_custom') . ' #' . substr($type, 7);
        }
        return $type;
    }
}
