<?php
/**
 * 后台「AI 翻译 / 重新翻译」的写库一步（translate_action.php 在模型返回之后调用）。
 *
 * 模型请求可能要一两分钟，期间别的管理员可能改了译文、发布或删除了它，也可能改了原文，
 * 或者同时点了一次「创建译文」。这里在写库事务里锁定并重读这些行，与调模型前读到的比对：
 * 有任何变化就整笔不写，返回冲突代码，让调用方把生成结果交还给用户，而不是覆盖较新的内容。
 */

declare(strict_types=1);

require_once __DIR__ . '/TranslationState.php';
require_once __DIR__ . '/ProductSpecTranslation.php';

final class TranslationWrite
{
    /** 前台访问随时会 +1 的计数列：不算内容改动 */
    private const VOLATILE = ['views', 'likes', 'download_count'];

    public function __construct(private Database $db)
    {
    }

    /**
     * 交给模型的字段：标题、摘要按各表的列名取，正文取正文列（单页取栏目下的正文行）。
     * @param array<string,mixed> $src @param array<string,mixed> $bodySource @return array<string,mixed>
     */
    public static function source(array $src, string $titleKey, string $summKey, array $bodySource, string $bodyField): array
    {
        $source = $src;
        $source['title'] = (string) ($src[$titleKey] ?? '');
        $source['summary'] = (string) ($src[$summKey] ?? '');
        if ($summKey !== 'summary' && array_key_exists('summary', $src)) $source['secondary_summary'] = (string) $src['summary'];
        $source['content'] = (string) ($bodySource[$bodyField] ?? '');
        return $source;
    }

    /**
     * 调模型翻译一条记录。整条有时间预算：单次服务商请求最长 60 秒，预算不够就不再发下一次。
     * @param array<string,mixed> $source self::source() 的结果 @return array<string,mixed>
     */
    public static function generate(array $source, string $toLang, float $budgetSeconds = 120, ?AiRequestContext $context = null): array
    {
        require_once ROOT_PATH . '/includes/AiService.php';
        $model = trim((string) config('ai_translation_model', ''));
        // 要按请求计额度时用自己的实例：钩子不能挂在 aiService() 的共享实例上
        $ai = $model !== '' ? new AiService(null, null, $model) : ($context !== null ? new AiService() : aiService());
        return self::generateWith($ai, $source, $toLang, $budgetSeconds, $context);
    }

    /**
     * 用指定的 AiService 翻译（generate 的实现；测试用它接模拟服务商）。
     * 有 $context 时：每次真正发出请求前先占额度（AiService 的请求钩子）；已成功的回复记进 $context->replies，
     * 同样的请求再出现（暂停后继续）就直接重放，不再发出。
     * @param array<string,mixed> $source @return array<string,mixed>
     */
    public static function generateWith(AiService $ai, array $source, string $toLang, float $budgetSeconds = 120, ?AiRequestContext $context = null): array
    {
        require_once ROOT_PATH . '/includes/content_translation.php';
        if (function_exists('set_time_limit')) @set_time_limit((int) $budgetSeconds + 60);
        $deadline = microtime(true) + $budgetSeconds;
        $chat = static function (string $prompt, string $system = '', float $temperature = 0.7, bool $jsonObject = false) use ($deadline, $ai, $context): array {
            $key = $context !== null ? AiRequestContext::key($prompt, $system, $temperature, $jsonObject) : '';
            if ($context !== null && isset($context->replies[$key])) {
                $context->replayed++;
                $saved = $context->replies[$key];
                return ['success' => true, 'content' => $saved['content'], 'error' => ''];
            }
            if (microtime(true) + 61 >= $deadline) {
                if ($context !== null) $context->interrupted = true;
                throw new RuntimeException('Translation time budget exceeded. The existing draft has not been changed.');
            }
            $result = $ai->chat($prompt, $system, $temperature, $jsonObject);
            if ($context !== null) {
                $context->interrupted = empty($result['success']);
                if (!$context->interrupted) $context->remember($key, (string) ($result['content'] ?? ''));
            }
            return $result;
        };
        $ai->setBeforeRequest($context !== null ? static fn () => $context->beforeRequest() : null);
        try {
            return translateContentFields($source, $toLang, $chat, true);
        } finally {
            $ai->setBeforeRequest(null);
        }
    }

