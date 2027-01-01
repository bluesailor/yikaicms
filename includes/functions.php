<?php
/**
 * Yikai CMS - 公共函数库
 *
 * PHP 8.0+
 */

declare(strict_types=1);

// 防止直接访问
if (!defined('ROOT_PATH')) {
    exit('Access Denied');
}

require_once __DIR__ . '/SessionStorage.php';
// config.php 的 session_start() 因默认会话目录不可写而失败时，改用 storage/sessions 再开（否则后台登录必报「非法请求」）
SessionStorage::recover(ROOT_PATH);
require_once __DIR__ . '/BasePath.php';     // 子目录部署：内联脚本里的站内地址在生成处补前缀
// 挂载点：后台、插件接口、表单提交等入口不经 init.php，都在这里挂上（前台 init.php 已先挂，
// 这里为空操作；根目录安装与命令行下也是空操作）
BasePath::bootstrap();
// 会话只认本站：复制出来的站点同名会话 cookie、放在同域名子目录时不互通登录（2.1.3）
SessionStorage::isolate(ROOT_PATH, BasePath::get());
require_once __DIR__ . '/SecurityHeaders.php';
// 安全头不能只靠各站私有的 config.php（安装器模板里从来没有，新装站点一个都不发）
SecurityHeaders::send();
require_once __DIR__ . '/frontend_preview.php';
require_once __DIR__ . '/http_response.php';
require_once __DIR__ . '/ThemeRuntime.php';
require_once __DIR__ . '/ThemeSettings.php';
require_once __DIR__ . '/ThemeContent.php';
require_once __DIR__ . '/security.php';   // sanitizeHtml/sanitizeSvg/zipUnsafeEntry：安全函数单一来源
require_once __DIR__ . '/Slug.php';       // generateSlug/normalizeSlugInput：URL 别名净化单一来源
require_once __DIR__ . '/ColorContrast.php';   // 品牌色写字时调到够读（WCAG AA）
require_once __DIR__ . '/SecretStore.php';     // 统一密钥存储（v2.1）：AI 密钥 / SMTP 密码等加密保存
require_once __DIR__ . '/admin_article_categories.php';   // 文章分类可由插件接管（admin_article_categories 过滤器）
require_once __DIR__ . '/i18n/LanguageRegistry.php';   // 支持哪些语言、前缀/hreflang/方向：单一来源
require_once __DIR__ . '/i18n/LanguageDomains.php';    // 语言域名模式（en.example.com 等）
require_once __DIR__ . '/i18n/LocalizedUrl.php';       // 条目各语言网址、hreflang、切换、严格翻译策略（2.0.5）
require_once __DIR__ . '/i18n/LanguageRouting.php';    // 语言前缀能否访问：探针、.htaccess 一键更新
require_once __DIR__ . '/i18n/TextDirection.php';      // Blox 的左/右按起始/结束输出（RTL 镜像）
require_once __DIR__ . '/AdminLogSanitizer.php';
require_once __DIR__ . '/FormSubmissionToken.php';
require_once __DIR__ . '/FormSubmissionNonce.php';
require_once __DIR__ . '/FormFieldContract.php';
require_once __DIR__ . '/LegacyInstallCleanup.php';
require_once __DIR__ . '/ProductIdentity.php';
require_once __DIR__ . '/SiteHealth.php';
require_once __DIR__ . '/FooterNavigation.php';
require_once __DIR__ . '/Pinyin.php';     // 汉字转拼音（slug 用），自建词库、无 vendor 依赖
require_once __DIR__ . '/HomeSettingsLanguageDefaults.php';

// ============================================================
// 全局错误自检测（装在这里而非 config.php：升级不覆盖客户的
// config.php，装这里老站升级后立即生效）
// ============================================================
require_once ROOT_PATH . '/includes/ErrorHandler.php';
ErrorHandler::install();

// ============================================================
// 主题系统
// ============================================================

/**
 * Read a declared theme content field. Theme templates still escape the returned value with e().
 */
function themeContent(string $key, string $fallback = ''): string
{
    try {
        $fields = ThemeContent::currentFields();   // 按请求缓存，模板多次调用不重复解析声明
        if (!isset($fields[$key])) {
            return $fallback;
        }
        return ThemeContent::values(currentTheme(), siteLang(), [$key => $fields[$key]])[$key] ?? $fallback;
    } catch (Throwable $error) {
        return $fallback;
    }
}

function currentTheme(): string
{
    static $theme = null;
    if ($theme === null) {
        // 市场主题可能被卸载，老数据库仍保留其 slug。运行时只认完整安装的主题，
        // 缺目录或基础壳时统一回退 default，避免拼凑 includes 模板导致前台样式半失效。
        $theme = ThemeRuntime::resolve((string) config('current_theme', 'default'), ROOT_PATH . '/themes');
    }
    return $theme;
}

/**
 * 获取主题模板文件路径
 * 优先从当前主题目录加载，回退到 includes/ 默认模板
 *
 * @param string $file 相对路径，如 'layouts/header.php', 'blocks/banner.php'
 * @return string 绝对路径
 */
function theme_path(string $file): string
{
    // 站点覆盖层（最高优先级）：overrides/{相对路径} 存在则用它。
    // 让各站在不改核心/主题文件的前提下覆盖任意模板，升级不冲突。见 overrides/README.md。
    $override = ROOT_PATH . '/overrides/' . $file;
    if (is_file($override)) {
        return $override;
    }

    $themePath = ROOT_PATH . '/themes/' . currentTheme() . '/' . $file;
    if (file_exists($themePath)) {
        return $themePath;
    }
    // 回退：layouts/ → includes/, blocks/ → includes/blocks/, partials/ → includes/partials/
    $fallback = match (true) {
        str_starts_with($file, 'layouts/') => INCLUDES_PATH . basename($file),
        str_starts_with($file, 'pages/')   => ROOT_PATH . basename($file),
        default                            => INCLUDES_PATH . $file,
    };
    return $fallback;
}

/**
 * theme_path 但带存在性校验：解析不到真实文件时返回 null（供可选模板回退）。
 */
function theme_path_optional(string $file): ?string
{
    if ($file === '') {
        return null;
    }
    $p = theme_path($file);
    return is_file($p) ? $p : null;
}

/**
 * 渲染主题化 404 页并退出。内容不存在（文章/单页/产品/栏目等）时调用，
 * 替代早先各前台控制器的 exit(纯文本)。套当前主题的 header/footer；正文模板
 * 为 partials/404.php（主题可放 themes/<主题>/partials/404.php 覆盖，缺省回退
 * includes/partials/404.php）。$message 为可选的更具体提示（如「文章不存在」）。
 *
 * @psalm-suppress UnusedVariable 本函数内变量均供 require 的主题模板使用
 */
