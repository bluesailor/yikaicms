<?php
declare(strict_types=1);

require_once __DIR__ . '/ProductSpecs.php';
require_once __DIR__ . '/ProductOffer.php';

/**
 * Private working copy and history for the product edit form.
 *
 * Snapshot: {fields, route, time, ext, specv, smap, offer, base}. specv = structured spec values of this row (shared values of the
 * translation group + this language's text values), smap = spec_legacy_map meta (2.3.4). Snapshots written before 2.3.4 have
 * neither key: absent means "not part of this version" and the published values are kept.
 * offer = minimum order quantity / unit / price-range text (ProductOffer, 2.4.0); snapshots written before 2.4.0 have no offer
 * key and keep the published values the same way.
 */
final class ProductEditDraft
{
    private const FIELDS = [
        'category_id', 'title', 'subtitle', 'slug', 'model', 'cover', 'images', 'summary', 'content',
        'specs', 'tags', 'product_type', 'material', 'scene', 'is_top', 'is_recommend', 'is_hot',
        'is_new', 'status', 'price', 'market_price',
    ];

    public static function live(array $row): array
    {
        $id = (int) $row['id'];
        productRouteModel()->clearCache();
        $time = ScheduledPublish::productTime($id);
        $values = metaModel()->getAllByOwner('product', $id);
        $ext = [];
        foreach (ExtFields::fields('product', true) as $field) {
            $key = (string) $field['field_key'];
            $ext[$key] = (string) ($values[$key] ?? '');
        }
        return [
            'fields' => array_intersect_key($row, array_flip(self::FIELDS)),
            'route' => productRouteModel()->pathFor('product', $id),
            'time' => $time > 0 ? date('Y-m-d\TH:i', $time) : '',
            'ext' => $ext,
            'specv' => ProductSpecValues::ready() ? ProductSpecValues::forProduct(ProductSpecValues::productKey($row), (string) $row['lang']) : [],
            'smap' => ProductSpecValues::legacyMap($values[ProductSpecValues::LEGACY_MAP_META] ?? ''),
            'offer' => ProductOffer::published($id, $values),
        ];
    }

