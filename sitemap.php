<?php
/**
 * Yikai CMS - 动态 Sitemap XML 生成器
 *
 * 自动收录所有已发布的栏目、文章、产品、案例、招聘等页面
 * PHP 8.0+
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/SitemapXml.php';

// 检查是否启用（在页面缓存之前：关掉后不能再从缓存里吐旧文件）
if (config('seo_sitemap_enabled', '1') !== '1') {
    header('HTTP/1.1 404 Not Found');
    exit;
}

// 类型必须在页面缓存之前发：缓存命中会直接输出并 exit，走不到后面的 header()，
// 站点地图就以默认的 text/html 下发——搜索引擎按 HTML 处理、解析失败。
header('Content-Type: application/xml; charset=utf-8');
HtmlCache::start(86400);

/**
 * 取第一个有效（> 0）的时间戳作 lastmod；都没有就返回空串、整行不输出。
 * 由来：栏目的 updated_at 在安装种子数据里是 0，`??` 不跳过 0，开发站 182 个地址里
 * 18 个 lastmod 成了 1970-01-01——搜索引擎据此判定整份 lastmod 不可信。宁缺毋错。
 */
function sitemapLastmod(mixed ...$timestamps): string
{
    foreach ($timestamps as $ts) {
        if (is_numeric($ts) && (int) $ts > 0) {
            return date('Y-m-d', (int) $ts);
        }
    }
    return '';
}

/** 分卷号不存在 */
function sitemapNotFound(): never
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit;
}

/** 文章、产品各自最多列多少条：只为防止内存耗尽 */
const SITEMAP_MAX_ROWS = 100000;
$sitemapPage = max(0, getInt('page'));

// 缓存（使用后台配置的缓存时间）
$sitemapTtl = (int)config('seo_sitemap_ttl', 600);
// 语言域名模式下每个主机各有一份 sitemap（只列本主机上的语言），缓存按主机分开
$sitemapCacheKey = LanguageDomains::active() ? 'sitemap_xml_' . md5(LanguageDomains::currentOrigin()) : 'sitemap_xml';
// 页面缓存代号存在缓存内容里：内容、网址登记或设置一改代号就换，站点地图随之重建；键固定，改多少次都只占一份文件
$sitemapGeneration = settingModel()->htmlCacheGeneration();
$cached = cacheGet($sitemapCacheKey . '_p' . $sitemapPage);
if (is_array($cached) && ($cached['generation'] ?? null) === $sitemapGeneration && is_string($cached['xml'] ?? null)) {
    echo $cached['xml'];
    exit;
}
if ($sitemapPage > 1) {
    // 总卷数已知时，不存在的分卷号直接 404，不为它重建整份站点地图
    $sitemapHead = cacheGet($sitemapCacheKey . '_p0');
    if (is_array($sitemapHead) && ($sitemapHead['generation'] ?? null) === $sitemapGeneration && $sitemapPage > (int) ($sitemapHead['pages'] ?? 1)) sitemapNotFound();
}

$siteUrl = siteBaseUrl();

// 只提交**已启用语言**的内容。原先三处查询都不带 lang 条件：多语言站会把各语言混在
// 一张 sitemap 里；只开英文的站点更糟——把从未启用、内容为空的中文/日文栏目页
// 一并交给搜索引擎去索引（fhzn 实测 204 条里有 9 条是这种）。
// enabledLanguages() 返回的是 ['en' => 'English'] 这种**映射**，要的是键不是值
$sitemapLangs = isMultiLangEnabled('channels') ? array_keys(enabledLanguages()) : [];
if ($sitemapLangs !== [] && LanguageDomains::active()) {
    // 搜索引擎只认同一主机的 sitemap 条目：语言域名只列自己，主域名不列有独立域名的语言
    $sitemapLangs = LanguageDomains::languagesServedHere($sitemapLangs);
}
$sitemapLangParams = [];
$sitemapLangCond = static fn(string $col): string => '';   // 未启用多语言时不加条件
if ($sitemapLangs !== []) {
    $ph = implode(',', array_fill(0, count($sitemapLangs), '?'));
    $sitemapLangCond = static fn(string $col): string => " AND {$col} IN ({$ph})";
    $sitemapLangParams = $sitemapLangs;
}

