<?php
/**
 * 产品卡片询价按钮与常驻询价条（2.4.0 路线图 4.5 第 6 项第一片，includes/product_inquiry_cta.php）：
 *   - 只有产品、开关开着（没有设置行 = 开）、站点有可用的 product-inquiry 表单模板时才出现
 *   - 卡片链接 = 本地化产品地址 + #product-inquiry；读屏名称带产品名；全部转义
 *   - 询价条只在本页有询价表单时出现；没填的联系方式不显示；关掉询价条仍保留锚点脚本
 */

declare(strict_types=1);

namespace {
    // tests 不加载 includes/functions.php：与其他用例同一套最小桩（先加载的那份生效）
    if (!function_exists('productUrl')) {
        function productUrl(array $product): string { return '/ja/product/' . (int) ($product['id'] ?? 0) . '.html'; }
    }
    if (!function_exists('configRawLang')) {
        function configRawLang(string $key, string $default = ''): string { return (string) config($key, $default); }
    }
}

namespace Yikai\Tests\Unit {

use Yikai\Tests\TestCase;

require_once ROOT_PATH . '/includes/product_inquiry_cta.php';

final class ProductInquiryCtaTest extends TestCase
{
    private const KEYS = ['product_card_inquiry', 'product_inquiry_bar', 'contact_phone', 'contact_email'];

    /** @var array<string,mixed> */
    private array $configBefore = [];

