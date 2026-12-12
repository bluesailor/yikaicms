<?php
/**
 * 组件母版发布前的影响与实例覆盖值保护（2.4.x 执行单第 10 项）。
 *
 * 影响：哪些文档里有这个组件的实例，各有几个跟随最新版（发布后马上换成新版本）、几个固定了版本（保持不变）。
 * 按文档内容扫描（页面草稿与发布版、单页正文、模板与其它母版、首页），不只看用量索引：索引只跟草稿走，
 * 线上版本里还留着、草稿里已删掉的实例访客照样看得到。同一份文档的几份副本取较大的数，不重复计。
 *
 * 覆盖值保护：实例按属性键存自己填的值。改显示名称、调顺序、改默认值、加属性都不动这些值；
 * 删掉属性、换了类型、删掉下拉选项、关掉「按语言」会让跟随最新版的实例已填的值失效。
 * 发布时必须带上对这份清单的确认（ack）；清单变了（别人又填了值）就要重新确认。
 * 固定版本的实例继续用它那一版的定义，不在清单里。
 */

declare(strict_types=1);

/** 发布会让实例已填的值失效、而这次发布没有确认过当前这份清单。 */
final class BloxComponentOverrideRisk extends RuntimeException
{
    /** @var array<string,mixed> */
    public array $summary;

    /** @param array<string,mixed> $summary */
    public function __construct(string $message, array $summary)
    {
        parent::__construct($message);
        $this->summary = $summary;
    }
}

final class BloxComponentPublishImpact
{
    /** 确认框里最多列几处使用位置，其余只给个数 */
    public const MAX_LISTED = 12;

    /**
     * 两版属性定义之间会让实例已填的值失效的变化，按旧键给出。
     * removed 键没了；retyped 类型变了（值会按新类型重新清洗）；options 下拉少了选项（选了它的实例退回默认）；
     * language 不再按语言给值（实例各语言自己的值不再生效）。
     *
     * @param list<array<string,mixed>> $old 线上版本的属性定义
     * @param list<array<string,mixed>> $new 将要发布的属性定义
     * @return array<string,array{change:string,label:string,options:list<string>}>
     */
    public static function breakingChanges(array $old, array $new): array
    {
        $newByKey = [];
        foreach ($new as $prop) {
            $newByKey[(string) ($prop['key'] ?? '')] = $prop;
        }
        $out = [];
        foreach ($old as $prop) {
            $key = (string) ($prop['key'] ?? '');
            $now = $newByKey[$key] ?? null;
            $label = (string) (($now ?? $prop)['label'] ?? $key);
            if ($now === null) {
                $out[$key] = ['change' => 'removed', 'label' => $label, 'options' => []];
            } elseif ((string) ($now['type'] ?? '') !== (string) ($prop['type'] ?? '')) {
                $out[$key] = ['change' => 'retyped', 'label' => $label, 'options' => []];
            } elseif ((string) ($prop['type'] ?? '') === 'select'
                && ($gone = array_values(array_diff(
                    array_map('strval', array_keys((array) ($prop['options'] ?? []))),
                    array_map('strval', array_keys((array) ($now['options'] ?? [])))
                ))) !== []) {
                $out[$key] = ['change' => 'options', 'label' => $label, 'options' => $gone];
            } elseif (!empty($prop['localizable']) && empty($now['localizable'])) {
                $out[$key] = ['change' => 'language', 'label' => $label, 'options' => []];
            }
        }
        return $out;
    }

