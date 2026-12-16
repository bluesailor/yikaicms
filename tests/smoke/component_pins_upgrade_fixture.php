<?php

declare(strict_types=1);

/**
 * Component pins across a real package upgrade (test-only; used by package_upgrade.php --fixture).
 *
 *   seed   <site root> <base url>   runs on the installed N-1 package: one component master published three
 *                                   times, a second revision row for v2 (what two administrators publishing at
 *                                   once could leave behind before publishing was serialised), no revision row
 *                                   for the live version (a master that arrived without history), and four pages:
 *                                   pinned to v1 with its own button text, pinned to v2, following the latest
 *                                   version with its own button text, pinned to the live version.
 *                                   Records what visitors get for each page.
 *   check  <site root> <base url>   visitors still get exactly the recorded markup (run after the files are
 *                                   replaced, before migrations).
 *   verify <site root> <base url>   after migrations: one revision per version, the same markup; then publishes
 *                                   v4 (label renamed, props reordered) and v5 (a prop removed) with the
 *                                   upgraded code and checks which pages change.
 *
 * Refuses anything but the disposable site package_upgrade.php creates on 127.0.0.1.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$action = (string) ($argv[1] ?? '');
$root = realpath((string) ($argv[2] ?? ''));
$base = rtrim((string) ($argv[3] ?? ''), '/');
if (!in_array($action, ['seed', 'check', 'verify'], true) || $root === false
    || !str_contains(str_replace('\\', '/', $root), '/yikaicms-nminus1-')
    || parse_url($base, PHP_URL_HOST) !== '127.0.0.1') {
    fwrite(STDERR, "usage: php component_pins_upgrade_fixture.php seed|check|verify <disposable site root> <http://127.0.0.1:port>\n");
    exit(2);
}
define('ROOT_PATH', $root);
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/models/autoload.php';
require ROOT_PATH . '/includes/hooks.php';
require ROOT_PATH . '/includes/HtmlCache.php';
require ROOT_PATH . '/includes/builder/bootstrap.php';
if (parse_url((string) SITE_URL, PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Disposable upgrade site required');
}

$statePath = ROOT_PATH . '/storage/component-pins-upgrade.json';
$failures = 0;
$check = static function (bool $ok, string $label, mixed $detail = null) use (&$failures): void {
    if (!$ok) {
        $failures++;
    }
    echo '    ' . ($ok ? 'OK  ' : 'FAIL') . ' ' . $label
        . (!$ok && $detail !== null ? ' ' . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '') . "\n";
};

/** @param list<array<string,mixed>> $props */
$master = static fn (string $title, array $props): string => json_encode([
    'schema' => 1,
    'settings' => ['component' => ['props' => $props]],
    'sections' => [[
        'id' => 'pu-s', 'type' => 'section', 'settings' => [],
        'columns' => [['id' => 'pu-c', 'elements' => [[
            'id' => 'pu-root', 'type' => 'container', 'data' => ['children' => [
                ['id' => 'pu-title', 'type' => 'heading', 'data' => ['text' => $title, 'level' => 'h3']],
                ['id' => 'pu-button', 'type' => 'button', 'data' => ['text' => 'Learn more', 'url' => '/contact.html']],
            ]],
        ]]]],
    ]],
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$titleProp = static fn (string $title, string $label = 'Title'): array
    => ['key' => 'title', 'type' => 'text', 'label' => $label, 'default' => $title, 'targets' => [['node' => 'pu-title', 'field' => 'text']]];
$ctaProp = static fn (string $label = 'Button'): array
    => ['key' => 'cta', 'type' => 'text', 'label' => $label, 'default' => 'Learn more', 'targets' => [['node' => 'pu-button', 'field' => 'text']]];

$flush = static function (): void {
    cacheClear();
    HtmlCache::invalidate();
    BloxComponents::resetForTests();
};
/** What an anonymous visitor gets for the component on one page. */
$visit = static function (string $url, string $uuid) use ($base): string {
    $handle = curl_init($base . $url);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => true]);
    $html = curl_exec($handle);
    $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    if (!is_string($html) || $code !== 200) {
        throw new RuntimeException("GET {$url} returned HTTP {$code}");
    }
    $start = strpos($html, '<div data-yk-component="' . $uuid . '"');
    $end = $start === false ? false : strpos($html, '</section>', $start);
    if ($start === false || $end === false) {
        throw new RuntimeException("GET {$url}: component markup not found");
    }
    return substr($html, $start, $end - $start);
};
$publish = static function (int $template, string $json, ?string $ack = null): void {
    $processed = BloxComponents::processMaster($json, 'tpl' . $template);
    bloxTemplateModel()->updateDraft($template, $processed['json'], BloxTemplateImporter::deriveRequirements($processed['sections']));
    $ack === null ? bloxTemplateModel()->publishDraft($template) : bloxTemplateModel()->publishDraft($template, $ack);
};
$revisions = static fn (string $uuid): array => array_map(
    static fn (array $row): array => [(int) $row['version'], hash('sha256', (string) $row['snapshot'])],
    db()->fetchAll('SELECT version, snapshot FROM ' . DB_PREFIX . 'blox_component_revisions WHERE component_uuid = ? ORDER BY version, id', [$uuid])
);

