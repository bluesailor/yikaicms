<?php
/**
 * 询盘里的产品参数快照（2.3.4 Phase B，设计 §9）：提交时已发布的值、产品行语言、纯文本、最多 1000 字符；
 * 存进 extra.product_specs，后台询盘详情用「产品参数」作标签；草稿与私有预览不进快照；不进重复提交指纹。
 */

declare(strict_types=1);

namespace Yikai\Tests\Controllers;

use ProductSpecDefs;
use ProductSpecValues;
use Yikai\Tests\TestCase;

require_once dirname(__DIR__, 2) . '/includes/ProductSpecs.php';
require_once dirname(__DIR__, 2) . '/admin/includes/form_fields.php';

final class ProductSpecInquiryTest extends TestCase
{
    /** @var array<string,int> */
    private array $ids = [];

    protected function schemaSql(): array
    {
        return [
            "CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER NOT NULL DEFAULT 0, title TEXT NOT NULL,
                slug TEXT, status INTEGER DEFAULT 1, lang TEXT DEFAULT 'zh-CN', translation_group_id INTEGER DEFAULT 0, deleted_at INTEGER DEFAULT NULL)",
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        (require ROOT_PATH . '/migrations/20261201_product_spec_tables.php')['php']();
        ProductSpecDefs::forget();
        ProductSpecValues::forget();
    }

    protected function tearDown(): void
    {
        ProductSpecDefs::forget();
        ProductSpecValues::forget();
        parent::tearDown();
    }

    private function catalog(): void
    {
        ProductSpecDefs::create(['code' => 'material', 'value_type' => 'option', 'sort_order' => 1, 'labels' => ['zh-CN' => '材质', 'en' => 'Material'],
            'options' => [['code' => 'ss304', 'labels' => ['zh-CN' => '304 不锈钢', 'en' => 'Stainless 304']],
                ['code' => 'steel', 'labels' => ['zh-CN' => '碳钢', 'en' => 'Carbon steel']]]]);
        ProductSpecDefs::create(['code' => 'length', 'value_type' => 'number', 'unit' => 'mm', 'sort_order' => 2, 'labels' => ['zh-CN' => '长度', 'en' => 'Length']]);
        ProductSpecDefs::create(['code' => 'temp', 'value_type' => 'range', 'unit' => '℃', 'sort_order' => 3, 'labels' => ['zh-CN' => '工作温度', 'en' => 'Operating temperature']]);
        $off = ProductSpecDefs::create(['code' => 'grade', 'value_type' => 'option', 'sort_order' => 4, 'labels' => ['zh-CN' => '等级'],
            'options' => [['code' => 'a', 'labels' => ['zh-CN' => 'A']]]]);
        ProductSpecDefs::setStatus($off, false);
        ProductSpecDefs::create(['code' => 'note', 'value_type' => 'text', 'sort_order' => 5, 'labels' => ['zh-CN' => '备注', 'en' => 'Note']]);
        ProductSpecDefs::forget();

        $zh = $this->ids['zh'] = $this->insertRow('products', ['title' => '泵', 'lang' => 'zh-CN']);
        db()->update('products', ['translation_group_id' => $zh], 'id = ?', [$zh]);
        $this->ids['en'] = $this->insertRow('products', ['title' => 'Pump', 'lang' => 'en', 'translation_group_id' => $zh]);
        $this->ids['bare'] = $this->insertRow('products', ['title' => '无参数', 'lang' => 'zh-CN']);
        $e = static fn (string $def, string $key = '', ?string $min = null, ?string $max = null): array => ProductSpecValues::entry($def, '', $key, '', $min, $max);
        $shared = [$e('material', 'ss304'), $e('material', 'steel'), $e('length', '', '25', '25'), $e('temp', '', '-20', '80'), $e('grade', 'a')];
        ProductSpecValues::replace($zh, 'zh-CN', array_merge($shared, [ProductSpecValues::entry('note', 'zh-CN', '', '食品级')]));
        ProductSpecValues::replace($zh, 'en', array_merge($shared, [ProductSpecValues::entry('note', 'en', '', 'Food grade')]));
    }

    private function product(string $name): array
    {
        return (array) db()->fetchOne('SELECT * FROM ' . DB_PREFIX . 'products WHERE id = ?', [$this->ids[$name]]);
    }

    public function testSnapshotIsPlainTextInTheProductLanguageWithEnabledDefinitionsOnly(): void
    {
        $this->catalog();
        self::assertSame('材质：304 不锈钢、碳钢；长度：25 mm；工作温度：-20 – 80 ℃；备注：食品级', ProductSpecValues::inquirySnapshot($this->product('zh')));
        self::assertSame('Material: Stainless 304, Carbon steel; Length: 25 mm; Operating temperature: -20 – 80 ℃; Note: Food grade',
            ProductSpecValues::inquirySnapshot($this->product('en')));
        self::assertSame('', ProductSpecValues::inquirySnapshot($this->product('bare')));
        self::assertSame('', ProductSpecValues::inquirySnapshot([]));
    }