function render404(string $message = ''): void
{
    // 扩展点：插件可据此记录 404（如 SEO 重定向管理），或据请求路径动态跳转。
    do_action('render_404', (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
    if (!headers_sent()) {
        header('HTTP/1.1 404 Not Found');
    }
    // 主题壳所需变量给安全默认，避免 header 模板里未定义告警
    $notFoundMessage  = $message !== '' ? $message : __('error_page_not_found');
    $pageTitle        = __('error_404_title');
    $seoTitle         = $pageTitle;
    $pageKeywords     = '';
    $pageDescription  = $notFoundMessage;
    $currentChannelId = 0;
    $currentId        = 0;
    $currentSlug      = '';
    // v1.26 Site Builder：已发布的 Blox 404 模板替换主题原生 404 局部（主题壳保留）；
    // 无模板/渲染失败返回 '' 走原生分支，永不空白
    $bloxNotFoundBody = class_exists('BloxErrorPageRuntime') ? BloxErrorPageRuntime::render() : '';
    require theme_path('layouts/header.php');
    if ($bloxNotFoundBody !== '') {
        echo $bloxNotFoundBody;
    } else {
        require theme_path('partials/404.php');
    }
    require theme_path('layouts/footer.php');
    exit;
}

/**
 * 列出可用的列表卡片模板（供自定义模型列表模板下拉）。
 * 扫 overrides/partials + 当前主题 partials + includes/partials 里的 *-card.php，去重。
 * 返回 ['partials/xxx-card.php' => 'xxx'] 形式（值作展示名）。
 */
function availableCardTemplates(): array
{
    $dirs = [
        ROOT_PATH . '/overrides/partials',
        ROOT_PATH . '/themes/' . currentTheme() . '/partials',
        INCLUDES_PATH . 'partials',
    ];
    $out = [];
    foreach ($dirs as $dir) {
        foreach (glob($dir . '/*-card.php') ?: [] as $f) {
            $base = basename($f);
            $key = 'partials/' . $base;
            if (!isset($out[$key])) {
                $out[$key] = preg_replace('/-card\.php$/', '', $base) ?: $base;
            }
        }
    }
    ksort($out);
    return $out;
}

/**
 * 获取主题静态资源 URL
 *
 * @param string $file 相对路径，如 'css/style.css', 'js/theme.js'
 * @return string URL 路径
 */
function theme_asset(string $file): string
{
    $theme = currentTheme();
    $path = ROOT_PATH . "/themes/{$theme}/assets/{$file}";
    if (file_exists($path)) {
        return assetVer("/themes/{$theme}/assets/{$file}");
    }
    return assetVer("/assets/{$file}");
}

/**
 * 当前主题在 theme.json 里声明的展示样式表（2.0.3）：相对主题 assets/ 目录的 .css。
 * 前台默认页头输出它们，编辑画布（整页 / 页头 / 页尾 / 弹窗 / 模板）也统一补载——
 * 主题作者只声明一处，不必再担心单独编辑页头时画布缺样式。整站导入后的 sitepack-* 别名同样适用。
 *
 * @return list<string> 带版本号的站内 URL
 */
function themeDeclaredStylesheets(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    $theme = currentTheme();
    $meta = json_decode((string) @file_get_contents(ROOT_PATH . '/themes/' . $theme . '/theme.json'), true);
    if (!is_array($meta) || !is_array($meta['stylesheets'] ?? null)) return $cache;
    if (!class_exists('ThemeValidator')) require_once ROOT_PATH . '/includes/ThemeValidator.php';
    foreach (array_slice($meta['stylesheets'], 0, 10) as $sheet) {
        if (is_string($sheet) && ThemeValidator::stylesheetPath($sheet) && is_file(ROOT_PATH . '/themes/' . $theme . '/assets/' . $sheet)) {
            $cache[] = assetVer('/themes/' . $theme . '/assets/' . $sheet);
        }
    }
    return $cache = array_values(array_unique($cache));
}

/** 声明样式表的 <link> 标签；$already 里已出现的路径（主题自己拼进 $extraCss 的）不重复输出。 */
function themeDeclaredStylesheetTags(string $already = ''): string
{
    $html = '';
    foreach (themeDeclaredStylesheets() as $url) {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($path !== '' && str_contains($already, $path)) continue;
        $html .= '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . "\n";
    }
    return $html;
}

/**
 * 获取所有已安装主题列表
 */
function getThemes(): array
{
    $themesDir = ROOT_PATH . '/themes/';
    $themes = [];
    if (!is_dir($themesDir)) return $themes;

    foreach (scandir($themesDir) as $dir) {
        if ($dir === '.' || $dir === '..') continue;
        $jsonFile = $themesDir . $dir . '/theme.json';
        if (file_exists($jsonFile)) {
            $info = json_decode(file_get_contents($jsonFile), true);
            if ($info) {
                $info['slug'] = $dir;
                $themes[] = $info;
            }
        }
    }
    // default 主题永远排第一，其余按 slug 字母序
    usort($themes, function ($a, $b) {
        if ($a['slug'] === 'default') return -1;
        if ($b['slug'] === 'default') return 1;
        return strcmp($a['slug'], $b['slug']);
    });
    return $themes;
}

// ============================================================
// 输入输出函数
// ============================================================

/**
 * XSS过滤
 */
function e(?string $str): string
{
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

/** Emit a JavaScript string literal for an inline script. HTML attributes also need e(). */
function jsString(string $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
}

/**
 * 获取GET参数
 */
function get(string $key, mixed $default = ''): mixed
{
    return isset($_GET[$key]) ? trim((string)$_GET[$key]) : $default;
}

/**
 * 获取POST参数
 */
function post(string $key, mixed $default = ''): mixed
{
    return isset($_POST[$key]) ? trim((string)$_POST[$key]) : $default;
}

/**
 * 获取请求参数（GET或POST）
 */
function input(string $key, mixed $default = ''): mixed
{
    return isset($_REQUEST[$key]) ? trim((string)$_REQUEST[$key]) : $default;
}

/**
 * 获取整数参数
 */
function getInt(string $key, int $default = 0): int
{
    return isset($_GET[$key]) ? (int)$_GET[$key] : $default;
}

/**
 * 获取POST整数参数
 */
function postInt(string $key, int $default = 0): int
{
    return isset($_POST[$key]) ? (int)$_POST[$key] : $default;
}

/**
 * 跳转URL
 * @return never
 */
function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

/**
 * JSON响应
 * @return never
 */
function json(mixed $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * 成功响应
 * @return never
 */
function success(mixed $data = [], ?string $msg = null): void
{
    // 默认参数不能调函数，所以用 null 当「未指定」的哨兵：
    // 200+ 个调用点都不传 msg，写死中文会让英/日后台每次操作都弹一句中文。
    // 显式传 '' 仍然表示「不要提示语」，行为不变。
    json(['code' => 0, 'msg' => $msg ?? __('operation_success'), 'data' => $data]);
}

/**
 * 错误响应
 * @return never
 */
function error(?string $msg = null, int $code = 1): void
{
    json(
        ['code' => $code, 'msg' => $msg ?? __('operation_failed'), 'data' => null],
        applicationErrorHttpStatus($code)
    );
}

// ============================================================
// 配置函数
// ============================================================

/**
 * 获取系统配置
 */
function config(string $key, mixed $default = ''): mixed
{
    // 首页 Blox 区块可在单次模板渲染期间覆盖内容；渲染上下文负责用 try/finally
    // 恢复该作用域，避免把区块私有内容写回全站设置或泄漏到相邻区块。
    $runtimeOverrides = $GLOBALS['yikai_config_runtime_overrides'] ?? [];
    if (is_array($runtimeOverrides) && array_key_exists($key, $runtimeOverrides)) {
        return $runtimeOverrides[$key];
    }

    // 站点配置覆盖层（最高优先级）：config/overrides.php 里 pin 的键直接返回，
    // 不落 DB、不被在线升级覆盖。用于各站固定某些设置。见 config/overrides.sample.php。
    $ov = configOverrides();
    if (array_key_exists($key, $ov)) {
        return $ov[$key];
    }
    return settingModel()->get($key, $default);
}

/**
 * Blox 头尾区域前台渲染（r6 渲染契约）。
 *
 * 无发布的头/尾模板时返回 ''——主题壳据此走原 PHP 模板（黄金对拍：
 * 未启用新能力时输出逐字节不变；逐主题接入，未接入主题天然回退）。
 * 激活裁决见 BloxAreaResolver（特异性评分，无条件模板=全站兜底）。
 *
 * 上下文来源：入口脚本作用域的 $currentChannelId / $page（经 $GLOBALS 读取），
 * 首页 = 入口为根 index.php。头尾模板与授权无关——发布后前台永远渲染
 * （已购内容不因授权过期消失，与 Blox 首页同一原则）。
 */
function bloxAreaHtml(string $area): string
{
    if (!in_array($area, ['header', 'footer'], true)) {
        return '';
    }
    $previewTemplate = BloxPublicationStatus::areaDraftPreview($area);
    // 停用仅改变前台接管状态，不取消发布或删除模板，便于随时恢复原设计。
    $areaEnabledSetting = [
        'header' => 'blox_custom_header_enabled',
        'footer' => 'blox_custom_footer_enabled',
    ][$area];
    if ($previewTemplate === null && (string) config($areaEnabledSetting, '1') !== '1') {
        return '';
    }
    try {
        if (!db()->tableExists('blox_templates')) {
            return '';
        }
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $context = [
            'home' => $script === 'index.php',
            'channel_id' => (int) ($GLOBALS['currentChannelId'] ?? 0),
            'page_id' => (int) ($GLOBALS['ykBloxPageId'] ?? 0),
            'lang' => siteLang(),
        ];
        $row = $previewTemplate;
        if ($row === null) {
            $templates = bloxTemplateModel()->publishedAreaTemplates($area);
            if ($templates === []) {
                return '';
            }
            $row = BloxAreaResolver::resolve($templates, $context);
        }
        if ($row === null) {
            return '';
        }
        $documentJson = $previewTemplate !== null
            ? (string) ($row['draft_data'] ?? '')
            : (string) ($row['published_data'] ?? '');
        $document = BloxAreaDocument::decode($area, $documentJson);
        $body = BloxFrontendEditTarget::inArea(
            $area,
            static fn (): string => BlockRenderer::render($documentJson)
        );
        if ($body === '') {
            return '';
        }
        // 企业管理员不进网页构建器：页头页尾不带编辑入口（与工具条、元素标记同一条件）
        $editUrl = !empty($_SESSION['admin_id']) && !isCleanFrontendPreview() && !isEnterpriseContentAdmin()
            ? BloxAreaEditorTarget::url($area, $context)
            : '';
        // 文档级 settings（v1 信封）：sticky 吸顶只对 header 有意义。
        // 壳层消费 settings，渲染器只管 sections——存量裸数组文档无 settings，自然不吸顶。
        return BloxAreaDocument::renderShell($area, $document['settings'], $body, '', $editUrl);
    } catch (Throwable $e) {
        error_log('[bloxAreaHtml] ' . $e->getMessage());
        return ''; // 任何异常回退旧模板，头尾故障不白屏
    }
}

function bloxPageEditorEnabled(): bool
{
    return true;
}

/**
 * Blox 全部能力的总开关。
 *
 * **2026-08-28 起不再校验授权**：Header/Footer/Popup 全站区域模板、全局命名样式、
 * Query Loop 等原「高级能力」一并对免费版开放。
 *
 * 保留函数名与调用点（13 个产品文件），是为了保住「Blox 能力是否可用」这个语义位置：
 * 日后若需重划边界只改这一处。
 *
 * 付费边界现只剩下**远程模板包下载与插件市场**（服务端 `LICENSE_MODULES` 与
 * `api/plugins/_entitlement.php` 把关），不再由本函数承担。
 */
function bloxAdvancedFeaturesEnabled(): bool
{
    return bloxPageEditorEnabled();
}

/**
 * 兼容旧版高级模块的能力入口。
 *
 * 历史高级文件会直接调用 bloxEditorEnabled()。该别名必须继续返回高级授权结果，
 * 否则客户站残留的旧全站模板模块会把免费编辑器开关误当成高级授权。
 */
function bloxEditorEnabled(): bool
{
    return bloxAdvancedFeaturesEnabled();
}

/**
 * 站点配置覆盖数组（一次性加载并缓存；无覆盖文件时为空数组，零开销）。
 */
/**
 * 本站是否接受「示例业务内容」种子。
 *
 * 安装向导取消勾选演示数据后写入 install_demo_data=0；示例内容的种子迁移
 * （解决方案 / 行业方案样例）必须据此跳过，否则新装迁移会把用户明确不要的
 * 公开案例补回站点（2026-09-17 发版前审计 F08）。
 *
 * 缺键 = 该站装于记录此开关之前，保持原有行为（允许），避免老站升级时行为突变。
 */
function demoSeedsAllowed(): bool
{
    return (string) config('install_demo_data', '1') !== '0';
}

function configOverrides(): array
{
    static $ov = null;
    if ($ov === null) {
        $file = ROOT_PATH . '/config/overrides.php';
        $ov = is_file($file) ? (array) (require $file) : [];
    }
    return $ov;
}

/**
 * 获取单个设置的出厂默认值
 */
function getDefault(string $key, mixed $fallback = ''): mixed
{
    static $defaults = null;
    if ($defaults === null) {
        $all = require ROOT_PATH . '/config/defaults.php';
        $defaults = [];
        foreach ($all as $group => $items) {
            foreach ($items as $k => $item) {
                $defaults[$k] = $item['value'];
            }
        }
    }
    return $defaults[$key] ?? $fallback;
}

/**
 * 获取默认设置（按分组或全部）
 */
function getDefaults(string $group = ''): array
{
    static $allDefaults = null;
    if ($allDefaults === null) {
        $allDefaults = require ROOT_PATH . '/config/defaults.php';
    }
    return $group ? ($allDefaults[$group] ?? []) : $allDefaults;
}

/**
 * 验证并生成 slug，处理空值和去重
 *
 * @param string $input    用户输入的 slug（可为空）
 * @param string $title    标题（用于自动生成）
 * @param string $table    数据库表名（不含前缀）
 * @param int    $excludeId 排除的记录ID（编辑时）
 */
function resolveSlug(string $input, string $title, string $table, int $excludeId = 0): string
{
    $slug = normalizeSlugInput($input);
    if ($slug === '') {
        $slug = generateSlug($title);
    }
    if ($slug === '') {
        $slug = 'item-' . time();
    }

    // 检查重复
    $where = $excludeId > 0 ? 'slug = ? AND id != ?' : 'slug = ?';
    $params = $excludeId > 0 ? [$slug, $excludeId] : [$slug];
    $exists = db()->fetchOne('SELECT id FROM ' . DB_PREFIX . $table . ' WHERE ' . $where, $params);
    if ($exists) {
        $slug = $slug . '-' . time();
    }

    return $slug;
}

// ============================================================
// 多语言函数
// ============================================================

/**
 * 获取当前语言
 * 前台使用 site_lang，后台使用 admin_lang
 * 优先级：数据库设置 > config.php 常量 > 默认 zh-CN
 */
/**
 * <html> 上的方向属性：从右到左的语言（阿拉伯语等）返回 ` dir="rtl"`（含前导空格），其余返回空串。
 * LTR 不写 dir：浏览器默认就是 ltr，现有页面输出逐字节不变。
 */
function htmlDirAttr(?string $lang = null): string
{
    return LanguageRegistry::isRtl($lang ?? getLang()) ? ' dir="rtl"' : '';
}

function getLang(): string
{
    if (defined('YK_ADMIN_DRAFT_PREVIEW') && defined('SITE_LANG')) return SITE_LANG;
    if (defined('YK_PRODUCT_NATIVE_PREVIEW') && YK_PRODUCT_NATIVE_PREVIEW === true && defined('SITE_LANG')) {
        return SITE_LANG;
    }
    static $lang = null;
    if ($lang !== null) return $lang;

    $isAdmin = str_contains($_SERVER['REQUEST_URI'] ?? '', '/admin/');

    // 登录页临时语言：用户在 /admin/login.php 点击切换器后存在 SESSION 里，
    // 没登录时也要生效（否则切换器没意义）。优先级最高，仅当 admin_lang/site_lang 都没设置时也兜底用它。
    if ($isAdmin && !empty($_SESSION['login_lang'])) {
        $lang = (string) $_SESSION['login_lang'];
        return $lang;
    }

    if (!$isAdmin && defined('SITE_LANG')) {
        // Frontend: SITE_LANG is set by init.php based on user's language selection (URL/cookie)
        $lang = SITE_LANG;
        return $lang;
    }

    // Admin or pre-init: read from database
    try {
        $settings = new SettingModel();
        if ($isAdmin) {
            $lang = $settings->get('admin_lang', '');
        }
        if (empty($lang)) {
            $lang = $settings->get('site_lang', '');
        }
    } catch (\Throwable $e) {
        // 数据库未初始化时忽略
    }

    if (empty($lang)) {
        if ($isAdmin && defined('ADMIN_LANG')) {
            $lang = ADMIN_LANG;
        } elseif (defined('SITE_LANG')) {
            $lang = SITE_LANG;
        } else {
            $lang = 'zh-CN';
        }
    }

    return $lang;
}

/**
 * 初始化语言（预留）
 */
function initLang(): void
{
}

function loadLangData(): array
{
    global $_LANG_DATA;

    if ($_LANG_DATA !== null) {
        return $_LANG_DATA;
    }

    $_LANG_DATA = langDataFor(getLang());
    return $_LANG_DATA;
}

/** 指定语言的完整文案表：目标语言 + 中文兜底 + 站点覆盖层。 */
function langDataFor(string $lang): array
{
    if (preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})?$/D', $lang) !== 1) {
        $lang = 'zh-CN';
    }
    $langFile = ROOT_PATH . '/lang/' . $lang . '.php';

    // 先加载目标语言，再用中文兜底；非汉字语言（ko、de…）在中文之上再垫一层英文——
    // 新语言包分批翻译，未译的键显示英文比显示中文好懂。
    $fallback = ROOT_PATH . '/lang/zh-CN.php';
    $fallbackData = file_exists($fallback) ? require $fallback : [];
    $englishFile = ROOT_PATH . '/lang/en.php';
    if ($lang !== 'en' && !LanguageRegistry::readsHan($lang) && file_exists($englishFile)) {
        $fallbackData = array_merge($fallbackData, require $englishFile);
    }
    $langData = ($lang !== 'zh-CN' && file_exists($langFile)) ? require $langFile : [];

    $data = array_merge($fallbackData, $langData);

    // 站点语言覆盖层（最高优先级）：lang/overrides/all.php（全语言）+ lang/overrides/{lang}.php。
    // 各站在不改核心 lang/*.php 的前提下改词/加词，升级不冲突。见 lang/overrides/README.md。
    foreach ([ROOT_PATH . '/lang/overrides/all.php', ROOT_PATH . '/lang/overrides/' . $lang . '.php'] as $ovFile) {
        if (is_file($ovFile)) {
            $ov = require $ovFile;
            if (is_array($ov) && $ov) {
                $data = array_merge($data, $ov);
            }
        }
    }

    return $data;
}

/**
 * 在后台请求里按「站点语言」渲染前台内容。
 *
 * 后台请求的 __() 使用后台界面语言；编辑器画布却要像前台一样显示页面语言的固定文案
 *（如首页「查看全部」「核心优势」等兜底文案）。回调期间临时换成 siteLang() 的文案表，
 * 结束后恢复，画布上的编辑器按钮等后台文案不受影响。两种语言相同时直接执行。
 *
 * @template T
 * @param callable(): T $render
 * @return T
 */
function withSiteLanguageStrings(callable $render): mixed
{
    return withLanguageStrings(displayLang(), $render);
}

/**
 * 回调期间 __() 按指定内容语言取文案（如英文页面的编辑器插入元素时的占位内容），结束后恢复。
 *
 * @template T
 * @param callable(): T $render
 * @return T
 */
function withLanguageStrings(string $language, callable $render): mixed
{
    global $_LANG_DATA;
    if ($language === '' || $language === getLang()) {
        return $render();
    }
    $saved = loadLangData();
    $_LANG_DATA = array_merge($saved, langDataFor($language));
    try {
        return $render();
    } finally {
        $_LANG_DATA = $saved;
    }
}

/**
 * 翻译函数
 *
 * @param string $key 翻译键
 * @param array $params 替换参数 ['name' => 'value'] 将替换 :name
 * @return string
 */
function __(string $key, array $params = []): string
{
    $data = loadLangData();
    $text = $data[$key] ?? $key;

    // 替换参数
    foreach ($params as $param => $value) {
        $text = str_replace(':' . $param, (string)$value, $text);
    }

    return $text;
}

/**
 * 并入一个插件的语言包：plugins/<slug>/lang/{当前语言}.php（缺则回落 zh-CN）。
 *
 * 为什么插件文案不进核心 lang/：市场插件独立安装、独立发版，塞进核心语言包会让它
 * 无限膨胀且永远清理不掉，`check_lang_keys` 还会要求「未安装插件的 key 也必须存在」。
 * 让插件自带译文，装了才有、卸了就走。
 *
 * key 建议加插件前缀（如 `mnsort_`），避免与核心或其它插件撞车；
 * **撞车时核心优先**——插件不许覆盖核心文案。
 */
function loadPluginLang(string $slug): void
{
    if (!preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?$/', $slug)) {
        return;
    }
    global $_LANG_DATA;
    loadLangData();                     // 先确保核心语言表已就绪

    $lang = getLang();
    $dir = ROOT_PATH . '/plugins/' . $slug . '/lang/';
    $data = [];
    foreach (array_unique(['zh-CN', $lang]) as $code) {
        $file = $dir . $code . '.php';
        if (!is_file($file)) {
            continue;
        }
        $part = require $file;
        if (is_array($part)) {
            $data = array_merge($data, $part);      // 目标语言覆盖 zh-CN 兜底
        }
    }
    if ($data === []) {
        return;
    }
    // 核心已有的 key 不被插件覆盖
    $_LANG_DATA = array_merge($data, (array) $_LANG_DATA);
}

/**
 * 多语言感知的配置读取：默认语言用 config，其他语言用语言包
 */
function configLang(string $configKey, string $langKey = ''): string
{
    if (!$langKey) $langKey = $configKey;
    // Always try {key}_{siteLang} first, regardless of whether siteLang is
    // the configured default. Base value is treated as a language-agnostic
    // fallback. Previously this branched on `siteLang() !== defaultLang`,
    // which silently returned the legacy zh-CN base when the user switched
    // the default language to ja/en — even though *_ja translations existed.
    $lang = siteLang();
    $langVal = config($configKey . '_' . $lang, '');
    if ($langVal !== '') return $langVal;
    $baseValue = (string) config($configKey, '');

    // Home settings are seeded in Chinese for backwards compatibility. When
    // an older site has no *_en/*_ja row, do not expose that factory copy on
    // a localized homepage; reuse the same synthetic fallback as the settings
    // editor. Custom values remain untouched because the resolver only treats
    // an exact factory value as a leaked seed.
    if ($baseValue !== '' && !in_array($lang, ['zh-CN', 'zh-TW'], true)) {
        $homeDefaults = function_exists('getDefaults') ? getDefaults('home') : [];
        $classFile = ROOT_PATH . '/includes/HomeSettingsLanguageDefaults.php';
        if ($homeDefaults !== [] && is_file($classFile)) {
            require_once $classFile;
            if (class_exists('HomeSettingsLanguageDefaults')
                && HomeSettingsLanguageDefaults::isLeakedFactoryValue(
                    $configKey,
                    $baseValue,
                    $lang,
                    $homeDefaults
                )) {
                $localizedDefault = HomeSettingsLanguageDefaults::localizedValue(
                    $configKey,
                    $lang,
                    $homeDefaults
                );
                if ($localizedDefault !== '') return $localizedDefault;
            }
        }
    }

    return $baseValue !== '' ? $baseValue : __($langKey);
}

/**
 * 多语言感知的 raw 配置读取（用于布尔/状态值，跟 configLang() 文本翻译不同）。
 *
 * 优先级：非默认语言时读 {key}_{lang}，没有该 setting → 回退到全局 {key}。
 * 适用：nav_home_show / nav_home_show_en / nav_home_show_ja 这种"每语言独立开关"。
 *
 *   configRawLang('nav_home_show', '1')
 *      en 访客 → 优先 'nav_home_show_en'，没设 → 'nav_home_show'，再没 → '1'
 *      zh 访客 → 直接 'nav_home_show'，没设 → '1'
 */
function configRawLang(string $configKey, string $default = ''): string
{
    // Always check the {key}_{siteLang} variant first. See configLang() for
    // why we no longer gate this on `siteLang() !== defaultLang`.
    $lang = siteLang();
    $langKey = $configKey . '_' . $lang;
    $langVal = config($langKey, null);
    if ($langVal !== null && $langVal !== '') return (string) $langVal;
    return (string) config($configKey, $default);
}

/**
 * 多语言感知的 JSON 配置读取
 * 非默认语言时优先读 {key}_{lang}，没有则回退默认
 */
function configJsonLang(string $configKey): string
{
    // Always check the {key}_{siteLang} variant first. See configLang() for
    // why we no longer gate this on `siteLang() !== defaultLang`.
    $lang = siteLang();
    $langVal = config($configKey . '_' . $lang, '');
    if ($langVal !== '') return $langVal;
    return config($configKey, '') ?: '';
}

/**
 * 站点绝对基础 URL（无尾斜杠）。
 */
function siteBaseUrl(): string
{
    // 统一收口：settingModel 对"已存在但为空"的 site_url 键返回空串（default 不生效），
    // 各页早年 config('site_url', SITE_URL) 的写法在该情况下产出相对 URL（sitemap/JSON-LD 失效）。
    // 优先级：后台设置 site_url → config.php 的 SITE_URL 常量 → 当前请求 scheme+host。
    $base = rtrim((string) config('site_url', ''), '/');
    if ($base === '' && defined('SITE_URL')) {
        $base = rtrim((string) SITE_URL, '/');
    }
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    // 子目录部署：地址里没有路径（没填、或只填了域名）时补上挂载前缀。
    // 已填了带路径的完整地址就原样尊重——那是站长明确指定的规范地址，不能再叠一层。
    $mount = BasePath::get();
    if ($mount !== '') {
        $path = (string) parse_url($base, PHP_URL_PATH);
        if ($path === '' || $path === '/') {
            $base .= $mount;
        }
    }
    // 语言域名模式：请求落在语言域名上时，本页的规范地址、JSON-LD、sitemap 都以该域名为根
    if (LanguageDomains::currentLanguage() !== null) {
        return LanguageDomains::currentOrigin();
    }
    return $base;
}

/**
 * 渲染 <link rel="alternate" hreflang> 标签 + x-default。
 *
 * 给搜索引擎告知本页存在哪些语言版本。逻辑是 URL 级（不查内容翻译表）：
 *   - 当前路径剥掉已有的 /en /ja 前缀，得到"裸路径"
 *   - 对每个启用语言生成对应的绝对 URL
 *   - x-default 指向默认语言版本
 *
 * 此版本不感知具体内容是否有该语言翻译；如果某栏目仅有中文，搜索引擎
 * 可能爬到 404。代价低、收益大；后续可升级为内容翻译感知（按
 * translation_group_id 查实际可用语言）。
 */
function renderHreflangs(): string
{
    $enabledRaw = trim((string) config('enabled_languages', ''));
    $enabled = $enabledRaw !== '' ? json_decode($enabledRaw, true) : null;
    if (!is_array($enabled) || count($enabled) < 2) return '';

    $defaultLang = (string) config('site_lang', 'zh-CN');
    $base = siteBaseUrl();

    // 当前请求 path（剥掉已有的 lang 前缀）
    $path = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if (($q = strpos($path, '?')) !== false) $path = substr($path, 0, $q);
    $path = preg_replace('#^/(' . LanguageRegistry::urlPrefixPattern() . ')(?=/|$)#', '', $path) ?? $path;
    if ($path === '') $path = '/';

    $domains = LanguageDomains::active();
    // 内容 / 产品 / 栏目详情：只列翻译组里真实存在的语言版本（2.0.5，LocalizedUrl；各版本的登记网址由它自己取）
    $entityTags = LocalizedUrl::hreflangTags();
    if ($entityTags !== null) return $entityTags;
    // 其余从登记网址进来的条目（产品分类、标签、相册、列表第 N 页）：各语言版本的网址各不相同，按登记表逐个给
    $entity = $GLOBALS['yk_route_entity'] ?? null;
    if (is_array($entity)) {
        return customRouteHreflangs(productRouteModel()->translationPaths((string) $entity['kind'], (int) $entity['id']),
            (int) ($entity['page'] ?? 1), $enabled, $defaultLang);
    }
    // 动态网址：语言在查询参数里。此前照伪静态拼成 /en/index.php（404），且丢了 yk_route
    if (isDynamicUrlMode()) {
        $requestUri = BasePath::strip((string) ($_SERVER['REQUEST_URI'] ?? '/'));
        $out = '';
        foreach ($enabled as $code) {
            if (!is_string($code) || !LanguageRegistry::has($code)) continue;
            $href = $base . LocalizedUrl::withLangQuery(LocalizedUrl::stripPrefix($requestUri), $code === $defaultLang ? '' : $code);
            $out .= '<link rel="alternate" hreflang="' . htmlspecialchars(LanguageRegistry::hreflang($code), ENT_QUOTES) . '" href="' . htmlspecialchars($href, ENT_QUOTES) . '">' . "\n";
        }
        $defaultHref = $base . LocalizedUrl::withLangQuery(LocalizedUrl::stripPrefix($requestUri), '');
        return $out . '<link rel="alternate" hreflang="x-default" href="' . htmlspecialchars($defaultHref, ENT_QUOTES) . '">' . "\n";
    }
    $out = '';
    foreach ($enabled as $code) {
        if (!is_string($code) || !LanguageRegistry::has($code)) continue;
        $prefix = $code === $defaultLang ? '' : '/' . $code;
        // 语言域名模式下各语言的根不同（主域名 / 语言域名），用完整规范地址
        $href = $domains ? LanguageDomains::originFor($code) . LanguageDomains::pathFor($code, $path) : $base . $prefix . $path;
        $out .= '<link rel="alternate" hreflang="' . htmlspecialchars(LanguageRegistry::hreflang($code), ENT_QUOTES) . '" href="' . htmlspecialchars($href, ENT_QUOTES) . '">' . "\n";
    }
    // x-default
    $defaultHref = $domains ? LanguageDomains::originFor($defaultLang) . $path : $base . $path;
    $out .= '<link rel="alternate" hreflang="x-default" href="' . htmlspecialchars($defaultHref, ENT_QUOTES) . '">' . "\n";
    return $out;
}

/**
 * AI 翻译文本字段（标题+摘要）
 */
function aiTranslateFields(string $title, string $summary, string $toLang): array
{
    $langName = availableLanguages()[$toLang] ?? $toLang;
    $translatedTitle = dictTranslateTo($title, $toLang) ?: $title;
    $translatedSummary = $summary;

    require_once ROOT_PATH . '/includes/AiService.php';
    $encryptedKey = config('ai_api_key', '');
    $aiKey = $encryptedKey ? AiService::decryptKey($encryptedKey) : '';
    if ($aiKey && ($title || $summary)) {
        $ai = new AiService(config('ai_provider', 'openai'), $aiKey, null);   // 模型跟随主 API，未填用该服务商默认（不再硬塞 gpt-4o-mini）
        $prompt = "Translate to {$langName}. Return JSON: {\"title\":\"...\",\"summary\":\"...\"}. No explanation.\n\nTitle: {$title}\nSummary: {$summary}";
        $result = $ai->chat($prompt, 'Return only valid JSON.', 0.3);
        if ($result['success']) {
            $json = json_decode(preg_replace('/^```json\s*|```\s*$/m', '', trim($result['content'] ?? '')), true);
            if ($json) {
                $translatedTitle = $json['title'] ?? $translatedTitle;
                $translatedSummary = $json['summary'] ?? $translatedSummary;
            }
        }
    }
    return ['title' => $translatedTitle, 'summary' => $translatedSummary];
}

/**
 * 查找对应语言的栏目ID（通过 translation_group_id）
 */
function findTranslatedChannelId(int $srcChannelId, string $toLang): int
{
    if ($srcChannelId <= 0) return 0;
    $srcChannel = channelModel()->find($srcChannelId);
    if (!$srcChannel) return 0;
    $chGroupId = (int)($srcChannel['translation_group_id'] ?: $srcChannel['id']);
    $target = channelModel()->queryOne(
        "SELECT id FROM " . channelModel()->tableName() . " WHERE translation_group_id = ? AND lang = ?",
        [$chGroupId, $toLang]
    );
    return $target ? (int)$target['id'] : 0;
}

/**
 * 翻译并转义输出
 */
function _e(string $key, array $params = []): string
{
    return e(__($key, $params));
}

// ============================================================
// 文件函数
// ============================================================

/**
 * 格式化文件大小
 */
/**
 * settings 表（及 defaults.php）里的 name / tip / options 是中文出厂值，
 * 后台按语言显示时优先取 lang 键，查不到才回落 DB 值——这样老库与站长自建的
 * 设置项不受影响。三个设置页共用，别再各自内联同一段三元表达式。
 *
 *   name    => setting_<key>
 *   tip     => setting_<key>_tip
 *   options => setting_opt_<key>_<value>
 */
/**
 * 预置数据（内容模型预置方案等）的多语取值：按后台语言取 <field>_<语言>，
 * 缺失按 LanguageRegistry::localizedField 的顺序回落（英文 / 中文基准）。
 * 用于「文案随语言、结构不变」的静态预置表。
 */
function presetText(array $row, string $field): string
{
    return LanguageRegistry::localizedField($row, $field, getLang());
}

function settingLabel(string $key, string $fallback = ''): string
{
    $langKey = 'setting_' . $key;
    $val = __($langKey);
    return $val !== $langKey ? $val : $fallback;
}

function settingTip(string $key, string $fallback = ''): string
{
    $langKey = 'setting_' . $key . '_tip';
    $val = __($langKey);
    return $val !== $langKey ? $val : $fallback;
}

function settingOptionLabel(string $key, string $value, string $fallback = ''): string
{
    $langKey = 'setting_opt_' . $key . '_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $value);
    $val = __($langKey);
    return $val !== $langKey ? $val : $fallback;
}

/**
 * 后台品牌名（左上角 Logo / 页面标题 / 页脚版权）。
 * admin_title 仍是出厂默认「后台管理」时按后台语言本地化（en=Admin Panel、
 * ja=管理画面）；管理员自定义过则原样显示；为空回落站点名。
 * 头部与页脚必须共用本函数——曾出现头部已本地化而页脚仍直读 config 的分叉。
 * 自定义品牌限注册码授权站点；未授权时显示出厂品牌（见 adminBrandingCustomizable）。
 */
/**
 * 官网「栏目页 404 与伪静态配置」帮助页（按后台语言）。
 * 控制台的新站伪静态提醒与站点体检页都指向它；顶栏帮助图标另指使用教程（见 header.php）。
 */
function adminHelpUrl(): string
{
    return match ((string) config('admin_lang', getLang())) {
        'en' => 'https://www.yikaicms.com/en/#help',
        'ja' => 'https://www.yikaicms.com/ja/#help',
        default => 'https://www.yikaicms.com/docs.php#deploy-nginx',
    };
}

function adminBrandName(): string
{
    if (!adminBrandingCustomizable()) {
        return ADMIN_BRAND_DEFAULT_NAME;
    }
    $brand = trim((string) config('admin_title', ''));
    if ($brand === '后台管理') {
        return __('admin_title_default');
    }
    return $brand !== '' ? $brand : (string) config('site_name', 'YikaiCMS');
}

if (!defined('ADMIN_BRAND_DEFAULT_NAME')) {
    define('ADMIN_BRAND_DEFAULT_NAME', 'Yikai CMS');
    /** 后台品牌四项设置（独立页 admin/admin_brand.php 维护，基本设置页不再显示）。 */
    define('ADMIN_BRAND_SETTING_KEYS', ['admin_title', 'admin_copyright', 'admin_logo', 'admin_logo_max_height']);
}

/**
 * 当前站点能否使用自定义后台品牌：限注册码授权（有效或持有付费模块）。
 * 同一请求内 license() 已做缓存，头部 / 页脚多次调用不重复校验。
 */
function adminBrandingCustomizable(): bool
{
    return function_exists('license_allows_admin_branding') && license_allows_admin_branding();
}

/** 后台侧栏 Logo 地址；未授权或未设置返回空串（显示文字品牌）。 */
function adminBrandLogoUrl(): string
{
    return adminBrandingCustomizable() ? SiteAsset::availableUrl((string) config('admin_logo', '')) : '';
}

/** 后台页脚自定义版权；未授权或未设置返回空串（显示默认 © 年份 品牌名）。 */
function adminBrandCopyright(): string
{
    return adminBrandingCustomizable() ? trim((string) config('admin_copyright', '')) : '';
}

/**
 * 价格显示：货币符号与小数位随站点语言（lang 键 currency_symbol / currency_decimals）。
 * 多语言站点产品是 per-lang 行，各语言版本价格由站长按对应币种填写——
 * 本函数只管展示（zh ¥2位 / en \$2位 / ja ¥0位——日元无辅币），不做汇率换算。
 */
function formatPrice(float|int|string $price): string
{
    // 站点设置优先，语言包默认兜底。
    //   语言默认（zh ¥2位 / en $2位 / ja ¥0位）对多数站点够用，但「英文站 = 美元」
    //   并不成立——菲律宾站要 ₱、欧洲站要 €。所以给一个站点级覆盖：
    //   产品设置里填了就用填的，留空则回到语言默认。
    //   configRawLang 让覆盖本身也能按语言分设（currency_symbol_en 等），
    //   多语言站可以中文版 ¥、英文版 $ 各自成立。
    $symbol = trim(configRawLang('currency_symbol', ''));
    if ($symbol === '') {
        $symbol = __('currency_symbol');
    }
    $decimalsRaw = trim(configRawLang('currency_decimals', ''));
    $decimals = $decimalsRaw !== '' ? (int) $decimalsRaw : (int) __('currency_decimals');
    $decimals = max(0, min(4, $decimals));

    return e($symbol) . number_format((float) $price, $decimals);
}

function formatFileSize(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    } elseif ($bytes < 1048576) {
        return round($bytes / 1024, 2) . ' KB';
    } elseif ($bytes < 1073741824) {
        return round($bytes / 1048576, 2) . ' MB';
    } else {
        return round($bytes / 1073741824, 2) . ' GB';
    }
}

// ============================================================
// 栏目函数
// ============================================================

/**
 * 获取栏目列表
 */
function getChannels(int $parentId = 0, bool $isNav = true): array
{
    if ($parentId < 0) {
        $conds = ['status' => 1];
        if ($isNav) $conds['is_nav'] = 1;
        return channelModel()->where($conds);
    }
    return channelModel()->getByParent($parentId, true, $isNav);
}

/**
 * 获取导航栏目（带子栏目）
 */
function getNavChannels(): array
{
    // 一页里页头、手机抽屉、页脚等各取一次导航：只读请求内按语言记住（见 readOnlyWebRequest）
    static $memo = [];
    if (!readOnlyWebRequest()) return channelModel()->getNav();
    return $memo[siteLang()] ??= channelModel()->getNav();
}

/**
 * 默认导航树：在栏目投影中按后台保存的位置插入“首页”虚拟项。
 * 菜单组是完全自定义的数据源，不经过这里。
 *
 * @param array<int,array<string,mixed>>|null $channels
 * @return array<int,array<string,mixed>>
 */
function getDefaultNavigation(?array $channels = null): array
{
    $channels ??= getNavChannels();
    $byToken = [];
    foreach ($channels as $channel) {
        if (!is_array($channel) || !empty($channel['_is_home'])) {
            continue;
        }
        $byToken[(string) ((int) ($channel['id'] ?? 0))] = $channel;
    }

    $ordered = [];
    $homeVisible = configRawLang('nav_home_show', '1') !== '0';
    $home = [
        'id' => 0,
        'parent_id' => 0,
        'name' => configLang('nav_home_text', 'nav_home'),
        'slug' => '',
        'type' => 'link',
        'link_url' => langPrefix() . '/',
        'link_target' => '_self',
        '_url' => langPrefix() . '/',
        '_is_home' => true,
        'children' => [],
    ];

    $sequence = json_decode(configRawLang('nav_root_order', ''), true);
    $sequence = is_array($sequence) ? array_values(array_unique(array_map('strval', $sequence))) : [];
    if ($sequence === []) {
        $sequence[] = 'home';
    }

    foreach ($sequence as $token) {
        if ($token === 'home') {
            if ($homeVisible) {
                $ordered[] = $home;
            }
            continue;
        }
        if (isset($byToken[$token])) {
            $ordered[] = $byToken[$token];
            unset($byToken[$token]);
        }
    }
    foreach ($byToken as $channel) {
        $ordered[] = $channel;
    }
    if ($homeVisible && !in_array('home', $sequence, true)) {
        $ordered[] = $home;
    }

    return $ordered;
}

/**
 * 获取栏目树
 */
function getChannelTree(int $parentId = 0): array
{
    return channelModel()->getTree($parentId);
}

/**
 * 获取单个栏目
 */
function getChannel(int $id): ?array
{
    if (defined('YK_ADMIN_DRAFT_PREVIEW') && !empty($_SESSION['admin_id'])) return adminPreviewLocalizedChannel(channelModel()->find($id));
    // 同一页里同一栏目会被反复取（面包屑、侧栏、菜单里每个单页子栏目的父级别名）：只读的网页请求（GET）内记住结果。
    // 会写栏目的请求（POST）与命令行（测试、导入工具）照旧每次查，免得读到改之前的值
    static $memo = [];
    $cacheable = readOnlyWebRequest();
    if ($cacheable && array_key_exists($id, $memo)) return $memo[$id];
    $row = channelModel()->findWhere(['id' => $id, 'status' => 1]);
    if ($cacheable) $memo[$id] = $row;
    return $row;
}

/** 只读的网页请求（GET / HEAD，非命令行）：请求内可以记住查过的栏目等结构数据（2.0.5 性能回归）。 */
function readOnlyWebRequest(): bool
{
    return PHP_SAPI !== 'cli' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);
}

