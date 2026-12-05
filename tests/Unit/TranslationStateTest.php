<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 译文来源追踪与保护（评审 T04）：原文改了才算过期、人改过或审过的译文不被整份覆盖、
 * 逐字段采用只写选中的字段且不改发布状态、批量更新只覆盖没人碰过的草稿。
 * 场景在独立进程里跑（完整表结构、假模型），见 tests/fixtures/translation-state-probe.php。
 */
final class TranslationStateTest extends TestCase
{
    /** @return array<string,mixed> */
    private function probe(string $scenario): array
    {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT_PATH . '/tests/fixtures/translation-state-probe.php') . ' ' . escapeshellarg($scenario);
        $lines = [];
        $exit = 0;
        exec($cmd . ' 2>&1', $lines, $exit);
        self::assertSame(0, $exit, "探针执行失败：\n" . implode("\n", $lines));
        $decoded = json_decode(implode("\n", $lines), true);
        self::assertIsArray($decoded, '探针输出不是 JSON：' . implode("\n", $lines));
        self::assertFalse($decoded['in_transaction'], '事务必须收尾');
        return $decoded;
    }

    public function testOnlyTranslatableSourceChangesMarkATranslationOutdated(): void
    {
        $r = $this->probe('track');
        self::assertSame('machine', $r['link']['state'], '机器译文写入时登记来源');
        self::assertSame(64, strlen((string) $r['link']['source_fp']));
        self::assertSame(['state' => 'current', 'outdated' => false, 'edited' => false, 'reviewed' => false, 'proposal' => false, 'protected' => false], $r['fresh']);
        self::assertFalse($r['non_text_edit']['outdated'], '改价格、排序、浏览数、空参数表的写法不算原文变更');
        self::assertTrue($r['title_edit']['outdated'], '改标题算原文变更');
        self::assertFalse($r['title_edit']['protected'], '过期本身不让机器译文受保护');
    }

    public function testEditedTranslationIsProposedNotOverwrittenAndFieldsAreAcceptedSelectively(): void
    {
        $r = $this->probe('protect_and_accept');
        self::assertTrue($r['before']['edited']);
        self::assertTrue($r['before']['protected']);
        self::assertSame('target_protected', $r['apply']['conflict'], '人改过的译文不整份覆盖');
        self::assertSame('<p>HUMAN</p>', $r['after_apply']['content']);
        self::assertSame('', $r['propose']['conflict']);
        self::assertTrue($r['with_proposal']['proposal']);
        self::assertSame('nothing_selected', $r['accept_none'], '未知字段名不算选择');

        self::assertSame('', $r['accept']);
        self::assertSame('[en] 液压泵 V2', $r['after_accept']['title'], '采用的字段写入');
        self::assertSame('<p>HUMAN</p>', $r['after_accept']['content'], '没勾选的字段保持人工内容');
        self::assertSame(1, (int) $r['after_accept']['status'], '采用不改发布状态');
        self::assertSame('reviewed', $r['link']['state']);
        self::assertSame(7, (int) $r['link']['reviewed_by']);
        self::assertNull($r['link']['proposal_json'], '采用后待审结果清掉');
        self::assertSame(['state' => 'current', 'outdated' => false, 'edited' => false, 'reviewed' => true, 'proposal' => false, 'protected' => true], $r['accepted_status']);
        self::assertSame('no_proposal', $r['accept_again']);
    }

    public function testProposalIsRefusedWhenTheTranslationChangedAfterItWasGenerated(): void
    {
        $r = $this->probe('accept_after_change');
        self::assertSame('target_changed', $r['accept']);
        self::assertSame('[en] 液压泵', $r['after']['title'], '一个字段都不写');
        self::assertSame('<p>HUMAN 2</p>', $r['after']['content']);
    }

    public function testUntrackedTranslationIsProtectedUntilMarkedReviewed(): void
    {
        $r = $this->probe('mark_reviewed');
        self::assertSame('untracked', $r['untracked']['state']);
        self::assertTrue($r['untracked']['protected'], '来历不明的译文按受保护处理');
        self::assertSame('target_protected', $r['untracked_apply']['conflict']);
        self::assertSame('current', $r['reviewed']['state']);
        self::assertTrue($r['reviewed']['reviewed']);
        self::assertTrue($r['reviewed_then_source_edit']['outdated'], '审过之后原文再改，照样提示过期');
        self::assertTrue($r['reviewed_then_source_edit']['reviewed']);
    }

    public function testBatchUpdateOverwritesOnlyUntouchedDraftsAndProposesTheRest(): void
    {
        $r = $this->probe('batch_update');
        self::assertSame(3, $r['created']['total'], '只收过期的已有译文');
        self::assertSame(2, $r['created']['not_outdated'], '没过期的、未追踪的都不排队');
        self::assertSame(['applied' => 1, 'proposed' => 2], $r['counts']);
        self::assertCount(3, $r['calls']);

        self::assertSame('[en] 泵A V2', $r['rows']['A']['title'], '机器写入、没人改过的草稿直接更新');
        self::assertSame('current', $r['rows']['A']['state']['state']);
        self::assertSame('[en] 泵B', $r['rows']['B']['title'], '已发布的不覆盖');
        self::assertSame(1, (int) $r['rows']['B']['status'], '也不改回草稿');
        self::assertTrue($r['rows']['B']['state']['proposal']);
        self::assertSame('<p>HUMAN</p>', $r['rows']['C']['content'], '人改过的不覆盖');
        self::assertTrue($r['rows']['C']['state']['proposal']);
        self::assertSame('[en] 泵D', $r['rows']['D']['title']);
        self::assertSame('[en] 泵E', $r['rows']['E']['title']);
        self::assertSame(1, $r['again']['total'], '已更新的不再排队，待审的仍过期可再排');
    }
    public function testRetranslatingALiveMachineTranslationOnlyProposes(): void
    {
        $r = $this->probe("retranslate_live");
        self::assertFalse($r["before"]["state"]["protected"], "前提：没人改过、没审过，按链接状态不受保护");
        self::assertSame("target_protected", $r["apply"]["conflict"], "已上线的译文不整份覆盖（评审 F01）");
        self::assertSame($r["before"]["title"], $r["after_apply"]["title"]);
        self::assertSame(1, (int) $r["after_apply"]["status"], "不改回草稿");
        self::assertSame("", $r["propose"]["conflict"]);
        self::assertSame(1, (int) $r["after_propose"]["status"]);
        self::assertSame($r["before"]["content"], $r["after_propose"]["content"]);
        self::assertSame("Retranslated", $r["proposal_title"]);
        self::assertSame([true, false, true, true], [$r["live"], $r["draft_live"], $r["scheduled_live"], $r["page_live"]]);
    }

    public function testRegeneratedCategoryNamesAndDescriptionsAreReviewedFieldByField(): void
    {
        $r = $this->probe('category_review');
        // 已启用的分类：重译不覆盖，前台一直是原译文
        self::assertSame('target_protected', $r['live_apply']['conflict'], '已启用的分类译文不整份覆盖');
        self::assertSame('', $r['live_propose']['conflict']);
        self::assertSame($r['live_before'], $r['live_after_propose'], '存为待审后名称、说明、启用状态都不变');
        self::assertSame(1, (int) $r['live_after_propose']['status']);
        self::assertSame(['title', 'summary', 'seo_title'], array_keys($r['live_diff']), '并排列出名称、说明（及 SEO）的现有值与新值');
        self::assertSame(['Machine name', 'Hydraulic pumps'], $r['live_diff']['title']);
        self::assertSame(['Machine description', 'Pumps for presses and lifts'], $r['live_diff']['summary']);
        // 只采用说明
        self::assertSame('', $r['live_accept']);
        self::assertSame(['name' => 'Machine name', 'description' => 'Pumps for presses and lifts', 'seo_title' => '', 'status' => 1],
            array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, $r['live_after_accept']), '只写勾选的说明；名称、SEO 不变，仍是启用');
        self::assertSame(['state' => 'reviewed', 'reviewed_by' => 7, 'proposal' => null], $r['live_link'], '采用后记为已审，待审结果清掉');

        // 人改过的分类
        self::assertSame('target_protected', $r['edited_apply']['conflict'], '人改过的分类译文不整份覆盖');
        self::assertSame(['title', 'summary', 'seo_title'], $r['edited_diff']);
        self::assertSame('proposal_changed', $r['edited_accept_stale'], '页面打开后又生成了一份：不采用没看过的那份');
        self::assertSame('proposal_changed', $r['edited_discard_stale']);
        self::assertSame('target_changed', $r['edited_accept_changed'], '生成待审之后译文又被改过：不采用');
        self::assertSame('', $r['edited_discard']);
        self::assertSame(['Gear pumps (by hand)', 'Changed after the proposal'], [$r['edited_after']['name'], $r['edited_after']['description']]);
        self::assertNull($r['edited_proposal_left']);

        // 没人碰过的草稿照旧直接写
        self::assertSame('', $r['draft_apply']['conflict']);
        self::assertSame(['Hydraulic pumps', 'Pumps for presses and lifts', 0], [$r['draft_after']['name'], $r['draft_after']['description'], (int) $r['draft_after']['status']]);

        self::assertSame([], $r['json_same'], '参数表「{}」与「[]」不算改动');
        self::assertSame(['title'], $r['skip'], '跳过的字段不列');
    }

    public function testTranslationIsRefusedUntilItsParentExistsInTheTargetLanguage(): void
    {
        $r = $this->probe('parent_missing');
        self::assertSame('公司新闻', $r['article_missing']['name'], '文章：目标语言没有所在栏目就不建，并说出缺哪个栏目');
        self::assertSame('translation_parent_missing', $r['article_new_row'], '写库层兜底：绝不静默沿用原语言的栏目');
        self::assertSame('新闻', $r['child_missing']['name'], '子栏目 / 单页：先翻译上级栏目');
        self::assertNull($r['top_missing'], '顶级栏目没有上级，不拦');
        self::assertNull($r['child_after_parent']);
        self::assertTrue($r['child_parent_mapped'], '上级换成目标语言的那一个');
        self::assertTrue($r['article_still_missing'], '只翻译了上级栏目还不够，文章要它自己所在的栏目');
        self::assertNull($r['article_after_channel']);
        self::assertTrue($r['article_channel_mapped']);
        self::assertNull($r['orphan_missing'], '原文指向的栏目已不存在：不拦');
        self::assertSame(0, $r['orphan_channel'], '译文不带失效的栏目编号');
        self::assertSame('泵', $r['category_missing']['name'], '子分类：先翻译上级分类');
        self::assertTrue($r['category_parent_mapped']);
        self::assertNull($r['product_missing'], '产品缺分类仍按 F02：放未分类并提示，不拦');
    }

    public function testNewProductTranslationUsesTheTargetLanguageCategory(): void
    {
        $r = $this->probe("category_map");
        self::assertSame($r["ids"]["de_child"], $r["de_category"], "按分类的翻译组换成目标语言的分类（评审 F02）");
        self::assertSame(0, $r["en_category"], "目标语言没有对应分类：放未分类，不沿用原语言分类");
        self::assertFalse($r["de_unmapped"]);
        self::assertTrue($r["en_unmapped"]);
        self::assertSame($r["ids"]["de_child"], $r["batch_de_category"], "批量翻译同一规则");
    }

    public function testReviewActionsFromAStalePageDoNotTouchANewerProposal(): void
    {
        $r = $this->probe("stale_review");
        self::assertTrue($r["revisions_differ"]);
        self::assertSame("proposal_changed", $r["accept_stale"], "旧页面不能采用用户没看过的新待审译文（评审 F04）");
        self::assertSame("[en] 液压泵", $r["after_accept_stale"]["title"]);
        self::assertSame("proposal_changed", $r["discard_stale"], "旧页面不能放弃新待审译文");
        self::assertSame("P2 title", $r["proposal_after_discard_stale"]);
        self::assertSame("proposal_changed", $r["accept_missing_rev"], "不带版本的请求一律拒绝");
        self::assertSame("", $r["accept_current"]);
        self::assertSame(["P2 title", 1], [$r["after_accept_current"]["title"], (int) $r["after_accept_current"]["status"]]);
        self::assertSame("review_stale", $r["review_after_source_edit"], "原文在页面打开后改过，不能直接标为已审");
        self::assertTrue($r["outdated_after_stale_review"], "被拒的标记不改状态");
        self::assertSame("", $r["review_current"]);
        self::assertTrue($r["state_after_review"]["reviewed"]);
        self::assertFalse($r["state_after_review"]["outdated"]);
        self::assertSame("", $r["discard_current"]);
        self::assertNull($r["proposal_after_discard"]);
    }
}