    /**
     * 目标语言还没有时要新建的整行：拷贝源行，换上译文。
     * @param array<string,mixed> $src @param array<string,mixed> $translated @return array<string,mixed>
     */
    public static function newRow(string $table, array $src, array $translated, string $toLang, int $groupId, string $titleKey, string $summKey, string $bodyField): array
    {
        $newData = $src;
        unset($newData['id']);
        $newData['lang'] = $toLang;
        $newData['translation_group_id'] = $groupId;
        $newData[$titleKey] = $translated['title'];
        $newData[$summKey] = $translated['summary'];
        if (isset($translated['secondary_summary'])) $newData['summary'] = $translated['secondary_summary'];
        foreach ($translated as $field => $value) {
            if ($field !== 'title' && $field !== 'summary' && $field !== 'content' && array_key_exists($field, $src)) $newData[$field] = $value;
        }
        if (array_key_exists($bodyField, $src)) $newData[$bodyField] = $translated['content'];
        $newData['created_at'] = time();
        if (array_key_exists('updated_at', $src)) $newData['updated_at'] = time();

        // 机器翻译先落草稿：整行拷贝会连 status 一起继承，源是已发布时译文就直接上线了，
        // 没有任何人看过那段 AI 译文。发布必须是明确的下一步动作（复审 R01）。
        if (array_key_exists('status', $newData)) {
            $newData['status'] = 0;
        }

        // slug 加语言后缀避免 uk_slug 冲突（仅当源有 slug 字段且非空）
        if (!empty($newData['slug'])) {
            $newData['slug'] = $newData['slug'] . '-' . $toLang;
            // 防御：万一 slug-{lang} 已存在（如先前手工建过），加随机后缀
            if (db()->fetchOne('SELECT id FROM ' . DB_PREFIX . $table . ' WHERE slug = ?', [$newData['slug']])) {
                $newData['slug'] .= '-' . substr(md5((string) microtime(true)), 0, 6);
            }
        }

        // 文章的栏目、子栏目与单页的上级栏目、子分类的上级分类：换成目标语言里对应的那一个。
        // 目标语言还没有时不沿用原语言的（那样译文挂在别的语言的栏目下，目标语言的列表里找不到它）：
        // 调用方先用 missingParent() 拦下并提示先翻译上级（2026-11-15 所有者裁决）；这里兜底，绝不静默沿用
        $parent = self::parentRef($table, $src);
        if ($parent !== null) {
            $mapped = $parent['id'] > 0 ? self::mappedParentId($parent['kind'], $parent['id'], $toLang) : 0;
            if ($parent['id'] > 0 && $mapped === 0) throw new DomainException('translation_parent_missing');
            $newData[$parent['column']] = $mapped;
        }
        // 产品分类按分类的翻译组换成目标语言那一个（评审 F02）。目标语言还没有这个分类就放「未分类」，
        // 不沿用原语言分类：那样目标语言的分类页查不到它，面包屑还会混语言。调用方据此提示用户
        if ($table === 'products' && (int) ($newData['category_id'] ?? 0) > 0) {
            $newData['category_id'] = self::translatedCategoryId((int) $newData['category_id'], $toLang);
        }

        // SEO 字段同步翻译（如存在）
        if (!isset($translated['seo_title']) && array_key_exists('seo_title', $newData) && $newData['seo_title']) {
            $newData['seo_title'] = $translated['title'];
        }
        if (!isset($translated['seo_description']) && array_key_exists('seo_description', $newData) && $newData['seo_description']) {
            $newData['seo_description'] = $translated['summary'];
        }
        return $newData;
    }

    /**
     * 这一行依赖的上级：文章 → 所在栏目；栏目（含单页）→ 上级栏目；产品分类 → 上级分类。没有上级返回 null。
     * 产品的分类不在这里：产品缺分类时放「未分类」并提示（评审 F02），不阻止。
     * @param array<string,mixed> $src @return array{kind:string,column:string,id:int}|null
     */
    private static function parentRef(string $table, array $src): ?array
    {
        $ref = match ($table) {
            'contents' => ['kind' => 'channel', 'column' => 'channel_id'],
            'channels' => ['kind' => 'channel', 'column' => 'parent_id'],
            'product_categories' => ['kind' => 'category', 'column' => 'parent_id'],
            default => null,
        };
        if ($ref === null || (int) ($src[$ref['column']] ?? 0) <= 0) return null;
        $id = (int) $src[$ref['column']];
        // 原文指向的上级已经不存在（栏目被删后留下的旧编号）：当作没有上级，译文不带这个失效的编号
        $exists = db()->fetchOne('SELECT id FROM ' . DB_PREFIX . ($ref['kind'] === 'category' ? 'product_categories' : 'channels') . ' WHERE id = ?', [$id]);
        return $ref + ['id' => $exists ? $id : 0];
    }