    public static function fingerprint(array $snapshot): string
    {
        // Keep JSON numbers consistent between form values and database rows.
        $fields = array_map(static fn(mixed $value): string => (string) $value, $snapshot['fields']);
        ksort($fields);
        $ext = $snapshot['ext'];
        ksort($ext);
        $parts = [$fields, $snapshot['route'], $snapshot['time'], $ext];
        // 2.3.4: structured values join the fingerprint only when present, so products without them keep the 2.3.2 value
        // and drafts saved before the upgrade are not reported as out of date.
        $specv = ProductSpecValues::canonicalList($snapshot['specv'] ?? []);
        $smap = $snapshot['smap'] ?? [];
        if ($specv !== [] || $smap !== []) {
            ksort($smap);
            $parts[] = $specv;
            $parts[] = $smap;
        }
        // 2.4.0: same rule for the minimum order / price range: only a product that has one gets a new fingerprint.
        $offer = $snapshot['offer'] ?? [];
        if (is_array($offer) && !ProductOffer::isEmpty($offer)) {
            $parts[] = ['offer' => array_replace(ProductOffer::blank(), array_intersect_key(array_map('strval', $offer), ProductOffer::blank()))];
        }
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    public static function snapshot(array $record): array
    {
        return json_decode((string) $record['snapshot'], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Extra keys of the private preview context (admin/draft_preview.php) for one product version: ext values for getMeta(),
     * and, for versions saved by 2.3.4, the structured values (ProductSpecValues::forDisplay) and the legacy-row map.
     * A version saved before 2.3.4 has neither key: the preview then shows the published values, as applying it would.
     *
     * @return array{product_meta:array<string,mixed>,product_specv?:list<array<string,mixed>>}
     */
    public static function previewContext(array $snapshot): array
    {
        $context = ['product_meta' => $snapshot['ext']];
        if (array_key_exists('specv', $snapshot)) $context['product_specv'] = ProductSpecValues::canonicalList($snapshot['specv']);
        if (array_key_exists('smap', $snapshot)) {
            $map = ProductSpecValues::legacyMap($snapshot['smap']);
            $context['product_meta'][ProductSpecValues::LEGACY_MAP_META] = $map === [] ? '' : json_encode($map, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        // 2.4.0: a version with offer values previews them (an empty value hides the published one); an older version has none.
        if (is_array($snapshot['offer'] ?? null)) {
            foreach (ProductOffer::KEYS as $field => $key) $context['product_meta'][$key] = (string) ($snapshot['offer'][$field] ?? '');
        }
        return $context;
    }

    public static function historyVersion(int $productId, int $revisionId): ?array
    {
        $record = contentRevisionModel()->getOne($revisionId);
        return $record && $record['target_type'] === 'product_edit' && (int) $record['target_id'] === $productId
            ? self::snapshot($record) : null;
    }

    /**
     * Merge the posted form into a base snapshot (the working draft or the published version).
     * $live supplies the structured values when the base predates 2.3.4 and has none.
     */
    public static function form(array $data, array $posted, array $base, array $live = [], string $lang = ''): array
    {
        $ext = $base['ext'];
        foreach (ExtFields::fields('product', true) as $field) {
            $key = (string) $field['field_key'];
            if (array_key_exists($key, $posted) || array_key_exists('__present_' . $key, $posted)) {
                $ext[$key] = ExtFields::sanitize($field, $posted[$key] ?? ($field['field_type'] === 'switch' ? '0' : ''));
            }
        }
        $specv = $base['specv'] ?? ($live['specv'] ?? []);
        $smap = $base['smap'] ?? ($live['smap'] ?? []);
        if (ProductSpecValues::ready()) {
            $input = ProductSpecValues::postedInput();
            if ($input['present'] !== []) $specv = ProductSpecValues::mergeInput($specv, $input['values'], $input['present'], $lang);
            if ($input['map'] !== null) $smap = ProductSpecValues::normalizeMap($input['map']);
        }
        return [
            'fields' => array_replace($base['fields'], array_intersect_key($data, array_flip(self::FIELDS))),
            'route' => (string) post('custom_url', $base['route']),
            'time' => (string) post('publish_time'),
            'ext' => $ext,
            'specv' => ProductSpecValues::canonicalList($specv),
            'smap' => $smap,
            'offer' => ProductOffer::fromPost($base['offer'] ?? ($live['offer'] ?? ProductOffer::blank()), $_POST),
        ];
    }

    /**
     * Lock the product before reading/writing either copy, so stale tabs cannot overwrite newer work.
     * Structured values are shared by the translation group, so an apply also locks the group's canonical row
     * (ascending id order): two language versions applying at once are serialised, and the second sees the first's
     * values in its live fingerprint and gets the usual conflict instead of overwriting them.
     */
    public static function save(int $id, array $data, array $posted, string $action, int $revisionId): int
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return self::saveOnce($id, $data, $posted, $action, $revisionId);
            } catch (PDOException $e) {
                // InnoDB chose this transaction as a deadlock victim and rolled all of it back (seen when two products save a
                // draft at the same moment: next-key locks of the draft clean-up on content_revisions idx_target). Nothing of
                // it was kept, so running it again from the start is safe; version checks still apply on the retry.
                if ($attempt >= 3 || !self::isDeadlock($e)) throw $e;
                usleep(random_int(5000, 30000) * $attempt);
            }
        }
    }

    private static function isDeadlock(PDOException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1213 || ($e->errorInfo[0] ?? '') === '40001';
    }

    private static function saveOnce(int $id, array $data, array $posted, string $action, int $revisionId): int
    {
        $db = db();
        $model = contentRevisionModel();
        // Read outside the transaction: a plain read inside it would fix the read view before the locks are held.
        $group = $id > 0 && $action === 'apply' && ProductSpecValues::ready()
            ? (int) $db->fetchColumn('SELECT translation_group_id FROM ' . DB_PREFIX . 'products WHERE id = ?', [$id]) : 0;
        $canonical = $group > 0 && $group !== $id ? $group : 0;
        $db->beginTransaction();
        try {
            if ($canonical > 0 && $canonical < $id) $db->lockRow('products', $canonical);
            $row = $id > 0 ? $db->lockRow('products', $id) : null;
            if ($canonical > $id) $db->lockRow('products', $canonical);
            if ($id > 0 && (!$row || !empty($row['deleted_at']))) {
                throw new InvalidArgumentException('product_url_missing');
            }
            if ($row && $action === 'apply' && ProductSpecValues::ready() && (int) $row['translation_group_id'] !== $group) {
                throw new InvalidArgumentException('prod_edit_draft_conflict');   // group changed between the read and the lock
            }
            $lang = (string) ($row['lang'] ?? $data['lang'] ?? '');
            $live = $row ? self::live($row) : ['fields' => [], 'route' => '', 'time' => '', 'ext' => [], 'specv' => [], 'smap' => [], 'offer' => ProductOffer::blank()];
            $draftRow = $row ? $model->productEditDraft($id) : null;
            $draft = $draftRow ? self::snapshot($draftRow) : null;
            $liveVersion = self::fingerprint($live);
            $expected = (string) post('product_live_version');
            $editingDraft = postInt('product_editing_draft') === 1;
            if ($row && ($expected !== '' || $draftRow || $action !== 'apply')
                && ($expected !== $liveVersion || postInt('product_draft_version') !== (int) ($draftRow['id'] ?? 0)
                    || ($editingDraft && !$draft))) {
                throw new InvalidArgumentException('prod_edit_draft_conflict');
            }

            if ($action === 'restore') {
                $next = self::historyVersion($id, $revisionId);
                if (!$row || !$next) throw new InvalidArgumentException('admin_bad_params');
                // A version saved before 2.3.4 carries no structured values: restoring it keeps the published ones.
                $next += ['specv' => $live['specv'], 'smap' => $live['smap'], 'offer' => $live['offer']];
            } else {
                $next = self::form($data, $posted, $editingDraft && $draft ? $draft : $live, $live, $lang);
            }

            if ($action === 'draft' || $action === 'restore') {
                if (!$row) throw new InvalidArgumentException('admin_bad_params');
                $next['base'] = $action === 'draft' && $editingDraft ? $draft['base'] : $liveVersion;
                if (!$draft) $model->recordProductEdit($id, (string) $row['lang'], $live, false);
                if ($draft && self::fingerprint($draft) !== self::fingerprint($next)) {
                    $model->recordProductEdit($id, (string) $row['lang'], $draft, false);
                }
                $model->recordProductEdit($id, (string) $row['lang'], $next, true);
            } else {
                if ($editingDraft && $draft && $draft['base'] !== $liveVersion) {
                    throw new InvalidArgumentException('prod_edit_draft_stale');
                }
                if ((string) ($data['title'] ?? '') === '') throw new InvalidArgumentException('prod_name_required');
                $missing = ExtFields::missingRequired('product', $next['ext'], (int) $data['category_id']);
                if ($missing !== null) throw new DomainException(sprintf(__('ef_required_missing'), $missing));
                try {
                    $schedule = ScheduledPublish::normalize((int) $data['status'], $next['time'], ScheduledPublish::productTime($id));
                } catch (InvalidArgumentException) {
                    throw new InvalidArgumentException('prod_scheduled_time_required');
                }
                $data['status'] = $schedule['status'];
                $data['slug'] = resolveSlug($data['slug'], $data['title'], 'products', $id);
                if ($row) $model->recordProductEdit($id, (string) $row['lang'], $live, false);
                $id = productRouteModel()->saveEntity('product', $id, $data, $next['route']);
                ScheduledPublish::setProductTime($id, $schedule['status'] === ScheduledPublish::STATUS ? $schedule['publish_time'] : 0);
                foreach (array_diff_assoc($next['ext'], $live['ext']) as $key => $value) {
                    metaModel()->set('product', $id, $key, $value);
                }
                if (ProductSpecValues::ready()) {
                    // Checked against the current definitions inside the lock; any error aborts the whole apply.
                    $values = ProductSpecValues::validate($next['specv'], $live['specv'], $lang);
                    ProductSpecValues::replace($row ? ProductSpecValues::productKey($row) : $id, $lang, $values);
                    if ($next['smap'] !== $live['smap']) ProductSpecValues::saveLegacyMap($id, $next['smap']);
                }
                ProductOffer::save($id, $next['offer'] ?? $live['offer'], $live['offer']);
                if ($editingDraft) $model->clearProductEditDraft($id);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->getPdo()->inTransaction()) $db->rollback();
            productRouteModel()->clearCache();
            throw $e;
        }
        return $id;
    }
}