/**
 * 通过slug获取栏目
 */
function getChannelBySlug(string $slug, bool $langAware = false): ?array
{
    if ($langAware) {
        return adminPreviewLocalizedChannel(channelModel()->findBySlugLang($slug));
    }
    return channelModel()->findBySlug($slug);
}

/**
 * 获取子栏目ID列表（包含自身）
 */
function getChildChannelIds(int $channelId): array
{
    return channelModel()->getChildIds($channelId);
}

/**
 * 获取当前语言对应的 URL 前缀。
 *
 * 默认语言（site_lang）返回空串；其它语言返回 "/en"、"/ja" 等。
 * .htaccess 已经把 /en/foo → /foo?_lang=en 在入站侧剥离；
 * 这里负责出站侧把前缀加回去，让站内链接保持当前语言上下文。
 */
function langPrefix(?string $lang = null): string
{
    $lang ??= displayLang();
    $defaultLang = (string) config('site_lang', 'zh-CN');
    if ($lang === $defaultLang) return '';
    // 语言域名模式：正在该语言自己的域名上时不带前缀（en.example.com/news.html）。
    // 在别的主机上仍给 /en 前缀——编辑器存进页面的链接因此保持可移植，访问时由跳转与输出改写送到语言域名。
    $host = LanguageDomains::hostFor($lang);
    if ($host !== null && LanguageDomains::currentLanguage() === $lang) return '';
    return '/' . $lang;
}

/**
 * 待执行的数据库迁移条数（0 = 库结构与代码同步）。
 * 用于「文件已升级、数据库未升级」中间态的全局检测；调用方应自行做缓存
 * （后台用 sidebarPendingMigrationsCount() 的缓存，迁移结束时由 Migrator::endRun() 失效，避免每页全量探测）。
 */
function pendingMigrationsCount(): int
{
    require_once ROOT_PATH . '/includes/Migrator.php';
    $n = 0;
    try {
        foreach (Migrator::loadAll() as $m) {
            if (!Migrator::isApplied($m)) {
                $n++;
            }
        }
    } catch (\Throwable $e) {
        return 0;   // 探测失败不打扰页面（升级页会给出准确状态）
    }
    return $n;
}

/**
 * 侧栏「待执行迁移」角标用的计数：「已全部执行」的结论按迁移文件指纹缓存。
 *
 * 全量探测要逐个迁移查库结构（一页后台实测约 90 条 information_schema 查询），
 * 结构同步后结论几乎不变。指纹 = 版本号 + 迁移文件名与修改时间：升级带来新迁移或改动迁移时
 * 立即重新探测。「已全部执行」缓存一小时（兼顾数据库被还原这类少见情况）；有待执行迁移时
 * 只缓存一分钟——迁移有多个执行入口，不逐个清缓存，执行后角标最多一分钟内消失。
 * 升级页仍直接用 pendingMigrationsCount() 做实时判定。
 */
function sidebarPendingMigrationsCount(): int
{
    $signature = [];
    foreach (glob(ROOT_PATH . '/migrations/*.php') ?: [] as $file) {
        $signature[] = basename($file) . ':' . (int) @filemtime($file);
    }
    $fingerprint = hash('sha256', (defined('CMS_VERSION') ? CMS_VERSION : '') . '|' . implode(',', $signature));
    $cached = cacheGet('sidebar_pending_migrations');
    if (is_array($cached) && ($cached['fingerprint'] ?? null) === $fingerprint && is_int($cached['count'] ?? null)) {
        return $cached['count'];
    }
    $count = pendingMigrationsCount();
    cacheSet('sidebar_pending_migrations', ['fingerprint' => $fingerprint, 'count' => $count], $count === 0 ? 3600 : 60);
    return $count;
}

/**
 * 栏目列表显示元素配置（list_options 列，JSON 数组存勾选显示的元素键）。
 * 返回 null = 未配置/列不存在 → 全部显示（向后兼容）。
 * 元素键：cover / summary / author / date / views / channel
 */
function channelListOptions(array $channel): ?array
{
    $raw = (string) ($channel['list_options'] ?? '');
    if ($raw === '') {
        return null;
    }
    $d = json_decode($raw, true);
    return is_array($d) ? array_values(array_map('strval', $d)) : null;
}

/** 列表卡片是否显示某元素（$opts 来自 channelListOptions()；null = 全显示）。 */
function listShowEl(?array $opts, string $el): bool
{
    return $opts === null || in_array($el, $opts, true);
}

/**
 * 获取栏目URL（SEO友好）
 */
function urlMode(): string
{
    return (string) config('url_mode', 'pretty') === 'query' ? 'query' : 'pretty';
}

function isDynamicUrlMode(): bool
{
    return urlMode() === 'query';
}