    private static function mappedParentId(string $kind, int $id, string $toLang): int
    {
        if ($kind === 'category') return self::translatedCategoryId($id, $toLang);
        $channel = db()->fetchOne('SELECT id, lang FROM ' . DB_PREFIX . 'channels WHERE id = ?', [$id]);
        if (!$channel) return 0;
        if ((string) $channel['lang'] === $toLang) return (int) $channel['id'];
        return findTranslatedChannelId($id, $toLang);
    }

    /**
     * 新建译文前的检查：目标语言里缺的上级。返回 null 表示可以建；否则给出上级的名称，供提示「请先翻译「…」」。
     * 在调模型之前调用——缺上级时不该先花一次翻译请求。
     * @param array<string,mixed> $src @return array{kind:string,id:int,name:string}|null
     */
    public static function missingParent(string $table, array $src, string $toLang): ?array
    {
        $parent = self::parentRef($table, $src);
        if ($parent === null || $parent['id'] === 0 || self::mappedParentId($parent['kind'], $parent['id'], $toLang) > 0) return null;
        $row = db()->fetchOne('SELECT name FROM ' . DB_PREFIX . ($parent['kind'] === 'category' ? 'product_categories' : 'channels') . ' WHERE id = ?', [$parent['id']]);
        return ['kind' => $parent['kind'], 'id' => $parent['id'], 'name' => (string) ($row['name'] ?? '#' . $parent['id'])];
    }

    /** 源产品分类在目标语言的对应分类 id；没有返回 0 */
    public static function translatedCategoryId(int $categoryId, string $toLang): int
    {
        $table = DB_PREFIX . 'product_categories';
        $category = db()->fetchOne("SELECT id, lang, translation_group_id FROM {$table} WHERE id = ?", [$categoryId]);
        if (!$category) return 0;
        if ((string) $category['lang'] === $toLang) return (int) $category['id'];
        $groupId = (int) ($category['translation_group_id'] ?: $category['id']);
        $mapped = db()->fetchOne("SELECT id FROM {$table} WHERE lang = ? AND (translation_group_id = ? OR id = ?) ORDER BY id LIMIT 1", [$toLang, $groupId, $groupId]);
        return $mapped ? (int) $mapped['id'] : 0;
    }

    /**
     * 新建的产品译文没能对上分类：源有分类，目标语言却还没有对应的分类。
     * @param array<string,mixed> $src @param array<string,mixed> $newData newRow() 的结果
     */
    public static function categoryUnmapped(string $table, array $src, array $newData): bool
    {
        return $table === 'products' && (int) ($src['category_id'] ?? 0) > 0 && (int) ($newData['category_id'] ?? 0) === 0;
    }

    /**
     * 译文字段 → 目标行的列：标题、摘要按各表的列名，正文写正文列，其余同名列照写。
     * @param array<string,mixed> $translated @param array<string,mixed> $target @return array<string,mixed>
     */
    public static function changes(array $translated, array $target, string $titleKey, string $summKey, string $bodyField): array
    {
        $changes = [];
        if (array_key_exists('title', $translated)) $changes[$titleKey] = $translated['title'];
        if (array_key_exists('summary', $translated)) $changes[$summKey] = $translated['summary'];
        if (isset($translated['secondary_summary'])) $changes['summary'] = $translated['secondary_summary'];
        foreach ($translated as $field => $value) {
            if (!in_array($field, ['title', 'summary', 'content', 'secondary_summary'], true) && array_key_exists($field, $target)) $changes[$field] = $value;
        }
        if (array_key_exists('content', $translated) && array_key_exists($bodyField, $target)) $changes[$bodyField] = $translated['content'];
        return $changes;
    }

    /**
     * 受保护的译文：新译文只存为待审结果，不动内容（T04）。同样先锁行重读，期间有变化照样报冲突。
     * @param array<string,mixed> $read 同 apply() @param array<string,mixed> $translated
     * @param null|Closure():string $guard 同 apply() @param null|Closure(int,string):void $onWritten 同 apply()
     * @return array{id:int,conflict:string}
     */
    public function propose(array $read, array $translated, ?Closure $guard = null, ?Closure $onWritten = null): array
    {
        $this->db->beginTransaction();
        try {
            $current = $this->recheck($read);
            $target = $current['target'];
            if ($current['conflict'] !== '' || $target === null) {
                $this->db->rollback();
                return ['id' => $current['id'], 'conflict' => $current['conflict'] !== '' ? $current['conflict'] : 'target_deleted'];
            }
            $id = (int) $target['id'];
            $refused = $guard !== null ? $guard() : '';
            if ($refused !== '') {
                $this->db->rollback();
                return ['id' => $id, 'conflict' => $refused];
            }
            // 结构化参数（2.4.0 翻译规则）：与目标语言现有值不同的项一律进待审结果，什么都不直接写
            $specItems = self::specItems($read, $translated, $target);
            if ($specItems === null) {
                $this->db->rollback();
                return ['id' => $id, 'conflict' => 'source_changed'];
            }
            $translated = array_diff_key($translated, ['product_spec_texts' => true, 'product_spec_sources' => true]);
            $specReview = ProductSpecTranslation::reviewAll($specItems);
            if ($specReview !== []) $translated['product_specs'] = $specReview;
            (new TranslationState($this->db))->propose($read['table'], $id, (int) $read['src']['id'], $read['lang'], $translated, self::sourceFingerprint($read),
                TranslationState::rowFingerprint($target, $read['title_key'], $read['summary_key'], $current['target_page']), time());
            adminLog('translate', 'propose', "为 {$read['table']}#{$id} 生成待审 {$read['lang']} 译文");
            if ($onWritten !== null) $onWritten($id, 'proposed');
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }
        return ['id' => $id, 'conflict' => ''];
    }