$urls = [];
// 各行按自己的语言出网址（2.0.5：LocalizedUrl::urlFor；动态网址带 lang 参数、语言域名给完整地址）
$sitemapLoc = static function (string $kind, array $row, string $fallback) use ($siteUrl): string {
    $lang = (string) ($row['lang'] ?? '');
    $url = $lang !== '' ? LocalizedUrl::urlFor($kind, $row, $lang) : '';
    if ($url === '') $url = $fallback;
    return preg_match('#^https?://#i', $url) === 1 ? $url : $siteUrl . $url;
};

// 首页
$urls[] = [
    'loc'        => $siteUrl . '/',
    'changefreq' => 'daily',
    'priority'   => '1.0',
];
// 其它语言的首页（2.4.3）；语言域名上只有自己这一种语言，它的首页就是上面那条
if (LanguageDomains::currentLanguage() === null) {
    foreach ($sitemapLangs as $homeLang) {
        if ((string) $homeLang === (string) config('site_lang', 'zh-CN')) continue;
        $homeUrl = langUrl('/', (string) $homeLang);
        $urls[] = [
            'loc'        => preg_match('#^https?://#i', $homeUrl) === 1 ? $homeUrl : $siteUrl . $homeUrl,
            'changefreq' => 'daily',
            'priority'   => '0.9',
        ];
    }
}

// 封面：站内路径补域名，完整地址原样
$sitemapImage = static fn(string $cover): string => preg_match('#^https?://#i', $cover) === 1 ? $cover : $siteUrl . $cover;
/**
 * 分批读出全部行（按 id 倒序翻页），大站也不会一次把整张表读进内存。
 * @return Generator<int,array<string,mixed>>
 */
$sitemapRows = static function (string $select, string $alias, array $params): Generator {
    $last = 0;
    for ($read = 0; $read < SITEMAP_MAX_ROWS; $read += count($rows)) {
        $before = $last > 0 ? " AND {$alias}.id < ?" : '';
        $rows = db()->fetchAll($select . $before . " ORDER BY {$alias}.id DESC LIMIT 1000", $last > 0 ? array_merge($params, [$last]) : $params);
        foreach ($rows as $row) yield $row;
        if (count($rows) < 1000) return;
        $last = (int) end($rows)['id'];
    }
};

// 栏目页
$channels = channelModel()->getTree();
// 会跳走的单页不是规范网址（2.0.5 网址回归）：设了指定地址跳转的，或默认「自动跳到第一个子栏目」且有子栏目的父单页
$sitemapRedirects = static function (array $channel): bool {
    if (($channel['type'] ?? '') !== 'page') return false;
    $type = (string) ($channel['redirect_type'] ?? 'auto');
    if ($type === 'url') return trim((string) ($channel['redirect_url'] ?? '')) !== '';
    return $type === 'auto' && channelModel()->getByParent((int) $channel['id'], true) !== [];
};
$sitemapAddChannels = static function (array $items, int $level) use (&$sitemapAddChannels, &$urls, $sitemapLangs, $sitemapRedirects, $sitemapLoc): void {
    foreach ($items as $channel) {
        if ($sitemapLangs !== [] && !in_array((string) ($channel['lang'] ?? ''), $sitemapLangs, true)) continue;
        // 链接型栏目本身不是页面，但它下面的栏目是
        if ($channel['type'] !== 'link' && !$sitemapRedirects($channel)) $urls[] = [
            'loc'        => $sitemapLoc('channel', $channel, channelUrl($channel)),
            'lastmod'    => sitemapLastmod($channel['updated_at'] ?? null, $channel['created_at'] ?? null),
            'changefreq' => 'weekly',
            'priority'   => $level === 0 ? '0.8' : '0.7',
        ];
        // 子栏目：2.4.3 起不限层级（此前只到第二级）
        $sitemapAddChannels((array) ($channel['children'] ?? []), $level + 1);
    }
};
$sitemapAddChannels($channels, 0);

