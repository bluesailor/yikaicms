<?php
/**
 * 产品导入计划（2.0）：把导入包和本站现状对上——分类新建还是沿用、每款产品新增还是更新，
 * 以及导入前的图片校验。只读不写库，结果给预览界面，也是执行器的输入。
 *
 * 错误（这一行不导入）：没有名称、分类找不到、没有主图、图片找不到、几款产品都拿别的分类 / 上级分类的图当主图。
 * 警告（照常导入、预览标黄）：只有这一款的主图与某个分类图相同、同一张图被多个产品当主图、图片短边过小、
 * 包里用了参数图而这一款没有、详情里有外链图、本站导入后又改过。
 * 「主图是分类图」按文件 MD5 比，本小类自己的图除外（小类图常取自它的产品）——
 * 这条就是 FHZN Washer 三款产品显示大类展会拼图的那种错。
 */

declare(strict_types=1);

require_once __DIR__ . '/ProductImportSpecs.php';

interface ProductImportSite
{
    /** @return list<array{id:int,slug:string,name:string,parent_id:int,image:string}> 本语言的产品分类 */
    public function categories(): array;

    /** @return array{id:int,title:string,slug:string}|null */
    public function productByImportKey(string $key): ?array;

    /** @return array{id:int,title:string,slug:string}|null */
    public function productBySlug(string $slug): ?array;

    /** @return array{id:int,title:string,slug:string}|null */
    public function productByModelTitle(string $model, string $title): ?array;

    /** 本站 /uploads/… 文件的绝对路径；不存在返回 null。 */
    public function sitePath(string $url): ?string;

    /** 本站图片的 MD5；导入时压过尺寸的图返回原文件的 MD5（与导入包里的同一张图对得上）。 */
    public function imageMd5(string $url): ?string;

    /**
     * 与导入包比较用的产品现值。images / param_images 是网址列表，specs 是 JSON 原文。
     * @return array{title:string,model:string,summary:string,content:string,specs:string,cover:string,images:list<string>,
     *   param_images:list<string>,category_id:int,updated_at:int,synced_at:int}|null
     */
    public function product(int $id): ?array;
}

/**
 * 2.3.4：结构化参数与身份核对要的本站数据。单独一个接口，旧的 ProductImportSite 实现（测试替身）不用跟着改；
 * 没实现它的站点按「本站没有参数定义」预览，身份核对只比三种匹配各自的第一条。
 */
interface ProductImportSpecSite
{
    /** 导入的语言（选项名称、文本值按它） */
    public function specLang(): string;

    /** @return array<string,array<string,mixed>> 代码 => 本站参数定义；表还没建时 [] */
    public function specDefinitions(): array;

    /** @return list<array<string,mixed>> 这款产品已发布的参数值（共用的 + 本语言文本），条目格式 */
    public function specValues(int $productId): array;

    /** 与这款产品共用参数值的其他语言版本数 */
    public function translationCount(int $productId): int;

    /** @return list<array{id:int,title:string,slug:string}> 型号 + 名称相同的全部产品（判断是否有歧义） */
    public function productsByModelTitle(string $model, string $title): array;
}

final class ProductImportPlanner
{
    public const MIN_IMAGE_SIDE = 300;

    /** @var array<string,string|null> 绝对路径 => md5 */
    private array $md5 = [];

    public function __construct(private ProductImportPackage $package, private ProductImportSite $site)
    {
    }

