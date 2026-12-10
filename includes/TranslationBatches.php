<?php
/**
 * 批量翻译任务（评审 T03 起于产品；2.4.0 扩到文章、单页与产品分类）。
 *
 * 一批 = 同一种内容（产品 / 文章 / 单页 / 产品分类，存在 content_type）的若干条 × 若干目标语言，每个组合一项，逐项记状态：
 *   pending → generating（领取、带租约）→ generated（模型结果已落库）→ applied
 *   失败计次，满 3 次 failed；写库时源已变 → conflict；目标语言已有 → exists。
 *   新建译文而目标语言还没有它的上级栏目 → blocked（不调模型、不占额度）；先翻译上级栏目，再点「重试」接着做，
 *   写库时才发现上级没了的，已生成的结果留着，重试时直接写库，不再调模型。
 * 各种内容共用同一套租约、额度、暂停 / 继续 / 重试与审阅规则；各自的表、标题列、单页正文行见 spec()。
 * 生成结果先落库再写内容：写库失败或进程中断后重试不再调模型；租约过期的项可被重新领取。
 * 两种批次：「翻译缺失项」只新建缺的译文（草稿），已有译文记 exists；
 * 「更新过期译文」（T04）只收原文改过的已有译文：建批时就带上 target_id——pending 且 target_id>0 即「更新这一条」。
 * 更新时机器写入、没人改过的草稿直接覆盖；已发布、人改过或审过的不覆盖，存为待审译文（proposed），由人逐字段采用。
 * 设计：yikaicms-docs/T03-持久化翻译任务-设计-20261107.md、T04-源变更追踪与译文保护-设计-20261107.md
 */

declare(strict_types=1);

require_once __DIR__ . '/TranslationWrite.php';
require_once __DIR__ . '/AiRequestBudget.php';

final class TranslationBatches
{
    public const LEASE_SECONDS = 300;
    public const MAX_ATTEMPTS = 3;
    /** 还没做完、会被 step() 继续处理的状态 */
    public const OPEN = ['pending', 'generating', 'generated'];
    /** 写库时发现这一项已不归本请求（被取消或被重新领取） */
    private const LEASE_LOST = 'lease_lost';
    /** 生成失败后的等待：第 n 次失败后等 BACKOFF_SECONDS × 2^(n-1) 秒再领（60、120 秒） */
    public const BACKOFF_SECONDS = 60;
    /** 已完成、已取消的批次保留天数（含逐项结果与日志），过期由定时任务清理；设置项 translate_batch_keep_days 可改 */
    public const KEEP_DAYS = 30;
    /** 暂停原因：模型请求数到了这一批的上限 */
    public const NOTE_BUDGET = 'budget';
    /**
     * 每项默认的模型请求额度（2.3.1 起按请求计，见 AiRequestBudget.php）。
     * 一条产品通常 2–6 次请求（每段正文一次、校对一次，修补与兼容重试另算），16 次够一项连同失败重试；这是防失控的上限，不是预估用量
     */
    public const REQUESTS_PER_ITEM = 16;
    /** 批次可收的内容种类（translation_batches.content_type） */
    public const TYPES = ['product', 'article', 'page', 'category'];
    /** 等上级栏目的译文：error 记成 parent_missing:<上级栏目 id>，页面据此显示栏目名 */
    public const PARENT_MISSING = 'parent_missing';

    /** @var Closure(array<string,mixed>, string, AiRequestContext): array<string,mixed> */
    private Closure $generator;

    /**
     * @param null|Closure(array<string,mixed>, string, AiRequestContext): array<string,mixed> $generator 测试注入；默认调模型。
     *        生成器每发一次模型请求前都要调 $context->beforeRequest()（默认生成器由 AiService 的请求钩子调）
     */
    public function __construct(private Database $db, ?Closure $generator = null)
    {
        $this->generator = $generator ?? static fn (array $source, string $lang, AiRequestContext $context): array
            => TranslationWrite::generate($source, $lang, 120, $context);
    }

    /**
     * 各种内容的读写口径，与单条「AI 翻译」（admin/includes/translate_action.php）、翻译工作中心（TranslationCoverage）一致：
     * 产品与文章各在自己的表里、有回收站；单页是 type=page 的栏目行，标题、描述在栏目上，正文在栏目下的正文行。
     * @return array{table:string,title:string,summary:string,trash:bool,row_type:?string,page:bool}
     */
    public static function spec(string $type): array
    {
        return match ($type) {
            'product' => ['table' => 'products', 'title' => 'title', 'summary' => 'summary', 'trash' => true, 'row_type' => null, 'page' => false],
            // 文章入口只收文章：案例等其它内容类型各有自己的权限，不借文章的批次翻译（同 translate_action 的 content_type 绑定）
            'article' => ['table' => 'contents', 'title' => 'title', 'summary' => 'summary', 'trash' => true, 'row_type' => 'article', 'page' => false],
            'page' => ['table' => 'channels', 'title' => 'name', 'summary' => 'description', 'trash' => false, 'row_type' => 'page', 'page' => true],
            // 产品分类（2.4.0 执行单第 07 项）：只翻名称与描述（与分类列表的单条翻译同一口径），没有回收站；
            // 已上线、人改过或审过的分类译文同样只存待审，在分类列表的编辑弹窗里逐字段采用
            'category' => ['table' => 'product_categories', 'title' => 'name', 'summary' => 'description', 'trash' => false, 'row_type' => null, 'page' => false],
            default => throw new InvalidArgumentException('translation_batch_type'),
        };
    }

