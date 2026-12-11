<?php
/**
 * 产品导入的结构化参数（2.3.4 Phase C）：真写内存 SQLite（迁移建的参数表）与临时站点目录。
 * 表格列对应、包里的参数定义（新建 / 沿用 / 冲突）、身份冲突不合并、v3 任务的参数值写入与撤销、
 * 事务回滚、中断续跑、同一包重导零变化、导入后改过的参数撤销时不动、v2 任务照旧、导出再导入一致。
 */

declare(strict_types=1);

use Yikai\Tests\TestCase;

require_once ROOT_PATH . '/includes/hooks.php';
require_once ROOT_PATH . '/includes/ProductSpecs.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportPackage.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportPlanner.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportSiteDb.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportJobs.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportRunner.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportWorker.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportPackages.php';
require_once ROOT_PATH . '/includes/product-import/ProductImportExporter.php';

final class ProductImportStructuredSpecsTest extends TestCase
{
    private const MIGRATION = ROOT_PATH . '/migrations/20261201_product_spec_tables.php';

    private string $tmp = '';
    private ProductImportJobs $jobs;

    protected function schemaSql(): array
    {
        return [
            "CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, lang TEXT DEFAULT 'zh-CN', translation_group_id INTEGER DEFAULT 0,
                category_id INTEGER DEFAULT 0, brand_id INTEGER DEFAULT 0, title TEXT NOT NULL, subtitle TEXT DEFAULT '', slug TEXT DEFAULT '',
                cover TEXT DEFAULT '', images TEXT, summary TEXT, content TEXT, model TEXT DEFAULT '', specs TEXT, status INTEGER DEFAULT 1,
                sort_order INTEGER DEFAULT 0, created_at INTEGER DEFAULT 0, updated_at INTEGER DEFAULT 0, admin_id INTEGER DEFAULT 0, deleted_at INTEGER DEFAULT NULL)",
            "CREATE TABLE product_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER DEFAULT 0, name TEXT NOT NULL, slug TEXT DEFAULT '',
                lang TEXT DEFAULT 'zh-CN', translation_group_id INTEGER DEFAULT 0, image TEXT DEFAULT '', description TEXT, status INTEGER DEFAULT 1,
                is_nav INTEGER DEFAULT 1, sort_order INTEGER DEFAULT 0, created_at INTEGER DEFAULT 0)",
            "CREATE TABLE media (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', path TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
                type TEXT NOT NULL DEFAULT 'image', ext TEXT NOT NULL DEFAULT '', mime TEXT NOT NULL DEFAULT '', size INTEGER NOT NULL DEFAULT 0,
                width INTEGER NOT NULL DEFAULT 0, height INTEGER NOT NULL DEFAULT 0, md5 TEXT NOT NULL DEFAULT '', admin_id INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL DEFAULT 0)",
            "CREATE TABLE metas (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_type TEXT NOT NULL, owner_id INTEGER NOT NULL DEFAULT 0, meta_key TEXT NOT NULL,
                meta_value TEXT, created_at INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0, UNIQUE(owner_type, owner_id, meta_key))",
            "CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, role_id INTEGER NOT NULL DEFAULT 1, status INTEGER NOT NULL DEFAULT 1)",
            "CREATE TABLE roles (id INTEGER PRIMARY KEY AUTOINCREMENT, permissions TEXT, status INTEGER NOT NULL DEFAULT 1)",
        ];
    }

    protected function setUp(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD is required to draw test images');
        }
        parent::setUp();
        $GLOBALS['_test_config']['site_lang'] = 'en';
        $migration = require self::MIGRATION;
        $migration['php']();
        ProductSpecDefs::forget();
        $this->tmp = sys_get_temp_dir() . '/pims-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/package/images', 0777, true);
        mkdir($this->tmp . '/site/uploads/images', 0777, true);
        foreach (['flat' => 0x00ff00, 'spring' => 0xffff00, 'lock' => 0xff00ff] as $name => $color) {
            $img = imagecreatetruecolor(400, 400);
            imagefill($img, 0, 0, $color);
            imagepng($img, $this->tmp . "/package/images/{$name}.png");
        }
        $this->jobs = new ProductImportJobs($this->tmp . '/site/storage/product-import/jobs');
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->tmp);
        }
        unset($GLOBALS['_test_config']['site_lang']);
        ProductSpecValues::forget();
        ProductSpecDefs::forget();
        parent::tearDown();
    }

    // ── 夹具 ──

    /** @return array<string,array<string,mixed>> */
    private static function definitions(): array
    {
        return [
            'material' => ['code' => 'material', 'value_type' => 'option', 'unit' => '', 'filterable' => 1, 'card' => 1,
                'labels' => ['en' => 'Material', 'zh-CN' => '材质'],
                'options' => [['code' => 'ss304', 'labels' => ['en' => 'Stainless 304'], 'sort' => 10], ['code' => 'steel', 'labels' => ['en' => 'Carbon steel'], 'sort' => 20]]],
            'length' => ['code' => 'length', 'value_type' => 'number', 'unit' => 'mm', 'labels' => ['en' => 'Length'], 'filterable' => 1],
            'temp' => ['code' => 'temp', 'value_type' => 'range', 'unit' => '℃', 'labels' => ['en' => 'Temperature']],
            'sealed' => ['code' => 'sealed', 'value_type' => 'bool', 'labels' => ['en' => 'Sealed']],
            'note' => ['code' => 'note', 'value_type' => 'text', 'labels' => ['en' => 'Note']],
        ];
    }

    /** @param list<array<string,mixed>> $products @param list<string>|null $defs 包里带哪些定义（null = 全部） */
    private function manifest(array $products, ?array $defs = null): void
    {
        $all = self::definitions();
        file_put_contents($this->tmp . '/package/products.json', json_encode([
            'format' => 'yikai-product-package', 'version' => 1, 'lang' => 'en',
            'categories' => [['key' => 'washer', 'name' => 'Washer']],
            'products' => $products,
            'spec_definitions' => array_values($defs === null ? $all : array_intersect_key($all, array_flip($defs))),
        ], JSON_UNESCAPED_UNICODE));
    }

    /** @return list<array<string,mixed>> */
    private static function firstProducts(): array
    {
        return [
            ['key' => 'A1', 'title' => 'Flat washer', 'category' => 'washer', 'cover' => 'flat.png', 'model' => 'DIN125',
                'spec_values' => ['material' => 'Stainless 304', 'length' => '25 mm', 'temp' => '-20~80 ℃', 'sealed' => 'yes', 'note' => 'Zinc plated']],
            ['key' => 'A2', 'title' => 'Spring washer', 'category' => 'washer', 'cover' => 'spring.png',
                'spec_values' => ['material' => ['steel', 'ss304'], 'length' => 12]],
        ];
    }

    /** @param array<string,string> $columns @return array<string,mixed> */
    private function plan(?string $dir = null, array $columns = []): array
    {
        $package = ProductImportPackage::fromDirectory($dir ?? $this->tmp . '/package', $this->tmp . '/site', $columns);
        return (new ProductImportPlanner($package, new ProductImportSiteDb('en', $this->tmp . '/site')))->plan();
    }

    /** @param array<int,string> $decisions @param array<string,string> $columns @return array<string,mixed> */
    private function job(array $decisions = [], array $columns = []): array
    {
        $package = ProductImportPackage::fromDirectory($this->tmp . '/package', $this->tmp . '/site', $columns);
        $plan = (new ProductImportPlanner($package, new ProductImportSiteDb('en', $this->tmp . '/site')))->plan();
        return ProductImportRunner::newJob($plan, $decisions, $this->tmp . '/package', 'en', 1, 'test', $package->columnMapping());
    }

    private function runner(): ProductImportRunner
    {
        return new ProductImportRunner(ProductImportPackage::fromDirectory($this->tmp . '/package', $this->tmp . '/site'), $this->tmp . '/site');
    }

    /** 与页面 job_create 相同：建任务、存盘、排队 @param array<string,string> $columns */
    private function queue(array $columns = []): string
    {
        $job = $this->job([], $columns);
        $this->jobs->save($job);
        $this->jobs->markActive((string) $job['id']);
        return (string) $job['id'];
    }

    private function worker(): ProductImportWorker
    {
        return new ProductImportWorker($this->jobs, $this->tmp . '/site', static fn (int $adminId): bool => true);
    }

    /** @return array<string,mixed> */
    private function load(string $id): array
    {
        return (array) $this->jobs->load($id);
    }

    private function id(string $title): int
    {
        return (int) db()->fetchColumn('SELECT id FROM products WHERE title = ?', [$title]);
    }

    private function rows(string $table): int
    {
        return (int) db()->fetchColumn("SELECT COUNT(*) FROM {$table}");
    }

    /** 一款产品现在的参数值，读起来方便：代码 => 值（选项多个用 | 连） @return array<string,string> */
    private function specs(int $id, string $lang = 'en'): array
    {
        $row = (array) db()->fetchOne('SELECT id, translation_group_id, lang FROM products WHERE id = ?', [$id]);
        return self::summarize(ProductSpecValues::forProduct(ProductSpecValues::productKey($row), $lang));
    }

    /** @param list<array<string,mixed>> $entries @return array<string,string> */
    private static function summarize(array $entries): array
    {
        $out = [];
        foreach (ProductSpecValues::canonicalList($entries) as $e) {
            $max = (string) ($e['max'] ?? '');
            $value = (string) $e['key'] !== '' ? (string) $e['key']
                : ((string) $e['text'] !== '' ? (string) $e['text'] : ($max === '' || $max === (string) $e['min'] ? (string) $e['min'] : $e['min'] . '~' . $max));
            $out[(string) $e['def']] = isset($out[(string) $e['def']]) ? $out[(string) $e['def']] . '|' . $value : $value;
        }
        ksort($out);
        return $out;
    }

    private function defineOnSite(string ...$codes): void
    {
        foreach ($codes as $code) {
            ProductSpecDefs::create(self::definitions()[$code]);
        }
        ProductSpecDefs::forget();
    }

    // ── 包里的定义与值、预览 ──

    public function testAFirstImportCreatesTheDefinitionsAndPublishedValues(): void
    {
        $this->manifest(self::firstProducts());
        $plan = $this->plan();
        self::assertSame([], $plan['errors']);
        self::assertSame(array_fill_keys(['material', 'length', 'temp', 'sealed', 'note'], 'create'), array_column($plan['spec_definitions'], 'action', 'code'));
        self::assertSame([['material', 'length', 'temp', 'sealed', 'note'], ['material', 'length']], array_column($plan['products'], 'spec'));

        $job = $this->job();
        self::assertSame(ProductImportRunner::SPEC_VERSION, $job['v']);
        self::assertSame(['material', 'length', 'temp', 'sealed', 'note'], $job['spec_definitions']);
        $this->runner()->run($job);

        self::assertSame(['done', 2, 5], [$job['status'], $job['counts']['created'], $job['counts']['spec_definitions_created']]);
        self::assertSame(['length' => '25', 'material' => 'ss304', 'note' => 'Zinc plated', 'sealed' => '1', 'temp' => '-20~80'], $this->specs($this->id('Flat washer')));
        self::assertSame(['length' => '12', 'material' => 'ss304|steel'], $this->specs($this->id('Spring washer')), '一格多个选项');
        self::assertSame('Stainless 304', ProductSpecDefs::optionLabel((array) ProductSpecDefs::findByCode('material'), 'ss304', 'en'));
        self::assertSame(1, (int) ProductSpecDefs::findByCode('material')['card'], '包里的定义原样建（卡片显示、可筛选）');
        self::assertArrayNotHasKey('note', $this->specs($this->id('Flat washer'), 'zh-CN'), '文本只写进导入的语言');
    }

    public function testReimportingTheSamePackageHasNothingToChange(): void
    {
        $this->manifest(self::firstProducts());
        $first = $this->job();
        $this->runner()->run($first);
        $before = [$this->specs($this->id('Flat washer')), $this->specs($this->id('Spring washer')), $this->rows('product_spec_values'), $this->rows('product_spec_defs')];

        $plan = $this->plan();
        self::assertSame([], $plan['errors']);
        self::assertSame(array_fill_keys(['material', 'length', 'temp', 'sealed', 'note'], 'existing'), array_column($plan['spec_definitions'], 'action', 'code'));
        self::assertSame(['update', 'update'], array_column($plan['products'], 'action'));
        self::assertSame([[], []], array_column($plan['products'], 'changes'), '包里的写法（文字、单位、yes）与本站已有的值等价：不算变化');
        self::assertSame(2, $plan['summary']['unchanged']);

        // 照样执行一遍：一个定义都不建，值一个不变
        $second = $this->job();
        self::assertSame([], $second['spec_definitions']);
        $this->runner()->run($second);
        self::assertSame(['done', 0, 2, 0], [$second['status'], $second['counts']['created'], $second['counts']['updated'], $second['counts']['spec_definitions_created']]);
        self::assertSame($before, [$this->specs($this->id('Flat washer')), $this->specs($this->id('Spring washer')), $this->rows('product_spec_values'), $this->rows('product_spec_defs')]);
    }

    public function testAnUpdateChangesOnlyTheGivenParametersAndUndoRestoresThem(): void
    {
        $this->manifest(self::firstProducts());
        $first = $this->job();
        $this->runner()->run($first);
        $id = $this->id('Flat washer');
        // 本站另有中文译文：共用值跟着变，中文的文本值不动
        $zh = (int) db()->insert('products', ['title' => '平垫圈', 'lang' => 'zh-CN', 'translation_group_id' => $id, 'created_at' => time(), 'updated_at' => time()]);
        ProductSpecValues::replace($id, 'zh-CN', ProductSpecValues::canonicalList(array_merge(
            ProductSpecValues::forProduct($id, 'zh-CN'), [ProductSpecValues::entry('note', 'zh-CN', '', '镀锌')])));

        $this->manifest([['key' => 'A1', 'title' => 'Flat washer', 'cover' => 'flat.png', 'spec_values' => ['length' => '30', 'note' => 'Hot-dip galvanised', 'sealed' => '']]], []);
        $plan = $this->plan();
        self::assertSame(['spec:length', 'spec:note'], $plan['products'][0]['changes'], '空值表示不改，不会清掉 sealed');
        self::assertSame(['spec_shared_change'], array_column($plan['products'][0]['warnings'], 'code'));
        self::assertSame(['count' => '1'], $plan['products'][0]['warnings'][0]['params']);

        $second = $this->job();
        $this->runner()->run($second);
        self::assertSame(['length' => '30', 'material' => 'ss304', 'note' => 'Hot-dip galvanised', 'sealed' => '1', 'temp' => '-20~80'], $this->specs($id));
        self::assertSame('镀锌', $this->specs($zh, 'zh-CN')['note'], '别的语言的文本值不动');
        self::assertSame('30', $this->specs($zh, 'zh-CN')['length'], '共用值各语言一致');

        self::assertSame([], $this->runner()->undo($second));
        self::assertSame(['length' => '25', 'material' => 'ss304', 'note' => 'Zinc plated', 'sealed' => '1', 'temp' => '-20~80'], $this->specs($id));
        self::assertSame('镀锌', $this->specs($zh, 'zh-CN')['note']);
    }

    public function testUndoLeavesParametersEditedAfterTheImport(): void
    {
        $this->manifest(self::firstProducts());
        $first = $this->job();
        $this->runner()->run($first);
        $flat = $this->id('Flat washer');
        $spring = $this->id('Spring washer');

        $this->manifest([['key' => 'A1', 'title' => 'Flat washer v2', 'cover' => 'flat.png', 'spec_values' => ['length' => 30]]], []);
        $second = $this->job();
        $this->runner()->run($second);
        // 导入后有人在后台只改了参数（产品字段没动）
        $edited = ProductSpecValues::canonicalList(array_merge(array_filter(ProductSpecValues::forProduct($flat, 'en'), static fn (array $e): bool => $e['def'] !== 'length'),
            [ProductSpecValues::entry('length', '', '', '', '40', '40')]));
        ProductSpecValues::replace($flat, 'en', $edited);

        self::assertSame([['id' => $flat, 'title' => 'Flat washer v2']], $this->runner()->undo($second));
        self::assertSame(['Flat washer v2', '40'], [(string) db()->fetchColumn('SELECT title FROM products WHERE id = ?', [$flat]), $this->specs($flat)['length']],
            '参数改过就整款不动：名称也不恢复');

        // 新建的产品：只改了参数（产品行没动）也算改过，留着；Flat 被第二批更新过，同样留着
        ProductSpecValues::replace($spring, 'en', [ProductSpecValues::entry('length', '', '', '', '15', '15')]);
        $conflicts = $this->runner()->undo($first);
        self::assertSame([$flat, $spring], array_column($conflicts, 'id'));
        self::assertSame(['length' => '15'], $this->specs($spring));
        self::assertSame(2, $this->rows('products'));
        self::assertSame(5, $this->rows('product_spec_defs'), '还有值在用的定义不删');
    }

    public function testUndoOfACleanFirstImportRemovesProductsValuesAndDefinitions(): void
    {
        $this->defineOnSite('length');
        $this->manifest(self::firstProducts());
        $job = $this->job();
        self::assertSame(['material', 'temp', 'sealed', 'note'], $job['spec_definitions'], '本站已有的 length 不建');
        $this->runner()->run($job);
        self::assertSame(4, $job['counts']['spec_definitions_created']);

        self::assertSame([], $this->runner()->undo($job));
        self::assertSame([0, 0], [$this->rows('products'), $this->rows('product_spec_values')]);
        self::assertSame(['length'], array_keys(ProductSpecDefs::byCode()), '本站原有的定义不删');
        self::assertSame([], db()->fetchAll("SELECT id FROM metas WHERE owner_type = 'product_spec_def'"));
    }

    // ── 事务、中断 ──

    /** 参数值写不进去（这里用触发器模拟）：同一事务里的产品改动一起回滚；修好后续跑，撤销仍回到导入前 */
    public function testAFailedValueWriteRollsBackTheProductAndTheJobResumes(): void
    {
        $this->manifest(self::firstProducts());
        $this->queue();
        $this->worker()->drain(30);
        $flat = $this->id('Flat washer');
        self::assertGreaterThan(0, $flat);
        $before = $this->specs($flat);

        $this->manifest([
            ['key' => 'A1', 'title' => 'Flat washer renamed', 'cover' => 'flat.png', 'spec_values' => ['length' => 30]],
            ['key' => 'B1', 'title' => 'Lock washer', 'category' => 'washer', 'cover' => 'lock.png', 'spec_values' => ['material' => 'steel']],
        ], []);
        $id = $this->queue();
        db()->getPdo()->exec("CREATE TRIGGER spec_fail BEFORE INSERT ON product_spec_values BEGIN SELECT RAISE(ABORT, 'simulated write failure'); END");
        try {
            $this->worker()->runJob($id, 30);
            self::fail('the write failure should surface');
        } catch (Throwable $e) {
            self::assertStringContainsString('simulated write failure', $e->getMessage());
        }
        self::assertSame(['Flat washer', $before], [(string) db()->fetchColumn('SELECT title FROM products WHERE id = ?', [$flat]), $this->specs($flat)],
            '产品字段与参数值同一事务：一起回滚');
        $saved = $this->load($id);
        self::assertSame($before, self::summarize($saved['updated'][$flat]['spec_before']), '改库前原值已存盘');
        self::assertSame('30', self::summarize($saved['updated'][$flat]['spec_after'])['length'], '要写的值也先存盘');
        self::assertSame('pending', $saved['items'][0]['status']);
        // 回滚后撤销：现值等于原值，算已恢复，不报冲突
        $copy = $saved;
        self::assertSame([], $this->runner()->undo($copy));
        self::assertSame($before, $this->specs($flat));

        db()->getPdo()->exec('DROP TRIGGER spec_fail');
        $this->worker()->drain(30);
        $job = $this->load($id);
        self::assertSame(['done', 1, 1], [$job['status'], $job['counts']['updated'], $job['counts']['created']]);
        self::assertSame(['Flat washer renamed', '30'], [(string) db()->fetchColumn('SELECT title FROM products WHERE id = ?', [$flat]), $this->specs($flat)['length']]);
        self::assertSame(['material' => 'steel'], $this->specs($this->id('Lock washer')));
        self::assertSame(3, $this->rows('products'), '回滚的那次没有留下半个产品');

        $this->worker()->undo($id);
        self::assertSame([], $this->load($id)['undo_conflicts']);
        self::assertSame(['Flat washer', $before], [(string) db()->fetchColumn('SELECT title FROM products WHERE id = ?', [$flat]), $this->specs($flat)]);
        self::assertSame(2, $this->rows('products'));
    }

    /** @return array<string,array{0:string,1:int}> 第几次写进库之后「崩溃」 */
    public static function crashPoints(): array
    {
        return [
            'after the first definition' => ['spec_def', 1],
            'after the last definition' => ['spec_def', 5],
            'after the first product' => ['product', 1],
            'after the second product' => ['product', 2],
        ];
    }

    /**
     * 写进库之后、存进度之前崩溃；下一个执行者续跑：定义、产品、参数值都不多一行，撤销能全部删掉。
     * @dataProvider crashPoints
     */
    public function testAnInterruptedJobResumesWithoutDuplicates(string $kind, int $nth): void
    {
        $this->manifest(self::firstProducts());
        $id = $this->queue();
        $crashing = $this->worker();
        $seen = [];
        $crashing->onWrite(static function (string $written) use (&$seen, $kind, $nth): void {
            $seen[$written] = ($seen[$written] ?? 0) + 1;
            if ($written === $kind && $seen[$written] === $nth) throw new LogicException('simulated crash');
        });
        try {
            $crashing->runJob($id, 30);
            self::fail('the worker should have crashed');
        } catch (LogicException $e) {
            self::assertSame('simulated crash', $e->getMessage());
        }

        $this->worker()->drain(30);
        $job = $this->load($id);
        self::assertSame('done', $job['status']);
        self::assertSame([2, 5, 5], [$this->rows('products'), $this->rows('product_spec_defs'), count($job['created']['spec_defs'])]);
        self::assertSame(['length' => '25', 'material' => 'ss304', 'note' => 'Zinc plated', 'sealed' => '1', 'temp' => '-20~80'], $this->specs($this->id('Flat washer')));
        self::assertSame(['length' => '12', 'material' => 'ss304|steel'], $this->specs($this->id('Spring washer')));
        self::assertSame(2, count($job['created']['spec_after']), '认领回来的产品也记下写进去的值（撤销靠它）');

        $this->worker()->undo($id);
        self::assertSame([], $this->load($id)['undo_conflicts']);
        self::assertSame([0, 0, 0], [$this->rows('products'), $this->rows('product_spec_values'), $this->rows('product_spec_defs')]);
    }

    // ── 身份冲突、定义冲突、值写错 ──

    public function testConflictingIdentitiesAreRejectedNotMerged(): void
    {
        $add = function (string $title, string $slug, string $model = '', string $key = ''): int {
            $id = (int) db()->insert('products', ['title' => $title, 'slug' => $slug, 'model' => $model, 'lang' => 'en', 'created_at' => 1, 'updated_at' => 1]);
            if ($key !== '') metaModel()->set('product', $id, 'import_key', $key);
            return $id;
        };
        $one = $add('One', 'p-one', '', 'K1');
        $two = $add('Two', 'p-two', '', 'K2');
        $twinA = $add('Twin', 'twin-a', 'M8');
        $twinB = $add('Twin', 'twin-b', 'M8');
        $solo = $add('Solo', 'solo', 'S1');
        $three = $add('Three', 'p-three', 'T3', 'K3');

        $this->manifest([
            ['key' => 'K1', 'slug' => 'p-two', 'title' => 'One', 'cover' => 'flat.png'],               // 导入键与别名指向两款
            ['key' => 'K2', 'title' => 'Solo', 'model' => 'S1', 'cover' => 'flat.png'],                // 导入键是 Two，型号 + 名称是 Solo
            ['title' => 'Twin', 'model' => 'M8', 'cover' => 'flat.png'],                               // 只靠型号 + 名称，对上两款
            ['slug' => 'p-one', 'title' => 'One renamed', 'cover' => 'flat.png'],                      // 只有别名：正常更新
            ['key' => 'K3', 'slug' => 'p-three', 'title' => 'Three', 'model' => 'T3', 'cover' => 'flat.png', 'summary' => 'New'],   // 三种都对上同一款
        ], []);
        $plan = $this->plan();
        self::assertSame(['error', 'error', 'error', 'update', 'update'], array_column($plan['products'], 'action'));
        self::assertSame("{$one}, {$two}", $plan['products'][0]['errors'][0]['params']['ids']);
        self::assertSame("{$two}, {$solo}", $plan['products'][1]['errors'][0]['params']['ids']);
        self::assertSame("{$twinA}, {$twinB}", $plan['products'][2]['errors'][0]['params']['ids']);
        self::assertSame(['identity_conflict'], array_values(array_unique(array_merge(...array_map(static fn (array $r): array => array_column($r['errors'], 'code'), array_slice($plan['products'], 0, 3))))));
        self::assertSame([$one, $three], array_map(static fn (array $r): int => (int) $r['match']['id'], array_slice($plan['products'], 3)));

        // 冲突的行不进任务；执行后六款都还在，谁也没有被合并或改名
        $job = $this->job();
        self::assertSame(['error', 'error', 'error', 'pending', 'pending'], array_column($job['items'], 'status'));
        $this->runner()->run($job);
        self::assertSame(['One renamed', 'Two', 'Twin', 'Twin', 'Solo', 'Three'], array_column(db()->fetchAll('SELECT title FROM products ORDER BY id'), 'title'));
    }

    public function testADefinitionThatDiffersFromTheSiteBlocksThePackage(): void
    {
        ProductSpecDefs::create(['code' => 'length', 'value_type' => 'number', 'unit' => 'cm', 'labels' => ['en' => 'Length']]);
        ProductSpecDefs::forget();
        $this->manifest(self::firstProducts(), ['length', 'material']);
        $raw = json_decode((string) file_get_contents($this->tmp . '/package/products.json'), true);
        $raw['spec_definitions'][] = ['code' => 'Bad Code!', 'value_type' => 'number'];
        file_put_contents($this->tmp . '/package/products.json', json_encode($raw));

        $plan = $this->plan();
        self::assertSame(['spec_definition_conflict', 'spec_definition_invalid'], array_column($plan['errors'], 'code'));
        self::assertSame(['code' => 'length', 'site' => 'number cm', 'package' => 'number mm'], $plan['errors'][0]['params']);
        self::assertSame(['material' => 'create', 'length' => 'conflict', 'Bad Code!' => 'invalid'],array_column($plan['spec_definitions'], 'action', 'code'));
        // 值按本站定义换算：「25 mm」单位不对，这一行是错误（不会悄悄换算）
        self::assertContains('spec_value', array_column($plan['products'][0]['errors'], 'code'));
    }

    public function testBadValuesAreRowErrorsAndUnknownParametersAreNamed(): void
    {
        $this->defineOnSite('material', 'length', 'sealed', 'temp');
        $this->manifest([
            ['key' => 'X1', 'title' => 'Bad material', 'cover' => 'flat.png', 'spec_values' => ['material' => 'Titanium']],
            ['key' => 'X2', 'title' => 'Bad bool', 'cover' => 'flat.png', 'spec_values' => ['sealed' => 'maybe']],
            ['key' => 'X3', 'title' => 'Bad unit', 'cover' => 'flat.png', 'spec_values' => ['temp' => '0~100 K']],
            ['key' => 'X4', 'title' => 'Unknown', 'cover' => 'flat.png', 'spec_values' => ['colour' => 'red']],
            ['key' => 'X5', 'title' => 'Fine', 'cover' => 'flat.png', 'spec_values' => ['material' => 'Carbon steel | SS304', 'temp' => '-20 to 80', 'sealed' => '否']],
        ], []);
        $plan = $this->plan();
        self::assertSame(['error', 'error', 'error', 'error', 'create'], array_column($plan['products'], 'action'));
        self::assertSame(['Material', 'Sealed', 'Temperature', 'colour'], array_map(static fn (array $r): string => $r['errors'][0]['params']['name'], array_slice($plan['products'], 0, 4)));
        self::assertSame(['spec_option_unknown', 'spec_bool_invalid', 'spec_unit_mismatch', 'spec_unknown_definition'],
            array_map(static fn (array $r): string => $r['errors'][0]['params']['message'], array_slice($plan['products'], 0, 4)));

        $job = $this->job();
        $this->runner()->run($job);
        self::assertSame(['material' => 'ss304|steel', 'sealed' => '0', 'temp' => '-20~80'], $this->specs($this->id('Fine')), '选项认包语言里的名称（原样），代码不分大小写');
        self::assertSame(1, $this->rows('products'));
    }

    public function testADisabledDefinitionCannotReceiveImportedValues(): void
    {
        $this->defineOnSite('length');
        ProductSpecDefs::setStatus((int) ProductSpecDefs::findByCode('length')['id'], false);
        ProductSpecDefs::forget();
        $this->manifest([['key' => 'D1', 'title' => 'Disabled', 'cover' => 'flat.png', 'spec_values' => ['length' => 5]]], []);
        $row = $this->plan()['products'][0];
        self::assertSame('error', $row['action']);
        self::assertSame('spec_def_disabled', $row['errors'][0]['params']['message']);
    }

    // ── 表格列对应 ──

    private function csv(string $body): void
    {
        unlink($this->tmp . '/package/products.json');
        file_put_contents($this->tmp . '/package/products.csv', "\xEF\xBB\xBF" . $body);
    }

    public function testTableColumnsMustBeMappedBeforeAJobAndThenFillParameters(): void
    {
        $this->manifest([]);
        $this->defineOnSite('material', 'length');
        $this->csv("key,title,cover,Material,Length (mm),Colour\nT1,Table washer,flat.png,Stainless 304,25,red\nT2,Table spring,spring.png,steel,,blue\n");

        $plan = $this->plan();
        self::assertSame(3, $plan['columns_undecided'], '不认识的列不再悄悄丢掉');
        self::assertSame([['Material', '', 'material'], ['Length (mm)', '', ''], ['Colour', '', '']],
            array_map(static fn (array $c): array => [$c['header'], $c['mapping'], $c['suggestion']], $plan['columns']), '列名就是参数代码才给建议，不自动套用');
        self::assertSame([[], []], array_column($plan['products'], 'spec'), '没对应的列不导入任何值');

        $mapping = ['Material' => 'material', 'Length (mm)' => 'length', 'Colour' => '-', 'Ghost' => 'not a code!'];
        $plan = $this->plan(null, $mapping);
        self::assertSame(0, $plan['columns_undecided']);
        self::assertSame([['material', 'length'], ['material']], array_column($plan['products'], 'spec'), '空格表示不改');
        self::assertSame(['Material' => 'material', 'Length (mm)' => 'length', 'Colour' => '-'],
            ProductImportPackage::fromDirectory($this->tmp . '/package', $this->tmp . '/site', $mapping)->columnMapping());

        // 后台执行者按任务里存的同一对应读表
        $id = $this->queue($mapping);
        self::assertSame(['Material' => 'material', 'Length (mm)' => 'length', 'Colour' => '-'], $this->load($id)['spec_columns']);
        $this->worker()->drain(30);
        self::assertSame(['length' => '25', 'material' => 'ss304'], $this->specs($this->id('Table washer')));
        self::assertSame(['material' => 'steel'], $this->specs($this->id('Table spring')));
    }

    public function testTwoColumnsCannotFeedTheSameParameter(): void
    {
        $this->manifest([]);
        $this->defineOnSite('material');
        $this->csv("title,cover,Material,Werkstoff\nW,flat.png,steel,ss304\n");
        $plan = $this->plan(null, ['Material' => 'material', 'Werkstoff' => 'material']);
        self::assertSame(['spec_column_duplicate'], array_column($plan['errors'], 'code'));
        self::assertSame(['code' => 'material', 'a' => 'Material', 'b' => 'Werkstoff'], $plan['errors'][0]['params']);
    }

    // ── v2 任务、导出 ──

    /** 升级前（2.3.3）建的 v2 任务：没有参数列、定义与参数值快照 @return array<string,mixed> */
    private function v2Job(): array
    {
        $job = $this->job();
        $job['v'] = 2;
        unset($job['spec_columns'], $job['spec_definitions'], $job['spec_defs_done'], $job['created']['spec_defs'], $job['created']['spec_after']);
        return $job;
    }

    // 升级前（2.3.3）建的 v2 任务：照旧执行与撤销，包里即使有参数值也不碰参数表。新建和更新分开测：
    // 撤销更新会把产品的 updated_at 写成当时的时间，撤销新建又把「updated_at 晚于新建时的时间」当成
    // 导入后有人改过（有意的安全规则，2.3.6 也是如此）——同一款产品先后经过两者，断言就只在两步落在
    // 同一秒时成立。所以更新用站上原有的产品，新建的两款单独撤销。

    public function testAV2CreateJobKeepsItsOldPath(): void
    {
        $this->defineOnSite('material');
        $this->manifest([
            ['key' => 'A1', 'title' => 'Flat washer', 'category' => 'washer', 'cover' => 'flat.png', 'spec_values' => ['material' => 'ss304']],
            ['key' => 'A2', 'title' => 'Spring washer', 'category' => 'washer', 'cover' => 'spring.png', 'spec_values' => ['material' => 'steel']],
        ], ['material']);
        $job = $this->v2Job();
        $this->runner()->run($job);
        self::assertSame(['done', 2], [$job['status'], $job['counts']['created']]);
        self::assertSame(2, $this->rows('products'));
        self::assertArrayNotHasKey('spec_after', $job['created'], 'v2 任务不记参数值快照');
        self::assertSame([0, 1], [$this->rows('product_spec_values'), $this->rows('product_spec_defs')], 'v2 不写参数值，也不建定义');

        // 两款都没人动过：撤销整批删掉，站上原有的定义不动
        self::assertSame([], $this->runner()->undo($job));
        self::assertSame([0, 0, 1], [$this->rows('products'), $this->rows('product_spec_values'), $this->rows('product_spec_defs')]);
    }

    public function testAV2UpdateJobKeepsItsOldPath(): void
    {
        $this->defineOnSite('material');
        // 站上原有的产品（不是哪个导入任务建的），带导入编号与一条参数值
        $now = time();
        $flat = (int) db()->insert('products', ['title' => 'Flat washer', 'slug' => 'flat-washer', 'lang' => 'en', 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        metaModel()->set('product', $flat, 'import_key', 'A1');
        ProductSpecValues::replace($flat, 'en', [ProductSpecValues::entry('material', '', 'ss304')]);
        $values = ProductSpecValues::forProduct($flat, 'en');
        self::assertSame(['material' => 'ss304'], $this->specs($flat));

        $this->manifest([['key' => 'A1', 'title' => 'Flat washer v2', 'cover' => 'flat.png', 'spec_values' => ['material' => 'steel']]], []);
        $update = $this->v2Job();
        $this->runner()->run($update);
        self::assertSame(['done', 0, 1], [$update['status'], $update['counts']['created'], $update['counts']['updated']]);
        self::assertSame('Flat washer v2', (string) db()->fetchColumn('SELECT title FROM products WHERE id = ?', [$flat]));
        self::assertArrayNotHasKey('spec_before', $update['updated'][$flat], 'v2 更新不记参数值快照');
        self::assertArrayNotHasKey('spec_after', $update['updated'][$flat]);
        self::assertSame($values, ProductSpecValues::forProduct($flat, 'en'), 'v2 更新不碰参数值');

        // 撤销：名称恢复，参数值照旧，产品留着
        self::assertSame([], $this->runner()->undo($update));
        self::assertSame('Flat washer', (string) db()->fetchColumn('SELECT title FROM products WHERE id = ?', [$flat]));
        self::assertSame($values, ProductSpecValues::forProduct($flat, 'en'));
        self::assertSame([1, 1], [$this->rows('products'), $this->rows('product_spec_values')]);
    }

    public function testAnExportedPackageCarriesDefinitionsAndValuesAndReimportsWithoutChanges(): void
    {
        $this->manifest(self::firstProducts());
        $job = $this->job();
        $this->runner()->run($job);
        $flat = $this->specs($this->id('Flat washer'));
        $spring = $this->specs($this->id('Spring washer'));

        $zip = $this->tmp . '/export.zip';
        (new ProductImportExporter($this->tmp . '/site'))->export([], 'en', $zip);
        $dir = (new ProductImportPackages($this->tmp . '/store'))->extractZip($zip, 'export.zip')['dir'];
        $manifest = json_decode((string) file_get_contents($dir . '/products.json'), true);
        self::assertSame(1, $manifest['version'], '包格式版本不变：旧站读得懂（多出的字段忽略）');
        $codes = array_column($manifest['spec_definitions'], 'code');
        sort($codes);
        self::assertSame(['length', 'material', 'note', 'sealed', 'temp'], $codes);
        $byTitle = array_column($manifest['products'], 'spec_values', 'title');
        self::assertSame(['length' => '25', 'material' => ['ss304'], 'note' => 'Zinc plated', 'sealed' => true, 'temp' => ['min' => '-20', 'max' => '80']], $byTitle['Flat washer']);
        self::assertSame(['length' => '12', 'material' => ['steel', 'ss304']], $byTitle['Spring washer'], '多个选项保持录入的顺序');

        // 同一个站：定义全是沿用，产品全无变化
        $plan = $this->plan($dir);
        self::assertSame([], $plan['errors']);
        self::assertSame(['existing'], array_values(array_unique(array_column($plan['spec_definitions'], 'action'))));
        self::assertSame([[], []], array_column($plan['products'], 'changes'));

        // 撤销后（站上没有这些产品与定义了）再导入导出的包：值一模一样
        self::assertSame([], $this->runner()->undo($job));
        self::assertSame([0, 0], [$this->rows('products'), $this->rows('product_spec_defs')]);
        $package = ProductImportPackage::fromDirectory($dir, $this->tmp . '/site');
        $again = ProductImportRunner::newJob((new ProductImportPlanner($package, new ProductImportSiteDb('en', $this->tmp . '/site')))->plan(), [], $dir, 'en', 1, 'again');
        (new ProductImportRunner($package, $this->tmp . '/site'))->run($again);
        self::assertSame(['done', 2, 5], [$again['status'], $again['counts']['created'], $again['counts']['spec_definitions_created']]);
        self::assertSame([$flat, $spring], [$this->specs($this->id('Flat washer')), $this->specs($this->id('Spring washer'))]);
    }
}
