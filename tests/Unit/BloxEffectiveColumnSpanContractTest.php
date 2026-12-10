<?php
/**
 * 2.4.0 执行单第 03 项：编辑器面板与结构树按设备显示的列宽（column-span-methods effectiveColumnSpan，
 * JS 用例 tests/js/blox-column-effective-span.test.js）必须与渲染器的实际输出一致。这里锁渲染器一侧。
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use BlockRenderer;
use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/builder/bootstrap.php';

final class BloxEffectiveColumnSpanContractTest extends TestCase
{
    /** @param list<mixed> $spans null = 不存宽度 */
    private function grid(array $spans, array $settings = []): string
    {
        $columns = array_map(static function (mixed $span): array {
            $column = ['elements' => [['type' => 'text', 'data' => ['content' => 'x']]]];
            if ($span !== null) $column['span'] = $span;
            return $column;
        }, $spans);
        return BlockRenderer::render((string) json_encode([['settings' => $settings, 'columns' => $columns]]));
    }

    public function testTwoHalfColumnsStackFullWidthBelowTabletWithoutMobileSpans(): void
    {
        $html = $this->grid([6, 6]);
        $this->assertStringContainsString('grid grid-cols-1 md:grid-cols-12', $html);
        $this->assertStringNotContainsString('max-md:', $html, 'no mobile grid: both columns are full width at 390 px');
        $this->assertSame(2, substr_count($html, 'md:col-span-6'));
    }

    public function testExplicitMobileSpanEnablesTheMobileGridAndOtherColumnsStayFullWidth(): void
    {
        $html = $this->grid([['d' => 6, 'm' => 6], 6]);
        $this->assertStringContainsString('max-md:grid-cols-12', $html);
        $this->assertStringContainsString('max-md:col-span-6', $html);
        $this->assertStringContainsString('max-md:col-span-12', $html);
    }

    public function testTabletStackUsesDesktopOnlyColumnClasses(): void
    {
        $html = $this->grid([6, 6], ['tablet_stack' => true]);
        $this->assertStringContainsString('lg:grid-cols-12', $html);
        $this->assertSame(2, substr_count($html, 'lg:col-span-6'));
        $this->assertStringNotContainsString(' md:col-span-6', $html);
    }

    public function testFiveEqualColumnsRenderAsATrueFifthGrid(): void
    {
        $html = $this->grid([null, null, null, null, null]);
        $this->assertStringContainsString('md:grid-cols-5', $html, 'the editor shows 1/5 because the grid has five tracks');
        $this->assertStringNotContainsString('col-span-', $html);
    }

    public function testWidthsOverTwelveFallBackToAnEqualSplit(): void
    {
        $html = $this->grid([8, 8]);
        $this->assertStringContainsString('md:grid-cols-2', $html);
        $this->assertStringNotContainsString('md:col-span-8', $html);
    }
}
