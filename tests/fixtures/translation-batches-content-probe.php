<?php
/**
 * 批量翻译扩到文章与单页（2.4.0）的行为探针：独立进程、完整表结构（SQLite 内存库）、假模型。
 * 与 translation-batches-probe.php 同一套搭法，但栏目对应用真实的查法（按翻译组找目标语言的栏目），
 * 这样「目标语言缺上级栏目」与补上之后的恢复是真走一遍。每个场景打印 JSON，由 TranslationBatchesContentTest 断言。
 *
 * 用法：php translation-batches-content-probe.php <场景名>
 */

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('ROOT_PATH', dirname(__DIR__, 2));
define('DB_DRIVER', 'sqlite');
define('DB_PATH', ':memory:');
define('DB_PREFIX', 'yikai_');
define('DB_CHARSET', 'utf8mb4');
define('DEBUG', true);

require ROOT_PATH . '/config/database.php';
require ROOT_PATH . '/includes/models/autoload.php';
require ROOT_PATH . '/includes/TranslationBatches.php';
db()->getPdo()->exec((string) file_get_contents(ROOT_PATH . '/install/sql/sqlite.sql'));
foreach (['settings', 'channels', 'contents', 'products', 'content_revisions', 'translation_links'] as $table) db()->execute('DELETE FROM ' . DB_PREFIX . $table);

$GLOBALS['probe_config'] = ['site_lang' => 'zh-CN'];
function config(string $key, mixed $default = ''): mixed { return $GLOBALS['probe_config'][$key] ?? $default; }
/** 与 includes/functions.php 的 findTranslatedChannelId 相同：按栏目的翻译组找目标语言的那一个 */
function findTranslatedChannelId(int $srcChannelId, string $toLang): int
{
    if ($srcChannelId <= 0) return 0;
    $src = channelModel()->find($srcChannelId);
    if (!$src) return 0;
    $group = (int) ($src['translation_group_id'] ?: $src['id']);
    $target = channelModel()->queryOne('SELECT id FROM ' . channelModel()->tableName() . ' WHERE translation_group_id = ? AND lang = ?', [$group, $toLang]);
    return $target ? (int) $target['id'] : 0;
}
function resolveSlug(string $input, string $title, string $table, int $excludeId = 0): string { return 'auto-' . bin2hex(random_bytes(4)); }
function resolveExtFieldOwner(string $type): string { return ''; }
function adminLog(string $module, string $action, string $detail = ''): void {}
final class ExtFields
{
    public static function copyValues(string $owner, int $from, int $to): void {}
    /** @return list<array<string,mixed>> */
    public static function fields(string $owner, bool $onlyEnabled = true): array { return []; }
}

