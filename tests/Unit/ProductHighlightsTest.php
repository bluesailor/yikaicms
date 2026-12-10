<?php
/**
 * 产品详情首屏要点（2.4.0 路线图 4.5 第 6 项第二片）：关键参数、起订量、价格区间。
 *   - 关键参数只来自结构化参数：卡片参数在前、截到设置的个数（4–8，默认 6，0 = 不显示）；缺值不出，「0」照常显示
 *   - 起订量只收大于 0 的数，单位单独填；价格区间跟着「显示产品价格」；都没有时输出 ''
 *   - 草稿：没有 offer 的产品指纹不变，旧版本不带 offer 时预览读已发布的值；保存只动变了的 meta，清空即删除
 *   - 整站模板：metas 随包往返（tests/fixtures/product-offer-template-probe.php）
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use DomainException;
use ProductEditDraft;
use ProductOffer;
use ProductSpecDefs;
use Yikai\Tests\TestCase;

final class ProductHighlightsTest extends TestCase
{
    private const MIGRATION = ROOT_PATH . '/migrations/20261201_product_spec_tables.php';
    private const KEYS = ['product_key_specs', 'show_price', 'site_lang'];

    /** @var array<string,mixed> */
    private array $configBefore = [];

    public static function setUpBeforeClass(): void
    {
        require_once ROOT_PATH . '/includes/hooks.php';
        require_once ROOT_PATH . '/includes/ProductSpecs.php';
        require_once ROOT_PATH . '/includes/ProductEditDraft.php';
        require_once ROOT_PATH . '/includes/product_highlights.php';
        require_once ROOT_PATH . '/includes/builder/bootstrap.php';
    }

    protected function schemaSql(): array
    {
        return [
            "CREATE TABLE metas (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_type TEXT NOT NULL, owner_id INTEGER NOT NULL DEFAULT 0,
                meta_key TEXT NOT NULL, meta_value TEXT, created_at INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0)",
            'CREATE UNIQUE INDEX uk_owner_key_metas ON metas (owner_type, owner_id, meta_key)',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $GLOBALS['_test_config'] ?? [])) $this->configBefore[$key] = $GLOBALS['_test_config'][$key];
            unset($GLOBALS['_test_config'][$key]);
        }
        $GLOBALS['_test_config']['site_lang'] = 'zh-CN';
        $migration = require self::MIGRATION;
        $migration['php']();
        ProductSpecDefs::forget();
    }

    protected function tearDown(): void
    {
        ProductSpecDefs::forget();
        foreach (self::KEYS as $key) unset($GLOBALS['_test_config'][$key]);
        foreach ($this->configBefore as $key => $value) $GLOBALS['_test_config'][$key] = $value;
        parent::tearDown();
    }

    public function testKeySpecLimitDefaultsToSixAndStaysInTheApprovedRange(): void
    {
        self::assertSame(6, productKeySpecLimit(), '没有设置行（升级上来的站）= 6');
        foreach (['0' => 0, '4' => 4, '8' => 8, '3' => 4, '12' => 8, 'x' => 6, '' => 6] as $raw => $expected) {
            $GLOBALS['_test_config']['product_key_specs'] = (string) $raw;
            self::assertSame($expected, productKeySpecLimit(), 'setting ' . var_export((string) $raw, true));
        }
    }

    public function testKeyRowsPutCardParametersFirstSkipEmptyValuesAndKeepZero(): void
    {
        $this->define('load', 10, 0);
        $this->define('torque', 20, 1);
        $this->define('bore', 30, 0);
        $this->define('tolerance', 40, 1);
        $rows = [
            $this->row('load', '载荷', '120 kN'),
            $this->row('torque', '扭矩', '0 N·m'),
            $this->row('bore', '内径', ''),
            $this->row('tolerance', '公差', '±0.05 mm'),
            $this->row('legacy', '旧字段', 'x'),
        ];
        $codes = array_column(productKeySpecRows($rows, 8), 'code');
        self::assertSame(['torque', 'tolerance', 'load', 'legacy'], $codes, '卡片参数在前，其余按参数行顺序；缺值不出');
        self::assertSame('0 N·m', productKeySpecRows($rows, 8)[0]['value'], '0 是值');
        self::assertSame(['torque', 'tolerance'], array_column(productKeySpecRows($rows, 2), 'code'), '截到个数');
        self::assertSame([], productKeySpecRows($rows, 0));
    }

    public function testNothingToShowRendersNothing(): void
    {
        self::assertSame('', renderProductHighlights([], ProductOffer::blank()));
        self::assertSame('', renderProductHighlights([], ['moq' => '', 'moq_unit' => 'pcs', 'price_range' => '']), '只有单位不显示');
        self::assertSame('', renderProductHighlights([], ['moq' => '', 'moq_unit' => '', 'price_range' => 'USD 1–2']), '关了价格显示：价格区间不出');
        $GLOBALS['_test_config']['product_key_specs'] = '0';
        self::assertSame('', renderProductHighlights([$this->row('load', 'Load', '5 kN')], ProductOffer::blank()), '关掉关键参数');
    }

    public function testRendersOfferAndSpecsEscapedWithLabels(): void
    {
        $GLOBALS['_test_config']['show_price'] = '1';
        $html = renderProductHighlights([$this->row('load', 'Load <max>', '5 "kN"')],
            ['moq' => '100', 'moq_unit' => 'pcs', 'price_range' => 'USD 120–150 / pc <b>']);
        self::assertStringContainsString('data-yk-product-highlights', $html);
        self::assertStringContainsString('<dt class="text-gray-500">product_price_range</dt>', $html);
        self::assertStringContainsString('USD 120–150 / pc &lt;b&gt;', $html);
        self::assertStringContainsString('<dt class="text-gray-500">product_moq</dt><dd class="text-dark font-medium">100 pcs</dd>', $html);
        self::assertStringContainsString('aria-label="product_key_specs"', $html);
        self::assertStringContainsString('data-spec="load"', $html);
        self::assertStringContainsString('Load &lt;max&gt;', $html);
        self::assertStringContainsString('5 &quot;kN&quot;', $html);
        self::assertStringNotContainsString('<b>', $html);

        $noRange = renderProductHighlights([], ['moq' => '100', 'moq_unit' => '', 'price_range' => 'USD 1'], false);
        self::assertStringNotContainsString('data-yk-price-range', $noRange, '调用方自己输出价格区间时不重复');
    }

    public function testQuantityIsAPositiveNumberAndUnitsAreSeparate(): void
    {
        foreach (['100' => '100', '0100' => '100', '1.50' => '1.5', '2.000' => '2', '0.5' => '0.5', ' 12 ' => '12', '' => ''] as $raw => $expected) {
            self::assertSame($expected, ProductOffer::normalizeQuantity((string) $raw), var_export((string) $raw, true));
        }
        foreach (['0', '0.00', '-1', '1,000', '100 pcs', '1e3', '1.2345', '1234567890'] as $bad) {
            try {
                ProductOffer::normalizeQuantity($bad);
                self::fail('accepted ' . $bad);
            } catch (DomainException $e) {
                self::assertSame('prod_moq_invalid', $e->getMessage());
            }
        }
        self::assertSame('100 pcs', ProductOffer::moqText(['moq' => '100', 'moq_unit' => 'pcs']));
        self::assertSame('100件', ProductOffer::moqText(['moq' => '100', 'moq_unit' => '件']));
        self::assertSame('50セット', ProductOffer::moqText(['moq' => '50', 'moq_unit' => 'セット']));
        self::assertSame('', ProductOffer::moqText(['moq' => '', 'moq_unit' => 'pcs']));
        self::assertSame('USD 1–2', ProductOffer::cleanText("  <i>USD</i>\n 1–2 ", 120));
        self::assertSame(3, mb_strlen(ProductOffer::cleanText('価格帯です', 3)));
    }

    public function testPostedFieldsOnlyChangeWhatTheFormShowed(): void
    {
        $base = ['moq' => '10', 'moq_unit' => 'pcs', 'price_range' => 'USD 5'];
        self::assertSame($base, ProductOffer::fromPost($base, []), '表单里没有这些控件：原样保留');
        $moqOnly = ProductOffer::fromPost($base, [ProductOffer::PRESENT_MOQ => '1', 'offer_moq' => '020', 'offer_moq_unit' => ' sets ']);
        self::assertSame(['moq' => '20', 'moq_unit' => 'sets', 'price_range' => 'USD 5'], $moqOnly, '关了价格显示时价格区间不在表单里，保留原值');
        $cleared = ProductOffer::fromPost($base, [ProductOffer::PRESENT_MOQ => '1', ProductOffer::PRESENT_PRICE => '1']);
        self::assertSame(ProductOffer::blank(), $cleared, '清空 = 不显示');
    }

    public function testSaveTouchesOnlyChangedMetasAndDeletesClearedOnes(): void
    {
        metaModel()->set('product', 7, 'seo_title', 'keep');
        ProductOffer::save(7, ['moq' => '10', 'moq_unit' => 'pcs', 'price_range' => 'USD 5'], ProductOffer::blank());
        self::assertSame(['moq' => '10', 'moq_unit' => 'pcs', 'price_range' => 'USD 5'], ProductOffer::published(7));
        ProductOffer::save(7, ['moq' => '10', 'moq_unit' => '', 'price_range' => 'USD 5'], ProductOffer::published(7));
        self::assertNull(metaModel()->get('product', 7, ProductOffer::META_MOQ_UNIT), '清空的项删掉那一行');
        self::assertSame('keep', metaModel()->get('product', 7, 'seo_title'));
        self::assertSame(ProductOffer::blank(), ProductOffer::published(8));
        // 正式页一次读出全部 meta：与已发布的值相同，别的 meta 不混进来，没有起订量的产品是空白
        self::assertFalse(defined('YK_ADMIN_DRAFT_PREVIEW'));
        self::assertSame(['moq' => '10', 'moq_unit' => '', 'price_range' => 'USD 5'], ProductOffer::forDisplay(['id' => 7]));
        self::assertSame(ProductOffer::blank(), ProductOffer::forDisplay(['id' => 8]));
        require_once ROOT_PATH . '/includes/ExtFields.php';
        foreach (ProductOffer::KEYS as $key) {
            self::assertSame(0, preg_match(\ExtFields::KEY_PATTERN, $key), '扩展字段不能用这个键：' . $key);
        }
    }

    public function testDraftFingerprintAndPreviewOnlyChangeForProductsWithAnOffer(): void
    {
        $legacy = ['fields' => ['title' => 'P', 'price' => '0'], 'route' => '', 'time' => '', 'ext' => ['color' => 'red']];
        $before = ProductEditDraft::fingerprint($legacy);
        self::assertSame($before, ProductEditDraft::fingerprint($legacy + ['offer' => ProductOffer::blank()]), '没有起订量的产品指纹不变（旧草稿不会被判过期）');
        $with = $legacy + ['offer' => ['moq' => '10', 'moq_unit' => 'pcs', 'price_range' => '']];
        self::assertNotSame($before, ProductEditDraft::fingerprint($with));

        self::assertSame(['product_meta' => ['color' => 'red']], ProductEditDraft::previewContext($legacy), '2.4.0 之前的版本：预览读已发布的值');
        $context = ProductEditDraft::previewContext($with);
        self::assertSame('10', $context['product_meta'][ProductOffer::META_MOQ]);
        self::assertSame('', $context['product_meta'][ProductOffer::META_PRICE_RANGE], '这个版本清空了的项，预览里也是空');
    }

    public function testBloxElementIsOptInAndSharesTheNativeOutput(): void
    {
        $element = new \ProductFieldElement('highlights');
        self::assertSame('product-highlights', $element->type());
        self::assertTrue($element->paletteVisible('product-detail'));
        $empty = \ProductTemplateDocument::withProduct(\ProductTemplateDocument::normalizeContext(['product' => ['id' => 3, 'title' => 'P']]),
            static fn (): string => $element->render([]));
        self::assertSame('', $empty, '没有可显示的内容：元素不出空壳');

        $context = \ProductTemplateDocument::normalizeContext(['product' => ['id' => 3, 'title' => 'P'],
            'spec_rows' => [$this->row('load', '载荷', '120 kN')], 'offer' => ['moq' => '5', 'moq_unit' => '台', 'price_range' => ['bad']]]);
        self::assertSame(['moq' => '5', 'moq_unit' => '台', 'price_range' => ''], $context['offer'], '上下文只收字符串');
        $html = \ProductTemplateDocument::withProduct($context, static fn (): string => $element->render([]));
        self::assertStringContainsString('5台', $html);
        self::assertStringContainsString('data-spec="load"', $html);

        $page = (string) file_get_contents(ROOT_PATH . '/product.php');
        self::assertStringContainsString("do_action('product_detail_purchase', \$product);", $page);
        self::assertGreaterThan(strpos($page, "do_action('product_detail_purchase'"), strpos($page, 'echo renderProductHighlights('), '首屏要点在购买入口之后、简介之前');
        self::assertLessThan(strpos($page, "<?php if (\$product['summary']): ?>"), strpos($page, 'echo renderProductHighlights('));
        self::assertStringContainsString("'spec_rows'       => \$specRows,", (string) file_get_contents(ROOT_PATH . '/controllers/detail/ProductDetailController.php'));
    }

    public function testWholeSiteTemplateRoundTripKeepsTheOffer(): void
    {
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT_PATH . '/tests/fixtures/product-offer-template-probe.php') . ' 2>&1');
        self::assertSame("Product offer template roundtrip passed\n", $output);
    }

    private function define(string $code, int $sort, int $card): void
    {
        ProductSpecDefs::create(['code' => $code, 'value_type' => 'text', 'unit' => '', 'filterable' => 0, 'card' => $card,
            'sort_order' => $sort, 'labels' => ['zh-CN' => $code]]);
        ProductSpecDefs::forget();
    }

    /** @return array{code:string,label:string,value:string,unit:string,group:string} */
    private function row(string $code, string $label, string $value): array
    {
        return ['code' => $code, 'label' => $label, 'value' => $value, 'unit' => '', 'group' => ''];
    }
}
