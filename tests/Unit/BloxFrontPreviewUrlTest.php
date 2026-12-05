<?php

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use BloxAreaEditorTarget;
use PHPUnit\Framework\TestCase;

require_once ROOT_PATH . '/includes/builder/BloxAreaEditorTarget.php';

/** The editor's 前台预览 link must keep the language query and add one clean `preview` flag. */
final class BloxFrontPreviewUrlTest extends TestCase
{
    public function testPreviewFlagJoinsAnExistingQueryInsteadOfAddingASecondQuestionMark(): void
    {
        $url = BloxAreaEditorTarget::withPreviewFlag('/index.php?yk_route=home&lang=en');

        self::assertSame('/index.php?yk_route=home&lang=en&preview', $url);
        self::assertSame(1, substr_count($url, '?'));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('en', $query['lang'] ?? null);
        self::assertArrayHasKey('preview', $query);
    }

    public function testPreviewFlagStartsTheQueryOnPrettyAndDefaultHomepages(): void
    {
        self::assertSame('/?preview', BloxAreaEditorTarget::withPreviewFlag('/'));
        self::assertSame('/en/?preview', BloxAreaEditorTarget::withPreviewFlag('/en/'));
        self::assertSame('https://en.example.com/?preview', BloxAreaEditorTarget::withPreviewFlag('https://en.example.com/'));
    }

    public function testPreviewFlagIsNotDuplicatedAndStaysBeforeTheFragment(): void
    {
        self::assertSame('/en/?preview', BloxAreaEditorTarget::withPreviewFlag('/en/?preview'));
        self::assertSame('/index.php?lang=en&preview=1', BloxAreaEditorTarget::withPreviewFlag('/index.php?lang=en&preview=1'));
        self::assertSame('/index.php?lang=en&preview#top', BloxAreaEditorTarget::withPreviewFlag('/index.php?lang=en#top'));
        self::assertSame('/index.php?lang=en&preview', BloxAreaEditorTarget::withPreviewFlag('/index.php?lang=en&'));
        self::assertSame('/index.php?lang=en&previewer=1&preview', BloxAreaEditorTarget::withPreviewFlag('/index.php?lang=en&previewer=1'));
    }

    public function testHomeEditorPreviewLinkUsesTheSharedFlagHelper(): void
    {
        $header = (string) file_get_contents(ROOT_PATH . '/admin/blox_editor/partials/header.php');

        self::assertStringContainsString(
            "\$frontPreviewUrl = BloxAreaEditorTarget::withPreviewFlag(\$homeEditorLangQuery !== '' ? langUrl('/', \$homeEditorLanguage) : '/');",
            $header
        );
        self::assertStringNotContainsString(". '?preview'", $header);
    }
}
