<?php
/** Blox 模板数据模型。 */

declare(strict_types=1);

final class BloxTemplateModel extends Model
{
    protected string $table = 'blox_templates';
    protected string $defaultOrder = 'updated_at DESC, id DESC';

    // v1.26 Site Builder 补全：archive（栏目列表模板，条件按 any/channel/语言裁决，
    // 渲染在 list.php 复用 current_query 上下文）与 error404（整页 404，any+语言即够；
    // channel/page 条件在 404 上下文永不命中，属矩阵 UI 的通用性，无害）。
    // 两者文档均走通用管线（无类型专属 settings）。
    // v2.1 component：组件母版（RFC-2），uuid / 版本 / 分类存 metadata.component。
    public const TYPES = ['section', 'page', 'header', 'footer', 'popup', 'archive', 'search', 'error404', 'product-detail', 'article-detail', 'component'];
    private const SOURCES = ['user', 'import', 'builtin', 'plugin', 'remote'];

    public static function validType(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    public static function conditionalType(string $type): bool
    {
        return in_array($type, ['header', 'footer', 'popup', 'archive', 'search', 'error404'], true);
    }

    /**
     * @param array{elements?:list<string>,plugins?:list<string>,design_tokens?:list<string>,design_styles?:list<string>} $requirements
     */
    public function createDraft(
        string $type,
        string $name,
        string $draftJson,
        string $source = 'user',
        int $schemaVersion = 1,
        array $requirements = [],
        string $thumbnail = '',
        int $adminId = 0,
        string $sourceRef = '',
        array $metadata = []
    ): int {
        $type = trim($type);
        $name = trim($name);
        if (!self::validType($type)) {
            throw new InvalidArgumentException(__('blox_tpl_bad_type_short'));
        }
        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException(__('blox_tpl_bad_name'));
        }
        if (!in_array($source, self::SOURCES, true)) {
            $source = 'user';
        }
        if ($type === 'component') {
            // 组件母版一出生就有稳定 uuid（导入时沿用包里的，跨站识别同一组件）
            self::loadComponents();
            $meta = is_array($metadata['component'] ?? null) ? $metadata['component'] : [];
            if (!BloxComponents::validUuid($meta['uuid'] ?? null)) {
                $meta['uuid'] = BloxComponents::newUuid();
            }
            $meta['version'] = 0;
            $metadata['component'] = $meta;
        }

        $now = time();
        return (int) $this->create([
            'type' => $type,
            'name' => $name,
            'source' => $source,
            'source_ref' => mb_substr(trim($sourceRef), 0, 100),
            'schema_version' => max(1, $schemaVersion),
            'draft_data' => $draftJson,
            'published_data' => null,
            'requirements' => json_encode(
                self::normalizeRequirements($requirements),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
            'metadata' => json_encode(
                self::normalizeMetadata($metadata),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
            'thumbnail' => mb_substr(trim($thumbnail), 0, 500),
            'status' => 0,
            'admin_id' => max(0, $adminId),
            'created_at' => $now,
            'updated_at' => $now,
            'published_at' => 0,
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function catalog(?string $type = null): array
    {
        if ($type !== null && !self::validType($type)) {
            throw new InvalidArgumentException(__('blox_tpl_bad_type_short'));
        }
        try {
            if ($type === null) {
                return db()->fetchAll(
                    'SELECT id,type,name,source,source_ref,schema_version,requirements,metadata,conditions,thumbnail,status,admin_id,created_at,updated_at,published_at'
                    . ' FROM ' . DB_PREFIX . 'blox_templates ORDER BY updated_at DESC, id DESC'
                );
            }
            return db()->fetchAll(
                'SELECT id,type,name,source,source_ref,schema_version,requirements,metadata,conditions,thumbnail,status,admin_id,created_at,updated_at,published_at'
                . ' FROM ' . DB_PREFIX . 'blox_templates WHERE type = ? ORDER BY updated_at DESC, id DESC',
                [$type]
            );
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string,mixed>|null */
    public function findForExport(int $id, bool $forUpdate = false): ?array
    {
        if ($id <= 0) {
            return null;
        }

        return db()->fetchOne(
            'SELECT id,type,name,source,source_ref,schema_version,draft_data,published_data,requirements,metadata,conditions,thumbnail,status,updated_at,published_at'
            . ' FROM ' . DB_PREFIX . 'blox_templates WHERE id = ?'
            . ($forUpdate && !db()->isSqlite() ? ' FOR UPDATE' : ''),
            [$id]
        );
    }

    /** @return list<array<string,mixed>> */
    /**
     * 指定区域（header/footer）的已发布候选模板（供激活裁决）。
     *
     * @return list<array<string,mixed>>
     */
    public function publishedAreaTemplates(string $area): array
    {
        if (!self::conditionalType($area)) {
            return [];
        }
        try {
            return db()->fetchAll(
                'SELECT id,name,type,source,source_ref,published_data,conditions,published_at FROM ' . DB_PREFIX . 'blox_templates'
                . ' WHERE status = 1 AND type = ? AND published_data IS NOT NULL'
                . ' ORDER BY id ASC',
                [$area]
            );
        } catch (Throwable) {
            return [];
        }
    }

    public function publishedEditorCatalog(): array
    {
        try {
            return db()->fetchAll(
                'SELECT id,type,name,source,source_ref,requirements,metadata,thumbnail,updated_at,published_at'
                . ' FROM ' . DB_PREFIX . 'blox_templates'
                . ' WHERE status = 1 AND type IN (?, ?) AND published_data IS NOT NULL'
                . ' ORDER BY updated_at DESC, id DESC',
                ['section', 'page']
            );
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<array<string,mixed>> */
    public function publishedProductTemplates(): array
    {
        return $this->publishedDetailTemplates('product-detail');
    }

    /**
     * 已发布的详情模板（product-detail / article-detail）。
     * 与产品模板共用同一取数口径：status=1 且已发布，ID 倒序（兜底确定性）。
     *
     * @return list<array<string,mixed>>
     */
    public function publishedDetailTemplates(string $type): array
    {
        if (!in_array($type, ['product-detail', 'article-detail'], true)) {
            return [];
        }
        if (!db()->tableExists('blox_templates')) return [];
        return db()->fetchAll(
            'SELECT id,type,status,published_data FROM ' . DB_PREFIX . 'blox_templates'
            . ' WHERE type = ? AND status = 1 AND published_data IS NOT NULL ORDER BY id DESC',
            [$type]
        );
    }

    /** @return array<string,mixed>|null */
    public function findPublishedForEditor(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        return db()->fetchOne(
            'SELECT id,type,name,source,source_ref,schema_version,published_data,requirements,metadata,thumbnail,updated_at,published_at'
            . ' FROM ' . DB_PREFIX . 'blox_templates'
            . ' WHERE id = ? AND status = 1 AND type IN (?, ?) AND published_data IS NOT NULL',
            [$id, 'section', 'page']
        );
    }

    /** 保存草稿正文（编辑器模板模式）；requirements 由重扫推导保持最新。 */
    public function updateDraft(
        int $id,
        string $sectionsJson,
        array $requirements,
        ?string $expectedDraft = null
    ): void
    {
        $where = ' WHERE id = ?';
        $params = [
            $sectionsJson,
            json_encode($requirements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            time(),
            $id,
        ];
        if ($expectedDraft !== null) {
            $where .= ' AND draft_data = ?';
            $params[] = $expectedDraft;
        }
        $affected = db()->execute(
            'UPDATE ' . DB_PREFIX . 'blox_templates SET draft_data = ?, requirements = ?, updated_at = ?' . $where,
            $params
        );
        if ($affected < 1) {
            $current = $this->findForExport($id);
            if ($current && (string) ($current['draft_data'] ?? '') === $sectionsJson) {
                return;
            }
            if ($expectedDraft !== null && $current) {
                throw new RuntimeException(__('blox_save_conflict'));
            }
            throw new RuntimeException(__('blox_tpl_draft_missing'));
        }
    }

    /** 保存激活条件（已经 BloxAreaResolver::parse 净化后的结构）。 */
    public function saveConditions(int $id, array $conditions): void
    {
        $affected = db()->execute(
            'UPDATE ' . DB_PREFIX . 'blox_templates SET conditions = ?, updated_at = ? WHERE id = ?',
            [
                $conditions === [] ? null : json_encode($conditions, JSON_UNESCAPED_UNICODE),
                time(),
                $id,
            ]
        );
        if ($affected < 1) {
            throw new RuntimeException(__('blox_tpl_not_found'));
        }
        // 激活条件决定前台用哪套页头/页尾，改动后整页缓存必须失效。
        if (function_exists('do_action')) do_action('data_changed', $this->table, $id);
    }

    /** 保存目录推荐元数据；正文和发布状态不受影响。 */
    public function saveMetadata(int $id, array $metadata): void
    {
        // 目录元数据表单不带组件块：沿用库里的 uuid / 版本，否则保存一次就和全站实例断开
        if (!is_array($metadata['component'] ?? null)) {
            $existing = json_decode((string) (db()->fetchColumn(
                'SELECT metadata FROM ' . DB_PREFIX . 'blox_templates WHERE id = ?',
                [$id]
            ) ?: ''), true);
            if (is_array($existing) && is_array($existing['component'] ?? null)) {
                $metadata['component'] = $existing['component'];
            }
        }
        $affected = db()->execute(
            'UPDATE ' . DB_PREFIX . 'blox_templates SET metadata = ?, updated_at = ? WHERE id = ?',
            [
                json_encode(
                    self::normalizeMetadata($metadata),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                ),
                time(),
                $id,
            ]
        );
        if ($affected < 1 && !$this->find($id)) {
            throw new RuntimeException(__('blox_tpl_not_found'));
        }
        if (function_exists('do_action')) do_action('data_changed', $this->table, $id);
    }

    /**
     * @param string|null $overrideAck 组件母版：对「发布后会失效的实例值」清单的确认（发布确认框给出）；
     *                                 没有这类值时不需要。见 BloxComponentPublishImpact。
     */
    public function publishDraft(int $id, ?string $overrideAck = null): void
    {
        $row = $this->find($id);
        if (!$row || trim((string) ($row['draft_data'] ?? '')) === '') {
            throw new RuntimeException(__('blox_tpl_draft_missing'));
        }
        if (($row['type'] ?? '') === 'component') {
            $this->publishComponent($id, $overrideAck);
            return;
        }
        $now = time();
        $this->updateById($id, [
            'published_data' => (string) $row['draft_data'],
            'status' => 1,
            'updated_at' => $now,
            'published_at' => $now,
        ]);
        // 产品详情模板：刚发布的这份留一条发布历史（可恢复到草稿）
        self::loadHistory();
        DetailTemplateHistory::recordPublish($row, (string) $row['draft_data'], $now);
    }

    /**
     * 组件母版发布（2.4.x 起串行）：先锁住全部母版行，再在锁内重读本行、检查目录容量与循环、写发布与修订。
     * 两个管理员同时发布同一母版不会写出重号的修订；互相引用的两个母版同时发布，后到的一方会被循环检查拒绝。
     * 调用方已开事务（编辑器发布接口）就并入它，否则自开一个；不提交就不放锁。
     * 属性定义的变化会让实例已填的值失效、而 $overrideAck 对不上当前清单时抛 BloxComponentOverrideRisk，什么都不写。
     */
    private function publishComponent(int $id, ?string $overrideAck = null): void
    {
        self::loadComponents();
        $database = db();
        $own = !$database->getPdo()->inTransaction();
        if ($own) {
            $database->beginTransaction();
        }
        try {
            $published = BloxComponents::lockForPublish();
            $row = $this->findForExport($id, true);   // 锁内重读：草稿、状态、版本号都以先提交的发布为准
            if (!$row || ($row['type'] ?? '') !== 'component' || trim((string) ($row['draft_data'] ?? '')) === '') {
                throw new RuntimeException(__('blox_tpl_draft_missing'));
            }
            // 组件套组件（2.1.0）：发布前确认不会绕回自己、层数不超限（所有发布入口都经过这里）
            if ((int) ($row['status'] ?? 0) !== 1) {
                BloxComponents::assertCatalogRoom($published);   // 2.1.1：新进目录的母版先看有没有空位
            }
            $uuid = (string) (json_decode((string) ($row['metadata'] ?? ''), true)['component']['uuid'] ?? '');
            $draft = json_decode((string) $row['draft_data'], true);
            if (BloxComponents::validUuid($uuid) && is_array($draft)) {
                BloxComponents::assertNoCycle($uuid, is_array($draft['sections'] ?? null) ? $draft['sections'] : $draft);
            }
            // 2.4.x：会让实例已填的值失效的属性变化要先确认；线上这一版没有修订快照就先补上（固定在它上面的实例靠这份快照）
            BloxComponentPublishImpact::assertAcknowledged($row, $overrideAck);
            BloxComponents::backfillCurrentRevision($row);
            $now = time();
            $this->updateById($id, [
                'published_data' => (string) $row['draft_data'],
                'status' => 1,
                'updated_at' => $now,
                'published_at' => $now,
            ]);
            BloxComponents::afterPublish(
                ['published_data' => (string) $row['draft_data']] + $row,
                (int) ($_SESSION['admin_id'] ?? 0)
            );
            if ($own) {
                $database->commit();
            }
        } catch (Throwable $e) {
            BloxComponents::forgetCatalog();
            if ($own) {
                $database->rollback();
            }
            throw $e;
        }
    }

    public function unpublish(int $id): void
    {
        if (!$this->find($id)) {
            throw new RuntimeException(__('blox_tpl_not_found'));
        }
        $this->updateById($id, [
            'status' => 0,
            'updated_at' => time(),
            'published_at' => 0,
        ]);
    }

    public function switchProductSource(int $id, string $source, string $expectedHash): void
    {
        $this->switchDetailSource($id, 'product-detail', $source, $expectedHash);
    }

    /**
     * 切换详情模板的输出源（native/custom），保留布局与作用域。
     * 用 expectedHash 做乐观并发：内容被人改过就报冲突，不静默覆盖。
     */
    public function switchDetailSource(int $id, string $type, string $source, string $expectedHash): void
    {
        if (!in_array($type, ['product-detail', 'article-detail'], true)) {
            throw new RuntimeException(__('blox_tpl_not_found'));
        }
        $row = $this->findForExport($id);
        if (!$row || $row['type'] !== $type || (int) $row['status'] !== 1) {
            throw new RuntimeException(__('blox_tpl_not_found'));
        }
        $previous = (string) ($row['published_data'] ?? '');
        if (!hash_equals(hash('sha256', $previous), $expectedHash)) {
            throw new RuntimeException(__('blox_save_conflict'));
        }
        $next = $type === 'article-detail'
            ? ArticleTemplateDocument::changeSource($previous, $source)
            : ProductTemplateDocument::changeSource($previous, $source);
        $draftBefore = $row['draft_data'] ?? null;
        $draft = trim((string) $draftBefore) !== '' ? (string) $draftBefore : $previous;
        $nextDraft = $type === 'article-detail'
            ? ArticleTemplateDocument::changeSource($draft, $source)
            : ProductTemplateDocument::changeSource($draft, $source);
        if ($previous === $next && $draftBefore === $nextDraft) return;
        // Preserve each layout, but make stale editor revisions fail after a source switch.
        $affected = db()->execute(
            'UPDATE ' . DB_PREFIX . 'blox_templates SET published_data = ?, draft_data = ?, updated_at = ?'
            . ' WHERE id = ? AND type = ? AND status = 1 AND published_data = ?'
            . ' AND (draft_data = ? OR (draft_data IS NULL AND ? IS NULL))',
            [$next, $nextDraft, time(), $id, $type, $previous, $draftBefore, $draftBefore]
        );
        if ($affected !== 1) throw new RuntimeException(__('blox_save_conflict'));
        // 切换输出源也改了线上文档：同样留一条发布历史
        self::loadHistory();
        DetailTemplateHistory::recordPublish($row, $next, time());
    }

    /** @param array{elements?:list<string>,plugins?:list<string>,design_tokens?:list<string>,design_styles?:list<string>} $requirements
     *  @return array{elements:list<string>,plugins:list<string>,design_tokens:list<string>,design_styles:list<string>}
     */
    private static function normalizeRequirements(array $requirements): array
    {
        $normalize = static function (mixed $items): array {
            if (!is_array($items)) {
                return [];
            }
            $values = [];
            foreach ($items as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $values[] = trim($item);
                }
            }
            $values = array_values(array_unique($values));
            sort($values);
            return $values;
        };

        return [
            'elements' => $normalize($requirements['elements'] ?? []),
            'plugins' => $normalize($requirements['plugins'] ?? []),
            'design_tokens' => $normalize($requirements['design_tokens'] ?? []),
            'design_styles' => $normalize($requirements['design_styles'] ?? []),
        ];
    }

    /** @return array<string,mixed> */
    private static function normalizeMetadata(array $metadata): array
    {
        if (!class_exists('BloxSectionMetadata', false)) {
            require_once ROOT_PATH . '/includes/builder/BloxSectionMetadata.php';
        }
        $normalized = BloxSectionMetadata::normalize($metadata);
        if (is_array($metadata['component'] ?? null)) {
            self::loadComponents();
            $component = BloxComponents::normalizeMeta($metadata['component']);
            if ($component !== null) {
                $normalized['component'] = $component;
            }
        }
        return $normalized;
    }

    private static function loadHistory(): void
    {
        if (!class_exists('DetailTemplateHistory', false)) {
            require_once ROOT_PATH . '/includes/builder/DetailTemplateHistory.php';
        }
    }

    private static function loadComponents(): void
    {
        if (!class_exists('BloxComponents', false)) {
            require_once ROOT_PATH . '/includes/builder/BloxComponents.php';
        }
    }
}
