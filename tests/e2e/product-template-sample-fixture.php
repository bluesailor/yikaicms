<?php
/**
 * 2.4.0 执行单第 02 项的样板：一套「全部语言」的产品详情模板，配三种语言的制造业产品。
 *
 * 数据是虚构的回转支承（型号、尺寸、载荷都是编的，不对应任何真实厂家），三个产品各有中、英、日三行：
 *   A 参数齐全；B 缺字段（没有副标题、摘要、图片，少几项参数，日文没有公差说明）；C 有一项参数的值是 0。
 * 模板的作用域是 detail_template.lang = ''（全部语言）、kind = all。固定文案分三种放法，方便对照：
 *   1. 母版按语言的默认值（「技术参数」标题、询价按钮）；
 *   2. 实例上按语言覆盖（「产品详情」标题）；
 *   3. 直接写死在模板里的文字（交货说明）——它在英文、日文页上仍是中文，是要记录的例外。
 *
 * 只在一次性测试站点上运行。用法：php tests/e2e/product-template-sample-fixture.php seed|state|draft|clear-draft|forms
 *   draft        第 04 项：给样板模板存一份未发布的草稿（顶部多一段带标记的文字，副标题换成型号），已发布版本不动
 *   clear-draft  草稿还原成已发布版本
 *   forms        表单提交（询盘）总行数，用来证明预览里不会提交真实询盘
 *   history-publish <标记> / history / history-reset   2.4.x 第 11 项：发布带标记的版本、读发布历史、还原样板
 *   review-draft <标记> / review-expire <链接编号> / product-status <产品编号> <0|1>   2.4.x 第 12 项：审阅链接
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('ROOT_PATH', dirname(__DIR__, 2));
if (!str_starts_with(basename(ROOT_PATH), 'yikai-e2e-') || !is_file(ROOT_PATH . '/storage/.smoke-state-backup/manifest.json')) {
    throw new RuntimeException('Disposable smoke site required');
}
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/models/autoload.php';
require ROOT_PATH . '/includes/builder/bootstrap.php';
require ROOT_PATH . '/includes/HtmlCache.php';
if (DB_DRIVER !== 'sqlite' || parse_url(SITE_URL, PHP_URL_HOST) !== '127.0.0.1') throw new RuntimeException('Local SQLite required');

const SAMPLE_LANGS = ['zh-CN', 'en', 'ja'];
const SAMPLE_TEMPLATE = 'S02 三语言产品详情样板';
const SAMPLE_HEADING_UUID = 'cmp_5a02000000000001';
const SAMPLE_BUTTON_UUID = 'cmp_5a02000000000002';
const SAMPLE_ANCHOR = 'sample-inquiry';
/** 写死在模板里、不随语言变化的那一句（例外 3） */
const SAMPLE_STATIC_NOTE = '交货期：标准型号 15 个工作日；可提供第三方检测报告。';

$stateFile = ROOT_PATH . '/storage/e2e-product-template-sample.json';
$state = is_file($stateFile) ? (array) json_decode((string) file_get_contents($stateFile), true) : [];
$action = (string) ($argv[1] ?? '');
$now = time();
$json = static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

/** 三种语言各一行、同一翻译组的产品分类。@return array<string,int> 语言 => id */
$categories = static function (array $names, string $slug, array $parents = []) use ($now): array {
    $ids = [];
    $group = 0;
    foreach (SAMPLE_LANGS as $lang) {
        $id = (int) productCategoryModel()->create([
            'parent_id' => (int) ($parents[$lang] ?? 0), 'name' => $names[$lang], 'slug' => $slug . ($lang === 'zh-CN' ? '' : '-' . strtolower($lang)),
            'lang' => $lang, 'translation_group_id' => $group, 'status' => 1, 'is_nav' => 1, 'sort_order' => 50, 'created_at' => $now,
        ]);
        if ($group === 0) {
            $group = $id;
            db()->execute('UPDATE ' . DB_PREFIX . 'product_categories SET translation_group_id = id WHERE id = ?', [$id]);
        }
        $ids[$lang] = $id;
    }
    return $ids;
};

