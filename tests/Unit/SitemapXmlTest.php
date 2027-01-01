<?php
/** 站点地图分卷：小站一份文件，大站索引 + 分卷，不丢条目。 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SitemapXml;

require_once ROOT_PATH . '/includes/SitemapXml.php';

final class SitemapXmlTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private static function urls(int $count): array
    {
        $urls = [];
        for ($i = 1; $i <= $count; $i++) {
            $urls[] = ['loc' => 'https://example.test/p' . $i . '.html?a=1&b=2', 'lastmod' => sprintf('2026-12-%02d', ($i - 1) % 28 + 1), 'changefreq' => 'weekly', 'priority' => '0.6'];
        }
        return $urls;
    }

    public function testSmallSitesKeepOnePlainSitemap(): void
    {
        $documents = SitemapXml::documents(self::urls(3), 'https://example.test/sitemap.xml', 3);
        self::assertSame([0, 1], array_keys($documents));
        self::assertSame($documents[0], $documents[1]);
        $xml = simplexml_load_string($documents[0]);
        self::assertNotFalse($xml);
        self::assertSame('urlset', $xml->getName());
        self::assertCount(3, $xml->url);
        self::assertSame('https://example.test/p1.html?a=1&b=2', (string) $xml->url[0]->loc);
    }

    public function testLargeSitesGetAnIndexAndNoUrlIsLost(): void
    {
        $documents = SitemapXml::documents(self::urls(7), 'https://example.test/sitemap.xml', 3);
        self::assertSame([0, 1, 2, 3], array_keys($documents));
        $index = simplexml_load_string($documents[0]);
        self::assertNotFalse($index);
        self::assertSame('sitemapindex', $index->getName());
        self::assertSame(['https://example.test/sitemap.xml?page=1', 'https://example.test/sitemap.xml?page=2', 'https://example.test/sitemap.xml?page=3'],
            array_map(static fn ($node): string => (string) $node->loc, iterator_to_array($index->sitemap, false)));
        self::assertSame('2026-12-03', (string) $index->sitemap[0]->lastmod, '分卷里最新的一条');
        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $part = simplexml_load_string($documents[$page]);
            self::assertNotFalse($part);
            foreach ($part->url as $url) $seen[] = (string) $url->loc;
        }
        self::assertSame(array_column(self::urls(7), 'loc'), $seen);
    }

    public function testThePageNoLongerCapsRowsAtFiveThousand(): void
    {
        $src = (string) file_get_contents(ROOT_PATH . '/sitemap.php');
        self::assertStringNotContainsString('LIMIT 5000', $src);
        self::assertStringContainsString('$sitemapAddChannels((array) ($channel[\'children\'] ?? []), $level + 1);', $src, '子栏目不限层级');
    }
}
