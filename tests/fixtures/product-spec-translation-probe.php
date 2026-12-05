<?php
/**
 * 按参数定义的规格翻译规则（2.4.0，路线图 §4.5 第 3 项）的行为探针：独立进程、完整表结构（SQLite）、按词典回答的假服务商。
 * 真正走 translateContentFields（与线上同一套拆分、批次、校验），只把服务商换成词典；每个场景重建数据，打印 JSON，
 * 由 tests/Unit/ProductSpecTranslationTest 断言。
 *
 * 参数（中文原文 → 英文、日文）：
 *   model_no  文本  原样保留   YKS-011.25.500           tolerance  文本  原样保留  ±0.05 mm
 *   outer_dia 数值  只翻名称   500 mm（共用）            rated_load 范围  只翻名称  120–180 kN（共用，英文名称已由人填好）
 *   torque    文本  翻译值     最大 35 kN·m（静态）       material   文本  翻译值    42CrMo 合金钢
 *   note      文本  未设置     出厂前逐件检测             old_grade  文本  原样保留，但已停用
 * 假服务商把英文的扭矩译成「Max. 35 kNm (static)」（kN·m → kNm），把旧规格「螺栓连接 M20×1.5」译成「Bolted M20x1.5」（× → x）。
 *
 * 用法：php product-spec-translation-probe.php <场景名>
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
require ROOT_PATH . '/includes/i18n/LanguageRegistry.php';
require ROOT_PATH . '/includes/TranslationBatches.php';
db()->getPdo()->exec((string) file_get_contents(ROOT_PATH . '/install/sql/sqlite.sql'));
foreach (['settings', 'channels', 'contents', 'products', 'content_revisions'] as $table) db()->execute('DELETE FROM ' . DB_PREFIX . $table);

function config(string $key, mixed $default = ''): mixed { return $key === 'site_lang' ? 'zh-CN' : $default; }
function findTranslatedChannelId(int $channelId, string $lang): int { return 0; }
function resolveExtFieldOwner(string $type): string { return ''; }
function adminLog(string $module, string $action, string $detail = ''): void {}
function recordContentRevision(string $type, int $targetId, string $lang, array $targets, string $summary): void {}
final class ExtFields
{
    public static function copyValues(string $owner, int $from, int $to): void {}
    /** @return list<array<string,mixed>> */
    public static function fields(string $owner, bool $onlyEnabled = true): array { return []; }
}

$now = 1800000000;
// ── 参数定义与一款回转支承 ──
$def = static fn (string $code, string $type, string $rule, array $labels, string $unit = '', int $status = 1): int => ProductSpecDefs::create([
    'code' => $code, 'value_type' => $type, 'unit' => $unit, 'labels' => $labels, 'translate_rule' => $rule, 'status' => $status,
]);
$def('model_no', 'text', 'keep', ['zh-CN' => '型号']);
$def('tolerance', 'text', 'keep', ['zh-CN' => '公差']);
$def('outer_dia', 'number', 'label', ['zh-CN' => '外径'], 'mm');
$def('rated_load', 'range', 'label', ['zh-CN' => '额定载荷', 'en' => 'Rated load'], 'kN');
$def('torque', 'text', 'value', ['zh-CN' => '扭矩']);
$def('material', 'text', 'value', ['zh-CN' => '材质']);
$def('note', 'text', '', ['zh-CN' => '检验']);
$oldGrade = $def('old_grade', 'text', 'keep', ['zh-CN' => '旧等级']);   // 填好值后停用（见 $values）
$def('teeth', 'number', 'label', ['zh-CN' => '齿数']);
$def('mounting', 'text', 'value', ['zh-CN' => '安装方式']);