    /**
     * @return array{
     *   categories:list<array<string,mixed>>,
     *   products:list<array<string,mixed>>,
     *   summary:array<string,int>,
     *   errors:list<array{code:string,params:array<string,string>}>
     * }
     */
    public function plan(): array
    {
        // ── 结构化参数（2.3.4）：包里的定义、表格列对应 ──
        $specSite = $this->site instanceof ProductImportSpecSite ? $this->site : null;
        $specLang = $specSite?->specLang() ?? $this->package->lang;
        $siteDefs = $specSite?->specDefinitions() ?? [];
        $spec = ProductImportSpecs::definitions($this->package->specDefinitions, $siteDefs, $specLang);
        $specDefs = $spec['defs'];
        $columns = [];
        foreach ($this->package->columns as $column) {
            $suggestion = ProductImportSpecs::suggest($column['header'], $specDefs, $specLang);
            $columns[] = $column + ['suggestion' => $suggestion];
        }
        $specLabels = [];
        foreach ($specDefs as $code => $def) {
            $specLabels[$code] = ProductSpecDefs::label($def, $specLang);
        }

        $siteCategories = $this->site->categories();
        $siteBySlug = [];
        foreach ($siteCategories as $category) {
            $siteBySlug[$category['slug']] = $category;
        }

        // ── 分类 ──
        $categories = [];
        $byKey = [];
        $siteSlugForKey = [];
        foreach ($this->package->categories as $index => $category) {
            $issues = [];
            if ($category['key'] === '' || $category['name'] === '') {
                $issues[] = self::issue('category_incomplete');
            } elseif (isset($byKey[$category['key']])) {
                $issues[] = self::issue('category_duplicate_key', ['key' => $category['key']]);
            }
            $existing = $siteBySlug[$category['key']] ?? $this->findByName($siteCategories, $category['name'], $category['parent'], $siteBySlug);
            $row = $category + [
                'index' => $index,
                'action' => $existing !== null ? 'existing' : 'create',
                'site_id' => $existing['id'] ?? 0,
                'errors' => $issues,
                'warnings' => [],
            ];
            if ($existing !== null && $existing['name'] !== $category['name']) {
                $row['warnings'][] = self::issue('category_name_differs', ['site' => $existing['name']]);
            }
            if ($issues === []) {
                $byKey[$category['key']] = count($categories);
                if ($existing !== null) {
                    $siteSlugForKey[$category['key']] = $existing['slug'];
                }
            }
            $categories[] = $row;
        }
        foreach ($categories as $i => $category) {
            $parent = (string) $category['parent'];
            if ($parent !== '' && !isset($byKey[$parent]) && !isset($siteBySlug[$parent])) {
                $categories[$i]['errors'][] = self::issue('category_parent_missing', ['parent' => $parent]);
            }
        }

        // 分类图 MD5 → 分类键（包里的 + 本站的）；本站分类以 slug 为键，与包里的键同一命名空间
        $categoryImages = [];
        foreach ($categories as $category) {
            $md5 = $this->md5Of((string) $category['image']);
            if ($md5 !== null) {
                $categoryImages[$md5][] = (string) $category['key'];
            }
        }
        foreach ($siteCategories as $category) {
            $md5 = $category['image'] !== '' ? $this->site->imageMd5($category['image']) : null;
            if ($md5 !== null) {
                $categoryImages[$md5][] = $category['slug'];
            }
        }
        $categoryImages = array_map('array_unique', $categoryImages);

        // ── 产品 ──
        $usesParamImages = false;
        $coverCount = [];
        foreach ($this->package->products as $product) {
            $usesParamImages = $usesParamImages || $product['param_images'] !== [];
            $md5 = $this->md5Of((string) $product['cover']);
            if ($md5 !== null) {
                $coverCount[$md5] = ($coverCount[$md5] ?? 0) + 1;
            }
        }
        $products = [];
        $seenKeys = [];
        $seenSlugs = [];
        foreach ($this->package->products as $index => $product) {
            $errors = [];
            $warnings = [];
            if ($product['title'] === '') {
                $errors[] = self::issue('title_missing');
            }
            $categoryKey = (string) $product['category'];
            if ($categoryKey !== '' && !isset($byKey[$categoryKey]) && !isset($siteBySlug[$categoryKey])) {
                $errors[] = self::issue('category_unknown', ['category' => $categoryKey]);
            }
            foreach (['key' => $seenKeys, 'slug' => $seenSlugs] as $field => $seen) {
                $value = (string) $product[$field];
                if ($value !== '' && isset($seen[$value])) {
                    $errors[] = self::issue('duplicate_in_package', ['field' => $field, 'value' => $value, 'row' => (string) ($seen[$value] + 1)]);
                }
            }
            if ($product['key'] !== '') {
                $seenKeys[$product['key']] ??= $index;
            }
            if ($product['slug'] !== '') {
                $seenSlugs[$product['slug']] ??= $index;
            }

            // 图片
            $images = ['cover' => [], 'images' => [], 'param_images' => [], 'content' => []];
            if ($product['cover'] === '') {
                $errors[] = self::issue('cover_missing');
            }
            $roles = ['cover' => [$product['cover']], 'images' => $product['images'], 'param_images' => $product['param_images'], 'content' => $product['content_images']];
            foreach ($roles as $role => $refs) {
                foreach ($refs as $ref) {
                    if ($ref === '') {
                        continue;
                    }
                    $resolved = $this->package->resolveImage((string) $ref);
                    if ($resolved['kind'] === 'missing' || $resolved['kind'] === 'invalid') {
                        $errors[] = self::issue($resolved['kind'] === 'invalid' ? 'image_not_allowed' : 'image_not_found', ['image' => (string) $ref]);
                        continue;
                    }
                    $images[$role][] = $resolved + ['md5' => (string) $this->fileMd5($resolved['path'])];
                }
            }
            $cover = $images['cover'][0] ?? null;
            if ($cover !== null) {
                // 本分类自己的图不算（包里的键与按名称对上的本站分类 slug 都算「自己」）
                $own = array_filter([$categoryKey, $siteSlugForKey[$categoryKey] ?? '']);
                $others = array_values(array_diff($categoryImages[$cover['md5']] ?? [], $own));
                // 几款产品都用某个分类的图当主图：多半是分类图（展会拼图之类）被误用了，不导入。
                // 只有这一款用：多半是分类图取自这款产品（FHZN 实测 6 例都是），提醒确认即可。
                if ($others !== [] && ($coverCount[$cover['md5']] ?? 0) > 1) {
                    $errors[] = self::issue('cover_is_category_image', ['categories' => implode(', ', $others), 'count' => (string) $coverCount[$cover['md5']]]);
                } elseif ($others !== []) {
                    $warnings[] = self::issue('cover_matches_category_image', ['categories' => implode(', ', $others)]);
                }
                if (($coverCount[$cover['md5']] ?? 0) > 1) {
                    $warnings[] = self::issue('cover_shared', ['count' => (string) $coverCount[$cover['md5']]]);
                }
                $size = @getimagesize($cover['path']);
                if (is_array($size) && min((int) $size[0], (int) $size[1]) < self::MIN_IMAGE_SIDE) {
                    $warnings[] = self::issue('image_small', ['size' => $size[0] . '×' . $size[1]]);
                }
            }
            if ($usesParamImages && $product['param_images'] === []) {
                $warnings[] = self::issue('param_image_missing');
            }
            if ($product['content_external'] > 0) {
                $warnings[] = self::issue('content_external_image', ['count' => (string) $product['content_external']]);
            }

            // 重复：导入键 → 别名 → 型号 + 名称（优先级不变）。
            // 2.3.4：三种都查；指向不同的产品、或只靠型号 + 名称而它对上了好几款，就是身份冲突——这一行不导入，绝不合并。
            [$match, $matchedBy, $conflictIds] = $this->identity($product, $specSite);
            if ($conflictIds !== []) {
                $errors[] = self::issue('identity_conflict', ['ids' => implode(', ', $conflictIds)]);
            }

            // 结构化参数：包里给了的参数换算成值（出错的参数是这一行的错误）
            $specPatch = [];
            if ($product['spec_values'] !== []) {
                $parsed = ProductImportSpecs::patch($product['spec_values'], $specDefs, $specLang);
                $specPatch = $parsed['patch'];
                array_push($errors, ...$parsed['errors']);
                foreach (array_keys($specPatch) as $code) {
                    if ((int) ($specDefs[$code]['status'] ?? 1) !== 1) {
                        $errors[] = self::issue('spec_value', ['name' => $specLabels[$code] ?? $code, 'message' => __('spec_def_disabled')]);
                    }
                }
            }

            // 与本站比较：哪些字段真的变了；全没变的更新行，预览里默认跳过
            $changes = null;
            if ($match !== null && $errors === []) {
                $current = $this->site->product((int) $match['id']);
                if ($current !== null) {
                    $changes = $this->changes($product, $images, $current, $siteSlugForKey[$categoryKey] ?? $categoryKey, $siteCategories);
                    if ((int) $current['synced_at'] > 0 && (int) $current['updated_at'] > (int) $current['synced_at']) {
                        $warnings[] = self::issue('edited_on_site');
                    }
                }
                if ($specPatch !== [] && $specSite !== null) {
                    $before = $specSite->specValues((int) $match['id']);
                    $specChanged = ProductImportSpecs::changedCodes($before, ProductImportSpecs::merge($before, $specPatch, $specDefs, $specLang));
                    $changes = array_merge($changes ?? [], array_map(static fn (string $code): string => 'spec:' . $code, $specChanged));
                    // 改了各语言共用的值：其他语言版本跟着变
                    $shared = array_filter($specChanged, static fn (string $code): bool => ($specDefs[$code]['value_type'] ?? '') !== 'text');
                    $siblings = $shared !== [] ? $specSite->translationCount((int) $match['id']) : 0;
                    if ($siblings > 0) {
                        $warnings[] = self::issue('spec_shared_change', ['count' => (string) $siblings]);
                    }
                }
            }

            $products[] = [
                'index' => $index,
                'key' => $product['key'],
                'title' => $product['title'],
                'category' => $categoryKey,
                'action' => $errors !== [] ? 'error' : ($match !== null ? 'update' : 'create'),
                'match' => $match === null ? null : $match + ['by' => $matchedBy],
                'changes' => $changes,
                'spec' => array_keys($specPatch),
                'images' => $images,
                'errors' => $errors,
                'warnings' => $warnings,
            ];
        }

        $summary = ['categories' => count($categories), 'categories_new' => 0, 'products' => count($products),
            'create' => 0, 'update' => 0, 'unchanged' => 0, 'error' => 0, 'warnings' => 0];
        foreach ($categories as $category) {
            $summary['categories_new'] += $category['action'] === 'create' ? 1 : 0;
            $summary['error'] += $category['errors'] !== [] ? 1 : 0;
        }
        foreach ($products as $product) {
            $summary[$product['action']]++;
            $summary['unchanged'] += $product['changes'] === [] ? 1 : 0;
            $summary['warnings'] += $product['warnings'] !== [] ? 1 : 0;
        }
        return ['categories' => $categories, 'products' => $products, 'summary' => $summary,
            'errors' => array_merge($this->package->errors, $spec['errors']),
            // 2.3.4：包里的参数定义（create / existing / conflict / invalid）、不认识的表格列（未定的不能建任务）、参数名称
            'spec_definitions' => $spec['rows'], 'columns' => $columns, 'columns_undecided' => $this->package->undecidedColumns(),
            'spec_labels' => $specLabels];
    }

