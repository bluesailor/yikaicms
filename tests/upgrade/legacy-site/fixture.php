<?php
/**
 * Legacy bilingual site for the upgrade regression (roadmap 4.10). Runs inside a disposable site only: marker file
 * .lur-qa, MySQL database lur_* on 127.0.0.1 port >= 33080 whose @@datadir equals LUR_MYSQL_DATADIR (the throwaway
 * instance owned by run.js). Works on the published v2.3.3 code (seed) and on the upgraded code (state, compare).
 *
 *   php fixture.php seed               zh-CN default + en; legacy About pages and homepage with published history
 *   php fixture.php state              JSON: About drafts / published / revisions, homepage draft / published / history
 *   php fixture.php snapshot <file>    every table (row hashes) and every setting
 *   php fixture.php compare <file>     tables and settings against the snapshot; pending migrations
 *   php fixture.php pending            pending migrations
 *   php fixture.php home-raw           the stored homepage draft and published documents
 *   php fixture.php slider-seed        homepage top Slider (banner home block, synced with Banner management) and
 *                                      different images on the first Chinese and English banner records
 *   php fixture.php slider-state       the Slider block as stored in the draft and published documents; banner records
 *
 * The seed is representative, not a customer copy (none is available locally). It reuses:
 *  - releases/v2.3.x-maintenance/legacy-duplicate-ids-fix/harness/dup-fixture.php: English "About Us" and Chinese
 *    "关于我们" (translation_group_id → English), each published with a separate draft; the Chinese draft repeats a
 *    whole section with the same IDs (an older editor copied sections without new IDs), a protected style preset
 *    converted to a global class on both copies, a container nested two levels deep;
 *  - releases/v2.3.3-dev/home-lang-isolation/harness/home-lang-fixture.php: the bilingual homepage with bound and
 *    unbound FAQ, testimonials (bound + template defaults), CTA elements (own text + "follow homepage CTA"), dynamic
 *    CTA / About / Testimonials blocks and the blocks the classic → Blox conversion baked in, in the v2.3.3 storage
 *    format (source / translations).
 * Added here: an earlier published version of each About page and of the homepage, so content_revisions and
 * home_blox_history carry real history across the upgrade.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
define('ROOT_PATH', getcwd());
if (!is_file(ROOT_PATH . '/.lur-qa')) throw new RuntimeException('Disposable site required (.lur-qa)');
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/hooks.php';
require ROOT_PATH . '/includes/models/autoload.php';
require ROOT_PATH . '/includes/builder/bootstrap.php';
require_once ROOT_PATH . '/includes/Migrator.php';
if (DB_DRIVER !== 'mysql' || !str_starts_with(DB_NAME, 'lur_') || DB_HOST !== '127.0.0.1' || (int) DB_PORT < 33080) {
    throw new RuntimeException('Disposable MySQL connection required');
}
$canonical = static fn(string $path): string => strtolower(str_replace('\\', '/', rtrim($path, '/\\')));
$expected = (string) getenv('LUR_MYSQL_DATADIR');
if ($expected === '' || $canonical((string) db()->fetchColumn('SELECT @@datadir')) !== $canonical($expected)) {
    throw new RuntimeException('Connected MySQL is not the throwaway instance');
}
$_SESSION = ['admin_id' => 1, 'admin_username' => 'admin'];
$p = DB_PREFIX;
$action = $argv[1] ?? '';
$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
$stateFile = ROOT_PATH . '/storage/lur-fixture.json';

const SNAPSHOT = ['color' => '#1f2937', 'background' => '#fef3c7', 'border_color' => '#f59e0b', 'radius' => 'md'];
const PRESET = ['_global_style' => 's_qa_card', '_global_style_snapshot' => SNAPSHOT];

/** One About section: heading, protected card, container > container > text. Same IDs every time. */
$aboutSection = static fn(string $heading, string $card, string $note): array => [
    'id' => 'qa_s1', 'type' => 'section', 'settings' => [],
    'columns' => [['id' => 'qa_c1', 'elements' => [
        ['id' => 'qa_heading', 'type' => 'heading', 'data' => ['text' => $heading, 'tag' => 'h2']],
        ['id' => 'qa_card', 'type' => 'text', 'data' => ['html' => '<p>' . $card . '</p>'] + PRESET],
        ['id' => 'qa_box', 'type' => 'container', 'data' => ['children' => [
            ['id' => 'qa_inner', 'type' => 'container', 'data' => ['children' => [
                ['id' => 'qa_note', 'type' => 'text', 'data' => ['html' => '<p>' . $note . '</p>']],
            ]]],
        ]]],
    ]]],
];
$doc = static fn(array $sections): string => json_encode(['schema' => 1, 'settings' => [], 'sections' => $sections], $flags | JSON_THROW_ON_ERROR);