    /** 写库用的模型 */
    private static function model(string $type): Model
    {
        return match ($type) {
            'product' => productModel(),
            'article' => contentModel(),
            'category' => productCategoryModel(),
            default => channelModel(),
        };
    }

    /**
     * 建一批。源必须是站点默认语言、属于这一种内容的记录；已在别的未完成批次里的组合不再重复排队。
     * missing：已有该语言版本的项记 exists。update：只收已有且原文改过的译文，其余跳过（不建项）。
     * @param list<int> $sourceIds @param list<string> $langs 已校验过的目标语言
     * @param string $type 内容种类（self::TYPES）；调用方负责先按种类判权
     * @return array{batch_id:int,total:int,queued_elsewhere:int,not_source:int,not_outdated:int}
     */
    public function create(int $adminId, array $sourceIds, array $langs, string $defaultLang, int $now, string $mode = 'missing', string $type = 'product'): array
    {
        $spec = self::spec($type);
        $langs = array_values(array_unique(array_filter($langs, static fn (string $lang): bool => $lang !== '' && $lang !== $defaultLang)));
        $sourceIds = array_values(array_unique(array_filter(array_map('intval', $sourceIds), static fn (int $id): bool => $id > 0)));
        if ($langs === [] || $sourceIds === []) throw new InvalidArgumentException('translation_batch_empty');

        $this->db->beginTransaction();
        try {
            $batchId = (int) $this->db->insert('translation_batches', [
                'admin_id' => $adminId, 'content_type' => $type, 'langs' => json_encode($langs, JSON_THROW_ON_ERROR),
                'status' => 'running', 'total' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $total = $elsewhere = $notSource = $notOutdated = 0;
            foreach ($sourceIds as $id) {
                $src = $this->source($type, $id);
                if ($src === null || (string) $src['lang'] !== $defaultLang) {
                    $notSource++;
                    continue;
                }
                // 源行先挂上自己的翻译组，生成时记下的指纹与写库时一致
                $this->db->execute('UPDATE ' . DB_PREFIX . $spec['table'] . ' SET translation_group_id = id WHERE id = ? AND translation_group_id = 0', [$id]);
                if ((int) $src['translation_group_id'] === 0) $src['translation_group_id'] = $id;
                foreach ($langs as $lang) {
                    if ($this->openElsewhere($type, $id, $lang)) {
                        $elsewhere++;
                        continue;
                    }
                    $existing = $this->existingTarget($type, $id, $lang);
                    if ($mode === 'update') {
                        if ($existing === 0 || !$this->outdated($type, $src, $existing)) {
                            $notOutdated++;
                            continue;
                        }
                        $this->db->insert('translation_batch_items', [
                            'batch_id' => $batchId, 'source_id' => $id, 'lang' => $lang, 'status' => 'pending', 'target_id' => $existing, 'updated_at' => $now,
                        ]);
                        $total++;
                        continue;
                    }
                    $this->db->insert('translation_batch_items', [
                        'batch_id' => $batchId, 'source_id' => $id, 'lang' => $lang,
                        'status' => $existing > 0 ? 'exists' : 'pending', 'target_id' => $existing, 'updated_at' => $now,
                    ]);
                    $total++;
                }
            }
            // 请求上限：设置项 translate_batch_max_calls（每批模型请求次数）> 0 时用它；
            // 否则每项 REQUESTS_PER_ITEM 次，防止一批无限重试、无限花费
            $configured = (int) config('translate_batch_max_calls', 0);
            $this->db->execute('UPDATE ' . DB_PREFIX . 'translation_batches SET total = ?, max_calls = ? WHERE id = ?',
                [$total, $configured > 0 ? $configured : $total * self::REQUESTS_PER_ITEM, $batchId]);
            $this->log($batchId, 0, 'created', (string) $total, $now);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
        $this->finishIfDone($batchId, $now);
        return ['batch_id' => $batchId, 'total' => $total, 'queued_elsewhere' => $elsewhere, 'not_source' => $notSource, 'not_outdated' => $notOutdated];
    }

    /**
     * 在时间预算内处理若干项；批次不在 running 时什么都不做。
     * @param null|Closure():int $clock 测试注入
     * @return array<string,int> 各状态计数
     */
    public function step(int $batchId, float $budgetSeconds, ?Closure $clock = null): array
    {
        $clock ??= static fn (): int => time();
        $deadline = microtime(true) + $budgetSeconds;
        $seen = [];
        while (microtime(true) < $deadline && !self::memoryTight() && $this->batchStatus($batchId) === 'running') {
            $item = $this->claim($batchId, $clock(), $seen);
            if ($item === null) break;
            $seen[(int) $item['id']] = true;
            if ($item['status'] === 'generating') {
                // 额度在每次真正发出模型请求前才占（AiRequestContext）；用完时这一项已放回、整批已暂停
                $item = $this->generateItem($item, $clock());
                if ($item === false) break;
            }
            if ($item !== null && $item['status'] === 'generated') $this->applyItem($item, $clock());
        }
        $this->finishIfDone($batchId, $clock());
        return $this->counts($batchId);
    }

    /**
     * 后台执行（定时任务 / CLI）：按批次号依次推进所有 running 批次，到时限或内存吃到 85% 就停，
     * 下一轮接着跑。租约保证与浏览器里同时点「继续」不会重复处理同一项；暂停、取消照常生效
     * （step 每项之前都重读批次状态，正在调模型的那一项跑完才停）。
     * @param null|Closure():int $clock 测试注入
     * @return array<int,array<string,int>> 批次号 => 各状态计数
     */
    public function drain(float $budgetSeconds, ?Closure $clock = null): array
    {
        $deadline = microtime(true) + $budgetSeconds;
        $out = [];
        $ids = $this->db->fetchAll('SELECT id FROM ' . DB_PREFIX . "translation_batches WHERE status = 'running' ORDER BY id");
        foreach ($ids as $row) {
            $left = $deadline - microtime(true);
            if ($left <= 0 || self::memoryTight()) break;
            $out[(int) $row['id']] = $this->step((int) $row['id'], $left, $clock);
        }
        return $out;
    }

    /** 已用内存是否到了 memory_limit 的 85%（无上限时永远 false） */
    public static function memoryTight(?int $used = null, ?string $limit = null): bool
    {
        $bytes = self::bytes($limit ?? (string) ini_get('memory_limit'));
        return $bytes > 0 && ($used ?? memory_get_usage(true)) >= $bytes * 0.85;
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') return 0;
        $n = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g' => $n * 1024 ** 3, 'm' => $n * 1024 ** 2, 'k' => $n * 1024, default => $n,
        };
    }

    /**
     * failed、conflict 与 blocked 重新排队。conflict、failed 的旧结果与存下的回复都作废（源已变或生成不合格，必须重新生成）；
     * blocked（等上级栏目）的项若已有生成结果，直接回到 generated 写库，不再调模型——写库前照样核对原文指纹；
     * 还没生成完的，存下的回复留着，重新生成时只补发没拿到回复的请求
     */
    public function retry(int $batchId, int $now): int
    {
        $t = DB_PREFIX . 'translation_batch_items';
        $this->db->beginTransaction();
        try {
            $n = $this->db->execute("UPDATE {$t} SET status = 'generated', error = '', lease_until = 0, updated_at = ?"
                . " WHERE batch_id = ? AND status = 'blocked' AND result_json IS NOT NULL AND source_fp <> ''", [$now, $batchId]);
            $n += $this->db->execute("UPDATE {$t} SET status = 'pending', attempts = 0, error = '', result_json = NULL, source_fp = '', lease_until = 0, updated_at = ?"
                . " WHERE batch_id = ? AND status = 'blocked'", [$now, $batchId]);
            $n += $this->db->execute("UPDATE {$t} SET status = 'pending', attempts = 0, error = '', result_json = NULL, partial_json = NULL, source_fp = '', lease_until = 0, updated_at = ?"
                . " WHERE batch_id = ? AND status IN ('failed', 'conflict')", [$now, $batchId]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
        if ($n > 0) {
            // 人点了重试就是同意再花：请求额度至少留够这些项各 REQUESTS_PER_ITEM 次
            $this->db->execute('UPDATE ' . DB_PREFIX . "translation_batches SET status = 'running', note = '', updated_at = ?,"
                . ' max_calls = CASE WHEN max_calls > 0 AND max_calls < requests + ? THEN requests + ? ELSE max_calls END WHERE id = ?',
                [$now, $n * self::REQUESTS_PER_ITEM, $n * self::REQUESTS_PER_ITEM, $batchId]);
            $this->log($batchId, 0, 'retried', (string) $n, $now);
        }
        return $n;
    }

    public function pause(int $batchId, int $now): void
    {
        if ($this->db->execute('UPDATE ' . DB_PREFIX . "translation_batches SET status = 'paused', note = '', updated_at = ? WHERE id = ? AND status = 'running'", [$now, $batchId]) === 1) {
            $this->log($batchId, 0, 'paused', '', $now);
        }
    }

    /** 继续。因请求额度暂停的，继续时给剩下的项各 REQUESTS_PER_ITEM 次请求额度（人看过、同意再花） */
    public function resume(int $batchId, int $now): void
    {
        $open = (int) $this->db->fetchColumn('SELECT COUNT(*) FROM ' . DB_PREFIX . "translation_batch_items WHERE batch_id = ? AND status IN ('pending', 'generating', 'generated')", [$batchId]);
        $grant = $open * self::REQUESTS_PER_ITEM;
        $n = $this->db->execute('UPDATE ' . DB_PREFIX . "translation_batches SET status = 'running', updated_at = ?,"
            . ' max_calls = CASE WHEN note = ? THEN requests + ? ELSE max_calls END, note = \'\' WHERE id = ? AND status = \'paused\'',
            [$now, self::NOTE_BUDGET, $grant, $batchId]);
        if ($n === 1) $this->log($batchId, 0, 'resumed', '', $now);
        $this->finishIfDone($batchId, $now);
    }

    /** @return list<array<string,mixed>> 任务日志，新的在前 */
    public function events(int $batchId, int $limit = 50): array
    {
        return $this->db->fetchAll('SELECT id, item_id, event, detail, created_at FROM ' . DB_PREFIX . 'translation_batch_events WHERE batch_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit), [$batchId]);
    }

    /**
     * 结果保留期限：删掉更新时间早于 $keepDays 天的已完成 / 已取消批次，连同逐项结果与日志。
     * 已写进站点的译文是普通内容，不受影响。进行中、暂停的批次不删。
     * @return int 删掉的批次数（命令行 translate:run 显示它；定时任务不需要）
     * @psalm-suppress PossiblyUnusedReturnValue 命令文件里的闭包不在 Psalm 的使用分析范围内
     */
    public function purge(int $now, int $keepDays = self::KEEP_DAYS): int
    {
        $cutoff = $now - max(1, $keepDays) * 86400;
        $ids = array_map('intval', array_column($this->db->fetchAll('SELECT id FROM ' . DB_PREFIX
            . "translation_batches WHERE status IN ('done', 'cancelled') AND updated_at < ? ORDER BY id LIMIT 200", [$cutoff]), 'id'));
        if ($ids === []) return 0;
        $in = implode(',', array_fill(0, count($ids), '?'));
        $this->db->beginTransaction();
        try {
            $this->db->execute('DELETE FROM ' . DB_PREFIX . "translation_batch_events WHERE batch_id IN ({$in})", $ids);
            $this->db->execute('DELETE FROM ' . DB_PREFIX . "translation_batch_items WHERE batch_id IN ({$in})", $ids);
            $this->db->execute('DELETE FROM ' . DB_PREFIX . "translation_batches WHERE id IN ({$in})", $ids);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
        return count($ids);
    }

    /** 第 $attempts 次失败后要等的秒数 */
    public static function backoff(int $attempts): int
    {
        return self::BACKOFF_SECONDS << max(0, min(6, $attempts - 1));
    }

    /** 取消：未开始的项不再处理；已经写进去的译文不撤（它们是普通草稿） */
    public function cancel(int $batchId, int $now): void
    {
        // 正在写库的那一项持有项目行锁（见 applyItem），这里的 UPDATE 会等它提交：
        // 它先写完就是 applied，不再改；它还没开始写，就看到 cancelled、一个字都不写（评审 F03）
        $this->db->beginTransaction();
        try {
            $n = $this->db->execute('UPDATE ' . DB_PREFIX . "translation_batches SET status = 'cancelled', updated_at = ? WHERE id = ? AND status IN ('running', 'paused')", [$now, $batchId]);
            $this->db->execute('UPDATE ' . DB_PREFIX . "translation_batch_items SET status = 'cancelled', lease_until = 0, updated_at = ? WHERE batch_id = ? AND status IN ('pending', 'generating', 'generated', 'blocked')", [$now, $batchId]);
            if ($n === 1) $this->log($batchId, 0, 'cancelled', '', $now);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->getPdo()->inTransaction()) $this->db->rollback();
            throw $error;
        }
    }

    /** @return array<string,mixed>|null */
    public function batch(int $batchId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM ' . DB_PREFIX . 'translation_batches WHERE id = ?', [$batchId]);
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 20): array
    {
        return $this->db->fetchAll('SELECT * FROM ' . DB_PREFIX . 'translation_batches ORDER BY id DESC LIMIT ' . max(1, $limit));
    }

    /** @return list<array<string,mixed>> 每项带源记录的标题（产品、文章的标题，单页的栏目名；不含生成结果全文） */
    public function items(int $batchId): array
    {
        $spec = self::spec($this->batchType($batchId));
        return $this->db->fetchAll('SELECT i.id, i.source_id, i.lang, i.status, i.attempts, i.target_id, i.error, p.' . $spec['title'] . ' AS source_title'
            . ' FROM ' . DB_PREFIX . 'translation_batch_items i LEFT JOIN ' . DB_PREFIX . $spec['table'] . ' p ON p.id = i.source_id'
            . ' WHERE i.batch_id = ? ORDER BY i.id', [$batchId]);
    }

    /** 批次的内容种类；2.4.0 以前的批次都是产品。不认识的种类按产品处理，不让旧数据把页面弄崩 */
    public function batchType(int $batchId): string
    {
        $type = (string) $this->db->fetchColumn('SELECT content_type FROM ' . DB_PREFIX . 'translation_batches WHERE id = ?', [$batchId]);
        return in_array($type, self::TYPES, true) ? $type : 'product';
    }

    /** @return array<string,int> */
    public function counts(int $batchId): array
    {
        $counts = [];
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS n FROM ' . DB_PREFIX . 'translation_batch_items WHERE batch_id = ? GROUP BY status', [$batchId]) as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }
        return $counts;
    }

    /**
     * 领一项：已生成待写库的优先（不调模型），其次待处理或租约已过期的生成中。
     * 用带条件的 UPDATE 抢：影响 1 行才算领到，两个页面同时跑也不会重复调模型。
     * @param array<int,true> $skip 本轮已处理过的项（写库失败的不在同一轮里空转）
     * @return array<string,mixed>|null
     */
    private function claim(int $batchId, int $now, array $skip): ?array
    {
        $t = DB_PREFIX . 'translation_batch_items';
        $candidates = $this->db->fetchAll("SELECT id, status FROM {$t} WHERE batch_id = ? AND lease_until < ?"
            . " AND status IN ('generated', 'pending', 'generating') ORDER BY CASE status WHEN 'generated' THEN 0 ELSE 1 END, id LIMIT 20", [$batchId, $now]);
        foreach ($candidates as $candidate) {
            $id = (int) $candidate['id'];
            if (isset($skip[$id])) continue;
            $lease = $now + self::LEASE_SECONDS;
            $won = $candidate['status'] === 'generated'
                ? $this->db->execute("UPDATE {$t} SET lease_until = ?, updated_at = ? WHERE id = ? AND status = 'generated' AND lease_until < ?", [$lease, $now, $id, $now])
                : $this->db->execute("UPDATE {$t} SET status = 'generating', attempts = attempts + 1, lease_until = ?, updated_at = ? WHERE id = ?"
                    . " AND (status = 'pending' OR (status = 'generating' AND lease_until < ?))", [$lease, $now, $id, $now]);
            if ($won === 1) return $this->db->fetchOne("SELECT * FROM {$t} WHERE id = ?", [$id]);
        }
        return null;
    }

    /**
     * @param array<string,mixed> $item
     * @return array<string,mixed>|null|false 生成成功返回更新后的项；false = 请求额度用完，这一项已放回、整批已暂停
     */
    private function generateItem(array $item, int $now): array|null|false
    {
        $id = (int) $item['id'];
        $batchId = (int) $item['batch_id'];
        $type = $this->batchType($batchId);
        $spec = self::spec($type);
        $src = $this->source($type, (int) $item['source_id']);
        if ($src === null) {
            $this->markHeld($item, 'failed', ['error' => 'source_missing'], $now);
            return null;
        }
        $lang = (string) $item['lang'];
        $existing = $this->existingTarget($type, (int) $src['id'], $lang);
        if ((int) $item['target_id'] > 0) {
            // 更新项：译文在排队后被删掉了就不再生成
            if ($existing !== (int) $item['target_id']) {
                $this->markHeld($item, 'failed', ['error' => 'target_missing'], $now);
                return null;
            }
        } elseif ($existing > 0) {
            $this->markHeld($item, 'exists', ['target_id' => $existing], $now);
            return null;
        } elseif (($parent = TranslationWrite::missingParent($spec['table'], $src, $lang)) !== null) {
            // 新建译文却还没有目标语言的上级栏目：不调模型、不占额度，等人先翻译上级栏目再点重试（2026-11-15 所有者裁决：不静默沿用、不自动建上级）。
            // 这一次不算尝试，重试后照常有 3 次机会。之前已成功的模型回复（partial_json）原样留着：
            // 等的是上级栏目，回复本身没问题，补上栏目重试时接着重放、不再重发（回复按请求内容记键，原文改过就对不上、自然重发）
            if ($this->markHeld($item, 'blocked', ['attempts' => max(0, (int) $item['attempts'] - 1), 'error' => self::PARENT_MISSING . ':' . $parent['id']], $now)) {
                $this->log($batchId, $id, 'blocked', $parent['name'], $now);
            }
            return null;
        }
        require_once ROOT_PATH . '/includes/content_translation.php';
        $page = $spec['page'] ? $this->pageRow((int) $src['id']) : null;
        // 上次中断（额度暂停、服务商出错、执行器被杀）前已成功的模型回复：这次原样重放，不再发出、不再占额度。
        // 每收到一个成功回复就存进这一项（仍由本执行器持有时才写），接手的执行器从这里接着来
        $context = new AiRequestContext(fn (): bool => $this->reserveRequest($batchId), AiRequestContext::decodeReplies(
            isset($item['partial_json']) ? (string) $item['partial_json'] : null),
            function (array $replies) use ($id, $item): void {
                $this->db->update('translation_batch_items', ['partial_json' => AiRequestContext::encodeReplies($replies)],
                    'id = ? AND status = ? AND lease_until = ? AND attempts = ?', [$id, (string) $item['status'], (int) $item['lease_until'], (int) $item['attempts']]);
            });
        $bodySource = $page ?? $src;
        try {
            $source = TranslationWrite::source($src, $spec['title'], $spec['summary'], $bodySource, translationBodyField($bodySource));
            // 产品的结构化参数按定义的翻译规则（2.4.0，与单条翻译同一处理）
            if ($spec['table'] === 'products') $source = ProductSpecTranslation::augment($source, $src, $lang);
            $translated = ($this->generator)($source, $lang, $context);
        } catch (AiRequestBudgetExhausted) {
            // 额度用完：这一项放回去、不算一次尝试；已成功的回复存下，继续时接着用
            $this->release($item, $now, ['partial_json' => AiRequestContext::encodeReplies($context->replies)]);
            $this->pauseForBudget($batchId, $now);
            return false;
        } catch (Throwable $error) {
            $this->countAttempt($batchId);
            $attempts = (int) $item['attempts'];
            $message = mb_substr($error->getMessage(), 0, 250);
            if ($attempts >= self::MAX_ATTEMPTS) {
                if ($this->markHeld($item, 'failed', ['error' => $message, 'partial_json' => null], $now)) $this->log($batchId, $id, 'failed', $message, $now);
                return null;
            }
            // 服务商报错、网络中断、超时：已成功的回复留着，重试只补发没拿到回复的那一次。
            // 回复内容不合格导致的失败：存下的回复作废（可能正是它们导致失败，重放只会得到同样的结果）
            $partial = $context->interrupted ? AiRequestContext::encodeReplies($context->replies) : null;
            // 退避：租约时间设到「可以再试」的时刻，claim 在那之前不会领它（不占请求额度、不连打失败的接口）
            $retryAt = $now + self::backoff($attempts);
            if ($this->markHeld($item, 'pending', ['error' => $message, 'partial_json' => $partial], $now, $retryAt)) {
                $this->log($batchId, $id, 'retry_later', date('H:i:s', $retryAt) . ' ' . $message, $now);
            }
            return null;
        }
        $this->countAttempt($batchId);
        // 租约留着：本请求接着写库，别的页面这时领不走它。
        // 调模型期间被取消、或租约过期被别的页面重新领走，这份结果就作废，不落库（评审 F03）
        $kept = $this->markHeld($item, 'generated', [
            'result_json' => json_encode($translated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'partial_json' => null, 'source_fp' => self::sourceFp($src, $page), 'error' => '',
        ], $now, (int) $item['lease_until']);
        if (!$kept) return null;
        return $this->db->fetchOne('SELECT * FROM ' . DB_PREFIX . 'translation_batch_items WHERE id = ?', [$id]);
    }

    /** @param array<string,mixed> $item */
    private function applyItem(array $item, int $now): void
    {
        $id = (int) $item['id'];
        $row = $this->db->fetchOne('SELECT * FROM ' . DB_PREFIX . 'translation_batch_items WHERE id = ?', [$id]);
        if ($row === null || !self::stillHeld($row, $item)) return;
        $translated = json_decode((string) ($row['result_json'] ?? ''), true);
        if (!is_array($translated)) {
            $this->markHeld($item, 'pending', ['error' => 'result_unreadable'], $now);
            return;
        }
        $batchId = (int) $item['batch_id'];
        $type = $this->batchType($batchId);
        $spec = self::spec($type);
        $src = $this->source($type, (int) $row['source_id']);
        if ($src === null) {
            $this->markHeld($item, 'failed', ['error' => 'source_missing'], $now);
            return;
        }
        $srcPage = $spec['page'] ? $this->pageRow((int) $src['id']) : null;
        if (self::sourceFp($src, $srcPage) !== (string) $row['source_fp']) {
            if ($this->markHeld($item, 'conflict', ['error' => 'source_changed'], $now)) $this->log($batchId, $id, 'conflict', 'source_changed', $now);
            return;
        }
        require_once ROOT_PATH . '/includes/content_translation.php';
        $lang = (string) $row['lang'];
        $groupId = (int) ($src['translation_group_id'] ?: $src['id']);
        $bodyField = translationBodyField($srcPage ?? $src);
        $target = null;
        $targetPage = null;
        if ((int) $row['target_id'] > 0) {
            $target = $this->source($type, (int) $row['target_id']);
            if ($target === null) {
                $this->markHeld($item, 'failed', ['error' => 'target_missing'], $now);
                return;
            }
            // 译文单页的正文行：与写库层、编辑页同一行（TranslationState::pageBody），比对才对得上
            if ($spec['page']) $targetPage = $this->pageRow((int) $target['id']);
        }
        $read = [
            'table' => $spec['table'], 'model' => self::model($type), 'lang' => $lang, 'group_id' => $groupId,
            'src' => $src, 'src_page' => $srcPage, 'target' => $target, 'target_page' => $targetPage,
            'title_key' => $spec['title'], 'summary_key' => $spec['summary'], 'body_field' => $bodyField,
        ];
        // 写内容与记「已写入」在同一事务里：先锁住这一项再确认没被取消、租约仍是自己的。
        // 取消要改这一行，会排在这次写库之后；只在写库前读一次状态不够，读完到写入之间仍可能被取消（评审 F03）
        $guard = function () use ($item): string {
            $locked = $this->db->lockRow('translation_batch_items', (int) $item['id']);
            return $locked !== null && self::stillHeld($locked, $item) ? '' : self::LEASE_LOST;
        };
        $settle = function (int $targetId, string $outcome) use ($id, $now): void {
            $this->db->update('translation_batch_items', ['status' => $outcome, 'target_id' => $targetId, 'error' => '', 'lease_until' => 0, 'updated_at' => $now], 'id = ?', [$id]);
        };
        try {
            $writer = new TranslationWrite($this->db);
            // 已有译文已发布、人改过或审过的不覆盖（写库层统一规则，见 TranslationWrite::apply），存为待审
            // 已有译文时不用 newRow：它只在新建时用，而且新建时目标语言缺上级栏目会抛 translation_parent_missing
            $newData = $target === null ? TranslationWrite::newRow($spec['table'], $src, $translated, $lang, $groupId, $spec['title'], $spec['summary'], $bodyField) : [];
            $written = $writer->apply($read, $translated, $newData, $guard, $settle);
            if ($written['conflict'] === 'target_protected') {
                $written = $writer->propose($read, $translated, $guard, $settle);
            }
        } catch (DomainException $error) {
            // 生成之后、写库之前，目标语言的上级栏目被删了：结果留着（result_json），等人补上上级栏目后点重试直接写库
            if ($error->getMessage() === 'translation_parent_missing') {
                $parent = TranslationWrite::missingParent($spec['table'], $src, $lang);
                if ($this->markHeld($item, 'blocked', ['error' => self::PARENT_MISSING . ':' . (int) ($parent['id'] ?? 0)], $now)) {
                    $this->log($batchId, $id, 'blocked', (string) ($parent['name'] ?? ''), $now);
                }
                return;
            }
            $this->markHeld($item, 'generated', ['error' => mb_substr($error->getMessage(), 0, 250)], $now);
            return;
        } catch (Throwable $error) {
            // 结果还在，下一轮直接重试写库，不再调模型
            // 提交之后才抛错（例如提交后的回调）时这一项已是 applied，markHeld 对不上就不会把它改回去
            $this->markHeld($item, 'generated', ['error' => mb_substr($error->getMessage(), 0, 250)], $now);
            return;
        }
        match ($written['conflict']) {
            '', self::LEASE_LOST => null,   // 已在事务里记好；或这一项已不归本请求，什么都不动
            'target_exists' => $this->markHeld($item, 'exists', ['target_id' => $written['id'], 'error' => ''], $now),
            default => $this->markHeld($item, 'conflict', ['error' => $written['conflict']], $now)
                && $this->log($batchId, $id, 'conflict', (string) $written['conflict'], $now),
        };
    }

    /**
     * 只改仍归本请求的项：状态、租约到期时间、尝试次数都与领取时一致（评审 F03）。
     * 被取消、租约过期后被别的页面重新领取（尝试次数或租约变了）的，一律不动，返回 false。
     * @param array<string,mixed> $held 领取（或生成完）时读到的项 @param array<string,mixed> $fields
     */
    private function markHeld(array $held, string $status, array $fields, int $now, int $leaseUntil = 0): bool
    {
        return $this->db->update('translation_batch_items', ['status' => $status, 'lease_until' => $leaseUntil, 'updated_at' => $now] + $fields,
            'id = ? AND status = ? AND lease_until = ? AND attempts = ?',
            [(int) $held['id'], (string) $held['status'], (int) $held['lease_until'], (int) $held['attempts']]) === 1;
    }

    /** @param array<string,mixed> $row 现在库里的项 @param array<string,mixed> $held */
    private static function stillHeld(array $row, array $held): bool
    {
        return (string) $row['status'] === (string) $held['status'] && (int) $row['lease_until'] === (int) $held['lease_until']
            && (int) $row['attempts'] === (int) $held['attempts'];
    }

    private function finishIfDone(int $batchId, int $now): void
    {
        $open = (int) $this->db->fetchColumn('SELECT COUNT(*) FROM ' . DB_PREFIX . "translation_batch_items WHERE batch_id = ? AND status IN ('pending', 'generating', 'generated')", [$batchId]);
        if ($open === 0 && $this->db->execute('UPDATE ' . DB_PREFIX . "translation_batches SET status = 'done', updated_at = ? WHERE id = ? AND status = 'running'", [$now, $batchId]) === 1) {
            $this->log($batchId, 0, 'done', '', $now);
        }
    }

    /**
     * 占一个模型请求额度（每次真正发出请求前）。一条 UPDATE 完成判断与加一：几个执行器同时跑也不会一起越过上限。
     * 批次不在 running（被暂停、取消）或额度用完时返回 false，这次请求不发
     */
    private function reserveRequest(int $batchId): bool
    {
        return $this->db->execute('UPDATE ' . DB_PREFIX . "translation_batches SET requests = requests + 1 WHERE id = ? AND status = 'running' AND (max_calls = 0 OR requests < max_calls)", [$batchId]) === 1;
    }

    /** 记一次生成尝试（成功或失败；因额度放回的不算） */
    private function countAttempt(int $batchId): void
    {
        $this->db->execute('UPDATE ' . DB_PREFIX . 'translation_batches SET calls = calls + 1 WHERE id = ?', [$batchId]);
    }

    /** 领到的项放回去：本次不算一次尝试 @param array<string,mixed> $held @param array<string,mixed> $fields */
    private function release(array $held, int $now, array $fields = []): void
    {
        $this->db->update('translation_batch_items', ['status' => 'pending', 'attempts' => max(0, (int) $held['attempts'] - 1), 'lease_until' => 0, 'updated_at' => $now] + $fields,
            'id = ? AND status = ? AND lease_until = ? AND attempts = ?',
            [(int) $held['id'], (string) $held['status'], (int) $held['lease_until'], (int) $held['attempts']]);
    }

    private function pauseForBudget(int $batchId, int $now): void
    {
        $n = $this->db->execute('UPDATE ' . DB_PREFIX . "translation_batches SET status = 'paused', note = ?, updated_at = ? WHERE id = ? AND status = 'running'", [self::NOTE_BUDGET, $now, $batchId]);
        if ($n === 1) {
            $row = $this->batch($batchId);
            $this->log($batchId, 0, 'budget_paused', (int) ($row['requests'] ?? 0) . '/' . (int) ($row['max_calls'] ?? 0), $now);
        }
    }

    /** 记一条任务日志。日志写失败不影响翻译本身 */
    private function log(int $batchId, int $itemId, string $event, string $detail, int $now): bool
    {
        try {
            $this->db->insert('translation_batch_events', [
                'batch_id' => $batchId, 'item_id' => $itemId, 'event' => $event, 'detail' => mb_substr($detail, 0, 250), 'created_at' => $now,
            ]);
        } catch (Throwable) {
            // 表还没建（迁移未跑）或写失败：只少一条日志
        }
        return true;
    }


    private function batchStatus(int $batchId): string
    {
        return (string) $this->db->fetchColumn('SELECT status FROM ' . DB_PREFIX . 'translation_batches WHERE id = ?', [$batchId]);
    }

    /** @return array<string,mixed>|null 这一种内容里未删除的一条（文章、单页还要类型对得上） */
    private function source(string $type, int $id): ?array
    {
        $spec = self::spec($type);
        $where = ($spec['trash'] ? ' AND deleted_at IS NULL' : '') . ($spec['row_type'] !== null ? ' AND type = ?' : '');
        return $this->db->fetchOne('SELECT * FROM ' . DB_PREFIX . $spec['table'] . ' WHERE id = ?' . $where,
            $spec['row_type'] !== null ? [$id, $spec['row_type']] : [$id]);
    }

    /** 单页栏目下的正文行：编辑页打开的那一行，原文与译文都按它取（见 TranslationState::pageBody） @return array<string,mixed>|null */
    private function pageRow(int $channelId): ?array
    {
        return TranslationState::pageBody($this->db, $channelId);
    }

    /**
     * 生成时记下、写库前核对的原文指纹。产品、文章就是整行指纹（与 2.4.0 以前的批次存的值相同，升级后照样续跑）；
     * 单页的正文在正文行里，两行一起算：只改了单页正文也会被发现
     * @param array<string,mixed> $src @param array<string,mixed>|null $page
     */
    private static function sourceFp(array $src, ?array $page): string
    {
        $row = TranslationWrite::fingerprint($src);
        return $page === null ? $row : hash('sha256', $row . ':' . TranslationWrite::fingerprint($page));
    }

    /** 源记录在目标语言的现有译文 id（回收站里的不算），没有返回 0 */
    private function existingTarget(string $type, int $sourceId, string $lang): int
    {
        $spec = self::spec($type);
        $table = DB_PREFIX . $spec['table'];
        $groupId = (int) ($this->db->fetchColumn("SELECT translation_group_id FROM {$table} WHERE id = ?", [$sourceId]) ?: $sourceId);
        return (int) ($this->db->fetchColumn("SELECT id FROM {$table} WHERE translation_group_id = ? AND lang = ? AND id <> ?"
            . ($spec['trash'] ? ' AND deleted_at IS NULL' : '') . ' LIMIT 1', [$groupId, $lang, $sourceId]) ?: 0);
    }

    /** 已有译文的原文在生成/审阅之后改过（未追踪的译文不知道来历，不算） @param array<string,mixed> $src */
    private function outdated(string $type, array $src, int $targetId): bool
    {
        $spec = self::spec($type);
        $link = (new TranslationState($this->db))->link($spec['table'], $targetId);
        $target = $this->source($type, $targetId);
        if ($link === null || $target === null) return false;
        // 单页的正文行与编辑页、翻译工作中心同一行，几处对「过期」的判断一致
        $body = fn (array $row): ?array => $spec['page'] ? $this->pageRow((int) $row['id']) : null;
        return TranslationState::status($link, TranslationState::rowPrint($src, $spec['title'], $spec['summary'], $body($src)),
            TranslationState::rowPrint($target, $spec['title'], $spec['summary'], $body($target)))['outdated'];
    }

    /** 同一种内容的同一条、同一语言已在别的未完成批次里（不同种类的编号互不相干） */
    private function openElsewhere(string $type, int $sourceId, string $lang): bool
    {
        return (bool) $this->db->fetchColumn('SELECT 1 FROM ' . DB_PREFIX . 'translation_batch_items i JOIN ' . DB_PREFIX . 'translation_batches b ON b.id = i.batch_id'
            . " WHERE i.source_id = ? AND i.lang = ? AND b.content_type = ? AND i.status IN ('pending', 'generating', 'generated') AND b.status IN ('running', 'paused') LIMIT 1", [$sourceId, $lang, $type]);
    }
}
