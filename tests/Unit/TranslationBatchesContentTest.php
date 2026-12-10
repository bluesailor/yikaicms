<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 批量翻译扩到文章与单页（2.4.0 路线图 4.5 第 1 项）。
 * 场景在独立进程里跑（完整表结构、假模型、真实的栏目对应），见 tests/fixtures/translation-batches-content-probe.php。
 * 产品的既有行为由 TranslationBatchesTest 守着，这里不重复。
 */
final class TranslationBatchesContentTest extends TestCase
{
    /** @return array<string,mixed> */
    private function probe(string $scenario): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT_PATH . '/tests/fixtures/translation-batches-content-probe.php') . ' ' . escapeshellarg($scenario);
        $lines = [];
        $exit = 0;
        exec($cmd . ' 2>&1', $lines, $exit);
        self::assertSame(0, $exit, "探针执行失败：\n" . implode("\n", $lines));
        $decoded = json_decode(implode("\n", $lines), true);
        self::assertIsArray($decoded, '探针输出不是 JSON：' . implode("\n", $lines));
        self::assertFalse($decoded['in_transaction'], '事务必须收尾');
        return $decoded;
    }

    public function testArticleIsPlacedInTheTranslatedChannelAndWaitsWhereTheChannelIsMissing(): void
    {
        $r = $this->probe('article');
        self::assertSame(2, $r['created']['total']);
        self::assertSame(['applied' => 1, 'blocked' => 1], $r['first']);
        self::assertSame('article', $r['batch_first']['content_type']);
        self::assertSame(1, $r['batch_first']['requests'], '等上级栏目的项不发模型请求');
        self::assertSame(['新品发布→en'], $r['calls_first']);

        $en = $r['en'][0];
        self::assertSame($r['news_en'], $en['channel_id'], '译文挂在目标语言的栏目下');
        self::assertSame(0, $en['status'], '机器译文落草稿');
        self::assertStringEndsWith('-en', $en['slug']);
        self::assertSame($r['items_first'][0]['source_id'], $en['translation_group_id']);

        $ja = $r['items_first'][1];
        self::assertSame(['blocked', 0, 0, false], [$ja['status'], $ja['attempts'], $ja['target_id'], $ja['has_result']]);
        self::assertStringStartsWith('parent_missing:', $ja['error']);
        self::assertSame([], $r['ja_before'], '缺上级栏目时绝不沿用原语言栏目建译文');
    }

    public function testRetryAfterTheParentIsTranslatedFinishesWithOneWriteEach(): void
    {
        $r = $this->probe('article');
        self::assertSame('blocked', $r['items_still_blocked'][1]['status'], '上级栏目还没补就重试：照样等');
        self::assertSame(1, $r['calls_still'], '照样等的那次不调模型');
        self::assertSame(1, $r['retried']);
        self::assertSame(['applied' => 2], $r['second']);
        self::assertSame('done', $r['batch_second']['status']);
        self::assertSame($r['news_ja'], $r['ja'][0]['channel_id']);
        self::assertSame(['新品发布→en', '新品发布→ja'], $r['calls'], '每种语言只调一次模型');
        self::assertSame(2, $r['calls_after_done']);
        self::assertSame(['en' => 1, 'ja' => 1], $r['rows_after_done'], '每项只写一次');
        self::assertContains('blocked:新闻', $r['events'], '任务日志写明等的是哪个栏目');
        self::assertSame(['machine', 'machine'], array_column($r['links'], 'state'), '译文来历照常记录，之后可审阅、可判断过期');
    }

    public function testPagesCarryTheirBodyRowAndMapTheParentChannel(): void
    {
        $r = $this->probe('page');
        self::assertSame(['applied' => 1, 'blocked' => 1], $r['first']);
        self::assertSame(1, $r['calls_first']);
        self::assertSame(['applied' => 2], $r['second']);
        self::assertSame(['联系我们→en', '公司历史→en'], $r['calls']);
        self::assertSame('page', $r['batch']['content_type']);
        [$top, $child] = $r['pages_en'];
        self::assertSame(['[en] 联系我们', 0, 'page', 0], [$top['name'], $top['parent_id'], $top['type'], $top['status']]);
        self::assertSame($r['about_en'], $child['parent_id'], '子单页挂到上级栏目的英文版下');
        self::assertSame('[en] summary', $top['description'], '描述按栏目的描述列写');
        self::assertCount(2, $r['bodies_en'], '每个单页一行正文');
        self::assertSame([$top['id'], $child['id']], array_column($r['bodies_en'], 'channel_id'));
        self::assertSame('<p>[en] 联系我们页面正文</p>', $r['bodies_en'][0]['content'], '正文来自单页的正文行');
        self::assertSame([0, 0], array_column($r['bodies_en'], 'status'));
        self::assertSame(['machine', 'machine'], array_column($r['links'], 'state'));
    }

    public function testParentRemovedDuringGenerationKeepsTheResultAndRetryWritesWithoutTheModel(): void
    {
        $r = $this->probe('parent_removed_after_generation');
        self::assertSame(['blocked', true], [$r['items_blocked'][0]['status'], $r['items_blocked'][0]['has_result']]);
        self::assertSame([], $r['en_while_blocked']);
        self::assertSame('generated', $r['items_after_retry'][0]['status'], '已有结果：重试直接回到待写库');
        self::assertSame('applied', $r['items_done'][0]['status']);
        self::assertSame($r['news_en2'], $r['en'][0]['channel_id']);
        self::assertSame(1, $r['calls'], '模型只调过一次');
    }

    public function testInterruptedWorkIsWrittenOnceAndNeverDuplicated(): void
    {
        $r = $this->probe('interrupted');
        self::assertSame('applied', $r['article_items'][0]['status']);
        self::assertSame([['Saved earlier']], array_map(static fn (array $row): array => [$row['title']], $r['article_en']), '接手的执行器写已存的结果，不调模型');
        self::assertSame(['generating' => 1], $r['page_while_leased'], '别的执行器领着时不动');
        self::assertSame('applied', $r['page_items'][0]['status']);
        self::assertSame(1, $r['page_en_rows']);
        self::assertSame(1, $r['page_en_bodies']);
        self::assertSame('exists', $r['page_again'][0]['status'], '同一单页再建一批：已有译文，不再建');
        self::assertSame(['售后服务→en'], $r['calls']);
    }

    public function testReviewedPublishedTranslationsStayLiveAndGetAProposal(): void
    {
        $r = $this->probe('reviewed_published');
        self::assertSame(1, $r['created'][0]['total'], '文章改了标题：算过期');
        self::assertSame(1, $r['created'][1]['total'], '单页只改了正文行：也算过期');
        self::assertSame('proposed', $r['article_items'][0]['status']);
        self::assertSame('proposed', $r['page_items'][0]['status']);
        self::assertTrue($r['article_unchanged'], '已审已发布的文章译文一个字都不动');
        self::assertTrue($r['page_unchanged'], '已审已发布的单页（栏目行与正文行）一个字都不动');
        self::assertSame(1, $r['article_status']);
        self::assertSame([1, 1], $r['page_status'], '仍在线上');
        self::assertSame([true, true], array_column($r['proposals'], 'has_proposal'), '新译文存为待审，由人逐字段采用');
        self::assertSame('[en] 年度报告（修订）', $r['proposals'][1]['proposal_title']);
    }

    /** 2.4.0 执行单第 07 项：产品分类批次走同一套保护与待审，只翻名称与描述 */
    public function testCategoryBatchesKeepProtectedTranslationsLiveAndOnlyOverwriteUntouchedDrafts(): void
    {
        $r = $this->probe('category');
        self::assertSame('category', $r['batch_type']);
        self::assertSame(4, $r['update']['total'], '原文改了名称与描述：四条英文都算过期');
        self::assertSame([0, 4], [$r['again']['total'], $r['again']['queued_elsewhere']], '同源同目标已在未完成批次里：不重复排队');
        self::assertSame(['edited' => 'proposed', 'reviewed' => 'proposed', 'live' => 'proposed', 'draft' => 'applied'], $r['update_items']);
        foreach (['edited', 'reviewed', 'live'] as $kind) {
            self::assertTrue($r['rows'][$kind]['unchanged'], $kind . '：分类行一个字都不动（名称、描述、启用状态）');
            self::assertSame(['[en] 分类-' . $kind . '（修订）', '[en] summary'], $r['rows'][$kind]['proposal'], $kind . '：新名称与新描述存为待审');
        }
        self::assertSame('Category edited by sales', $r['rows']['edited']['name'], '人改的名称保留');
        self::assertSame([1, 'reviewed'], [$r['rows']['reviewed']['status'], $r['rows']['reviewed']['state']], '已审的仍在线上、仍是已审');
        self::assertSame(1, $r['rows']['live']['status']);
        self::assertSame(['[en] 分类-draft（修订）', '[en] summary', 0, null], [$r['rows']['draft']['name'], $r['rows']['draft']['description'],
            $r['rows']['draft']['status'], $r['rows']['draft']['proposal']], '没人动过的机器草稿直接更新');
        self::assertSame(['applied', 'blocked'], array_column($r['missing_items'], 'status'));
        self::assertStringStartsWith('parent_missing:', $r['missing_items'][1]['error'], '日文缺上级分类：等着，不调模型');
        self::assertSame(['name' => '[en] 子分类', 'parent_is_en_live' => true, 'status' => 0], $r['child_en'], '英文子分类挂到英文上级，存草稿');
        self::assertSame(0, $r['child_ja_rows']);
        self::assertNotContains('子分类→ja', $r['calls']);
        self::assertSame(['分类-edited（修订）', '分类-reviewed（修订）', '分类-live（修订）', '分类-draft（修订）'], $r['item_titles'], '列表显示分类名称');
        self::assertFalse($r['in_transaction']);
    }

    public function testEachBatchTakesOnlyItsOwnKindAndKindsDoNotCollide(): void
    {
        $r = $this->probe('type_rules');
        self::assertSame([1, 2], [$r['article_batch']['total'], $r['article_batch']['not_source']], '文章批次不收案例、不收单页');
        self::assertSame([1, 2], [$r['page_batch']['total'], $r['page_batch']['not_source']], '单页批次不收列表栏目、不收文章');
        self::assertTrue($r['product_id_equals_article_id']);
        self::assertSame(0, $r['product_batch']['queued_elsewhere'], '同号的文章在排队，不挡产品');
        self::assertSame(['article', 'page', 'product'], $r['types']);
        self::assertSame('translation_batch_type', $r['bad_type']);
        self::assertSame([['文章一'], ['下载中心']], $r['item_titles'], '列表显示各自的标题列');
    }

    public function testPageUpdatesReadAndWriteTheBodyRowThePageEditorOpens(): void
    {
        $r = $this->probe('pinned_body');
        foreach (['machine' => '译文栏目下两行正文', 'source_rows' => '原文栏目下也有两行正文'] as $kind => $why) {
            $m = $r[$kind];
            self::assertSame(0, $m['outdated_before_edit'], $why . '：都没改，不算过期');
            self::assertSame(1, $m['outdated_after_edit'], $why . '：只改了编辑页打开的那一行原文，算过期');
            self::assertSame('applied', $m['item'], $why);
            self::assertTrue($m['editor_row_is_pinned'], $why . '：重新打开编辑页仍是置顶的那一行');
            self::assertSame('<p>[en] 新版正文</p>', $m['editor_body'], $why . '：新译文写进编辑页打开的那一行');
            self::assertTrue($m['secondary_unchanged'], $why . '：另一行正文一个字都不动');
            self::assertSame('<p>[en] 原文页面正文</p>', $m['secondary_body'], $why);
        }

        foreach (['published' => '编辑页那一行已发布', 'edited' => '编辑页那一行人改过'] as $kind => $why) {
            $p = $r[$kind];
            self::assertSame(1, $p['outdated_after_edit'], $why);
            self::assertSame('proposed', $p['item'], $why . '：新译文存为待审');
            self::assertTrue($p['pinned_unchanged'], $why . '：这一行不动');
            self::assertTrue($p['secondary_unchanged'], $why . '：另一行也不动');
            self::assertSame('<p>[en] 新版正文</p>', $p['proposal_content'], $why);
        }
    }

    public function testRepliesSavedBeforeTheParentWentMissingAreReplayedAfterRetry(): void
    {
        $r = $this->probe('blocked_keeps_replies');
        self::assertSame(['status' => 'pending', 'saved' => 1, 'sends' => ['part1' => 1, 'part2' => 1]], $r['after_failure'], '第二次请求中断：第一次的回复存着');
        self::assertSame(['status' => 'blocked', 'saved' => 1, 'sends' => ['part1' => 1, 'part2' => 1], 'requests' => 2], $r['blocked'],
            '进入等上级栏目：不发请求，存下的回复留着');
        self::assertSame(1, $r['retried']);
        self::assertSame(1, $r['saved_after_retry'], '点重试也不丢存下的回复');
        self::assertSame('applied', $r['done']['status']);
        self::assertSame(['part1' => 1, 'part2' => 2], $r['done']['sends'], '第一次请求只发过一次，只补发了第二次');
        self::assertSame(3, $r['done']['batch']['requests'], '整批一共发出 3 次请求');
        self::assertSame([['title' => '[en] 产品手册', 'channel_id' => $r['news_en2']]], $r['en'], '只写了一份译文，挂在补回的栏目下');
    }

    public function testPauseResumeAndCancelWorkTheSameForArticles(): void
    {
        $r = $this->probe('pause_resume');
        self::assertSame(['pending' => 3], $r['while_paused']);
        self::assertSame(0, $r['calls_paused']);
        self::assertSame(['applied' => 3], $r['after_resume']);
        self::assertSame(['done', 3, 3], [$r['batch']['status'], $r['batch']['calls'], $r['batch']['requests']]);
        self::assertSame('blocked', $r['blocked_items'][0]['status']);
        self::assertSame(0, $r['blocked_batch']['requests']);
        self::assertSame('cancelled', $r['after_cancel'][0]['status'], '取消也关掉等上级栏目的项');
    }
}