$legacySpecs = json_encode([
    ['name' => '型号', 'value' => '011.25.500'],
    ['name' => '齿数', 'value' => 'Z=96'],
    ['name' => '安装方式', 'value' => '螺栓连接 M20×1.5'],
    ['name' => '工作温度', 'value' => '-20 ~ 70 ℃'],
    ['name' => '润滑', 'value' => '锂基润滑脂'],
], JSON_UNESCAPED_UNICODE);
$product = static function (string $title, string $specs = '', int $status = 1) use ($now): int {
    return (int) productModel()->create(['title' => $title, 'summary' => '摘要', 'content' => '<p>正文</p>', 'specs' => $specs,
        'slug' => 'p-' . bin2hex(random_bytes(3)), 'lang' => 'zh-CN', 'translation_group_id' => 0, 'status' => $status, 'created_at' => $now, 'updated_at' => $now]);
};
$values = static function (int $id, array $posted) use ($oldGrade): void {
    db()->execute('UPDATE yikai_products SET translation_group_id = id WHERE id = ?', [$id]);
    ProductSpecDefs::setStatus($oldGrade, true);
    $entries = ProductSpecValues::mergeInput([], $posted, array_fill_keys(array_keys($posted), '1'), 'zh-CN');
    ProductSpecValues::replace($id, 'zh-CN', ProductSpecValues::validate($entries, [], 'zh-CN'));
    ProductSpecDefs::setStatus($oldGrade, false);
};
$fullValues = ['model_no' => 'YKS-011.25.500', 'tolerance' => '±0.05 mm', 'outer_dia' => '500', 'rated_load' => ['min' => '120', 'max' => '180'],
    'torque' => '最大 35 kN·m（静态）', 'material' => '42CrMo 合金钢', 'note' => '出厂前逐件检测', 'old_grade' => 'A 级'];

