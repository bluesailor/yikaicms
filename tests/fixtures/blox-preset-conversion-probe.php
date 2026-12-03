<?php
declare(strict_types=1);

// CLI-only probe: a page whose stored draft references a style preset that was already converted to a global class,
// opened while style presets are licensed but the Pro module is absent (the free-site case).
// The editor rewrites that reference into the class on boot (BloxPresetClasses::migrateSections);
// preview and save must accept that rewrite while still rejecting genuine protected-style changes.
// Uses the PHPUnit in-memory database; never loads site configuration or the real policy file.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$policyFile = tempnam(sys_get_temp_dir(), 'yk-policy-');
if (!$policyFile) {
    throw new RuntimeException('Cannot create probe policy');
}
file_put_contents($policyFile, '<?php return ' . var_export(['style_presets' => 'licensed'], true) . ';');
define('YIKAI_BLOX_FEATURE_POLICY_FILE', $policyFile);

require dirname(__DIR__) . '/bootstrap.php';
if (!function_exists('cacheClear')) {
    function cacheClear(): void {}
}
if (!function_exists('do_action')) {
    function do_action(string $hook, mixed ...$args): void {}
}
if (!function_exists('renderBlocksToHtml')) {
    function renderBlocksToHtml(string $json): string { return BlockRenderer::render($json); }
}
if (!function_exists('recordContentRevision')) {
    function recordContentRevision(string $type, int $id, string $lang, array $targets, string $summary): void {}
}

require_once ROOT_PATH . '/includes/builder/bootstrap.php';

const PROBE_CLASS = 'gc_aaaaaaaaaaaa';
const PROBE_OTHER_CLASS = 'gc_bbbbbbbbbbbb';
const PROBE_SNAPSHOT = ['color' => '#1f2937', 'background' => '#fef3c7', 'border_color' => '#f59e0b', 'radius' => 'md'];

