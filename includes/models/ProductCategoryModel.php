<?php
declare(strict_types=1);

class ProductCategoryModel extends Model
{
    protected string $table = 'product_categories';
    protected string $defaultOrder = 'sort_order ASC, id ASC';

    /**
     * 按 slug 查找
     */
    public function findBySlug(string $slug): ?array
    {
        return $this->findBy('slug', $slug);
    }

    /**
     * 递归获取分类树
     */
    public function getTree(int $parentId = 0): array
    {
        // 一次取出全部启用的分类再在内存里拼树（2.4.3）：此前每个分类各查一次下级，40 个分类就是 41 条语句
        $sql = "SELECT * FROM {$this->tableName()} WHERE status = 1";
        $params = [];
        if (isMultiLangEnabled('product_categories')) {
            $sql .= " AND lang = ?";
            $params[] = siteLang();
        }
        $sql .= " ORDER BY {$this->defaultOrder}";
        $byParent = [];
        foreach (db()->fetchAll($sql, $params) as $row) $byParent[(int) $row['parent_id']][] = $row;
        return self::branch($byParent, $parentId, []);
    }

    /**
     * @param array<int,list<array<string,mixed>>> $byParent
     * @param array<int,true> $path 当前路径上的分类：数据里有循环上级时到此为止，不会无限递归
     * @return list<array<string,mixed>>
     */
    private static function branch(array $byParent, int $parentId, array $path): array
    {
        if (isset($path[$parentId])) return [];
        $path[$parentId] = true;
        $items = $byParent[$parentId] ?? [];
        foreach ($items as &$item) $item['children'] = self::branch($byParent, (int) $item['id'], $path);
        unset($item);
        return $items;
    }

    /** Navigation state shared by the public listing and the Blox canvas. */
    public function getNavigationTree(int $currentId = 0): array
    {
        $mark = static function (array $items) use (&$mark, $currentId): array {
            foreach ($items as &$item) {
                $item['children'] = $mark($item['children'] ?? []);
                $item['is_active'] = (int) $item['id'] === $currentId;
                $item['has_active_child'] = false;
                foreach ($item['children'] as $child) {
                    if ($child['is_active'] || $child['has_active_child']) {
                        $item['has_active_child'] = true;
                        break;
                    }
                }
            }
            unset($item);
            return $items;
        };
        return $mark($this->getTree());
    }

    /**
     * 获取带缩进的平面选项
     *
     * @param int    $parentId 父分类 id，递归时使用
     * @param int    $level    当前层级（缩进用）
     * @param string $lang     仅返回该语言的分类；传 '' 则不过滤 lang
     */
    public function getFlatOptions(int $parentId = 0, int $level = 0, string $lang = ''): array
    {
        $result = [];
        $cond = ['parent_id' => $parentId];
        if ($lang !== '') $cond['lang'] = $lang;
        $items = $this->where($cond);
        foreach ($items as $item) {
            $item['_level'] = $level;
            $item['_prefix'] = str_repeat('　', $level);
            $result[] = $item;
            $children = $this->getFlatOptions((int) $item['id'], $level + 1, $lang);
            $result = array_merge($result, $children);
        }
        return $result;
    }

    /**
     * 递归获取所有子分类 ID（含自身）
     */
    public function getChildIds(int $categoryId): array
    {
        // 与 getTree 同理：一条语句取出上下级关系，不再逐级查询
        $children = [];
        foreach (db()->fetchAll("SELECT id, parent_id FROM {$this->tableName()} WHERE parent_id > 0 ORDER BY id") as $row) {
            $children[(int) $row['parent_id']][] = (int) $row['id'];
        }
        $ids = [];
        $stack = [$categoryId];
        while ($stack !== []) {
            $id = array_pop($stack);
            if (isset($ids[$id])) continue;
            $ids[$id] = true;
            foreach (array_reverse($children[$id] ?? []) as $child) $stack[] = $child;
        }
        return array_keys($ids);
    }

    /**
     * 获取顶级分类
     */
    public function getTopLevel(int $limit = 6): array
    {
        $sql = "SELECT * FROM {$this->tableName()} WHERE parent_id = 0 AND status = 1";
        $params = [];
        if (isMultiLangEnabled('product_categories')) {
            $sql .= " AND lang = ?";
            $params[] = siteLang();
        }
        $sql .= " ORDER BY {$this->defaultOrder} LIMIT ?";
        $params[] = $limit;
        return db()->fetchAll($sql, $params);
    }
}