    public function testSnapshotIsCappedAt1000Characters(): void
    {
        $this->catalog();
        ProductSpecValues::replace($this->ids['zh'], 'zh-CN', [ProductSpecValues::entry('note', 'zh-CN', '', str_repeat('长', 500))]);
        db()->update('product_spec_defs', ['labels' => json_encode(['zh-CN' => str_repeat('名', 100)], JSON_UNESCAPED_UNICODE)], "code = 'note'");
        // 单个值最多 500 字；把材质选项名加长后整行超过 1000 再截
        $options = [['code' => 'ss304', 'labels' => ['zh-CN' => str_repeat('钢', 100)]], ['code' => 'steel', 'labels' => ['zh-CN' => str_repeat('铁', 100)]],
            ['code' => 'brass', 'labels' => ['zh-CN' => str_repeat('铜', 100)]], ['code' => 'alu', 'labels' => ['zh-CN' => str_repeat('铝', 100)]]];
        db()->update('product_spec_defs', ['options' => json_encode($options, JSON_UNESCAPED_UNICODE)], "code = 'material'");
        ProductSpecValues::replace($this->ids['zh'], 'zh-CN', [ProductSpecValues::entry('material', '', 'ss304'), ProductSpecValues::entry('material', '', 'steel'),
            ProductSpecValues::entry('material', '', 'brass'), ProductSpecValues::entry('material', '', 'alu'),
            ProductSpecValues::entry('note', 'zh-CN', '', str_repeat('长', 500)), ProductSpecValues::entry('length', '', '', '', '1', '1')]);
        ProductSpecDefs::forget();
        $text = ProductSpecValues::inquirySnapshot($this->product('zh'));
        self::assertSame(ProductSpecValues::MAX_INQUIRY, mb_strlen($text));
        self::assertStringEndsWith('…', $text);
        self::assertStringStartsWith('材质：' . str_repeat('铝', 100) . '、' . str_repeat('铜', 100) . '、' . str_repeat('钢', 100) . '、' . str_repeat('铁', 100) . '；长度：1 mm；', $text);
    }

    public function testSnapshotDoesNotFollowLaterProductEdits(): void
    {
        $this->catalog();
        $stored = json_encode(['name' => 'Ann', ProductSpecValues::INQUIRY_KEY => ProductSpecValues::inquirySnapshot($this->product('en'))], JSON_UNESCAPED_UNICODE);
        ProductSpecValues::replace($this->ids['zh'], 'en', [ProductSpecValues::entry('length', '', '', '', '99', '99')]);
        self::assertSame('Length: 99 mm', ProductSpecValues::inquirySnapshot($this->product('en')), 'a new inquiry sees the new values');
        $fields = formSubmissionExtraFields((string) $stored, []);
        self::assertSame([['key' => 'product_specs', 'label' => __('pspec_title'),
            'value' => 'Material: Stainless 304, Carbon steel; Length: 25 mm; Operating temperature: -20 – 80 ℃; Note: Food grade']], $fields,
            'the stored inquiry keeps the values from the time it was sent');
        // 表单模板自己定义了同名字段时用模板的标签
        self::assertSame('Specs', formSubmissionExtraFields((string) $stored, ['product_specs' => 'Specs'])[0]['label']);
    }

    /** @runInSeparateProcess */
    public function testSnapshotIgnoresDraftsAndThePrivatePreview(): void
    {
        $this->catalog();
        define('YK_ADMIN_DRAFT_PREVIEW', ['table' => 'products', 'row' => ['id' => $this->ids['zh']],
            'product_specv' => [ProductSpecValues::entry('length', '', '', '', '30', '30')]]);
        $_SESSION = ['admin_id' => 1];
        self::assertSame('30 mm', ProductSpecValues::displayRows($this->product('zh'), 'zh-CN')[0]['value'], 'preview of the detail page sees the draft');
        self::assertStringContainsString('长度：25 mm', ProductSpecValues::inquirySnapshot($this->product('zh')));
    }

    public function testSnapshotIsEmptyBeforeTheMigration(): void
    {
        db()->execute('DROP TABLE ' . DB_PREFIX . 'product_spec_values');
        db()->execute('DROP TABLE ' . DB_PREFIX . 'product_spec_defs');
        ProductSpecValues::forget();
        $id = $this->insertRow('products', ['title' => 'Legacy', 'lang' => 'zh-CN']);
        self::assertSame('', ProductSpecValues::inquirySnapshot(['id' => $id, 'lang' => 'zh-CN', 'translation_group_id' => 0]));
    }

    public function testFormSubmitStoresTheSnapshotOutsideTheDuplicateFingerprint(): void
    {
        $src = (string) file_get_contents(ROOT_PATH . '/form_submit.php');
        $lookup = strpos($src, 'productModel()->find($candidateId)');
        $snapshot = strpos($src, '$formData[ProductSpecValues::INQUIRY_KEY] = $productSpecs;');
        self::assertNotFalse($lookup);
        self::assertNotFalse($snapshot);
        self::assertGreaterThan($lookup, $snapshot, 'snapshot is taken after the signed product lookup');
        self::assertStringNotContainsString('$fingerprintData[ProductSpecValues::INQUIRY_KEY]', $src);
        self::assertMatchesRegularExpression('/INQUIRY_KEY\] = \$productSpecs;\s*\$extra = json_encode\(\$formData.*?strlen\(\$extra\) > 60000/s', $src,
            'extra is re-encoded and the 60000-byte cap re-checked');
    }
}
