<?php
/**
 * 结构化产品参数（2.3.4）：迁移、安装 SQL 一致、定义校验与「有值后锁定」、值的解析 / 规范化 / 发布前复核 / 替换。
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use ProductSpecDefs;
use ProductSpecError;
use ProductSpecValues;
use Yikai\Tests\TestCase;

final class ProductSpecsTest extends TestCase
{
    private const MIGRATION = ROOT_PATH . '/migrations/20261201_product_spec_tables.php';

    public static function setUpBeforeClass(): void
    {
        require_once ROOT_PATH . '/includes/hooks.php';
        require_once ROOT_PATH . '/includes/ProductSpecs.php';
        require_once ROOT_PATH . '/includes/ProductEditDraft.php';
    }

    public function testDraftFingerprintIsUnchangedForProductsWithoutStructuredValues(): void
    {
        $legacy = ['fields' => ['title' => 'Pump', 'price' => 12.5, 'status' => 1], 'route' => '/pump/', 'time' => '', 'ext' => ['b' => '2', 'a' => '1']];
        $fields = array_map('strval', $legacy['fields']);
        ksort($fields);
        $ext = $legacy['ext'];
        ksort($ext);
        $v232 = hash('sha256', json_encode([$fields, $legacy['route'], $legacy['time'], $ext], JSON_THROW_ON_ERROR));
        self::assertSame($v232, \ProductEditDraft::fingerprint($legacy), 'snapshot saved before 2.3.4');
        self::assertSame($v232, \ProductEditDraft::fingerprint($legacy + ['specv' => [], 'smap' => []]), '2.3.4 snapshot without structured data');

        $a = $legacy + ['specv' => [ProductSpecValues::entry('material', '', 'ss304'), ['def' => 'length', 'min' => '25.000', 'max' => 25.0]], 'smap' => []];
        $b = $legacy + ['specv' => [ProductSpecValues::entry('length', '', '', '', '25', '25'), ProductSpecValues::entry('material', '', 'ss304')], 'smap' => []];
        self::assertNotSame($v232, \ProductEditDraft::fingerprint($a));
        self::assertSame(\ProductEditDraft::fingerprint($a), \ProductEditDraft::fingerprint($b), 'entry order and number spelling do not matter');
        self::assertNotSame(\ProductEditDraft::fingerprint($b), \ProductEditDraft::fingerprint(array_replace($b, ['smap' => ['Power' => 'length']])), 'the legacy map counts');

        self::assertSame(['product_meta' => $legacy['ext']], \ProductEditDraft::previewContext($legacy), 'pre-2.3.4 version: preview reads published values');
        $context = \ProductEditDraft::previewContext(array_replace($b, ['smap' => ['Power' => 'length']]));
        self::assertSame(ProductSpecValues::canonicalList($b['specv']), $context['product_specv']);
        self::assertSame('{"Power":"length"}', $context['product_meta'][ProductSpecValues::LEGACY_MAP_META]);
        self::assertSame('', \ProductEditDraft::previewContext($b)['product_meta'][ProductSpecValues::LEGACY_MAP_META], 'empty map hides the published one');
    }

    public function testLegacyMapValidation(): void
    {
        ProductSpecDefs::create($this->material());
        self::assertSame(['Material' => 'material', '材质' => 'material'], ProductSpecValues::normalizeMap([' 材质 ' => 'material', 'Material' => 'material', 'Colour' => '']));
        $this->expectSpecError('spec_unknown_definition', static fn () => ProductSpecValues::normalizeMap(['Colour' => 'colour']));
        $this->expectSpecError('spec_legacy_name_invalid', static fn () => ProductSpecValues::normalizeMap([str_repeat('x', 201) => 'material']));
        self::assertSame(['a' => 'material'], ProductSpecValues::legacyMap('{"a":"material","b":"Bad Code","c":5}'), 'stored map: invalid entries ignored');
        self::assertSame([], ProductSpecValues::legacyMap('{broken'));
    }

    public function testPostedMapAcceptsJsonForNamesWithBrackets(): void
    {
        $saved = $_POST;
        try {
            $_POST = ['__present_spec' => ['material' => '1'], 'spec' => ['material' => ['ss304']], '__present_spec_map' => '1',
                'spec_map' => '{"Size [mm]":"length","材质":"material"}'];
            $input = ProductSpecValues::postedInput();
            self::assertSame(['Size [mm]' => 'length', '材质' => 'material'], $input['map']);
            self::assertSame(['material' => ['ss304']], $input['values']);
            $_POST = ['spec_map' => '{"a":"length"}'];
            self::assertNull(ProductSpecValues::postedInput()['map'], 'map is replaced only when the panel says it was rendered');
            $_POST = ['__present_spec_map' => '1', 'spec_map' => ''];
            self::assertSame([], ProductSpecValues::postedInput()['map'], 'empty map = unmap everything');
            $_POST = ['__present_spec_map' => '1', 'spec_map' => '{broken'];
            $this->expectSpecError('spec_legacy_name_invalid', static fn () => ProductSpecValues::postedInput());
        } finally {
            $_POST = $saved;
        }
    }

    public function testListUsageAndStatusToggleKeepValues(): void
    {
        $this->defineAll();
        $material = ProductSpecDefs::findByCode('material');
        $length = ProductSpecDefs::findByCode('length');
        ProductSpecValues::replace(10, 'zh-CN', [ProductSpecValues::entry('material', '', 'ss304'), ProductSpecValues::entry('length', '', '', '', '5', '5')]);
        ProductSpecValues::replace(20, 'zh-CN', [ProductSpecValues::entry('material', '', 'steel')]);
        self::assertSame([$material['id'] => 2, $length['id'] => 1], ProductSpecDefs::usageCounts());
        $before = db()->fetchAll('SELECT * FROM product_spec_values ORDER BY id');
        ProductSpecDefs::setStatus($material['id'], false);
        self::assertSame(0, ProductSpecDefs::find($material['id'])['status']);
        self::assertSame($before, db()->fetchAll('SELECT * FROM product_spec_values ORDER BY id'), 'disabling keeps every value');
        ProductSpecDefs::setStatus($material['id'], true);
        self::assertSame(1, ProductSpecDefs::find($material['id'])['status']);
        $this->expectSpecError('spec_def_missing', static fn () => ProductSpecDefs::setStatus(999, true));
    }

    public function testErrorDisplayNamesTheParameter(): void
    {
        ProductSpecDefs::create($this->material());
        self::assertSame('pspec_named_error [message=spec_option_unknown] [name=Material]', (new ProductSpecError('spec_option_unknown', 'material'))->display('en'));
        self::assertSame('pspec_named_error [message=spec_unknown_definition] [name=gone]', (new ProductSpecError('spec_unknown_definition', 'gone'))->display('en'));
        self::assertSame('spec_def_limit', (new ProductSpecError('spec_def_limit'))->display('en'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['_test_config']['site_lang'] = 'zh-CN';
        $migration = require self::MIGRATION;
        $migration['php']();
        ProductSpecDefs::forget();
    }

    protected function tearDown(): void
    {
        ProductSpecDefs::forget();
        unset($GLOBALS['_test_config']['site_lang']);
        parent::tearDown();
    }

    public function testMigrationIsRerunnableAndRecognised(): void
    {
        $migration = require self::MIGRATION;
        self::assertTrue($migration['check']());
        self::assertSame('created: none', $migration['php'](), 'second run must not recreate anything');
        $indexes = static fn (string $table): array => array_column(db()->fetchAll("PRAGMA index_list(\"{$table}\")"), 'unique', 'name');
        self::assertSame(['idx_spec_status_sort_product_spec_defs' => 0, 'uk_spec_code_product_spec_defs' => 1], self::sorted($indexes('product_spec_defs')));
        self::assertSame(['idx_spec_filter_product_spec_values' => 0, 'idx_spec_num_product_spec_values' => 0, 'uk_spec_value_product_spec_values' => 1],
            self::sorted($indexes('product_spec_values')));
    }

    public function testMigrationResumesWhenOnlyTheFirstTableWasCreated(): void
    {
        db()->getPdo()->exec('DROP TABLE product_spec_values');
        $migration = require self::MIGRATION;
        self::assertFalse($migration['check']());
        self::assertSame('created: product_spec_values', $migration['php']());
        self::assertTrue($migration['check']());
    }

    public function testFreshInstallSchemaEqualsMigratedSchema(): void
    {
        $migrated = $this->schema();
        $this->resetDatabase();
        $sql = (string) file_get_contents(ROOT_PATH . '/install/sql/sqlite.sql');
        foreach (['product_spec_defs', 'product_spec_values'] as $table) {
            preg_match_all('/^(?:CREATE TABLE "yikai_' . $table . '" \(.*?\n\);|CREATE (?:UNIQUE )?INDEX "[^"]+" ON "yikai_' . $table . '" .*?;)$/ms', $sql, $m);
            self::assertNotEmpty($m[0], $table . ' missing from sqlite.sql');
            foreach ($m[0] as $statement) {
                db()->getPdo()->exec(str_replace('yikai_', '', $statement));
            }
        }
        self::assertSame($migrated, $this->schema());

        $mysql = (string) file_get_contents(ROOT_PATH . '/install/sql/mysql.sql');
        foreach (['product_spec_defs', 'product_spec_values'] as $table) {
            preg_match('/CREATE TABLE `yikai_' . $table . '` \((.*?)\n\) ENGINE/s', $mysql, $m);
            preg_match_all('/^\s+`([a-z_]+)`\s/m', $m[1] ?? '', $columns);
            self::assertSame(array_keys($migrated[$table]['columns']), $columns[1], $table . ': mysql.sql columns differ from SQLite');
        }
        $source = (string) file_get_contents(self::MIGRATION);
        foreach (['uk_spec_code', 'idx_spec_status_sort', 'uk_spec_value', 'idx_spec_filter', 'idx_spec_num'] as $index) {
            self::assertStringContainsString('`' . $index . '`', $mysql);
            self::assertStringContainsString('`' . $index . '`', $source);
        }
    }

    public function testPortableTemplateContractDoesNotIncludeTheNewTables(): void
    {
        $contract = require ROOT_PATH . '/config/site-template-schema.php';
        self::assertArrayNotHasKey('product_spec_defs', $contract['tables'] ?? $contract);
        self::assertArrayNotHasKey('product_spec_values', $contract['tables'] ?? $contract);
        self::assertStringNotContainsString('product_spec', (string) file_get_contents(ROOT_PATH . '/includes/SiteTemplateData.php'));
    }

    public function testDefinitionValidation(): void
    {
        $id = ProductSpecDefs::create($this->material());
        $def = ProductSpecDefs::find($id);
        self::assertSame(['en' => 'Material', 'ja' => '材質', 'zh-CN' => '材质'], $def['labels']);
        self::assertSame(['steel', 'ss304'], ProductSpecDefs::optionCodes($def), 'options ordered by sort');
        self::assertSame('Material', ProductSpecDefs::label($def, 'en'));
        self::assertSame('材质', ProductSpecDefs::label($def, 'fr'), 'falls back to the default site language');
        self::assertSame('Stainless 304', ProductSpecDefs::optionLabel($def, 'ss304', 'en'));

        $bad = [
            'spec_def_code_invalid' => ['code' => 'Material'],
            'spec_def_code_taken' => ['code' => 'material'],
            'spec_def_type_invalid' => ['code' => 'x_1', 'value_type' => 'list'],
            'spec_def_options_invalid' => ['code' => 'x_2', 'options' => []],
            'spec_def_option_code_invalid' => ['code' => 'x_3', 'options' => [['code' => 'A B']]],
            'spec_def_option_duplicate' => ['code' => 'x_4', 'options' => [['code' => 'a'], ['code' => 'a']]],
            'spec_def_label_invalid' => ['code' => 'x_5', 'labels' => ['english' => 'Material']],
            'spec_def_filterable_invalid' => ['code' => 'x_6', 'value_type' => 'text', 'options' => null, 'filterable' => 1],
            'spec_def_unit_invalid' => ['code' => 'x_7', 'value_type' => 'number', 'options' => null, 'unit' => '5mm'],
            'spec_def_translate_rule_invalid' => ['code' => 'x_8', 'translate_rule' => 'always'],
        ];
        foreach ($bad as $key => $override) {
            try {
                ProductSpecDefs::create(array_replace($this->material(), $override));
                self::fail($key . ' expected');
            } catch (ProductSpecError $e) {
                self::assertSame($key, $e->getMessage());
            }
        }
        $long = array_replace($this->material(), ['code' => 'x_9', 'labels' => ['en' => str_repeat('a', 101)]]);
        $this->expectSpecError('spec_def_label_invalid', static fn () => ProductSpecDefs::create($long));
    }

    public function testDefinitionLocksOnceValuesExist(): void
    {
        $id = ProductSpecDefs::create($this->material());
        ProductSpecDefs::update($id, array_replace($this->material(), ['code' => 'material_grade']));
        self::assertSame('material_grade', ProductSpecDefs::find($id)['code'], 'unused code can still change');
        ProductSpecDefs::update($id, $this->material());
        ProductSpecValues::replace(7, 'zh-CN', [ProductSpecValues::entry('material', '', 'ss304')]);

        $this->expectSpecError('spec_def_code_locked', fn () => ProductSpecDefs::update($id, array_replace($this->material(), ['code' => 'grade'])));
        $this->expectSpecError('spec_def_type_locked', fn () => ProductSpecDefs::update($id, array_replace($this->material(), ['value_type' => 'text', 'options' => null, 'filterable' => 0])));
        $this->expectSpecError('spec_def_option_in_use', fn () => ProductSpecDefs::update($id, array_replace($this->material(), ['options' => [['code' => 'steel']]])));
        $this->expectSpecError('spec_def_in_use', static fn () => ProductSpecDefs::delete($id));

        $before = db()->fetchAll('SELECT * FROM product_spec_values');
        ProductSpecDefs::update($id, array_replace($this->material(), [
            'labels' => ['en' => 'Body material'], 'options' => [['code' => 'ss304', 'labels' => ['en' => 'SUS304']]],
            'filterable' => 0, 'card' => 1, 'sort_order' => 9, 'status' => 0,
        ]));
        self::assertSame($before, db()->fetchAll('SELECT * FROM product_spec_values'), 'label, unused option, flags and status never touch values');
        self::assertSame(1, ProductSpecDefs::usage($id));
        self::assertSame(['ss304' => 1], ProductSpecDefs::optionUsage($id));

        db()->execute('DELETE FROM product_spec_values');
        ProductSpecDefs::delete($id);
        self::assertNull(ProductSpecDefs::find($id));
    }

    public function testNumberParsingNeverConvertsUnits(): void
    {
        $ok = ['25' => '25', ' 25 mm' => '25', '25mm' => '25', '+5' => '5', '-0' => '0', '-020.500' => '-20.5', '0.000001' => '0.000001',
            '123456789012.123' => '123456789012.123'];
        foreach ($ok as $raw => $expected) {
            self::assertSame($expected, ProductSpecValues::parseNumber((string) $raw, 'mm'), (string) $raw);
        }
        $bad = ['25 cm' => 'spec_unit_mismatch', '25kg' => 'spec_unit_mismatch', '1,5' => 'spec_number_invalid', 'abc' => 'spec_number_invalid',
            '1.1234567' => 'spec_number_invalid', '.5' => 'spec_number_invalid', '1e3' => 'spec_number_invalid',
            '123456789012.123456' => 'spec_number_invalid', '' => 'spec_number_invalid'];
        foreach ($bad as $raw => $key) {
            $this->expectSpecError($key, static fn () => ProductSpecValues::parseNumber((string) $raw, 'mm'));
        }
        self::assertSame('25', ProductSpecValues::canonicalNumber('25.000000'), 'MySQL decimal');
        self::assertSame('25', ProductSpecValues::canonicalNumber(25.0), 'SQLite REAL');
        self::assertSame('0.1', ProductSpecValues::canonicalNumber(0.1));
        self::assertSame('-20.5', ProductSpecValues::canonicalNumber(-20.5));
    }

    public function testParsingEachValueType(): void
    {
        $this->defineAll();
        $defs = ProductSpecDefs::byCode();
        self::assertSame([ProductSpecValues::entry('material', '', 'ss304', '', null, null, 0), ProductSpecValues::entry('material', '', 'steel', '', null, null, 1)],
            ProductSpecValues::parse($defs['material'], ['ss304', 'steel', 'ss304', ''], 'en'));
        self::assertSame([], ProductSpecValues::parse($defs['material'], '', 'en'));
        $this->expectSpecError('spec_option_unknown', static fn () => ProductSpecValues::parse($defs['material'], 'Stainless 304', 'en'));
        self::assertSame([ProductSpecValues::entry('length', '', '', '', '25', '25')], ProductSpecValues::parse($defs['length'], '25.0 mm', 'en'));
        self::assertSame([ProductSpecValues::entry('temp', '', '', '', '-20', '80')], ProductSpecValues::parse($defs['temp'], ['min' => '-20', 'max' => '80 ℃'], 'en'));
        $this->expectSpecError('spec_range_invalid', static fn () => ProductSpecValues::parse($defs['temp'], ['min' => '80', 'max' => '-20'], 'en'));
        $this->expectSpecError('spec_range_invalid', static fn () => ProductSpecValues::parse($defs['temp'], ['min' => '80', 'max' => ''], 'en'));
        $this->expectSpecError('spec_range_invalid', static fn () => ProductSpecValues::parse($defs['temp'], '80', 'en'));
        self::assertSame([ProductSpecValues::entry('sealed', '', '0')], ProductSpecValues::parse($defs['sealed'], '0', 'en'));
        $this->expectSpecError('spec_bool_invalid', static fn () => ProductSpecValues::parse($defs['sealed'], 'yes', 'en'));
        self::assertSame([ProductSpecValues::entry('note', 'en', '', 'Food grade')], ProductSpecValues::parse($defs['note'], "  Food\x01 grade ", 'en'));
        $this->expectSpecError('spec_text_too_long', static fn () => ProductSpecValues::parse($defs['note'], str_repeat('长', 501), 'en'));
    }

    public function testMergeInputOnlyTouchesPresentParametersAndThisLanguagesText(): void
    {
        $this->defineAll();
        $current = ProductSpecValues::sort([
            ProductSpecValues::entry('length', '', '', '', '10', '10'),
            ProductSpecValues::entry('material', '', 'steel'),
            ProductSpecValues::entry('note', 'en', '', 'English note'),
            ProductSpecValues::entry('note', 'ja', '', '日本語'),
        ]);
        $next = ProductSpecValues::mergeInput($current, ['material' => ['ss304'], 'note' => 'New note'], ['material' => '1', 'note' => '1', 'sealed' => '1'], 'en');
        self::assertSame(ProductSpecValues::sort([
            ProductSpecValues::entry('length', '', '', '', '10', '10'),
            ProductSpecValues::entry('material', '', 'ss304'),
            ProductSpecValues::entry('note', 'en', '', 'New note'),
            ProductSpecValues::entry('note', 'ja', '', '日本語'),
        ]), $next, 'length untouched (not present), sealed absent = cleared, ja text kept');
        $this->expectSpecError('spec_unknown_definition', static fn () => ProductSpecValues::mergeInput([], [], ['nope' => '1'], 'en'));
    }

    public function testReplaceSharesNeutralValuesAndKeepsTextPerLanguage(): void
    {
        $this->defineAll();
        $zh = ['id' => 10, 'translation_group_id' => 10, 'lang' => 'zh-CN'];
        $en = ['id' => 11, 'translation_group_id' => 10, 'lang' => 'en'];
        $solo = ['id' => 12, 'translation_group_id' => 0, 'lang' => 'zh-CN'];
        self::assertSame(10, ProductSpecValues::productKey($en));
        self::assertSame(12, ProductSpecValues::productKey($solo));

        $zhSet = ProductSpecValues::sort([ProductSpecValues::entry('material', '', 'ss304'), ProductSpecValues::entry('length', '', '', '', '25.5', '25.5'),
            ProductSpecValues::entry('temp', '', '', '', '-20', '80'), ProductSpecValues::entry('note', 'zh-CN', '', '食品级')]);
        self::assertTrue(ProductSpecValues::replace(10, 'zh-CN', ProductSpecValues::validate($zhSet, [], 'zh-CN')));
        self::assertFalse(ProductSpecValues::replace(10, 'zh-CN', $zhSet), 'unchanged set is not rewritten');
        self::assertSame($zhSet, ProductSpecValues::forProduct(10, 'zh-CN'));

        $shared = array_values(array_filter($zhSet, static fn (array $e): bool => $e['lang'] === ''));
        self::assertSame($shared, ProductSpecValues::forProduct(10, 'en'), 'English row sees the shared values, no Chinese text, D3: no copied text');

        $enSet = ProductSpecValues::mergeInput(ProductSpecValues::forProduct(10, 'en'), ['length' => '30', 'note' => 'Food grade'], ['length' => '1', 'note' => '1'], 'en');
        ProductSpecValues::replace(ProductSpecValues::productKey($en), 'en', ProductSpecValues::validate($enSet, ProductSpecValues::forProduct(10, 'en'), 'en'));
        $zhNow = ProductSpecValues::forProduct(10, 'zh-CN');
        self::assertContains(ProductSpecValues::entry('length', '', '', '', '30', '30'), $zhNow, 'neutral change from the English row is shared');
        self::assertContains(ProductSpecValues::entry('note', 'zh-CN', '', '食品级'), $zhNow, 'Chinese text untouched by the English apply');
        self::assertSame(5, (int) db()->fetchColumn('SELECT COUNT(*) FROM product_spec_values'));
        self::assertSame([], ProductSpecValues::forProduct(12, 'zh-CN'));

        $this->expectException(\PDOException::class);   // 唯一键：同一选项不会写两次
        db()->insert('product_spec_values', ['product_key' => 10, 'def_id' => ProductSpecDefs::findByCode('material')['id'], 'lang' => '', 'value_key' => 'ss304']);
    }

    public function testValidateAgainstCurrentDefinitions(): void
    {
        $this->defineAll();
        $live = [ProductSpecValues::entry('material', '', 'steel'), ProductSpecValues::entry('sealed', '', '1')];
        $sealed = ProductSpecDefs::findByCode('sealed');
        ProductSpecDefs::update($sealed['id'], ['code' => 'sealed', 'value_type' => 'bool', 'labels' => ['en' => 'Sealed'], 'status' => 0]);
        self::assertSame(ProductSpecValues::sort($live), ProductSpecValues::validate($live, $live, 'en'), 'a disabled definition keeps its published value');
        $this->expectSpecError('spec_def_disabled', static fn () => ProductSpecValues::validate([ProductSpecValues::entry('sealed', '', '0')], $live, 'en'));
        $this->expectSpecError('spec_unknown_definition', static fn () => ProductSpecValues::validate([ProductSpecValues::entry('gone', '', 'x')], $live, 'en'));
        $this->expectSpecError('spec_option_unknown', static fn () => ProductSpecValues::validate([ProductSpecValues::entry('material', '', 'brass')], [], 'en'));
        $this->expectSpecError('spec_value_duplicate', static fn () => ProductSpecValues::validate([
            ProductSpecValues::entry('length', '', '', '', '1', '1'), ProductSpecValues::entry('length', '', 'x', '', '2', '2')], [], 'en'));
        $this->expectSpecError('spec_number_invalid', static fn () => ProductSpecValues::validate([ProductSpecValues::entry('length', '', '', '', '1', '2')], [], 'en'));
        $this->expectSpecError('spec_text_invalid', static fn () => ProductSpecValues::validate([ProductSpecValues::entry('note', 'ja', '', 'x')], [], 'en'));
        $this->expectSpecError('spec_number_invalid', static fn () => ProductSpecValues::validate([ProductSpecValues::entry('length', '', '', '', '1e9', '1e9')], [], 'en'));
        self::assertSame([ProductSpecValues::entry('length', '', '', '', '2', '2')],
            ProductSpecValues::validate([['def' => 'length', 'min' => '2.000', 'max' => 2.0]], [], 'en'), 'loose snapshot entries are normalised');
    }

    /** @return array<string,mixed> */
    private function material(): array
    {
        return [
            'code' => 'material', 'value_type' => 'option', 'unit' => '', 'filterable' => 1,
            'labels' => ['zh-CN' => '材质', 'en' => 'Material', 'ja' => '材質', 'fr' => ''],
            'options' => [
                ['code' => 'ss304', 'labels' => ['zh-CN' => '304 不锈钢', 'en' => 'Stainless 304'], 'sort' => 20],
                ['code' => 'steel', 'labels' => ['zh-CN' => '碳钢', 'en' => 'Steel'], 'sort' => 10],
            ],
        ];
    }

    private function defineAll(): void
    {
        ProductSpecDefs::create($this->material());
        ProductSpecDefs::create(['code' => 'length', 'value_type' => 'number', 'unit' => 'mm', 'labels' => ['en' => 'Length'], 'filterable' => 1]);
        ProductSpecDefs::create(['code' => 'temp', 'value_type' => 'range', 'unit' => '℃', 'labels' => ['en' => 'Temperature']]);
        ProductSpecDefs::create(['code' => 'sealed', 'value_type' => 'bool', 'labels' => ['en' => 'Sealed']]);
        ProductSpecDefs::create(['code' => 'note', 'value_type' => 'text', 'labels' => ['en' => 'Note']]);
    }

    private function expectSpecError(string $key, callable $call): void
    {
        try {
            $call();
            self::fail($key . ' expected');
        } catch (ProductSpecError $e) {
            self::assertSame($key, $e->getMessage());
        }
    }

    /** @return array<string,array{columns:array<string,string>,indexes:array<string,string>}> */
    private function schema(): array
    {
        $out = [];
        foreach (['product_spec_defs', 'product_spec_values'] as $table) {
            $columns = [];
            foreach (db()->fetchAll("PRAGMA table_info(\"{$table}\")") as $column) {
                $columns[(string) $column['name']] = strtoupper((string) $column['type']) . '|' . $column['notnull'] . '|' . $column['dflt_value'] . '|' . $column['pk'];
            }
            $indexes = [];
            foreach (db()->fetchAll("PRAGMA index_list(\"{$table}\")") as $index) {
                $cols = array_column(db()->fetchAll('PRAGMA index_info("' . $index['name'] . '")'), 'name');
                $indexes[(string) $index['name']] = $index['unique'] . ':' . implode(',', $cols);
            }
            ksort($indexes);
            $out[$table] = ['columns' => $columns, 'indexes' => $indexes];
        }
        return $out;
    }

    private static function sorted(array $values): array
    {
        ksort($values);
        return $values;
    }
}