/** The homepage document of the v2.3.3 isolation harness, plus a marker in the FAQ title for older published versions. */
$homeDocument = static function (string $faqTitle): array {
    $faqItems = [['question' => '问题一', 'answer' => '答案一'], ['question' => '问题二', 'answer' => '答案二']];
    $faqEn = [['question' => 'Question one', 'answer' => 'Answer one'], ['question' => 'Question two', 'answer' => 'Answer two']];
    $tItems = [
        ['avatar' => '/assets/images/blox-templates/avatar-1.svg', 'name' => '张三', 'role' => '经理', 'content' => '张三的评价', 'rating' => '5'],
        ['avatar' => '/assets/images/blox-templates/avatar-2.svg', 'name' => '李四', 'role' => '总监', 'content' => '李四的评价', 'rating' => '4'],
    ];
    $tEn = [['name' => 'Zhang San', 'role' => 'Manager', 'content' => 'Review by Zhang San'], ['name' => 'Li Si', 'role' => 'Director', 'content' => 'Review by Li Si']];
    $zhTestimonials = [['name' => '王总', 'company' => '甲公司', 'content' => '设置里的中文评价', 'avatar' => '', 'rating' => 5]];
    $section = static fn(string $id, array $settings, array $elements): array => [
        'id' => $id, 'type' => 'section', 'settings' => $settings, 'columns' => [['id' => $id . '_c', 'span' => 12, 'elements' => $elements]],
    ];
    return ['schema' => 1, 'settings' => [], 'sections' => [
        $section('qa_s_faq_b', ['title' => $faqTitle, 'subtitle' => '中文副标题'], [[
            'id' => 'qa_faq_b', 'type' => 'accordion', 'data' => ['items' => $faqItems, HomeFaqContent::KEY => [
                'lang' => 'zh-CN',
                'source' => ['title' => $faqTitle, 'subtitle' => '中文副标题', 'items' => $faqItems],
                'translations' => ['en' => ['title' => 'FAQ', 'subtitle' => 'English subtitle', 'items' => $faqEn]],
            ]],
        ]]),
        $section('qa_s_faq_u', [], [['id' => 'qa_faq_u', 'type' => 'accordion', 'data' => ['items' => [['question' => '普通问题', 'answer' => '普通答案']]]]]),
        $section('qa_s_t_b', ['title' => '客户评价区块'], [[
            'id' => 'qa_t_b', 'type' => 'testimonial-carousel', 'data' => ['layout' => 'grid', 'items' => $tItems, HomeTestimonialsContent::KEY => [
                'lang' => 'zh-CN',
                'source' => ['title' => '客户评价区块', 'subtitle' => '', 'items' => $tItems],
                'translations' => ['en' => ['title' => 'Testimonials block', 'subtitle' => '', 'items' => $tEn]],
            ]],
        ]]),
        $section('qa_s_t_seed', [], [['id' => 'qa_t_seed', 'type' => 'testimonial-carousel', 'data' => ['layout' => 'grid']]]),
        $section('qa_s_cta', [], [
            ['id' => 'qa_cta_el', 'type' => 'cta', 'data' => ['title' => '中文行动标题', 'text' => '中文行动副文', 'btn_text' => '中文按钮', 'btn_url' => '/contact.html']],
            ['id' => 'qa_cta_follow', 'type' => 'cta', 'data' => ['use_home_text' => true, 'title' => '', 'text' => '', 'btn_text' => '', 'btn_url' => '']],
        ]),
        $section('qa_s_hb', [], [
            ['id' => 'qa_hb_cta', 'type' => 'home-block', 'data' => ['block_type' => 'cta', 'enabled' => true]],
            ['id' => 'qa_hb_about', 'type' => 'home-block', 'data' => ['block_type' => 'about', 'enabled' => true]],
            ['id' => 'qa_hb_testi', 'type' => 'home-block', 'data' => ['block_type' => 'testimonials', 'enabled' => true]],
        ]),
        $section('qa_s_baked', [], [
            ['id' => 'qa_hb_cta_baked', 'type' => 'home-block', 'data' => ['block_type' => 'cta', 'enabled' => true,
                'override_title' => '设置中文CTA标题', 'override_description' => '设置中文CTA描述']],
            ['id' => 'qa_hb_testi_baked', 'type' => 'home-block', 'data' => ['block_type' => 'testimonials', 'enabled' => true,
                'override_title' => '设置中文评价标题', 'testimonial_items' => $zhTestimonials]],
        ]),
    ]];
};