    /**
     * 逐字段采用待审结果。待审生成以来译文被改过就整笔不写，请人重新生成。
     * 不改发布状态：这是人看过之后的决定。写完链接记为已审，对应生成待审结果时的原文。
     * @param array{table:string,model:Model,target_id:int,title_key:string,summary_key:string,has_page:bool} $ctx
     * @param list<string> $fields 采用的字段（source() 形状里的键）
     * @param string $expectedRevision 审阅页打开时的待审版本（TranslationState::proposalRevision）。
     *        之后有人又生成了一份就对不上，整笔不写：不能把用户没看过的那份写进（可能已上线的）译文（评审 F04）
     * @return string 冲突代码；空串表示已写入
     */
    public function accept(array $ctx, array $fields, int $adminId, string $expectedRevision): string
    {
        require_once ROOT_PATH . '/includes/content_translation.php';
        $table = $ctx['table'];
        $id = $ctx['target_id'];
        $titleKey = $ctx['title_key'];
        $summKey = $ctx['summary_key'];
        $states = new TranslationState($this->db);
        $this->db->beginTransaction();
        try {
            $target = $this->db->lockRow($table, $id);
            if ($target === null || !empty($target['deleted_at'])) return $this->abort('target_deleted');
            $page = $ctx['has_page'] ? $this->pageRow($id, true) : null;
            $link = $states->link($table, $id);
            $proposal = json_decode((string) ($link['proposal_json'] ?? ''), true);
            if ($link === null || !is_array($proposal)) return $this->abort('no_proposal');
            if (!hash_equals(TranslationState::proposalRevision($link), $expectedRevision)) return $this->abort('proposal_changed');
            if (!TranslationState::same((string) $link['proposal_target_fp'], TranslationState::rowPrint($target, $titleKey, $summKey, $page))) return $this->abort('target_changed');
            $chosen = array_intersect_key($proposal, array_flip(array_intersect($fields, TranslationState::TRACKED)));
            // 结构化参数项（2.4.0）：先核对每个选中项仍是生成时的值，再决定写不写
            $specKey = $table === 'products' ? self::productKeyOf($target) : 0;
            $specs = $specKey > 0 ? ProductSpecTranslation::accept($proposal, $fields, (string) ($target['lang'] ?? ''), $specKey, false) : ['chosen' => [], 'conflict' => ''];
            if ($specs['conflict'] !== '') return $this->abort($specs['conflict']);
            if ($chosen === [] && $specs['chosen'] === []) return $this->abort('nothing_selected');

            $bodyField = translationBodyField($page ?? $target);
            $changes = self::changes($page !== null ? array_diff_key($chosen, ['content' => true]) : $chosen, $target, $titleKey, $summKey, $bodyField);
            if ($changes !== [] && array_key_exists('updated_at', $target)) $changes['updated_at'] = time();
            if ($changes !== [] || $specs['chosen'] !== []) {
                // 产品的历史快照含参数值：只采用参数项时也先存一版（采用前的样子）
                $this->recordRevision(self::revisionType($table, $target), $id, (string) ($target['lang'] ?? ''),
                    [['table' => $table, 'id' => $id, 'fields' => array_intersect_key($target, $changes)]], (string) ($target[$titleKey] ?? ''));
            }
            if ($changes !== []) $ctx['model']->updateById($id, $changes);
            if ($specs['chosen'] !== []) ProductSpecTranslation::accept($proposal, $specs['chosen'], (string) ($target['lang'] ?? ''), $specKey, true);
            if ($page !== null) {
                $pageChanges = array_filter(['title' => $chosen['title'] ?? null, 'summary' => $chosen['summary'] ?? null, $bodyField => $chosen['content'] ?? null],
                    static fn (mixed $value): bool => $value !== null);
                if ($pageChanges !== []) {
                    $this->recordRevision('page', $id, (string) ($page['lang'] ?? ''), [['table' => 'contents', 'id' => (int) $page['id'], 'fields' => array_intersect_key($page, $pageChanges)]], (string) $page['title']);
                    contentModel()->updateById((int) $page['id'], $pageChanges + ['updated_at' => time()]);
                }
            }
            $after = $this->db->fetchOne('SELECT * FROM ' . DB_PREFIX . $table . ' WHERE id = ?', [$id]) ?? $target;
            $states->markReviewed($table, $id, (int) $link['source_id'], (string) $link['lang'], (string) $link['proposal_source_fp'],
                TranslationState::rowFingerprint($after, $titleKey, $summKey, $page !== null ? $this->pageRow($id, false) : null), $adminId, time());
            $states->discardProposal($table, $id, time());
            adminLog('translate', 'accept', "{$table}#{$id} 采用待审译文字段：" . implode(',', array_merge(array_keys($chosen), $specs['chosen'])));
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }
        return '';
    }

