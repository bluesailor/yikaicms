<?php
declare(strict_types=1);

/**
 * 站点地图的 XML 输出与分卷（2.4.3）。取哪些网址由 sitemap.php 决定。
 * @psalm-suppress UnusedClass 只由根目录入口 sitemap.php 使用，不在扫描范围内
 */
final class SitemapXml
{
    /** 单个文件最多多少条。协议上限是 50000 条 / 50 MB，留足余量 */
    public const PAGE_SIZE = 10000;

    /**
     * 放得下就是一份普通站点地图；放不下时 0 号是索引文件，1 起是分卷，地址为 $entry?page=N（不需要新的伪静态规则）。
     *
     * @param list<array<string,mixed>> $urls
     * @return array<int,string>
     */
    public static function documents(array $urls, string $entry, int $pageSize = self::PAGE_SIZE): array
    {
        $chunks = array_chunk($urls, max(1, $pageSize));
        if (count($chunks) <= 1) {
            $only = self::urlset($chunks[0] ?? []);
            return [$only, $only];
        }
        $documents = [];
        $index = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($chunks as $i => $chunk) {
            $documents[$i + 1] = self::urlset($chunk);
            $newest = max(array_map(static fn(array $url): string => (string) ($url['lastmod'] ?? ''), $chunk));
            $index .= "  <sitemap>\n    <loc>" . self::escape($entry . '?page=' . ($i + 1)) . "</loc>\n"
                . ($newest !== '' ? "    <lastmod>" . $newest . "</lastmod>\n" : '') . "  </sitemap>\n";
        }
        return [0 => $index . "</sitemapindex>\n"] + $documents;
    }

    /** @param list<array<string,mixed>> $urls */
    private static function urlset(array $urls): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
        $xml .= '        xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
        foreach ($urls as $url) {
            $xml .= "  <url>\n    <loc>" . self::escape((string) $url['loc']) . "</loc>\n";
            if (!empty($url['lastmod'])) $xml .= "    <lastmod>" . $url['lastmod'] . "</lastmod>\n";
            if (!empty($url['changefreq'])) $xml .= "    <changefreq>" . $url['changefreq'] . "</changefreq>\n";
            if (!empty($url['priority'])) $xml .= "    <priority>" . $url['priority'] . "</priority>\n";
            if (!empty($url['image'])) $xml .= "    <image:image>\n      <image:loc>" . self::escape((string) $url['image']) . "</image:loc>\n    </image:image>\n";
            $xml .= "  </url>\n";
        }
        return $xml . "</urlset>\n";
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1, 'UTF-8');
    }
}
