<?php
/** Blox product-page catalog contract. */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ProductCatalogElementTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once ROOT_PATH . '/includes/builder/bootstrap.php';
    }

    public function testCatalogIsOnlyOfferedInsideProductPageEditor(): void
    {
        $productMeta = \BuilderRegistry::meta('product');
        $pageMeta = \BuilderRegistry::meta('page');

        self::assertTrue($productMeta['product-catalog']['paletteVisible']);
        self::assertFalse($pageMeta['product-catalog']['paletteVisible']);
        self::assertTrue($productMeta['product-catalog']['dynamic']);
        self::assertSame('4', $productMeta['product-catalog']['defaults']['columns']);
    }

    public function testCatalogPreviewKeepsProductsDynamic(): void
    {
        $source = (string) file_get_contents(
            ROOT_PATH . '/includes/builder/elements/ProductCatalogElement.php'
        );

        self::assertStringContainsString('new ListDynamicElement()', $source);
        self::assertStringContainsString("'query_source' => 'type:product'", $source);
        self::assertStringContainsString('self::$runtimeContext', $source);
    }

    public function testProductPageFlowUsesPublishedBlocksWithoutReplacingClassicPageEarly(): void
    {
        self::assertFileExists(ROOT_PATH . '/admin/blox_editor.php', 'Blox 编辑器源码 2026-08-21 起就在主仓里；缺失说明检出不完整');
        $document = (string) file_get_contents(ROOT_PATH . '/includes/builder/PageBloxDocument.php');
        $frontend = (string) file_get_contents(ROOT_PATH . '/list.php');
        $editor = bloxEditorSourceForTest();
        $admin = (string) file_get_contents(ROOT_PATH . '/admin/product.php');

        self::assertStringContainsString("in_array(\$type, ['page', 'product'], true)", $document);
        self::assertStringContainsString("'type' => 'product-catalog'", $document);
        self::assertStringContainsString('$hasPublishedProductBlox', $frontend);
        self::assertStringContainsString('ProductCatalogElement::setRuntimeContext', $frontend);
        self::assertStringContainsString("\$isProductBlox ? 'product'", $editor);
        self::assertStringContainsString('/admin/blox_editor.php?id=', $admin);
    }

    /** 2.3.4：经典布局从控制器取的筛选变量，Blox 产品目录的运行时上下文一个都不能少（结构化参数 step 7 漏了 facetSpecs）。 */
    public function testBloxCatalogContextCarriesEveryControllerFacet(): void
    {
        $list = (string) file_get_contents(ROOT_PATH . '/list.php');
        self::assertSame(1, preg_match("/foreach \\(\\[('enabledSorts'.*?)\\] as \\\$_k\\)/s", $list, $m));
        $pulled = array_map(static fn (string $k): string => trim($k, " '\n\r\t"), explode(',', $m[1]));
        $start = strpos($list, 'ProductCatalogElement::setRuntimeContext([');
        self::assertNotFalse($start);
        $context = substr($list, $start, (int) strpos($list, ']);', $start) - $start);
        foreach (array_diff($pulled, ['whereConditions']) as $key) {
            self::assertStringContainsString("'{$key}' =>", $context, "Blox catalog context is missing {$key}");
        }
        self::assertContains('facetSpecs', $pulled);
    }
}