// ── 按词典回答的服务商：记下每次送出的原文 ──
$dict = [
    'en' => ['回转支承' => 'Slewing bearing', '摘要' => 'Summary', '正文' => 'Body', '外径' => 'Outer diameter', '扭矩' => 'Torque',
        '最大 35 kN·m（静态）' => 'Max. 35 kNm (static)', '材质' => 'Material', '42CrMo 合金钢' => '42CrMo alloy steel',
        '齿数' => 'Number of teeth', '安装方式' => 'Mounting', '螺栓连接 M20×1.5' => 'Bolted M20x1.5', '工作温度' => 'Operating temperature',
        '润滑' => 'Lubrication', '锂基润滑脂' => 'Lithium grease', '-20 ~ 70 ℃' => '-20 ~ 70 ℃', '42CrMo 调质钢' => '42CrMo quenched and tempered steel', '回转支承 V2' => 'Slewing bearing V2'],
    'ja' => ['回转支承' => '旋回ベアリング', '摘要' => '概要', '正文' => '本文', '外径' => '外径', '额定载荷' => '定格荷重', '扭矩' => 'トルク',
        '最大 35 kN·m（静态）' => '最大 35 kN·m（静的）', '材质' => '材質', '42CrMo 合金钢' => '42CrMo 合金鋼', '齿数' => '歯数',
        '安装方式' => '取付方式', '螺栓连接 M20×1.5' => 'ボルト締結 M20×1.5', '工作温度' => '使用温度', '润滑' => '潤滑', '锂基润滑脂' => 'リチウムグリース', '-20 ~ 70 ℃' => '-20 ~ 70 ℃',
        '42CrMo 调质钢' => '42CrMo 調質鋼', '回转支承 V2' => '旋回ベアリング V2'],
];
$sent = [];
$chat = static function (string $lang) use ($dict, &$sent): Closure {
    return static function (string $prompt) use ($lang, $dict, &$sent): array {
        $input = json_decode(explode('Input: ', $prompt, 2)[1] ?? '', true);
        if (!is_array($input)) return ['success' => false, 'error' => 'unexpected prompt'];
        $out = [];
        foreach ($input as $key => $text) {
            $sent[$lang][] = $text;
            $out[$key] = $dict[$lang][$text] ?? ($lang . ':' . crc32((string) $text));
        }
        return ['success' => true, 'content' => json_encode($out, JSON_UNESCAPED_UNICODE)];
    };
};
$generator = static fn (array $source, string $lang): array => translateContentFields($source, $lang, $chat($lang));
$sources = [];
$batches = new TranslationBatches(db(), static function (array $source, string $lang) use ($generator, &$sources): array {
    $sources[$lang][] = array_intersect_key($source, ['product_spec_texts' => 1, 'product_spec_rules' => 1]);
    return $generator($source, $lang);
});
$batch = static function (array $ids, array $langs) use ($batches, $now): array {
    $created = $batches->create(1, $ids, $langs, 'zh-CN', $now);
    $batches->step($created['batch_id'], 60, static fn (): int => $now);
    return $batches->items($created['batch_id']);
};
$target = static fn (int $src, string $lang): int => (int) db()->fetchColumn('SELECT id FROM yikai_products WHERE translation_group_id = ? AND lang = ?', [$src, $lang]);
/** 目标语言的结构化文本值：代码 => 值 */
$texts = static function (int $key, string $lang): array {
    $out = [];
    foreach (db()->fetchAll('SELECT d.code, v.value_text FROM yikai_product_spec_values v JOIN yikai_product_spec_defs d ON d.id = v.def_id WHERE v.product_key = ? AND v.lang = ? ORDER BY d.code', [$key, $lang]) as $row) {
        $out[$row['code']] = $row['value_text'];
    }
    return $out;
};
$labels = static function (): array {
    ProductSpecDefs::forget();
    return array_map(static fn (array $d): array => $d['labels'], ProductSpecDefs::byCode());
};
$shared = static fn (int $key): array => array_values(array_filter(ProductSpecValues::forProduct($key, 'zh-CN'), static fn (array $e): bool => $e['lang'] === ''));
$states = new TranslationState(db());
$proposal = static fn (int $id): ?array => json_decode((string) ($states->link('products', $id)['proposal_json'] ?? ''), true);
$rev = static fn (int $id): string => TranslationState::proposalRevision($states->link('products', $id));
$ctx = static fn (int $id): array => ['table' => 'products', 'model' => productModel(), 'target_id' => $id, 'title_key' => 'title', 'summary_key' => 'summary', 'has_page' => false];
$writer = new TranslationWrite(db());
/** 与 admin/includes/translate_action.php 同样的单条翻译：读、补规格项、生成、写库（受保护时转待审） */
$single = static function (int $srcId, string $lang) use ($writer, $generator): array {
    $src = productModel()->find($srcId);
    $groupId = (int) ($src['translation_group_id'] ?: $src['id']);
    $existing = db()->fetchColumn('SELECT id FROM yikai_products WHERE translation_group_id = ? AND lang = ?', [$groupId, $lang]);
    $targetRow = $existing !== false ? productModel()->find((int) $existing) : null;
    $read = ['table' => 'products', 'model' => productModel(), 'lang' => $lang, 'group_id' => $groupId, 'src' => ['translation_group_id' => $groupId] + $src,
        'src_page' => null, 'target' => $targetRow, 'target_page' => null, 'title_key' => 'title', 'summary_key' => 'summary', 'body_field' => 'content'];
    $source = ProductSpecTranslation::augment(TranslationWrite::source($src, 'title', 'summary', $src, 'content'), ['translation_group_id' => $groupId] + $src, $lang);
    $translated = $generator($source, $lang);
    $newData = $targetRow === null ? TranslationWrite::newRow('products', $src, $translated, $lang, $groupId, 'title', 'summary', 'content') : [];
    $written = $writer->apply($read, $translated, $newData);
    if ($written['conflict'] === 'target_protected') $written = ['mode' => 'proposed'] + $writer->propose($read, $translated);
    return $written;
};
$out = [];