/**
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function dynamicRouteQuery(string $route, array $params = [], ?string $lang = null): array
{
    $query = ['yk_route' => $route];
    foreach ($params as $key => $value) {
        if ($value !== null && $value !== '' && $value !== false) $query[$key] = $value;
    }
    $defaultLang = (string) config('site_lang', 'zh-CN');
    $targetLang = $lang ?? displayLang();
    if ($targetLang !== '' && $targetLang !== $defaultLang) $query['lang'] = $targetLang;
    return $query;
}

/** @param array<string,mixed> $params */
function dynamicUrl(string $route, array $params = [], ?string $lang = null): string
{
    $query = dynamicRouteQuery($route, $params, $lang);
    return '/index.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

function dynamicFormAction(string $prettyAction): string
{
    return isDynamicUrlMode() ? '/index.php' : $prettyAction;
}

/** @param array<string,mixed> $params */
function dynamicFormHiddenInputs(string $route, array $params = [], ?string $lang = null): string
{
    if (!isDynamicUrlMode()) return '';

    $html = '';
    foreach (dynamicRouteQuery($route, $params, $lang) as $name => $value) {
        $html .= '<input type="hidden" name="' . htmlspecialchars((string) $name, ENT_QUOTES)
            . '" value="' . htmlspecialchars((string) $value, ENT_QUOTES) . '">';
    }
    return $html;
}

function dynamicUrlIfEnabled(string $route, array $params = []): ?string
{
    return isDynamicUrlMode() ? dynamicUrl($route, $params) : null;
}

function searchUrl(string $keyword = '', string $type = 'all', int $page = 1): string
{
    $params = [];
    if ($keyword !== '') $params['keyword'] = $keyword;
    if ($type !== '' && $type !== 'all') $params['type'] = $type;
    if ($page > 1) $params['page'] = $page;
    $dynamic = dynamicUrlIfEnabled('search', $params);
    if ($dynamic !== null) return $dynamic;
    $url = langPrefix() . '/search.php';
    return $params === [] ? $url : $url . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function channelUrl(array $channel): string
{
    if ($channel['type'] === 'link') {
        return e($channel['link_url']);
    }

    $slug = (string) ($channel['slug'] ?? '');
    $id = (int) ($channel['id'] ?? 0);
    $type = (string) ($channel['type'] ?? 'list');
    if (isDynamicUrlMode()) {
        if ($type === 'page') {
            if ($slug === '') return dynamicUrl('page', ['id' => $id]);
            $params = ['slug' => $slug];
            if (!empty($channel['parent_id'])) {
                $parent = getChannel((int) $channel['parent_id']);
                if ($parent && !empty($parent['slug'])) $params['parent'] = (string) $parent['slug'];
            }
            return dynamicUrl('page', $params);
        }
        if ($type === 'product') {
            $isRoot = (int) ($channel['parent_id'] ?? 0) === 0;
            return dynamicUrl('product_list', !$isRoot && $slug !== '' ? ['cat' => $slug] : []);
        }
        if ($type === 'download') {
            $isRoot = (int) ($channel['parent_id'] ?? 0) === 0;
            return dynamicUrl('download_list', !$isRoot && $slug !== '' ? ['cat' => $slug] : []);
        }
        return dynamicUrl('list', $slug !== '' ? ['slug' => $slug] : ['id' => $id]);
    }
    return channelPrettyUrl($channel);
}

function channelPrettyUrl(array $channel): string
{
    if (($channel['type'] ?? '') === 'link') {
        return (string) ($channel['link_url'] ?? '');
    }
    // 登记网址（WordPress 迁移等）优先，与 productPrettyUrl 一致
    $custom = productRouteModel()->pathFor('channel', (int) ($channel['id'] ?? 0));
    return $custom !== '' ? viewLangPath($custom) : channelDefaultPrettyUrl($channel);
}

/**
 * 某行数据（栏目 / 内容 / 产品）自己的语言前缀：站点地图、语言切换等一次列出多种语言时，
 * 英文行要带 /en（此前一律按当前显示语言，英文条目在站点地图里指向了中文页）。
 * 行没带 lang、或该语言没在「已启用语言」里明确列出时，按当前显示语言（老库列默认可能残留错值）。
 */
function rowLangPrefix(array $row): string
{
    $lang = (string) ($row['lang'] ?? '');
    // 繁体视图渲染简体数据：简体行用当前（/zh-TW）前缀，否则链接与跳转会丢掉繁体
    if ($lang === '' || $lang === displayLang() || $lang === siteLang()) return langPrefix();
    $enabled = json_decode((string) config('enabled_languages', ''), true);
    return is_array($enabled) && in_array($lang, $enabled, true) ? langPrefix($lang) : langPrefix();
}

/**
 * 登记网址存的是数据行（简体）的地址；繁体视图（zh-TW 渲染 zh-CN 数据）下补上当前的 /zh-TW 前缀，
 * 不然繁体页面上的链接会跳回简体站。其它语言视图下原样返回。
 */
function viewLangPath(string $path): string
{
    if (displayLang() === siteLang()) return $path;
    $prefix = langPrefix();
    return $prefix === '' || $path === $prefix || str_starts_with($path, $prefix . '/') ? $path : $prefix . $path;
}

/** 栏目不看登记网址时的默认美化地址（/{slug}.html 等）；登记网址冲突检查用它。 */
function channelDefaultPrettyUrl(array $channel): string
{

    $prefix = rowLangPrefix($channel);
    $slug = (string) ($channel['slug'] ?? '');
    if ($slug === '') {
        if ($channel['type'] === 'page') {
            return $prefix . '/page/' . $channel['id'] . '.html';
        } else {
            return $prefix . '/list/' . $channel['id'] . '.html';
        }
    }
    // 新别名经 normalizeSlugInput 已是 a-z0-9-，转义对它们是恒等变换；
    // 但存量库里留着中文/空格别名，不转义会直接产出坏链接（sitemap 与页面同源）。
    $slug = rawurlencode($slug);

    if ($channel['type'] === 'page') {
        if (!empty($channel['parent_id'])) {
            // 导航树已带上父级别名（ChannelModel::getNav），没有才查
            $parentSlug = (string) ($channel['_parent_slug'] ?? ((getChannel((int) $channel['parent_id']) ?? [])['slug'] ?? ''));
            if ($parentSlug !== '') {
                return $prefix . '/' . rawurlencode($parentSlug) . '/' . $slug . '.html';
            }
        }
        return $prefix . '/' . $slug . '.html';
    } else {
        return $prefix . '/' . $slug . '.html';
    }
}

/**
 * 生成栏目分页的动态 URL；漂亮 URL 由调用方保留既有拼接规则。
 * @param array<string,mixed> $params
 */
function dynamicChannelPageUrl(array $channel, int $page = 1, array $params = []): ?string
{
    if (!isDynamicUrlMode()) return null;
    $type = (string) ($channel['type'] ?? 'list');
    $slug = (string) ($channel['slug'] ?? '');
    if ($type === 'product') {
        $route = 'product_list';
        if ((int) ($channel['parent_id'] ?? 0) !== 0 && $slug !== '') $params['cat'] = $slug;
    } elseif ($type === 'download') {
        $route = 'download_list';
        if ((int) ($channel['parent_id'] ?? 0) !== 0 && $slug !== '') $params['cat'] = $slug;
    } else {
        $route = 'list';
        if ($slug !== '') $params['slug'] = $slug;
        else $params['id'] = (int) ($channel['id'] ?? 0);
    }
    if ($page > 1) $params['page'] = $page;
    return dynamicUrl($route, $params);
}

// ============================================================
// 内容函数
// ============================================================

/**
 * 获取内容列表
 */
function getContents(int $channelId = 0, int $limit = 10, int $offset = 0, array $where = []): array
{
    return contentModel()->getList($channelId, $limit, $offset, $where);
}

/**
 * 获取内容总数
 */
function getContentsCount(int $channelId = 0, array $where = []): int
{
    return contentModel()->getCount($channelId, $where);
}

/**
 * 获取单条内容
 */
function getContent(int $id): ?array
{
    return contentModel()->getPublished($id);
}

/**
 * 增加内容浏览量
 */
function addContentViews(int $id): int
{
    return contentModel()->incrementViews($id);
}

/**
 * 增加下载次数
 */
function addDownloadCount(int $id): int
{
    return contentModel()->incrementDownloads($id);
}

/**
 * 草稿预览 token：签入内容 ID、管理员 ID 与时间片，**仅签发者本人**可用。
 *
 * 有效期 2 小时（跨时间片时向前兼容 1 片，避免整点前后失效）。
 * 未登录或换个管理员账号都验不过——草稿不会因为链接外泄而公开。
 */
function contentPreviewToken(int $contentId, ?int $adminId = null, int $slot = 0): string
{
    $adminId = $adminId ?? (int) ($_SESSION['admin_id'] ?? 0);
    $bucket  = (int) floor(time() / 7200) + $slot;
    $secret  = defined('ENCRYPT_KEY') ? ENCRYPT_KEY : 'yk_fallback';
    return $adminId . '-' . substr(hash_hmac('sha256', $contentId . '|' . $adminId . '|' . $bucket, $secret), 0, 24);
}

/** 校验草稿预览 token（当前时间片或上一片） */
function contentPreviewTokenValid(int $contentId, string $token): bool
{
    if ($token === '' || !str_contains($token, '-')) {
        return false;
    }
    [$adminId] = explode('-', $token, 2);
    $adminId = (int) $adminId;
    if ($adminId <= 0 || $adminId !== (int) ($_SESSION['admin_id'] ?? 0)) {
        return false;   // 仅本人可见：必须是同一个已登录管理员
    }
    foreach ([0, -1] as $slot) {
        if (hash_equals(contentPreviewToken($contentId, $adminId, $slot), $token)) {
            return true;
        }
    }
    return false;
}

/**
 * 获取内容URL（SEO友好）
 */
/**
 * 站点图标地址；没有就返回空串（调用方据此**整条省略** <link rel="icon">）。
 *
 * 为什么不再无脑回落 '/favicon.ico'：favicon.ico 曾随安装包发到网站根目录，于是
 *   · 手动 FTP 升级会把客户自己的图标盖回出厂值（图标工坊「一键应用到本站」
 *     写的就是这个文件，被盖掉等于插件白用）；
 *   · 在线升级为此不得不把它列进 UO_EXCLUDES 特殊照顾。
 * 根治办法是**不随包发**（WordPress 等 CMS 也不在根目录放 favicon.ico）。
 * 但老站点根目录已经有这个文件，直接改成「没设置就不输出」会让它们凭空丢图标，
 * 所以这里多做一次存在性判断：文件在就继续用，新装站点则安静地不输出。
 */
function siteFaviconUrl(): string
{
    $set = trim((string) config('site_favicon', ''));
    if ($set !== '') {
        $available = SiteAsset::availableUrl($set);
        if ($available !== '') {
            return $available;
        }
    }
    return is_file(ROOT_PATH . '/favicon.ico') ? '/favicon.ico' : '';
}

function contentUrl(array $content): string
{
    // 缺 type 是「查询没 select c.type」造成的静默错误：本函数会漏掉文章分支，
    // 生成 /{栏目}/{slug}.html 这种 404 地址。这类问题已经出现过三次
    //   v1.13.3 ContentModel::getPrev/getNext/getRelated（详情页上下篇）
    //   StaticHtml::enumerate（静态生成两个页面失败）
    //   sitemap.php（提交给搜索引擎的是 404 地址）+ search.php（type 被别名成 _type）
    // 而三次都是「页面看起来正常、点进去才 404」，很难被发现。开发期直接报出来。
    if (!array_key_exists('type', $content) && defined('DEBUG') && DEBUG) {
        error_log('contentUrl(): 传入的内容行缺少 type 字段，文章链接会退化成 404 地址。'
            . '检查取数的 SELECT 是否漏了 c.type。id=' . (string) ($content['id'] ?? '?'));
    }

    $slug = (string) ($content['slug'] ?? '');
    $channelType = (string) ($content['channel_type'] ?? '');
    $id = (int) ($content['id'] ?? 0);
    $safeSlug = preg_match('/^[a-z0-9_-]+$/', $slug) === 1 ? $slug : '';
    if (!isDynamicUrlMode()) return contentPrettyUrl($content);

    // 下载类型使用 /download/detail/{id}.html
    if ($channelType === 'download') {
        return dynamicUrl('download', $safeSlug !== '' ? ['slug' => $safeSlug] : ['id' => $id]);
    }

    // 案例类型使用 /case/{slug}.html 或 /case/{id}.html
    if ($channelType === 'case') {
        return dynamicUrl('case', $safeSlug !== '' ? ['slug' => $safeSlug] : ['id' => $id]);
    }

    // 文章类型固定走 /news/article/{slug|id}.html —— 与 .htaccess / nginx 的
    // 文章路由和 article.php 一致。此前落到下方「栏目别名/内容别名」分支，
    // 而该形态被单页通用规则吃掉（→ page.php），有别名的文章一律 404；
    // 前台各处（news.php、首页栏目区块）曾各自硬编码绕开本函数，现统一由此出。
    // 注意按内容自身的 type 判断：新闻子栏目的 channel_type 是 'list'，不是 'article'
    if (($content['type'] ?? '') === 'article') {
        return dynamicUrl('article', $safeSlug !== '' ? ['slug' => $safeSlug] : ['id' => $id]);
    }

    // 自定义模型：/<url_prefix>/<slug>.html（url_prefix 空则用 model_key），
    // 跨栏目统一干净 URL；prefixMap 进程内缓存，不重复查库。
    if ($channelType !== '' && !empty($slug)) {
        $pmap = contentModelModel()->prefixMap();
        if (isset($pmap[$channelType])) {
            return dynamicUrl('detail', ['id' => $id]);
        }
    }

    return dynamicUrl('detail', ['id' => $id]);
}

/**
 * 新闻栏目（null）或新闻分类的链接：登记网址优先，否则 /news.html、/news/{分类}.html（带语言前缀）。
 * news.php 的页签、搜索、分页与文章面包屑都从这里出，此前各处写死且漏了语言前缀。
 * @param array<string,mixed>|null $category
 */
function newsChannelUrl(?array $category): string
{
    $slug = (string) ($category['slug'] ?? '');
    if (isDynamicUrlMode()) return dynamicUrl('news', $slug !== '' ? ['cat' => $slug] : []);
    static $newsIds = [];   // 每种语言查一次新闻栏目
    $id = $category !== null ? (int) ($category['id'] ?? 0)
        : ($newsIds[siteLang()] ??= (int) ((getChannelBySlug('news', true) ?: [])['id'] ?? 0));
    $custom = productRouteModel()->pathFor('channel', $id);
    if ($custom !== '') return viewLangPath($custom);
    return langPrefix() . ($slug !== '' ? '/news/' . rawurlencode($slug) . '.html' : '/news.html');
}

function contentPrettyUrl(array $content): string
{
    // 登记网址（WordPress 迁移等）优先，与 productPrettyUrl 一致
    $custom = productRouteModel()->pathFor('content', (int) ($content['id'] ?? 0));
    return $custom !== '' ? viewLangPath($custom) : contentDefaultPrettyUrl($content);
}

/** 内容不看登记网址时的默认美化地址（/news/article/{slug}.html 等）。 */
function contentDefaultPrettyUrl(array $content): string
{
    $prefix = rowLangPrefix($content);
    // 存量别名可能含中文/空格（新别名经 normalizeSlugInput 后转义是恒等变换）——
    // 不转义会产出坏链接，且 sitemap 与页面链接同源于此
    $slug = rawurlencode((string) ($content['slug'] ?? ''));
    $channelSlug = rawurlencode((string) ($content['channel_slug'] ?? ''));
    $channelType = (string) ($content['channel_type'] ?? '');
    $id = (int) ($content['id'] ?? 0);

    if ($channelType === 'download') {
        return $prefix . '/download/detail/' . $id . '.html';
    }
    if ($channelType === 'case') {
        return $prefix . '/case/' . ($slug !== '' ? $slug : $id) . '.html';
    }
    if (($content['type'] ?? '') === 'article') {
        return $prefix . '/news/article/' . ($slug !== '' ? $slug : $id) . '.html';
    }
    if ($channelType !== '' && $slug !== '') {
        $prefixMap = contentModelModel()->prefixMap();
        if (isset($prefixMap[$channelType])) {
            return $prefix . '/' . $prefixMap[$channelType] . '/' . $slug . '.html';
        }
    }
    if ($slug !== '' && $channelSlug !== '') {
        return $prefix . '/' . $channelSlug . '/' . $slug . '.html';
    }
    return $prefix . '/detail/' . $id . '.html';
}

/**
 * 获取招聘职位URL
 */
function jobUrl(array $job): string
{
    if (isDynamicUrlMode()) return dynamicUrl('job', ['id' => (int) ($job['id'] ?? 0)]);
    return langPrefix() . '/job/' . $job['id'] . '.html';
}

// ============================================================
// 产品管理
// ============================================================

/**
 * 获取产品分类的子分类ID列表（包含自身）
 */
function getChildProductCategoryIds(int $categoryId): array
{
    return productCategoryModel()->getChildIds($categoryId);
}

/**
 * 获取产品列表
 */
function getProducts(int $categoryId = 0, int $limit = 10, int $offset = 0, array $where = []): array
{
    return productModel()->getList($categoryId, $limit, $offset, $where);
}

/**
 * 获取产品数量
 */
function getProductsCount(int $categoryId = 0, array $where = []): int
{
    return productModel()->getCount($categoryId, $where);
}

/**
 * 获取单个产品
 */
function getProduct(int $id): ?array
{
    return productModel()->getPublished($id);
}

/**
 * 增加产品浏览量
 */
function addProductViews(int $id): int
{
    return productModel()->incrementViews($id);
}

/**
 * 获取产品URL（SEO友好）
 */
function productUrl(array $product): string
{
    $slug = (string) ($product['slug'] ?? '');
    if (isDynamicUrlMode()) {
        $safeSlug = preg_match('/^[a-z0-9_-]+$/', $slug) === 1 ? $slug : '';
        return dynamicUrl('product', $safeSlug !== '' ? ['slug' => $safeSlug] : ['id' => (int) ($product['id'] ?? 0)]);
    }
    return productPrettyUrl($product);
}

function productPrettyUrl(array $product): string
{
    $custom = productRouteModel()->pathFor('product', (int) ($product['id'] ?? 0));
    return $custom !== '' ? viewLangPath($custom) : productDefaultPrettyUrl($product);
}

/** 产品不看登记网址时的默认美化地址（/product/{分类}/{slug}.html；没有分类或别名时用 ID，/product/{id}.html）。 */
function productDefaultPrettyUrl(array $product): string
{
    $prefix = rowLangPrefix($product);
    // 同 channelPrettyUrl/contentPrettyUrl：存量别名可能需要转义
    $slug = rawurlencode((string) ($product['slug'] ?? ''));
    $categorySlug = rawurlencode((string) ($product['category_slug'] ?? ''));
    if ($slug !== '' && $categorySlug !== '') {
        return $prefix . '/product/' . $categorySlug . '/' . $slug . '.html';
    }
    return $prefix . '/product/' . (int) ($product['id'] ?? 0) . '.html';
}

/**
 * 获取产品分类
 */
function getProductCategory(int $id): ?array
{
    return productCategoryModel()->findWhere(['id' => $id, 'status' => 1]);
}

/**
 * 获取产品分类列表
 */
function getProductCategories(int $parentId = 0): array
{
    return productCategoryModel()->where(['parent_id' => $parentId, 'status' => 1]);
}

/**
 * 首页「产品分类树」版块数据：一级分类 + 一层子级，统一成 [name,url,children]。
 *
 * 数据源自动适配：常规站取 product_categories 树；该表为空（或无一级分类）时，
 * 回退 product 型栏目树——兼容「子栏目即分类」拓扑（ShopEx 等迁移站）。
 *
 * @return array<int, array{name:string,url:string,children:array<int, array{name:string,url:string}>}>
 */
function homeProductCategoryTree(int $limit = 30, int $subLimit = 20): array
{
    $out = [];
    // 语言过滤：product_categories 是分语言存行的，getProductCategories() 不过滤，
    // 直接用会把三语同名分类并排列出来。
    $pcWhere = static function (int $parentId): array {
        $cond = ['parent_id' => $parentId, 'status' => 1];
        if (function_exists('isMultiLangEnabled') && isMultiLangEnabled('product_categories')) {
            $cond['lang'] = siteLang();
        }
        return productCategoryModel()->where($cond, 'sort_order ASC, id ASC');
    };
    try {
        foreach ($pcWhere(0) as $cat) {
            $children = [];
            foreach ($pcWhere((int) $cat['id']) as $sub) {
                $children[] = ['name' => (string) $sub['name'], 'url' => productCategoryUrl($sub)];
                if (count($children) >= $subLimit) break;
            }
            $out[] = ['name' => (string) $cat['name'], 'url' => productCategoryUrl($cat), 'children' => $children];
            if (count($out) >= $limit) break;
        }
        if ($out) {
            return $out;
        }
        // 回退：product 型栏目树（子栏目即分类）
        $root = channelModel()->findWhere(['type' => 'product', 'parent_id' => 0, 'lang' => siteLang(), 'status' => 1]);
        if (!$root) {
            return [];
        }
        foreach (channelModel()->where(['parent_id' => (int) $root['id'], 'status' => 1], 'sort_order ASC, id ASC') as $cat) {
            $children = [];
            foreach (channelModel()->where(['parent_id' => (int) $cat['id'], 'status' => 1], 'sort_order ASC, id ASC') as $sub) {
                $children[] = ['name' => (string) $sub['name'], 'url' => channelUrl($sub)];
                if (count($children) >= $subLimit) break;
            }
            $out[] = ['name' => (string) $cat['name'], 'url' => channelUrl($cat), 'children' => $children];
            if (count($out) >= $limit) break;
        }
    } catch (\Throwable $e) {
        return $out;
    }
    return $out;
}

/**
 * 通过slug获取产品分类
 */
function getProductCategoryBySlug(string $slug): ?array
{
    return productCategoryModel()->findBySlug($slug);
}

/**
 * 获取产品分类URL
 */
function productCategoryUrl(array $category): string
{
    if (!isDynamicUrlMode()) {
        $custom = productRouteModel()->pathFor('category', (int) ($category['id'] ?? 0));
        if ($custom !== '') return viewLangPath($custom);
    }
    if (isDynamicUrlMode()) {
        $slug = (string) ($category['slug'] ?? '');
        return dynamicUrl('product_list', $slug !== '' ? ['cat' => $slug] : ['cat' => (int) ($category['id'] ?? 0)]);
    }
    $prefix = langPrefix();
    $slug = $category['slug'] ?? '';
    if (!empty($slug)) {
        return $prefix . '/product/' . $slug . '.html';
    }
    return $prefix . '/product.html?cat=' . $category['id'];
}

/**
 * 下载分类 URL（伪静态 /download/{slug}.html；无 slug 回退 ?cat=id）。
 * 与 productCategoryUrl 同模式。硬编码 download 前缀，需下载栏目 slug 保持 'download'。
 */
function downloadCategoryUrl(array $category): string
{
    if (isDynamicUrlMode()) {
        $slug = (string) ($category['slug'] ?? '');
        return dynamicUrl('download_list', $slug !== '' ? ['cat' => $slug] : ['cat' => (int) ($category['id'] ?? 0)]);
    }
    $prefix = langPrefix();
    $slug = $category['slug'] ?? '';
    if (!empty($slug)) {
        return $prefix . '/download/' . $slug . '.html';
    }
    return $prefix . '/download.html?cat=' . ($category['id'] ?? 0);
}

// ============================================================
// 轮播图和链接
// ============================================================

/**
 * 获取轮播图
 */
function getBanners(string $position = 'home', int $limit = 5): array
{
    return bannerModel()->getByPosition($position, $limit);
}

/**
 * 获取轮播图分组配置
 */
function getBannerGroup(string $slug): ?array
{
    return bannerGroupModel()->findBySlug($slug);
}

/**
 * 获取合作伙伴
 */
function getLinks(int $limit = 10): array
{
    return linkModel()->getActive($limit);
}

/**
 * 优势区块图标库
 */
function getAdvantageIcons(): array
{
    return [
        'check-circle'  => ['label' => __('icon_check'), 'svg' => '<path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>'],
        'shield-check'   => ['label' => __('icon_shield'), 'svg' => '<path fill-rule="evenodd" d="M2.166 4.999A11.954 11.954 0 0010 1.944 11.954 11.954 0 0017.834 5c.11.65.166 1.32.166 2.001 0 5.225-3.34 9.67-8 11.317C5.34 16.67 2 12.225 2 7c0-.682.057-1.35.166-2.001zm11.541 3.708a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>'],
        'academic-cap'   => ['label' => __('icon_academic'), 'svg' => '<path d="M10.394 2.08a1 1 0 00-.788 0l-7 3a1 1 0 000 1.84L5.25 8.051a.999.999 0 01.356-.257l4-1.714a1 1 0 11.788 1.838L7.667 9.088l1.94.831a1 1 0 00.787 0l7-3a1 1 0 000-1.838l-7-3zM3.31 9.397L5 10.12v4.102a8.969 8.969 0 00-1.05-.174 1 1 0 01-.89-.89 11.115 11.115 0 01.25-3.762z"/>'],
        'briefcase'      => ['label' => __('icon_briefcase'), 'svg' => '<path fill-rule="evenodd" d="M6 6V5a3 3 0 013-3h2a3 3 0 013 3v1h2a2 2 0 012 2v3.57A22.952 22.952 0 0110 13a22.95 22.95 0 01-8-1.43V8a2 2 0 012-2h2zm2-1a1 1 0 011-1h2a1 1 0 011 1v1H8V5zm1 5a1 1 0 011-1h.01a1 1 0 110 2H10a1 1 0 01-1-1z" clip-rule="evenodd"/><path d="M2 13.692V16a2 2 0 002 2h12a2 2 0 002-2v-2.308A24.974 24.974 0 0110 15c-2.796 0-5.487-.46-8-1.308z"/>'],
        'users'          => ['label' => __('icon_users'), 'svg' => '<path d="M13 6a3 3 0 11-6 0 3 3 0 016 0zM18 8a2 2 0 11-4 0 2 2 0 014 0zM14 15a4 4 0 00-8 0v3h8v-3zM6 8a2 2 0 11-4 0 2 2 0 014 0zM16 18v-3a5.972 5.972 0 00-.75-2.906A3.005 3.005 0 0119 15v3h-3zM4.75 12.094A5.973 5.973 0 004 15v3H1v-3a3 3 0 013.75-2.906z"/>'],
        'star'           => ['label' => __('icon_star'), 'svg' => '<path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/>'],
        'heart'          => ['label' => __('icon_heart'), 'svg' => '<path fill-rule="evenodd" d="M3.172 5.172a4 4 0 015.656 0L10 6.343l1.172-1.171a4 4 0 115.656 5.656L10 17.657l-6.828-6.829a4 4 0 010-5.656z" clip-rule="evenodd"/>'],
        'globe'          => ['label' => __('icon_globe'), 'svg' => '<path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM4.332 8.027a6.012 6.012 0 011.912-2.706C6.512 5.73 6.974 6 7.5 6A1.5 1.5 0 019 7.5V8a2 2 0 004 0 2 2 0 011.523-1.943A5.977 5.977 0 0116 10c0 .34-.028.675-.083 1H15a2 2 0 00-2 2v2.197A5.973 5.973 0 0110 16v-2a2 2 0 00-2-2 2 2 0 01-2-2 2 2 0 00-1.668-1.973z" clip-rule="evenodd"/>'],
        'clock'          => ['label' => __('icon_clock'), 'svg' => '<path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm1-12a1 1 0 10-2 0v4a1 1 0 00.293.707l2.828 2.829a1 1 0 101.415-1.415L11 9.586V6z" clip-rule="evenodd"/>'],
        'cog'            => ['label' => __('icon_cog'), 'svg' => '<path fill-rule="evenodd" d="M11.49 3.17c-.38-1.56-2.6-1.56-2.98 0a1.532 1.532 0 01-2.286.948c-1.372-.836-2.942.734-2.106 2.106.54.886.061 2.042-.947 2.287-1.561.379-1.561 2.6 0 2.978a1.532 1.532 0 01.947 2.287c-.836 1.372.734 2.942 2.106 2.106a1.532 1.532 0 012.287.947c.379 1.561 2.6 1.561 2.978 0a1.533 1.533 0 012.287-.947c1.372.836 2.942-.734 2.106-2.106a1.533 1.533 0 01.947-2.287c1.561-.379 1.561-2.6 0-2.978a1.532 1.532 0 01-.947-2.287c.836-1.372-.734-2.942-2.106-2.106a1.532 1.532 0 01-2.287-.947zM10 13a3 3 0 100-6 3 3 0 000 6z" clip-rule="evenodd"/>'],
        'chart-bar'      => ['label' => __('icon_chart'), 'svg' => '<path d="M2 11a1 1 0 011-1h2a1 1 0 011 1v5a1 1 0 01-1 1H3a1 1 0 01-1-1v-5zM8 7a1 1 0 011-1h2a1 1 0 011 1v9a1 1 0 01-1 1H9a1 1 0 01-1-1V7zM14 4a1 1 0 011-1h2a1 1 0 011 1v12a1 1 0 01-1 1h-2a1 1 0 01-1-1V4z"/>'],
        'thumb-up'       => ['label' => __('icon_thumbup'), 'svg' => '<path d="M2 10.5a1.5 1.5 0 113 0v6a1.5 1.5 0 01-3 0v-6zM6 10.333v5.43a2 2 0 001.106 1.79l.05.025A4 4 0 008.943 18h5.416a2 2 0 001.962-1.608l1.2-6A2 2 0 0015.56 8H12V4a2 2 0 00-2-2 1 1 0 00-1 1v.667a4 4 0 01-.8 2.4L6.8 7.933a4 4 0 00-.8 2.4z"/>'],
        'phone'          => ['label' => __('icon_phone'), 'svg' => '<path d="M2 3a1 1 0 011-1h2.153a1 1 0 01.986.836l.74 4.435a1 1 0 01-.54 1.06l-1.548.773a11.037 11.037 0 006.105 6.105l.774-1.548a1 1 0 011.059-.54l4.435.74a1 1 0 01.836.986V17a1 1 0 01-1 1h-2C7.82 18 2 12.18 2 5V3z"/>'],
        'bolt'           => ['label' => __('icon_bolt'), 'svg' => '<path fill-rule="evenodd" d="M11.3 1.046A1 1 0 0112 2v5h4a1 1 0 01.82 1.573l-7 10A1 1 0 018 18v-5H4a1 1 0 01-.82-1.573l7-10a1 1 0 011.12-.38z" clip-rule="evenodd"/>'],
        'sparkles'       => ['label' => __('icon_sparkles'), 'svg' => '<path fill-rule="evenodd" d="M5 2a1 1 0 011 1v1h1a1 1 0 010 2H6v1a1 1 0 01-2 0V6H3a1 1 0 010-2h1V3a1 1 0 011-1zm0 10a1 1 0 011 1v1h1a1 1 0 110 2H6v1a1 1 0 11-2 0v-1H3a1 1 0 110-2h1v-1a1 1 0 011-1zM12 2a1 1 0 01.967.744l.311 1.242 1.243.311a1 1 0 010 1.406l-1.243.311-.311 1.243a1 1 0 01-1.934 0l-.311-1.243-1.243-.311a1 1 0 010-1.406l1.243-.311.311-1.242A1 1 0 0112 2z" clip-rule="evenodd"/>'],
        'truck'          => ['label' => __('icon_truck'), 'svg' => '<path d="M8 16.5a1.5 1.5 0 11-3 0 1.5 1.5 0 013 0zM15 16.5a1.5 1.5 0 11-3 0 1.5 1.5 0 013 0z"/><path d="M3 4a1 1 0 00-1 1v10a1 1 0 001 1h1.05a2.5 2.5 0 014.9 0H10a1 1 0 001-1V5a1 1 0 00-1-1H3zM14 7a1 1 0 00-1 1v6.05A2.5 2.5 0 0115.95 16H17a1 1 0 001-1v-5a1 1 0 00-.293-.707l-2-2A1 1 0 0015 7h-1z"/>'],
    ];
}

/**
 * 获取区块背景样式
 */
function getBlockBg(array $block, string $defaultClass = ''): array
{
    $bgImage = $block['bg_image'] ?? '';
    $bgColor = $block['bg_color'] ?? '';
    $bgOpacity = (int)($block['bg_opacity'] ?? 100);
    $layout = $block['layout'] ?? 'container';
    $container = $layout === 'full' ? 'w-full px-4 md:px-8' : 'container mx-auto px-4';

    // 首页动态区块仍由主题模板输出自己的默认底色。外层 Blox 区块已经配置
    // 背景时，只去掉主题默认的 bg-* 绘制，保留 text-* 等内容样式，避免
    // CTA 的默认蓝底盖住统一配置在区块层的视频、图片或渐变。
    if (!$bgImage && !$bgColor) {
        $hasParentBackground = false;
        $parentBackgrounds = is_array($block['_blox_parent_backgrounds'] ?? null)
            ? $block['_blox_parent_backgrounds']
            : [];
        foreach ($parentBackgrounds as $parentBackground) {
            if (!is_array($parentBackground)) {
                continue;
            }
            if (class_exists('AbstractElement')) {
                $hasPaint = AbstractElement::backgroundDeclarations($parentBackground) !== ''
                    || preg_match('/^(linear|radial)-gradient\([a-zA-Z0-9#%.,()\s-]+\)$/', (string) ($parentBackground['bg_gradient'] ?? '')) === 1;
                $hasVideo = AbstractElement::backgroundVideoUrl($parentBackground) !== '';
            } else {
                $hasPaint = trim((string) ($parentBackground['bg_color'] ?? '')) !== ''
                    || trim((string) ($parentBackground['bg_image'] ?? '')) !== ''
                    || trim((string) ($parentBackground['bg_gradient'] ?? '')) !== '';
                $hasVideo = trim((string) ($parentBackground['bg_video'] ?? '')) !== '';
            }
            if ($hasPaint || $hasVideo) {
                $hasParentBackground = true;
                break;
            }
        }
        if ($hasParentBackground) {
            if ($defaultClass === '@auto') {
                $defaultClass = '';
            } else {
                $classes = preg_split('/\s+/', trim($defaultClass)) ?: [];
                $defaultClass = implode(' ', array_values(array_filter(
                    $classes,
                    static fn (string $class): bool => !str_starts_with($class, 'bg-')
                )));
            }
        }
    }

    // '@auto'：内容区块未显式配背景时，按渲染顺序在 白 / 浅灰 间斑马交替，
    // 保证相邻内容区块背景色不同、有清晰间隔（强色区块 banner/advantage/cta 不参与）。
    if ($defaultClass === '@auto') {
        if ($bgImage === '' && $bgColor === '') {
            static $autoSlot = 0;
            $defaultClass = ($autoSlot++ % 2 === 0) ? 'bg-white' : 'bg-gray-50';
        } else {
            $defaultClass = '';
        }
    }

    if (!$bgImage && !$bgColor) {
        return ['class' => $defaultClass, 'style' => '', 'overlay' => '', 'content' => '', 'container' => $container];
    }

    $style = '';
    $overlay = '';
    $hasExplicitOverlay = $bgImage && (
        array_key_exists('bg_overlay_color', $block)
        || array_key_exists('bg_overlay_opacity', $block)
    );

    if ($bgImage) {
        $bgImageLiteral = UrlPolicy::cssImageLiteral($bgImage);
        if ($bgImageLiteral !== '') {
            $style = 'background:' . e($bgImageLiteral) . ' center/cover no-repeat;';
        } else {
            $bgImage = '';
        }
    }

    if ($hasExplicitOverlay) {
        $overlayColor = trim((string) ($block['bg_overlay_color'] ?? ''));
        $safeOverlayColor = class_exists('AbstractElement')
            ? AbstractElement::cssColor($overlayColor)
            : (preg_match('/^#[0-9a-f]{3,8}$/i', $overlayColor) === 1 ? strtolower($overlayColor) : null);
        $overlayOpacity = max(0, min(100, (int) ($block['bg_overlay_opacity'] ?? 0)));
        if ($safeOverlayColor !== null && $overlayOpacity > 0) {
            $overlay = '<div class="absolute inset-0 pointer-events-none" aria-hidden="true" style="background:'
                . e($safeOverlayColor) . ';opacity:' . ($overlayOpacity / 100) . '"></div>';
        }
    } elseif ($bgColor && ($bgImage || $bgOpacity < 100)) {
        $opacity = $bgOpacity / 100;
        $overlay = '<div class="absolute inset-0" style="background:' . e($bgColor) . ';opacity:' . $opacity . '"></div>';
    } elseif ($bgColor) {
        $style = "background:" . e($bgColor) . ";";
    } elseif ($bgImage && $bgOpacity < 100) {
        $overlayOpacity = 1 - $bgOpacity / 100;
        $overlay = '<div class="absolute inset-0 bg-black" style="opacity:' . $overlayOpacity . '"></div>';
    }

    $class = $overlay ? 'relative' : '';
    if (!empty($block['text_light'])) {
        $class .= ($class ? ' ' : '') . 'text-white';
    }

    return [
        'class'     => $class,
        'style'     => $style ? 'style="' . $style . '"' : '',
        'overlay'   => $overlay,
        'content'   => $overlay ? 'relative z-10' : '',
        'container' => $container,
    ];
}

/**
 * 首页「关于」版块的默认标题（后台未自定义时用）。
 *
 * 原先各主题都写 __('home_about_title') . site_name：中文「关于Acme」读得通，
 * 英文就粘成「AboutAcme Lighting」，日语语序还是反的。站名该放前面还是后面、
 * 中间要不要空格，是**语言**的事，不能在 PHP 里拼——改用带 :site 占位的整句 key，
 * 拼法交给各语言文件（en 补空格、ja 用「〜について」后置）。
 *
 * 站名为空时只回「关于/About」，不留下一个孤零零的空格。
 */
function homeAboutDefaultTitle(): string
{
    $site = trim((string) configRawLang('site_name', ''));
    if ($site === '') {
        return __('home_about_title');
    }
    return trim(str_replace(':site', $site, __('home_about_title_site')));
}

/**
 * 首页版块标题保持整体配色；兼容旧 split 配置但不再自动拆分文字。
 */
function homeTitleInner(string $title): string
{
    return e($title);
}

/**
 * 首页版块标题下方装饰。
 *
 * 装饰不读取全站标题文字设置；Blox 可按版块覆盖样式、对齐、颜色、尺寸和间距。
 * $light=true 用于深色底（advantage / cta）；$inheritHtml 可保留主题自己的默认装饰。
 */
function homeTitleDeco(bool $light = false, string $extra = '', ?string $inheritHtml = null): string
{
    $decorStyle = (string) config('home_title_decor_style', 'inherit');
    if (!in_array($decorStyle, ['inherit', 'line', 'dot', 'none'], true)) {
        $decorStyle = 'inherit';
    }
    if ($decorStyle === 'inherit' && $inheritHtml !== null) {
        return $inheritHtml;
    }
    if ($decorStyle === 'inherit') {
        $decorStyle = 'line';
    }
    if ($decorStyle === 'none') {
        return '';
    }

    $class = $decorStyle === 'dot' ? 'section-title-dot' : 'section-title-bar';
    if ($light) {
        $class .= ' section-title-bar-light';
    }
    if ($extra !== '') {
        $class .= ' ' . trim($extra);
    }

    $inline = [];
    $align = (string) config('home_title_decor_align', 'inherit');
    if ($align === 'left') {
        $inline[] = 'margin-left:0';
        $inline[] = 'margin-right:auto';
    } elseif ($align === 'center') {
        $inline[] = 'margin-left:auto';
        $inline[] = 'margin-right:auto';
    } elseif ($align === 'right') {
        $inline[] = 'margin-left:auto';
        $inline[] = 'margin-right:0';
    }

    $color = class_exists('AbstractElement')
        ? AbstractElement::cssColor(config('home_title_decor_color', ''))
        : null;
    if ($color !== null) {
        $inline[] = 'background:' . $color;
    }

    $width = max(0, min(240, (int) config('home_title_decor_width', 0)));
    if ($width > 0) {
        $inline[] = 'width:' . $width . 'px';
        if ($decorStyle === 'dot') {
            $inline[] = 'height:' . $width . 'px';
        }
    }

    $gap = max(0, min(80, (int) config('home_title_decor_gap', 0)));
    if ($gap > 0) {
        $inline[] = 'margin-top:' . $gap . 'px';
    }

    $styleAttr = $inline === [] ? '' : ' style="' . implode(';', $inline) . '"';
    return '<span class="' . $class . '"' . $styleAttr . '></span>';
}

// ============================================================
// 导航和面包屑
// ============================================================

/**
 * 生成面包屑导航
 */
function getBreadcrumb(int $channelId): array
{
    $breadcrumb = [];

    while ($channelId > 0) {
        $channel = getChannel($channelId);
        if (!$channel) break;

        array_unshift($breadcrumb, [
            'id' => $channel['id'],
            'name' => $channel['name'],
            'slug' => $channel['slug'],
            'type' => $channel['type']
        ]);

        $channelId = (int)$channel['parent_id'];
    }

    return $breadcrumb;
}

/**
 * BreadcrumbList JSON-LD（谷歌/百度富摘要用的结构化面包屑）。
 *
 * $items 与 partials/breadcrumb.php 的 $breadcrumbItems 同构：[['name'=>..., 'url'=>...], ...]。
 * 首项自动补"首页"；末项为当前页、按规范省略 item URL；相对 URL 自动拼站点域名。
 * 每请求最多输出一次（页面多处 require 面包屑部件时不会重复注入）。
 */
function breadcrumbJsonLd(array $items): string
{
    static $emitted = false;
    if ($emitted || empty($items)) {
        return '';
    }
    $emitted = true;

    $siteUrl = siteBaseUrl();
    $elements = [[
        '@type'    => 'ListItem',
        'position' => 1,
        'name'     => __('breadcrumb_home'),
        'item'     => $siteUrl . '/',
    ]];
    $last = count($items) - 1;
    foreach (array_values($items) as $i => $item) {
        $element = [
            '@type'    => 'ListItem',
            'position' => $i + 2,
            'name'     => (string) ($item['name'] ?? ''),
        ];
        if ($i !== $last && !empty($item['url'])) {
            $url = (string) $item['url'];
            $element['item'] = preg_match('#^https?://#', $url) ? $url : $siteUrl . $url;
        }
        $elements[] = $element;
    }

    // JSON_HEX_TAG：转义 <>，防止 name 中出现 </script> 逃逸出脚本块
    return '<script type="application/ld+json">' . json_encode([
        '@context'        => 'https://schema.org',
        '@type'           => 'BreadcrumbList',
        'itemListElement' => $elements,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . '</script>' . "\n";
}

// ============================================================
// 分页
// ============================================================

/**
 * 生成分页HTML
 */
function paginate(int $total, int $perPage, int $currentPage, string $baseUrl): string
{
    $totalPages = (int)ceil($total / $perPage);
    if ($totalPages <= 1) return '';

    $separator = str_contains($baseUrl, '?') ? '&' : '?';
    $url = fn(int $page) => $baseUrl . $separator . 'page=' . $page;

    $html = '<nav class="flex justify-center"><ul class="flex gap-1">';

    // 上一页
    if ($currentPage > 1) {
        $html .= '<li><a href="' . $url($currentPage - 1) . '" class="px-3 py-2 border rounded hover:bg-gray-100">' . e(__('pager_prev')) . '</a></li>';
    }

    // 页码
    $start = max(1, $currentPage - 2);
    $end = min($totalPages, $currentPage + 2);

    if ($start > 1) {
        $html .= '<li><a href="' . $url(1) . '" class="px-3 py-2 border rounded hover:bg-gray-100">1</a></li>';
        if ($start > 2) $html .= '<li><span class="px-3 py-2">...</span></li>';
    }

    for ($i = $start; $i <= $end; $i++) {
        if ($i === $currentPage) {
            $html .= '<li><span class="px-3 py-2 border rounded bg-primary text-white">' . $i . '</span></li>';
        } else {
            $html .= '<li><a href="' . $url($i) . '" class="px-3 py-2 border rounded hover:bg-gray-100">' . $i . '</a></li>';
        }
    }

    if ($end < $totalPages) {
        if ($end < $totalPages - 1) $html .= '<li><span class="px-3 py-2">...</span></li>';
        $html .= '<li><a href="' . $url($totalPages) . '" class="px-3 py-2 border rounded hover:bg-gray-100">' . $totalPages . '</a></li>';
    }

    // 下一页
    if ($currentPage < $totalPages) {
        $html .= '<li><a href="' . $url($currentPage + 1) . '" class="px-3 py-2 border rounded hover:bg-gray-100">' . e(__('pager_next')) . '</a></li>';
    }

    $html .= '</ul></nav>';

    return $html;
}

// ============================================================
// 字符串工具
// ============================================================

/**
 * 截取字符串
 */
function cutStr(string $str, int $length, string $suffix = '...'): string
{
    $str = strip_tags($str);
    if (mb_strlen($str, 'UTF-8') <= $length) {
        return $str;
    }
    return mb_substr($str, 0, $length, 'UTF-8') . $suffix;
}

/**
 * 格式化时间
 */
function formatTime(int|string $time, string $format = 'Y-m-d'): string
{
    if (is_string($time)) {
        $time = strtotime($time);
    }
    return date($format, $time);
}

/**
 * 站长可选的统一日期格式（「设置 → 语言与时区」）；空 = 按访客语言自动（推荐）。
 * 键是格式，值是给站长看的示例。
 */
const DATE_FORMAT_PRESETS = [
    'Y-m-d' => '2026-10-02',
    'Y/m/d' => '2026/10/02',
    'd/m/Y' => '02/10/2026',
    'm/d/Y' => '10/02/2026',
    'd.m.Y' => '02.10.2026',
    'Y年n月j日' => '2026年10月2日',
    'M j, Y' => 'Oct 2, 2026',
    'j M Y' => '2 Oct 2026',
];

/**
 * 给访客看的日期（2.0.4 国际化）：按访客语言的习惯显示，不再一律 2026-10-02。
 *
 * 格式来自语言包 date_format_date / date_format_datetime / date_format_short，每种语言自己定
 * （中文 2026-10-02、英文 Oct 2, 2026、日文 2026年10月2日），新语言翻译时一起译；站长在
 * 「设置 → 语言与时区」选了统一格式（date_format）则日期与日期时间按它，短日期仍按语言。
 * 时间按站点时区（SiteTimezone）。机器读的日期（sitemap、结构化数据）仍用 date()。
 *
 * @param string $style date（日期）/ datetime（日期 + 时间）/ short（月日）
 */
function displayDate(int|string|null $time, string $style = 'date'): string
{
    if (is_string($time)) {
        $time = ctype_digit($time) ? (int) $time : (int) strtotime($time);
    }
    $time = (int) $time;
    if ($time <= 0) {
        return '';
    }
    $style = in_array($style, ['date', 'datetime', 'short'], true) ? $style : 'date';
    $format = '';
    if ($style !== 'short') {
        $chosen = trim((string) config('date_format', ''));
        if (isset(DATE_FORMAT_PRESETS[$chosen])) {
            $format = $style === 'datetime' ? $chosen . ' H:i' : $chosen;
        }
    }
    if ($format === '') {
        $key = 'date_format_' . $style;
        $format = __($key);
        if ($format === $key || trim($format) === '') {
            $format = ['date' => 'Y-m-d', 'datetime' => 'Y-m-d H:i', 'short' => 'm-d'][$style];
        }
    }
    return formatDatePattern($format, $time);
}

/**
 * 按格式输出日期。只认常用格式字符 Y y m n d j H G i s 与 M F；M / F 的月份名取语言包
 * month_short_N / month_long_N（PHP 的 date('M') 永远是英文）。反斜杠后的字符原样输出；
 * 其余字符（含中文「年月日」、西语 de）原样保留。
 *
 * 不逐字节拼接：PHP 8 的函数级 JIT（opcache.jit=1235，setup-php 与不少 Linux 主机的默认）在调用中途
 * 编译这种逐字节循环时会多吐字节（2.4.0 CI 复现：日文「2026年4月19日」中「月」的后两个字节被重复，
 * 访客页面出现非法 UTF-8）。一次正则替换只在格式字符处回调，其余字节由 PCRE 原样拷贝。
 * 不加 /u：按字节匹配，与原先逐字节的语义一致（反斜杠转义下一个字节），格式里有非法 UTF-8 也不会失败。
 *
 * @param array<string,string>|null $strings 指定语言的文案表（langDataFor()）；为空用当前语言
 */
function formatDatePattern(string $format, int $time, ?array $strings = null): string
{
    return (string) preg_replace_callback(
        '/\\\\(.)|([YymndjHGisMF])/s',
        static function (array $match) use ($time, $strings): string {
            $char = $match[2] ?? '';
            if ($char === '') {
                return $match[1];
            }
            if ($char === 'M' || $char === 'F') {
                $key = ($char === 'M' ? 'month_short_' : 'month_long_') . date('n', $time);
                $name = $strings !== null ? (string) ($strings[$key] ?? $key) : __($key);
                return $name !== $key && $name !== '' ? $name : date($char, $time);
            }
            return date($char, $time);
        },
        $format
    );
}

/**
 * 友好时间显示
 */
function friendlyTime(int $time): string
{
    $diff = time() - $time;

    return match (true) {
        // 相对时间随站点语言：英文/日文站原先照吐「分钟前」（访客可见）
        $diff < 60 => __('time_just_now'),
        $diff < 3600 => str_replace(':n', (string) floor($diff / 60), __('time_minutes_ago')),
        $diff < 86400 => str_replace(':n', (string) floor($diff / 3600), __('time_hours_ago')),
        $diff < 604800 => str_replace(':n', (string) floor($diff / 86400), __('time_days_ago')),
        default => displayDate($time)
    };
}

// ============================================================
// 安全函数
// ============================================================

/**
 * 渲染富文本内容：先 sanitize，再过 content_render filter（自动 lazy-load 图片、外链 rel=noopener、heading id 等）。
 * 模板里展示用户富文本时应优先用此函数。
 */
function renderContent(?string $html): string
{
    $sanitized = sanitizeHtml($html);
    // 模板标签在 sanitize 之后解析：标签产出的是核心生成的可信 HTML，
    // 且能一并享受 content_render filter（图片 lazy-load 等）
    if (class_exists('TagEngine')) {
        $sanitized = TagEngine::render($sanitized);
    }
    $html = (string) apply_filters('content_render', $sanitized);
    $html = mediaAltFillHtml($html);   // 正文图片没写替代文字时用媒体库里的（2.1.0）
    codeBlockSeen($html);
    return $html;
}

// sanitizeHtml() 已移至 includes/security.php（顶部 require），签名与行为约定不变。

/**
 * 表单提交频率限制：检查是否被限流
 * 返回剩余锁定秒数（0=未限流）
 */
function checkFormThrottle(string $ip, string $formSlug = ''): int
{
    $dir = STORAGE_PATH . '/form_throttle/';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);

    $key = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $ip);
    $file = $dir . $key . '.json';

    if (!file_exists($file)) return 0;

    $data = json_decode(file_get_contents($file), true);
    if (!$data) return 0;

    $maxSubmits = (int)config('form_max_submits', 5);
    $windowSeconds = (int)config('form_throttle_minutes', 5) * 60;

    $elapsed = time() - ($data['last'] ?? 0);
    if ($elapsed > $windowSeconds) {
        @unlink($file);
        return 0;
    }

    if (($data['count'] ?? 0) >= $maxSubmits) {
        return $windowSeconds - $elapsed;
    }

    return 0;
}

/**
 * 记录一次表单提交
 */
function recordFormSubmit(string $ip): void
{
    $dir = STORAGE_PATH . '/form_throttle/';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);

    $key = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $ip);
    $file = $dir . $key . '.json';

    $handle = fopen($file, 'c+');
    if (!$handle) return;
    flock($handle, LOCK_EX);

    $content = stream_get_contents($handle);
    $data = $content ? (json_decode($content, true) ?: ['count' => 0, 'last' => 0]) : ['count' => 0, 'last' => 0];

    $windowSeconds = (int)config('form_throttle_minutes', 5) * 60;
    if (time() - ($data['last'] ?? 0) > $windowSeconds) {
        $data = ['count' => 0, 'last' => 0];
    }

    $data['count'] = ($data['count'] ?? 0) + 1;
    $data['last'] = time();

    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($data));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
}