$results = [];
$attempt = static function (string $name, callable $run) use (&$results): void {
    try {
        $run();
        $results[$name] = 'saved';
    } catch (Throwable $error) {
        $results[$name] = match ($error->getMessage()) {
            __('blox_save_conflict') => 'conflict',
            __('blox_protected_fields_changed') => 'protected',
            __('blox_global_style_license_required') => 'license',
            default => 'error:' . $error->getMessage(),
        };
    }
};
/** @param array<string,mixed> $card @param array<string,mixed> $heading */
$document = static fn(string $text, array $card, array $heading = []): string => json_encode([
    'schema' => 1, 'settings' => [], 'sections' => [[
        'id' => 's1', 'type' => 'section', 'settings' => [], 'columns' => [['id' => 'c1', 'elements' => [
            ['id' => 'e1', 'type' => 'heading', 'data' => ['text' => 'About', 'tag' => 'h2'] + $heading],
            ['id' => 'e2', 'type' => 'text', 'data' => ['html' => '<p>' . $text . '</p>'] + $card],
        ]]],
    ]],
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$preset = ['_global_style' => 's_card', '_global_style_snapshot' => PROBE_SNAPSHOT];
$card = static fn(string $json): array => BloxDocumentPipeline::decode($json)['sections'][0]['columns'][0]['elements'][1]['data'] ?? [];
/** The document exactly as the editor sends it after opening: converted presets, then an ordinary text edit. */
$editorPayload = static function (string $storedJson, string $text): string {
    $doc = BloxDocumentPipeline::decode($storedJson);
    $doc['sections'] = BloxPresetClasses::migrateSections($doc['sections']);
    $doc['sections'][0]['columns'][0]['elements'][1]['data']['html'] = '<p>' . $text . '</p>';
    return json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
};

try {
    $pdo = db()->getPdo();
    $pdo->exec('CREATE TABLE channels (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL, parent_id INTEGER NOT NULL DEFAULT 0, lang TEXT NOT NULL, name TEXT NOT NULL, slug TEXT NOT NULL DEFAULT \'\', description TEXT, content TEXT, updated_at INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE contents (id INTEGER PRIMARY KEY AUTOINCREMENT, channel_id INTEGER NOT NULL, lang TEXT NOT NULL DEFAULT \'en\', status INTEGER NOT NULL DEFAULT 1, deleted_at INTEGER, is_top INTEGER NOT NULL DEFAULT 0, publish_time INTEGER NOT NULL DEFAULT 0, content_type TEXT NOT NULL DEFAULT \'html\', content TEXT, blocks_data TEXT, updated_at INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE blox_page_drafts (id INTEGER PRIMARY KEY AUTOINCREMENT, page_id INTEGER NOT NULL UNIQUE, draft_data TEXT NOT NULL, published_data TEXT, admin_id INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0, published_at INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, "group" TEXT DEFAULT \'basic\', "key" TEXT UNIQUE, value TEXT, type TEXT DEFAULT \'text\', name TEXT DEFAULT \'\', tip TEXT DEFAULT \'\', options TEXT, sort_order INT DEFAULT 0)');

    // s_card and s_alt were converted while Pro was active; s_plain never was.
    $GLOBALS['_test_config'][BloxDesignSystem::SETTING_KEY] = json_encode(['tokens' => [], 'styles' => [
        ['id' => 's_card', 'name' => 'Card', 'background' => '#fef3c7', 'class_id' => PROBE_CLASS],
        ['id' => 's_alt', 'name' => 'Alt', 'background' => '#e0f2fe', 'class_id' => PROBE_OTHER_CLASS],
        ['id' => 's_plain', 'name' => 'Plain', 'background' => '#f3f4f6'],
    ]], JSON_THROW_ON_ERROR);
    $results['policy_denies_style_presets'] = !BloxFeaturePolicy::allows('style_presets');
    $results['preset_map'] = BloxPresetClasses::map();

    // A Chinese page with a published version and a separate stored draft, both carrying the protected preset.
    $pageId = (int) db()->insert('channels', ['type' => 'page', 'lang' => 'zh-CN', 'name' => '关于我们', 'content' => '']);
    $publishedJson = $document('已发布', $preset);
    db()->insert('contents', ['channel_id' => $pageId, 'lang' => 'zh-CN', 'content_type' => 'blocks', 'content' => '', 'blocks_data' => $publishedJson]);
    db()->insert('blox_page_drafts', ['page_id' => $pageId, 'draft_data' => $document('草稿', $preset)]);
    $state = PageBloxDocument::load($pageId);
    $results['baseline_has_preset'] = ($card($state['document_json'])['_global_style'] ?? null) === 's_card';
    $sectionsOf = static fn(string $json): array => BloxDocumentPipeline::decode($json)['sections'];

    // Canvas preview, first request after opening the editor (the reported error) and the unchanged stored draft.
    $attempt('preview_converted_on_open', static fn() => BloxDocumentPipeline::assertAuthoringAllowed(
        $sectionsOf($editorPayload($state['document_json'], '草稿')), $state['document_json']));
    $attempt('preview_stored_draft', static fn() => BloxDocumentPipeline::assertAuthoringAllowed(
        $sectionsOf($state['document_json']), $state['document_json']));

    // Genuine protected-style changes are still rejected, in preview and on save.
    $genuine = [
        'switch_to_unconverted_preset' => $document('草稿', ['_global_style' => 's_plain', '_global_style_snapshot' => PROBE_SNAPSHOT]),
        'switch_to_other_converted_preset' => $document('草稿', ['_global_style' => 's_alt', '_global_style_snapshot' => PROBE_SNAPSHOT]),
        'edit_preset_snapshot' => $document('草稿', ['_global_style' => 's_card', '_global_style_snapshot' => ['background' => '#000000'] + PROBE_SNAPSHOT]),
        'add_preset_to_another_element' => $document('草稿', $preset, ['_global_style' => 's_card']),
    ];
    foreach ($genuine as $name => $json) {
        $attempt('preview_' . $name, static fn() => BloxDocumentPipeline::assertAuthoringAllowed($sectionsOf($json), $state['document_json']));
        $attempt('save_' . $name, static fn() => PageBloxDocument::saveDraft($pageId, $json, $state['base_revision']));
    }
    $results['draft_unchanged_after_rejections'] = PageBloxDocument::load($pageId)['document_json'] === $state['document_json'];

    // Ordinary text edit saved from the opened editor: the conversion is kept, the published page is untouched.
    $attempt('save_converted_text_edit', static fn() => PageBloxDocument::saveDraft($pageId, $editorPayload($state['document_json'], '新草稿'), $state['base_revision']));
    $saved = PageBloxDocument::load($pageId);
    $results['saved_text'] = str_contains($saved['document_json'], '<p>新草稿</p>');
    $results['saved_card'] = $card($saved['document_json']);
    $results['published_unchanged'] = (string) db()->fetchColumn('SELECT blocks_data FROM contents WHERE channel_id = ?', [$pageId]) === $publishedJson;


    // Legacy drafts may repeat IDs before the browser assigns new ones.
    $legacy = BloxDocumentPipeline::decode($document('Old draft', []));
    $legacy['sections'][] = $legacy['sections'][0];
    $legacyJson = json_encode($legacy, JSON_THROW_ON_ERROR);
    $legacyPage = (int) db()->insert('channels', ['type' => 'page', 'lang' => 'zh-CN', 'name' => 'Legacy About', 'content' => '']);
    $legacyPublishedId = (int) db()->insert('contents', [
        'channel_id' => $legacyPage, 'lang' => 'zh-CN', 'content_type' => 'blocks', 'content' => '',
        'blocks_data' => $document('Old published body', []),
    ]);
    db()->insert('blox_page_drafts', ['page_id' => $legacyPage, 'draft_data' => $legacyJson]);
    $legacyState = PageBloxDocument::load($legacyPage);
    $updated = $legacy;
    $updated['sections'][1]['id'] = 's2';
    $updated['sections'][1]['columns'][0]['id'] = 'c2';
    $updated['sections'][1]['columns'][0]['elements'][0]['id'] = 'e3';
    $updated['sections'][1]['columns'][0]['elements'][1]['id'] = 'e4';
    $updated['sections'][1]['columns'][0]['elements'][1]['data']['html'] = '<p>Updated legacy copy</p>';
    $updatedJson = json_encode($updated, JSON_THROW_ON_ERROR);
    $attempt('legacy_preview', static fn() => BloxDocumentPipeline::assertAuthoringAllowed($updated['sections'], $legacyState['document_json']));
    $attempt('legacy_duplicate_submission', static fn() => BloxDocumentPipeline::assertAuthoringAllowed($legacy['sections'], $legacyState['document_json']));
    $ambiguous = $legacy;
    $ambiguous['sections'][0]['columns'][0]['elements'][1]['data'] += $preset;
    $ambiguousJson = json_encode($ambiguous, JSON_THROW_ON_ERROR);
    $attempt('legacy_protected_duplicate', static fn() => BloxDocumentPipeline::assertAuthoringAllowed($updated['sections'], $ambiguousJson));
    $attempt('legacy_save', static fn() => PageBloxDocument::saveDraft($legacyPage, $updatedJson, $legacyState['base_revision']));
    $newDraft = PageBloxDocument::load($legacyPage);
    $results['legacy_draft_kept_edit'] = str_contains($newDraft['document_json'], '<p>Updated legacy copy</p>');
    $results['legacy_saved_before_publish'] = !str_contains($newDraft['published_document_json'], 'Updated legacy copy');

    // Re-seed the original draft to exercise direct publication without a prior save repairing the IDs.
    db()->update('blox_page_drafts', ['draft_data' => $legacyJson], 'page_id = ?', [$legacyPage]);
    $attempt('legacy_publish', static fn() => PageBloxDocument::saveAndPublish($legacyPage, $updatedJson, $legacyState['base_revision']));
    $newPublished = contentModel()->find($legacyPublishedId);
    $results['legacy_published_html'] = str_contains((string) $newPublished['content'], '<p>Updated legacy copy</p>');

    // A section copied by an older editor keeps every ID, including a protected preset on the copy
    // and IDs two container levels deep. The editor renames the later copies with the server's rule.
    $nested = static fn(string $text): array => ['id' => 'k1', 'type' => 'container', 'data' => ['children' => [
        ['id' => 'k2', 'type' => 'container', 'data' => ['children' => [
            ['id' => 'k3', 'type' => 'text', 'data' => ['html' => '<p>' . $text . '</p>']],
        ]]],
    ]]];
    $copied = BloxDocumentPipeline::decode($document('Copied draft', []));
    $copied['sections'][0]['columns'][0]['elements'][] = $nested('Nested');
    $copy = $copied['sections'][0];
    $copy['columns'][0]['elements'][1]['data'] += $preset;
    $copied['sections'][] = $copy;
    $copiedPage = (int) db()->insert('channels', ['type' => 'page', 'lang' => 'zh-CN', 'name' => 'Copied About', 'content' => '']);
    db()->insert('contents', [
        'channel_id' => $copiedPage, 'lang' => 'zh-CN', 'content_type' => 'blocks', 'content' => '',
        'blocks_data' => $document('Copied published body', []),
    ]);
    db()->insert('blox_page_drafts', ['page_id' => $copiedPage, 'draft_data' => json_encode($copied, JSON_THROW_ON_ERROR)]);
    $copiedState = PageBloxDocument::load($copiedPage);
    // What the editor holds after opening: converted presets, then the shared deterministic renaming.
    $opened = BloxDocumentPipeline::decode($copiedState['document_json']);
    $opened['sections'] = BloxDocumentPipeline::deduplicateNodeIds(BloxPresetClasses::migrateSections($opened['sections']));
    $ids = [];
    array_walk_recursive($opened['sections'], static function (mixed $value, string|int $key) use (&$ids): void {
        if ($key === 'id') $ids[] = (string) $value;
    });
    $results['copied_ids'] = $ids;
    $copiedText = static fn(array $doc): array => $doc['sections'][1]['columns'][0]['elements'][1]['data'];
    $openedEdit = $opened;
    $openedEdit['sections'][1]['columns'][0]['elements'][2]['data']['children'][0]['data']['children'][0]['data']['html'] = '<p>Nested edit</p>';
    $openedChanged = $opened;
    $openedChanged['sections'][1]['columns'][0]['elements'][1]['data'] = ['html' => '<p>Copied draft</p>', '_global_style' => 's_plain', '_global_style_snapshot' => PROBE_SNAPSHOT];
    $attempt('copied_preview', static fn() => BloxDocumentPipeline::assertAuthoringAllowed($openedEdit['sections'], $copiedState['document_json']));
    $attempt('copied_protected_change', static fn() => BloxDocumentPipeline::assertAuthoringAllowed($openedChanged['sections'], $copiedState['document_json']));
    $attempt('copied_save', static fn() => PageBloxDocument::saveDraft(
        $copiedPage, json_encode($openedEdit, JSON_THROW_ON_ERROR), $copiedState['base_revision']));
    $copiedSaved = BloxDocumentPipeline::decode(PageBloxDocument::load($copiedPage)['document_json']);
    $results['copied_saved_edit'] = str_contains(json_encode($copiedSaved, JSON_THROW_ON_ERROR), 'Nested edit');
    $results['copied_saved_class'] = ($copiedText($copiedSaved)['_classes'] ?? null) === [PROBE_CLASS]
        && !isset($copiedText($copiedSaved)['_global_style']);

    echo json_encode($results, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} finally {
    unlink($policyFile);
}
