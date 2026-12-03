<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 2.3.3 regression: older drafts can repeat node IDs. The editor and the server's trusted baseline must
 * rename them identically, otherwise preview, save and publish reject the draft as a protected change.
 * The browser side is checked against the same fixture in tests/js/blox-editor-runtime.test.js.
 */
final class BloxDuplicateNodeIdsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once ROOT_PATH . '/includes/builder/bootstrap.php';
    }

    /** @return array{sections:array<int,mixed>,expected:list<string>} */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(ROOT_PATH . '/tests/fixtures/blox-duplicate-node-ids.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<int,mixed> $sections @return list<string> */
    private static function ids(array $sections): array
    {
        $ids = [];
        array_walk_recursive($sections, static function (mixed $value, string|int $key) use (&$ids): void {
            if ($key === 'id') $ids[] = (string) $value;
        });
        return $ids;
    }

    public function testRepeatedIdsAreRenamedLikeTheEditorAtEveryDepth(): void
    {
        $fixture = self::fixture();
        $deduplicated = BloxDocumentPipeline::deduplicateNodeIds($fixture['sections']);

        self::assertSame($fixture['expected'], self::ids($deduplicated));
        self::assertSame($deduplicated, BloxDocumentPipeline::deduplicateNodeIds($deduplicated), 'idempotent');
        self::assertSame(7, $deduplicated[1]['columns'][0]['id'], 'first occurrence is left untouched');
        self::assertSame([], $deduplicated[0]['columns'][0]['elements'][1]['data']['children'][0]['data']['children'][0]['data']);
    }

    public function testDocumentsWithoutRepeatsAndNodesWithoutIdsAreLeftAlone(): void
    {
        $sections = [
            ['id' => 's1', 'columns' => [['id' => 'c1', 'elements' => [
                ['id' => 'e1', 'type' => 'text', 'data' => ['html' => '<p>x</p>']],
                ['type' => 'text', 'data' => []],
                ['id' => '', 'type' => 'text', 'data' => []],
            ]]]],
            'not a section',
        ];
        self::assertSame($sections, BloxDocumentPipeline::deduplicateNodeIds($sections));
    }
}