    protected function schemaSql(): array
    {
        return [
            "CREATE TABLE form_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '', slug TEXT NOT NULL,
                fields TEXT, status INTEGER NOT NULL DEFAULT 1, created_at INTEGER NOT NULL DEFAULT 0)",
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $GLOBALS['_test_config'] ?? [])) $this->configBefore[$key] = $GLOBALS['_test_config'][$key];
            unset($GLOBALS['_test_config'][$key]);
        }
        db()->insert('form_templates', ['name' => 'Product inquiry', 'slug' => 'product-inquiry', 'fields' => '[]', 'status' => 1]);
        productInquiryFormAvailable(true);
    }

    protected function tearDown(): void
    {
        foreach (self::KEYS as $key) unset($GLOBALS['_test_config'][$key]);
        foreach ($this->configBefore as $key => $value) $GLOBALS['_test_config'][$key] = $value;
        productInquiryFormAvailable(true);
        parent::tearDown();
    }

    public function testCardLinkAppearsOnlyForProductsWhenEnabledAndTheFormExists(): void
    {
        $product = ['id' => 7, 'title' => 'ギア', 'lang' => 'ja'];
        self::assertSame(productUrl($product) . '#product-inquiry', productCardInquiryUrl($product, true), '没有设置行 = 开启');
        self::assertSame('', productCardInquiryUrl($product, false), '案例等非产品卡片不加');
        self::assertSame('', productCardInquiryUrl(['title' => 'no id'], true));

        $GLOBALS['_test_config']['product_card_inquiry'] = '0';
        self::assertSame('', productCardInquiryUrl($product, true));
        $GLOBALS['_test_config']['product_card_inquiry'] = '1';

        db()->update('form_templates', ['status' => 0], 'slug = ?', ['product-inquiry']);
        productInquiryFormAvailable(true);
        self::assertSame('', productCardInquiryUrl($product, true), '询价表单模板停用：不出按钮');
    }

    public function testCardActionIsEscapedAndNamesTheProduct(): void
    {
        $html = renderProductCardInquiry(['id' => 9, 'title' => 'A "B" <C>'], '/ja/product/9.html?x=1&y=2#product-inquiry');
        self::assertStringContainsString('href="/ja/product/9.html?x=1&amp;y=2#product-inquiry"', $html);
        self::assertStringContainsString('data-yk-card-inquiry="9"', $html);
        self::assertStringContainsString('aria-label="product_card_inquiry_aria [title=A &quot;B&quot; &lt;C&gt;]"', $html);
        self::assertStringNotContainsString('<C>', $html);
        self::assertStringStartsWith('<a ', $html);
        self::assertSame(1, substr_count($html, '<a '), '只有一个链接，不嵌套');
    }

    public function testBarNeedsTheFormAndOmitsContactMethodsThatAreNotConfigured(): void
    {
        $product = ['id' => 3, 'title' => 'Slewing <ring>', 'model' => 'YRT-200'];
        self::assertSame('', renderProductInquiryBar($product, false), '本页没有询价表单：什么都不出');

        $html = renderProductInquiryBar($product, true);
        self::assertStringContainsString('id="ykInquiryBar"', $html);
        self::assertStringContainsString('data-yk-inquiry-bar="3"', $html);
        self::assertStringContainsString('Slewing &lt;ring&gt;', $html);
        self::assertStringContainsString('<span class="yk-inquiry-bar__model">YRT-200</span>', $html);
        self::assertStringContainsString('href="#product-inquiry" data-yk-inquiry-jump', $html);
        self::assertStringNotContainsString('tel:', $html, '没填电话不显示');
        self::assertStringNotContainsString('mailto:', $html, '没填邮箱不显示');

        $noModel = renderProductInquiryBar(['id' => 3, 'title' => 'X', 'model' => ''], true);
        self::assertStringNotContainsString('<span class="yk-inquiry-bar__model">', $noModel, '型号为空不留空行');
    }

    public function testConfiguredContactsAreSanitisedAndInvalidOnesDropped(): void
    {
        $GLOBALS['_test_config']['contact_phone'] = '+81 (3) 1234-5678';
        $GLOBALS['_test_config']['contact_email'] = 'sales@example.com';
        $html = renderProductInquiryBar(['id' => 1, 'title' => 'P'], true);
        self::assertStringContainsString('href="tel:+81312345678"', $html);
        self::assertStringContainsString('aria-label="product_bar_call_aria [phone=+81 (3) 1234-5678]"', $html);
        self::assertStringContainsString('href="mailto:sales@example.com"', $html);

        $GLOBALS['_test_config']['contact_phone'] = 'call us';
        $GLOBALS['_test_config']['contact_email'] = 'not-an-email"><script>';
        $html = renderProductInquiryBar(['id' => 1, 'title' => 'P'], true);
        self::assertStringNotContainsString('tel:', $html);
        self::assertStringNotContainsString('mailto:', $html);
        self::assertStringNotContainsString('<script>x', $html);
    }

    public function testTurningTheBarOffKeepsTheAnchorBehaviour(): void
    {
        $GLOBALS['_test_config']['product_inquiry_bar'] = '0';
        $html = renderProductInquiryBar(['id' => 1, 'title' => 'P'], true);
        self::assertStringNotContainsString('ykInquiryBar', $html);
        self::assertStringContainsString('location.hash==="#"+id', $html, '从卡片带锚点进来仍把焦点放进表单');
    }

    public function testDetailPageRendersTheBarOutsideTheNativeAndBloxBranches(): void
    {
        $page = (string) file_get_contents(ROOT_PATH . '/product.php');
        $branchEnd = strrpos($page, '<?php } ?>');
        $bar = strpos($page, 'echo renderProductInquiryBar($product,');
        $footer = strrpos($page, "require_once theme_path('layouts/footer.php')");
        self::assertNotFalse($branchEnd);
        self::assertNotFalse($bar);
        self::assertTrue($branchEnd < $bar && $bar < $footer, '原生页与 Blox 模板都会经过询价条');
        self::assertStringContainsString('id="<?= PRODUCT_INQUIRY_ANCHOR ?>" tabindex="-1"', $page);
        self::assertStringContainsString("str_contains(\$productTemplateHtml, 'id=\"' . PRODUCT_INQUIRY_ANCHOR . '\"')", $page);

        $element = (string) file_get_contents(ROOT_PATH . '/includes/builder/elements/ProductInquiryElement.php');
        self::assertStringContainsString("self::\$seq === 1 ? ' id=\"' . PRODUCT_INQUIRY_ANCHOR . '\" tabindex=\"-1\"' : ''", $element, '只有页内第一个询价元素带锚点');

        foreach (['themes/default/partials/product-card.php', 'includes/partials/product-card.php', 'views/list/product-catalog/cards.php'] as $card) {
            $source = (string) file_get_contents(ROOT_PATH . '/' . $card);
            self::assertStringContainsString('productCardInquiryUrl($item, (bool) $isProductType)', $source, $card);
            self::assertStringContainsString("renderProductCardInquiry(\$item, ", $source, $card);
        }
    }
}
}