    /**
     * 导入键 → 别名 → 型号 + 名称，第一种对上的就是要更新的产品（与 2.0 相同）；另外返回冲突的产品 id：
     * 三种匹配指向不同的产品，或者只靠型号 + 名称、而它对上了不止一款。
     *
     * @param array<string,mixed> $product
     * @return array{0:?array{id:int,title:string,slug:string},1:string,2:list<int>}
     */
    private function identity(array $product, ?ProductImportSpecSite $specSite): array
    {
        $found = [];
        if ($product['key'] !== '' && ($row = $this->site->productByImportKey($product['key'])) !== null) {
            $found['key'] = [$row];
        }
        if ($product['slug'] !== '' && ($row = $this->site->productBySlug($product['slug'])) !== null) {
            $found['slug'] = [$row];
        }
        if ($product['model'] !== '' && $product['title'] !== '') {
            $rows = $specSite !== null ? $specSite->productsByModelTitle($product['model'], $product['title'])
                : array_values(array_filter([$this->site->productByModelTitle($product['model'], $product['title'])]));
            if ($rows !== []) $found['model_title'] = $rows;
        }
        if ($found === []) {
            return [null, '', []];
        }
        $by = (string) array_key_first($found);
        $match = $found[$by][0];
        $strong = array_values(array_unique(array_map(static fn (array $rows): int => (int) $rows[0]['id'], array_intersect_key($found, ['key' => 1, 'slug' => 1]))));
        $loose = array_map(static fn (array $row): int => (int) $row['id'], $found['model_title'] ?? []);
        $conflict = count($strong) > 1                                   // 导入键与别名指向不同的产品
            || ($strong !== [] && $loose !== [] && !in_array($strong[0], $loose, true))   // 型号 + 名称对上的不是这一款
            || ($strong === [] && count($loose) > 1);                    // 只靠型号 + 名称，却对上好几款
        if (!$conflict) {
            return [$match, $by, []];
        }
        $ids = array_values(array_unique(array_merge($strong, $loose)));
        sort($ids);
        return [$match, $by, $ids];
    }

