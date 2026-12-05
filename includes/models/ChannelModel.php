<?php
declare(strict_types=1);

class ChannelModel extends Model
{
    /** Page navigation entries for one language, shared by both design surfaces. */
    public function websitePages(string $lang): array
    {
        return db()->fetchAll(
            'SELECT c.*, p.name AS parent_name,'
            . ' (SELECT MAX(ct.updated_at) FROM ' . DB_PREFIX . 'contents ct'
            . ' WHERE ct.channel_id = c.id AND ct.lang = c.lang AND ct.deleted_at IS NULL) AS content_updated_at'
            . ' FROM ' . $this->tableName() . ' c'
            . ' LEFT JOIN ' . $this->tableName() . ' p ON p.id = c.parent_id'
            . ' WHERE c.type IN (?, ?) AND c.lang = ?'
            . ' ORDER BY c.parent_id ASC, c.sort_order ASC, c.id ASC',
            ['page', 'album', $lang]
        );
    }

    protected string $table = 'channels';
    protected string $defaultOrder = 'sort_order ASC, id ASC';

    /**
     * Resolve preset identity without changing existing URLs, hierarchy or content.
     * Disabled channels still occupy their identity. Ambiguous matches fail closed.
     * @return array{status:string,channel:?array}
     */
    public function matchPreset(array $definition, string $lang, int $parentId = 0): array
    {
        $slug = strtolower(trim((string) ($definition['slug'] ?? '')));
        $type = (string) ($definition['type'] ?? 'list');
        $name = mb_strtolower(trim((string) ($definition['name'] ?? $slug)));
        $aliases = [$slug];
        $baseSlug = $slug;
        $suffix = '-' . strtolower($lang);
        if (str_ends_with($baseSlug, $suffix)) $baseSlug = substr($baseSlug, 0, -strlen($suffix));
        $catalog = require ROOT_PATH . '/includes/channel_catalog.php';
        foreach ($catalog['items'] as $item) {
            $known = array_merge([$item['slug']], $item['aliases'] ?? []);
            if (in_array($baseSlug, $known, true)) {
                foreach ($known as $alias) {
                    $aliases[] = $alias;
                    $aliases[] = $alias . $suffix;
                }
                break;
            }
        }
        $rows = db()->fetchAll('SELECT id, slug, name, type, lang, parent_id, status FROM '
            . $this->tableName() . ' ORDER BY id ASC');
        $matches = [];
        $occupied = null;
        foreach ($rows as $row) {
            $rowSlug = strtolower((string) $row['slug']);
            if ($rowSlug === $slug) $occupied = $row;
            if ((string) $row['lang'] !== $lang || (int) $row['parent_id'] !== $parentId) continue;
            if (in_array($rowSlug, $aliases, true)
                || ($name !== '' && mb_strtolower(trim((string) $row['name'])) === $name)) {
                $matches[] = $row;
            }
        }
        if (count($matches) === 1 && (string) $matches[0]['type'] === $type) {
            return ['status' => 'existing', 'channel' => $matches[0]];
        }
        if ($matches !== [] || $occupied !== null) {
            return ['status' => 'conflict', 'channel' => $matches[0] ?? $occupied];
        }
        return ['status' => 'new', 'channel' => null];
    }