/**
 * 简单文件缓存：获取
 */
function cacheGet(string $key): mixed
{
    $file = STORAGE_PATH . '/cache/' . md5($key) . '.cache';
    if (!file_exists($file)) return null;

    $data = unserialize(file_get_contents($file), ['allowed_classes' => false]);
    if (!is_array($data) || !isset($data['expire'], $data['value'])) return null;

    if ($data['expire'] > 0 && $data['expire'] < time()) {
        @unlink($file);
        return null;
    }

    return $data['value'];
}

/**
 * 简单文件缓存：设置
 * @param int $ttl 缓存秒数，0=永不过期
 */
function cacheSet(string $key, mixed $value, int $ttl = 300): void
{
    $dir = STORAGE_PATH . '/cache/';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);

    $file = $dir . md5($key) . '.cache';
    $data = [
        'expire' => $ttl > 0 ? time() + $ttl : 0,
        'value' => $value,
    ];
    file_put_contents($file, serialize($data), LOCK_EX);
}

/**
 * 简单文件缓存：删除
 */
function cacheDelete(string $key): void
{
    $file = STORAGE_PATH . '/cache/' . md5($key) . '.cache';
    if (file_exists($file)) @unlink($file);
}

/**
 * 清空所有缓存
 */
function cacheClear(): void
{
    $dir = STORAGE_PATH . '/cache/';
    if (!is_dir($dir)) return;
    foreach (glob($dir . '*.cache') as $file) {
        @unlink($file);
    }
}

/**
 * 获取客户端IP
 *
 * 仅当 REMOTE_ADDR 命中 trusted_proxies 时解析转发头；否则忽略所有可伪造 Header。
 * 详见 Compatibility::clientIp() / ClientIpResolver。
 */
function getClientIp(): string
{
    if (class_exists('Compatibility')) {
        return Compatibility::clientIp();
    }
    // Compatibility 未加载时的安全回退（仅启动早期可能命中）
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/**
 * 生成CSRF Token
 */
function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * CSRF Token 是否有效（不中断请求；需要自己决定怎么提示的页面用它，如登录页）
 */
function csrfTokenValid(): bool
{
    // 支持从 POST 字段或 X-CSRF-TOKEN 请求头获取
    $token = $_POST[CSRF_TOKEN_NAME] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    return is_string($token) && $token !== '' && !empty($_SESSION['csrf_token'])
        && hash_equals((string) $_SESSION['csrf_token'], $token);
}

/**
 * 请求超过 post_max_size 时 PHP 会丢掉整个 $_POST：令牌也没了，此前只能回「非法请求」，看不出真正原因（2.4.3）。
 */
function rejectOversizedPost(): void
{
    $limit = ini_parse_quantity((string) ini_get('post_max_size'));
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($limit > 0 && $length > $limit && $_POST === [] && $_FILES === []) {
        error(__('request_too_large', ['size' => (string) max(1, (int) ceil($length / 1024)), 'limit' => (string) ini_get('post_max_size')]), 413);
    }
}

/**
 * 验证CSRF Token
 */
function verifyCsrf(): bool
{
    if (!csrfTokenValid()) {
        rejectOversizedPost();
        error(__('admin_illegal_request'), 403);
    }
    return true;
}

/**
 * 生成CSRF Token隐藏字段
 */
function csrfField(): string
{
    return '<input type="hidden" name="' . CSRF_TOKEN_NAME . '" value="' . csrfToken() . '">';
}

// ============================================================
// 登录限流（按 IP + 作用域，文件锁计数）
// ============================================================

/**
 * 通用登录限流。$scope 隔离不同入口（如 'member'），与后台的 admin 限流互不影响。
 * 复用 login_max_attempts / login_lock_minutes 两个配置。
 */
function loginThrottleRemaining(string $scope): int
{
    $file = _scopedThrottleFile($scope);
    if (!file_exists($file)) return 0;
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) return 0;

    $maxAttempts = (int) config('login_max_attempts', 5);
    $lockMinutes = (int) config('login_lock_minutes', 15);
    if (($data['count'] ?? 0) >= $maxAttempts) {
        $elapsed = time() - ($data['last'] ?? 0);
        $lockSeconds = $lockMinutes * 60;
        if ($elapsed < $lockSeconds) {
            return (int) ceil(($lockSeconds - $elapsed) / 60);
        }
        @unlink($file);
    }
    return 0;
}

function loginThrottleRecordFailure(string $scope): void
{
    $file = _scopedThrottleFile($scope);
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $handle = fopen($file, 'c+');
    if (!$handle) return;
    flock($handle, LOCK_EX);
    $content = stream_get_contents($handle);
    $data = $content ? (json_decode($content, true) ?: ['count' => 0, 'last' => 0]) : ['count' => 0, 'last' => 0];
    if (time() - ($data['last'] ?? 0) > 900) {
        $data = ['count' => 0, 'last' => 0];
    }
    $data['count'] = ($data['count'] ?? 0) + 1;
    $data['last'] = time();
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($data));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
}

function loginThrottleClear(string $scope): void
{
    $file = _scopedThrottleFile($scope);
    if (file_exists($file)) @unlink($file);
}

function _scopedThrottleFile(string $scope): string
{
    $scope = preg_replace('/[^a-z0-9_\-]/i', '_', $scope) ?: 'x';
    $ip = preg_replace('/[^a-zA-Z0-9._\-]/', '_', getClientIp());
    return ROOT_PATH . '/storage/login_throttle/' . $scope . '_' . $ip . '.json';
}

// ============================================================
// 验证函数
// ============================================================

/**
 * 验证手机号（中国）
 */
function isPhone(string $phone): bool
{
    return (bool)preg_match('/^1[3-9]\d{9}$/', $phone);
}

/**
 * 验证邮箱
 */
function isEmail(string $email): bool
{
    return (bool)filter_var($email, FILTER_VALIDATE_EMAIL);
}

// ============================================================
// 日志和上传
// ============================================================

/**
 * 记录操作日志
 */
function adminLog(string $module, string $action, string $description = ''): int|string|false
{
    if (empty($_SESSION['admin_id'])) return false;

    return adminLogModel()->log([
        'admin_id'     => $_SESSION['admin_id'],
        'admin_name'   => $_SESSION['admin_username'] ?? '',
        'module'       => $module,
        'action'       => $action,
        'description'  => $description,
        'url'          => AdminLogSanitizer::url((string) ($_SERVER['REQUEST_URI'] ?? '')),
        'method'       => $_SERVER['REQUEST_METHOD'] ?? '',
        'request_data' => AdminLogSanitizer::requestData($_POST),
        'ip'           => getClientIp(),
        'user_agent'   => $_SERVER['HTTP_USER_AGENT'] ?? '',
        'created_at'   => time(),
    ]);
}

/**
 * 记录一个内容版本（保存即存档）。$targets 见 ContentRevisionModel::record()。
 * 操作人取自当前后台会话；表缺失/异常都静默，不阻断保存。
 */
function recordContentRevision(string $type, int $targetId, string $lang, array $targets, string $summary): void
{
    if (!function_exists('contentRevisionModel')) {
        return;
    }
    contentRevisionModel()->record(
        $type,
        $targetId,
        $lang,
        $targets,
        $summary,
        (int) ($_SESSION['admin_id'] ?? 0),
        (string) ($_SESSION['admin_username'] ?? '')
    );
}

/**
 * 发送邮件（带投递日志：成功/失败与原因自动落 mail_log，供后台排查与失败重试）。
 * 返回 true 或失败原因字符串；日志层任何异常不影响发信。
 */
function sendMail(string $to, string $subject, string $body, array $attachments = []): bool|string
{
    $result = sendMailRaw($to, $subject, $body, $attachments);
    if (class_exists('MailDelivery')) {
        MailDelivery::record($to, $subject, $body, $result);
    } else {
        // MailDelivery 尚未加载（tests/独立端点）：按需加载，失败静默
        if (is_file(ROOT_PATH . '/includes/MailDelivery.php')) {
            require_once ROOT_PATH . '/includes/MailDelivery.php';
            MailDelivery::record($to, $subject, $body, $result);
        }
    }
    return $result;
}

/**
 * 发送邮件（原始 SMTP 会话，不记日志——重试队列复用此入口避免重复记账）
 */
function sendMailRaw(string $to, string $subject, string $body, array $attachments = []): bool|string
{
    $smtpHost = config('smtp_host');
    $smtpPort = (int)config('smtp_port', 465);
    $smtpUser = config('smtp_user');
    $smtpPass = SecretStore::get('smtp_pass');
    $smtpSecure = config('smtp_secure', 'ssl');
    $mailFrom = config('mail_from', $smtpUser);
    $mailName = config('mail_from_name', configRawLang('site_name', 'Yikai CMS'));

    if (!$smtpHost || !$smtpUser || !$smtpPass) {
        return '邮件服务器未配置';
    }

    // 使用fsockopen发送邮件（无需PHPMailer）
    $errno = 0;
    $errstr = '';

    if ($smtpSecure === 'ssl') {
        $socket = @fsockopen('ssl://' . $smtpHost, $smtpPort, $errno, $errstr, 30);
    } else {
        $socket = @fsockopen($smtpHost, $smtpPort, $errno, $errstr, 30);
    }

    if (!$socket) {
        return "连接SMTP服务器失败: $errstr ($errno)";
    }

    // 读取服务器响应
    $response = fgets($socket, 515);
    if (substr($response, 0, 3) !== '220') {
        fclose($socket);
        return "SMTP连接错误: $response";
    }

    // EHLO
    fputs($socket, "EHLO " . gethostname() . "\r\n");
    $response = '';
    while ($line = fgets($socket, 515)) {
        $response .= $line;
        if (substr($line, 3, 1) === ' ') break;
    }

    // STARTTLS for TLS
    if ($smtpSecure === 'tls') {
        fputs($socket, "STARTTLS\r\n");
        $response = fgets($socket, 515);
        if (substr($response, 0, 3) !== '220') {
            fclose($socket);
            return "STARTTLS失败: $response";
        }
        stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);

        fputs($socket, "EHLO " . gethostname() . "\r\n");
        $response = '';
        while ($line = fgets($socket, 515)) {
            $response .= $line;
            if (substr($line, 3, 1) === ' ') break;
        }
    }

    // AUTH LOGIN
    fputs($socket, "AUTH LOGIN\r\n");
    $response = fgets($socket, 515);
    if (substr($response, 0, 3) !== '334') {
        fclose($socket);
        return "AUTH失败: $response";
    }

    fputs($socket, base64_encode($smtpUser) . "\r\n");
    $response = fgets($socket, 515);
    if (substr($response, 0, 3) !== '334') {
        fclose($socket);
        return "用户名验证失败: $response";
    }

    fputs($socket, base64_encode($smtpPass) . "\r\n");
    $response = fgets($socket, 515);
    if (substr($response, 0, 3) !== '235') {
        fclose($socket);
        return "密码验证失败: $response";
    }

    // MAIL FROM
    fputs($socket, "MAIL FROM:<$mailFrom>\r\n");
    $response = fgets($socket, 515);
    if (substr($response, 0, 3) !== '250') {
        fclose($socket);
        return "MAIL FROM失败: $response";
    }

    // RCPT TO
    fputs($socket, "RCPT TO:<$to>\r\n");
    $response = fgets($socket, 515);
    if (substr($response, 0, 3) !== '250') {
        fclose($socket);
        return "RCPT TO失败: $response";
    }

    // DATA
    fputs($socket, "DATA\r\n");
    $response = fgets($socket, 515);
    if (substr($response, 0, 3) !== '354') {
        fclose($socket);
        return "DATA失败: $response";
    }

    // 邮件内容
    $boundary = md5(uniqid());
    $headers = "From: =?UTF-8?B?" . base64_encode($mailName) . "?= <$mailFrom>\r\n";
    $headers .= "To: <$to>\r\n";
    $headers .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "Content-Transfer-Encoding: base64\r\n";

    $message = $headers . "\r\n" . chunk_split(base64_encode($body)) . "\r\n.\r\n";
    fputs($socket, $message);

    $response = fgets($socket, 515);
    if (substr($response, 0, 3) !== '250') {
        fclose($socket);
        return "发送失败: $response";
    }

    // QUIT
    fputs($socket, "QUIT\r\n");
    fclose($socket);

    return true;
}

/**
 * 上传文件
 */
function uploadFile(array $file, string $type = 'images'): array
{
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['error' => '上传失败：' . $file['error']];
    }

    // 检查文件大小
    if ($file['size'] > UPLOAD_MAX_SIZE) {
        return ['error' => '文件大小超过限制'];
    }

    // 检查文件类型
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $videoTypes = defined('UPLOAD_VIDEO_TYPES')
        ? array_values(array_filter(array_map('strval', (array) constant('UPLOAD_VIDEO_TYPES'))))
        : ['mp4', 'webm', 'ogg', 'ogv', 'mov', 'm4v'];
    $allowedTypes = match ($type) {
        // albums：相册图片，与 images 同一白名单，只是落在 uploads/albums/
        'images', 'albums' => UPLOAD_IMAGE_TYPES,
        'files' => UPLOAD_FILE_TYPES,
        'videos' => $videoTypes,
        default => array_merge(UPLOAD_IMAGE_TYPES, UPLOAD_FILE_TYPES, $videoTypes)
    };

    if (!in_array($ext, $allowedTypes)) {
        return ['error' => '不支持的文件类型'];
    }

    // MIME 类型验证（防止伪造扩展名）
    $mimeMap = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'svg'  => ['image/svg+xml', 'text/xml', 'application/xml'],
        'pdf'  => ['application/pdf'],
        'doc'  => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls'  => ['application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ppt'  => ['application/vnd.ms-powerpoint'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
        'rar'  => ['application/x-rar-compressed', 'application/vnd.rar', 'application/x-rar'],
        '7z'   => ['application/x-7z-compressed', 'application/x-7z'],
        'mp4'  => ['video/mp4', 'application/mp4'],
        'webm' => ['video/webm'],
        'ogg'  => ['video/ogg', 'application/ogg'],
        'ogv'  => ['video/ogg', 'application/ogg'],
        'mov'  => ['video/quicktime'],
        'm4v'  => ['video/x-m4v', 'video/mp4'],
    ];
    // 检测结果同时用于内容校验和媒体入库，入口不得落盘后再调用可选扩展。
    $detectedMime = '';
    $hasFileinfo = false;
    if (function_exists('finfo_open') && function_exists('finfo_file')) {
        $hasFileinfo = true;
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo ? (finfo_file($finfo, $file['tmp_name']) ?: '') : '';
        unset($finfo);
    } elseif (function_exists('mime_content_type')) {
        $hasFileinfo = true;
        $detectedMime = mime_content_type($file['tmp_name']) ?: '';
    }

    // 图片文件必须通过 getimagesize 验证（SVG 除外）
    $imageExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    $width = 0;
    $height = 0;
    if (in_array($ext, $imageExts)) {
        $check = @getimagesize($file['tmp_name']);
        if ($check === false) {
            return ['error' => '无效的图片文件'];
        }
        // 常见位图可由文件头独立确定 MIME；不信任客户端的 type 或仅凭扩展名放行。
        if ($detectedMime === '') {
            $detectedMime = (string) ($check['mime'] ?? '');
        }
        $width = (int) ($check[0] ?? 0);
        $height = (int) ($check[1] ?? 0);
        $maxMegapixels = uploadMaxImageMegapixels();
        if ($maxMegapixels > 0
            && !imageDimensionsWithinPixelLimit($width, $height, $maxMegapixels * 1_000_000)) {
            return ['error' => __('upload_image_pixels_exceeded', ['limit' => $maxMegapixels])];
        }
    }

    if ($detectedMime === '') {
        return ['error' => __($hasFileinfo ? 'upload_mime_detection_failed' : 'upload_fileinfo_required')];
    }
    if (isset($mimeMap[$ext]) && !uploadMimeMatches($ext, $detectedMime, $file['tmp_name'], $mimeMap[$ext])) {
        return ['error' => '文件内容与扩展名不匹配'];
    }

    // 生成存储路径
    $dir = UPLOADS_PATH . $type . '/' . date('Ym') . '/';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    // 生成文件名
    $filename = date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $filepath = $dir . $filename;

    // 移动文件
    if (!move_uploaded_file($file['tmp_name'], $filepath)) {
        return ['error' => '保存文件失败'];
    }

    // SVG 净化：落盘后立即重写，剥掉 <script>/on* 事件/js: 协议等 XSS 载体
    if ($ext === 'svg') {
        $raw = @file_get_contents($filepath);
        if ($raw !== false) {
            file_put_contents($filepath, sanitizeSvg($raw));
        }
    }

    $quality = max(50, min(95, (int) config('upload_jpeg_quality', 85)));

    // 限制原图最大宽度：客户常传几千像素的大图，超过设定宽度则等比压缩（默认 1920px / 质量 85，可在 设置→基础设置 调整）
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp']) && $width > 0) {
        $maxW = (int) config('upload_max_width', 1920);
        if ($maxW > 0 && $width > $maxW) {
            if (downscaleImage($filepath, $ext, $maxW, $quality)) {
                clearstatcache(true, $filepath);
                $newInfo = @getimagesize($filepath);
                if ($newInfo) {
                    $width = $newInfo[0];
                    $height = $newInfo[1];
                }
                $file['size'] = @filesize($filepath) ?: $file['size'];
            }
        }
    }

    // 生成缩略图
    $thumbs = [];
    if (in_array($ext, $imageExts)) {
        $thumbs = generateThumbnails($filepath, $ext);
    }

    // 自动生成原图及现有缩略图的 WebP 副本（非 WebP 图片且 GD 支持 WebP）
    $webpUrl = '';
    if (in_array($ext, ['jpg', 'jpeg', 'png']) && function_exists('imagewebp')) {
        $webpResult = generateWebpDerivatives($filepath, $ext, $quality);
        if (isset($webpResult['targets']['original'])) {
            $webpUrl = preg_replace('/\.\w+$/', '.webp', '/uploads/' . $type . '/' . date('Ym') . '/' . $filename);
        }
    }

    // 返回信息
    $url = '/uploads/' . $type . '/' . date('Ym') . '/' . $filename;
    return [
        'name' => $file['name'],
        'path' => $filepath,
        'url' => $url,
        'webp_url' => $webpUrl,
        'ext' => $ext,
        'mime' => $detectedMime,
        'size' => $file['size'],
        'width' => $width,
        'height' => $height,
        'md5' => md5_file($filepath),
        'thumbnails' => $thumbs,
    ];
}