if ($action === 'seed') {
    if (is_file($statePath)) {
        throw new RuntimeException('Already seeded');
    }
    $model = bloxTemplateModel();
    $first = BloxComponents::processMaster($master('Pins v1', [$titleProp('Pins v1'), $ctaProp()]), 'tpl0');
    $template = $model->createDraft('component', 'Upgrade pins card', $first['json']);
    $model->publishDraft($template);
    $uuid = (string) (json_decode((string) ($model->find($template)['metadata'] ?? ''), true)['component']['uuid'] ?? '');
    $publish($template, $master('Pins v2', [$titleProp('Pins v2'), $ctaProp()]));
    $v2 = (string) $model->find($template)['published_data'];
    $publish($template, $master('Pins v3', [$titleProp('Pins v3'), $ctaProp()]));

    // Two administrators published v2 at the same moment: a second v2 row with the other writer's content.
    // Pinned pages read the newest row of a version.
    $table = DB_PREFIX . 'blox_component_revisions';
    $second = str_replace('Pins v2', 'Pins v2 second writer', $v2);
    db()->insert('blox_component_revisions', ['component_uuid' => $uuid, 'version' => 2, 'snapshot' => $second, 'admin_id' => 2, 'created_at' => time()]);
    // The live version has no revision row (a master that arrived without its history).
    db()->execute("DELETE FROM {$table} WHERE component_uuid = ? AND version = 3", [$uuid]);

    $pages = [];
    foreach ([
        'pinned_v1' => ['pin' => 1, 'props' => ['cta' => 'P1 button']],
        'pinned_v2' => ['pin' => 2],
        'following' => ['props' => ['cta' => 'P3 button']],
        'pinned_live' => ['pin' => 3],
    ] as $name => $data) {
        $now = time();
        $page = (int) channelModel()->create([
            'name' => 'Upgrade pins ' . $name, 'slug' => 'upgrade-pins-' . str_replace('_', '-', $name),
            'type' => 'page', 'lang' => 'zh-CN', 'status' => 1, 'parent_id' => 0,
            'content' => '', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $json = json_encode(['schema' => 1, 'sections' => [[
            'id' => 'pp-s-' . $page, 'settings' => ['padding' => 'lg'],
            'columns' => [['id' => 'pp-c-' . $page, 'elements' => [
                ['id' => 'pp-i-' . $page, 'type' => 'component', 'data' => ['component' => $uuid] + $data],
            ]]],
        ]]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        BloxFeaturePolicy::asTrustedWrite(static function () use ($page, $json): void {
            PageBloxDocument::saveAndPublish($page, $json);
        });
        $pages[$name] = ['id' => $page, 'url' => channelUrl(channelModel()->find($page) ?? [])];
    }
    $flush();
    foreach ($pages as $name => $page) {
        $pages[$name]['markup'] = $visit($page['url'], $uuid);
    }
    $check(str_contains($pages['pinned_v1']['markup'], 'Pins v1') && str_contains($pages['pinned_v1']['markup'], 'P1 button'), 'page pinned to v1 shows v1 with its own button text');
    $check(str_contains($pages['pinned_v2']['markup'], 'Pins v2 second writer'), 'page pinned to the doubled v2 shows the newest v2 row');
    $check(str_contains($pages['following']['markup'], 'Pins v3') && str_contains($pages['following']['markup'], 'P3 button'), 'following page shows the live v3 with its own button text');
    $check(str_contains($pages['pinned_live']['markup'], 'Pins v3'), 'page pinned to the live version shows v3');
    $rows = $revisions($uuid);
    $check(array_column($rows, 0) === [1, 2, 2], 'revision rows before the upgrade: v1, v2, v2 (none for the live v3)', array_column($rows, 0));
    file_put_contents($statePath, json_encode([
        'cms_version' => CMS_VERSION, 'template' => $template, 'uuid' => $uuid, 'pages' => $pages, 'revisions' => $rows,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    echo '    seeded on v' . CMS_VERSION . ": component {$uuid}, pages " . implode(', ', array_map(static fn (array $p): string => '#' . $p['id'], $pages)) . "\n";
    exit($failures === 0 ? 0 : 1);
}

$state = json_decode((string) file_get_contents($statePath), true, 32, JSON_THROW_ON_ERROR);
$uuid = (string) $state['uuid'];
$template = (int) $state['template'];
$unchanged = static function (array $names, string $when) use ($state, $visit, $uuid, $check): void {
    foreach ($names as $name) {
        $markup = $visit($state['pages'][$name]['url'], $uuid);
        $check($markup === $state['pages'][$name]['markup'], "{$name}: visitor markup identical to before the upgrade ({$when})", [
            'before' => hash('sha256', $state['pages'][$name]['markup']), 'now' => hash('sha256', $markup),
        ]);
    }
};
$flush();
$check(version_compare(CMS_VERSION, (string) $state['cms_version'], '>'), 'running upgraded code: v' . CMS_VERSION . ' (seeded on v' . $state['cms_version'] . ')');

if ($action === 'check') {
    $unchanged(array_keys($state['pages']), 'files replaced, migrations not run yet');
    exit($failures === 0 ? 0 : 1);
}

// ── verify: after migrations ──────────────────────────────────────────────
$table = DB_PREFIX . 'blox_component_revisions';
$uniqueKey = db()->isSqlite()
    ? db()->fetchAll("SELECT name FROM sqlite_master WHERE type = 'index' AND name = ?", ['uk_blox_component_rev_' . $table])
    : db()->fetchAll("SHOW INDEX FROM `{$table}` WHERE Key_name = 'uk_blox_component_rev'");
$check($uniqueKey !== [], 'unique key on component + version exists after migration');
$rows = $revisions($uuid);
$check(array_column($rows, 0) === [1, 2], 'one revision row per version after migration', array_column($rows, 0));
$check(($rows[1][1] ?? '') === ($state['revisions'][2][1] ?? '-'), 'the v2 row that survived is the newest one (the one pinned pages were reading)');
$unchanged(array_keys($state['pages']), 'after migrations');

// v4: rename a label, reorder the props, change the title. Nothing filled in on instances is at risk.
$v4 = $master('Pins v4', [$ctaProp('Button text'), $titleProp('Pins v4', 'Heading')]);
$processed = BloxComponents::processMaster($v4, 'tpl' . $template);
bloxTemplateModel()->updateDraft($template, $processed['json'], BloxTemplateImporter::deriveRequirements($processed['sections']));
BloxComponents::resetForTests();
$summary = BloxComponentPublishImpact::summary((array) bloxTemplateModel()->findForExport($template));
$check($summary['totals'] === ['documents' => 4, 'following' => 1, 'pinned' => 3], 'publish impact before v4: 4 pages, 1 following, 3 pinned', $summary['totals']);
$check($summary['overrides'] === [] && $summary['ack'] === '', 'renaming a label and reordering props puts no filled-in value at risk', $summary['overrides']);
bloxTemplateModel()->publishDraft($template);
$flush();
$check(BloxComponents::find($uuid)['version'] === 4, 'v4 published by the upgraded code');
$check(array_column($revisions($uuid), 0) === [1, 2, 3, 4], 'the replaced live v3 got its revision row before v4 took over', array_column($revisions($uuid), 0));
$unchanged(['pinned_v1', 'pinned_v2', 'pinned_live'], 'after publishing v4');
$following = $visit($state['pages']['following']['url'], $uuid);
$check(str_contains($following, 'Pins v4') && str_contains($following, 'P3 button'), 'following page moved to v4 and kept its own button text');

// v5: remove the button-text prop. Only the following page's value is at risk; pinned pages keep their version.
$v5 = $master('Pins v5', [$titleProp('Pins v5', 'Heading')]);
$refused = null;
try {
    $publish($template, $v5);
} catch (BloxComponentOverrideRisk $e) {
    $refused = $e->summary;
}
$flush();
$check($refused !== null && BloxComponents::find($uuid)['version'] === 4, 'publishing v5 without acknowledgement is refused and nothing is written');
$check(($refused['overrides'] ?? null) === [['key' => 'cta', 'label' => 'Button text', 'change' => 'removed', 'instances' => 1, 'documents' => 1]],
    'the refusal names the removed prop and counts only the following page (the page pinned to v1 also filled it in)', $refused['overrides'] ?? null);
$publish($template, $v5, (string) ($refused['ack'] ?? ''));
$flush();
$check(BloxComponents::find($uuid)['version'] === 5, 'v5 published once the current list is acknowledged');
$unchanged(['pinned_v1', 'pinned_v2', 'pinned_live'], 'after publishing v5');
$following = $visit($state['pages']['following']['url'], $uuid);
$check(str_contains($following, 'Pins v5') && !str_contains($following, 'P3 button') && str_contains($following, 'Learn more'),
    'following page moved to v5; its removed button text no longer applies');
$check(BloxComponents::missingPins() === ['instances' => 0, 'documents' => 0], 'no instance is pinned to a version that no longer exists', BloxComponents::missingPins());

exit($failures === 0 ? 0 : 1);