/** 三种语言各一行、同一翻译组的产品。$rows[语言] 是该语言的列。@return array<string,int> */
$products = static function (string $slug, string $model, array $categoryIds, array $shared, array $rows) use ($now): array {
    $ids = [];
    $group = 0;
    foreach (SAMPLE_LANGS as $lang) {
        $id = (int) productModel()->create(array_merge([
            'lang' => $lang, 'translation_group_id' => $group, 'category_id' => $categoryIds[$lang], 'model' => $model,
            'slug' => $slug . ($lang === 'zh-CN' ? '' : '-' . strtolower($lang)), 'status' => 1, 'sort_order' => 90,
            'created_at' => $now, 'updated_at' => $now,
        ], $shared, $rows[$lang]));
        if ($group === 0) {
            $group = $id;
            db()->execute('UPDATE ' . DB_PREFIX . 'products SET translation_group_id = id WHERE id = ?', [$id]);
        }
        $ids[$lang] = $id;
    }
    return $ids;
};

/** 结构化参数：共用的值写一次，文本值按语言各写一次（replace 每次会重写共用值）。 */
$specValues = static function (int $productKey, array $shared, array $textByLang): void {
    $defs = ProductSpecDefs::byCode();
    foreach (SAMPLE_LANGS as $lang) {
        $entries = [];
        foreach ($shared as $code => $raw) array_push($entries, ...ProductSpecValues::parse($defs[$code], $raw, $lang));
        foreach ($textByLang as $code => $texts) {
            if (isset($texts[$lang])) array_push($entries, ...ProductSpecValues::parse($defs[$code], $texts[$lang], $lang));
        }
        ProductSpecValues::replace($productKey, $lang, ProductSpecValues::sort($entries));
    }
};

/** 样板自己的两个组件母版（按语言的默认值在这里）。 */
$componentPackage = static function (string $uuid, string $name, array $props, array $element) use ($json): string {
    return $json([
        'format' => 'yikaicms-blox-template', 'version' => 1, 'type' => 'component', 'name' => $name,
        'requires' => ['elements' => [$element['type']], 'plugins' => []],
        'component' => ['uuid' => $uuid, 'category' => 'content', 'description' => '第 02 项样板用'],
        'names' => ['zh-CN' => $name],
        'document' => ['schema' => 1, 'settings' => ['component' => ['props' => $props]],
            'sections' => [['id' => 's_cmp', 'type' => 'section', 'settings' => [],
                'columns' => [['id' => 'c_cmp', 'elements' => [$element]]]]]],
    ]);
};