    /**
     * 发布确认框的摘要（只读）。
     *
     * @param array<string,mixed> $row 母版行（id、name、metadata、published_data、draft_data）
     * @param string|null $draftJson 将要发布的文档；null = 行里存的草稿
     * @return array{first_publish:bool,version:int,documents:list<array{doc_key:string,label:string,edit_url:string,following:int,pinned:int}>,documents_more:int,totals:array{documents:int,following:int,pinned:int},overrides:list<array{key:string,label:string,change:string,instances:int,documents:int}>,ack:string}
     */
    public static function summary(array $row, ?string $draftJson = null): array
    {
        $hasPublished = trim((string) ($row['published_data'] ?? '')) !== '';
        $published = $hasPublished ? BloxComponents::definitionFromRow($row) : null;
        $draft = BloxComponents::definitionFromRow(
            ['published_data' => $draftJson ?? (string) ($row['draft_data'] ?? '')] + $row
        );
        $metadata = json_decode((string) ($row['metadata'] ?? ''), true);
        $meta = BloxComponents::normalizeMeta(is_array($metadata) ? ($metadata['component'] ?? null) : null);
        $summary = [
            'first_publish' => !$hasPublished,
            'version' => $hasPublished && $meta !== null ? $meta['version'] : 0,
            'documents' => [],
            'documents_more' => 0,
            'totals' => ['documents' => 0, 'following' => 0, 'pinned' => 0],
            'overrides' => [],
            'ack' => '',
        ];
        if ($meta === null) {
            return $summary;
        }
        $breaking = $published === null || $draft === null ? [] : self::breakingChanges($published['props'], $draft['props']);
        $docs = self::scan($meta['uuid'], $summary['version'], $breaking);
        ksort($docs);

        $risk = [];
        foreach ($docs as $docKey => $stat) {
            $summary['totals']['documents']++;
            $summary['totals']['following'] += $stat['following'];
            $summary['totals']['pinned'] += $stat['pinned'];
            if (count($summary['documents']) < self::MAX_LISTED) {
                $place = BloxComponents::describeDocKey((string) $docKey);
                $summary['documents'][] = $place + ['following' => $stat['following'], 'pinned' => $stat['pinned']];
            } else {
                $summary['documents_more']++;
            }
            foreach ($stat['risk'] as $key => $count) {
                $risk[$key]['instances'] = ($risk[$key]['instances'] ?? 0) + $count;
                $risk[$key]['documents'] = ($risk[$key]['documents'] ?? 0) + 1;
            }
        }
        foreach ($breaking as $key => $change) {
            if (($risk[$key]['instances'] ?? 0) > 0) {
                $summary['overrides'][] = [
                    'key' => (string) $key,
                    'label' => $change['label'],
                    'change' => $change['change'],
                    'instances' => (int) $risk[$key]['instances'],
                    'documents' => (int) $risk[$key]['documents'],
                ];
            }
        }
        if ($summary['overrides'] !== []) {
            $summary['ack'] = substr(hash('sha256', (string) json_encode($summary['overrides'])), 0, 16);
        }
        return $summary;
    }

    /**
     * 发布入口在组件发布锁内调用：这次发布会让实例已填的值失效、而 $ack 对不上当前清单，就拒绝。
     * 属性定义没有破坏性变化时不扫描文档。
     *
     * @param array<string,mixed> $row 锁内重读的母版行
     */
    public static function assertAcknowledged(array $row, ?string $ack): void
    {
        if (trim((string) ($row['published_data'] ?? '')) === '') {
            return;
        }
        $published = BloxComponents::definitionFromRow($row);
        $draft = BloxComponents::definitionFromRow(['published_data' => (string) ($row['draft_data'] ?? '')] + $row);
        if ($published === null || $draft === null || self::breakingChanges($published['props'], $draft['props']) === []) {
            return;
        }
        $summary = self::summary($row);
        if ($summary['ack'] !== '' && !hash_equals($summary['ack'], (string) $ack)) {
            throw new BloxComponentOverrideRisk(__('blox_component_override_risk'), $summary);
        }
    }