// ============================================================
// 缩略图系统
// ============================================================

// 图像处理（缩略图 / 等比缩放 / WebP）已抽到 includes/image.php（P2-2 拆分上帝文件）。
// 全局函数名不变（thumbnail/generateThumbnails/downscaleImage/convertToWebp/webpUrl 等），调用方无需改。
require_once __DIR__ . '/image.php';

// ============================================================
// 短码系统
// ============================================================

/**
 * 解析内容中的短码 [form-slug] [banner-slug]
 */
/**
 * 递归渲染导航下拉菜单条目（桌面端，flyout 子菜单）
 * 每项若有 children，自身被包成 .nav-sub-item，含右指 ›，hover 弹出右侧 .nav-submenu
 */
function renderNavDropdownItems(array $items, string $linkClass = ''): string
{
    if (empty($items)) return '';
    $clsAttr = $linkClass !== '' ? ' class="' . htmlspecialchars($linkClass, ENT_QUOTES) . '"' : '';
    $html = '';
    foreach ($items as $it) {
        $hasSub = !empty($it['children']);
        $url    = function_exists('getChannelUrl') ? getChannelUrl($it) : (string)($it['_url'] ?? '#');
        $target = ($it['type'] ?? '') === 'link' ? ' target="' . e($it['link_target'] ?: '_self') . '"' : '';
        $name   = e($it['name']);
        // 当前位置只输出 aria-current；高亮由 style.css 的 [aria-current] 规则负责（不改各主题传入的类）
        $current = class_exists('NavCurrent') ? NavCurrent::attr(NavCurrent::state($it)) : '';
        if ($hasSub) {
            $html .= '<div class="nav-sub-item">';
            $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '"' . $target . $current . $clsAttr . '>'
                  . $name . '<span class="nav-sub-arrow">›</span></a>';
            $html .= '<div class="nav-submenu">' . renderNavDropdownItems($it['children'], $linkClass) . '</div>';
            $html .= '</div>';
        } else {
            $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '"' . $target . $current . $clsAttr . '>' . $name . '</a>';
        }
    }
    return $html;
}

/**
 * 递归渲染导航条目（移动端，缩进展开）
 *
 * @param string $textColor 内联颜色（空字符串则不输出 color）
 * @param string $linkClass 额外的 a 标签 class（默认 default 主题样式）
 */
function renderNavMobileItems(array $items, int $level, string $textColor, string $linkClass = 'block py-2 hover:text-primary text-sm'): string
{
    if (empty($items)) return '';
    $html = '';
    foreach ($items as $it) {
        $url    = function_exists('getChannelUrl') ? getChannelUrl($it) : (string)($it['_url'] ?? '#');
        $target = ($it['type'] ?? '') === 'link' ? ' target="' . e($it['link_target'] ?: '_self') . '"' : '';
        $padLeft = $level * 12;
        $opacity = max(0.6, 1.0 - $level * 0.1);
        $state = class_exists('NavCurrent') ? NavCurrent::state($it) : '';
        $styleParts = [];
        // 当前位置：内联主色压过主题传入的文字色（非当前项保持原内联色）
        if ($state !== '') {
            $styleParts[] = 'color:var(--color-primary, #3B82F6)';
            $styleParts[] = 'font-weight:600';
        } elseif ($textColor !== '') {
            $styleParts[] = 'color:' . e($textColor);
        }
        $styleParts[] = 'opacity:' . ($state !== '' ? '1.00' : number_format($opacity, 2));
        $styleParts[] = 'padding-left:' . $padLeft . 'px';
        $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '"' . $target . ($state !== '' ? NavCurrent::attr($state) : '')
              . ' class="' . htmlspecialchars($linkClass, ENT_QUOTES) . '"'
              . ' style="' . implode('; ', $styleParts) . ';">'
              . e($it['name']) . '</a>';
        if (!empty($it['children'])) {
            $html .= renderNavMobileItems($it['children'], $level + 1, $textColor, $linkClass);
        }
    }
    return $html;
}

/**
 * 静态资源 URL 加版本号（基于文件修改时间），避免浏览器缓存旧的 CSS/JS。
 * 样式或脚本改动/重新生成后 mtime 变化，浏览器自动拉取新版。
 *
 * @param string $path 站内绝对路径，如 '/assets/css/tailwind.css'
 * @return string 带 ?v=<mtime> 的路径；文件不存在时原样返回
 */
function assetVer(string $path): string
{
    $mtime = @filemtime(ROOT_PATH . $path);
    return $mtime ? ($path . '?v=' . $mtime) : $path;
}

/**
 * ★ 许可声明（LICENSE NOTICE）——请勿删除本函数 ★
 *
 * 本函数是《YikaiCMS 软件许可协议》第二条（后台标识条款）的许可执行点：
 *   - 免费使用时，禁止删除、隐藏或修改本函数及其输出的
 *     「Powered by YikaiCMS + 版本链接」标识——删除即违反许可协议；
 *   - 本函数被后台页面（admin/includes/footer.php）依赖调用，
 *     删除本函数将导致后台所有页面运行错误，影响网站正常使用；
 *   - 需要隐藏标识（白标）请取得商业授权：授权生效后本函数自动返回空，
 *     无需改动任何代码。授权购买：https://www.yikaicms.com
 *
 * 免费使用显示「Powered by YikaiCMS + 版本链接」；有有效商业授权返回空。
 * 判定与标识保持单点，勿在别处复制。
 */
function adminPoweredBy(): string
{
    if (function_exists('license_valid') && license_valid()) {
        return '';
    }
    $html = '<div class="mt-1 text-xs text-gray-400">Powered by YikaiCMS';
    if (defined('CMS_VERSION')) {
        $html .= ' <a href="https://yikaicms.com" target="_blank" rel="noopener" class="text-gray-500 hover:text-primary">v' . e(CMS_VERSION) . '</a>';
    }
    return $html . '</div>';
}

/**
 * 吸顶头部「滚动时略微透明」效果（挂在 ik_footer_scripts 钩子，各主题通用）。
 * 仅当 header_sticky=1 且 header_scroll_opacity<100 时输出；目标为 <header id="siteHeader">。
 */
/**
 * URL 安全过滤：只放行站内相对路径与白名单协议，挡掉 javascript:/data: 等伪协议。
 *
 * 用于任何「由管理员填写、最终进入 href」的字段（友情链接、社交账号、
 * 下载外链等）。仅做 HTML 转义并不够——转义能防属性逃逸，但 javascript:
 * 伪协议本身仍可点击执行，对前台即是面向全体访客的存储型 XSS。
 * 不合法返回空串，调用方据此不渲染链接。
 *
 * @param string $url  待校验地址
 * @return string      安全地址；不合法为空串
 */
function safeUrl(string $url): string
{
    // v1.18.6 起委托 UrlPolicy（security.php 顶部已加载）——URL 规则只有一个权威实现
    return UrlPolicy::href($url);
}

/**
 * 本次请求是否渲染过代码块（<pre>）。正文的几个出口（renderContent、parseShortcodes、
 * Blox 文本/产品字段元素）把产出喂进来；renderCodeCopy() 据此决定是否输出脚本。
 * 不传参只读不记。
 */
function codeBlockSeen(?string $html = null): bool
{
    static $seen = false;
    if (!$seen && $html !== null && stripos($html, '<pre') !== false) {
        $seen = true;
    }
    return $seen;
}

/**
 * 代码块「复制」按钮 + 语言标签（前台 footer 输出，各主题通用）。
 *
 * 只在本页正文真的出了代码块时输出（codeBlockSeen），日料培训这类站点页尾不再挂无关脚本；
 * 存量文章无需改动即可生效。版本参数用文件修改时间（assetVer），不向外暴露 CMS 版本号。
 */
