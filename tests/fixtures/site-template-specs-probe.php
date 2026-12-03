<?php
/**
 * Whole-site template round trip for structured product specs (2.3.4, core_data.product_specs).
 * SQLite temp file by default; SITE_TEMPLATE_MYSQL=1 uses a uniquely named database on SITE_TEMPLATE_DB_HOST/PORT
 * (an owned, disposable instance — see tests/fixtures/site-template-probe.php for the same convention).
 * Prints one JSON line {passed, checks:[...]}; exit 1 on the first failed check.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('ROOT_PATH', dirname(__DIR__, 2));
$mysql = getenv('SITE_TEMPLATE_MYSQL') === '1';
define('DB_DRIVER', $mysql ? 'mysql' : 'sqlite');
$databasePath = $mysql ? '' : sys_get_temp_dir() . '/yk-specprobe-' . bin2hex(random_bytes(6)) . '.sqlite';
define('DB_PATH', $databasePath);
if ($mysql) {
    define('DB_HOST', getenv('SITE_TEMPLATE_DB_HOST') ?: '127.0.0.1');
    define('DB_PORT', getenv('SITE_TEMPLATE_DB_PORT') ?: '3306');
    define('DB_USER', getenv('SITE_TEMPLATE_DB_USER') ?: 'root');
    define('DB_PASS', getenv('SITE_TEMPLATE_DB_PASS') ?: '');
    define('DB_NAME', 'yk_specprobe_' . bin2hex(random_bytes(6)));
}
define('DB_PREFIX', 'yikai_');
define('DB_CHARSET', 'utf8mb4');
define('DEBUG', true);
function config(string $key, mixed $default = ''): mixed { return settingModel()->get($key, $default); }
function configOverrides(): array { return []; }
function __(string $key, array $params = []): string { return $key; }
require ROOT_PATH . '/config/version.php';
require ROOT_PATH . '/config/database.php';
require ROOT_PATH . '/includes/models/autoload.php';
require ROOT_PATH . '/includes/SiteTemplateService.php';
require ROOT_PATH . '/includes/SiteTemplateOfflineValidator.php';
$server = null;
if ($mysql) {
    $server = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $server->exec('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
}
$root = sys_get_temp_dir() . '/yikai-spec-site-' . bin2hex(random_bytes(8));
mkdir($root . '/themes/sample/layouts', 0700, true);
mkdir($root . '/uploads', 0700, true);
mkdir($root . '/plugins', 0700, true);
$checks = [];
function check(bool $ok, string $message): void
{
    $GLOBALS['checks'][] = $message;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function rejects(callable $action, string $code, string $message): void
{
    try { $action(); } catch (RuntimeException $e) { check($e->getMessage() === $code, $message . ' (' . $code . ', got ' . $e->getMessage() . ')'); return; }
    check(false, $message . ' (no rejection)');
}
/** Comparable dump of both spec tables: definitions by code, values by product key + code. */
function specDump(): array
{
    $defs = [];
    $codes = [];
    foreach (db()->fetchAll('SELECT * FROM ' . DB_PREFIX . 'product_spec_defs ORDER BY code') as $row) {
        $codes[(int) $row['id']] = $row['code'];
        $defs[] = [$row['code'], $row['value_type'], $row['unit'], json_decode((string) $row['labels'], true), json_decode((string) ($row['options'] ?? 'null'), true),
            $row['group_code'], (int) $row['filterable'], (int) $row['card'], $row['translate_rule'], (int) $row['sort_order'], (int) $row['status']];
    }
    $values = [];
    foreach (db()->fetchAll('SELECT * FROM ' . DB_PREFIX . 'product_spec_values') as $row) {
        $values[] = [(int) $row['product_key'], $codes[(int) $row['def_id']] ?? '?', $row['lang'], $row['value_key'], $row['value_text'],
            $row['num_min'] === null ? null : ProductSpecValues::canonicalNumber($row['num_min']),
            $row['num_max'] === null ? null : ProductSpecValues::canonicalNumber($row['num_max']), (int) $row['sort_order']];
    }
    sort($values);
    return ['defs' => $defs, 'values' => $values];
}
function legacyMaps(): array
{
    return array_column(db()->fetchAll('SELECT owner_id, meta_value FROM ' . DB_PREFIX . "metas WHERE owner_type = 'product' AND meta_key = 'spec_legacy_map' ORDER BY owner_id"), 'meta_value', 'owner_id');
}
/** Rewrites the package with a changed manifest (the archive's file digests stay valid). */
function variant(string $source, string $target, callable $change): string
{
    $package = SiteTemplateArchive::read($source);
    $manifest = $change($package['manifest']);
    unset($manifest['files']);
    SiteTemplateArchive::write($target, $manifest, $package['files']);
    return $target;
}
function resealed(array $manifest): array
{
    $manifest['core_data']['product_specs']['schema']['sha256'] = SiteTemplateProductSpecs::checksum($manifest['core_data']['product_specs']['payload']);
    return $manifest;
}
$trigger = static function (bool $create): void {
    $table = DB_PREFIX . 'product_spec_values';
    if (!$create) { db()->execute('DROP TRIGGER IF EXISTS yk_spec_import_fail'); return; }
    db()->execute(DB_DRIVER === 'mysql'
        ? "CREATE TRIGGER yk_spec_import_fail BEFORE INSERT ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'spec import failure'"
        : "CREATE TRIGGER yk_spec_import_fail BEFORE INSERT ON {$table} BEGIN SELECT RAISE(ABORT, 'spec import failure'); END");
};
$import = static function (SiteTemplateService $service, string $zip, bool $replace, string $name): void {
    $plan = $service->prepare($zip, 1, $replace);
    do { $staged = $service->stage($plan['token'], 1); } while (!$staged['complete']);
    $service->apply($plan['token'], 1, ['site_name' => $name], true);
    settingModel()->clearCache();
};

