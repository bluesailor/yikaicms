<?php
/**
 * 2.3.4 structured spec values through the product edit draft on the owned, disposable MySQL site.
 * Included by product-drafts-mysql.php (guards, $check, $output, $action and the `worker` action live there).
 *
 *   spec-drafts   draft / preview / apply / restore, two language versions applying at once,
 *                 forced failure while writing values, drafts and history saved before 2.3.4
 *   spec-preview  child process: preview context of one version, built by ProductEditDraft::previewContext()
 */
declare(strict_types=1);

if (!isset($check, $action) || !function_exists('db')) exit(1);

if ($action === 'spec-preview') {
    $job = json_decode((string) file_get_contents((string) $argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $row = productModel()->find((int) $job['id']);
    $snapshot = (int) $job['revision'] > 0 ? ProductEditDraft::historyVersion((int) $job['id'], (int) $job['revision'])
        : ProductEditDraft::snapshot(contentRevisionModel()->productEditDraft((int) $job['id']));
    $row = array_replace($row, $snapshot['fields']);
    define('YK_ADMIN_DRAFT_PREVIEW', ['table' => 'products', 'row' => $row] + ProductEditDraft::previewContext($snapshot));
    $output = ['ok' => true, 'has_specv' => array_key_exists('specv', $snapshot), 'self' => ProductSpecValues::forDisplay($row),
        'map' => getMeta('product', (int) $job['id'], ProductSpecValues::LEGACY_MAP_META, ''),
        'sibling' => array_map(static fn (int $id): array => ProductSpecValues::forDisplay(productModel()->find($id)), $job['siblings'])];
    return;
}

$db = db();
$prefix = DB_PREFIX;
ProductSpecDefs::forget();
ProductSpecValues::forget();
$check(ProductSpecValues::ready(), 'spec tables present after the 20261201 migration');
ProductSpecDefs::create(['code' => 'material', 'value_type' => 'option', 'labels' => ['zh-CN' => '材质', 'en' => 'Material', 'ja' => '材質'], 'filterable' => 1,
    'options' => [['code' => 'ss304', 'labels' => ['en' => 'SS304']], ['code' => 'steel', 'labels' => ['en' => 'Steel']], ['code' => 'brass', 'labels' => ['en' => 'Brass']]]]);
ProductSpecDefs::create(['code' => 'length', 'value_type' => 'number', 'unit' => 'mm', 'labels' => ['en' => 'Length'], 'filterable' => 1]);
ProductSpecDefs::create(['code' => 'note', 'value_type' => 'text', 'labels' => ['en' => 'Note']]);
if (!$db->fetchOne("SELECT id FROM {$prefix}extfields WHERE owner_type = 'product' AND field_key = 'draft_note'")) {
    $db->insert('extfields', ['owner_type' => 'product', 'field_key' => 'draft_note', 'field_name' => 'Draft note', 'field_type' => 'text']);
}
$create = static function (string $title, string $slug, string $lang, int $group = 0): int {
    $id = (int) productModel()->create(['title' => $title, 'slug' => $slug, 'lang' => $lang, 'translation_group_id' => $group, 'summary' => $title,
        'content' => '<p>' . $title . '</p>', 'specs' => '{"Power":"100 W"}', 'status' => 1, 'created_at' => 1, 'updated_at' => 1]);
    if ($group === 0) db()->execute('UPDATE ' . DB_PREFIX . 'products SET translation_group_id = id WHERE id = ?', [$id]);
    metaModel()->set('product', $id, 'draft_note', 'Original ' . $lang);
    return $id;
};
$zh = $create('规格测试产品', 'spec-race-zh', 'zh-CN');
$en = $create('Spec race product', 'spec-race-en', 'en', $zh);
$ja = $create('仕様テスト製品', 'spec-race-ja', 'ja', $zh);
$solo = $create('旧草稿产品', 'spec-legacy-draft', 'zh-CN');
$check($zh < $en && $en < $ja, 'canonical row has the lowest id of the group');
$values = static fn (int $key): array => db()->fetchAll("SELECT d.code, v.lang, v.value_key, v.value_text, v.num_min, v.num_max, v.sort_order
    FROM {$prefix}product_spec_values v JOIN {$prefix}product_spec_defs d ON d.id = v.def_id WHERE v.product_key = ? ORDER BY d.code, v.lang, v.value_key", [$key]);
$state = static function (int $id) use ($db, $prefix, $values): string {
    $row = productModel()->find($id);
    return hash('sha256', json_encode([$row, productRouteModel()->pathFor('product', $id),
        $db->fetchAll("SELECT meta_key, meta_value FROM {$prefix}metas WHERE owner_type = 'product' AND owner_id = ? ORDER BY meta_key", [$id]),
        $db->fetchAll("SELECT id, target_type, snapshot FROM {$prefix}content_revisions WHERE target_id = ? AND target_type IN ('product_edit', 'product_edit_draft') ORDER BY id", [$id]),
        $values(ProductSpecValues::productKey($row))], JSON_THROW_ON_ERROR));
};
// One editor's request, as admin/product_edit.php posts it (spec[...] + __present_spec[...]).
$job = static function (int $id, string $mode, array $spec = [], array $change = [], ?array $map = null, ?string $route = null): array {
    $row = productModel()->find($id);
    $live = ProductEditDraft::live($row);
    $record = contentRevisionModel()->productEditDraft($id);
    $base = $record ? ProductEditDraft::snapshot($record) : $live;
    $post = ['product_live_version' => ProductEditDraft::fingerprint($live), 'product_draft_version' => (int) ($record['id'] ?? 0),
        'product_editing_draft' => $record ? 1 : 0, 'custom_url' => $route ?? $base['route'], 'publish_time' => $base['time']];
    if ($spec !== []) {
        $post['spec'] = array_filter($spec, static fn (mixed $v): bool => $v !== null);
        $post['__present_spec'] = array_fill_keys(array_keys($spec), '1');
    }
    if ($map !== null) {
        $post['spec_map'] = $map;
        $post['__present_spec_map'] = '1';
    }
    return ['id' => $id, 'mode' => $mode, 'fields' => array_replace($base['fields'], $change), 'ext' => $change['_ext'] ?? $base['ext'], 'post' => $post];
};
$save = static function (array $item): int {
    $_POST = $item['post'];
    unset($item['fields']['_ext']);
    return ProductEditDraft::save($item['id'], $item['fields'], $item['ext'], $item['mode'], $item['revision'] ?? 0);
};
$error = static function (callable $call): string {
    try {
        $call();
        return '';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
};
$runPhp = static function (string $action, array $payload): array {
    $stem = ROOT_PATH . '/storage/spec-' . bin2hex(random_bytes(5));
    file_put_contents($stem . '.job.json', json_encode($payload, JSON_THROW_ON_ERROR));
    $pipes = [];
    $proc = proc_open([PHP_BINARY, ROOT_PATH . '/tests/fixtures/product-drafts-mysql.php', $action, $stem . '.job.json'],
        [0 => ['pipe', 'r'], 1 => ['file', $stem . '.out.json', 'w'], 2 => ['file', $stem . '.err', 'w']], $pipes);
    fclose($pipes[0]);
    proc_close($proc);
    $out = json_decode((string) file_get_contents($stem . '.out.json'), true) ?: ['ok' => false, 'error' => (string) @file_get_contents($stem . '.err')];
    foreach (glob($stem . '*') ?: [] as $file) @unlink($file);
    return $out;
};
// Parent holds the lock on $lockId; workers must be observed in InnoDB LOCK WAIT before it is released.
$race = static function (array $jobs, int|array $lockIds, ?Closure $change = null) use ($db, $check): array {
    $lockIds = (array) $lockIds;
    sort($lockIds);
    $db->beginTransaction();
    foreach ($lockIds as $lockId) $db->lockRow('products', $lockId);
    if ($change) $change();
    $running = [];
    try {
        foreach ($jobs as $item) {
            $stem = ROOT_PATH . '/storage/spec-worker-' . bin2hex(random_bytes(5));
            $item['ready'] = $stem . '.ready.json';
            file_put_contents($stem . '.job.json', json_encode($item, JSON_THROW_ON_ERROR));
            $pipes = [];
            $proc = proc_open([PHP_BINARY, ROOT_PATH . '/tests/fixtures/product-drafts-mysql.php', 'worker', $stem . '.job.json'],
                [0 => ['pipe', 'r'], 1 => ['file', $stem . '.out.json', 'w'], 2 => ['file', $stem . '.err', 'w']], $pipes);
            if (!is_resource($proc)) throw new RuntimeException('Worker startup failed');
            fclose($pipes[0]);
            $running[] = ['proc' => $proc, 'stem' => $stem, 'ready' => $item['ready']];
        }
        $waiting = false;
        $deadline = microtime(true) + 8;
        do {
            $connections = [];
            foreach ($running as $worker) {
                $signal = is_file($worker['ready']) ? json_decode((string) file_get_contents($worker['ready']), true) : null;
                if (isset($signal['connection'])) $connections[] = (int) $signal['connection'];
            }
            if (count($connections) === count($jobs)) {
                $places = implode(',', array_fill(0, count($connections), '?'));
                $waiting = (int) $db->fetchColumn("SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT' AND trx_mysql_thread_id IN ({$places})", $connections) === count($jobs);
            }
            if (!$waiting) usleep(20000);
        } while (!$waiting && microtime(true) < $deadline);
        $check($waiting, count($jobs) . ' language versions observed waiting for the held row lock #' . implode(', #', $lockIds));
        $db->commit();
        $out = [];
        foreach ($running as $worker) {
            $deadline = microtime(true) + 15;
            while (proc_get_status($worker['proc'])['running'] && microtime(true) < $deadline) usleep(10000);
            if (proc_get_status($worker['proc'])['running']) throw new RuntimeException('Worker deadline exceeded');
            proc_close($worker['proc']);
            $out[] = json_decode((string) file_get_contents($worker['stem'] . '.out.json'), true, 512, JSON_THROW_ON_ERROR);
            foreach (glob($worker['stem'] . '*') ?: [] as $file) @unlink($file);
        }
        return $out;
    } finally {
        if ($db->getPdo()->inTransaction()) $db->rollback();
        foreach ($running as $worker) if (is_resource($worker['proc'])) { proc_terminate($worker['proc']); proc_close($worker['proc']); }
    }
};
$entry = static fn (string $def, string $lang = '', string $key = '', string $text = '', ?string $num = null): array
    => ProductSpecValues::entry($def, $lang, $key, $text, $num, $num);

// ── 1. Drafts and revisions saved before 2.3.4 (snapshots without specv/smap, 2.3.2 fingerprint formula) ──
$legacyFingerprint = static function (array $snapshot): string {
    $fields = array_map(static fn (mixed $value): string => (string) $value, $snapshot['fields']);
    ksort($fields);
    $ext = $snapshot['ext'];
    ksort($ext);
    return hash('sha256', json_encode([$fields, $snapshot['route'], $snapshot['time'], $ext], JSON_THROW_ON_ERROR));
};
$legacyLive = ProductEditDraft::live(productModel()->find($solo));
$legacySnapshot = array_diff_key($legacyLive, ['specv' => 1, 'smap' => 1]);
$check(ProductEditDraft::fingerprint($legacyLive) === $legacyFingerprint($legacySnapshot), 'a product without structured values keeps the 2.3.2 live fingerprint');
$legacyDraft = $legacySnapshot;
$legacyDraft['fields']['title'] = '旧草稿标题（2.3.2 保存）';
$legacyDraft['base'] = $legacyFingerprint($legacySnapshot);
$db->insert('content_revisions', ['target_type' => 'product_edit', 'target_id' => $solo, 'lang' => 'zh-CN',
    'snapshot' => json_encode($legacySnapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'summary' => 'legacy', 'admin_id' => 1, 'admin_name' => 'legacy', 'created_at' => 1]);
$legacyHistoryId = (int) $db->getPdo()->lastInsertId();
$db->insert('content_revisions', ['target_type' => 'product_edit_draft', 'target_id' => $solo, 'lang' => 'zh-CN',
    'snapshot' => json_encode($legacyDraft, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'summary' => 'legacy', 'admin_id' => 1, 'admin_name' => 'legacy', 'created_at' => 1]);
$check(ProductEditDraft::snapshot(contentRevisionModel()->productEditDraft($solo))['base'] === ProductEditDraft::fingerprint(ProductEditDraft::live(productModel()->find($solo))),
    'a working draft saved before 2.3.4 is still current after the upgrade');
$preview = $runPhp('spec-preview', ['id' => $solo, 'revision' => 0, 'siblings' => []]);
$check($preview['ok'] && !$preview['has_specv'] && $preview['self'] === [] && $preview['map'] === '', 'preview of a pre-2.3.4 draft falls back to the (empty) published values');
$save($job($solo, 'apply', ['length' => '12']));
$check(productModel()->find($solo)['title'] === '旧草稿标题（2.3.2 保存）' && contentRevisionModel()->productEditDraft($solo) === null, 'a pre-2.3.4 draft applies normally');
$check($values($solo) === [['code' => 'length', 'lang' => '', 'value_key' => '', 'value_text' => '', 'num_min' => '12.000000', 'num_max' => '12.000000', 'sort_order' => 0]],
    'values posted with the pre-2.3.4 draft are published with it');
$save($job($solo, 'restore') + ['revision' => $legacyHistoryId]);
$restored = ProductEditDraft::snapshot(contentRevisionModel()->productEditDraft($solo));
$check($restored['fields']['title'] === '旧草稿产品' && $restored['specv'] === [$entry('length', '', '', '', '12')],
    'restoring a pre-2.3.4 history entry keeps the current structured values (absent = not part of that version)');
$save($job($solo, 'apply'));
$check(productModel()->find($solo)['title'] === '旧草稿产品' && count($values($solo)) === 1, 'applying the restored pre-2.3.4 version leaves the values in place');

// ── 2. Draft → private preview → apply → restore on the canonical row ──
$save($job($zh, 'apply', ['material' => ['ss304'], 'length' => '25 mm', 'note' => '中文说明']));
$published = [$entry('length', '', '', '', '25'), $entry('material', '', 'ss304'), $entry('note', 'zh-CN', '', '中文说明')];
$check(ProductSpecValues::forProduct($zh, 'zh-CN') === $published, 'first apply publishes option, number and the Chinese text');
$check(ProductSpecValues::forProduct($zh, 'en') === array_slice($published, 0, 2), 'the English and Japanese rows share the neutral values, not the Chinese text');
$firstHistory = (int) contentRevisionModel()->listFor('product_edit', $zh)[0]['id'];
$save($job($zh, 'draft', ['material' => ['ss304', 'steel'], 'length' => '30'], [], ['Power' => 'length']));
$draftSpec = ProductEditDraft::snapshot(contentRevisionModel()->productEditDraft($zh))['specv'];
$check(ProductSpecValues::forProduct($zh, 'zh-CN') === $published, 'saving a draft leaves the published values untouched');
$preview = $runPhp('spec-preview', ['id' => $zh, 'revision' => 0, 'siblings' => [$en]]);
$check($preview['ok'] && $preview['self'] === $draftSpec && in_array(ProductSpecValues::entry('material', '', 'steel', '', null, null, 1), $preview['self'], true),
    'private preview of the draft shows the draft values for that product');
$check($preview['map'] === '{"Power":"length"}', 'private preview sees the draft legacy-row map through getMeta()');
$check(($preview['sibling'][0] ?? null) === array_slice($published, 0, 2), 'private preview of one product shows published values for its translations');
$check(metaModel()->get('product', $zh, ProductSpecValues::LEGACY_MAP_META) === null, 'the draft map is not published before apply');
$save($job($zh, 'apply'));
$check(ProductSpecValues::forProduct($zh, 'zh-CN') === ProductSpecValues::sort([$entry('length', '', '', '', '30'), $entry('material', '', 'ss304'),
    ProductSpecValues::entry('material', '', 'steel', '', null, null, 1), $entry('note', 'zh-CN', '', '中文说明')]), 'apply publishes the draft values');
$check(metaModel()->get('product', $zh, ProductSpecValues::LEGACY_MAP_META) === '{"Power":"length"}', 'apply publishes the legacy-row map');
$history = contentRevisionModel()->listFor('product_edit', $zh);
$previewHistory = $runPhp('spec-preview', ['id' => $zh, 'revision' => $firstHistory, 'siblings' => []]);
$check($previewHistory['ok'] && $previewHistory['has_specv'] && $previewHistory['self'] === [], 'preview of the first 2.3.4 history entry shows its (empty) values');
$save($job($zh, 'restore') + ['revision' => (int) $history[0]['id']]);
$check(ProductEditDraft::snapshot(contentRevisionModel()->productEditDraft($zh))['specv'] === $published, 'restore puts the matching earlier values into the working draft');
$check(in_array($entry('length', '', '', '', '30'), ProductSpecValues::forProduct($zh, 'zh-CN'), true), 'restore alone does not publish');
$save($job($zh, 'apply'));
$check(ProductSpecValues::forProduct($zh, 'zh-CN') === $published && metaModel()->get('product', $zh, ProductSpecValues::LEGACY_MAP_META) === null,
    'apply of the restored version brings back the earlier values and removes the map');

// ── 3. Two language versions of the same product ──
// 3a. Both apply a shared value at once: the canonical row serialises them; exactly one wins.
$results = $race([$job($en, 'apply', ['material' => ['brass']]), $job($ja, 'apply', ['length' => '40'])], $zh);
$won = array_values(array_filter($results, static fn (array $r): bool => $r['ok']));
$lost = array_values(array_filter($results, static fn (array $r): bool => !$r['ok']));
$check(count($won) === 1 && count($lost) === 1 && $lost[0]['error'] === 'prod_edit_draft_conflict',
    'concurrent applies from the English and Japanese rows: one winner, one conflict (' . json_encode(array_column($results, 'error')) . ')');
$now = ProductSpecValues::forProduct($zh, 'zh-CN');
$enWon = in_array($entry('material', '', 'brass'), $now, true);
$jaWon = in_array($entry('length', '', '', '', '40'), $now, true);
$check($enWon !== $jaWon, 'only the winner\'s shared value is published (no lost update, no mixed write)');
$check(in_array($entry('note', 'zh-CN', '', '中文说明'), $now, true), 'the Chinese text value is untouched by the other languages');
// 3b. The loser reloads and applies again on top of the winner.
$save($enWon ? $job($ja, 'apply', ['length' => '40']) : $job($en, 'apply', ['material' => ['brass']]));
$check(ProductSpecValues::forProduct($zh, 'en') === [$entry('length', '', '', '', '40'), $entry('material', '', 'brass')], 'after reloading, the second language applies on top of the first');
// 3c. A sibling's open draft becomes stale when another language applies a shared value.
$save($job($en, 'draft', ['note' => 'English draft note']));
$save($job($ja, 'apply', ['length' => '45']));
$staleEn = $job($en, 'apply');
$check($error(static fn () => $save($staleEn)) === 'prod_edit_draft_stale', 'the English draft is out of date after the Japanese apply (409 path)');
$check(ProductEditDraft::snapshot(contentRevisionModel()->productEditDraft($en))['specv'] !== [] && ProductSpecValues::forProduct($zh, 'en')[0]['min'] === '45',
    'the stale draft is kept, the published value is the Japanese one');
$openEn = $job($en, 'apply', ['length' => '50']);
$save($job($ja, 'apply', ['length' => '55']));
$check($error(static fn () => $save($openEn)) === 'prod_edit_draft_conflict', 'an editor tab opened before a sibling\'s apply gets a conflict, not an overwrite');
contentRevisionModel()->clearProductEditDraft($en);
// 3d. Per-language text: the English text is stored on its own row, the Chinese one stays.
$save($job($en, 'apply', ['note' => 'Food grade']));
$check(ProductSpecValues::forProduct($zh, 'en') === [$entry('length', '', '', '', '55'), $entry('material', '', 'brass'), $entry('note', 'en', '', 'Food grade')]
    && in_array($entry('note', 'zh-CN', '', '中文说明'), ProductSpecValues::forProduct($zh, 'zh-CN'), true), 'text values are per language within the shared key');
// 3e. Concurrent drafts on two language rows do not block or conflict with each other (5 rounds: adjacent rows used to
//     deadlock on the revision index; the victim is now retried).
for ($round = 1; $round <= 5; $round++) {
    $results = $race([$job($en, 'draft', ['length' => (string) (60 + $round)]), $job($ja, 'draft', ['length' => (string) (70 + $round)])], [$en, $ja]);
    $check(count(array_filter($results, static fn (array $r): bool => $r['ok'])) === 2,
        "round {$round}: two language drafts saved at once both succeed " . json_encode(array_column($results, 'error')));
    contentRevisionModel()->clearProductEditDraft($en);
    contentRevisionModel()->clearProductEditDraft($ja);
}

// ── 4. Forced failure while writing the values: product, route, metas, values, draft and history roll back together ──
$save($job($zh, 'draft', ['material' => ['steel'], 'length' => '70', 'note' => '失败前的说明'], ['title' => 'Atomic spec failure', '_ext' => ['draft_note' => 'Changed note']],
    ['Power' => 'length'], '/spec-mysql/' . $zh . '/'));
$before = $state($zh);
$siblings = [$state($en), $state($ja)];
foreach ([
    'insert' => "CREATE TRIGGER pd_reject_spec BEFORE INSERT ON {$prefix}product_spec_values FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'spec atomic failure'",
    'delete' => "CREATE TRIGGER pd_reject_spec BEFORE DELETE ON {$prefix}product_spec_values FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'spec atomic failure'",
    'map' => "CREATE TRIGGER pd_reject_spec BEFORE INSERT ON {$prefix}metas FOR EACH ROW BEGIN IF NEW.meta_key = 'spec_legacy_map' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'spec atomic failure'; END IF; END",
] as $stage => $trigger) {
    $db->execute($trigger);
    try {
        $message = $error(static fn () => $save($job($zh, 'apply')));
    } finally {
        $db->execute('DROP TRIGGER pd_reject_spec');
    }
    $check(str_contains($message, 'spec atomic failure'), "forced {$stage} failure is raised after the product row, route and ext metas were written");
    $check($state($zh) === $before, "forced {$stage} failure rolls back product, route, metas, values, draft and history");
    $check([$state($en), $state($ja)] === $siblings, "forced {$stage} failure leaves both translations unchanged");
}
$save($job($zh, 'apply'));
$check(productModel()->find($zh)['title'] === 'Atomic spec failure' && productRouteModel()->pathFor('product', $zh) === '/spec-mysql/' . $zh . '/'
    && metaModel()->get('product', $zh, 'draft_note') === 'Changed note' && in_array($entry('length', '', '', '', '70'), ProductSpecValues::forProduct($zh, 'zh-CN'), true),
    'the same apply succeeds once the failure is removed');

// ── 5. Validation inside the lock: a definition disabled after the draft was saved ──
$save($job($zh, 'draft', ['material' => ['brass']]));
$def = ProductSpecDefs::findByCode('material');
ProductSpecDefs::update($def['id'], ['code' => 'material', 'value_type' => 'option', 'labels' => $def['labels'], 'options' => $def['options'], 'status' => 0]);
$beforeDisabled = $state($zh);
$check($error(static fn () => $save($job($zh, 'apply'))) === 'spec_def_disabled' && $state($zh) === $beforeDisabled,
    'a change to a value of a disabled definition aborts the whole apply');
contentRevisionModel()->clearProductEditDraft($zh);
$save($job($zh, 'apply', [], ['summary' => 'Unrelated edit']));
$check(in_array($entry('material', '', 'steel'), ProductSpecValues::forProduct($zh, 'zh-CN'), true), 'an unrelated apply keeps the disabled definition\'s published value');
$check($error(static fn () => $save($job($en, 'draft', ['length' => '25 cm']))) === 'spec_unit_mismatch', 'a draft with another unit is refused, never converted');
$output['spec_values'] = $values($zh);
