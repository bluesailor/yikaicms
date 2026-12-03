<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 2.3.3 回归：免费站点打开引用「已收编为全局类」样式预设的页面时，编辑器自动把预设改挂类；
 * 首次画布预览与保存都把这一步当成改动受保护字段，画布里出现 blox_protected_fields_changed 的原始 JSON。
 * 自动转换必须放行，真正改动受保护样式仍要拒绝。
 */
final class BloxProtectedFieldsPresetConversionTest extends TestCase
{
    private const MAP = ['s_card' => 'gc_aaaaaaaaaaaa', 's_alt' => 'gc_bbbbbbbbbbbb'];
    private const SNAPSHOT = ['color' => '#1f2937', 'background' => '#fef3c7'];

    public static function setUpBeforeClass(): void
    {
        require_once ROOT_PATH . '/includes/builder/bootstrap.php';
        require_once ROOT_PATH . '/includes/builder/BloxProtectedFields.php';
    }

    /** @param array<string,mixed> $card @param array<string,mixed> $heading */
    private static function sections(array $card, array $heading = []): array
    {
        return [[
            'id' => 's1', 'settings' => [], 'columns' => [['id' => 'c1', 'elements' => [
                ['id' => 'e1', 'type' => 'heading', 'data' => ['text' => 'About'] + $heading],
                ['id' => 'e2', 'type' => 'text', 'data' => ['html' => '<p>Body</p>'] + $card],
            ]]],
        ]];
    }

    private static function validate(array $submitted, array $trusted): string
    {
        try {
            BloxProtectedFields::forValidation($submitted, $trusted, ['style_presets'], BloxPresetClasses::migrateSections($trusted, self::MAP));
            return 'allowed';
        } catch (RuntimeException $error) {
            self::assertStringContainsString('blox_protected_fields_changed', $error->getMessage());
            return 'protected';
        }
    }

    public function testTheEditorsAutomaticConversionIsAcceptedAsPreserving(): void
    {
        $trusted = self::sections(['_global_style' => 's_card', '_global_style_snapshot' => self::SNAPSHOT]);
        $converted = BloxPresetClasses::migrateSections($trusted, self::MAP);
        self::assertSame(['gc_aaaaaaaaaaaa'], $converted[0]['columns'][0]['elements'][1]['data']['_classes']);

        self::assertSame('allowed', self::validate($converted, $trusted), '打开编辑器后的首次预览 / 保存');
        self::assertSame('allowed', self::validate($trusted, $trusted), '原样提交仍放行');

        // 不传转换基线时保持原有严格比对（其他调用方行为不变）
        $this->expectException(RuntimeException::class);
        BloxProtectedFields::forValidation($converted, $trusted, ['style_presets']);
    }

    public function testGenuineProtectedStyleChangesAreStillRejected(): void
    {
        $trusted = self::sections(['_global_style' => 's_card', '_global_style_snapshot' => self::SNAPSHOT]);
        $cases = [
            'switch to an unconverted preset' => self::sections(['_global_style' => 's_plain', '_global_style_snapshot' => self::SNAPSHOT]),
            'switch to another converted preset' => self::sections(['_global_style' => 's_alt', '_global_style_snapshot' => self::SNAPSHOT]),
            'conversion preserves the replacement class' => self::sections([]),
            'edit the snapshot' => self::sections(['_global_style' => 's_card', '_global_style_snapshot' => ['background' => '#000000'] + self::SNAPSHOT]),
            'add a preset to another element' => self::sections(['_global_style' => 's_card', '_global_style_snapshot' => self::SNAPSHOT], ['_global_style' => 's_card']),
            'add a preset next to the conversion' => BloxPresetClasses::migrateSections(self::sections(['_global_style' => 's_card'], ['_global_style' => 's_plain']), self::MAP),
        ];
        foreach ($cases as $label => $submitted) {
            self::assertSame('protected', self::validate($submitted, $trusted), $label);
        }
    }

    public function testRealPreviewAndSaveEntryPointsAcceptTheConversionOnAFreeSite(): void
    {
        $lines = [];
        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT_PATH . '/tests/fixtures/blox-preset-conversion-probe.php') . ' 2>&1',
            $lines,
            $exit
        );
        self::assertSame(0, $exit, implode("\n", $lines));
        $result = json_decode((string) end($lines), true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($result['policy_denies_style_presets']);
        self::assertSame(['s_card' => 'gc_aaaaaaaaaaaa', 's_alt' => 'gc_bbbbbbbbbbbb'], $result['preset_map']);
        self::assertTrue($result['baseline_has_preset']);
        self::assertSame('saved', $result['preview_converted_on_open']);
        self::assertSame('saved', $result['preview_stored_draft']);
        foreach (['switch_to_unconverted_preset', 'switch_to_other_converted_preset', 'edit_preset_snapshot', 'add_preset_to_another_element'] as $change) {
            self::assertSame('protected', $result['preview_' . $change], $change);
            self::assertSame('protected', $result['save_' . $change], $change);
        }
        self::assertTrue($result['draft_unchanged_after_rejections']);
        self::assertSame('saved', $result['save_converted_text_edit']);
        self::assertTrue($result['saved_text']);
        self::assertSame(['html' => '<p>新草稿</p>', '_classes' => ['gc_aaaaaaaaaaaa']], $result['saved_card']);
        foreach (['legacy_preview', 'legacy_save', 'legacy_publish'] as $action) {
            self::assertSame('saved', $result[$action], $action);
        }
        self::assertSame('protected', $result['legacy_duplicate_submission']);
        self::assertSame('protected', $result['legacy_protected_duplicate']);
        self::assertTrue($result['legacy_draft_kept_edit']);
        self::assertTrue($result['legacy_saved_before_publish']);
        self::assertTrue($result['legacy_published_html']);
        // Copied section with a protected preset on the copy and repeated IDs two container levels deep.
        self::assertSame(
            ['s1', 'c1', 'e1', 'e2', 'k1', 'k2', 'k3', 's1_2', 'c1_2', 'e1_2', 'e2_2', 'k1_2', 'k2_2', 'k3_2'],
            $result['copied_ids']
        );
        self::assertSame('saved', $result['copied_preview']);
        self::assertSame('protected', $result['copied_protected_change']);
        self::assertSame('saved', $result['copied_save']);
        self::assertTrue($result['copied_saved_edit']);
        self::assertTrue($result['copied_saved_class']);
        self::assertTrue($result['published_unchanged']);
    }
}