$tables = static function () use ($p): array {
    // Logs and counters written by visits, sign-ins and the upgrade itself are not site data.
    $skip = ['settings', 'admin_logs', 'admin_log', 'login_attempts', 'mail_log'];
    $volatile = ['*' => ['views'], 'users' => ['views', 'last_login_time', 'last_login_ip', 'login_count', 'updated_at']];
    $result = [];
    foreach (db()->fetchAll('SHOW TABLES') as $row) {
        $name = (string) array_values($row)[0];
        if (!str_starts_with($name, $p)) continue;
        $short = substr($name, strlen($p));
        if (in_array($short, $skip, true)) continue;
        $rows = [];
        foreach (db()->fetchAll("SELECT * FROM `{$name}` ORDER BY 1") as $r) {
            foreach ($volatile[$short] ?? $volatile['*'] as $c) unset($r[$c]);
            $rows[(string) array_values($r)[0]] = hash('sha256', json_encode($r, JSON_THROW_ON_ERROR));
        }
        $result[$short] = ['rows' => count($rows), 'sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)), 'row' => $rows];
    }
    ksort($result);
    return $result;
};
$settings = static fn(): array => array_column(db()->fetchAll("SELECT `key`, value FROM {$p}settings ORDER BY `key`"), 'value', 'key');
$pending = static function (): array {
    $ids = [];
    foreach (Migrator::loadAll() as $migration) if (!Migrator::isApplied($migration)) $ids[] = (string) $migration['id'];
    sort($ids);
    return $ids;
};

$out = [];
if ($action === 'seed') {
    if (is_file($stateFile)) throw new RuntimeException('already seeded');
    settingModel()->saveBatch([
        'enabled_languages' => json_encode(['zh-CN', 'en']),
        'html_cache_enabled' => '0',
        'home_cta_title_zh-CN' => '设置中文CTA标题', 'home_cta_title_en' => 'Settings EN CTA title',
        'home_cta_desc_zh-CN' => '设置中文CTA描述', 'home_cta_desc_en' => 'Settings EN CTA description',
        'home_cta_button_zh-CN' => '设置中文按钮', 'home_cta_button_en' => 'Settings EN button',
        'home_about_title_zh-CN' => '设置中文关于标题', 'home_about_title_en' => 'Settings EN about title',
        'home_testimonials_title_zh-CN' => '设置中文评价标题', 'home_testimonials_title_en' => 'Settings EN testimonials title',
        'home_testimonials_zh-CN' => json_encode([['name' => '王总', 'company' => '甲公司', 'content' => '设置里的中文评价', 'avatar' => '', 'rating' => 5]], $flags),
        'home_testimonials_en' => json_encode([['name' => 'Mr Wang', 'company' => 'Company A', 'content' => 'English testimonial from settings', 'avatar' => '', 'rating' => 5]], $flags),
    ]);

    // A preset converted to a global class earlier (e.g. while Pro was active); Pro is unavailable now.
    $style = ['id' => 's_qa_card', 'name' => 'QA Card', 'category' => 'component'] + SNAPSHOT;
    $classId = BloxPresetClasses::map()['s_qa_card'] ?? '';
    if ($classId === '') {
        $class = BloxGlobalClasses::mutate('class_add', ['name' => 'preset-qa-card', 'settings' => BloxPresetClasses::classSettings($style)], true);
        $classId = $class['class_id'];
        $ds = json_decode((string) config(BloxDesignSystem::SETTING_KEY, ''), true);
        if (!is_array($ds)) $ds = ['tokens' => [], 'styles' => []];
        $ds['styles'][] = $style + ['class_id' => $classId];
        settingModel()->saveBatch([BloxDesignSystem::SETTING_KEY => json_encode($ds, $flags)]);
    }

    $template = db()->fetchOne("SELECT * FROM {$p}channels WHERE type = 'page' AND status = 1 AND redirect_type <> 'auto' ORDER BY id LIMIT 1");
    if (!is_array($template)) throw new RuntimeException('no page channel to copy');
    $make = static function (array $over) use ($template): int {
        $row = $template;
        unset($row['id']);
        $row = array_merge($row, ['parent_id' => 0, 'translation_group_id' => 0, 'updated_at' => time(), 'created_at' => time()], $over);
        return (int) db()->insert('channels', $row);
    };
    $en = $make(['name' => 'About Us', 'slug' => 'qa-dup-about-us', 'lang' => 'en']);
    $zh = $make(['name' => '关于我们', 'slug' => 'qa-dup-guanyu-women', 'lang' => 'zh-CN', 'translation_group_id' => $en]);
    BloxFeaturePolicy::asTrustedWrite(static function () use ($en, $zh, $aboutSection, $doc): void {
        foreach ([$en => ['About Us', 'Published EN card', 'Published EN note', 'first version'], $zh => ['关于我们', '已发布的中文卡片', '已发布的嵌套说明', '第一版']] as $id => [$h, $card, $note, $first]) {
            // Earlier published version first, so the page has revision history.
            $state = PageBloxDocument::load($id);
            $v1 = PageBloxDocument::saveAndPublish($id, $doc([$aboutSection($h . ' (' . $first . ')', $card, $note)]), $state['base_revision'], 1);
            $published = PageBloxDocument::saveAndPublish($id, $doc([$aboutSection($h, $card, $note)]), $v1['base_revision'], 1);
            PageBloxDocument::saveDraft($id, $doc([$aboutSection($h . ' (draft)', $card . ' (draft)', $note . ' (draft)')]), $published['base_revision'], 1);
        }
    });
    // The Chinese draft as an older editor left it: the section copied without new IDs. Written directly,
    // because every save path renames repeated IDs.
    $legacy = $doc([
        $aboutSection('关于我们（旧草稿）', '中文草稿卡片 A', '嵌套说明 A'),
        $aboutSection('我们的团队', '中文草稿卡片 B', '嵌套说明 B'),
    ]);
    db()->update('blox_page_drafts', ['draft_data' => $legacy], 'page_id = ?', [$zh]);

    // Homepage: an earlier published version, then the bilingual fixture as the current published document (draft = published).
    BloxFeaturePolicy::asTrustedWrite(static function () use ($homeDocument, $flags): void {
        HomeBloxDocument::saveAndPublish(json_encode($homeDocument('常见问题（第一版）'), $flags));
        HomeBloxDocument::saveAndPublish(json_encode($homeDocument('常见问题'), $flags));
    });
    file_put_contents($stateFile, json_encode(['en' => $en, 'zh' => $zh, 'class_id' => $classId]));
    $action = 'state';
}

if ($action === 'state') {
    $ids = json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR);
    $out = ['version' => CMS_VERSION, 'ids' => $ids, 'denied' => BloxFeaturePolicy::denied(), 'site_lang' => (string) config('site_lang', ''),
        'enabled_languages' => json_decode((string) config('enabled_languages', '[]'), true)];
    foreach (['en', 'zh'] as $lang) {
        $id = (int) $ids[$lang];
        $row = db()->fetchOne("SELECT * FROM {$p}blox_page_drafts WHERE page_id = ?", [$id]) ?: [];
        $draft = (string) ($row['draft_data'] ?? '');
        $content = db()->fetchOne("SELECT id, blocks_data, content FROM {$p}contents WHERE channel_id = ? AND status = 1 ORDER BY id DESC LIMIT 1", [$id]) ?: [];
        $published = (string) ($content['blocks_data'] ?? '');
        $decoded = json_decode($draft, true);
        $nodeIds = [];
        $nodes = [];
        $walk = static function (array $elements, int $si, int $depth) use (&$walk, &$nodeIds, &$nodes): void {
            foreach ($elements as $e) {
                if (!is_array($e)) continue;
                $nodeIds[] = (string) ($e['id'] ?? '');
                $type = (string) ($e['type'] ?? '');
                if ($type === 'heading') $nodes[] = ['section' => $si, 'id' => $e['id'], 'depth' => $depth, 'heading' => $e['data']['text'] ?? ''];
                if ($type === 'text') {
                    $nodes[] = ['section' => $si, 'id' => $e['id'], 'depth' => $depth, 'html' => $e['data']['html'] ?? '',
                        'style' => array_intersect_key($e['data'] ?? [], array_flip(['_global_style', '_global_style_snapshot', '_classes']))];
                }
                if (isset($e['data']['children']) && is_array($e['data']['children'])) $walk($e['data']['children'], $si, $depth + 1);
            }
        };
        foreach (($decoded['sections'] ?? []) as $si => $s) {
            $nodeIds[] = (string) ($s['id'] ?? '');
            foreach (($s['columns'] ?? []) as $c) {
                $nodeIds[] = (string) ($c['id'] ?? '');
                $walk($c['elements'] ?? [], (int) $si, 0);
            }
        }
        $channel = db()->fetchOne("SELECT * FROM {$p}channels WHERE id = ?", [$id]) ?: [];
        $revisions = db()->fetchAll("SELECT id, lang, summary, snapshot FROM {$p}content_revisions WHERE target_type = 'page' AND target_id = ? ORDER BY id", [$id]);
        $out[$lang] = [
            'id' => $id,
            'channel' => ['name' => $channel['name'] ?? '', 'lang' => $channel['lang'] ?? '', 'translation_group_id' => (int) ($channel['translation_group_id'] ?? 0), 'slug' => $channel['slug'] ?? ''],
            'url' => $channel ? channelUrl($channel) : '',
            'public_url' => $channel ? langUrl(channelUrl($channel), (string) $channel['lang']) : '',
            'draft_sha256' => hash('sha256', $draft),
            'published_sha256' => hash('sha256', $published),
            'draft_table_published_sha256' => hash('sha256', (string) ($row['published_data'] ?? '')),
            'channel_content_sha256' => hash('sha256', (string) ($channel['content'] ?? '')),
            'draft_node_ids' => $nodeIds,
            'draft_duplicate_ids' => array_keys(array_filter(array_count_values($nodeIds), static fn(int $n): bool => $n > 1)),
            'draft_nodes' => $nodes,
            'published_text' => trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($content['content'] ?? '')))),
            'revisions' => array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'lang' => $r['lang'], 'summary' => $r['summary'],
                'snapshot_sha256' => hash('sha256', (string) $r['snapshot'])], $revisions),
        ];
    }
    $home = [];
    foreach (['draft' => HomeBloxDocument::DATA_KEY, 'published' => HomeBloxDocument::PUBLISHED_KEY, 'history' => HomeBloxDocument::HISTORY_KEY] as $k => $key) {
        $raw = (string) (db()->fetchColumn("SELECT value FROM {$p}settings WHERE `key` = ?", [$key]) ?: '');
        $home[$k . '_sha256'] = hash('sha256', $raw);
        if ($k === 'history') $home['history_count'] = count(json_decode($raw, true) ?: []);
    }
    $home['active'] = (string) config(HomeBloxDocument::ACTIVE_KEY, '');
    $homeSettings = [];
    foreach (db()->fetchAll("SELECT `key`, value FROM {$p}settings WHERE `key` LIKE 'home\\_%' AND `key` NOT LIKE 'home\\_blox\\_%' ORDER BY `key`") as $r) {
        $homeSettings[$r['key']] = hash('sha256', (string) $r['value']);
    }
    $home['settings_sha256'] = hash('sha256', json_encode($homeSettings));
    $out['home'] = $home;
    $out['pending'] = $pending();
} elseif ($action === 'snapshot') {
    $snapshot = ['cms' => CMS_VERSION, 'tables' => $tables(), 'settings' => $settings()];
    file_put_contents((string) $argv[2], json_encode($snapshot, JSON_PRETTY_PRINT | $flags | JSON_THROW_ON_ERROR));
    $out = ['tables' => count($snapshot['tables']), 'settings' => count($snapshot['settings']), 'pending' => $pending()];
} elseif ($action === 'compare') {
    $before = json_decode((string) file_get_contents((string) $argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $now = $tables();
    $changed = [];
    foreach (array_unique(array_merge(array_keys($before['tables']), array_keys($now))) as $name) {
        $a = $before['tables'][$name] ?? null;
        $b = $now[$name] ?? null;
        if ($a !== null && $b !== null && $a['sha256'] === $b['sha256']) continue;
        $rows = [];
        foreach (array_unique(array_merge(array_keys($a['row'] ?? []), array_keys($b['row'] ?? []))) as $k) {
            if (($a['row'][$k] ?? null) !== ($b['row'][$k] ?? null)) $rows[] = (string) $k;
        }
        $changed[$name] = ['before' => $a['rows'] ?? null, 'after' => $b['rows'] ?? null, 'rows' => array_slice($rows, 0, 10)];
        // The admin's 最近使用 list: every admin page that has a sidebar entry counts a visit, including the upgrade
        // pages the rehearsal opens. Report the changed rows so run.js can tell those visits from anything else.
        if ($name === 'admin_menu_usage' && $b !== null) {
            $changed[$name]['detail'] = [];
            foreach ($rows as $k) {
                $r = db()->fetchOne("SELECT id, admin_id, url, title, used_count FROM {$p}admin_menu_usage WHERE id = ?", [(int) $k]);
                $changed[$name]['detail'][] = $r === null ? ['id' => (int) $k, 'deleted' => true] : $r + ['was_present' => isset($a['row'][$k])];
            }
            $changed[$name]['upgrade_admin'] = (int) db()->fetchColumn("SELECT id FROM {$p}users WHERE username = 'admin'");
        }
    }
    $s0 = $before['settings'];
    $s1 = $settings();
    $keys = [];
    foreach (array_unique(array_merge(array_keys($s0), array_keys($s1))) as $k) {
        if (($s0[$k] ?? null) !== ($s1[$k] ?? null)) {
            $keys[$k] = ['before' => isset($s0[$k]) ? mb_substr((string) $s0[$k], 0, 160) : null, 'after' => isset($s1[$k]) ? mb_substr((string) $s1[$k], 0, 400) : null];
        }
    }
    ksort($keys);
    $out = ['tables_compared' => count($now), 'tables_changed' => $changed, 'settings_changed' => $keys, 'pending' => $pending()];
} elseif ($action === 'home-raw') {
    // The stored homepage documents as text, so the browser scenario can tell which language's edits each one holds.
    $out = [];
    foreach (['draft' => HomeBloxDocument::DATA_KEY, 'published' => HomeBloxDocument::PUBLISHED_KEY] as $k => $key) {
        $out[$k] = (string) (db()->fetchColumn("SELECT value FROM {$p}settings WHERE `key` = ?", [$key]) ?: '');
        $out[$k . '_sha256'] = hash('sha256', $out[$k]);
    }
} elseif ($action === 'slider-seed' || $action === 'slider-state') {
    $stored = static fn(string $key): string => (string) (db()->fetchColumn("SELECT value FROM {$p}settings WHERE `key` = ?", [$key]) ?: '');
    if ($action === 'slider-seed') {
        // The homepage top Slider as the classic homepage has it: the "banner" home block following Banner management
        // (items_mode unset = inherit). Put first in the current document and published, like the other fixture sections.
        $current = json_decode($stored(HomeBloxDocument::DATA_KEY), true, 512, JSON_THROW_ON_ERROR);
        if (str_contains($stored(HomeBloxDocument::DATA_KEY), 'qa_hb_banner')) throw new RuntimeException('slider already seeded');
        array_unshift($current['sections'], ['id' => 'qa_s_banner', 'type' => 'section', 'settings' => [], 'columns' => [['id' => 'qa_s_banner_c', 'span' => 12, 'elements' => [
            ['id' => 'qa_hb_banner', 'type' => 'home-block', 'data' => ['block_type' => 'banner', 'enabled' => true]],
        ]]]]);
        BloxFeaturePolicy::asTrustedWrite(static function () use ($current, $flags): void {
            HomeBloxDocument::saveAndPublish(json_encode(['schema' => $current['schema'] ?? 1, 'settings' => $current['settings'] ?? [], 'sections' => $current['sections']], $flags | JSON_THROW_ON_ERROR));
        });
        // Banner management keeps one record per language. The first Chinese and English records get different desktop
        // and mobile images, so a page shows whose images it uses. Their button URLs stay identical (demo data).
        $first = static fn(string $lang): array => db()->fetchOne("SELECT * FROM {$p}banners WHERE position = 'home' AND lang = ? AND status = 1 ORDER BY sort_order, id DESC LIMIT 1", [$lang]) ?: [];
        $zhBanner = $first('zh-CN');
        $enBanner = $first('en');
        if (!$zhBanner || !$enBanner || (int) $enBanner['translation_group_id'] !== (int) $zhBanner['translation_group_id'] || $zhBanner['btn1_url'] !== $enBanner['btn1_url']) {
            throw new RuntimeException('demo banner records not as expected');
        }
        db()->update('banners', ['image' => '/assets/images/demo/banner-1.svg', 'image_mobile' => '/assets/images/demo/banner-2.svg'], 'id = ?', [(int) $zhBanner['id']]);
        db()->update('banners', ['image' => '/assets/images/demo/banner-3.svg', 'image_mobile' => '/assets/images/demo/banner-1.svg'], 'id = ?', [(int) $enBanner['id']]);
    }
    $host = static function (string $key) use ($stored): ?array {
        $document = json_decode($stored($key), true);
        foreach (($document['sections'] ?? []) as $s) {
            foreach (($s['columns'] ?? []) as $c) {
                foreach (($c['elements'] ?? []) as $e) {
                    if (($e['id'] ?? '') === 'qa_hb_banner') return $e['data'] ?? [];
                }
            }
        }
        return null;
    };
    $out = [
        'draft' => $host(HomeBloxDocument::DATA_KEY), 'published' => $host(HomeBloxDocument::PUBLISHED_KEY),
        'records' => db()->fetchAll("SELECT id, lang, translation_group_id, title, subtitle, btn1_text, btn1_url, btn2_text, btn2_url, link_url, image, image_mobile
            FROM {$p}banners WHERE position = 'home' AND status = 1 AND lang IN ('zh-CN', 'en') ORDER BY lang DESC, sort_order, id"),
        'history_count' => count(json_decode($stored(HomeBloxDocument::HISTORY_KEY), true) ?: []),
    ];
} elseif ($action === 'pending') {
    $out = ['pending' => $pending(), 'version' => CMS_VERSION];
} else {
    throw new RuntimeException('unknown action');
}
echo json_encode($out, $flags | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
