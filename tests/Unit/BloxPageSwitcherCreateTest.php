<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Page Builder title names the page being edited (draft state lives in the
 * save status and the unpublished-changes badge), and the page switcher can
 * create a page in the language being edited without leaving the builder.
 */
final class BloxPageSwitcherCreateTest extends TestCase
{
    private static function source(string $path): string
    {
        return (string) file_get_contents(ROOT_PATH . '/' . $path);
    }

    public function testHomeTitleDoesNotClaimADraft(): void
    {
        $header = self::source('admin/blox_editor/partials/header.php');

        self::assertStringNotContainsString("__('blox_home_draft')", $header);
        self::assertStringContainsString("e(\$isHomeBlox ? __('blox_page_switch_home') : \$page['name'])", $header);
    }

    public function testSwitcherCreatesPagesThroughThePageManager(): void
    {
        $header = self::source('admin/blox_editor/partials/header.php');
        self::assertStringContainsString('x-show="pageSwitcherCreate.can"', $header);
        self::assertStringContainsString('@submit.prevent="createPageFromSwitcher(name)"', $header);

        $editor = self::source('admin/blox_editor.php');
        self::assertStringContainsString("\$bloxPageSwitcherCreate = ['can' => hasPermission('edit_page'), 'lang' => \$switchLanguage];", $editor);

        $methods = self::source('admin/blox_editor/partials/advanced-code-methods.php');
        $create = substr($methods, (int) strpos($methods, 'createPageFromSwitcher(name) {'), 1600);
        // Confirm unsaved work before creating, so cancelling never leaves an orphan page behind.
        self::assertLessThan(
            strpos($create, 'fetch('),
            strpos($create, 'this.hasUnsavedChanges() && !window.confirm(this.uiText.leaveUnsavedConfirm)')
        );
        self::assertStringContainsString('body.set("view_lang", String(this.pageSwitcherCreate.lang || ""));', $create);
        self::assertStringContainsString('"/admin/blox_editor.php?id=" + id', $create);
    }

    public function testPageManagerCreatesInTheViewedLanguage(): void
    {
        $page = self::source('admin/page.php');
        $create = substr($page, (int) strpos($page, "if (\$action === 'create') {"), 900);

        // Without lang the row falls back to the column default (zh-CN) and disappears
        // from the English/Japanese page list it was just created in.
        self::assertStringContainsString("'lang' => adminLangView()['view'],", $create);
        self::assertStringContainsString("formData.append('view_lang', <?php echo json_encode(\$_viewLang); ?>);", $page);
    }

    public function testANewPageStaysPrivateUntilItsFirstPublication(): void
    {
        $page = self::source('admin/page.php');
        $create = substr($page, (int) strpos($page, "if (\$action === 'create') {"), 1200);
        // 2.4.0: new pages are hidden (no nav entry, no public route) and marked as awaiting
        // their first publication; is_nav stays on so the page joins the menu once published.
        self::assertStringContainsString("'status' => 0,", $create);
        self::assertStringContainsString("'is_nav' => 1,", $create);
        self::assertStringContainsString('PagePublication::markNew((int) $id);', $create);
        self::assertStringNotContainsString("'status' => 1,", $create);

        // Enabling or disabling in the list is an explicit decision and ends the waiting state,
        // atomically with the status write and under the builder's row lock (2.4.x).
        $toggle = substr($page, (int) strpos($page, "if (\$action === 'toggle_status') {"), 900);
        self::assertStringContainsString('PagePublication::decide($id, static fn (): int => channelModel()->updateById($id, [\'status\' => $newStatus', $toggle);

        // The channel manager's status toggle and settings form are the same kind of decision;
        // nav and home toggles are not.
        $channel = self::source('admin/channel.php');
        $channelToggle = substr($channel, (int) strpos($channel, "if (\$action === 'toggle') {"), 1600);
        self::assertStringContainsString("if (\$field === 'status') {", $channelToggle);
        self::assertStringContainsString('PagePublication::decide($id,', $channelToggle);
        $channelSave = substr($channel, (int) strpos($channel, "if (\$action === 'save') {"), 12000);
        self::assertStringContainsString('$pageDecision = ', $channelSave);
        self::assertStringContainsString('PagePublication::decide($id, static fn (): int => channelModel()->updateById($id, $data));', $channelSave);

        // The builder's publish makes only a page still awaiting its first publication visible,
        // inside the same write lock that stores the published document.
        $document = self::source('includes/builder/PageBloxDocument.php');
        $publish = substr($document, (int) strpos($document, 'public static function saveAndPublish('), 4200);
        self::assertStringContainsString('PagePublication::publishFirstTime($pageId, $now);', $publish);
        self::assertLessThan(
            strpos($publish, 'BloxDocumentIndexes::update('),
            strpos($publish, 'PagePublication::publishFirstTime(')
        );
        $draft = substr($document, (int) strpos($document, 'public static function saveDraft('), 1600);
        self::assertStringNotContainsString('PagePublication', $draft, 'saving a draft never publishes the page');

        $publication = self::source('includes/PagePublication.php');
        self::assertStringContainsString('if (!self::awaitingFirstPublication($pageId)) {', $publication);
    }
}