    /**
     * 放弃待审结果：只放弃审阅页上看到的那一份，之后新生成的不动（评审 F04）。
     * @return string 冲突代码；空串表示已放弃
     */
    public function discard(string $table, int $targetId, string $expectedRevision): string
    {
        $states = new TranslationState($this->db);
        $this->db->beginTransaction();
        try {
            $target = $this->db->lockRow($table, $targetId);
            if ($target === null || !empty($target['deleted_at'])) return $this->abort('target_deleted');
            $link = $states->link($table, $targetId);
            $revision = TranslationState::proposalRevision($link);
            if ($revision === '') return $this->abort('no_proposal');
            if (!hash_equals($revision, $expectedRevision)) return $this->abort('proposal_changed');
            $states->discardProposal($table, $targetId, time());
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->getPdo()->inTransaction()) $this->db->rollback();
            throw $exception;
        }
        return '';
    }

    /**
     * 人确认译文对应原文。只认审阅页打开时的原文与译文：之后任一方又被改过，就要重新看过再确认（评审 F04）。
     * @param array{table:string,target_id:int,title_key:string,summary_key:string,has_page:bool} $ctx
     * @return string 冲突代码；空串表示已标为已审
     */
    public function markReviewed(array $ctx, int $sourceId, string $expectedSourceFp, string $expectedTargetFp, int $adminId): string
    {
        $table = $ctx['table'];
        $id = $ctx['target_id'];
        $this->db->beginTransaction();
        try {
            $source = $this->db->lockRow($table, $sourceId);
            $target = $this->db->lockRow($table, $id);
            if ($target === null || !empty($target['deleted_at'])) return $this->abort('target_deleted');
            if ($source === null || !empty($source['deleted_at'])) return $this->abort('review_stale');
            $sourceFp = TranslationState::rowFingerprint($source, $ctx['title_key'], $ctx['summary_key'], $ctx['has_page'] ? $this->pageRow($sourceId, true) : null);
            $targetFp = TranslationState::rowFingerprint($target, $ctx['title_key'], $ctx['summary_key'], $ctx['has_page'] ? $this->pageRow($id, true) : null);
            if (!hash_equals($sourceFp, $expectedSourceFp) || !hash_equals($targetFp, $expectedTargetFp)) return $this->abort('review_stale');
            (new TranslationState($this->db))->markReviewed($table, $id, $sourceId, (string) ($target['lang'] ?? ''), $sourceFp, $targetFp, $adminId, time());
            adminLog('translate', 'review', "{$table}#{$id} 标为已审");
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->getPdo()->inTransaction()) $this->db->rollback();
            throw $exception;
        }
        return '';
    }

    /**
     * 产品译文这一刻要处理的结构化参数项（ProductSpecTranslation::resolve）；不是产品或参数表还没建时为空。
     * null = 生成以来原文的参数名称或文本值改过。
     * @param array<string,mixed> $read @param array<string,mixed> $translated @param array<string,mixed>|null $target
     * @return list<array<string,mixed>>|null
     */
    private static function specItems(array $read, array $translated, ?array $target): ?array
    {
        if ($read['table'] !== 'products' || !ProductSpecValues::ready()) return [];
        ProductSpecDefs::forget();   // 长时间运行的批量执行器：按库里此刻的定义（规则、已有名称）判断
        $key = self::productKeyOf($target ?? ['id' => (int) $read['src']['id'], 'translation_group_id' => (int) $read['group_id']]);
        return ProductSpecTranslation::resolve($read['src'], $translated, $read['lang'], $key);
    }

    /** 产品的参数规范键：同一翻译组共用（ProductSpecValues::productKey） @param array<string,mixed> $row */
    private static function productKeyOf(array $row): int
    {
        return ProductSpecValues::productKey($row);
    }

    /** @param array<string,mixed> $read 同 apply()：源（单页含正文行）的可翻译字段指纹 */
    public static function sourceFingerprint(array $read): string
    {
        return TranslationState::rowFingerprint($read['src'], $read['title_key'], $read['summary_key'], $read['src_page']);
    }

    /** @param array<string,mixed> $read */
    private function targetFingerprint(array $read, int $id): string
    {
        $row = $this->db->fetchOne('SELECT * FROM ' . DB_PREFIX . $read['table'] . ' WHERE id = ?', [$id]) ?? [];
        return TranslationState::rowFingerprint($row, $read['title_key'], $read['summary_key'], $read['src_page'] !== null ? $this->pageRow($id, false) : null);
    }

    /** @return array<string,mixed>|null 单页栏目下编辑页打开的那一行正文（TranslationState::pageBody） */
    private function pageRow(int $channelId, bool $lock): ?array
    {
        $page = TranslationState::pageBody($this->db, $channelId);
        if (!$page) return null;
        return $lock ? $this->db->lockRow('contents', (int) $page['id']) : $this->db->fetchOne('SELECT * FROM ' . DB_PREFIX . 'contents WHERE id = ?', [(int) $page['id']]);
    }

    private function abort(string $conflict): string
    {
        $this->db->rollback();
        return $conflict;
    }

    /** @param array<string,mixed> $row */
    private static function revisionType(string $table, array $row): string
    {
        return match ($table) {
            'contents' => (string) ($row['type'] ?? 'article'),
            'products' => 'product',
            'channels' => 'page',
            'jobs' => 'job',
            'downloads' => 'download',
            default => $table,
        };
    }

    /**
     * 译文已上线（已发布、定时发布等任何非草稿状态）：AI 生成的新译文不能直接写进去。
     * 单页的正文行另有状态，任一非草稿都算。
     * @param array<string,mixed> $target @param array<string,mixed>|null $page
     */
    public static function isLive(array $target, ?array $page = null): bool
    {
        if (array_key_exists('status', $target) && (int) $target['status'] !== 0) return true;
        return $page !== null && array_key_exists('status', $page) && (int) $page['status'] !== 0;
    }

    /** 整行指纹（去掉计数列）。null 表示「当时没有这一行」。 */
    public static function fingerprint(?array $row): string
    {
        if ($row === null) return '';
        $row = array_diff_key($row, array_flip(self::VOLATILE));
        ksort($row);
        $values = array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, $row);
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @param array{table:string,model:Model,lang:string,group_id:int,src:array<string,mixed>,src_page:?array<string,mixed>,target:?array<string,mixed>,target_page:?array<string,mixed>,title_key:string,summary_key:string,body_field:string} $read
     *        调模型之前读到的状态
     * @param array<string,mixed> $translated translateContentFields() 的结果
     * @param array<string,mixed> $newData 目标语言不存在时要新建的整行
     * @param null|Closure():string $guard 锁定重读之后、写任何东西之前调用（同一事务内）；返回非空串就整笔不写，作为冲突代码返回。
     *        批量任务用它在事务里确认这一项没被取消、租约仍归自己（评审 F03）
     * @param null|Closure(int,string):void $onWritten 写完、提交前调用（同一事务内）：参数为目标 id 与 'applied' / 'proposed'
     * @return array{id:int,conflict:string} conflict 为空表示已写入；target_protected 表示应转为待审结果
     */
    public function apply(array $read, array $translated, array $newData, ?Closure $guard = null, ?Closure $onWritten = null): array
    {
        $table = $read['table'];
        $model = $read['model'];
        $src = $read['src'];
        $pageContent = $read['src_page'];
        $toLang = $read['lang'];
        $titleKey = $read['title_key'];
        $summKey = $read['summary_key'];
        $bodyField = $read['body_field'];
        $srcId = (int) $src['id'];

        $this->db->beginTransaction();
        try {
            $current = $this->recheck($read);
            if ($current['conflict'] !== '') {
                $this->db->rollback();
                return ['id' => $current['id'], 'conflict' => $current['conflict']];
            }
            $refused = $guard !== null ? $guard() : '';
            if ($refused !== '') {
                $this->db->rollback();
                return ['id' => $current['id'], 'conflict' => $refused];
            }
            // 历史版本存写入前一刻（已锁定）的内容，而不是调模型前读到的
            $target = $current['target'];
            if ($target) {
                // 人改过、审过或来历不明的译文不整份覆盖（T04）；已上线的也不覆盖（评审 F01）：
                // 整份写入会把它改回草稿、从前台消失。都交给调用方转成待审结果，单条与批量入口同一规则
                $state = TranslationState::status((new TranslationState($this->db))->link($table, (int) $target['id']),
                    TranslationState::rowPrint($read['src'], $titleKey, $summKey, $read['src_page']), TranslationState::rowPrint($target, $titleKey, $summKey, $current['target_page']));
                if ($state['protected'] || self::isLive($target, $current['target_page'])) {
                    $this->db->rollback();
                    return ['id' => (int) $target['id'], 'conflict' => 'target_protected'];
                }
            }
            // 结构化参数（2.4.0 翻译规则）：写库这一刻按当前原文列出要处理的项；原文在生成后改过就整笔不写
            $specItems = self::specItems($read, $translated, $target);
            if ($specItems === null) {
                $this->db->rollback();
                return ['id' => $target ? (int) $target['id'] : 0, 'conflict' => 'source_changed'];
            }
            // 旧规格里「翻译值」规则的行：数字、符号、单位被改了的先照抄原文，机器译文交给审阅
            $review = [];
            if ($table === 'products' && isset($translated['specs']) && is_string($translated['specs'])) {
                $guarded = ProductSpecTranslation::guardLegacy((string) ($src['specs'] ?? ''), $translated['specs'], ProductSpecTranslation::legacyRules($srcId));
                if ($guarded['drift']) {
                    $review['specs'] = $translated['specs'];
                    $translated['specs'] = $guarded['specs'];
                    if (array_key_exists('specs', $newData)) $newData['specs'] = $guarded['specs'];
                }
            }
            $translated = array_diff_key($translated, ['product_spec_texts' => true, 'product_spec_sources' => true]);
            if ($target) {
                $changes = self::changes($translated, $target, $titleKey, $summKey, $bodyField);
                if (array_key_exists('status', $target)) $changes['status'] = 0;
                if (array_key_exists('updated_at', $target)) $changes['updated_at'] = time();
                $this->recordRevision(self::revisionType($table, $src),(int) $target['id'], $toLang, [['table' => $table, 'id' => (int) $target['id'], 'fields' => array_intersect_key($target, $changes)]], (string) ($target[$titleKey] ?? ''));
                $model->updateById((int) $target['id'], $changes);
                $newId = (int) $target['id'];
            } else $newId = (int) $model->create($newData);
            if ($pageContent) {
                $translatedPage = $pageContent;
                unset($translatedPage['id']);
                $translatedPage['channel_id'] = $newId;
                $translatedPage['lang'] = $toLang;
                $translatedPage['translation_group_id'] = (int) ($pageContent['translation_group_id'] ?: $pageContent['id']);
                $translatedPage['title'] = $translated['title'];
                $translatedPage['summary'] = $translated['summary'];
                $translatedPage[$bodyField] = $translated['content'];
                $translatedPage['status'] = 0;
                $translatedPage['slug'] = resolveSlug('', (string) $translated['title'], 'contents');
                $translatedPage['created_at'] = time();
                $translatedPage['updated_at'] = time();
                $existingPage = $current['target_page'];
                if ($existingPage) {
                    $pageChanges = ['title' => $translated['title'], 'summary' => $translated['summary'], $bodyField => $translated['content'], 'status' => 0, 'updated_at' => time()];
                    $this->recordRevision('page', $newId, $toLang, [['table' => 'contents', 'id' => (int) $existingPage['id'], 'fields' => array_intersect_key($existingPage, $pageChanges)]], (string) $existingPage['title']);
                    contentModel()->updateById((int) $existingPage['id'], $pageChanges);
                } else contentModel()->create($translatedPage);
            }
            // 扩展字段值随新语言版本带过去（2.0.4；之后各语言各自维护）
            $extOwner = match ($table) {
                'products' => 'product',
                'contents' => resolveExtFieldOwner((string) ($src['type'] ?? '')),
                'channels' => 'channel',
                'product_categories' => 'product_category',
                default => '',
            };
            if ($extOwner !== '' && !$target) ExtFields::copyValues($extOwner, $srcId, $newId);
            if ($specItems !== []) {
                $specReview = ProductSpecTranslation::writeSafe($specItems, $toLang, self::productKeyOf(['id' => $newId, 'translation_group_id' => $read['group_id']]));
                if ($specReview !== []) $review['product_specs'] = $specReview;
            }
            $states = new TranslationState($this->db);
            $targetFp = $this->targetFingerprint($read, $newId);
            $states->recordMachine($table, $newId, $srcId, $toLang, self::sourceFingerprint($read), $targetFp, time());
            // 不能直接写的规格项（目标语言已有不同的值、数字符号单位被改了）：存为这份译文的待审结果，到编辑页逐项决定
            if ($review !== []) $states->propose($table, $newId, $srcId, $toLang, $review, self::sourceFingerprint($read), $targetFp, time());
            adminLog('translate', 'create', "为 {$table}#{$srcId} 创建 {$toLang} 翻译 → #{$newId}");
            if ($onWritten !== null) $onWritten($newId, 'applied');
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }
        return ['id' => $newId, 'conflict' => ''];
    }

    /**
     * 锁定并重读调模型前读过的行。源行先锁：同一组的两次「创建译文」在这里排队，
     * 后到的一次会看到先到的那一行。
     * @return array{conflict:string,id:int,target:?array<string,mixed>,target_page:?array<string,mixed>}
     */
    private function recheck(array $read): array
    {
        $table = $read['table'];
        $before = $read['target'];
        $none = static fn (string $conflict, int $id = 0): array => ['conflict' => $conflict, 'id' => $id, 'target' => null, 'target_page' => null];

        $src = $this->db->lockRow($table, (int) $read['src']['id']);
        if ($src === null || !empty($src['deleted_at']) || self::fingerprint($src) !== self::fingerprint($read['src'])) return $none('source_changed');
        if ($read['src_page'] !== null) {
            $srcPage = $this->db->lockRow('contents', (int) $read['src_page']['id']);
            if ($srcPage === null || self::fingerprint($srcPage) !== self::fingerprint($read['src_page'])) return $none('source_changed');
        }

        if ($before === null) {
            // 回收站里的旧译文不算（重译时它本来就会另建一行）
            $live = array_key_exists('deleted_at', $src) ? ' AND deleted_at IS NULL' : '';
            $existing = $this->db->fetchOne('SELECT id FROM ' . DB_PREFIX . $table . ' WHERE translation_group_id = ? AND lang = ?' . $live . ' LIMIT 1', [$read['group_id'], $read['lang']]);
            return $existing ? $none('target_exists', (int) $existing['id']) : $none('');
        }

        $id = (int) $before['id'];
        $target = $this->db->lockRow($table, $id);
        if ($target === null || !empty($target['deleted_at'])) return $none('target_deleted', $id);
        if (self::fingerprint($target) !== self::fingerprint($before)) {
            $published = (int) ($target['status'] ?? 0) !== 0 && (int) ($target['status'] ?? 0) !== (int) ($before['status'] ?? 0);
            return $none($published ? 'target_published' : 'target_changed', $id);
        }
        $page = null;
        if ($read['src_page'] !== null) {
            $page = $this->pageRow($id, true);
            if (self::fingerprint($page) !== self::fingerprint($read['target_page'])) return $none('target_changed', $id);
        }
        return ['conflict' => '', 'id' => $id, 'target' => $target, 'target_page' => $page];
    }

    /**
     * 写一版历史。用会抛错的 recordStrict：它在本事务里，失败要整笔回滚，
     * 而不是像 record() 那样吞掉异常、让后面的语句落在事务外。
     * @param list<array{table:string,id:int,fields:array<string,mixed>}> $targets
     */
    private function recordRevision(string $type, int $targetId, string $lang, array $targets, string $summary): void
    {
        // 产品不在通用快照的白名单里（recordStrict 会静默跳过），改用产品编辑器自己的整份快照：
        // 在产品编辑页的历史里能看到、能恢复（评审 F09）。insertSnapshot 失败即抛，随本事务回滚
        $productTarget = null;
        foreach ($targets as $target) {
            if ($target['table'] === 'products') $productTarget = (int) $target['id'];
        }
        if ($productTarget !== null) {
            require_once __DIR__ . '/ScheduledPublish.php';
            require_once __DIR__ . '/ProductEditDraft.php';
            $row = $this->db->fetchOne('SELECT * FROM ' . DB_PREFIX . 'products WHERE id = ?', [$productTarget]);
            if ($row !== null) contentRevisionModel()->recordProductEdit($productTarget, (string) ($row['lang'] ?? $lang), ProductEditDraft::live($row), false);
            $targets = array_values(array_filter($targets, static fn (array $target): bool => $target['table'] !== 'products'));
            if ($targets === []) return;
        }
        contentRevisionModel()->recordStrict($type, $targetId, $lang, $targets, $summary,
            (int) ($_SESSION['admin_id'] ?? 0), (string) ($_SESSION['admin_username'] ?? ''));
    }
}