$out = ['driver' => DB_DRIVER, 'passed' => false];
try {
    if ($mysql) $out['server'] = (string) db()->fetchColumn('SELECT VERSION()');
    db()->getPdo()->exec((string) file_get_contents(ROOT_PATH . '/install/sql/' . ($mysql ? 'mysql' : 'sqlite') . '.sql'));
    foreach (SiteTemplateData::TABLES as $table) db()->execute('DELETE FROM ' . DB_PREFIX . $table);
    db()->execute('DELETE FROM ' . DB_PREFIX . 'settings');
    settingModel()->clearCache();
    settingModel()->saveBatch(['current_theme' => 'sample', 'site_name' => 'Spec source', 'site_url' => 'https://source.test',
        'site_lang' => 'zh-CN', 'enabled_languages' => '["zh-CN","en","ja"]']);
    file_put_contents($root . '/themes/sample/theme.json', '{"name":"Sample","version":"1.0.0"}');
    file_put_contents($root . '/themes/sample/layouts/header.php', '<?php declare(strict_types=1); ?>Header');
    file_put_contents($root . '/themes/sample/layouts/footer.php', '<?php declare(strict_types=1); ?>Footer');

    // ── Multilingual catalog: pump 11 (zh) / 12 (en) / 13 (ja) share group 11; valve 21 has no translations;
    //    draft 31 is not exported, so its values must stay out of the package ──
    db()->insert('product_categories', ['id' => 1, 'name' => '泵', 'slug' => 'pumps', 'lang' => 'zh-CN', 'translation_group_id' => 1, 'status' => 1]);
    db()->insert('product_categories', ['id' => 2, 'name' => 'Pumps', 'slug' => 'pumps-en', 'lang' => 'en', 'translation_group_id' => 1, 'status' => 1]);
    $product = static function (int $id, string $lang, int $group, int $category, string $title, string $specs, int $status = 1): void {
        db()->insert('products', ['id' => $id, 'lang' => $lang, 'translation_group_id' => $group, 'category_id' => $category, 'title' => $title,
            'slug' => 'p-' . $id, 'summary' => $title, 'content' => '<p>' . $title . '</p>', 'specs' => $specs, 'status' => $status, 'created_at' => 1, 'updated_at' => 1]);
    };
    $product(11, 'zh-CN', 11, 1, '离心泵', '{"材质":"304 不锈钢","长度":"25 mm","Size [mm]":"100×60"}');
    $product(12, 'en', 11, 2, 'Centrifugal pump', '[{"name":"Material","value":"SS304"}]');
    $product(13, 'ja', 11, 1, '遠心ポンプ', '[{"key":"材質","value":"SUS304"}]');
    $product(21, 'zh-CN', 0, 1, '球阀', '{"压力":"PN16"}');
    $product(31, 'zh-CN', 0, 1, '草稿产品', '', 0);
    db()->insert('metas', ['owner_type' => 'product', 'owner_id' => 11, 'meta_key' => 'spec_legacy_map', 'meta_value' => '{"Size [mm]":"length","材质":"material"}', 'created_at' => 1, 'updated_at' => 1]);
    db()->insert('metas', ['owner_type' => 'product', 'owner_id' => 12, 'meta_key' => 'spec_legacy_map', 'meta_value' => '{"Material":"material"}', 'created_at' => 1, 'updated_at' => 1]);
    ProductSpecDefs::create(['code' => 'material', 'value_type' => 'option', 'labels' => ['zh-CN' => '材质', 'en' => 'Material', 'ja' => '材質'], 'filterable' => 1, 'card' => 1,
        'options' => [['code' => 'ss304', 'labels' => ['zh-CN' => '304 不锈钢', 'en' => 'Stainless 304']], ['code' => 'steel', 'labels' => ['zh-CN' => '碳钢']]], 'sort_order' => 1]);
    ProductSpecDefs::create(['code' => 'length', 'value_type' => 'number', 'unit' => 'mm', 'labels' => ['zh-CN' => '长度', 'en' => 'Length'], 'filterable' => 1, 'sort_order' => 2]);
    ProductSpecDefs::create(['code' => 'temp_range', 'value_type' => 'range', 'unit' => '℃', 'labels' => ['zh-CN' => '工作温度'], 'group_code' => 'thermal', 'sort_order' => 3]);
    ProductSpecDefs::create(['code' => 'sealed', 'value_type' => 'bool', 'labels' => ['zh-CN' => '密封'], 'sort_order' => 4]);
    ProductSpecDefs::create(['code' => 'note', 'value_type' => 'text', 'labels' => ['zh-CN' => '备注', 'en' => 'Note'], 'sort_order' => 5]);
    ProductSpecDefs::create(['code' => 'legacy_grade', 'value_type' => 'text', 'labels' => ['zh-CN' => '旧等级'], 'status' => 0, 'translate_rule' => 'keep', 'sort_order' => 6]);
    $e = static fn (string $def, string $lang = '', string $key = '', string $text = '', ?string $min = null, ?string $max = null, int $sort = 0): array
        => ProductSpecValues::entry($def, $lang, $key, $text, $min, $max, $sort);
    $neutral = [$e('material', '', 'ss304'), $e('material', '', 'steel', '', null, null, 1), $e('length', '', '', '', '25.5', '25.5'),
        $e('temp_range', '', '', '', '-20', '80'), $e('sealed', '', '1')];
    ProductSpecValues::replace(11, 'zh-CN', array_merge($neutral, [$e('note', 'zh-CN', '', '食品级'), $e('legacy_grade', 'zh-CN', '', 'A2')]));
    ProductSpecValues::replace(11, 'en', array_merge($neutral, [$e('note', 'en', '', 'Food grade')]));
    ProductSpecValues::replace(11, 'ja', array_merge($neutral, [$e('note', 'ja', '', '食品用')]));
    ProductSpecValues::replace(21, 'zh-CN', [$e('material', '', 'steel'), $e('length', '', '', '', '100', '100')]);
    ProductSpecValues::replace(31, 'zh-CN', [$e('material', '', 'ss304')]);
    $source = specDump();
    $sourceMaps = legacyMaps();
    $exportable = array_values(array_filter($source['values'], static fn (array $v): bool => $v[0] !== 31));
    check(count($source['defs']) === 6 && count($source['values']) === 12 && count($exportable) === 11, 'source catalog: 6 definitions, 12 values (11 on published products; shared values stored once per group)');

    // ── Export ──
    $service = new SiteTemplateService($root);
    $zip = $root . '/v3.zip';
    $service->export($zip);
    $package = SiteTemplateArchive::read($zip);
    $manifest = $package['manifest'];
    $block = $manifest['core_data']['product_specs'] ?? null;
    check($manifest['version'] === 3 && array_keys($manifest['core_data']) === ['product_specs'], 'site with definitions exports manifest version 3 with core_data.product_specs');
    check(is_array($block) && $block['contract'] === 'yikaicms.product-specs' && $block['schema']['version'] === 1
        && hash_equals($block['schema']['sha256'], SiteTemplateProductSpecs::checksum($block['payload'])), 'versioned contract with canonical payload checksum');
    check(count($block['payload']['definitions']) === 6 && count($block['payload']['values']) === 11
        && !in_array(31, array_column($block['payload']['values'], 'product_key'), true), 'all definitions exported; values only for exported products (draft 31 left out)');
    check(array_filter($block['payload']['definitions'], static fn (array $d): bool => array_intersect(['id', 'created_at', 'updated_at'], array_keys($d)) !== []) === []
        && array_column($block['payload']['definitions'], 'code') === ['material', 'length', 'temp_range', 'sealed', 'note', 'legacy_grade'],
        'definitions carry no id or timestamps; they are identified by code, in definition order');
    check(!isset($manifest['data']['tables']['product_spec_defs']) && array_keys($manifest['data']['tables']) === SiteTemplateData::TABLES, 'spec tables stay outside the portable table contract');
    $exportedMaps = array_column(array_filter($manifest['data']['tables']['metas'], static fn (array $m): bool => $m['meta_key'] === 'spec_legacy_map'), 'meta_value', 'owner_id');
    check($exportedMaps == $sourceMaps, 'legacy-row maps travel in metas');
    check(json_decode(json_encode($block['payload']), true) !== null && SiteTemplateProductSpecs::checksum(json_decode(json_encode($block['payload']), true)) === $block['schema']['sha256'],
        'checksum is stable across a JSON round trip');

    // Same site without definitions: the package keeps the pre-2.3.4 format (version 1, no core_data)
    $backup = SiteTemplateProductSpecs::backup();
    db()->execute('DELETE FROM ' . DB_PREFIX . 'product_spec_values');
    db()->execute('DELETE FROM ' . DB_PREFIX . 'product_spec_defs');
    ProductSpecDefs::forget();
    $plainZip = $root . '/plain.zip';
    $service->export($plainZip);
    $plain = SiteTemplateArchive::read($plainZip)['manifest'];
    check($plain['version'] === 1 && !array_key_exists('core_data', $plain)
        && array_keys($plain) === ['format', 'version', 'cms', 'plugins', 'plugin_data', 'schema', 'theme', 'created_at', 'data', 'files'],
        'site without definitions exports the unchanged version-1 format');
    SiteTemplateProductSpecs::restoreBackup($backup);
    check(specDump() == $source, 'source spec tables restored after the plain export');

    // A package as v2.3.2 writes it: same catalog, no core_data, version 1
    $v232Zip = variant($zip, $root . '/v232.zip', static function (array $m): array { unset($m['core_data']); $m['version'] = 1; return $m; });

    // ── Rejections, all before any write ──
    $bad = $root . '/bad.zip';
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        $m['core_data']['product_specs']['payload']['values'][0]['sort_order'] = 7; return $m; })), 'st_invalid', 'payload changed without updating the checksum');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        $m['core_data']['product_specs']['schema']['sha256'] = str_repeat('0', 64); return $m; })), 'st_invalid', 'wrong checksum');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        $m['core_data']['product_specs']['schema']['version'] = 2; return $m; })), 'st_schema', 'unsupported (newer) contract version');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        $m['core_data']['product_specs']['contract'] = 'other.contract'; return $m; })), 'st_invalid', 'unknown contract name');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        $m['core_data']['future_section'] = ['contract' => 'x']; return $m; })), 'st_schema', 'unknown core_data section from a newer CMS');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        unset($m['core_data']); return $m; })), 'st_invalid', 'version 3 without core_data');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        $m['version'] = 1; return $m; })), 'st_invalid', 'core_data in a version-1 manifest');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        $m['core_data']['product_specs']['payload']['values'][0]['product_key'] = 999; return resealed($m); })), 'st_invalid', 'value on a product that is not in the package');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        $m['core_data']['product_specs']['payload']['values'][0]['product_key'] = 12; return resealed($m); })), 'st_invalid', 'value keyed on a translation row instead of the canonical key');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        $m['core_data']['product_specs']['payload']['values'][0]['def'] = 'missing_def'; return resealed($m); })), 'st_invalid', 'value of an undefined parameter');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        foreach ($m['core_data']['product_specs']['payload']['values'] as &$v) if ($v['def'] === 'material') { $v['value_key'] = 'brass'; break; }
        return resealed($m); })), 'st_invalid', 'option code that the definition does not have');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        foreach ($m['core_data']['product_specs']['payload']['values'] as &$v) if ($v['def'] === 'note') { $v['lang'] = 'fr'; break; }
        return resealed($m); })), 'st_invalid', 'text value in a language the product group does not have');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        $m['core_data']['product_specs']['payload']['definitions'][1]['code'] = 'material'; return resealed($m); })), 'st_invalid', 'duplicate definition code');
    rejects(static fn () => SiteTemplateArchive::read(variant($zip, $bad, static function (array $m): array {
        foreach ($m['core_data']['product_specs']['payload']['values'] as &$v) if ($v['def'] === 'length') { $v['num_min'] = '1e9'; $v['num_max'] = '1e9'; break; }
        return resealed($m); })), 'st_invalid', 'malformed number');
    $offline = SiteTemplateOfflineValidator::inspect($zip);
    check(is_array($offline), 'offline (release / market) validator accepts the version-3 package');
    try { SiteTemplateOfflineValidator::inspect(variant($zip, $bad, static function (array $m): array { $m['core_data']['product_specs']['schema']['sha256'] = str_repeat('0', 64); return $m; })); $offlineRejected = false; }
    catch (RuntimeException) { $offlineRejected = true; }
    check($offlineRejected, 'offline validator rejects a bad checksum');

    // ── Fresh install → import ──
    foreach (SiteTemplateData::TABLES as $table) db()->execute('DELETE FROM ' . DB_PREFIX . $table);
    db()->execute('DELETE FROM ' . DB_PREFIX . 'product_spec_values');
    db()->execute('DELETE FROM ' . DB_PREFIX . 'product_spec_defs');
    ProductSpecDefs::forget();
    settingModel()->saveBatch(['current_theme' => 'default', 'site_name' => 'Fresh', 'site_url' => 'https://target.test']);
    $service->markFreshInstall();
    $freshPrint = SiteTemplateData::fingerprint();
    $freshSpecs = specDump();
    rejects(static fn () => $service->prepare(variant($zip, $bad, static function (array $m): array {
        $m['core_data']['product_specs']['schema']['sha256'] = str_repeat('0', 64); return $m; }), 1), 'st_invalid', 'import preview refuses a bad checksum');
    check(SiteTemplateData::fingerprint() === $freshPrint && specDump() == $freshSpecs, 'refused import wrote nothing');
    $import($service, $zip, false, 'Spec target');
    $imported = specDump();
    check($imported['defs'] == $source['defs'], 'definitions identical after export → fresh install → import (codes, types, units, labels, options, flags, order, status)');
    check($imported['values'] == $exportable, 'values identical: shared option/number/range/bool and per-language text');
    check(legacyMaps() == $sourceMaps, 'legacy-row maps identical');
    check(count(ProductSpecValues::forProduct(11, 'en')) === 6 && in_array(ProductSpecValues::entry('note', 'en', '', 'Food grade'), ProductSpecValues::forProduct(11, 'en'), true)
        && !in_array(ProductSpecValues::entry('note', 'zh-CN', '', '食品级'), ProductSpecValues::forProduct(11, 'en'), true), 'English row sees the shared values and only its own text');
    check((int) db()->fetchColumn('SELECT status FROM ' . DB_PREFIX . "product_spec_defs WHERE code = 'legacy_grade'") === 0, 'disabled definition stays disabled');
    $afterImport = SiteTemplateData::fingerprint();

    // ── Injected failure while writing spec values: catalog and spec data roll back together ──
    db()->update('products', ['title' => 'Edited before re-import'], 'id = ?', [21]);
    $beforeFailure = SiteTemplateData::fingerprint();
    $specsBeforeFailure = specDump();
    $trigger(true);
    try {
        $plan = $service->prepare($zip, 1, true);
        do { $staged = $service->stage($plan['token'], 1); } while (!$staged['complete']);
        $failure = '';
        try { $service->apply($plan['token'], 1, ['site_name' => 'Should roll back'], true); } catch (Throwable $error) { $failure = $error->getMessage(); }
    } finally {
        $trigger(false);
    }
    settingModel()->clearCache();
    check(str_contains($failure, 'spec import failure'), 'forced failure raised inside the import transaction');
    check(SiteTemplateData::fingerprint() === $beforeFailure && (string) db()->fetchColumn('SELECT title FROM ' . DB_PREFIX . 'products WHERE id = 21') === 'Edited before re-import',
        'catalog (products, metas, settings…) rolled back');
    check(specDump() == $specsBeforeFailure, 'spec definitions and values rolled back with it');
    db()->update('products', ['title' => '球阀'], 'id = ?', [21]);
    check(SiteTemplateData::fingerprint() === $afterImport, 'state equals the first import again');

    // ── Replace import of a v2.3.2 package clears the structured specs of the replaced catalog ──
    $import($service, $v232Zip, true, 'Replaced by 2.3.2 package');
    check((string) settingModel()->get('site_name') === 'Replaced by 2.3.2 package', 'v2.3.2-format package still imports (replace)');
    check((int) db()->fetchColumn('SELECT COUNT(*) FROM ' . DB_PREFIX . 'product_spec_defs') === 0
        && (int) db()->fetchColumn('SELECT COUNT(*) FROM ' . DB_PREFIX . 'product_spec_values') === 0, 'replace import cleared definitions and values of the replaced catalog');
    check((int) db()->fetchColumn('SELECT COUNT(*) FROM ' . DB_PREFIX . 'products') === 4, 'catalog from the package is in place');
    $service->restore();
    settingModel()->clearCache();
    check(SiteTemplateData::fingerprint() === $afterImport && specDump() == $imported, 'undo restores the catalog together with its spec definitions and values');

    // ── Importing the version-3 package over the existing site again ──
    $import($service, $zip, true, 'Spec target again');
    check(specDump() == $imported, 're-import over an existing site yields the same spec tables');
    $out['passed'] = true;
} catch (Throwable $error) {
    $out['error'] = $error->getMessage() . ' @' . basename($error->getFile()) . ':' . $error->getLine();
} finally {
    $out['checks'] = $checks;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($root);
    if ($server !== null && preg_match('/^yk_specprobe_[a-f0-9]{12}$/D', DB_NAME)) $server->exec('DROP DATABASE `' . DB_NAME . '`');
    if (!$mysql && is_file($databasePath)) {
        $instance = new ReflectionProperty(Database::class, 'instance');
        $instance->setValue(null, null);
        gc_collect_cycles();
        @unlink($databasePath);
    }
}
echo json_encode($out, JSON_UNESCAPED_UNICODE) . "\n";
exit($out['passed'] ? 0 : 1);
