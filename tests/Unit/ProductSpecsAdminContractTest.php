<?php
/**
 * 结构化参数的后台（2.3.3）：定义页与产品设置同一条权限规则（企业管理员 403），参数面板走草稿表单约定，
 * 新界面文案在 18 种语言包里齐全、内联脚本文案走 jsString()。运行时的 403 与界面流程另有浏览器验收。
 */

declare(strict_types=1);

namespace Yikai\Tests\Unit;

use Yikai\Tests\TestCase;

final class ProductSpecsAdminContractTest extends TestCase
{
    public function testDefinitionsPageUsesTheProductSettingsRuleBeforeAnyAction(): void
    {
        $page = $this->source('admin/product_specs.php');
        $settings = $this->source('admin/product_setting.php');
        self::assertStringContainsString("requirePermission('edit_product');\nif (isEnterpriseContentAdmin()) permissionDenied();", $settings);
        $guard = strpos($page, "requirePermission('edit_product');\nif (isEnterpriseContentAdmin()) {\n    http_response_code(403);\n    permissionDenied();\n}");
        self::assertIsInt($guard, 'same rule as product settings, with an explicit 403 for the full-page request');
        self::assertLessThan(strpos($page, "if (\$_SERVER['REQUEST_METHOD'] === 'POST')"), $guard, 'guard runs before the POST actions');
        self::assertLessThan($guard, strpos($page, 'checkLogin();'));
        foreach (["\$action === 'save'", "\$action === 'set_status'", "\$action === 'delete'"] as $action) {
            self::assertStringContainsString($action, $page);
        }
        self::assertStringNotContainsString('verifyCsrf', $page, 'CSRF is verified for every admin POST by checkLogin() in auth.php');
        self::assertStringContainsString('function checkLogin', $this->source('admin/includes/auth.php'));

        $inventory = json_decode($this->source('tests/fixtures/security-entry-inventory.json'), true);
        self::assertSame(['delete', 'save', 'set_status'], $inventory['entries']['admin/product_specs.php']['action_candidates']);
        self::assertStringContainsString('/admin/product_specs.php', $settings, 'linked from Product Settings');
        self::assertStringContainsString("\$productNavActiveRoute ?? basename(", $this->source('admin/includes/product_nav.php'));
        self::assertStringContainsString("'admin/product_specs.php'", $this->source('config/release-runtime.php'));
        self::assertStringContainsString("'admin/includes/product_spec_panel.php'", $this->source('config/release-runtime.php'));
    }

    public function testParameterPanelPostsTheDraftContractAndStaysOpenToEnterpriseEditors(): void
    {
        $panel = $this->source('admin/includes/product_spec_panel.php');
        $edit = $this->source('admin/product_edit.php');
        foreach (['name="__present_spec[', 'name="spec[', '][min]"', '][max]"', 'name="__present_spec_map" value="1"', 'name="spec_map" id="specMapInput"'] as $field) {
            self::assertStringContainsString($field, $panel);
        }
        self::assertStringNotContainsString('permissionDenied', $panel, 'value editing needs only edit_product (Enterprise included)');
        self::assertStringContainsString("<?php if (!isEnterpriseContentAdmin()): ?>", $panel, 'only the link to definition management is hidden for Enterprise');
        self::assertLessThan(strpos($edit, '<details class="group border rounded-lg"'), strpos($edit, 'renderProductSpecPanel($specPanel)'),
            'panel sits above the legacy specs editor');
        self::assertStringContainsString("var specPresets = <?php echo json_encode(\$specPresets", $edit, 'legacy presets untouched');
        self::assertStringContainsString('ProductEditDraft::save($id, $data', $edit, 'saved through the existing draft service');
        self::assertStringContainsString('error($e->display(getLang()));', $edit);
        self::assertSame(0, preg_match('/<script>(?:(?!<\/script>).)*<\?(?:php echo|=)\s*__\(/s', $panel . $this->source('admin/product_specs.php')),
            'inline script strings go through jsString()');
    }

    public function testEveryNewStringExistsInAllLanguagePacks(): void
    {
        $sources = $this->source('admin/product_specs.php') . $this->source('admin/includes/product_spec_panel.php')
            . $this->source('admin/product_setting.php') . $this->source('includes/ProductSpecs.php');
        preg_match_all("/'(pspec_[a-z_]+|spec_(?:def_[a-z_]+|unknown_definition|option_unknown|bool_invalid|number_invalid|unit_mismatch|range_invalid|text_invalid|text_too_long|value_duplicate|legacy_name_invalid))'/", $sources, $m);
        $keys = array_values(array_unique($m[1]));
        self::assertGreaterThan(80, count($keys));
        $files = glob(ROOT_PATH . '/lang/*.php') ?: [];
        $packs = array_filter($files, static fn (string $f): bool => !str_starts_with(basename($f), 'dict-'));
        self::assertCount(18, $packs);
        foreach ($packs as $file) {
            $pack = require $file;
            $missing = array_values(array_filter($keys, static fn (string $key): bool => !isset($pack[$key]) || trim((string) $pack[$key]) === ''));
            self::assertSame([], $missing, basename($file) . ' is missing structured-parameter strings');
            foreach (['pspec_usage_n' => '%d', 'pspec_shared' => '%d', 'pspec_lang_only' => '%s', 'pspec_mapped_to' => '%s', 'pspec_code_locked' => '%d'] as $key => $placeholder) {
                self::assertStringContainsString($placeholder, (string) $pack[$key], basename($file) . ' ' . $key);
            }
        }
    }

    private function source(string $path): string
    {
        $source = file_get_contents(ROOT_PATH . '/' . $path);
        self::assertIsString($source, $path);
        return $source;
    }
}
