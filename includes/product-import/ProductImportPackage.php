<?php
/**
 * 产品导入包（2.0，格式 yikai-product-package v1）：读 products.json，或表格（xlsx / csv）+ images/，
 * 归一成「分类」「产品」两张清单。只读不写库；问题记成代码，界面按语言翻译。
 * 设计见 yikaicms-docs/planning/current/product-import-v2-design.md。
 *
 * 图片引用：包内相对路径（不许 ..、绝对路径）或本站已有的 /uploads/…；外部网址不下载——
 * 抓取与验证码留在采集工具里，CMS 只收整理好的包。
 */

declare(strict_types=1);

require_once __DIR__ . '/ProductImportXlsxReader.php';

final class ProductImportPackage
{
    public const FORMAT = 'yikai-product-package';
    public const MAX_PRODUCTS = 5000;
    public const MAX_CATEGORIES = 500;
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'avif'];
    /** 表格列名（中英文都认，大小写、空格不敏感）→ 字段 */
    private const COLUMNS = [
        'category' => ['大类', '分类', '所属分类', '大分類', 'category'],
        'subcategory' => ['小类', '子分类', '小分類', 'subcategory'],
        'title' => ['名称', '产品名称', '商品名', 'title', 'name'],
        'model' => ['型号', '产品型号', '型番', 'model'],
        'cover' => ['主图', '封面', '封面图片', 'メイン画像', 'cover', 'mainimage'],
        'images' => ['产品图', '产品图集', '商品画像', 'images', 'gallery'],
        'param_images' => ['参数图', '仕様画像', 'paramimages', 'parameterimages', 'specimages'],
        'summary' => ['摘要', '概要', 'summary'],
        'content' => ['详情', '详情内容', '詳細', 'content', 'description'],
        'specs' => ['规格', '规格参数', '仕様', 'specs'],
        'key' => ['来源编号', '取得元id', 'sourceid', 'key', 'id'],
        'source_url' => ['来源链接', '取得元url', 'sourceurl', 'url'],
        'slug' => ['别名', 'url别名', 'スラッグ', 'slug'],
        'status' => ['状态', '状態', 'status'],
        'sort_order' => ['排序', '並び順', 'sort', 'sortorder'],
    ];

    public string $lang = '';
    /** @var list<array{key:string,name:string,parent:string,image:string,sort_order:int}> */
    public array $categories = [];
    /** @var list<array<string,mixed>> */
    public array $products = [];
    /** @var list<array{code:string,params:array<string,string>}> 读包时的问题（没有清单、格式不对、缺列…） */
    public array $errors = [];
    /** @var list<array<string,mixed>> 2.3.4：products.json 顶层 spec_definitions（原样，预览时校验） */
    public array $specDefinitions = [];
    /**
     * 2.3.4：表格里不认识的列（不再悄悄丢掉）。mapping：'' 还没选、'-' 不导入、其余是参数代码（由 $specColumns 决定）。
     * @var list<array{header:string,mapping:string}>
     */
    public array $columns = [];

    private string $dir;
    private string $siteRoot;
    /** @var array<string,string> 列名 => 参数代码 / '-'（不导入）；由预览界面选定，存进任务（spec_columns） */
    private array $specColumns;

    /** @param array<string,string> $specColumns */
    private function __construct(string $dir, string $siteRoot, array $specColumns = [])
    {
        $this->dir = $dir;
        $this->siteRoot = $siteRoot;
        $this->specColumns = $specColumns;
    }

    /** @param array<array-key,mixed> $specColumns 表格列 => 参数代码，或 '-' 不导入（只对表格包有用） */
    public static function fromDirectory(string $dir, string $siteRoot, array $specColumns = []): self
    {
        $real = realpath($dir);
        $package = new self($real === false ? '' : str_replace('\\', '/', $real), rtrim(str_replace('\\', '/', $siteRoot), '/'), self::columnMap($specColumns));
        if ($package->dir === '' || !is_dir($package->dir)) {
            $package->error('package_missing');
            return $package;
        }
        if (is_file($package->dir . '/products.json')) {
            $package->readJson((string) file_get_contents($package->dir . '/products.json'));
        } elseif (($table = $package->firstTable()) !== null) {
            $package->readTable($table);
        } else {
            $package->error('package_no_manifest');
        }
        return $package;
    }

    /**
     * 图片引用 → 实际文件。kind=package 包内文件；site 本站 /uploads/ 下已有文件；missing 找不到；invalid 不允许的引用。
     *
     * @return array{kind:string,path:string,ref:string}
     */
    public function resolveImage(string $ref): array
    {
        $ref = trim(str_replace('\\', '/', $ref));
        if ($ref === '') {
            return ['kind' => 'missing', 'path' => '', 'ref' => $ref];
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $ref) === 1 || str_starts_with($ref, '//')) {
            return ['kind' => 'invalid', 'path' => '', 'ref' => $ref];
        }
        if (str_starts_with($ref, '/uploads/')) {
            $path = (string) parse_url($ref, PHP_URL_PATH);
            if (preg_match('~(^|/)\.\.(/|$)~', $path) === 1) {
                return ['kind' => 'invalid', 'path' => '', 'ref' => $ref];
            }
            $file = $this->siteRoot . $path;
            return is_file($file) && $this->isImage($file) ? ['kind' => 'site', 'path' => $file, 'ref' => $path] : ['kind' => 'missing', 'path' => '', 'ref' => $ref];
        }
        if (str_starts_with($ref, '/') || preg_match('#(^|/)\.\.(/|$)#', $ref) === 1 || str_contains($ref, ':')) {
            return ['kind' => 'invalid', 'path' => '', 'ref' => $ref];
        }
        foreach ([$ref, 'images/' . $ref] as $candidate) {
            $file = $this->dir . '/' . ltrim($candidate, '/');
            $real = realpath($file);
            if ($real !== false && is_file($real) && str_starts_with(str_replace('\\', '/', $real), $this->dir . '/') && $this->isImage($real)) {
                return ['kind' => 'package', 'path' => str_replace('\\', '/', $real), 'ref' => $candidate];
            }
        }
        return ['kind' => 'missing', 'path' => '', 'ref' => $ref];
    }

    // ── 读 products.json ─────────────────────────────────────────────

    private function readJson(string $json): void
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            $this->error('package_bad_json');
            return;
        }
        if (($data['format'] ?? '') !== self::FORMAT || (int) ($data['version'] ?? 0) !== 1) {
            $this->error('package_bad_format', ['format' => (string) ($data['format'] ?? '')]);
            return;
        }
        $this->lang = is_string($data['lang'] ?? null) ? trim($data['lang']) : '';
        foreach (array_slice(is_array($data['categories'] ?? null) ? $data['categories'] : [], 0, self::MAX_CATEGORIES) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $this->categories[] = [
                'key' => self::str($row['key'] ?? ''),
                'name' => self::str($row['name'] ?? ''),
                'parent' => self::str($row['parent'] ?? ''),
                'image' => self::str($row['image'] ?? ''),
                'sort_order' => (int) ($row['sort_order'] ?? 0),
            ];
        }
        $products = is_array($data['products'] ?? null) ? $data['products'] : [];
        if (count($products) > self::MAX_PRODUCTS) {
            $this->error('package_too_many', ['max' => (string) self::MAX_PRODUCTS]);
            $products = array_slice($products, 0, self::MAX_PRODUCTS);
        }
        foreach ($products as $row) {
            if (is_array($row)) {
                $this->products[] = self::product($row);
            }
        }
        foreach (is_array($data['spec_definitions'] ?? null) ? $data['spec_definitions'] : [] as $def) {
            if (is_array($def)) $this->specDefinitions[] = $def;
        }
    }

    /**
     * 未定的列（预览里还没选「对应到哪个参数」或「不导入」）的个数；建任务前必须是 0。
     */
    public function undecidedColumns(): int
    {
        return count(array_filter($this->columns, static fn (array $column): bool => $column['mapping'] === ''));
    }

    /** @return array<string,string> 已选定的列对应（存进任务，后台执行时按同一对应读包） */
    public function columnMapping(): array
    {
        $out = [];
        foreach ($this->columns as $column) {
            if ($column['mapping'] !== '') $out[$column['header']] = $column['mapping'];
        }
        return $out;
    }

    /** @param array<array-key,mixed> $raw @return array<string,string> */
    private static function columnMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $header => $code) {
            $header = trim((string) $header);
            $code = is_string($code) ? trim($code) : '';
            if ($header === '' || mb_strlen($header) > 200) continue;
            if ($code === '-' || preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $code) === 1) $out[$header] = $code;
        }
        return $out;
    }

    // ── 读表格 ───────────────────────────────────────────────────────

    private function firstTable(): ?string
    {
        foreach (['products.xlsx', 'products.csv'] as $name) {
            if (is_file($this->dir . '/' . $name)) {
                return $this->dir . '/' . $name;
            }
        }
        foreach (glob($this->dir . '/*.{xlsx,csv}', GLOB_BRACE) ?: [] as $file) {
            return str_replace('\\', '/', $file);
        }
        return null;
    }

    private function readTable(string $file): void
    {
        $table = str_ends_with(strtolower($file), '.xlsx') ? ProductImportXlsxReader::read($file) : self::readCsv($file);
        foreach ($table['errors'] as $message) {
            $this->error('table_unreadable', ['detail' => $message]);
        }
        $columns = [];
        $extra = [];
        foreach ($table['headers'] as $index => $header) {
            $normalized = strtolower((string) preg_replace('/[\s_\-()（）]+/u', '', (string) $header));
            $known = false;
            foreach (self::COLUMNS as $field => $aliases) {
                if (in_array($normalized, array_map('strtolower', $aliases), true)) {
                    $known = true;
                    $columns[$field] ??= $index;
                }
            }
            // 2.3.4：不认识的列列出来，由预览选「对应到参数」或「不导入」（以前悄悄丢掉）
            $label = trim((string) $header);
            if (!$known && $label !== '' && !isset($extra[$label])) {
                $extra[$label] = $index;
                $this->columns[] = ['header' => $label, 'mapping' => $this->specColumns[$label] ?? ''];
            }
        }
        if (!isset($columns['title'])) {
            $this->error('table_missing_title');
            return;
        }
        $specColumns = [];
        foreach ($extra as $label => $index) {
            $code = $this->specColumns[$label] ?? '';
            if ($code === '' || $code === '-') continue;
            if (isset($specColumns[$code])) {
                $this->error('spec_column_duplicate', ['code' => $code, 'a' => $specColumns[$code][0], 'b' => $label]);
                continue;
            }
            $specColumns[$code] = [$label, $index];
        }
        $categoryKeys = [];
        foreach (array_slice($table['rows'], 0, self::MAX_PRODUCTS) as $cells) {
            $cell = static fn (string $field): string => isset($columns[$field]) ? trim((string) ($cells[$columns[$field]] ?? '')) : '';
            $parentName = $cell('category');
            $childName = $cell('subcategory');
            $categoryKey = '';
            if ($parentName !== '') {
                $parentKey = self::slugKey($parentName);
                $categoryKeys[$parentKey] ??= ['key' => $parentKey, 'name' => $parentName, 'parent' => '', 'image' => '', 'sort_order' => count($categoryKeys)];
                $categoryKey = $parentKey;
                if ($childName !== '') {
                    $childKey = $parentKey . '-' . self::slugKey($childName);
                    $categoryKeys[$childKey] ??= ['key' => $childKey, 'name' => $childName, 'parent' => $parentKey, 'image' => '', 'sort_order' => count($categoryKeys)];
                    $categoryKey = $childKey;
                }
            }
            $specValues = [];
            foreach ($specColumns as $code => [, $index]) {
                $value = trim((string) ($cells[$index] ?? ''));
                if ($value !== '') $specValues[$code] = $value;
            }
            $this->products[] = self::product([
                'key' => $cell('key'), 'source_url' => $cell('source_url'), 'slug' => $cell('slug'),
                'category' => $categoryKey, 'title' => $cell('title'), 'model' => $cell('model'),
                'cover' => $cell('cover'), 'images' => $cell('images'), 'param_images' => $cell('param_images'),
                'summary' => $cell('summary'), 'content' => $cell('content'), 'specs' => $cell('specs'),
                'status' => $cell('status') === '' ? 1 : (int) $cell('status'), 'sort_order' => (int) $cell('sort_order'),
                'spec_values' => $specValues,
            ]);
        }
        if (count($table['rows']) > self::MAX_PRODUCTS) {
            $this->error('package_too_many', ['max' => (string) self::MAX_PRODUCTS]);
        }
        $this->categories = array_values($categoryKeys);
    }

    /** @return array{headers:list<string>,rows:list<list<string>>,errors:list<string>} */
    private static function readCsv(string $file): array
    {
        $handle = fopen($file, 'r');
        if ($handle === false) {
            return ['headers' => [], 'rows' => [], 'errors' => ['csv']];
        }
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }
        $headers = [];
        $rows = [];
        while (($cells = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            $cells = array_map(static fn ($c): string => (string) ($c ?? ''), $cells);
            if ($headers === []) {
                $headers = array_map('trim', $cells);
                continue;
            }
            if (implode('', array_map('trim', $cells)) !== '') {
                $rows[] = $cells;
            }
        }
        fclose($handle);
        return ['headers' => $headers, 'rows' => $rows, 'errors' => []];
    }

    // ── 归一 ─────────────────────────────────────────────────────────

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function product(array $row): array
    {
        $content = is_string($row['content'] ?? null) ? $row['content'] : '';
        [$contentImages, $external] = self::contentImages($content);
        return [
            'key' => mb_substr(self::str($row['key'] ?? ''), 0, 120),
            'source_url' => mb_substr(self::str($row['source_url'] ?? ''), 0, 500),
            'slug' => mb_substr(self::str($row['slug'] ?? ''), 0, 200),
            'category' => self::str($row['category'] ?? ''),
            'title' => mb_substr(self::str($row['title'] ?? ''), 0, 255),
            'model' => mb_substr(self::str($row['model'] ?? ''), 0, 100),
            'cover' => self::str($row['cover'] ?? ''),
            'images' => self::list($row['images'] ?? []),
            'param_images' => self::list($row['param_images'] ?? []),
            'summary' => self::str($row['summary'] ?? ''),
            'content' => $content,
            'content_images' => $contentImages,
            'content_external' => $external,
            'specs' => self::normalizeSpecs($row['specs'] ?? []),
            'status' => isset($row['status']) ? (((int) $row['status']) === 0 ? 0 : 1) : 1,
            'sort_order' => (int) ($row['sort_order'] ?? 0),
            'spec_values' => self::specValues($row['spec_values'] ?? []),
        ];
    }

    /** @return array<string,mixed> 2.3.4 结构化参数：参数代码 => 原值（预览与执行时按定义换算） */
    private static function specValues(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $code => $item) {
            if (is_string($code) && trim($code) !== '' && (is_scalar($item) || is_array($item))) {
                $out[trim($code)] = $item;
            }
        }
        return $out;
    }

    /**
     * 详情里 <img src> 引用的图：包内路径与本站 /uploads/ 要导入 / 校验；外部网址只计数（导入后仍是外链）。
     * @return array{0:list<string>,1:int}
     */
    public static function contentImages(string $html): array
    {
        $refs = [];
        $external = 0;
        preg_match_all('~<img\b[^>]*?\ssrc\s*=\s*(["\'])(.*?)\1~is', $html, $matches);
        foreach ($matches[2] as $src) {
            $src = trim(html_entity_decode($src, ENT_QUOTES | ENT_HTML5));
            if ($src === '' || str_starts_with(strtolower($src), 'data:')) {
                continue;
            }
            if (preg_match('#^([a-z][a-z0-9+.-]*:)?//#i', $src) === 1) {
                $external++;
            } elseif (!in_array($src, $refs, true)) {
                $refs[] = $src;
            }
        }
        return [$refs, $external];
    }

    /** @return list<string> 列表或 | , 分隔的字符串 */
    private static function list(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = str_starts_with(trim($value), '[') ? json_decode($value, true) : null;
            $value = is_array($decoded) ? $decoded : preg_split('/[|\n]+/', $value);
        }
        $out = [];
        foreach (is_array($value) ? $value : [] as $item) {
            $item = self::str($item);
            if ($item !== '' && !in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /** @return array<string,string> 对象，或每行「名称:值」 */
    public static function normalizeSpecs(mixed $value): array
    {
        if (is_string($value)) {
            $pairs = [];
            foreach (preg_split('/\r\n|\r|\n/', $value) ?: [] as $line) {
                $parts = explode(':', str_replace('：', ':', $line), 2);
                if (count($parts) === 2 && trim($parts[0]) !== '') {
                    $pairs[trim($parts[0])] = trim($parts[1]);
                }
            }
            return $pairs;
        }
        $out = [];
        foreach (is_array($value) ? $value : [] as $name => $item) {
            // 也认 [{name, value}] / [{key, value}] 的列表写法（后台和旧版导入存的就是这种）
            if (is_int($name) && is_array($item)) {
                $name = self::str($item['name'] ?? $item['key'] ?? '');
                $item = $item['value'] ?? '';
            }
            if (is_string($name) && trim($name) !== '' && is_scalar($item)) {
                $out[trim($name)] = trim((string) $item);
            }
        }
        return $out;
    }

    private static function slugKey(string $name): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        return $slug !== '' ? $slug : 'c-' . substr(md5($name), 0, 8);
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function isImage(string $file): bool
    {
        return in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true);
    }

    /** @param array<string,string> $params */
    private function error(string $code, array $params = []): void
    {
        $this->errors[] = ['code' => $code, 'params' => $params];
    }
}
