<?php
/**
 * Blox 首页多语言回归夹具（2026-11-30 交接单）：只在 run-local 建的一次性 SQLite 站点上运行。
 *
 *   prepare    简体默认站点，启用 zh-CN / en / ja / zh-TW，首页为已发布的 Blox 文档（关于区块已转成普通元素）
 *   stats / stats-legacy  数据统计区块的按语言文案（见下方分支注释）
 *   native-tw  只启用繁体的繁体默认站点（zh-TW 原生数据），关于标题故意写成简体字形，用来证明画布不再转换；
 *              也是「只有一种语言」的站点，用来验证旧的不带语言的恢复副本会被迁到当前语言
 *   restore    还原夹具改过的设置
 *   hash       首页文档存储的摘要（判断有没有写入）
 *   errors     PHP 错误日志
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit(1); }
define('ROOT_PATH', dirname(__DIR__, 2));
if (!str_starts_with(basename(ROOT_PATH), 'yikai-e2e-')
    || realpath(dirname(ROOT_PATH)) !== realpath(sys_get_temp_dir())
    || !is_file(ROOT_PATH . '/storage/.smoke-state-backup/manifest.json')) {
    throw new RuntimeException('Disposable runner site required');
}
require ROOT_PATH . '/config/config.php';
require ROOT_PATH . '/includes/functions.php';
require ROOT_PATH . '/includes/hooks.php';
require ROOT_PATH . '/includes/models/autoload.php';
require ROOT_PATH . '/includes/builder/bootstrap.php';
if (DB_DRIVER !== 'sqlite' || parse_url(SITE_URL, PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Local SQLite only');
}
$action = $argv[1] ?? '';
if ($action === 'errors') {
    foreach (glob(ROOT_PATH . '/storage/logs/error-*.log') ?: [] as $file) { echo file_get_contents($file); }
    exit;
}
$backup = ROOT_PATH . '/storage/blox-home-multilingual-backup.json';
$keys = ['site_lang', 'enabled_languages', 'html_cache_enabled', 'home_layout_active', 'url_mode',
    'home_blox_data', 'home_blox_published', 'home_blox_history', 'home_blox_active',
    'home_about_title', 'home_about_content', 'home_about_tag_title', 'home_about_tag_desc', 'home_about_button', 'home_about_link'];
foreach (['en', 'ja', 'zh-CN', 'zh-TW'] as $language) {
    foreach (['title', 'content', 'tag_title', 'tag_desc', 'button', 'link'] as $name) {
        $keys[] = 'home_about_' . $name . '_' . $language;
    }
}
$keys[] = 'home_stats';
for ($i = 1; $i <= 4; $i++) {
    foreach (['text', 'num', 'icon'] as $name) {
        $keys[] = 'home_stat_' . $i . '_' . $name;
    }
    foreach (['en', 'ja', 'zh-CN', 'zh-TW'] as $language) {
        $keys[] = 'home_stat_' . $i . '_text_' . $language;
    }
}
if ($action === 'hash') {
    $state = db()->fetchAll('SELECT `key`, `value` FROM ' . DB_PREFIX . 'settings WHERE `key` IN (?, ?, ?, ?) ORDER BY `key`',
        ['home_blox_data', 'home_blox_published', 'home_blox_history', 'home_blox_active']);
    echo hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    exit;
}
if ($action === 'restore') {
    if (!is_file($backup)) { exit; }
    $rows = json_decode((string) file_get_contents($backup), true, 512, JSON_THROW_ON_ERROR);
    foreach ($keys as $key) { db()->delete('settings', '`key` = ?', [$key]); }
    foreach ($rows as $row) { db()->insert('settings', $row); }
    unlink($backup);
    exit;
}
if (!in_array($action, ['prepare', 'native-tw', 'stats', 'stats-legacy'], true) || is_file($backup)) {
    throw new RuntimeException('Invalid fixture action or unrestored state');
}
$rows = db()->fetchAll('SELECT * FROM ' . DB_PREFIX . 'settings WHERE `key` IN (' . implode(',', array_fill(0, count($keys), '?')) . ')', $keys);
file_put_contents($backup, json_encode($rows, JSON_THROW_ON_ERROR));
foreach ($keys as $key) { db()->delete('settings', '`key` = ?', [$key]); }
if (str_starts_with($action, 'stats')) {
    // 数据统计：每种语言一套继承文案（站点设置 home_stat_N_text_<语言>），数字与图标各语言共用。
    //   stats         首页统计区块不存条目（全部继承），对应交接单的复现步骤
    //   stats-legacy  升级前的文档：第 1 项改过共享数字，第 3 项是旧缺陷留下的英文继承文案副本，
    //                 第 4 项是不分语言的自定义文案
    $labels = [
        'zh-CN' => ['年行业经验', '服务客户', '成功案例', '客户满意度'],
        'en' => ['Years Experience', 'Customers Served', 'Success Cases', 'Customer Satisfaction'],
        'ja' => ['年の業界経験', 'お客様実績', '成功事例', '顧客満足度'],
    ];
    $settings = ['site_lang' => 'zh-CN', 'enabled_languages' => '["zh-CN","en","ja","zh-TW"]', 'url_mode' => 'pretty',
        'html_cache_enabled' => '0', 'home_layout_active' => '0', 'home_blox_active' => '0'];
    foreach ($labels as $language => $list) {
        foreach ($list as $index => $label) {
            $settings['home_stat_' . ($index + 1) . '_text_' . $language] = $label;
        }
    }
    foreach ($labels['zh-CN'] as $index => $label) {
        $settings['home_stat_' . ($index + 1) . '_text'] = $label;
    }
    settingModel()->saveBatch($settings);
    $data = ['block_type' => 'stats', 'enabled' => true];
    if ($action === 'stats-legacy') {
        $data['stats_items'] = [['number' => '25+'], [], ['label' => $labels['en'][2]], ['label' => 'Custom for all languages']];
    }
    $section = ['id' => 'home_s_stats', 'type' => 'section', 'settings' => ['padding' => 'none'], 'columns' => [[
        'id' => 'home_c_stats', 'span' => 12, 'elements' => [['id' => 'home_e_stats', 'type' => 'home-block', 'data' => $data]],
    ]]];
    $json = json_encode(['schema' => 1, 'sections' => [$section]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    BloxFeaturePolicy::asTrustedWrite(static function () use ($json): void {
        HomeBloxDocument::saveDraft($json);
        HomeBloxDocument::publishDraft();
    });
    require_once ROOT_PATH . '/includes/i18n/S2T.php';
    $labels['zh-TW'] = array_map(static fn (string $label): string => S2T::text($label), $labels['zh-CN']);
    echo json_encode(['labels' => $labels, 'converts' => S2T::available()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}
$native = $action === 'native-tw';
$settings = $native
    ? ['site_lang' => 'zh-TW', 'enabled_languages' => '["zh-TW"]', 'url_mode' => 'pretty',
        'html_cache_enabled' => '0', 'home_layout_active' => '0', 'home_blox_active' => '0', 'home_about_link' => '',
        // 原生繁体站的数据就是存进去的样子：这里故意用简体字形，画布若再做简→繁就会被改掉
        'home_about_title' => '关于企业', 'home_about_content' => '為客戶提供專業服務。',
        'home_about_tag_title' => '專業服務', 'home_about_tag_desc' => '品質與創新', 'home_about_button' => '了解更多']
    : ['site_lang' => 'zh-CN', 'enabled_languages' => '["zh-CN","en","ja","zh-TW"]', 'url_mode' => 'pretty',
        'html_cache_enabled' => '0', 'home_layout_active' => '0', 'home_blox_active' => '0', 'home_about_link' => '',
        'home_about_title' => '关于企业', 'home_about_content' => '为客户提供专业服务。',
        'home_about_tag_title' => '专业服务', 'home_about_tag_desc' => '品质与创新', 'home_about_button' => '了解更多',
        'home_about_title_en' => 'About our company', 'home_about_content_en' => 'Professional services for our customers.',
        'home_about_tag_title_en' => 'Professional service', 'home_about_tag_desc_en' => 'Quality and innovation', 'home_about_button_en' => 'Learn more',
        'home_about_title_ja' => '私たちについて', 'home_about_content_ja' => 'お客様に専門的なサービスを提供します。',
        'home_about_tag_title_ja' => '専門サービス', 'home_about_tag_desc_ja' => '品質と革新', 'home_about_button_ja' => '詳しく見る'];
settingModel()->saveBatch($settings);
$GLOBALS['yikai_config_runtime_overrides'] = $settings;
$section = HomeAboutContent::toSection([], 'about_1f590307e82e', getChannelBySlug('about', true));
$section['id'] = 'home_s_1';
$json = json_encode(['schema' => 1, 'sections' => [$section]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
// 夹具模拟站点已有的首页文档：按服务端可信写入落库，不走作者能力检查。
BloxFeaturePolicy::asTrustedWrite(static function () use ($json): void {
    HomeBloxDocument::saveDraft($json);
    HomeBloxDocument::publishDraft();
});
$urls = [];
// 原生繁体站点只核对画布与语言标记，不核对关于页地址
foreach ($native ? [] : ['zh-CN', 'zh-TW'] as $language) {
    $channel = getChannelBySlug('about');
    if (!is_array($channel)) {
        throw new RuntimeException('About channel missing from the seed');
    }
    // 繁体视图读简体数据：找简体那一行，按繁体出地址
    $row = channelModel()->siblingForLang((int) $channel['id'], 'zh-CN') ?? $channel;
    $withPrefix = static fn (string $url): string => langPrefix($language) !== '' && !str_starts_with($url, langPrefix($language) . '/')
        ? langPrefix($language) . $url : $url;
    $urls[$language] = [
        'href' => $withPrefix(channelUrl($row)),
        'destination' => $withPrefix(channelUrl(pagePrimaryEditTarget($row))),
    ];
}
require_once ROOT_PATH . '/includes/i18n/S2T.php';
// 繁体页面上应看到的文字：简体站点按前台同一个转换器从简体源文得出；原生繁体站就是存储值本身
$shown = static fn (string $text): string => $native ? $text : S2T::text($text);
echo json_encode(['urls' => $urls, 'source' => ['title' => $settings['home_about_title'], 'button' => $settings['home_about_button']],
    'tw' => ['title' => $shown($settings['home_about_title']), 'button' => $shown($settings['home_about_button'])],
    'converts' => !$native && S2T::available()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