switch ((string) ($argv[1] ?? '')) {
    case 'batch_new':
        // 批量翻译：新建英文、日文译文（草稿）
        $a = $product('回转支承', $legacySpecs);
        $values($a, $fullValues);
        metaModel()->set('product', $a, ProductSpecValues::LEGACY_MAP_META, json_encode(['型号' => 'model_no', '齿数' => 'teeth', '安装方式' => 'mounting'], JSON_UNESCAPED_UNICODE));
        $shared0 = $shared($a);
        $out['items'] = array_map(static fn (array $i): array => ['lang' => $i['lang'], 'status' => $i['status'], 'error' => $i['error']], $batch([$a], ['en', 'ja']));
        $out['sources'] = $sources;
        $out['sent'] = $sent;
        foreach (['en', 'ja'] as $lang) {
            $t = $target($a, $lang);
            $row = productModel()->find($t);
            $out[$lang] = ['texts' => $texts($a, $lang), 'specs' => json_decode((string) $row['specs'], true), 'status' => (int) $row['status'],
                'link_state' => $states->link('products', $t)['state'] ?? null, 'proposal' => $proposal($t)];
        }
        $out['labels'] = $labels();
        $out['shared_unchanged'] = $shared($a) === $shared0;
        $out['source_texts'] = $texts($a, 'zh-CN');

        // 审阅：英文扭矩（数字符号单位变了）与旧规格待审。期间有人填了英文扭矩 → 整笔不写
        $en = $target($a, 'en');
        db()->execute("INSERT INTO yikai_product_spec_values (product_key, def_id, lang, value_key, value_text, sort_order, updated_at)
            SELECT ?, id, 'en', '', 'Max. 35 kN·m (static, typed)', 0, 0 FROM yikai_product_spec_defs WHERE code = 'torque'", [$a]);
        $out['accept_after_human_edit'] = $writer->accept($ctx($en), ['spec_text:torque'], 7, $rev($en));
        $out['torque_after_refused'] = $texts($a, 'en')['torque'] ?? null;
        db()->execute("DELETE FROM yikai_product_spec_values WHERE product_key = ? AND lang = 'en' AND def_id = (SELECT id FROM yikai_product_spec_defs WHERE code = 'torque')", [$a]);
        $out['accept_unknown_only'] = $writer->accept($ctx($en), ['spec_text:nope'], 7, $rev($en));
        $out['accept'] = $writer->accept($ctx($en), ['spec_text:torque'], 7, $rev($en));
        $out['after_accept'] = ['texts' => $texts($a, 'en'), 'specs' => json_decode((string) productModel()->find($en)['specs'], true),
            'link' => array_intersect_key($states->link('products', $en) ?? [], ['state' => 1, 'proposal_json' => 1])];
        $out['revisions'] = (int) db()->fetchColumn("SELECT COUNT(*) FROM yikai_content_revisions WHERE target_type = 'product_edit' AND target_id = ?", [$en]);
        break;

    case 'unset_rules':
        // 没有设规则的定义（与 2.3.4 相同）：不送结构化参数、不写目标语言的值或名称；旧规格照旧翻译
        foreach (ProductSpecDefs::all() as $d) db()->execute("UPDATE yikai_product_spec_defs SET translate_rule = '' WHERE id = ?", [$d['id']]);
        ProductSpecDefs::forget();
        $a = $product('回转支承', $legacySpecs);
        $values($a, $fullValues);
        metaModel()->set('product', $a, ProductSpecValues::LEGACY_MAP_META, json_encode(['型号' => 'model_no', '安装方式' => 'mounting'], JSON_UNESCAPED_UNICODE));
        $before = $labels();
        $out['items'] = array_map(static fn (array $i): string => (string) $i['status'], $batch([$a], ['en']));
        $out['sources'] = $sources;
        $out['sent'] = $sent['en'] ?? [];
        $en = $target($a, 'en');
        $out['texts'] = $texts($a, 'en');
        $out['labels_unchanged'] = $labels() === $before;
        $out['specs'] = json_decode((string) productModel()->find($en)['specs'], true);
        $out['proposal'] = $proposal($en);
        break;

    case 'protected':
        // 已发布、人改过名称与值的日文译文：重译只存待审，线上一个字不动；逐项采用
        $a = $product('回转支承', $legacySpecs);
        $values($a, $fullValues);
        $single($a, 'ja');
        $ja = $target($a, 'ja');
        db()->execute('UPDATE yikai_products SET status = 1 WHERE id = ?', [$ja]);
        db()->execute("UPDATE yikai_product_spec_values SET value_text = '42CrMo 合金鋼（人による訳）' WHERE product_key = ? AND lang = 'ja'
            AND def_id = (SELECT id FROM yikai_product_spec_defs WHERE code = 'material')", [$a]);
        // 线上日文页还没有扭矩：补上这个值也会改变线上页面，同样要等人采用
        db()->execute("DELETE FROM yikai_product_spec_values WHERE product_key = ? AND lang = 'ja' AND def_id = (SELECT id FROM yikai_product_spec_defs WHERE code = 'torque')", [$a]);
        $labelsJa = $labels();
        $out['ja_before'] = $texts($a, 'ja');
        // 原文改了材质，又改了标题
        db()->execute("UPDATE yikai_product_spec_values SET value_text = '42CrMo 调质钢' WHERE product_key = ? AND lang = 'zh-CN'
            AND def_id = (SELECT id FROM yikai_product_spec_defs WHERE code = 'material')", [$a]);
        db()->execute("UPDATE yikai_products SET title = '回转支承 V2' WHERE id = ?", [$a]);
        $out['retranslate'] = $single($a, 'ja');
        $out['ja_after_proposal'] = $texts($a, 'ja');
        $out['title_after_proposal'] = productModel()->find($ja)['title'];
        $out['labels_unchanged'] = $labels() === $labelsJa;
        $out['proposal_specs'] = array_map(static fn (array $i): array => array_intersect_key($i, ['field' => 1, 'value' => 1, 'before' => 1]),
            $proposal($ja)['product_specs'] ?? []);
        $out['review_rows'] = ProductSpecTranslation::reviewRows($proposal($ja) ?? [], 'ja', $a, 'zh-CN');
        $out['accept'] = $writer->accept($ctx($ja), ['spec_text:material'], 7, $rev($ja));
        $out['ja_after_accept'] = $texts($a, 'ja');
        $out['title_after_accept'] = productModel()->find($ja)['title'];
        $out['status_after_accept'] = (int) productModel()->find($ja)['status'];
        break;

    case 'source_changed':
        // 生成之后、写库之前原文的文本值被改：整笔不写
        $a = $product('回转支承');
        $values($a, $fullValues);
        $src = productModel()->find($a);
        $source = ProductSpecTranslation::augment(TranslationWrite::source($src, 'title', 'summary', $src, 'content'), $src, 'en');
        $translated = $generator($source, 'en');
        db()->execute("UPDATE yikai_product_spec_values SET value_text = '42CrMo 调质钢' WHERE product_key = ? AND lang = 'zh-CN'
            AND def_id = (SELECT id FROM yikai_product_spec_defs WHERE code = 'material')", [$a]);
        $read = ['table' => 'products', 'model' => productModel(), 'lang' => 'en', 'group_id' => $a, 'src' => $src, 'src_page' => null,
            'target' => null, 'target_page' => null, 'title_key' => 'title', 'summary_key' => 'summary', 'body_field' => 'content'];
        $out['apply'] = $writer->apply($read, $translated, TranslationWrite::newRow('products', $src, $translated, 'en', $a, 'title', 'summary', 'content'));
        $out['en_rows'] = (int) db()->fetchColumn("SELECT COUNT(*) FROM yikai_products WHERE lang = 'en'");
        $out['en_texts'] = $texts($a, 'en');
        $out['labels_en'] = array_map(static fn (array $l): ?string => $l['en'] ?? null, $labels());
        break;

    default:
        fwrite(STDERR, "unknown scenario\n");
        exit(2);
}
$out['in_transaction'] = db()->getPdo()->inTransaction();
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