function renderCodeCopy(): void
{
    if (!codeBlockSeen()) {
        return;
    }
    $i18n = json_encode([
        'copy'   => __('code_copy'),
        'copied' => __('code_copied'),
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

    echo '<script>window.__ykCodeCopyI18n=' . $i18n . ';</script>';
    echo '<script src="' . e(assetVer('/assets/js/code-copy.js')) . '" defer></script>';
}

function renderHeaderScrollFade(): void
{
    if ((string) config('header_sticky', '0') !== '1') return;
    $op = (int) config('header_scroll_opacity', 100);
    if ($op >= 100 || $op < 50) return; // 100=关闭
    $opv = rtrim(rtrim(number_format($op / 100, 2), '0'), '.');
    echo '<style>#siteHeader{transition:opacity .3s ease}#siteHeader.is-scrolled{opacity:' . $opv . '}</style>'
       . '<script>(function(){var h=document.getElementById("siteHeader");if(!h)return;'
       . 'function s(){h.classList.toggle("is-scrolled",window.scrollY>20);}'
       . 'window.addEventListener("scroll",s,{passive:true});s();})();</script>' . "\n";
}

function parseShortcodes(string $content): string
{
    // 模板标签 {yk:...}（见 includes/TagEngine.php 与 docs/template-tags.md）
    if (class_exists('TagEngine')) {
        $content = TagEngine::render($content);
    }

    // 表单短码
    $content = preg_replace_callback('/\[form-([a-zA-Z0-9_-]+)\]/', function ($matches) {
        return renderFormTemplate($matches[1]);
    }, $content);

    // 轮播图短码
    $content = preg_replace_callback('/\[banner-([a-zA-Z0-9_-]+)\]/', function ($matches) {
        return renderBannerShortcode($matches[1]);
    }, $content);

    // 时间线短码：[timeline]   /   [timeline layout="horizontal"]   /   [timeline layout="compact" limit="5"]
    $content = preg_replace_callback('/\[timeline(\s+[^\]]*)?\]/', function ($matches) {
        $opts = [];
        if (!empty($matches[1])) {
            if (preg_match_all('/(\w+)\s*=\s*"([^"]*)"/', $matches[1], $mm)) {
                foreach ($mm[1] as $i => $k) {
                    $opts[$k] = $mm[2][$i];
                }
            }
        }
        return function_exists('timelineBlock') ? timelineBlock($opts) : '';
    }, $content);

    // 地图短码：[map] —— 联系我们设置里的地图/二维码，可放进任意正文、单页、区块
    $content = preg_replace_callback('/\[map\]/', static function () {
        require_once __DIR__ . '/contact_parts.php';
        return renderContactMapHtml();
    }, $content);

    // 联系卡片短码：[contact-cards] / [contact-cards cols="3"]（cols 支持 2/3/4，缺省按卡片数自适应）
    $content = preg_replace_callback('/\[contact-cards(\s+[^\]]*)?\]/', static function ($m) {
        require_once __DIR__ . '/contact_parts.php';
        $cards = contactCardsData();
        if (empty($cards)) {
            return '';
        }
        $cols = '';
        if (!empty($m[1]) && preg_match('/cols\s*=\s*"(\d+)"/', $m[1], $mm)) {
            $cols = $mm[1];
        }
        $grid = match ($cols) {
            '2' => 'md:grid-cols-2',
            '3' => 'md:grid-cols-3',
            '4' => 'md:grid-cols-2 lg:grid-cols-4',
            default => contactGridCols(count($cards)),
        };
        return renderContactCardsHtml($cards, $grid);
    }, $content);

    // 相册短码：[album-12] 在正文内内嵌一个相册网格 + 灯箱
    $content = preg_replace_callback('/\[album-(\d+)\]/', function ($matches) {
        return renderAlbumShortcode((int)$matches[1]);
    }, $content);

    codeBlockSeen($content);
    return $content;
}

/**
 * 渲染相册短码为网格缩略图 + 自包含灯箱
 * 用法：在任意页面正文中写 [album-<相册ID>]，即可内嵌该相册。
 * 灯箱自包含（唯一实例 id），可用于 page 型页面，且同页多个相册互不干扰。
 */
function renderAlbumShortcode(int $albumId): string
{
    if ($albumId <= 0) {
        return '';
    }
    $album = albumModel()->findWhere(['id' => $albumId, 'status' => 1]);
    if (!$album) {
        return '<!-- album not found: ' . $albumId . ' -->';
    }
    $photos = albumPhotoModel()->where(['album_id' => $albumId, 'status' => 1]);
    if (empty($photos)) {
        return '<!-- album empty: ' . $albumId . ' -->';
    }

    $uid = 'albsc' . $albumId . dechex(crc32(($album['name'] ?? '') . count($photos)));

    $masonry = ($album['layout'] ?? 'grid') === 'masonry';

    if ($masonry) {
        // 流布局（瀑布流）：CSS columns，保留图片原始比例
        $html = '<div class="not-prose gap-4 my-6" style="columns:2;column-gap:1rem" data-album-masonry>';
        foreach ($photos as $photo) {
            $full  = e($photo['image']);
            $thumb = e(function_exists('thumbnail') ? thumbnail($photo['image'], 'medium') : $photo['image']);
            $title = e($photo['title'] ?? '');
            $html .= '<div class="group" style="break-inside:avoid;margin-bottom:1rem">';
            $html .= '<a href="' . $full . '" data-lb="' . $uid . '" data-title="' . $title . '"'
                   . ' class="block rounded-lg overflow-hidden bg-gray-100">';
            $html .= '<img loading="lazy" src="' . $thumb . '" alt="' . $title . '"'
                   . ' class="w-full h-auto group-hover:opacity-90 transition duration-300"></a>';
            if ($title !== '') {
                $html .= '<p class="text-center text-sm text-gray-600 mt-2">' . $title . '</p>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';
        // 响应式列数（窄屏 2 列，中屏 3 列，宽屏 4 列）
        $html .= '<style>@media(min-width:768px){[data-album-masonry]{columns:3!important}}@media(min-width:1024px){[data-album-masonry]{columns:4!important}}</style>';
    } else {
        // 网格：等比方形缩略图
        $html = '<div class="not-prose grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4 my-6">';
        foreach ($photos as $photo) {
            $full  = e($photo['image']);
            $thumb = e(function_exists('thumbnail') ? thumbnail($photo['image'], 'medium') : $photo['image']);
            $title = e($photo['title'] ?? '');
            $html .= '<div class="group">';
            $html .= '<a href="' . $full . '" data-lb="' . $uid . '" data-title="' . $title . '"'
                   . ' class="block aspect-square rounded-lg overflow-hidden bg-gray-100">';
            $html .= '<img loading="lazy" src="' . $thumb . '" alt="' . $title . '"'
                   . ' class="w-full h-full object-cover group-hover:scale-110 transition duration-300"></a>';
            if ($title !== '') {
                $html .= '<p class="text-center text-sm text-gray-600 mt-2">' . $title . '</p>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';
    }

    $imgsJson = json_encode(array_map(function ($p) {
        return ['src' => $p['image'], 'title' => $p['title'] ?? ''];
    }, $photos), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    $html .= '<div id="' . $uid . '-lb" class="lightbox-overlay" onclick="' . $uid . 'Close(event)">'
           . '<div class="lightbox-content">'
           . '<span class="lightbox-close" onclick="' . $uid . 'Close()">&times;</span>'
           . '<span class="lightbox-nav lightbox-prev" onclick="' . $uid . 'Nav(event,-1)">&lsaquo;</span>'
           . '<img id="' . $uid . '-img" src="" alt="">'
           . '<span class="lightbox-nav lightbox-next" onclick="' . $uid . 'Nav(event,1)">&rsaquo;</span>'
           . '<div class="lightbox-title" id="' . $uid . '-title"></div>'
           . '</div></div>';
    $html .= '<script>(function(){var imgs=' . $imgsJson . ',i=0,uid="' . $uid . '";'
           . 'function show(){document.getElementById(uid+"-img").src=imgs[i].src;'
           . 'document.getElementById(uid+"-title").textContent=imgs[i].title||"";}'
           . 'window[uid+"Close"]=function(e){if(!e||e.target.id===uid+"-lb"){'
           . 'document.getElementById(uid+"-lb").classList.remove("active");document.body.style.overflow="";}};'
           . 'window[uid+"Nav"]=function(e,d){e.stopPropagation();i=(i+d+imgs.length)%imgs.length;show();};'
           . 'document.querySelectorAll("[data-lb=\'"+uid+"\']").forEach(function(el,idx){'
           . 'el.addEventListener("click",function(e){e.preventDefault();i=idx;show();'
           . 'document.getElementById(uid+"-lb").classList.add("active");document.body.style.overflow="hidden";});});'
           . '})();</script>';

    return $html;
}

/**
 * 渲染轮播图短码为 Swiper 轮播
 *
 * Builder bootstrap 在调用此函数前加载轮播元素类；functions.php 自身先于
 * builder 类装载，因此静态分析无法从本文件的加载顺序证明该类型存在。
 * @psalm-suppress UndefinedClass
 */
function renderBannerShortcode(string $slug): string
{
    $group = getBannerGroup($slug);
    if (!$group) {
        return '<!-- banner group not found: ' . e($slug) . ' -->';
    }

    $banners = getBanners($slug, 20);
    if (empty($banners)) {
        return '<!-- banner empty: ' . e($slug) . ' -->';
    }

    $runtime = HomeBloxBlockSchema::bannerGroupRuntimeConfig($group);
    $runtimeAttributes = HomeBloxBlockSchema::bannerRuntimeAttributes($runtime);
    if (!empty($group['fullscreen'])) {
        // 传统分组的既有语义是仅桌面满屏；移动端仍采用分组的移动高度。
        $runtimeAttributes .= ' data-blox-screen-desktop="1"';
    }
    $uid = 'banner-sc-' . $slug . '-' . mt_rand(1000, 9999);

    $html = '';

    // 短代码可出现在非首页，资源需要自包含；加载器会复用页面已有脚本。
    $html .= '<link rel="stylesheet" href="' . e(assetVer('/assets/swiper/swiper-bundle.min.css')) . '">';
    $html .= '<link rel="stylesheet" href="' . e(assetVer('/assets/css/yikay-banner.css')) . '">';

    // Swiper 容器
    $html .= '<div id="' . e($uid) . '" class="swiper ' . e($uid) . '"' . $runtimeAttributes . '>';
    $html .= '<div class="swiper-wrapper">';

    $bannerCount = count($banners);
    for ($bannerIndex = 0; $bannerIndex < $bannerCount; $bannerIndex++) {
        $b = HomeBannerItemElement::normalize($banners[$bannerIndex]);
        $html .= '<div class="swiper-slide"' . HomeBannerItemElement::motionAttributes($b) . '>';
        $html .= HomeBannerItemElement::responsiveLinkedMediaHtml($b);
        if ($b['title']) {
            $html .= '<div class="absolute inset-0 flex items-center justify-center bg-black/30 pointer-events-none">';
            $html .= '<div class="text-center text-white px-4 w-full max-w-4xl">';
            $html .= '<h2 class="text-2xl md:text-4xl font-bold mb-3" data-blox-layer style="--blox-layer-order:1">' . e($b['title']) . '</h2>';
            if ($b['subtitle']) {
                $html .= '<p class="text-base md:text-xl" data-blox-layer style="--blox-layer-order:2">' . e($b['subtitle']) . '</p>';
            }
            if (!empty($b['btn1_text']) || !empty($b['btn2_text'])) {
                $html .= '<div class="flex flex-wrap justify-center gap-4 mt-5 pointer-events-auto" data-blox-layer style="--blox-layer-order:3">';
                if (!empty($b['btn1_text'])) {
                    $html .= '<a href="' . e($b['btn1_url'] ?: '#') . '" class="bg-white text-gray-800 hover:bg-gray-100 px-6 py-2.5 rounded-full font-semibold transition">' . e($b['btn1_text']) . '</a>';
                }
                if (!empty($b['btn2_text'])) {
                    $html .= '<a href="' . e($b['btn2_url'] ?: '#') . '" class="border-2 border-white text-white hover:bg-white/20 px-6 py-2.5 rounded-full font-semibold transition">' . e($b['btn2_text']) . '</a>';
                }
                $html .= '</div>';
            }
            $html .= '</div></div>';
        }
        $html .= '</div>';
    }

    $html .= '</div>';
    $html .= '<div class="swiper-pagination"></div>';
    if (count($banners) > 1) {
        $html .= '<div class="swiper-button-prev"></div>';
        $html .= '<div class="swiper-button-next"></div>';
    }
    $html .= '</div>';

    $uidJson = json_encode($uid, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    $swiperJsJson = json_encode(assetVer('/assets/swiper/swiper-bundle.min.js'), JSON_UNESCAPED_SLASHES);
    $policyJsJson = json_encode(assetVer('/assets/js/yikay-video-policy.js'), JSON_UNESCAPED_SLASHES);
    $runtimeJsJson = json_encode(assetVer('/assets/js/yikay-banner.js'), JSON_UNESCAPED_SLASHES);
    $html .= '<script>(function(){';
    $html .= 'var root=document.getElementById(' . $uidJson . ');if(!root)return;';
    $html .= 'function init(){if(window.BloxBanner)window.BloxBanner.init(root);}';
    $html .= 'function load(src,ready,next){if(ready()){next();return;}';
    $html .= 'var found=Array.prototype.some.call(document.scripts,function(s){return s.src&&s.src.indexOf(src.split("?")[0])!==-1;});';
    $html .= 'if(!found){var script=document.createElement("script");script.src=src;script.onload=next;document.body.appendChild(script);return;}';
    $html .= 'var tries=0,timer=setInterval(function(){if(ready()||++tries>100){clearInterval(timer);if(ready())next();}},50);}';
    $html .= 'load(' . $swiperJsJson . ',function(){return typeof window.Swiper==="function";},function(){';
    $html .= 'load(' . $policyJsJson . ',function(){return !!window.BloxVideoPolicy;},function(){';
    $html .= 'load(' . $runtimeJsJson . ',function(){return !!window.BloxBanner;},init);});});';
    $html .= '})();</script>';

    return $html;
}

/**
 * 检测 fields 内容是否为旧版 JSON 格式
 */
function isJsonFields(string $fieldsRaw): bool
{
    $trimmed = ltrim($fieldsRaw);
    if ($trimmed === '' || $trimmed[0] !== '[') {
        return false;
    }
    $decoded = json_decode($trimmed, true);
    return is_array($decoded) && !empty($decoded) && isset($decoded[0]['key']);
}

/**
 * Read either the legacy JSON schema or the text schema into one canonical field shape.
 * Malformed JSON fails closed instead of silently falling through to an empty text form.
 */
function formFieldsFromStored(string $fieldsRaw): array
{
    if (!isJsonFields($fieldsRaw)) return parseFormTags($fieldsRaw);
    $decoded = json_decode($fieldsRaw, true);
    if (!is_array($decoded)) return [];
    $fields = [];
    foreach ($decoded as $field) {
        if (!is_array($field) || (array_key_exists('enabled', $field) && empty($field['enabled']))) continue;
        $type = strtolower((string) ($field['type'] ?? 'text'));
        $name = (string) ($field['key'] ?? $field['name'] ?? '');
        $options = FormFieldContract::options($field['options'] ?? []);
        $accept = $field['accept'] ?? [];
        if (is_string($accept)) $accept = explode(',', $accept);
        if (!is_array($accept)) $accept = [];
        $fields[] = [
            'type' => $type,
            'name' => $name,
            'key' => $name,
            'label' => (string) ($field['label'] ?? $name),
            'required' => !empty($field['required']),
            'placeholder' => (string) ($field['placeholder'] ?? ''),
            'options' => $options,
            'min' => trim((string) ($field['min'] ?? '')),
            'max' => trim((string) ($field['max'] ?? '')),
            'step' => trim((string) ($field['step'] ?? '')),
            'value' => (string) ($field['value'] ?? $field['placeholder'] ?? ''),
            'accept' => array_values(array_unique(array_filter(array_map(
                static fn(mixed $v): string => strtolower(trim(ltrim((string) $v, '.'))), $accept
            ), static fn(string $v): bool => $v !== ''))),
            'max_size' => (int) ($field['max_size'] ?? 0),
        ];
    }
    return $fields;
}

/**
 * 将旧版 JSON 字段数组转换为 CF7 风格模板文本
 * $submitLabel：按钮文字，缺省为通用「提交」（产品询盘传「提交询盘」）
 */
function jsonFieldsToTemplate(array $fields, ?string $submitLabel = null): string
{
    $lines = [];
    $inGrid = false;

    foreach ($fields as $field) {
        if (array_key_exists('enabled', $field) && empty($field['enabled'])) {
            continue;
        }
        $key = $field['key'] ?? '';
        $label = e((string) ($field['label'] ?? $key));
        $type = $field['type'] ?? 'text';
        $required = !empty($field['required']);
        $placeholder = $field['placeholder'] ?? '';
        $reqMark = $required ? ' <span class="text-red-500">*</span>' : '';
        $reqStar = $required ? '*' : '';
        $quoted = static fn(string $value): string => '"' . str_replace('"', '”', $value) . '"';
        $phPart = $placeholder !== '' ? ' ' . $quoted((string) $placeholder) : '';
        $attrs = '';
        if (in_array($type, ['number', 'date'], true)) {
            foreach (['min', 'max', 'step'] as $attr) {
                $value = trim((string) ($field[$attr] ?? ''));
                if ($value !== '') $attrs .= ' ' . $attr . ':' . preg_replace('/\s+/', '', $value);
            }
        } elseif ($type === 'hidden') {
            $phPart = ' ' . $quoted((string) ($field['value'] ?? $placeholder));
        } elseif ($type === 'file') {
            $accept = is_array($field['accept'] ?? null)
                ? implode(',', $field['accept'])
                : (string) ($field['accept'] ?? '');
            $phPart = $accept !== '' ? ' ' . $quoted($accept) : '';
            $maxSize = (int) ($field['max_size'] ?? 0);
            if ($maxSize > 0) $attrs .= ' max:' . $maxSize;
        }

        // hidden 参与提交与指纹，但不能占一个可见 grid 单元或泄露后台字段标签。
        if ($type === 'hidden') {
            $lines[] = '[hidden' . $reqStar . ' ' . $key . $phPart . ']';
            continue;
        }

        // textarea 独占一行，先关闭 grid
        if ($type === 'textarea') {
            if ($inGrid) {
                $lines[] = '</div>';
                $lines[] = '';
                $inGrid = false;
            }
            $lines[] = '<div class="mt-4">';
            $lines[] = '    <label class="block">' . $label . $reqMark;
            $lines[] = '    [textarea' . $reqStar . ' ' . $key . $phPart . ']';
            $lines[] = '    </label>';
            $lines[] = '</div>';
            continue;
        }

        // 其他类型放入 grid
        if (!$inGrid) {
            $lines[] = '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">';
            $inGrid = true;
        }

        if (in_array($type, ['select', 'radio', 'checkbox'], true)) {
            $options = FormFieldContract::options($field['options'] ?? []);
            $optParts = '';
            foreach ($options as $opt) {
                $optParts .= ' ' . $quoted($opt);
            }
            $isChoiceGroup = in_array($type, ['radio', 'checkbox'], true);
            $lines[] = $isChoiceGroup ? '<fieldset>' : '<div>';
            $lines[] = $isChoiceGroup
                ? '    <legend>' . $label . $reqMark . '</legend>'
                : '    <label class="block">' . $label . $reqMark;
            $placeholderPart = $type === 'select' ? ' ' . $quoted((string) $placeholder) : '';
            $lines[] = '    [' . $type . $reqStar . ' ' . $key . $placeholderPart . $optParts . ']';
            if (!$isChoiceGroup) $lines[] = '    </label>';
            $lines[] = $isChoiceGroup ? '</fieldset>' : '</div>';
            continue;
        }

        $lines[] = '<div>';
        $lines[] = '    <label class="block">' . $label . $reqMark;
        $lines[] = '    [' . $type . $reqStar . ' ' . $key . $phPart . $attrs . ']';
        $lines[] = '    </label>';
        $lines[] = '</div>';
    }

    if ($inGrid) {
        $lines[] = '</div>';
    }

    $lines[] = '';
    $lines[] = '<div class="mt-4">';
    $lines[] = '    [submit "' . str_replace('"', '', $submitLabel ?? __('form_submit')) . '"]';
    $lines[] = '</div>';

    return implode("\n", $lines);
}

/** 表单标签的唯一解析正则；后台校验、前台渲染和提交处理必须共用。 */
function formTagPattern(): string
{
    return '/\[(text|email|tel|textarea|number|date|url|select|radio|checkbox|file|hidden)(\*?)\s+([a-zA-Z][a-zA-Z0-9_-]{0,39})((?:\s+(?:"[^"]*"|[^\]\s]+))*)\]/i';
}

/** @return array{type:string,name:string,required:bool,placeholder:string,options:array,min:string,max:string,step:string,value:string,accept:array,max_size:int} */
function formTagFromMatch(array $match): array
{
    $type = strtolower((string) ($match[1] ?? 'text'));
    $arguments = trim((string) ($match[4] ?? ''));
    $quoted = [];
    $tokens = [];
    if ($arguments !== '') {
        preg_match_all('/"([^"]*)"|([^\s]+)/', $arguments, $parts, PREG_SET_ORDER);
        foreach ($parts as $part) {
            if (str_starts_with((string) ($part[0] ?? ''), '"')) $quoted[] = (string) ($part[1] ?? '');
            elseif (($part[2] ?? '') !== '') $tokens[] = $part[2];
        }
    }
    $attrs = ['min' => '', 'max' => '', 'step' => ''];
    $maxSize = 0;
    foreach ($tokens as $token) {
        if (preg_match('/^(min|max|step):(.+)$/i', $token, $m)) $attrs[strtolower($m[1])] = $m[2];
        elseif (preg_match('/^max:(\d+)$/i', $token, $m)) $maxSize = (int) $m[1];
    }
    if ($type === 'file' && preg_match('/(?:^|\s)max:(\d+)(?:\s|$)/i', $arguments, $m)) {
        $maxSize = (int) $m[1];
    }
    $placeholder = '';
    $options = [];
    if ($type === 'select') {
        $placeholder = (string) array_shift($quoted);
        $options = FormFieldContract::options($quoted);
    } elseif (in_array($type, ['radio', 'checkbox'], true)) {
        $options = FormFieldContract::options($quoted);
    }
    $accept = [];
    if ($type === 'file' && isset($quoted[0])) {
        $accept = array_values(array_unique(array_filter(array_map(
            static fn(string $ext): string => strtolower(trim(ltrim($ext, '.'))),
            explode(',', $quoted[0])
        ), static fn(string $ext): bool => $ext !== '')));
    }
    return [
        'type' => $type,
        'name' => (string) ($match[3] ?? ''),
        'required' => ($match[2] ?? '') === '*',
        'placeholder' => $type === 'select' ? $placeholder
            : (!in_array($type, ['radio', 'checkbox', 'file', 'hidden'], true) ? ($quoted[0] ?? '') : ''),
        'options' => $options,
        'min' => $attrs['min'],
        'max' => $attrs['max'],
        'step' => $attrs['step'],
        'value' => $type === 'hidden' ? ($quoted[0] ?? '') : '',
        'accept' => $accept,
        'max_size' => $maxSize,
    ];
}

/** 后台保存时拒绝无效边界，避免浏览器与服务端对同一字段作不同解释。 */
function formTagConfigurationValid(array $field): bool
{
    $type = (string) ($field['type'] ?? '');
    if (in_array($type, ['select', 'radio', 'checkbox'], true)) {
        return FormFieldContract::options($field['options'] ?? []) !== [];
    }
    if ($type === 'file') {
        $allowed = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];
        $accept = $field['accept'] ?? [];
        return is_array($accept) && $accept !== [] && count(array_diff($accept, $allowed)) === 0
            && (int) ($field['max_size'] ?? 0) >= 1 && (int) ($field['max_size'] ?? 0) <= 10;
    }
    if ($type === 'number') {
        require_once __DIR__ . '/FormDecimal.php';
        foreach (['min', 'max', 'step'] as $attr) {
            $value = (string) ($field[$attr] ?? '');
            if ($value !== '' && !FormDecimal::valid($value)) return false;
        }
        if (($field['min'] ?? '') !== '' && ($field['max'] ?? '') !== ''
            && FormDecimal::compare((string) $field['min'], (string) $field['max']) > 0) return false;
        return ($field['step'] ?? '') === '' || FormDecimal::compare((string) $field['step'], '0') > 0;
    }
    if ($type === 'date') {
        $utc = new DateTimeZone('UTC');
        foreach (['min', 'max'] as $attr) {
            $value = (string) ($field[$attr] ?? '');
            $date = $value === '' || preg_match('/^(?!0000)\d{4}-\d{2}-\d{2}$/D', $value) !== 1
                ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $value, $utc);
            if ($value !== '' && (!$date || $date->format('Y-m-d') !== $value)) return false;
        }
        if (($field['min'] ?? '') !== '' && ($field['max'] ?? '') !== '' && $field['min'] > $field['max']) return false;
        return ($field['step'] ?? '') === '' || preg_match('/^[1-9]\d*$/D', (string) $field['step']) === 1;
    }
    return true;
}

/** Duplicate or infrastructure-owned names make request interpretation ambiguous. */
function formFieldSetValid(array $fields): bool
{
    $reserved = array_fill_keys([
        'hp_url', 'form_slug', 'form_ts', 'form_sig', 'form_nonce', 'captcha_code', 'product_id',
        'product_title', 'product_sig', '_lang', '_token', 'action',
        // 2.4.0 询盘来源：页面语言（随产品签名提交）与询盘记录里的系统键（InquiryAttribution）
        'page_lang', '_yk_inquiry',
    ], true);
    $seen = [];
    foreach ($fields as $field) {
        $name = (string) ($field['name'] ?? $field['key'] ?? '');
        if ($name === '' || isset($reserved[$name]) || isset($seen[$name]) || !formTagConfigurationValid($field)) return false;
        $seen[$name] = true;
    }
    return $seen !== [];
}

/**
 * 解析 CF7 风格模板中的所有字段标签
 * 返回 [{type, name, required, placeholder, options}, ...]
 * 不包含 submit 标签
 */
function parseFormTags(string $template): array
{
    $tags = [];
    preg_match_all(formTagPattern(), $template, $matches, PREG_SET_ORDER);

    foreach ($matches as $m) {
        $tags[] = formTagFromMatch($m);
    }

    return $tags;
}

/**
 * 将单个 CF7 标签渲染为 HTML 表单元素
 */
function renderFormTagHtml(array $tag): string
{
    $name = e($tag['name'] ?? '');
    $req = !empty($tag['required']) ? ' required' : '';
    $ph = e($tag['placeholder'] ?? '');
    $cls = 'w-full border border-gray-300 rounded-lg px-4 py-2.5 focus:outline-none focus:ring-2 focus:ring-primary/30 focus:border-primary';

    switch ($tag['type']) {
        case 'textarea':
            return '<textarea name="' . $name . '" rows="4" class="' . $cls . '" placeholder="' . $ph . '"' . $req . '>'
                . e((string) ($tag['value'] ?? '')) . '</textarea>';

        case 'select':
            $html = '<select name="' . $name . '" class="' . $cls . '"' . $req . '>';
            $placeholder = e((string) ($tag['placeholder'] ?? ''));
            $html .= '<option value="">' . $placeholder . '</option>';
            foreach (FormFieldContract::options($tag['options'] ?? []) as $opt) {
                $eopt = e($opt);
                $html .= '<option value="' . $eopt . '">' . $eopt . '</option>';
            }
            $html .= '</select>';
            return $html;

        case 'radio':
            $html = '<div class="flex flex-wrap gap-4">';
            foreach (FormFieldContract::options($tag['options'] ?? []) as $opt) {
                $eopt = e($opt);
                $html .= '<label class="inline-flex items-center gap-2 cursor-pointer">';
                $html .= '<input type="radio" name="' . $name . '" value="' . $eopt . '" class="accent-primary"' . $req . '>';
                $html .= '<span>' . $eopt . '</span></label>';
            }
            $html .= '</div>';
            return $html;

        case 'checkbox':
            $html = '<div class="flex flex-wrap gap-4">';
            foreach (FormFieldContract::options($tag['options'] ?? []) as $opt) {
                $eopt = e($opt);
                $html .= '<label class="inline-flex items-center gap-2 cursor-pointer">';
                $html .= '<input type="checkbox" name="' . $name . '[]" value="' . $eopt . '" class="accent-primary">';
                $html .= '<span>' . $eopt . '</span></label>';
            }
            $html .= '</div>';
            return $html;

        case 'hidden':
            return '<input type="hidden" name="' . $name . '" value="' . e((string) ($tag['value'] ?? '')) . '">';

        case 'file':
            $accept = implode(',', array_map(static fn(string $ext): string => '.' . $ext, $tag['accept'] ?? []));
            return '<input type="file" name="' . $name . '" class="' . $cls . '" accept="' . e($accept) . '"' . $req . '>';

        case 'submit':
            $text = e($tag['text'] ?? __('form_submit'));
            return '<button type="submit" class="bg-primary hover:bg-secondary text-white px-6 py-2.5 rounded-lg transition">' . $text . '</button>';

        default:
            $inputType = in_array($tag['type'], ['email', 'tel', 'number', 'url', 'date']) ? $tag['type'] : 'text';
            $bounds = '';
            if (in_array($inputType, ['number', 'date'], true)) {
                foreach (['min', 'max', 'step'] as $attr) {
                    if (($tag[$attr] ?? '') !== '') $bounds .= ' ' . $attr . '="' . e((string) $tag[$attr]) . '"';
                }
                if ($inputType === 'number' && ($tag['step'] ?? '') === '') $bounds .= ' step="any"';
            }
            $value = array_key_exists('value', $tag) ? ' value="' . e((string) $tag['value']) . '"' : '';
            return '<input type="' . e($inputType) . '" name="' . $name . '" class="' . $cls . '" placeholder="' . $ph . '"' . $value . $bounds . $req . '>';
    }
}

function renderFormCaptcha(bool $enabled): string
{
    if (!$enabled) return '';
    return '<div class="form-captcha" style="display:flex;gap:10px;align-items:center;margin:0 0 1rem">'
        . '<input type="text" name="captcha_code" required autocomplete="off" maxlength="6" aria-label="' . e(__('form_captcha')) . '" placeholder="' . e(__('form_captcha')) . '" style="flex:1;min-width:0;padding:.6rem .85rem;border:1px solid #d1d5db;border-radius:.5rem;font-size:1rem;outline:none">'
        . '<button type="button" aria-label="' . e(__('form_captcha_refresh')) . '" onclick="var i=this.querySelector(\'img\');i.src=i.src.split(\'?\')[0]+\'?\'+Date.now()" style="padding:0;border:0;background:none;cursor:pointer;flex:none">'
        . '<img src="/captcha.php" alt="' . e(__('form_captcha')) . '" style="height:42px;width:120px;border-radius:.5rem;border:1px solid #e5e7eb">'
        . '</button></div>';
}

/** 读取模板当前语言字段，所有表单入口必须复用这一回退规则。 */
function formTemplateFieldsRaw(array $template): string
{
    $lang = function_exists('siteLang') ? siteLang() : (string) config('site_lang', 'zh-CN');
    $fieldsRaw = (string) ($template['fields'] ?? '');
    $localized = (string) ($template['fields_' . $lang] ?? '');
    // 表单模板只有 en / ja 两种语言列；其它语言的字段存 metas（WordPress 导入 CF7 翻译时写入，2.0.4）
    if (trim($localized) === '' && !array_key_exists('fields_' . $lang, $template) && (int) ($template['id'] ?? 0) > 0 && function_exists('getMeta')) {
        $localized = (string) (getMeta('form_template_lang', (int) $template['id'], 'fields_' . $lang) ?? '');
    }
    return trim($localized) !== '' ? $localized : $fieldsRaw;
}

/** 提交成功提示：当前语言列 → metas 里的语言版本 → 基础提示 → 默认文案。 */
function formTemplateSuccessMessage(array $template): string
{
    $lang = function_exists('siteLang') ? siteLang() : (string) config('site_lang', 'zh-CN');
    $message = (string) ($template['success_message_' . $lang] ?? '');
    if ($message === '' && !array_key_exists('success_message_' . $lang, $template) && (int) ($template['id'] ?? 0) > 0 && function_exists('getMeta')) {
        $message = (string) (getMeta('form_template_lang', (int) $template['id'], 'success_' . $lang) ?? '');
    }
    if ($message === '') $message = (string) ($template['success_message'] ?? '');
    return $message !== '' ? $message : __('fd_default_success_msg');
}

/**
 * 渲染已保存模板的字段区。旧 JSON 与文本模板先进入同一字段合同再输出。
 *
 * @param array<string,string> $defaults 仅用于服务端提供的默认展示值；hidden 永远使用模板配置值。
 */
/** $submitLabel：模板的 [submit] 没写文字时用的按钮文字（缺省为通用「提交」）。 */
function renderStoredFormFields(array $template, array $defaults = [], ?string $submitLabel = null): string
{
    $fieldsRaw = formTemplateFieldsRaw($template);
    if (trim($fieldsRaw) === '') return '';
    $fields = formFieldsFromStored($fieldsRaw);
    if (!formFieldSetValid($fields)) return '';
    if (isJsonFields($fieldsRaw)) $fieldsRaw = jsonFieldsToTemplate($fields, $submitLabel);

    $rendered = preg_replace_callback(formTagPattern(), static function (array $match) use ($defaults): string {
        $tag = formTagFromMatch($match);
        $name = (string) ($tag['name'] ?? '');
        if (($tag['type'] ?? '') !== 'hidden' && array_key_exists($name, $defaults)) {
            $tag['value'] = $defaults[$name];
        }
        return renderFormTagHtml($tag);
    }, $fieldsRaw);
    if (!is_string($rendered)) return '';

    $captcha = renderFormCaptcha(!empty($template['captcha']));
    $rendered = preg_replace_callback('/\[submit(?:\s+"([^"]*)")?\]/', static function (array $match) use ($captcha, $submitLabel): string {
        return $captcha . renderFormTagHtml(['type' => 'submit', 'text' => $match[1] ?? ($submitLabel ?? __('form_submit'))]);
    }, $rendered);
    if (is_string($rendered) && defined('YK_ADMIN_DRAFT_PREVIEW') && !empty($_SESSION['admin_id'])) {
        return '<fieldset disabled data-yk-draft-preview-form="1">' . $rendered . '</fieldset>';
    }
    return is_string($rendered) ? $rendered : '';
}

function renderProductInquiryFields(string $productTitle): string
{
    try {
        $template = formTemplateModel()->findBySlug('product-inquiry');
        if (!$template) return '';
        // 按钮沿用 1.20 的「提交询盘」（三语）；后台在模板里写了 [submit "…"] 时以模板为准
        return renderStoredFormFields($template, [
            'content' => sprintf((string) __('product_default_inq_msg'), $productTitle),
        ], (string) __('product_btn_submit_inq'));
    } catch (Throwable $error) {
        error_log('Product inquiry template unavailable: ' . get_class($error));
        return '';
    }
}

/**
 * 安全字段可缓存；一次性 nonce 始终留空，由 no-store 端点按 session 动态签发。
 * $signed = false：后台预览用（2.4.0）——蜜罐等布局照常，但不签发时间戳与签名，拿预览页的字段拼出的提交会被拒收。
 */
function renderFormSecurityFields(string $slug, bool $signed = true): string
{
    $timestamp = time();
    $secret = defined('ENCRYPT_KEY') ? (string) ENCRYPT_KEY : '';
    return '<input type="hidden" name="form_slug" value="' . e($slug) . '">'
        . '<input type="hidden" name="_lang" value="' . e(displayLang()) . '">'
        . ($signed
            ? '<input type="hidden" name="form_ts" value="' . $timestamp . '">'
                . '<input type="hidden" name="form_sig" value="' . e(FormSubmissionToken::sign($slug, $timestamp, $secret)) . '">'
                . '<input type="hidden" name="form_nonce" value="">'
            : '')
        . '<input type="text" name="hp_url" tabindex="-1" autocomplete="off" aria-hidden="true" '
        . 'style="position:absolute!important;left:-9999px;top:-9999px;width:1px;height:1px;opacity:0;pointer-events:none">';
}

/** Shared dynamic nonce client. It is safe to append repeatedly; initialization runs once. */
function renderFormNonceClientScript(): string
{
    $error = json_encode(__('form_nonce_fetch_error'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    return '<script>if(!window.ykFormNonce){window.ykFormNonce=function(form){'
        . 'var slug=form.elements.namedItem("form_slug");var field=form.elements.namedItem("form_nonce");'
        . 'if(!slug||!field)return Promise.reject(new Error(' . $error . '));'
        . 'var body=new URLSearchParams();body.set("form_slug",String(slug.value||""));'
        . 'var lang=form.elements.namedItem("_lang");var langValue=lang?String(lang.value||""):"";'
        . 'return fetch("' . BasePath::url('/form_nonce.php') . '?_lang="+encodeURIComponent(langValue),{method:"POST",credentials:"same-origin",cache:"no-store",'
        . 'headers:{"Content-Type":"application/x-www-form-urlencoded;charset=UTF-8"},body:body.toString()})'
        . '.then(function(response){return response.json();}).then(function(data){'
        . 'if(!data||data.code!==0||!data.nonce)throw new Error((data&&data.msg)||' . $error . ');'
        . 'field.value=String(data.nonce);return field.value;});};}</script>';
}

/**
 * 渲染表单模板为HTML（支持 CF7 风格模板和旧版 JSON）
 */
function renderFormTemplate(string $slug): string
{
    $template = formTemplateModel()->findBySlug($slug);
    if (!$template) {
        return '<!-- 表单不存在: ' . e($slug) . ' -->';
    }

    $formId = 'shortcode-form-' . $slug;
    $renderedBody = renderStoredFormFields($template);
    if ($renderedBody === '') return '';

    // 组装完整表单
    $html = '<div class="shortcode-form" id="' . e($formId) . '-wrap">';
    $html .= '<form id="' . e($formId) . '" enctype="multipart/form-data" onsubmit="return submitShortcodeForm(event, \'' . e($slug) . '\')">';
    $html .= renderFormSecurityFields($slug);
    $html .= $renderedBody;
    $html .= '</form>';
    $html .= '<div id="' . e($formId) . '-msg" class="hidden mt-4 p-4 rounded-lg text-sm"></div>';
    $html .= '</div>';

    // 内联 JS（只注入一次）
    $html .= renderFormNonceClientScript() . '<script>';
    $html .= 'if(!window._shortcodeFormInit){window._shortcodeFormInit=true;';
    $html .= 'window.submitShortcodeForm=function(e,slug){';
    $html .= 'e.preventDefault();var form=e.target;var btn=form.querySelector("button[type=submit]");';
    $html .= 'btn.disabled=true;btn.textContent=' . json_encode(__('form_submitting')) . ';';
    $html .= 'window.ykFormNonce(form).then(function(){var fd=new FormData(form);var nonce=form.elements.namedItem("form_nonce");if(nonce)nonce.value="";';
    $html .= 'return fetch("' . BasePath::url('/form_submit.php') . '?_lang="+encodeURIComponent(fd.get("_lang")||""),{method:"POST",body:fd}).then(r=>r.json()).then(function(data){';
    $html .= 'var msgEl=document.getElementById("shortcode-form-"+slug+"-msg");';
    $html .= 'msgEl.classList.remove("hidden","bg-green-50","text-green-600","bg-red-50","text-red-600");';
    $html .= 'if(data.code===0){msgEl.className+=" bg-green-50 text-green-600";msgEl.textContent=data.msg;form.reset();}';
    $html .= 'else{msgEl.className+=" bg-red-50 text-red-600";msgEl.textContent=data.msg;}';
    $html .= 'if(data.refresh_token){["form_ts","form_sig"].forEach(function(key){var field=form.elements.namedItem(key);if(field){field.value=String(data.refresh_token[key]);field.defaultValue=field.value;}});}';
    $html .= 'var _ci=form.querySelector("img[src*=captcha]");if(_ci)_ci.src="' . BasePath::url('/captcha.php') . '?"+Date.now();';
    $html .= 'msgEl.classList.remove("hidden");btn.disabled=false;btn.textContent=' . json_encode(__('form_submit')) . ';';
    $html .= '});}).catch(function(error){var msgEl=document.getElementById("shortcode-form-"+slug+"-msg");if(msgEl){msgEl.className="mt-4 p-4 rounded-lg text-sm bg-red-50 text-red-600";msgEl.textContent=error&&error.message?error.message:' . json_encode(__('form_nonce_fetch_error')) . ';}btn.disabled=false;btn.textContent=' . json_encode(__('form_submit')) . ';});return false;};';
    $html .= '}</script>';

    return $html;
}

/**
 * 时间线事件颜色解析（供后台列表 + 前台 3 个 timeline 分区模板统一使用）。
 * 支持两种取值：
 *   - 预设名：blue/green/yellow/red/purple/cyan/indigo/pink/gray/primary → 返回 Tailwind class
 *   - 自定义十六进制：#rrggbb 或 #rgb → 返回内联 style（圆点纯色、渐变条自动生成深色收尾）
 * 返回 ['dotClass','dotStyle','gradClass','gradStyle']，模板同时输出 class 与 style，二者只生效其一。
 */
function timelineColorParts(string $color): array
{
    $color = trim($color);
    if ($color !== '' && $color[0] === '#' && preg_match('/^#([0-9a-fA-F]{6}|[0-9a-fA-F]{3})$/', $color)) {
        if (strlen($color) === 4) { // #rgb → #rrggbb
            $color = '#' . $color[1] . $color[1] . $color[2] . $color[2] . $color[3] . $color[3];
        }
        $dark = shadeHex($color, -0.18);
        return [
            'dotClass'  => '',
            'dotStyle'  => 'background-color:' . $color . ';',
            'gradClass' => '',
            'gradStyle' => 'background-image:linear-gradient(to right,' . $color . ',' . $dark . ');',
            'textClass' => '',
            // 文字要可读（WCAG AA 4.5:1，浅灰底）：同色相调暗；圆点与渐变仍用原色
            'textStyle' => 'color:' . ColorContrast::readableText($color) . ';',
        ];
    }
    $grad = [
        'blue' => 'from-blue-500 to-blue-600', 'green' => 'from-green-500 to-green-600',
        'yellow' => 'from-yellow-500 to-yellow-600', 'red' => 'from-red-500 to-red-600',
        'purple' => 'from-purple-500 to-purple-600', 'cyan' => 'from-cyan-500 to-cyan-600',
        'indigo' => 'from-indigo-500 to-indigo-600', 'pink' => 'from-pink-500 to-pink-600',
        'gray' => 'from-gray-500 to-gray-600',
    ];
    $dot = [
        'blue' => 'bg-blue-500', 'green' => 'bg-green-500', 'yellow' => 'bg-yellow-500',
        'red' => 'bg-red-500', 'purple' => 'bg-purple-500', 'cyan' => 'bg-cyan-500',
        'indigo' => 'bg-indigo-500', 'pink' => 'bg-pink-500', 'gray' => 'bg-gray-500',
    ];
    // 700 档：600 档的黄 / 绿 / 青在浅底上不到 4.5:1（2.0.5 前台无障碍）
    $text = [
        'blue' => 'text-blue-700', 'green' => 'text-green-700', 'yellow' => 'text-yellow-700',
        'red' => 'text-red-700', 'purple' => 'text-purple-700', 'cyan' => 'text-cyan-700',
        'indigo' => 'text-indigo-700', 'pink' => 'text-pink-700', 'gray' => 'text-gray-600',
    ];
    return [
        'dotClass'  => $dot[$color] ?? 'bg-primary',
        'dotStyle'  => '',
        'gradClass' => $grad[$color] ?? 'from-primary to-secondary',
        'gradStyle' => '',
        'textClass' => $text[$color] ?? 'text-primary',
        'textStyle' => '',
    ];
}

/**
 * 按百分比调亮/调暗十六进制颜色（$pct<0 变暗，>0 变亮），返回 #rrggbb。
 */
function shadeHex(string $hex, float $pct): string
{
    $hex = ltrim($hex, '#');
    if (strlen($hex) !== 6) return '#' . $hex;
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    $adj = static function (int $c) use ($pct): int {
        $v = $pct < 0 ? $c * (1 + $pct) : $c + (255 - $c) * $pct;
        return max(0, min(255, (int) round($v)));
    };
    return sprintf('#%02x%02x%02x', $adj($r), $adj($g), $adj($b));
}

/**
 * 将排版模式 JSON 数据渲染为 HTML
 */
function renderBlocksToHtml(string $blocksJson): string
{
    // 委托页面构建器渲染引擎（单一真相）。见 includes/builder/、yikaicms-docs/design-page-builder.md。
    // 各入口都能用（含只 require functions.php 的后台页）：bootstrap 用 require_once，幂等。
    require_once __DIR__ . '/builder/bootstrap.php';
    return BlockRenderer::render($blocksJson);
}

/**
 * 前台内容正文渲染：
 *   - 构建器页（content_type='blocks' 且有 blocks_data）→ **浏览时**用 BlockRenderer 从 blocks_data
 *     渲染，动态元素（{yk:list} 等）实时拉数据；缓存由页面级 HtmlCache + data_changed 失效兜底。
 *   - 其它 → 走短码解析（保持原行为）。
 * 用于 page.php / detail.php 正文位。
 */
function renderContentBody(array $content): string
{
    // 让 {yk:field}/{yk:if}/{yk:list related} 在正文里能取到「本篇」字段
    if (class_exists('TagEngine')) {
        TagEngine::setItem($content, 'content');
    }
    if (($content['content_type'] ?? '') === 'blocks' && !empty($content['blocks_data'])) {
        return renderBlocksToHtml((string) $content['blocks_data']);
    }
    return parseShortcodes($content['content'] ?? '');
}

/**
 * 为登录管理员渲染可定位的前台 Blox 正文。
 *
 * 编辑上下文只包住正文渲染，防止同页的 Blox Header/Footer 继承页面编辑目标。
 */
function renderFrontEditableContentBody(array $content, int $channelId): string
{
    if ($channelId < 1
        || isCleanFrontendPreview()
        || empty($_SESSION['admin_id'])
        || ($content['content_type'] ?? '') !== 'blocks'
        || empty($content['blocks_data'])) {
        return renderContentBody($content);
    }

    require_once __DIR__ . '/builder/bootstrap.php';
    $previousChannelId = BlockRenderer::$editChannelId;
    try {
        BlockRenderer::$editChannelId = $channelId;
        return renderContentBody($content);
    } finally {
        BlockRenderer::$editChannelId = $previousChannelId;
    }
}

/**
 * 判断单页是否由独立的时间轴数据源渲染。
 *
 * 翻译页 slug 会变化，因此以源语言栏目的 slug 为准；查询结果按翻译组缓存，
 * 避免后台列表逐行判断时产生重复查询。
 */
function isTimelinePageChannel(array $channel): bool
{
    if (($channel['type'] ?? '') !== 'page') {
        return false;
    }

    $slug = (string) ($channel['slug'] ?? '');
    $id = (int) ($channel['id'] ?? 0);
    $sourceId = (int) ($channel['translation_group_id'] ?? 0);
    if ($slug === 'history' || $sourceId <= 0 || $sourceId === $id) {
        return $slug === 'history';
    }

    static $sourceSlugCache = [];
    if (!array_key_exists($sourceId, $sourceSlugCache)) {
        $source = channelModel()->find($sourceId);
        $sourceSlugCache[$sourceId] = (string) ($source['slug'] ?? '');
    }
    return $sourceSlugCache[$sourceId] === 'history';
}

/**
 * 解析栏目在前台自动跳转后真正展示内容的目标。
 *
 * 与 page.php 保持一致：只跟随启用子栏目中的第一项，并限制深度、防止异常父子关系循环。
 */
function pagePrimaryEditTarget(array $channel): array
{
    $target = $channel;
    $visited = [];

    for ($depth = 0; $depth < 12; $depth++) {
        $targetId = (int) ($target['id'] ?? 0);
        if ($targetId <= 0 || isset($visited[$targetId])) {
            break;
        }
        $visited[$targetId] = true;

        if (($target['type'] ?? '') !== 'page' || ($target['redirect_type'] ?? 'auto') !== 'auto') {
            break;
        }

        $children = channelModel()->getByParent($targetId, true);
        $firstChild = $children[0] ?? null;
        if (!is_array($firstChild)) {
            break;
        }
        $target = $firstChild;
    }

    return $target;
}

/** 单页的真实主编辑入口；自动跳转页和动态页面不应进入不会生效的普通 Blox 正文。 */
function pagePrimaryEditUrl(array $channel): string
{
    $target = pagePrimaryEditTarget($channel);
    $targetId = (int) ($target['id'] ?? 0);
    if ($targetId <= 0) {
        return '';
    }

    if (($target['type'] ?? '') === 'album') {
        $albumId = (int) ($target['album_id'] ?? 0);
        return $albumId > 0
            ? '/admin/album_photos.php?id=' . $albumId
            : '/admin/channel.php?edit=' . $targetId . '&tab=main';
    }

    if (($target['type'] ?? '') !== 'page'
        || (($target['redirect_type'] ?? 'auto') === 'url' && !empty($target['redirect_url']))) {
        return '/admin/channel.php?edit=' . $targetId . '&tab=main';
    }

    if (isTimelinePageChannel($target)) {
        $url = '/admin/timeline.php';
        $lang = (string) ($target['lang'] ?? '');
        $defaultLang = (string) config('site_lang', 'zh-CN');
        if ($lang !== '' && $lang !== $defaultLang) {
            $url .= '?lang=' . rawurlencode($lang);
        }
        return $url;
    }

    $url = '/admin/blox_editor.php?id=' . $targetId;
    $sourceId = (int) ($channel['id'] ?? 0);
    if ($sourceId > 0 && $sourceId !== $targetId) {
        $url .= '&from_parent=' . $sourceId;
    }
    return $url;
}

/**
 * 前台就地编辑：内容/产品详情 → 对应后台编辑器 URL（按栏目类型）。空 = 无编辑入口。
 * 供 detail.php / product.php / page.php 给内容区打 data-yk-edit 标记用。
 */
function frontEditUrl(array $content, array $channel): string
{
    $id = (int) ($content['id'] ?? 0);
    if ($id <= 0) {
        return '';
    }
    switch ($channel['type'] ?? '') {
        case 'product':  return '/admin/product_edit.php?id=' . $id;
        case 'download': return '/admin/download_edit.php?id=' . $id;
        case 'job':      return '/admin/job_edit.php?id=' . $id;
        case 'list':     return '/admin/article_edit.php?id=' . $id;
        case 'page':
            return pagePrimaryEditUrl($channel);
        default:         return '/admin/content_edit.php?id=' . $id; // case + 自定义模型
    }
}

/** 前台内容区的 data-yk-edit 属性串（仅登录管理员输出），供模板内联使用 */
function frontEditAttr(array $content, array $channel, string $label = ''): string
{
    // 默认标签随后台语言（原先硬编码中文，英文站管理员看到的浮层是中文）
    if ($label === '') {
        $label = '✎ ' . __('fe_edit_content');
    }
    if (isCleanFrontendPreview() || empty($_SESSION['admin_id'])) {
        return '';
    }
    $url = frontEditUrl($content, $channel);
    if ($url === '') {
        return '';
    }
    return ' data-yk-edit="' . e($url) . '" data-yk-edit-label="' . e($label) . '"';
}

// ============================================================
// 通用元数据辅助函数（基于 yikai_metas 表）
// ============================================================

/**
 * 由内容 type 解析扩展字段 owner_type：
 *   - 已注册的自定义模型 key → 用它本身（字段/值按 model_key 隔离）
 *   - 内置内容类型（article/case/download/job…）→ 归到 'content'（共享一组字段）
 * 内容编辑保存与 {yk:field} 取值共用，保证「存/取」owner_type 一致。
 */
function resolveExtFieldOwner(string $type): string
{
    if ($type === '') {
        return 'content';
    }
    if ($type === 'product') {
        return 'product';
    }
    try {
        if (db()->tableExists('content_models') && in_array($type, contentModelModel()->keys(), true)) {
            return $type;
        }
    } catch (\Throwable $e) {
        // 表未建：按内置处理
    }
    return 'content';
}

/**
 * 合法的扩展字段 owner_type：内置 content/product + 已注册的自定义内容模型 key。
 * 供 admin/extfield.php、extfield_render.php、内容编辑保存共用，避免各处写死白名单。
 */
function extFieldOwnerTypes(): array
{
    $types = ['content', 'product'];
    try {
        if (db()->tableExists('content_models')) {
            $types = array_merge($types, contentModelModel()->keys());
        }
    } catch (\Throwable $e) {
        // 表未建/未安装：只用内置
    }
    return $types;
}

/**
 * 读取单个 meta；未找到返回 $default
 */
function getMeta(string $ownerType, int $ownerId, string $key, mixed $default = null): mixed
{
    $preview = defined('YK_ADMIN_DRAFT_PREVIEW') ? constant('YK_ADMIN_DRAFT_PREVIEW') : null;
    if ($ownerType === 'product' && is_array($preview) && !empty($_SESSION['admin_id'])
        && ($preview['table'] ?? '') === 'products' && (int) ($preview['row']['id'] ?? 0) === $ownerId
        && is_array($preview['product_meta'] ?? null) && array_key_exists($key, $preview['product_meta'])) {
        return $preview['product_meta'][$key];
    }
    try {
        if (!db()->tableExists('metas')) return $default;
        return metaModel()->get($ownerType, $ownerId, $key, $default);
    } catch (\Throwable $e) {
        return $default;
    }
}

/**
 * 写入/更新 meta
 */
function setMeta(string $ownerType, int $ownerId, string $key, mixed $value): bool
{
    try {
        if (!db()->tableExists('metas')) return false;
        return metaModel()->set($ownerType, $ownerId, $key, $value);
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * 删除 meta；$key 为空时删除该 owner 全部 meta
 */
function delMeta(string $ownerType, int $ownerId, string $key = ''): int
{
    try {
        if (!db()->tableExists('metas')) return 0;
        return metaModel()->del($ownerType, $ownerId, $key);
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * 读取某 owner 的全部 meta，返回 [key => value]
 */
function getAllMeta(string $ownerType, int $ownerId): array
{
    try {
        if (!db()->tableExists('metas')) return [];
        return metaModel()->getAllByOwner($ownerType, $ownerId);
    } catch (\Throwable $e) {
        return [];
    }
}

// ============================================================
// 多语言辅助
// ============================================================

/**
 * 检测某表是否已有 lang 列（升级后才有），结果缓存
 */
function isMultiLangEnabled(string $table = 'contents'): bool
{
    // Pure schema check: does this table carry a `lang` column?
    //
    // This used to short-circuit on `show_lang_switcher`, which conflated the
    // FRONT-END SWITCHER VISIBILITY (a display knob) with WHETHER DATA SHOULD
    // BE FILTERED BY LANG (a data-correctness knob). Result: turning the
    // switcher off (e.g. when only one language is enabled) made every
    // per-table lang query pull rows from every language — homepage showed
    // zh + en + ja side-by-side. They are unrelated concerns; keep them so.
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    try {
        $tableName = DB_PREFIX . $table;
        if (db()->isSqlite()) {
            $cache[$table] = (bool)db()->fetchOne("SELECT 1 FROM pragma_table_info('{$tableName}') WHERE name='lang'");
        } else {
            $cache[$table] = !empty(db()->fetchAll("SHOW COLUMNS FROM `{$tableName}` LIKE 'lang'"));
        }
    } catch (\Throwable $e) {
        $cache[$table] = false;
    }
    return $cache[$table];
}

/**
 * 首页 Blox 编辑器的编辑语言（编辑器、画布预览、首页接口三个请求共用）。
 *
 * 首页文档各语言共用一份，多语言文案都按 siteLang() 读写（关于我们/FAQ 本地化、自定义版块覆盖、
 * home_*_<lang> 设置键）。所以用 ?lang= 打开首页编辑器时，这几个请求在定义 SITE_LANG 前调用本函数，
 * 把「本次请求」的主语言临时切到该语言——画布显示、字段初值与保存位置都随之一致。
 * 只作用于单次请求，不改站点的默认语言设置；非已启用的前台语言一律回落默认语言。
 */
function bloxHomeEditorLanguage(): string
{
    $default = (string) config('site_lang', 'zh-CN');
    $requested = trim((string) ($_GET['lang'] ?? $_POST['lang'] ?? ''));
    return $requested !== '' && isset(enabledLanguages()[$requested]) ? $requested : $default;
}

/**
 * 获取当前站点语言
 */
/**
 * 访客看到的语言：URL 前缀、语言切换器、<html lang>、界面文案、表单回传的 _lang。
 * 繁体站返回 zh-TW。
 */
function displayLang(): string
{
    return defined('SITE_LANG') ? SITE_LANG : (string)config('site_lang', 'zh-CN');
}

/**
 * 数据语言：查栏目、内容、产品、轮播、设置与翻译组用。
 *
 * 繁体中文（zh-TW）是简体的渲染视图——内容存的是 zh-CN，输出前整页转繁体（includes/i18n/S2T.php），
 * 所以繁体站读简体数据。此前这里直接返回 zh-TW，各处 `lang = ?` 查询全部落空，繁体站列表、轮播、
 * 首页动态内容一律为空（2.0.3 修复）。站点默认语言本身就是繁体时，数据按 zh-TW 存，不做映射。
 */
function siteLang(): string
{
    $lang = displayLang();
    return $lang === 'zh-TW' && (string) config('site_lang', 'zh-CN') !== 'zh-TW' ? 'zh-CN' : $lang;
}

/**
 * 数据语言的语义别名（2.0.5）：查内容、产品、栏目、设置时用它，读起来不会和「访客看到的语言」混。
 *   displayLang() = 访客看到的语言（页面、界面文字、网址前缀）
 *   contentLang() = 数据语言（= siteLang()；繁体视图读简体数据）
 *   后台界面语言 = config('admin_lang')
 * 插件新代码请用 contentLang()；siteLang() 保留，两者永远相同。
 */
function contentLang(): string
{
    return siteLang();
}

/**
 * 物理存在的语言包列表（扫描 lang/*.php 文件系统）。
 *
 * 返回所有 lang/{code}.php 实际能加载的代码，不考虑用户启用与否。
 * 给翻译管理 / 后台编辑这种"我有什么语言可写"的场景用。
 *
 * 前台切换器、hreflang 等访客可见的地方应该用 enabledLanguages()，
 * 那个会按 enabled_languages 设置过滤。
 */
function availableLanguages(): array
{
    static $langs = null;
    if ($langs !== null) return $langs;
    // 只收注册过的语言（URL 前缀、hreflang、书写方向都靠注册表）；简体沿用「中文」，其余用本族语名
    $langs = [];
    $files = glob(ROOT_PATH . '/lang/*.php') ?: [];
    foreach ($files as $f) {
        $code = basename($f, '.php');
        if (!LanguageRegistry::has($code)) continue;
        $langs[$code] = $code === 'zh-CN' ? '中文' : LanguageRegistry::name($code);
    }
    return $langs;
}

/**
 * 后台界面可选的语言（代码 => 显示名）：已安装的语言包里、后台真能显示成该语言的那些。
 *
 * 繁体（zh-TW）有自己的界面语言包（tools/i18n/zh-tw.php 从简体生成），后台可选；内容仍是一份简体。
 * 排除从右到左的语言（后台还没有 RTL 布局）。切换器、登录页、后台语言设置都用它。
 *
 * @return array<string,string>
 */
function adminLanguages(): array
{
    $langs = availableLanguages();
    foreach (array_keys($langs) as $code) {
        if (LanguageRegistry::isRtl($code)) {
            unset($langs[$code]);
        }
    }
    return $langs;
}

/**
 * 后台语言切换里可选的语言（「基本设置 → 后台语言」）。空 = 不限制，列出全部 adminLanguages()。
 * 安装数据曾写死 'zh-CN,en,ja'：2.0.4 起这个原值也按不限制处理（不用迁移——小版本带迁移会让自动升级转人工）。
 * 站长真要只开这三种时，保存端会存成 'zh-CN,en,ja,'（末尾逗号只为区分，解析时忽略）。
 *
 * @return list<string>
 */
function adminLanguageChoices(): array
{
    $all = adminLanguages();
    $raw = trim((string) config('admin_languages', ''));
    if ($raw === '' || $raw === 'zh-CN,en,ja') {
        return array_keys($all);
    }
    $picked = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $code): bool => isset($all[$code])));
    return $picked !== [] ? $picked : array_keys($all);
}

/** 保存「后台语言」：全选存空（以后新增的语言自动出现），恰好是旧安装原值时加尾逗号区分。 @param list<string> $codes */
function adminLanguageChoicesValue(array $codes): string
{
    $all = array_keys(adminLanguages());
    $codes = array_values(array_intersect($all, $codes));
    if (count($codes) === count($all)) {
        return '';
    }
    $value = implode(',', $codes);
    return $value === 'zh-CN,en,ja' ? $value . ',' : $value;
}

/**
 * 用户在后台勾选启用的前台语言列表（available × enabled_languages 设置）。
 *
 * 设置为空时退化到全部 available（首装/老站兼容）。
 * 切换器、hreflang、URL 路由这些访客可见的循环都该用这个。
 */
function enabledLanguages(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $all = availableLanguages();
    $raw = trim((string) config('enabled_languages', ''));
    $list = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($list) || $list === []) return $cache = $all;
    $cache = [];
    foreach ($list as $code) {
        if (isset($all[$code])) $cache[$code] = $all[$code];
    }
    if ($cache === []) $cache = $all;  // 配置无效时也别返回空
    return $cache;
}

/**
 * 字典翻译（查词典，未命中返回 null）
 * 支持 zh→en, zh→ja 等，自动加载对应词典文件
 */
function dictTranslate(string $text, string $from = 'zh', string $to = 'en'): ?string
{
    static $dicts = [];
    $key = "{$from}-{$to}";
    if (!isset($dicts[$key])) {
        $file = ROOT_PATH . "/lang/dict-{$key}.php";
        $dicts[$key] = file_exists($file) ? (require $file) : [];
    }
    return $dicts[$key][trim($text)] ?? null;
}

/**
 * 根据目标语言代码查词典翻译
 */
function dictTranslateTo(string $text, string $targetLang): ?string
{
    $to = str_replace('zh-CN', '', $targetLang);
    if (!$to) return $text;
    return dictTranslate($text, 'zh', $to);
}

// 生成带语言前缀的 URL（langUrl；独立文件便于单测直接加载）
require_once __DIR__ . '/lang_url.php';

// 权限能力目录（角色勾选 / 页面守卫 / 权限迁移 共用；函数内才调 __()，加载顺序无碍）
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/catalog_pagination.php';
require_once __DIR__ . '/product_routes.php';
// 扩展字段（2.0.4 高级字段：类型、配置、值的校验 / 保存 / 读取）
require_once __DIR__ . '/ExtFields.php';
require_once __DIR__ . '/media/MediaAlt.php';