// 文章/案例/下载/招聘等内容
$contents = $sitemapRows(
    // c.type 必须选出来，否则 contentUrl() 认不出文章，提交给搜索引擎的就是 404 地址
    "SELECT c.id, c.lang, c.title, c.slug, c.type, c.cover, c.publish_time, c.updated_at,
            ch.slug as channel_slug, ch.type as channel_type
     FROM " . DB_PREFIX . "contents c
     LEFT JOIN " . DB_PREFIX . "channels ch ON c.channel_id = ch.id
     WHERE c.status = 1 AND c.deleted_at IS NULL" . $sitemapLangCond('c.lang'),
    'c',
    $sitemapLangParams
);

foreach ($contents as $content) {
    $url = [
        'loc'        => $sitemapLoc('content', $content, contentUrl($content)),
        'lastmod'    => sitemapLastmod($content['updated_at'] ?? null, $content['publish_time'] ?? null, $content['created_at'] ?? null),
        'changefreq' => 'monthly',
        'priority'   => '0.6',
    ];
    if (!empty($content['cover'])) {
        $url['image'] = $sitemapImage((string) $content['cover']);
    }
    $urls[] = $url;
}

// 产品
$products = $sitemapRows(
    "SELECT p.id, p.lang, p.title, p.slug, p.cover, p.created_at, p.updated_at,
            pc.slug as category_slug
     FROM " . DB_PREFIX . "products p
     LEFT JOIN " . DB_PREFIX . "product_categories pc ON p.category_id = pc.id
     WHERE p.status = 1 AND p.deleted_at IS NULL" . $sitemapLangCond('p.lang'),
    'p',
    $sitemapLangParams
);

foreach ($products as $product) {
    $url = [
        'loc'        => $sitemapLoc('product', $product, productUrl($product)),
        'lastmod'    => sitemapLastmod($product['updated_at'] ?? null, $product['created_at'] ?? null),
        'changefreq' => 'monthly',
        'priority'   => '0.6',
    ];
    if (!empty($product['cover'])) {
        $url['image'] = $sitemapImage((string) $product['cover']);
    }
    $urls[] = $url;
}

// 过滤器：允许插件增删 sitemap URL
foreach (productRouteModel()->available() ? productCategoryModel()->where(['status' => 1, 'lang' => siteLang()]) : [] as $category) {
    if (productRouteModel()->pathFor('category', (int) $category['id']) !== '') {
        $urls[] = ['loc' => $siteUrl . productCategoryUrl($category), 'changefreq' => 'weekly', 'priority' => '0.7'];
    }
}

// 只有登记网址才有入口的页面（相册、文章标签、产品标签；WordPress 迁移保留的原站地址）
if (productRouteModel()->available()) {
    $registeredOnly = db()->fetchAll("SELECT path FROM " . DB_PREFIX . "product_routes WHERE entity_type IN ('album', 'content_tag', 'product_tag') LIMIT 20000");
    foreach ($registeredOnly as $route) {
        $hit = productRouteModel()->resolve((string) $route['path']);
        if ($hit !== null && $hit['active'] && $hit['lang'] === siteLang()) {
            $urls[] = ['loc' => $siteUrl . customRoutePublicPath((string) $route['path']), 'changefreq' => 'weekly', 'priority' => '0.5'];
        }
    }
}

$urls = apply_filters('sitemap_urls', $urls);

// 动态网址模式下没有伪静态，分卷只能用真实文件名
$documents = SitemapXml::documents($urls, $siteUrl . (isDynamicUrlMode() ? '/sitemap.php' : '/sitemap.xml'));

// 写入缓存：一次生成全部分卷，搜索引擎接着取分卷时不再重算
foreach ($documents as $number => $xml) {
    cacheSet($sitemapCacheKey . '_p' . $number, ['generation' => $sitemapGeneration, 'xml' => $xml, 'pages' => count($documents) - 1], $sitemapTtl);
}

if (!isset($documents[$sitemapPage])) sitemapNotFound();
echo $documents[$sitemapPage];
