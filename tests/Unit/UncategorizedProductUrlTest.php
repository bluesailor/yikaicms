<?php
/**
 * 没有分类的产品也要有自己的网址。
 *
 * 2.4.2 及之前 LocalizedUrl 为了不查登记网址，把 id 改成 0 再交给 productPrettyUrl；缺分类别名时默认网址
 * 正好用 id 拼，于是这类产品在站点地图、hreflang 与语言切换里全都是 /product/0.html。
 */
declare(strict_types=1);
namespace Yikai\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UncategorizedProductUrlTest extends TestCase
{
    /** @var array<string,array<string,array<string,mixed>>> */
    private static array $probes = [];

    /** @return array<string,array<string,mixed>> */
    private function probe(string $displayLang): array
    {
        if (isset(self::$probes[$displayLang])) return self::$probes[$displayLang];
        $process = proc_open([PHP_BINARY, ROOT_PATH . '/tests/fixtures/uncategorized-product-url-probe.php', $displayLang],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors . $output);
        return self::$probes[$displayLang] = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string,array{string}> 网址按数据行的语言出，与当前正在看哪种语言无关（站点地图一次列出全部语言） */
    public static function displayLanguages(): array
    {
        return ['默认语言页面' => ['zh-CN'], '英文页面' => ['en']];
    }

    #[DataProvider('displayLanguages')]
    public function testEachUncategorizedProductKeepsItsOwnAddress(string $displayLang): void
    {
        $result = $this->probe($displayLang);
        foreach (['zh_slug' => '', 'zh_plain' => '', 'missing_category' => '', 'en_slug' => '/en', 'en_plain' => '/en'] as $name => $prefix) {
            $row = $result[$name];
            self::assertSame($prefix . '/product/' . $row['id'] . '.html', $row['localized'], $name);
            // 路由要把这个地址交给产品页，并且是同一个产品
            self::assertSame('product.php', $row['route']['file'] ?? null, $name);
            self::assertSame((string) $row['id'], $row['route']['params']['id'] ?? null, $name);
        }
        self::assertSame('/product/pumps/p100.html', $result['categorized']['localized'], '有分类的产品不变');
    }

    public function testLocalizedAddressEqualsProductUrlInTheRowsOwnLanguage(): void
    {
        foreach (['zh-CN' => ['zh_slug', 'zh_plain', 'missing_category', 'categorized', 'registered'], 'en' => ['en_slug', 'en_plain', 'registered_en']] as $lang => $names) {
            $result = $this->probe($lang);
            foreach ($names as $name) self::assertSame($result[$name]['product_url'], $result[$name]['localized'], $name);
        }
    }

    #[DataProvider('displayLanguages')]
    public function testHreflangAndSwitcherPointAtTheTranslationItself(string $displayLang): void
    {
        $result = $this->probe($displayLang);
        foreach (['slug', 'plain'] as $kind) {
            $zh = '/product/' . $result['zh_' . $kind]['id'] . '.html';
            $en = '/en/product/' . $result['en_' . $kind]['id'] . '.html';
            foreach (['zh_' . $kind, 'en_' . $kind] as $name) {
                self::assertSame(['zh-CN' => $zh, 'en' => $en], $result[$name]['alternates'], $name);
                self::assertSame($en, $result[$name]['switch_en'], $name);
                self::assertStringContainsString($en . '"', (string) $result[$name]['hreflang'], $name);
                self::assertStringNotContainsString('/product/0.html', (string) $result[$name]['hreflang'], $name);
            }
        }
    }

    #[DataProvider('displayLanguages')]
    public function testRegisteredAddressStillWinsAndTheDefaultNeverLooksItUp(string $displayLang): void
    {
        $result = $this->probe($displayLang);
        self::assertSame('/brand/custom/', $result['registered']['localized']);
        self::assertSame('/en/brand/custom/', $result['registered_en']['localized']);
        self::assertSame(['zh-CN' => '/brand/custom/', 'en' => '/en/brand/custom/'], $result['registered']['alternates']);
        // 默认网址函数只按分类 / 别名 / ID 拼，不看登记表：这正是当初把 id 换成 0 想达到的效果
        self::assertStringEndsWith('/product/' . $result['registered']['id'] . '.html', (string) $result['registered']['default']);
    }
}