    /**
     * @param list<array{id:int,slug:string,name:string,parent_id:int,image:string}> $site
     * @param array<string,array<string,mixed>> $siteBySlug
     * @return array{id:int,slug:string,name:string,parent_id:int,image:string}|null
     */
    private function findByName(array $site, string $name, string $parentKey, array $siteBySlug): ?array
    {
        $normalize = static fn (string $value): string => strtolower((string) preg_replace('/\s+/u', ' ', trim($value)));
        $parentId = $parentKey === '' ? 0 : (int) ($siteBySlug[$parentKey]['id'] ?? -1);
        foreach ($site as $category) {
            if ($normalize($category['name']) === $normalize($name) && ($parentKey === '' ? $category['parent_id'] === 0 : $category['parent_id'] === $parentId)) {
                return $category;
            }
        }
        return null;
    }

    /**
     * 包里给了、且与本站现值不同的字段。图片按文件 MD5 比，详情里的图也是；详情末尾的参数图区块不算详情。
     * @param array<string,mixed> $product @param array<string,list<array<string,string>>> $images
     * @param array<string,mixed> $current @param list<array{id:int,slug:string,name:string,parent_id:int,image:string}> $siteCategories
     * @return list<string>
     */
    private function changes(array $product, array $images, array $current, string $categorySlug, array $siteCategories): array
    {
        $changed = [];
        if ($product['title'] !== trim((string) $current['title'])) {
            $changed[] = 'title';
        }
        foreach (['model', 'summary'] as $field) {
            if ($product[$field] !== '' && $product[$field] !== trim((string) $current[$field])) {
                $changed[] = $field;
            }
        }
        if ($product['category'] !== '') {
            $slug = '';
            foreach ($siteCategories as $category) {
                $slug = $category['id'] === (int) $current['category_id'] ? $category['slug'] : $slug;
            }
            if ($slug !== $categorySlug) {
                $changed[] = 'category';
            }
        }
        if ($product['specs'] !== [] && $product['specs'] !== ProductImportPackage::normalizeSpecs(json_decode((string) $current['specs'], true))) {
            $changed[] = 'specs';
        }
        $site = fn (array $urls): array => array_values(array_unique(array_map(fn (string $url): string => (string) $this->site->imageMd5($url), $urls)));
        $mine = static fn (array $list): array => array_values(array_unique(array_column($list, 'md5')));
        if ($images['cover'] !== [] && $images['cover'][0]['md5'] !== (string) $this->site->imageMd5((string) $current['cover'])) {
            $changed[] = 'cover';
        }
        foreach (['images', 'param_images'] as $role) {
            if ($product[$role] !== [] && $mine($images[$role]) !== $site($current[$role])) {
                $changed[] = $role;
            }
        }
        if ($product['content'] !== '') {
            $siteContent = (string) preg_replace('~\s*<div class="yk-product-param-images">.*?</div>~s', '', (string) $current['content']);
            $packageMd5 = function (string $src): ?string {
                $resolved = $this->package->resolveImage($src);
                return $resolved['path'] !== '' ? $this->fileMd5($resolved['path']) : null;
            };
            if (self::comparableContent($product['content'], $packageMd5) !== self::comparableContent($siteContent, fn (string $src): ?string => $this->site->imageMd5($src))) {
                $changed[] = 'content';
            }
        }
        return $changed;
    }

    /** 图片地址换成文件 MD5、空白归一，两边写法不同但内容相同就算没变。 */
    private static function comparableContent(string $html, callable $md5): string
    {
        $html = (string) preg_replace_callback('~(<img\b[^>]*?\ssrc\s*=\s*)(["\'])(.*?)\2~is', static function (array $m) use ($md5): string {
            $src = trim(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5));
            return $m[1] . '"' . ($md5($src) ?? $src) . '"';
        }, $html);
        return trim((string) preg_replace('/\s+/u', ' ', $html));
    }

    private function md5Of(string $ref): ?string
    {
        if ($ref === '') {
            return null;
        }
        $resolved = $this->package->resolveImage($ref);
        return $resolved['path'] !== '' ? $this->fileMd5($resolved['path']) : null;
    }

    private function fileMd5(string $path): ?string
    {
        if (!array_key_exists($path, $this->md5)) {
            $hash = is_file($path) ? md5_file($path) : false;
            $this->md5[$path] = $hash === false ? null : $hash;
        }
        return $this->md5[$path];
    }

    /** @param array<string,string> $params @return array{code:string,params:array<string,string>} */
    private static function issue(string $code, array $params = []): array
    {
        return ['code' => $code, 'params' => $params];
    }
}