    /** Change only a single page's slug; never rewrite its Blox or legacy content. */
    public function updatePageSlug(int $id, string $slug, string $expectedSlug): array
    {
        $page = $this->findWhere(['id' => $id, 'type' => 'page']);
        if (!$page || (string) $page['slug'] !== $expectedSlug) {
            throw new RuntimeException(__('blox_save_conflict'));
        }
        $slug = strtolower(trim($slug));
        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,98}[a-z0-9])?$/D', $slug)) {
            throw new RuntimeException(__('blox_page_url_invalid'));
        }
        if ($slug === $expectedSlug) {
            return $page;
        }
        // Fixed controller routes cannot be assigned to ordinary content pages.
        $reserved = ['index', 'admin', 'install', 'api', 'search', 'product', 'download', 'album', 'job', 'contact', 'history', 'login', 'register', 'member'];
        if (in_array($slug, $reserved, true) || in_array($expectedSlug, $reserved, true)
            || (class_exists('LanguageRegistry') && LanguageRegistry::isReservedSlug($slug))
            || $this->count(['slug' => $slug]) > 0) {
            throw new RuntimeException(__('blox_page_url_unavailable'));
        }
        $changed = db()->update('channels', ['slug' => $slug, 'updated_at' => time()], 'id = ? AND slug = ?', [$id, $expectedSlug]);
        if (!$changed) {
            throw new RuntimeException(__('blox_save_conflict'));
        }
        if (function_exists('do_action')) do_action('data_changed', $this->table, $id);
        return array_merge($page, ['slug' => $slug]);
    }

    /**
     * 按 slug 查找
     */
    public function findBySlug(string $slug): ?array
    {
        return db()->fetchOne(
            "SELECT * FROM {$this->tableName()} WHERE slug = ? AND status = 1",
            [$slug]
        );
    }

    /**
     * 按 slug 查找（多语言感知：先找当前语言的翻译版本）
     */
    public function findBySlugLang(string $slug): ?array
    {
        if (!isMultiLangEnabled('channels')) {
            return $this->findBySlug($slug);
        }
        $lang = siteLang();
        // 1) 直接匹配：slug + 当前语言 — 处理 slug 本身就带语言后缀的情形
        //    (e.g. slug='contact-en', lang='en') 以及 slug 是该 lang 的源 slug.
        $direct = db()->fetchOne(
            "SELECT * FROM {$this->tableName()} WHERE slug = ? AND lang = ? AND status = 1",
            [$slug, $lang]
        );
        if ($direct) return $direct;
        // 2) 通过 translation_group_id 跨语言映射：先找任意 lang 的同 slug 行
        $src = db()->fetchOne("SELECT * FROM {$this->tableName()} WHERE slug = ? AND status = 1", [$slug]);
        if (!$src) return null;
        if ($src['lang'] === $lang) return $src;
        $groupId = (int)($src['translation_group_id'] ?: $src['id']);
        $translated = db()->fetchOne(
            "SELECT * FROM {$this->tableName()} WHERE translation_group_id = ? AND lang = ? AND status = 1",
            [$groupId, $lang]
        );
        // 原有写法在 lang===defaultLang 时直接返回 findBySlug(...) — 当 default
        // 被改成 en/ja 后会把 legacy zh-CN 行原样吐回。新逻辑始终优先 siteLang。
        return $translated ?: $src;
    }

    /**
     * 按 id 取栏目并映射到目标语言的翻译兄弟行。
     *
     * 版块配置里存的 channel id 是「建块当时语言」的行——多语言/切语言站点直接
     * find() 会把别的语言渲进当前页面（英文首页冒出中文栏目的实测根因之一）。
     * 语言不匹配且无兄弟行时返回 null（按语言页面宁可不显示，不串语言）；
     * lang 列为空的老站行视为语言无关，原样返回。
     */
    public function siblingForLang(int $id, ?string $lang = null): ?array
    {
        $row = $this->find($id);
        if (!$row || empty($row['status'])) {
            return null;
        }
        // 判据用行数据本身而非 isMultiLangEnabled()：无 lang 列时键不存在、
        // 老站空值同样落到 ''——语言无关，原样返回（也让单测无需绕 schema 探测）。
        $rowLang = (string) ($row['lang'] ?? '');
        if ($rowLang === '') {
            return $row;
        }
        $lang = $lang ?: siteLang();
        if ($rowLang === $lang) {
            return $row;
        }
        $groupId = (int) ($row['translation_group_id'] ?: $row['id']);
        $sibling = db()->fetchOne(
            "SELECT * FROM {$this->tableName()} WHERE translation_group_id = ? AND lang = ? AND status = 1",
            [$groupId, $lang]
        );
        return $sibling ?: null;
    }

    /**
     * 获取子栏目
     */
    public function getByParent(int $parentId = 0, bool $activeOnly = true, bool $navOnly = false, ?string $lang = null): array
    {
        $sql = "SELECT * FROM {$this->tableName()} WHERE parent_id = ?";
        $params = [$parentId];
        if ($activeOnly) {
            $sql .= " AND status = 1";
        }
        if ($navOnly) {
            $sql .= " AND is_nav = 1";
        }
        if ($lang !== null && isMultiLangEnabled('channels')) {
            $sql .= " AND lang = ?";
            $params[] = $lang;
        }
        $sql .= " ORDER BY {$this->defaultOrder}";
        return db()->fetchAll($sql, $params);
    }

    /**
     * 获取导航栏目（含子栏目，产品类动态注入产品分类）
     */
    public function getNav(): array
    {
        $langWhere = '';
        $langParams = [];
        if (isMultiLangEnabled('channels')) {
            $langWhere = ' AND lang = ?';
            $langParams[] = siteLang();
        }
        // 一次取出本语言全部导航栏目，在内存里按父级分组（2.0.5 性能回归：此前每个栏目、每个子栏目各查一次，
        // 一页导航渲染 4 次，光导航就 90 来条查询）。顺序与条件不变：仍只从顶级往下走两层
        $all = db()->fetchAll(
            "SELECT * FROM {$this->tableName()} WHERE status = 1 AND is_nav = 1{$langWhere} ORDER BY {$this->defaultOrder}",
            $langParams
        );
        $byParent = [];
        foreach ($all as $row) {
            $byParent[(int) $row['parent_id']][] = $row;
        }
        $channels = $byParent[0] ?? [];

        foreach ($channels as &$channel) {
            if ($channel['type'] === 'product') {
                // 动态读取产品分类作为子菜单（多层树形，仅 is_nav=1）
                $catSql = 'SELECT * FROM ' . DB_PREFIX . 'product_categories WHERE status = 1 AND is_nav = 1';
                $catParams = [];
                if (isMultiLangEnabled('product_categories')) {
                    $catSql .= ' AND lang = ?';
                    $catParams[] = siteLang();
                }
                $catSql .= ' ORDER BY sort_order ASC, id ASC';
                $allCats = db()->fetchAll($catSql, $catParams);

                // 按 parent_id 分组，递归构建嵌套 children 树。
                // 变量不能叫 $byParent：那是上面按父级分好的栏目，后面的栏目还要用它取自己的子栏目
                // （2.0.5–2.3.6 这里重名，产品中心之后的栏目全都丢了子栏目，编号相同时还会挂上产品分类）
                $categoriesByParent = [];
                foreach ($allCats as $c) {
                    $categoriesByParent[(int)$c['parent_id']][] = $c;
                }
                $build = function (int $pid) use (&$build, $categoriesByParent): array {
                    $out = [];
                    foreach ($categoriesByParent[$pid] ?? [] as $cat) {
                        $out[] = [
                            'id' => 0,
                            'name' => $cat['name'],
                            'slug' => $cat['slug'],
                            'type' => 'product',
                            'link_url' => '',
                            'link_target' => '_self',
                            '_url' => productCategoryUrl($cat),
                            'children' => $build((int)$cat['id']),
                        ];
                    }
                    return $out;
                };
                $channel['children'] = $build(0);
            } else {
                $channel['children'] = $byParent[(int) $channel['id']] ?? [];
                // 孙级（r12 mega menu 消费：子栏目=面板列、孙栏目=列内链接）。
                // 既有消费者（主题导航/移动抽屉）只读两级，多出的 children 不影响它们。
                // _parent_slug：单页子栏目的网址要父级别名，带上免得生成链接时再逐个查父栏目
                foreach ($channel['children'] as &$child) {
                    $child['_parent_slug'] = (string) $channel['slug'];
                    $child['children'] = array_map(static fn (array $grand): array => $grand + ['_parent_slug' => (string) $child['slug']],
                        $byParent[(int) $child['id']] ?? []);
                }
                unset($child);
            }
        }
        unset($channel);

        return $channels;
    }

    /**
     * 递归获取栏目树（仅启用的）
     */
    public function getTree(int $parentId = 0): array
    {
        $items = $this->getByParent($parentId, true);
        foreach ($items as &$item) {
            $item['children'] = $this->getTree((int) $item['id']);
        }
        unset($item);
        return $items;
    }

    /**
     * 递归获取栏目树（全部，后台用）
     */
    public function getTreeAll(int $parentId = 0, ?string $lang = null): array
    {
        $items = $this->getByParent($parentId, false, false, $lang);
        foreach ($items as &$item) {
            $item['children'] = $this->getTreeAll((int) $item['id'], $lang);
        }
        unset($item);
        return $items;
    }

    /**
     * 获取带缩进的平面列表（用于下拉选择）
     */
    public function getFlatList(int $parentId = 0, int $level = 0, ?string $lang = null): array
    {
        $result = [];
        $items = $this->getByParent($parentId, false, false, $lang);
        foreach ($items as $item) {
            $item['_level'] = $level;
            $item['_prefix'] = str_repeat('　', $level);
            $result[] = $item;
            $children = $this->getFlatList((int) $item['id'], $level + 1, $lang);
            $result = array_merge($result, $children);
        }
        return $result;
    }

    /**
     * 递归获取所有子栏目 ID（含自身）
     */
    public function getChildIds(int $channelId): array
    {
        $ids = [$channelId];
        $children = db()->fetchAll(
            "SELECT id FROM {$this->tableName()} WHERE parent_id = ?",
            [$channelId]
        );
        foreach ($children as $child) {
            $ids = array_merge($ids, $this->getChildIds((int) $child['id']));
        }
        return $ids;
    }

    /**
     * 获取首页展示的栏目
     */
    public function getHomeChannels(): array
    {
        $sql = "SELECT * FROM {$this->tableName()} WHERE is_home = 1 AND parent_id = 0 AND status = 1";
        $params = [];
        if (isMultiLangEnabled('channels')) {
            $sql .= " AND lang = ?";
            $params[] = siteLang();
        }
        $sql .= " ORDER BY {$this->defaultOrder}";
        return db()->fetchAll($sql, $params);
    }

    /**
     * 是否有子栏目
     */
    public function hasChildren(int $id): bool
    {
        return (bool) db()->fetchColumn(
            "SELECT COUNT(*) FROM {$this->tableName()} WHERE parent_id = ?",
            [$id]
        );
    }

    /**
     * 批量更新排序
     */
    public function updateSort(array $ids): void
    {
        foreach ($ids as $sort => $id) {
            $this->updateById((int) $id, ['sort_order' => $sort]);
        }
    }
}