    /**
     * @param array<string,array{change:string,label:string,options:list<string>}> $breaking
     * @return array<string,array{following:int,pinned:int,risk:array<string,int>}> 文档键 => 计数
     */
    private static function scan(string $uuid, int $version, array $breaking): array
    {
        $kept = array_flip(BloxComponents::availableVersions($uuid));
        $docs = [];
        $add = static function (string $docKey, mixed $json) use (&$docs, $uuid, $version, $breaking, $kept): void {
            if (!is_string($json) || !str_contains($json, $uuid)) {
                return;
            }
            $stat = ['following' => 0, 'pinned' => 0, 'risk' => []];
            self::walk(json_decode($json, true), $uuid, static function (array $data) use (&$stat, $version, $breaking, $kept): void {
                // 固定版本保持不变：固定在线上这一版（发布时留有它的修订）或更早且修订还在的版本。
                // 固定的版本已不在、或固定的版本号比线上还新，前台显示的本来就是最新版，算跟随。
                $pin = (int) ($data['pin'] ?? 0);
                if ($pin >= 1 && $pin <= $version && ($pin === $version || isset($kept[$pin]))) {
                    $stat['pinned']++;
                    return;
                }
                $stat['following']++;
                foreach ($breaking as $key => $change) {
                    if (self::overridden($data, (string) $key, $change)) {
                        $stat['risk'][$key] = ($stat['risk'][$key] ?? 0) + 1;
                    }
                }
            });
            if ($stat['following'] + $stat['pinned'] === 0) {
                return;
            }
            $seen = $docs[$docKey] ?? ['following' => 0, 'pinned' => 0, 'risk' => []];
            $merged = ['following' => max($seen['following'], $stat['following']), 'pinned' => max($seen['pinned'], $stat['pinned']), 'risk' => $seen['risk']];
            foreach ($stat['risk'] as $key => $count) {
                $merged['risk'][$key] = max($merged['risk'][$key] ?? 0, $count);
            }
            $docs[$docKey] = $merged;
        };
        $needle = '%' . $uuid . '%';
        $pageKey = static fn (mixed $type, mixed $id): string
            => (in_array((string) $type, ['page', 'product', ''], true) ? 'page:' : 'channel:') . (int) $id;
        $hasChannels = db()->tableExists('channels');

        if (db()->tableExists('blox_page_drafts')) {
            foreach (db()->fetchAll(
                'SELECT d.page_id, d.draft_data, d.published_data' . ($hasChannels ? ', c.type' : ", '' AS type")
                . ' FROM ' . DB_PREFIX . 'blox_page_drafts d'
                . ($hasChannels ? ' LEFT JOIN ' . DB_PREFIX . 'channels c ON c.id = d.page_id' : '')
                . ' WHERE d.draft_data LIKE ? OR d.published_data LIKE ?',
                [$needle, $needle]
            ) as $found) {
                $add($pageKey($found['type'] ?? '', $found['page_id']), $found['draft_data'] ?? null);
                $add($pageKey($found['type'] ?? '', $found['page_id']), $found['published_data'] ?? null);
            }
        }
        if ($hasChannels && db()->tableExists('contents')) {
            foreach (db()->fetchAll(
                'SELECT c.channel_id, c.blocks_data FROM ' . DB_PREFIX . 'contents c JOIN ' . DB_PREFIX
                . "channels ch ON ch.id = c.channel_id WHERE ch.type = 'page' AND c.content_type = 'blocks'"
                . ' AND c.status = 1 AND c.deleted_at IS NULL AND c.blocks_data LIKE ?',
                [$needle]
            ) as $found) {
                $add('page:' . (int) $found['channel_id'], $found['blocks_data'] ?? null);
            }
        }
        foreach (db()->fetchAll(
            'SELECT id, draft_data, published_data FROM ' . DB_PREFIX . 'blox_templates WHERE draft_data LIKE ? OR published_data LIKE ?',
            [$needle, $needle]
        ) as $found) {
            $add('template:' . (int) $found['id'], $found['draft_data'] ?? null);
            $add('template:' . (int) $found['id'], $found['published_data'] ?? null);
        }
        if (db()->tableExists('settings')) {
            $homeKeys = [
                'home_blox_data' => 'home', 'home_blox_published' => 'home',
                'home_layout_data' => 'home-layout', 'home_layout_published' => 'home-layout',
            ];
            foreach (db()->fetchAll(
                'SELECT `key`, value FROM ' . DB_PREFIX . 'settings WHERE `key` IN ('
                . implode(', ', array_fill(0, count($homeKeys), '?')) . ') AND value LIKE ?',
                array_merge(array_keys($homeKeys), [$needle])
            ) as $found) {
                $add($homeKeys[(string) $found['key']] ?? 'home', $found['value'] ?? null);
            }
        }
        return $docs;
    }

    /**
     * 实例是否填了会失效的值。
     *
     * @param array<string,mixed> $data 实例 data
     * @param array{change:string,label:string,options:list<string>} $change
     */
    private static function overridden(array $data, string $key, array $change): bool
    {
        $props = is_array($data['props'] ?? null) ? $data['props'] : [];
        $byLanguage = false;
        foreach (is_array($data['props_i18n'] ?? null) ? $data['props_i18n'] : [] as $values) {
            if (is_array($values) && array_key_exists($key, $values)) {
                $byLanguage = true;
                break;
            }
        }
        return match ($change['change']) {
            'options' => is_scalar($props[$key] ?? null) && in_array((string) $props[$key], $change['options'], true),
            'language' => $byLanguage,
            default => $byLanguage || array_key_exists($key, $props),
        };
    }

    /**
     * 任意 JSON 树里 $uuid 的实例（按节点形状识别：页面、首页、模板的格式各不相同）。
     *
     * @param callable(array<string,mixed>):void $visit 实例 data
     */
    private static function walk(mixed $tree, string $uuid, callable $visit): void
    {
        if (!is_array($tree)) {
            return;
        }
        if (($tree['type'] ?? null) === BloxComponents::TYPE && is_array($tree['data'] ?? null)
            && ($tree['data']['component'] ?? null) === $uuid) {
            $visit($tree['data']);
        }
        foreach ($tree as $value) {
            if (is_array($value)) {
                self::walk($value, $uuid, $visit);
            }
        }
    }
}