switch ($action) {
    case 'seed':
        if ($state !== []) throw new RuntimeException('Sample already seeded on this site');

        // ── 分类：一个上级、两个下级，三种语言 ──
        $root = $categories(['zh-CN' => '回转支承', 'en' => 'Slewing Bearings', 'ja' => '旋回ベアリング'], 's02-slewing');
        $ball = $categories(['zh-CN' => '四点接触球式', 'en' => 'Four-Point Contact Ball', 'ja' => '4点接触玉軸受'], 's02-four-point', $root);
        $roller = $categories(['zh-CN' => '交叉滚子式', 'en' => 'Crossed Roller', 'ja' => 'クロスローラー'], 's02-crossed-roller', $root);

        // ── 参数定义 ──
        $defs = [
            ['code' => 'outer_diameter', 'value_type' => 'number', 'unit' => 'mm', 'group_code' => 'dimensions',
                'labels' => ['zh-CN' => '外径', 'en' => 'Outer diameter', 'ja' => '外径']],
            ['code' => 'inner_diameter', 'value_type' => 'number', 'unit' => 'mm', 'group_code' => 'dimensions',
                'labels' => ['zh-CN' => '内径', 'en' => 'Inner diameter', 'ja' => '内径']],
            ['code' => 'ring_height', 'value_type' => 'number', 'unit' => 'mm', 'group_code' => 'dimensions',
                'labels' => ['zh-CN' => '总高', 'en' => 'Overall height', 'ja' => '全高']],
            ['code' => 'gear_type', 'value_type' => 'option', 'group_code' => 'dimensions',
                'labels' => ['zh-CN' => '齿型', 'en' => 'Gear type', 'ja' => '歯車形式'],
                'options' => [
                    ['code' => 'external', 'labels' => ['zh-CN' => '外齿', 'en' => 'External gear', 'ja' => '外歯']],
                    ['code' => 'internal', 'labels' => ['zh-CN' => '内齿', 'en' => 'Internal gear', 'ja' => '内歯']],
                    ['code' => 'none', 'labels' => ['zh-CN' => '无齿', 'en' => 'Ungeared', 'ja' => '歯なし']],
                ]],
            ['code' => 'gear_module', 'value_type' => 'number', 'unit' => 'mm', 'group_code' => 'dimensions',
                'labels' => ['zh-CN' => '模数', 'en' => 'Module', 'ja' => 'モジュール']],
            ['code' => 'axial_load', 'value_type' => 'number', 'unit' => 'kN', 'group_code' => 'performance',
                'labels' => ['zh-CN' => '额定轴向静载荷', 'en' => 'Static axial load rating', 'ja' => '基本静アキシアル定格荷重']],
            ['code' => 'tilting_moment', 'value_type' => 'number', 'unit' => 'kN·m', 'group_code' => 'performance',
                'labels' => ['zh-CN' => '额定倾覆力矩', 'en' => 'Tilting moment rating', 'ja' => '定格転倒モーメント']],
            ['code' => 'axial_clearance', 'value_type' => 'number', 'unit' => 'mm', 'group_code' => 'performance',
                'labels' => ['zh-CN' => '轴向游隙', 'en' => 'Axial clearance', 'ja' => 'アキシアルすきま']],
            ['code' => 'working_temp', 'value_type' => 'range', 'unit' => '°C', 'group_code' => 'performance',
                'labels' => ['zh-CN' => '工作温度', 'en' => 'Operating temperature', 'ja' => '使用温度範囲']],
            ['code' => 'sealed', 'value_type' => 'bool', 'group_code' => 'performance',
                'labels' => ['zh-CN' => '双面密封', 'en' => 'Sealed on both sides', 'ja' => '両側シール']],
            ['code' => 'tolerance_note', 'value_type' => 'text', 'group_code' => 'dimensions',
                'labels' => ['zh-CN' => '安装孔公差', 'en' => 'Mounting hole tolerance', 'ja' => '取付穴公差']],
        ];
        foreach ($defs as $index => $def) ProductSpecDefs::create($def + ['sort_order' => ($index + 1) * 10, 'status' => 1]);
        ProductSpecDefs::forget();

        // ── 产品 A：参数齐全 ──
        $a = $products('s02-sb-0980', 'SB-011.25.0980', $ball, [
            'cover' => '/assets/images/demo/product-101-v2.webp',
            'images' => $json(['/assets/images/demo/product-102-v2.webp', '/assets/images/demo/product-103-v2.webp']),
        ], [
            'zh-CN' => ['title' => '四点接触球式回转支承 SB-011.25.0980', 'subtitle' => '外齿型，适用于中小型起重与回转平台',
                'summary' => '单排四点接触球结构，可同时承受轴向力、径向力和倾覆力矩。',
                'content' => '<h2>结构特点</h2><p>内外圈采用 42CrMo 调质钢，滚道表面感应淬火。外齿与小齿轮啮合驱动，适合中等转速的回转机构。</p><h3>典型应用</h3><ul><li>随车起重机</li><li>高空作业平台</li><li>焊接变位机</li></ul>',
                'specs' => $json([['name' => '包装', 'value' => '防锈油 + 木箱']])],
            'en' => ['title' => 'Four-Point Contact Ball Slewing Bearing SB-011.25.0980', 'subtitle' => 'External gear, for small and mid-size cranes and rotating platforms',
                'summary' => 'Single-row four-point contact ball design that carries axial load, radial load and tilting moment at the same time.',
                'content' => '<h2>Design</h2><p>Both rings are made of quenched and tempered 42CrMo steel with induction-hardened raceways. The external gear meshes with a drive pinion and suits slewing drives at moderate speed.</p><h3>Typical applications</h3><ul><li>Truck-mounted cranes</li><li>Aerial work platforms</li><li>Welding positioners</li></ul>',
                'specs' => $json([['name' => 'Packing', 'value' => 'Anti-rust oil + wooden case']])],
            'ja' => ['title' => '4点接触玉旋回ベアリング SB-011.25.0980', 'subtitle' => '外歯タイプ。中小型クレーン・旋回台向け',
                'summary' => '単列4点接触玉構造で、アキシアル荷重・ラジアル荷重・転倒モーメントを同時に受けられます。',
                'content' => '<h2>構造の特長</h2><p>内外輪は調質した42CrMo鋼製で、軌道面に高周波焼入れを施しています。外歯がピニオンとかみ合って駆動し、中速の旋回機構に適しています。</p><h3>主な用途</h3><ul><li>車両搭載型クレーン</li><li>高所作業車</li><li>溶接ポジショナー</li></ul>',
                'specs' => $json([['name' => '梱包', 'value' => '防錆油＋木箱']])],
        ]);
        $specValues($a['zh-CN'], [
            'outer_diameter' => '1144', 'inner_diameter' => '834', 'ring_height' => '100', 'gear_type' => 'external', 'gear_module' => '10',
            'axial_load' => '1590', 'tilting_moment' => '412.5', 'axial_clearance' => '0.08',
            'working_temp' => ['min' => '-30', 'max' => '70'], 'sealed' => '1',
        ], ['tolerance_note' => ['zh-CN' => '外圈 h9 / 内圈 H9', 'en' => 'Outer ring h9 / inner ring H9', 'ja' => '外輪 h9／内輪 H9']]);

        // ── 产品 B：缺字段 ──
        $b = $products('s02-sb-0600', 'SB-010.20.0600', $ball, [], [
            'zh-CN' => ['title' => '四点接触球式回转支承 SB-010.20.0600', 'content' => '<p>无齿型，适用于手动或外置驱动的回转工装。</p>'],
            'en' => ['title' => 'Four-Point Contact Ball Slewing Bearing SB-010.20.0600', 'content' => '<p>Ungeared type for manually rotated fixtures or fixtures with an external drive.</p>'],
            'ja' => ['title' => '4点接触玉旋回ベアリング SB-010.20.0600', 'content' => '<p>歯なしタイプ。手動または外部駆動の旋回治具向けです。</p>'],
        ]);
        // 没有模数、倾覆力矩、游隙、温度、密封；公差说明只有中文和英文（日文缺）
        $specValues($b['zh-CN'], ['outer_diameter' => '714', 'inner_diameter' => '486', 'ring_height' => '70', 'gear_type' => 'none', 'axial_load' => '620'],
            ['tolerance_note' => ['zh-CN' => '外圈 h9 / 内圈 H9', 'en' => 'Outer ring h9 / inner ring H9']]);

        // ── 产品 C：有一项参数的值是 0 ──
        $c = $products('s02-xr-0500', 'XR-110.18.0500', $roller, ['cover' => '/assets/images/demo/product-104-v2.webp'], [
            'zh-CN' => ['title' => '交叉滚子回转支承 XR-110.18.0500', 'subtitle' => '预紧零游隙，适用于精密转台',
                'summary' => '交叉排列的圆柱滚子，出厂预紧，轴向游隙为 0。',
                'content' => '<h2>结构特点</h2><p>滚子 1:1 交叉排列，刚性高、回转精度好，适合机器人底座和精密分度转台。</p>'],
            'en' => ['title' => 'Crossed Roller Slewing Bearing XR-110.18.0500', 'subtitle' => 'Preloaded with zero clearance, for precision rotary tables',
                'summary' => 'Cylindrical rollers in a crossed arrangement, preloaded at the factory to zero axial clearance.',
                'content' => '<h2>Design</h2><p>Rollers alternate at 90° for high rigidity and running accuracy. Suited to robot bases and precision indexing tables.</p>'],
            'ja' => ['title' => 'クロスローラー旋回ベアリング XR-110.18.0500', 'subtitle' => '予圧付き・すきまゼロ。精密回転テーブル向け',
                'summary' => '円筒ころを直交配列し、出荷時に予圧をかけてアキシアルすきまを0にしています。',
                'content' => '<h2>構造の特長</h2><p>ころを交互に直交配列しており、剛性と回転精度に優れます。ロボットの基台や精密割出しテーブルに適しています。</p>'],
        ]);
        $specValues($c['zh-CN'], [
            'outer_diameter' => '602', 'inner_diameter' => '398', 'ring_height' => '75', 'gear_type' => 'none',
            'axial_load' => '980', 'tilting_moment' => '168', 'axial_clearance' => '0',
            'working_temp' => ['min' => '-20', 'max' => '80'], 'sealed' => '0',
        ], ['tolerance_note' => ['zh-CN' => '外圈 h7 / 内圈 H7', 'en' => 'Outer ring h7 / inner ring H7', 'ja' => '外輪 h7／内輪 H7']]);

        // ── 两个组件母版：标题和询价按钮，默认值按语言 ──
        $packages = [
            $componentPackage(SAMPLE_HEADING_UUID, 'S02 区块标题', [
                ['key' => 'title', 'type' => 'text', 'label' => '标题', 'default' => '技术参数', 'targets' => [['node' => 'e_title', 'field' => 'text']],
                    'localizable' => true, 'default_i18n' => ['en' => 'Specifications', 'ja' => '仕様']],
            ], ['id' => 'e_title', 'type' => 'heading', 'data' => ['text' => '技术参数', 'level' => 'h2', 'type_token' => 'text-2xl']]),
            $componentPackage(SAMPLE_BUTTON_UUID, 'S02 询价按钮', [
                ['key' => 'label', 'type' => 'text', 'label' => '按钮文字', 'default' => '获取报价', 'targets' => [['node' => 'e_cta', 'field' => 'text']],
                    'localizable' => true, 'default_i18n' => ['en' => 'Request a quote', 'ja' => 'お見積り依頼']],
                ['key' => 'link', 'type' => 'url', 'label' => '按钮链接', 'default' => '#' . SAMPLE_ANCHOR, 'targets' => [['node' => 'e_cta', 'field' => 'url']]],
            ], ['id' => 'e_cta', 'type' => 'button', 'data' => ['text' => '获取报价', 'url' => '#' . SAMPLE_ANCHOR, 'variant' => 'primary']]),
        ];
        $componentIds = [];
        foreach ($packages as $package) {
            BloxFeaturePolicy::asTrustedWrite(static function () use ($package, &$componentIds): void {
                $result = BloxTemplateImporter::importJson($package, 1, 'import', 's02-sample');
                bloxTemplateModel()->publishDraft((int) $result['id']);
                $componentIds[] = (int) $result['id'];
            });
        }

        // ── 共用模板：作用域 = 产品、全部语言、全部产品 ──
        $heading = static fn (array $data = []): array => ['type' => 'component', 'data' => $data + ['component' => SAMPLE_HEADING_UUID, 'props' => []]];
        $document = [
            'schema' => 1,
            'settings' => ['detail_template' => ['version' => 2, 'content_type' => 'product', 'lang' => '', 'source' => 'custom', 'priority' => 0,
                'include' => [['kind' => 'all', 'ids' => [], 'include_children' => false]], 'exclude' => []]],
            'sections' => [
                ['settings' => ['padding' => 'lg', 'max_width' => 'default', 'gap' => 'lg', 'bg_color' => '#ffffff'], 'columns' => [
                    ['width' => 6, 'elements' => [['type' => 'product-gallery', 'data' => ['gallery_layout' => 'thumbs']]]],
                    ['width' => 6, 'elements' => [
                        ['type' => 'product-title', 'data' => ['level' => 'h1']],
                        ['type' => 'text', 'data' => ['html' => '<p>{{product.model}}</p>']],
                        ['type' => 'text', 'data' => ['html' => '<p>{{product.summary}}</p>']],
                        ['type' => 'component', 'data' => ['component' => SAMPLE_BUTTON_UUID, 'props' => []]],
                    ]],
                ]],
                ['settings' => ['padding' => 'lg', 'max_width' => 'default', 'gap' => 'md', 'bg_color' => '#f8fafc'], 'columns' => [['elements' => [
                    $heading(),                                           // 1. 母版按语言的默认值
                    ['type' => 'product-specs', 'data' => []],
                ]]]],
                ['settings' => ['padding' => 'lg', 'max_width' => 'default', 'gap' => 'md', 'bg_color' => '#ffffff'], 'columns' => [['elements' => [
                    // 2. 实例上按语言覆盖
                    $heading(['props' => ['title' => '产品详情'], 'props_i18n' => ['en' => ['title' => 'Product details'], 'ja' => ['title' => '製品詳細']]]),
                    ['type' => 'product-content', 'data' => []],
                    ['type' => 'text', 'data' => ['html' => '<p>' . SAMPLE_STATIC_NOTE . '</p>']],   // 3. 写死的文字
                ]]]],
                ['settings' => ['padding' => 'lg', 'max_width' => 'narrow', 'gap' => 'md', 'bg_color' => '#f8fafc'], 'columns' => [['elements' => [
                    ['type' => 'heading', 'data' => ['text' => '{{product.title}}', 'level' => 'h2', 'html_id' => SAMPLE_ANCHOR]],
                    ['type' => 'product-inquiry', 'data' => []],
                ]]]],
                ['settings' => ['padding' => 'lg', 'max_width' => 'default', 'gap' => 'lg', 'bg_color' => '#ffffff'], 'columns' => [['elements' => [
                    ['type' => 'product-prev-next', 'data' => []],
                    ['type' => 'product-related', 'data' => []],
                ]]]],
            ],
        ];
        $templateId = (int) bloxTemplateModel()->createDraft('product-detail', SAMPLE_TEMPLATE,
            BloxDocumentPipeline::process($json($document), 'template')['json']);
        bloxTemplateModel()->publishDraft($templateId);
        HtmlCache::invalidate();

        $state = ['template' => $templateId, 'components' => $componentIds, 'categories' => ['root' => $root, 'ball' => $ball, 'roller' => $roller],
            'products' => ['complete' => $a, 'missing' => $b, 'zero' => $c], 'static_note' => SAMPLE_STATIC_NOTE, 'anchor' => SAMPLE_ANCHOR];
        file_put_contents($stateFile, $json($state));
        echo $json($state);
        break;

    case 'state':
        // 样板的编号、各产品的前台地址，以及模板实际存下来的作用域
        if ($state === []) throw new RuntimeException('Seed first');
        $row = bloxTemplateModel()->findForExport((int) $state['template']);
        $published = BloxDocumentPipeline::decode((string) $row['published_data']);
        $urls = [];
        foreach ($state['products'] as $name => $ids) {
            foreach ($ids as $lang => $id) {
                // 前台的正式地址带分类别名；只查产品行拿不到它，会退成 /product/<编号>.html
                $product = (array) productModel()->find((int) $id);
                $product['category_slug'] = (string) (productCategoryModel()->find((int) $product['category_id'])['slug'] ?? '');
                $urls[$name][$lang] = productPrettyUrl($product);
            }
        }
        echo $json($state + ['urls' => $urls, 'scope' => DetailTemplateResolver::normalizeScope($published['settings']['detail_template'] ?? null),
            'draft_scope' => BloxDocumentPipeline::decode((string) $row['draft_data'])['settings']['detail_template'] ?? null]);
        break;

    case 'draft':
        if ($state === []) throw new RuntimeException('Seed first');
        $row = bloxTemplateModel()->findForExport((int) $state['template']);
        $document = BloxDocumentPipeline::decode((string) $row['published_data']);
        $marker = 'S04 草稿标记：只有登录的编辑者能看到';
        array_unshift($document['sections'][0]['columns'][0]['elements'],
            ['id' => 'el_s04_marker', 'type' => 'text', 'data' => ['html' => '<p>' . $marker . '</p>']]);
        $processed = BloxDocumentPipeline::process($json($document), 'template');
        bloxTemplateModel()->updateDraft((int) $state['template'], $processed['json'], (array) ($processed['requirements'] ?? []));
        HtmlCache::invalidate();
        echo $json(['marker' => $marker]);
        break;

    case 'draft-key-specs':
        // 2.4.0 第 05 项：草稿里在型号下面加「关键参数与起订量」元素，首屏关键参数取 8 个；返回原来的设置行（null = 没有）
        if ($state === []) throw new RuntimeException('Seed first');
        $row = bloxTemplateModel()->findForExport((int) $state['template']);
        $document = BloxDocumentPipeline::decode((string) $row['published_data']);
        array_splice($document['sections'][0]['columns'][1]['elements'], 2, 0,
            [['id' => 'el_s05_highlights', 'type' => 'product-highlights', 'data' => []]]);
        $processed = BloxDocumentPipeline::process($json($document), 'template');
        bloxTemplateModel()->updateDraft((int) $state['template'], $processed['json'], (array) ($processed['requirements'] ?? []));
        $previous = db()->fetchColumn('SELECT `value` FROM ' . DB_PREFIX . 'settings WHERE `key` = ?', ['product_key_specs']);
        settingModel()->set('product_key_specs', '8');
        settingModel()->clearCache();
        HtmlCache::invalidate();
        echo $json(['previous' => $previous === false || $previous === null ? null : (string) $previous]);
        break;

    case 'key-specs-restore':
        // 参数：原来的值，或 - 表示原来没有设置行
        $value = (string) ($argv[2] ?? '-');
        if ($value === '-') db()->execute('DELETE FROM ' . DB_PREFIX . 'settings WHERE `key` = ?', ['product_key_specs']);
        else settingModel()->set('product_key_specs', $value);
        settingModel()->clearCache();
        HtmlCache::invalidate();
        echo $json(['ok' => true]);
        break;

    case 'clear-draft':
        if ($state === []) throw new RuntimeException('Seed first');
        db()->execute('UPDATE ' . DB_PREFIX . 'blox_templates SET draft_data = published_data WHERE id = ?', [(int) $state['template']]);
        HtmlCache::invalidate();
        echo $json(['ok' => true]);
        break;

    case 'forms':
        echo $json(['count' => (int) db()->fetchColumn('SELECT COUNT(*) FROM ' . DB_PREFIX . 'forms')]);
        break;

    case 'history-publish':
        // 2.4.x 第 11 项：在已发布文档顶部换上一句标记并发布（每次发布留一条发布历史）。参数：标记文字
        if ($state === []) throw new RuntimeException('Seed first');
        $marker = (string) ($argv[2] ?? '');
        if ($marker === '') throw new RuntimeException('marker required');
        $row = bloxTemplateModel()->findForExport((int) $state['template']);
        if (!isset($state['history_original'])) {
            $state['history_original'] = (string) $row['published_data'];
            file_put_contents($stateFile, $json($state));
        }
        $document = BloxDocumentPipeline::decode((string) $row['published_data']);
        $document['sections'][0]['columns'][0]['elements'] = array_values(array_filter(
            $document['sections'][0]['columns'][0]['elements'],
            static fn (array $element): bool => ($element['id'] ?? '') !== 'el_s11_marker'
        ));
        array_unshift($document['sections'][0]['columns'][0]['elements'],
            ['id' => 'el_s11_marker', 'type' => 'text', 'data' => ['html' => '<p>' . $marker . '</p>']]);
        $processed = BloxDocumentPipeline::process($json($document), 'template');
        bloxTemplateModel()->updateDraft((int) $state['template'], $processed['json'], (array) ($processed['requirements'] ?? []));
        bloxTemplateModel()->publishDraft((int) $state['template']);
        HtmlCache::invalidate();
        echo $json(['marker' => $marker]);
        break;

    case 'history':
        // 发布历史的条目，以及草稿 / 线上各自带着哪一句标记
        if ($state === []) throw new RuntimeException('Seed first');
        $row = bloxTemplateModel()->findForExport((int) $state['template']);
        $markerOf = static function (string $document): string {
            foreach (BloxDocumentPipeline::decode($document)['sections'][0]['columns'][0]['elements'] ?? [] as $element) {
                if (($element['id'] ?? '') === 'el_s11_marker') return trim(strip_tags((string) ($element['data']['html'] ?? '')));
            }
            return '';
        };
        echo $json([
            'entries' => DetailTemplateHistory::entries((array) $row),
            'draft' => $markerOf((string) $row['draft_data']),
            'published' => $markerOf((string) $row['published_data']),
        ]);
        break;

    case 'history-reset':
        // 还原样板：线上与草稿回到做历史之前的文档，清掉这份模板的发布历史
        if ($state === []) throw new RuntimeException('Seed first');
        if (isset($state['history_original'])) {
            db()->execute('UPDATE ' . DB_PREFIX . 'blox_templates SET draft_data = ?, published_data = ? WHERE id = ?',
                [$state['history_original'], $state['history_original'], (int) $state['template']]);
            unset($state['history_original']);
            file_put_contents($stateFile, $json($state));
        }
        DetailTemplateHistory::forget((int) $state['template']);
        TemplateReviewLinks::forget((int) $state['template']);
        db()->execute('UPDATE ' . DB_PREFIX . 'blox_templates SET draft_data = published_data WHERE id = ?', [(int) $state['template']]);
        HtmlCache::invalidate();
        echo $json(['ok' => true]);
        break;

    case 'review-draft':
        // 2.4.x 第 12 项：存一份未发布的草稿，顶部是给定的标记文字（已发布版本不动）。参数：标记文字
        if ($state === []) throw new RuntimeException('Seed first');
        $marker = (string) ($argv[2] ?? '');
        if ($marker === '') throw new RuntimeException('marker required');
        $row = bloxTemplateModel()->findForExport((int) $state['template']);
        $document = BloxDocumentPipeline::decode((string) $row['published_data']);
        array_unshift($document['sections'][0]['columns'][0]['elements'],
            ['id' => 'el_s12_marker', 'type' => 'text', 'data' => ['html' => '<p>' . $marker . '</p>']]);
        $processed = BloxDocumentPipeline::process($json($document), 'template');
        bloxTemplateModel()->updateDraft((int) $state['template'], $processed['json'], (array) ($processed['requirements'] ?? []));
        HtmlCache::invalidate();
        echo $json(['marker' => $marker]);
        break;

    case 'review-expire':
        // 把一条审阅链接的到期时间拨到一秒之前。参数：链接编号
        if ($state === []) throw new RuntimeException('Seed first');
        $linkId = (int) ($argv[2] ?? 0);
        $summary = db()->fetchColumn('SELECT summary FROM ' . DB_PREFIX . 'content_revisions WHERE id = ? AND target_type = ? AND target_id = ?',
            [$linkId, TemplateReviewLinks::TYPE, (int) $state['template']]);
        $meta = is_string($summary) ? json_decode($summary, true) : null;
        if (!is_array($meta)) throw new RuntimeException('Review link not found');
        $meta['exp'] = time() - 1;
        db()->execute('UPDATE ' . DB_PREFIX . 'content_revisions SET summary = ? WHERE id = ?', [$json($meta), $linkId]);
        echo $json(['ok' => true]);
        break;

    case 'product-status':
        // 上架 / 下架一个样板产品。参数：产品编号、0|1
        if ($state === []) throw new RuntimeException('Seed first');
        $productId = (int) ($argv[2] ?? 0);
        $known = [];
        foreach ((array) $state['products'] as $byLang) foreach ((array) $byLang as $id) $known[] = (int) $id;
        if (!in_array($productId, $known, true)) throw new RuntimeException('Sample product required');
        db()->execute('UPDATE ' . DB_PREFIX . 'products SET status = ? WHERE id = ?', [(int) ($argv[3] ?? 1) === 1 ? 1 : 0, $productId]);
        HtmlCache::invalidate();
        echo $json(['ok' => true]);
        break;

    default:
        fwrite(STDERR, "unknown action\n");
        exit(2);
}