$now = 1800000000;
/** 栏目：$group 为 0 时自成一组 */
$channel = static function (string $name, string $lang = 'zh-CN', int $group = 0, string $type = 'list', int $parent = 0) use ($now): int {
    $id = (int) channelModel()->create(['name' => $name, 'slug' => 'c-' . bin2hex(random_bytes(3)), 'type' => $type, 'lang' => $lang,
        'translation_group_id' => $group, 'parent_id' => $parent, 'description' => $name . ' 描述', 'status' => 1, 'created_at' => $now]);
    if ($group === 0) db()->execute('UPDATE yikai_channels SET translation_group_id = id WHERE id = ?', [$id]);
    return $id;
};
$article = static fn (string $title, int $channelId, string $lang = 'zh-CN', int $group = 0, string $type = 'article', int $status = 1): int => (int) contentModel()->create([
    'title' => $title, 'summary' => $title . '摘要', 'content' => '<p>' . $title . '正文</p>', 'slug' => 'a-' . bin2hex(random_bytes(3)),
    'channel_id' => $channelId, 'type' => $type, 'lang' => $lang, 'translation_group_id' => $group, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
]);
/** 单页：栏目行（type=page）+ 栏目下的正文行 */
$page = static function (string $name, int $parent = 0) use ($channel, $now): int {
    $id = $channel($name, 'zh-CN', 0, 'page', $parent);
    contentModel()->create(['title' => $name, 'summary' => $name . '摘要', 'content' => '<p>' . $name . '页面正文</p>', 'slug' => 'pg-' . bin2hex(random_bytes(3)),
        'channel_id' => $id, 'type' => 'page', 'lang' => 'zh-CN', 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
    return $id;
};
$calls = [];
/** 假模型：每次先过额度，记下「标题→语言」；$hook 在「模型请求进行中」做别的事 */
$generator = static function (?Closure $hook = null) use (&$calls): Closure {
    return static function (array $source, string $lang, ?AiRequestContext $context = null) use (&$calls, $hook): array {
        $context?->beforeRequest();
        $calls[] = $source['title'] . '→' . $lang;
        if ($hook !== null) $hook($source, $lang);
        return ['title' => "[{$lang}] " . $source['title'], 'summary' => "[{$lang}] summary", 'content' => "<p>[{$lang}] " . strip_tags((string) $source['content']) . '</p>'];
    };
};
$items = static fn (int $batch): array => array_map(static fn (array $r): array => ['source_id' => (int) $r['source_id'], 'lang' => (string) $r['lang'], 'status' => (string) $r['status'],
    'attempts' => (int) $r['attempts'], 'target_id' => (int) $r['target_id'], 'error' => (string) $r['error'], 'has_result' => $r['result_json'] !== null],
    db()->fetchAll('SELECT * FROM yikai_translation_batch_items WHERE batch_id = ? ORDER BY id', [$batch]));
$batchRow = static fn (int $batch): array => array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v,
    array_intersect_key((array) db()->fetchOne('SELECT * FROM yikai_translation_batches WHERE id = ?', [$batch]), array_flip(['content_type', 'status', 'requests', 'calls', 'total', 'note'])));
$events = static fn (int $batch): array => array_map(static fn (array $r): string => $r['event'] . ($r['detail'] !== '' ? ':' . $r['detail'] : ''),
    db()->fetchAll('SELECT event, detail FROM yikai_translation_batch_events WHERE batch_id = ? ORDER BY id', [$batch]));
$articlesIn = static fn (string $lang): array => db()->fetchAll('SELECT id, title, channel_id, status, slug, translation_group_id, deleted_at FROM yikai_contents WHERE lang = ? AND type = ? ORDER BY id', [$lang, 'article']);
$out = [];

switch ((string) ($argv[1] ?? '')) {
    case 'article':
        // 新闻栏目已有英文版、还没有日文版：英文直接建，日文等上级栏目；补上日文栏目后点重试，日文接着建，模型一共只调两次
        $news = $channel('新闻');
        $newsEn = $channel('News', 'en', $news);
        $a = $article('新品发布', $news);
        $svc = new TranslationBatches(db(), $generator());
        $created = $svc->create(1, [$a], ['en', 'ja'], 'zh-CN', $now, 'missing', 'article');
        $out['created'] = $created;
        $out['first'] = $svc->step($created['batch_id'], 30, static fn (): int => $now);
        $out['batch_first'] = $batchRow($created['batch_id']);
        $out['items_first'] = $items($created['batch_id']);
        $out['en'] = $articlesIn('en');
        $out['news_en'] = $newsEn;
        $out['calls_first'] = $calls;
        $out['ja_before'] = $articlesIn('ja');
        // 没补栏目就重试：仍然等，不调模型
        $out['retry_too_early'] = $svc->retry($created['batch_id'], $now + 10);
        $svc->step($created['batch_id'], 30, static fn (): int => $now + 10);
        $out['items_still_blocked'] = $items($created['batch_id']);
        $out['calls_still'] = count($calls);
        // 补上日文栏目，重试
        $newsJa = $channel('ニュース', 'ja', $news);
        $out['retried'] = $svc->retry($created['batch_id'], $now + 20);
        $out['second'] = $svc->step($created['batch_id'], 30, static fn (): int => $now + 20);
        $out['batch_second'] = $batchRow($created['batch_id']);
        $out['items_second'] = $items($created['batch_id']);
        $out['ja'] = $articlesIn('ja');
        $out['news_ja'] = $newsJa;
        $out['calls'] = $calls;
        // 已完成后再跑：不再调模型、不再写
        $svc->step($created['batch_id'], 30, static fn (): int => $now + 30);
        $out['calls_after_done'] = count($calls);
        $out['rows_after_done'] = ['en' => count($articlesIn('en')), 'ja' => count($articlesIn('ja'))];
        $out['events'] = $events($created['batch_id']);
        $out['links'] = db()->fetchAll("SELECT table_name, source_id, lang, state FROM yikai_translation_links WHERE table_name = 'contents' ORDER BY id");
        break;

    case 'page':
        // 顶层单页与挂在「关于我们」（列表栏目，没有英文版）下的子单页
        $top = $page('联系我们');
        $about = $channel('关于我们');
        $child = $page('公司历史', $about);
        $svc = new TranslationBatches(db(), $generator());
        $created = $svc->create(1, [$top, $child], ['en'], 'zh-CN', $now, 'missing', 'page');
        $out['created'] = $created;
        $out['first'] = $svc->step($created['batch_id'], 30, static fn (): int => $now);
        $out['items_first'] = $items($created['batch_id']);
        $out['calls_first'] = count($calls);
        // 翻译上级栏目「关于我们」（这里直接建英文版，相当于人先用单条翻译建好），再重试
        $aboutEn = $channel('About us', 'en', $about);
        $svc->retry($created['batch_id'], $now + 20);
        $out['second'] = $svc->step($created['batch_id'], 30, static fn (): int => $now + 20);
        $out['items_second'] = $items($created['batch_id']);
        $out['about_en'] = $aboutEn;
        $out['calls'] = $calls;
        $out['pages_en'] = db()->fetchAll("SELECT id, name, description, parent_id, type, status, translation_group_id, slug FROM yikai_channels WHERE lang = 'en' AND type = 'page' ORDER BY id");
        $out['bodies_en'] = db()->fetchAll("SELECT channel_id, title, content, status, lang, type FROM yikai_contents WHERE lang = 'en' AND type = 'page' ORDER BY id");
        $out['batch'] = $batchRow($created['batch_id']);
        $out['links'] = db()->fetchAll("SELECT table_name, source_id, lang, state FROM yikai_translation_links WHERE table_name = 'channels' ORDER BY id");
        break;

    case 'parent_removed_after_generation':
        // 模型请求进行中，目标语言的栏目被删了：结果留着、记为等上级栏目；补回栏目后重试直接写库，不再调模型
        $news = $channel('新闻');
        $newsEn = $channel('News', 'en', $news);
        $a = $article('展会通知', $news);
        $svc = new TranslationBatches(db(), $generator(static function () use ($newsEn): void {
            db()->execute('DELETE FROM yikai_channels WHERE id = ?', [$newsEn]);
        }));
        $created = $svc->create(1, [$a], ['en'], 'zh-CN', $now, 'missing', 'article');
        $svc->step($created['batch_id'], 30, static fn (): int => $now);
        $out['items_blocked'] = $items($created['batch_id']);
        $out['en_while_blocked'] = $articlesIn('en');
        $out['calls_first'] = count($calls);
        $newsEn2 = $channel('News', 'en', $news);
        $out['retried'] = $svc->retry($created['batch_id'], $now + 20);
        $out['items_after_retry'] = $items($created['batch_id']);
        $svc->step($created['batch_id'], 30, static fn (): int => $now + 20);
        $out['items_done'] = $items($created['batch_id']);
        $out['en'] = $articlesIn('en');
        $out['news_en2'] = $newsEn2;
        $out['calls'] = count($calls);
        break;

    case 'interrupted':
        // 上一个执行器生成完、写库前被杀（结果在库里、租约过期）；接手的写一次、不调模型；
        // 两个执行器先后再跑、浏览器又点一次「继续」：每项只写一次
        $news = $channel('新闻');
        $channel('News', 'en', $news);
        $a = $article('技术白皮书', $news);
        $p = $page('售后服务');
        $svcA = new TranslationBatches(db(), $generator(static function (): void { throw new RuntimeException('model must not be called'); }));
        $ba = $svcA->create(1, [$a], ['en'], 'zh-CN', $now, 'missing', 'article');
        $src = contentModel()->find($a);
        db()->execute('UPDATE yikai_translation_batch_items SET status = ?, attempts = 1, result_json = ?, source_fp = ?, lease_until = ? WHERE batch_id = ?',
            ['generated', json_encode(['title' => 'Saved earlier', 'summary' => 'S', 'content' => '<p>B</p>']), TranslationWrite::fingerprint($src), $now - 1, $ba['batch_id']]);
        $svcA->step($ba['batch_id'], 30, static fn (): int => $now);
        $svcA->step($ba['batch_id'], 30, static fn (): int => $now + 400);
        $out['article_items'] = $items($ba['batch_id']);
        $out['article_en'] = $articlesIn('en');
        // 单页：中途租约过期被另一个执行器领走，前一个的结果作废；最后只有一份英文单页与一行正文
        $svcP = new TranslationBatches(db(), $generator());
        $bp = $svcP->create(1, [$p], ['en'], 'zh-CN', $now, 'missing', 'page');
        db()->execute("UPDATE yikai_translation_batch_items SET status = 'generating', attempts = 1, lease_until = ? WHERE batch_id = ?", [$now + 100, $bp['batch_id']]);
        $out['page_while_leased'] = $svcP->step($bp['batch_id'], 30, static fn (): int => $now);
        $svcP->drain(30, static fn (): int => $now + 400);
        $svcP->step($bp['batch_id'], 30, static fn (): int => $now + 500);
        $out['page_items'] = $items($bp['batch_id']);
        $out['page_en_rows'] = (int) db()->fetchColumn("SELECT COUNT(*) FROM yikai_channels WHERE lang = 'en' AND type = 'page'");
        $out['page_en_bodies'] = (int) db()->fetchColumn("SELECT COUNT(*) FROM yikai_contents WHERE lang = 'en' AND type = 'page'");
        // 同一单页同一语言再建一批：已有译文，记 exists，不重复
        $again = $svcP->create(1, [$p], ['en'], 'zh-CN', $now + 600, 'missing', 'page');
        $out['page_again'] = $items($again['batch_id']);
        $out['calls'] = $calls;
        break;

    case 'reviewed_published':
        // 已发布、已审的英文文章与英文单页：原文改过后建「更新过期译文」批次，只存待审，线上译文不动、仍是发布状态
        require_once ROOT_PATH . '/includes/TranslationState.php';
        $news = $channel('新闻');
        $newsEn = $channel('News', 'en', $news);
        $a = $article('年度报告', $news);
        db()->execute('UPDATE yikai_contents SET translation_group_id = id WHERE id = ?', [$a]);
        $t = $article('Annual report (reviewed)', $newsEn, 'en', $a, 'article', 1);
        $states = new TranslationState(db());
        $states->markReviewed('contents', $t, $a, 'en', TranslationState::rowFingerprint(contentModel()->find($a), 'title', 'summary'),
            TranslationState::rowFingerprint(contentModel()->find($t), 'title', 'summary'), 7, $now);
        $p = $page('隐私政策');
        $pEn = $channel('Privacy (reviewed)', 'en', $p, 'page');
        contentModel()->create(['title' => 'Privacy (reviewed)', 'summary' => 'S', 'content' => '<p>Reviewed privacy text</p>', 'slug' => 'pg-en-' . bin2hex(random_bytes(3)),
            'channel_id' => $pEn, 'type' => 'page', 'lang' => 'en', 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $body = static fn (int $id): ?array => db()->fetchOne('SELECT * FROM yikai_contents WHERE channel_id = ? ORDER BY id DESC LIMIT 1', [$id]);
        $states->markReviewed('channels', $pEn, $p, 'en', TranslationState::rowFingerprint(channelModel()->find($p), 'name', 'description', $body($p)),
            TranslationState::rowFingerprint(channelModel()->find($pEn), 'name', 'description', $body($pEn)), 7, $now);
        // 改原文：文章改标题；单页只改正文行（栏目行不动）
        db()->execute('UPDATE yikai_contents SET title = ? WHERE id = ?', ['年度报告（修订）', $a]);
        db()->execute("UPDATE yikai_contents SET content = '<p>隐私政策（修订）</p>' WHERE channel_id = ?", [$p]);
        $beforeArticle = contentModel()->find($t);
        $beforePage = channelModel()->find($pEn);
        $beforeBody = $body($pEn);
        $svc = new TranslationBatches(db(), $generator());
        $ca = $svc->create(1, [$a], ['en'], 'zh-CN', $now, 'update', 'article');
        $cp = $svc->create(1, [$p], ['en'], 'zh-CN', $now, 'update', 'page');
        $out['created'] = [$ca, $cp];
        $svc->step($ca['batch_id'], 30, static fn (): int => $now);
        $svc->step($cp['batch_id'], 30, static fn (): int => $now);
        $out['article_items'] = $items($ca['batch_id']);
        $out['page_items'] = $items($cp['batch_id']);
        $out['article_unchanged'] = TranslationWrite::fingerprint($beforeArticle) === TranslationWrite::fingerprint(contentModel()->find($t));
        $out['page_unchanged'] = TranslationWrite::fingerprint($beforePage) === TranslationWrite::fingerprint(channelModel()->find($pEn))
            && TranslationWrite::fingerprint($beforeBody) === TranslationWrite::fingerprint($body($pEn));
        $out['article_status'] = (int) contentModel()->find($t)['status'];
        $out['page_status'] = [(int) channelModel()->find($pEn)['status'], (int) $body($pEn)['status']];
        $out['proposals'] = array_map(static fn (array $r): array => ['table' => $r['table_name'], 'target' => (int) $r['target_id'], 'has_proposal' => (string) $r['proposal_json'] !== '',
            'proposal_title' => (string) (json_decode((string) $r['proposal_json'], true)['title'] ?? '')],
            db()->fetchAll('SELECT table_name, target_id, proposal_json FROM yikai_translation_links WHERE target_id IN (?, ?) ORDER BY table_name', [$t, $pEn]));
        $out['ids'] = ['article_target' => $t, 'page_target' => $pEn];
        break;

    case 'type_rules':
        // 每批只收自己那一种：文章批次不收案例、单页批次不收列表栏目；不同种类的同一编号互不当作「已在别的批次里」
        $news = $channel('新闻');
        $channel('News', 'en', $news);
        $a = $article('文章一', $news);
        $case = $article('案例一', $news, 'zh-CN', 0, 'case');
        $p = $page('下载中心');
        $svc = new TranslationBatches(db(), $generator());
        $out['article_batch'] = $svc->create(1, [$a, $case, $p], ['en'], 'zh-CN', $now, 'missing', 'article');
        $out['page_batch'] = $svc->create(1, [$p, $news, $a], ['en'], 'zh-CN', $now, 'missing', 'page');
        // 产品与文章同一个编号：各自排队
        db()->execute('DELETE FROM yikai_products');
        $productId = (int) productModel()->create(['id' => $a, 'title' => '泵', 'summary' => 'S', 'content' => '<p>B</p>', 'slug' => 'p-x', 'lang' => 'zh-CN', 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $out['product_id_equals_article_id'] = $productId === $a;
        $out['product_batch'] = $svc->create(1, [$productId], ['en'], 'zh-CN', $now, 'missing', 'product');
        $out['types'] = array_column(db()->fetchAll('SELECT content_type FROM yikai_translation_batches ORDER BY id'), 'content_type');
        $out['article_items'] = $items($out['article_batch']['batch_id']);
        $out['page_items'] = $items($out['page_batch']['batch_id']);
        try {
            $svc->create(1, [$a], ['en'], 'zh-CN', $now, 'missing', 'case');
            $out['bad_type'] = 'accepted';
        } catch (InvalidArgumentException $e) {
            $out['bad_type'] = $e->getMessage();
        }
        $out['item_titles'] = [array_column($svc->items($out['article_batch']['batch_id']), 'source_title'), array_column($svc->items($out['page_batch']['batch_id']), 'source_title')];
        break;

    case 'pause_resume':
        // 暂停期间不调模型；继续后做完；取消把等上级栏目的项也一并关掉
        $news = $channel('新闻');
        $channel('News', 'en', $news);
        $ids = [$article('一', $news), $article('二', $news), $article('三', $news)];
        $svc = new TranslationBatches(db(), $generator());
        $created = $svc->create(1, $ids, ['en'], 'zh-CN', $now, 'missing', 'article');
        $svc->pause($created['batch_id'], $now);
        $out['while_paused'] = $svc->step($created['batch_id'], 30, static fn (): int => $now);
        $out['calls_paused'] = count($calls);
        $svc->resume($created['batch_id'], $now + 5);
        $out['after_resume'] = $svc->step($created['batch_id'], 30, static fn (): int => $now + 5);
        $out['batch'] = $batchRow($created['batch_id']);
        $out['calls'] = count($calls);
        $other = $channel('公告');
        $blocked = $svc->create(1, [$article('四', $other)], ['en'], 'zh-CN', $now + 10, 'missing', 'article');
        $svc->step($blocked['batch_id'], 30, static fn (): int => $now + 10);
        $out['blocked_items'] = $items($blocked['batch_id']);
        $out['blocked_batch'] = $batchRow($blocked['batch_id']);
        $svc->cancel($blocked['batch_id'], $now + 20);
        $out['after_cancel'] = $items($blocked['batch_id']);
        break;

    case 'pinned_body':
        // 单页栏目下有两行正文：编辑页打开的是置顶的那一行（编号更小），另有一行更新、未置顶的草稿，文字相同。
        // 读原文、判断过期、指纹、保护、写库都要落在编辑页打开的那一行（Codex 12-05 在 14982cff 上复现：写进了另一行）
        $editorBody = static fn (int $channelId): ?array => db()->fetchOne('SELECT * FROM yikai_contents WHERE channel_id = ? ORDER BY is_top DESC, id DESC LIMIT 1', [$channelId]);
        $bodyRow = static fn (int $channelId, string $lang, string $content, int $top, int $status): int => (int) contentModel()->create([
            'title' => 'T', 'summary' => 'S', 'content' => $content, 'slug' => 'pg-' . bin2hex(random_bytes(3)), 'channel_id' => $channelId, 'type' => 'page',
            'lang' => $lang, 'is_top' => $top, 'status' => $status, 'created_at' => $now, 'updated_at' => $now]);
        // $twoSourceRows：原文栏目下也有一行更新、未置顶的正文（文字相同），用来看「只改了编辑页那一行原文」能不能被判为过期
        $variant = static function (string $name, string $kind, bool $twoSourceRows = false) use ($channel, $bodyRow, $editorBody, $generator, $items, $now): array {
            $src = $channel($name, 'zh-CN', 0, 'page');
            $srcPinned = $bodyRow($src, 'zh-CN', '<p>原文页面正文</p>', 1, 1);
            if ($twoSourceRows) $bodyRow($src, 'zh-CN', '<p>原文页面正文</p>', 0, 0);
            $en = $channel('[en] ' . $name, 'en', $src, 'page');
            db()->execute('UPDATE yikai_channels SET status = 0 WHERE id = ?', [$en]);   // 译文栏目是草稿
            $enPinned = $bodyRow($en, 'en', '<p>[en] 原文页面正文</p>', 1, $kind === 'published' ? 1 : 0);
            $enSecondary = $bodyRow($en, 'en', '<p>[en] 原文页面正文</p>', 0, 0);
            (new TranslationState(db()))->recordMachine('channels', $en, $src, 'en',
                TranslationState::rowFingerprint(channelModel()->find($src), 'name', 'description', contentModel()->find($srcPinned)),
                TranslationState::rowFingerprint(channelModel()->find($en), 'name', 'description', contentModel()->find($enPinned)), $now);
            // 人改过编辑页打开的那一行（另一行没动）
            if ($kind === 'edited') db()->execute('UPDATE yikai_contents SET content = ? WHERE id = ?', ['<p>Edited by hand</p>', $enPinned]);
            $svc = new TranslationBatches(db(), $generator());
            $r = ['outdated_before_edit' => $svc->create(1, [$src], ['en'], 'zh-CN', $now, 'update', 'page')['total']];
            // 只改编辑页打开的那一行原文
            db()->execute('UPDATE yikai_contents SET content = ? WHERE id = ?', ['<p>新版正文</p>', $srcPinned]);
            $pinnedBefore = contentModel()->find($enPinned);
            $secondaryBefore = contentModel()->find($enSecondary);
            $created = $svc->create(1, [$src], ['en'], 'zh-CN', $now + 1, 'update', 'page');
            $svc->step($created['batch_id'], 30, static fn (): int => $now + 1);
            $link = db()->fetchOne("SELECT proposal_json FROM yikai_translation_links WHERE table_name = 'channels' AND target_id = ?", [$en]);
            return $r + [
                'outdated_after_edit' => $created['total'],
                'item' => $items($created['batch_id'])[0]['status'] ?? null,
                'editor_row_is_pinned' => (int) ($editorBody($en)['id'] ?? 0) === $enPinned,
                'editor_body' => (string) ($editorBody($en)['content'] ?? ''),
                'pinned_unchanged' => TranslationWrite::fingerprint($pinnedBefore) === TranslationWrite::fingerprint(contentModel()->find($enPinned)),
                'secondary_unchanged' => TranslationWrite::fingerprint($secondaryBefore) === TranslationWrite::fingerprint(contentModel()->find($enSecondary)),
                'secondary_body' => (string) contentModel()->find($enSecondary)['content'],
                'proposal_content' => (string) (json_decode((string) ($link['proposal_json'] ?? ''), true)['content'] ?? ''),
            ];
        };
        $out['machine'] = $variant('关于本公司', 'machine');
        $out['source_rows'] = $variant('企业文化', 'machine', true);
        $out['published'] = $variant('服务条款', 'published');
        $out['edited'] = $variant('隐私声明', 'edited');
        break;

    case 'blocked_keeps_replies':
        // 两次模型请求的文章：第一次成功并存下回复，第二次网络中断；退避期间目标语言栏目被删，到点再跑时进入「等上级栏目」。
        // 存下的回复要留着：补回栏目、点重试后只补发第二次（Codex 12-05 在 14982cff 上复现：第一次被重发）
        $news = $channel('新闻');
        $newsEn = $channel('News', 'en', $news);
        $a = $article('产品手册', $news);
        $sends = ['part1' => 0, 'part2' => 0];
        $failPart2 = 1;
        $svc = new TranslationBatches(db(), static function (array $source, string $lang, AiRequestContext $context) use (&$sends, &$failPart2): array {
            $parts = [];
            foreach (['part1', 'part2'] as $part) {
                $key = AiRequestContext::key($part . ':' . $source['title'] . '→' . $lang, 'system', 0.2, true);
                if (isset($context->replies[$key])) {
                    $context->replayed++;
                    $parts[$part] = $context->replies[$key]['content'];
                    continue;
                }
                $context->beforeRequest();
                $sends[$part]++;
                if ($part === 'part2' && $failPart2-- > 0) {
                    $context->interrupted = true;   // 与 AiService 一致：没拿到回复
                    throw new RuntimeException('connection reset');
                }
                $context->interrupted = false;
                $context->remember($key, "[{$lang}] {$part}");
                $parts[$part] = "[{$lang}] {$part}";
            }
            return ['title' => "[{$lang}] " . $source['title'], 'summary' => $parts['part1'], 'content' => '<p>' . $parts['part2'] . '</p>'];
        });
        $saved = static fn (int $batch): int => count(AiRequestContext::decodeReplies((string) db()->fetchColumn('SELECT partial_json FROM yikai_translation_batch_items WHERE batch_id = ?', [$batch])));
        $created = $svc->create(1, [$a], ['en'], 'zh-CN', $now, 'missing', 'article');
        $id = $created['batch_id'];
        $svc->step($id, 30, static fn (): int => $now);
        $out['after_failure'] = ['status' => $items($id)[0]['status'], 'saved' => $saved($id), 'sends' => $sends];
        // 退避还没到：删掉英文栏目
        db()->execute('DELETE FROM yikai_channels WHERE id = ?', [$newsEn]);
        $later = $now + TranslationBatches::backoff(1) + 1;
        $svc->step($id, 30, static fn (): int => $later);
        $out['blocked'] = ['status' => $items($id)[0]['status'], 'saved' => $saved($id), 'sends' => $sends, 'requests' => $batchRow($id)['requests']];
        // 补回英文栏目，点重试
        $newsEn2 = $channel('News', 'en', $news);
        $out['retried'] = $svc->retry($id, $later + 10);
        $out['saved_after_retry'] = $saved($id);
        $svc->step($id, 30, static fn (): int => $later + 10);
        $out['done'] = ['status' => $items($id)[0]['status'], 'sends' => $sends, 'batch' => $batchRow($id)];
        $out['en'] = array_map(static fn (array $row): array => ['title' => $row['title'], 'channel_id' => (int) $row['channel_id']], $articlesIn('en'));
        $out['news_en2'] = $newsEn2;
        break;

    case 'category':
        // 产品分类批次（2.4.0 执行单第 07 项）：原文改过后建「更新过期译文」批次。
        // 英文译文四种：人改过的草稿、已审已上线、机器译已上线、机器译草稿——只有最后一种直接覆盖，其余存待审、线上原样。
        // 另：同源同目标在未完成批次里不重复排队；子分类新建英文挂到英文上级，日文缺上级分类时等着（不调模型）。
        require_once ROOT_PATH . '/includes/TranslationState.php';
        db()->execute('DELETE FROM yikai_product_categories');
        $states = new TranslationState(db());
        $cat = static function (string $name, string $lang = 'zh-CN', int $group = 0, int $status = 1, int $parent = 0) use ($now): int {
            $id = (int) productCategoryModel()->create(['name' => $name, 'slug' => 'pc-' . bin2hex(random_bytes(3)), 'description' => $name . ' 描述',
                'lang' => $lang, 'translation_group_id' => $group, 'parent_id' => $parent, 'status' => $status, 'created_at' => $now]);
            if ($group === 0) db()->execute('UPDATE yikai_product_categories SET translation_group_id = id WHERE id = ?', [$id]);
            return $id;
        };
        $fp = static fn (int $id): string => TranslationState::rowFingerprint((array) productCategoryModel()->find($id), 'name', 'description');
        $sources = [];
        $targets = [];
        foreach (['edited' => 0, 'reviewed' => 1, 'live' => 1, 'draft' => 0] as $kind => $status) {
            $src = $cat('分类-' . $kind);
            $en = $cat('Category ' . $kind, 'en', $src, $status);
            if ($kind === 'reviewed') $states->markReviewed('product_categories', $en, $src, 'en', $fp($src), $fp($en), 7, $now);
            else $states->recordMachine('product_categories', $en, $src, 'en', $fp($src), $fp($en), $now);
            if ($kind === 'edited') db()->execute('UPDATE yikai_product_categories SET name = ? WHERE id = ?', ['Category edited by sales', $en]);
            $sources[$kind] = $src;
            $targets[$kind] = $en;
        }
        // 改原文的名称与描述：四条英文都算过期
        foreach ($sources as $kind => $src) db()->execute('UPDATE yikai_product_categories SET name = ?, description = ? WHERE id = ?', ['分类-' . $kind . '（修订）', '修订后的描述', $src]);
        $before = array_map(static fn (int $id): array => (array) productCategoryModel()->find($id), $targets);
        $svc = new TranslationBatches(db(), $generator());
        $update = $svc->create(1, array_values($sources), ['en'], 'zh-CN', $now, 'update', 'category');
        $out['update'] = $update;
        $out['again'] = $svc->create(1, array_values($sources), ['en'], 'zh-CN', $now, 'update', 'category');
        $svc->step($update['batch_id'], 30, static fn (): int => $now);
        $out['update_items'] = array_combine(array_keys($sources), array_column($items($update['batch_id']), 'status'));
        $out['rows'] = [];
        foreach ($targets as $kind => $id) {
            $row = (array) productCategoryModel()->find($id);
            $link = $states->link('product_categories', $id);
            $proposal = json_decode((string) ($link['proposal_json'] ?? ''), true);
            $out['rows'][$kind] = ['unchanged' => $row === $before[$kind], 'name' => (string) $row['name'], 'description' => (string) $row['description'],
                'status' => (int) $row['status'], 'state' => (string) ($link['state'] ?? ''), 'proposal' => is_array($proposal) ? [$proposal['title'] ?? null, $proposal['summary'] ?? null] : null];
        }
        // 子分类：上级「分类-live」有英文、没有日文
        $child = $cat('子分类', 'zh-CN', 0, 1, $sources['live']);
        $missing = $svc->create(1, [$child], ['en', 'ja'], 'zh-CN', $now, 'missing', 'category');
        $svc->step($missing['batch_id'], 30, static fn (): int => $now);
        $out['missing_items'] = $items($missing['batch_id']);
        $childEn = db()->fetchOne('SELECT name, parent_id, status, lang FROM yikai_product_categories WHERE translation_group_id = ? AND lang = ?', [$child, 'en']);
        $out['child_en'] = $childEn ? ['name' => (string) $childEn['name'], 'parent_is_en_live' => (int) $childEn['parent_id'] === $targets['live'], 'status' => (int) $childEn['status']] : null;
        $out['child_ja_rows'] = (int) db()->fetchColumn('SELECT COUNT(*) FROM yikai_product_categories WHERE translation_group_id = ? AND lang = ?', [$child, 'ja']);
        $out['item_titles'] = array_column($svc->items($update['batch_id']), 'source_title');
        $out['batch_type'] = $svc->batchType($update['batch_id']);
        $out['calls'] = $calls;
        break;

    default:
        fwrite(STDERR, "unknown scenario\n");
        exit(2);
}
$out['in_transaction'] = db()->getPdo()->inTransaction();
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
