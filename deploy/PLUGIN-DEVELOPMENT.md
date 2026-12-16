# YikaiCMS 插件开发指南

文档版本：0.5。更新：2026-10-04。对象：为 YikaiCMS 编写业务扩展和后台工具的开发者。

本文根据当前主仓源码整理，不是 WordPress 插件教程。源码核对基线：YikaiCMS v2.4.1 候选（2026-12-16；上一版基线为 v2.4.0 `2594336a`（2026-12-11）；再上一版为 v2.3.6 `3994a26c`（2026-12-05）；再上一版为 v2.3.5 `06e390e1`（2026-12-04）；再上一版为 v2.3.4 `3886e57a`（2026-12-04）；再上一版为 v2.3.3 `282bd417`（2026-12-01）；再上一版为 v2.3.2 `2f3e68df`（2026-11-28）；再上一版为 v2.3.1 候选 `080e8629`（2026-11-26）；再上一版为 v2.3.0 候选（2026-11-22）；再上一版为 v2.2.2 维护基线 ba6a1e6f；再上一版为 v2.1.3 `6ef3ec1c`；再上一版为 v2.1.2；更早基线为 v2.1.1 `37a01c71`；再上一版为 v2.1.0 `e98d2cf6`；再上一版为 v2.0.5 `f729a9cd`；0.5 版基线为 v2.0.4 `caf137b0`；0.4 版基线为 v2.0.3 `18f8dbdc695d18d0537909209e59f43613cf9869`；0.3 版基线为 v2.0.2 `0bcb322f8c9b8a59975e5917d449e0753428b2bd`；0.2 版历史基线为 v1.19.9 `c97ca429`；2.0.1、2.0.2 未改变插件接口）。本版指南已按当前的插件依赖声明、整站模板插件数据接入、插件安装与来源回执规则复核；2.0.3 未改变插件加载、钩子与安装接口，新增的是多语言（语言注册表、语言域名、从右到左、繁体整页转换）与升级前核心文件检查带来的约束。2.0.4 仍未改变插件加载与安装接口，新增的公开能力是：网页构建器图标集注册（6.1）、扩展字段的读写接口（8.1）、即将 404 时的旧地址兜底（`render_404` 的执行顺序，见第 6 节表格）。2.0.6 是热修复，插件接口不变；后台右上角新增提醒铃铛，目前只收核心自己的提醒，插件暂不能往里加。2.0.5 同样不改加载与安装接口，新增：后台文章分类接管（`admin_article_categories`，第 6 节表格）、`LocalizedUrl` 覆盖栏目与 canonical（5.5）。2.1.0 也不改加载与安装接口，新增：AI 能力必须声明权限键（6.2）、密钥统一存 `SecretStore`（8.2）、插件实体接入多语言网址（`LocalizedUrl::registerKind`，5.5）、编辑填写的站内链接按当前语言输出（`LocalizedUrl::siteLink`，5.5）、后台列表拖动排序的共用部件（第 7 节）；核心界面语言改为按需下载的语言包，插件自己的 `lang/*.php` 不受影响（5.4）。2.1.1 同样不改加载与安装接口：后台页面（含插件后台页）的脚本错误会记进错误日志（级别 JS）并在站点健康汇总，插件后台页报错时站长能看到；`SecretStore` 加密不可用时会在设置页与站点健康提示、写错误日志（2.1.1–2.1.3 仍以明文保存；2.2.0 起改为拒绝保存，见 8.2）；随包的产品导入插件升到 2.0.0（插件自身功能，不是新接口）。2.1.2 同样不改加载与安装接口：AI 设置改为多套配置 + 主 API，插件调用 AI 的写法与注意事项见 6.3。核心自 2.1.3 起要求 PHP 8.2，推荐 8.3+；插件若仍面向 2.1.2 及更早站点，应按其声明的 `requires_php` 保持兼容（见第 2 节），只面向 2.1.3+ 的插件可明确声明 PHP 8.2。2.2.0 同样不改加载与安装接口：`SecretStore::put()` 在加密不可用时抛 `SecretStoreException`、不再以明文保存（8.2）；新增的外部 AI 接入（MCP，`mcp/` 与 `includes/ai-access/`）没有钩子，插件目前不能注册 MCP 工具。2.2.1 也不改插件接口，新增产品修改草稿、译文来源追踪与批量翻译任务，都是核心功能。2.3.0 也不改插件加载与安装接口：随包的产品导入插件并入主程序（`admin/product_import.php`，只给超级管理员），核心把 `product-import` 列为「已并入主程序的插件」（`retiredPlugins()`）——老站上残留的目录与启用记录不再加载、插件列表不再显示、市场不能再装回、旧的 `plugin_page.php?plugin=product-import` 地址转到新页面；插件若要并入核心，照这个做法登记。新增两个内置定时任务（`translation_batches`、`product_import`）与立即触发 `Cron::kick()`，插件注册定时任务的方式不变。2.3.1 也不改插件加载、钩子与安装接口：`AiService` 新增 `setBeforeRequest()`（6.3），核心批量翻译用它按模型请求计额度；外部 AI 接入（MCP）仍没有插件钩子，站长可在 `config.php` 定义 `YK_AI_ACCESS_DISABLED` 全站关闭它，插件不要读写这个常量来开关自己的功能。媒体库设置新增「显示官方素材」（`media_official_assets`，缺省开启）：插件若自己调用官方素材目录或打开选图弹窗的官方页签，先看 `RemoteOfficialMedia::enabled()`，关闭时不要发远程请求；核心的 `RemoteOfficialMedia::list()` / `import()` 在关闭时会直接抛错。2.3.2 也不改插件加载、钩子与安装接口：新增「企业内容管理员」角色预设（`enterprise_content`），会话权限只保留新闻、产品、案例三类编辑权限与两项可选授权，**插件声明的权限键对这个角色不生效**，插件后台页与 AI 能力照常按 `hasPermission()` 判断即可被拒；插件若要区分它，用 `isEnterpriseContentAdmin()`，不要自己解析角色 JSON。前台的会话权限每次请求开头按账号当前角色刷新（`refreshFrontendAdminIdentity()`），插件在前台读 `$_SESSION['admin_permissions']` 拿到的就是最新值。2.3.3 也不改插件加载、钩子与安装接口：首页数据统计与优势条目的文字改为按语言存储、首页编辑器修复，都是核心功能。2.3.4 也不改插件加载、钩子与安装接口：新增结构化产品参数（表 `product_spec_defs` / `product_spec_values`，读写用 `includes/ProductSpecs.php` 的 `ProductSpecDefs` / `ProductSpecValues`，不要直接拼 SQL）；产品目录新增 `spec_<代码>` 查询参数，插件自己给目录页加查询参数时不要占用这个前缀；询盘的 `extra` 多一个 `product_specs`（提交时已发布参数的文字快照）。本版带一条数据库迁移，插件不要假设升级后参数表一定已存在（站长执行迁移前 `ProductSpecDefs` / `ProductSpecValues` 按没有参数处理）。2.3.5、2.3.6 也不改插件加载、钩子与安装接口（2.3.5 的市场安装改动见第 357 行附近的安装说明；2.3.6 只给整站模板市场预览加分阶段错误日志、给 nginx 样例加纯文本 UTF-8）。2.4.0、2.4.1 也不改插件加载、钩子与安装接口；2.4.1 带一条只加唯一索引的迁移（组件修订号），插件不要自己往 `blox_component_revisions` 插行，改单页可见性请走 `PagePublication::decide()`，否则构建器首次发布可能把页面重新打开。数据库兼容 MySQL 5.7 / MariaDB 10.x 与 SQLite。

示例是开发起点，尚未安装到站点或进行浏览器验收。发布前应针对目标 CMS 版本验证。本指南不把开发分支的未发布能力视为稳定公共接口。

本文由原完整指南整理入项目，排除易开网页构建器（Yikay Builder，源码中仍称 BLOX）的编辑器插件开发。原文 HEAD 与版本是历史核对基线，不表示当前已重新验收；实际接口以目标版本为准。先读 [AI 阅读入口](./AI-DEVELOPMENT.md)，源码链接相对于 deploy 目录。

## 1. 什么时候使用插件

| 需求 | 推荐方式 |
|---|---|
| 增加业务功能、后台管理工具、第三方服务连接 | 插件 |
| 调整整个网站的视觉和页面片段 | 主题，见[主题与模板指南](./THEME-DEVELOPMENT.md) |
| 仅一个站点的少量模板覆盖 | 已有 overrides 覆盖层 |
| 修改 CMS 内核行为但没有现成扩展点 | 先提出最小扩展点，不直接复制一份内核到插件里 |

插件与 CMS 在同一 PHP 进程运行，不是隔离沙箱。安装 PHP 插件意味着信任其代码；不要安装来源不明的包。

插件不要改写核心文件（升级会覆盖的文件，含 `themes/default/` 与随包插件），也不要让客户为了接入插件去手改。2.0.3 起升级前会按包内哈希清单（`config/release-manifest.php`，2.0.3 时叫 `config/release-files.php`）比对：新版本要覆盖的文件若被本站改过，在线升级会列出文件、等站长确认后才覆盖，自动升级与服务商远程升级直接跳过这次升级。

## 2. 目录和命名

以 `acme-note` 为例，安装目录为站点的 `plugins/acme-note/`：

```text
acme-note/
  plugin.json
  register.php          可选：注册钩子
  main.php              可选：运行期逻辑或钩子注册
  admin.php             可选：后台配置页
  lang/
    zh-CN.php
    en.php
    ja.php
  assets/
    note.css
  README.md
  CHANGELOG.md
```

- slug 使用小写字母、数字、连字符，不能以连字符开头或结尾。不要使用中文、空格、下划线或路径分隔符。
- `plugin.json` 的 slug 来自目录名，不是 manifest 中任意填写的覆盖值。
- 当前自动入口是 `register.php` 和 `main.php`，不是 `plugin.php`。
- `_example` 目录属于参考资料，其下划线名称不符合正常插件加载规则。复制后必须改成合法 slug，并修订示例代码。
- 函数、类、设置键、CSS 类、DOM ID 和语言键都加插件前缀，避免与核心或其他插件冲突。
- 每个新 PHP 文件添加 `declare(strict_types=1);`。非独立入口应检查 `ROOT_PATH`，禁止被公网直接调用。

## 3. plugin.json

```json
{
  "name": "站点提示",
  "name_en": "Site Note",
  "name_ja": "サイトのお知らせ",
  "version": "1.0.0",
  "description": "在页脚显示一条可配置的纯文字提示。",
  "description_en": "Displays a configurable plain-text footer note.",
  "description_ja": "フッターに設定可能なテキストを表示します。",
  "author": "Your Team",
  "requires_php": "8.0",
  "requires_cms": "1.20.0",
  "icon": "ti-message"
}
```

使用清晰的三段版本号。兼容版本应填写实际验证过的最低版本，不能因为某个旧示例写了 1.0.0 就沿用。`requires_php` 默认写 8.0，让插件也能装到 2.1.2 及更早、仍在 PHP 8.0 上的站点；核心自 2.1.3 起要求 PHP 8.2，只面向 2.1.3+ 的插件可把 `requires_cms` 写到 2.1.3、`requires_php` 写到 8.2 后使用 8.1 / 8.2 特性。只有代码确实用到更高版本的语法或函数时才提高，并在运行时受控检查。

`icon`（可选，CMS 2.0.3+）：后台插件卡片上的图标，填 Tabler 图标类名（`ti-` 开头，如 `ti-truck`，可在 tabler.io/icons 查名称），只用项目自托管的图标字体，不支持图片或外部地址；不填或不合规时显示默认拼图。官方插件另有内置对照表（`includes/PluginIcons.php`）。

付费插件在 plugin.json 中另加 `tier` 与 `module`（授权模块名）：`freemium` 表示基础功能免费、可直接安装，Pro 能力在运行时用 `license_has_module()` 判断；`pro` 表示整包付费，插件市场只向持有该模块且未过期的授权下发下载地址。两者都需在运行时自行检查授权，市场下载闸不能代替运行时判断。

当前插件安装/启用流程的校验能力与主题校验器不同，不能把 `requires_php` / `requires_cms` 当成所有路径都会严格拦截的保证。依赖特定类或能力时，运行时也要受控检查并在后台提示，不允许直接致命错误。

## 4. 加载顺序与生命周期

`includes/plugin.php` 从数据库读取已启用插件，再执行两个阶段：

1. 对全部已启用插件加载语言包及 `register.php`。
2. 对全部已启用插件加载 `main.php`。
3. 触发 `plugins_loaded`。

重要区别：不是 A 插件 register/main 都执行完才加载 B。不要依赖数据库返回顺序，跨插件调用应显式检查对方能力。

前台初始化结束会触发 `init`。后台有自己的鉴权和加载流程，不能假设所有前台钩子也在后台触发。CLI 也可能加载不同上下文。

当前核心的启用/停用主要更新插件状态。**不要假设存在 WordPress 的 `register_activation_hook()`，或自动调用 `install.php` / `uninstall.php` 的机制。** 写入这些文件并不会自动获得生命周期执行。

首次初始化或数据升级应设计为显式、鉴权、幂等的管理动作；不得每次前台访问运行 DDL。核心迁移与插件自身初始化不是一回事。

## 5. 最小插件：纯文字页脚提示

### 5.1 main.php

```php
<?php
declare(strict_types=1);

if (!defined('ROOT_PATH')) {
    exit('Access Denied');
}

add_action('ik_footer_scripts', static function (): void {
    $text = trim((string) config('acme_note_text', ''));
    if ($text === '') {
        return;
    }

    echo '<link rel="stylesheet" href="'
        . e(assetVer('/plugins/acme-note/assets/note.css')) . '">';
    echo '<p class="acme-note">' . e($text) . '</p>';
});
```

### 5.2 assets/note.css

```css
.acme-note {
  margin: 0;
  padding: 12px 16px;
  color: #334155;
  background: #f3f4f6;
  font-size: 14px;
  line-height: 1.6;
  text-align: center;
  overflow-wrap: anywhere;
}
```

此例仅展示钩子、设置读取、输出转义和自托管资源；没有使用第三方脚本。实际项目可将 CSS 放到 `ik_head` 输出，避免页尾才加载导致闪动。样式应只作用于插件命名空间。

### 5.3 admin.php

由 `/admin/plugin_page.php?plugin=acme-note` 加载，不独立开放插件 PHP URL。当前路由要求登录、插件启用及 `requirePermission('*')`，插件自己包含后台 header/footer。

```php
<?php
declare(strict_types=1);

if (!defined('ROOT_PATH')) {
    exit('Access Denied');
}

checkLogin();
requirePermission('*');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verifyCsrf();
    $raw = $_POST['note'] ?? '';
    if (!is_string($raw)) {
        error(__('admin_illegal_request'), 422);
    }
    $text = mb_substr(trim($raw), 0, 300);
    settingModel()->set('acme_note_text', $text, 'plugin');
    HtmlCache::invalidate();
    header('Location: /admin/plugin_page.php?plugin=acme-note');
    exit;
}

$text = (string) config('acme_note_text', '');
require ROOT_PATH . '/admin/includes/header.php';
?>
<form method="post">
    <?= csrfField() ?>
    <label for="acme-note-text"><?= e(__('acme_note_label')) ?></label>
    <textarea id="acme-note-text" name="note" maxlength="300"><?= e($text) ?></textarea>
    <button type="submit"><?= e(__('acme_note_save')) ?></button>
</form>
<?php require ROOT_PATH . '/admin/includes/footer.php'; ?>
```

这是无装饰的功能骨架，正式配置页应沿用相邻后台表单样式，补充保存反馈。`csrfField()` 返回系统生成的可信 HTML，所以直接输出；普通文本仍用 `e()`。

后台已有 POST CSRF 校验和同源 fetch 注入支持，但这不意味着独立 AJAX/公网接口也自动安全。每个独立入口均需检查自己的初始化和鉴权链。

### 5.4 语言包

`lang/zh-CN.php`：

```php
<?php
declare(strict_types=1);
return [
    'acme_note_label' => '页脚提示',
    'acme_note_save' => '保存',
];
```

`lang/en.php` 返回同样两键，值为 `Footer note`、`Save`；`lang/ja.php` 值为 `フッターのお知らせ`、`保存`。每个文件同样声明严格类型并返回数组。

插件语言加载先以 zh-CN 兜底，再合并当前语言；核心已有键不会被插件覆盖。因此必须使用插件前缀，不能通过同名键偷偷重写核心文案。

语言代码以 [`includes/i18n/LanguageRegistry.php`](../includes/i18n/LanguageRegistry.php) 为准（2.0.3 起登记 16 种，2.0.4 加入波斯语 fa、马来语 ms 共 18 种；文件名如 `lang/ko.php`、`lang/ar.php`）。2.1.0 起核心只随包带 zh-CN / en / ja 三种界面语言，其余语言由站点按需下载签名语言包（[多语言部署](./LANGUAGES.md) 第五节）；这只涉及核心的 `lang/*.php`，插件照旧在自己目录里带全部语言文件。插件语言包只有上面两层，没有核心语言包那一层英文兜底（`loadPluginLang()`）：站点启用了韩语而插件没有 `lang/ko.php` 时，插件文案显示中文。`plugin.json` 的其他语言写作 `name_ko`、`description_ko`，缺译同样回落中文（`pluginMetaLabel()`）。繁体中文（zh-TW）不需要单独的语言包，见 5.5。

### 5.5 前台输出的多语言要求

- 语言函数分清两种（2.0.5 起有语义别名）：`displayLang()` 是访客看到的语言（界面文字、网址前缀）；`contentLang()` 是数据语言，查内容、产品、栏目、设置时用它——繁体视图（zh-TW）读的是简体数据，两者此时不同。旧代码里的 `siteLang()` 与 `contentLang()` 永远相同，可以继续用。
- 内容、产品详情的各语言网址（2.0.5）：核心按翻译组里真实存在、已发布的版本给 hreflang 与语言切换链接，没有译文的语言不出现；请求的语言没有这一条的译文时 302 到它自己的语言版本（不在英文界面下显示中文正文）。插件要拿某条内容在某语言下的网址，用 `LocalizedUrl::urlFor('content'|'product'|'channel', $row, $lang)`（栏目自 2.0.5 起；链接栏目返回空串），不要自己拼前缀或换 `lang=` 参数。单页栏目没有本语言版本时同样 302 回原文；列表栏目不跳（条目本就按语言筛选），第 2 页起 hreflang 仍按路径。canonical 用 `LocalizedUrl::canonical($kind, $row, $prettyPath)`：动态网址模式下给动态地址。2.1 起相册（`album`）、产品分类（`product_category`）、文章标签（`content_tag`）也登记（标签没有跨语言关联，只给它自己）；插件自己的实体用 `LocalizedUrl::registerKind($kind, $siblings, $url)` 接入（`$siblings($row)` 返回同翻译组已发布的行，`$url($row, $lang)` 返回该语言下的站内路径），详情页拿到行后照常 `LocalizedUrl::enter($kind, $row)`。
- 站内链接用 `langUrl()`、`langPrefix()`，不手工拼 `/en/`。站长在后台填写、存成不带语言前缀的地址（如按钮链接 `/about.html`），输出时用 `LocalizedUrl::siteLink($url)`（2.1.0）：`/{栏目别名}.html` 换成该栏目在当前语言的译本地址，其余页面地址补当前语言前缀，默认语言、外链、静态文件原样返回。站点启用语言域名（`en.example.com`）后，带前缀的地址会被 301 到语言域名（`LanguageDomains::redirectTarget()`）：页面 HTML 里 `<a>`、`<form>` 等的地址有输出兜底改写，脚本里拼出的地址和 JSON 返回的地址没有，AJAX 请求会多一次跳转，POST 经 301 后会被浏览器改成 GET。语言列表用 `enabledLanguages()`，不写死。
- 繁体中文（2.0.4 起）分两层：**界面文案**有自己的语言包，后台也可选繁体；**内容**仍只存简体，前台整页转换。插件的繁体文案放 `lang/zh-TW.php`，缺了回落 `zh-CN.php`——前台会被整页转成繁体，但繁体后台里显示简体。仓库内的插件由 `php tools/i18n/zh-tw.php` 从 `zh-CN.php` 生成（含产品术语表 `tools/i18n/glossary/zh-TW.json`），第三方插件可照此生成后再人工审。
- 前台的整页转换（`includes/i18n/S2T.php`）：页面正文、行内 `<script>` 和前台 AJAX 返回的 JSON 都会转成繁体（`/api/` 不转）。如果页面上的数据会原样提交回服务器、并在服务器上按简体比对（选项值、地区名等），服务器端用 `S2T::canonical($value, $allowed)` 映射回简体原值，或给那段 `<script>` 加 `data-s2t="skip"`；整个响应不能转换时发 `X-S2T: skip` 响应头。详见 [多语言部署](./LANGUAGES.md) 第四节。
- 前台样式用逻辑方向（`ms-*` / `me-*`、`text-start`、`margin-inline-start` 等），阿拉伯语页面才能镜像；规则见 [主题与模板指南](./THEME-DEVELOPMENT.md) 第 8.3 节。在源码仓库中可用 `php tools/check_rtl.php --file=<相对项目根目录的路径>` 逐处检查插件前台文件（`tools/` 不随安装包分发）。

### 5.6 后台页面的无障碍（2.0.4）

后台公共页脚加载 `assets/js/admin-a11y.js`：没有 `for` 的 `<label>` 在同一父元素里只有一个输入框时会自动关联，列表行复选框（`name="ids[]"`）自动获得「选择：行标题」名称，只有 `title` 的图标按钮补成 `aria-label`，没有 `alt` 的缩略图补 `alt=""`。这只是兜底，插件后台页请直接写对：`<label for>` / `aria-label`、图标按钮的 `aria-label`、标题层级不跳级。后台的 `admin.css` 会把浅底上的 `text-gray-400/500`、`text-green-600`、`text-blue-600` 加深一档以达到 4.5:1 对比度，深底（`bg-gray-800/900`）里的灰字则提亮；插件自定义颜色请自行满足对比度。动态插入的内容可调用 `window.ykA11y(root)` 再补一次。

## 6. 钩子 API 与实际覆盖范围

```php
add_action(string $hook, callable $callback, int $priority = 10): void;
do_action(string $hook, mixed ...$args): void;
add_filter(string $hook, callable $callback, int $priority = 10): void;
apply_filters(string $hook, mixed $value, mixed ...$args): mixed;
remove_action(string $hook, callable $callback, int $priority = 10): bool;
has_action(string $hook): bool;
has_filter(string $hook): bool;
```

数值较小的 priority 先执行。Filter 必须返回处理后的值。这里没有 WordPress 的第四个 `accepted_args` 参数，也不要假设有未核对的 `remove_filter()` 等接口。

| 钩子 | 用途 | 边界 |
|---|---|---|
| `plugins_loaded` | 所有已启用插件加载结束 | 不保证任意后台页面已经渲染 |
| `init` | 前台初始化完成 | 不等于后台/CLI 通用初始化 |
| `ik_head` | 头部资源或元信息 | 主题必须保留调用位置 |
| `ik_footer_scripts` | 页尾脚本/附加输出 | 主题必须保留调用位置，不能重复执行 |
| `admin_sidebar` filter | 修改后台菜单数据 | 菜单可见不是服务端权限检查 |
| `content_output` filter | 修改经过该过滤器的正文 | 当前已核对 `detail.php`；不能据此保证所有文章路由都会触发 |
| `blox_icon_sets` filter | 给网页构建器注册图标集（2.0.4，见 6.1） | 只认合法前缀与站内样式表，不合法的整项忽略 |
| `admin_article_categories` filter | 接管后台「文章管理」的分类（2.0.5）：参数 `(null, $lang)`，返回该语言下的栏目行数组（每行至少有 `id`、`name`）；文章列表只显示这些栏目里的文章，编辑页只能选这些栏目 | 返回 `null` 走默认（`news` 栏目的子栏目）。老站把文章挂在别的栏目下时用它，别再改 `admin/article*.php`——在线升级会覆盖核心文件 |
| `render_404` action | 页面即将输出 404，参数为请求路径（`render404()`） | 2.0.4 起核心先挂了旧地址兜底（`LegacyUrls::onNotFound`：跳转里的前缀规则 `/旧目录/*`、导入过 WordPress 的站点的 feed / 作者 / 附件 / 日期归档地址），命中就 301 并结束请求，插件的处理不再执行；没命中才轮到插件（如 SEO 插件记录死链）。插件要接管某类旧地址时同样在这里跳转后 `exit` |

### 6.1 注册图标集（2.0.4）

插件或主题可以把自己的图标字体加进网页构建器的图标选择器。图标值写作 `前缀:图标名`，前台只在页面用到该图标集时才加载它的样式表：

```php
// main.php
BloxIcon::registerSet('lucide', [
    'label' => 'Lucide',
    'stylesheet' => '/plugins/my-icons/assets/lucide.css',   // 只收 /assets/、/plugins/、/themes/<主题>/assets/ 下的 .css
    'class' => 'lucide lucide-{name}',                        // {name} 处换成图标名
    'icons' => ['rocket', 'anchor', 'map'],                   // 选择器里列出的图标（可选，最多 5000 个）
]);
// 或者挂过滤器：add_filter('blox_icon_sets', fn (array $sets) => $sets + ['lucide' => [...]]);
```

- 前缀 2–16 位小写字母或数字；`ti`、`tabler`、`bi`、`none` 已被内置图标占用。
- 插件停用后，已用了该图标集的元素显示默认图标，页面不会报错；重新启用即恢复。
- 只用 MIT / ISC 等可商用许可的图标库，随插件附上它的 LICENSE。

旧示例注释列出的 `admin_init`、内容保存钩子等，不能单凭注释认定所有入口都触发。开发时用 `rg` 找真实 `do_action` / `apply_filters` 调用，核实参数、事务时机和路由覆盖；挂了回调不等于事件会发生。

### 6.2 注册 AI 能力（2.1）

后台 AI 助手、以后的 MCP 与 API 令牌共用一份能力注册表（`includes/Abilities.php`）。插件在 `plugins_loaded` 之后调用 `register_ability($name, $config)`：

- 名称只用 `[a-zA-Z0-9_-]`，建议带插件前缀（如 `acme_list_orders`）。
- **必须声明 `permissions`**：要求的后台权限键列表，全部满足才可用（`'@content'` = 任一内容权限，`'*'` = 超级管理员）；不读写站点数据的能力写空数组 `[]`。没声明的旧能力只按「已登录后台」兜底，以后会收紧，别依赖它。用户被降权，能力随之收回；没有权限的能力不会交给模型。
- `tier`：`read`（直接执行）、`draft`（写草稿，直接执行、可撤销）、`confirm`（先出提案、人确认后生效）。写操作同时设 `'mutating' => true`，并提供 `preview` 与 `revert`。
- 写操作在核心开好的数据库事务里执行（2.2 起）：确认应用时，`preview` → `execute` → 变更日志一起提交，任一步抛异常整条回滚；撤销时 `revert` 与“已撤销”标记同一事务。所以 `execute` / `revert` / `preview` 里只做数据库读写：不要自己开事务、不要建表（DDL 在 MySQL 会隐式提交），也不要发网络请求或写文件——需要模型生成的内容放在 `preview` 里算好，通过返回的 `input` 固定进提案，确认时执行的就是用户看到的那份。
- `preview` 返回的 `before` 要是这次会改到的字段的**当前值**：核心应用后再算一次作为“应用后版本”，撤销前重算比对，不同（之后被人改过）就拒绝撤销，不覆盖。没有 `preview` 的能力撤销时无法核对。
- 危险操作（装插件、管理用户、执行 SQL、改安全设置、写代码或自定义 CSS、上传 SVG）不要注册成能力——没注册就不可能被任何令牌调用。
- 输出按用途裁剪（如列表只给 id / 标题 / 网址），不要返回数据库整行；读取访客提交内容（询盘、会员资料）的能力单独命名、单独授权。

### 6.3 调用 AI（2.1.2）

插件自己要调模型时用核心的 `AiService`，不要另存一份 API 地址和 Key：

AI 调用需要 PHP 启用 cURL 扩展。缺少扩展时，`AiService` 会返回可显示给站长的提示。

- 用当前主 API：`aiService()->chat($prompt, $system)`。站长在「设置 → AI 设置」里可以存多套配置、随时切换主 API（`includes/AiProfiles.php`），核心会把主 API 写回 `ai_provider`、`ai_base_url`、`ai_api_key`、`ai_model`、`ai_translation_model`；插件只读这几个键，**不要写**，写了会和配置列表脱节，下次切换就被覆盖。
- 构造参数 `new AiService($provider, $key, $model, $baseUrl)`：`null` = 读当前设置（模型、地址只在服务商与当前设置相同时沿用），`''` = 用该服务商的默认值。指定另一家服务商时必须同时给它自己的 Key，核心的设置页也不会把已存的 Key 发给别的服务商。
- 要 JSON 结果时传第 4 个参数：`chat($prompt, $system, 0.2, true)`。接口不支持 JSON 模式时核心自动退回普通请求，返回的文本仍要自己解析、校验字段。
- 翻译类任务可用翻译专用模型：`$m = trim((string) config('ai_translation_model', ''))`，非空时 `new AiService(null, null, $m)`，为空时用 `aiService()`（不要传 `''`，那表示服务商默认模型）。
- 要自己限额或计数（2.3.1 起）：`$ai = new AiService(); $ai->setBeforeRequest(function (): void { ... });`，钩子在每次真正发出 HTTP 请求前执行，一次 `chat()` 可能发出不止一次（服务商拒绝 JSON 模式时的兼容重试也算）。钩子抛出异常时这次请求不发出，`chat()` 返回 `success = false`、`error` 为异常消息。只设在自己新建的实例上，不要设在 `aiService()` 返回的共享实例上，否则核心和其他插件的调用也会被计进去。
- 生成的内容写进站点时存草稿，让站长检查后再发布，与核心的 AI 翻译一致；写操作若注册成 AI 能力，按 6.2 设 `tier`。
- 不要在日志、错误信息、页面里输出 Key；`AiService` 返回的错误信息不含 Key，可以直接显示。

## 7. 后台菜单

最简单的插件可以仅使用插件列表中的管理入口。确需菜单时，可在 register.php 注册 `admin_sidebar` filter，在现有分组的 items 中追加插件项：

```php
add_filter('admin_sidebar', static function (array $menu): array {
    if (!hasPermission('*') || !isset($menu['appearance'])) {
        return $menu;
    }
    $menu['appearance']['items'][] = [
        'key' => 'acme_note',
        'label' => __('acme_note_label'),
        'url' => '/admin/plugin_page.php?plugin=acme-note',
        'priority' => 90,
    ];
    return $menu;
});
```

另一现有接口是 `register_admin_menu($groupKey, $item, $groupDefaults)`，定义于后台的 sidebar_menu_api.php。必须在该 helper 已加载且 header 解析菜单之前调用；不要照搬历史示例挂到未经核实的 `admin_init`。

菜单过滤发生在当前排序阶段之后时，如需精确排序，应在 filter 中维护该分组顺序；不要认为追加项的 priority 会被自动再次排序。菜单隐藏不能取代路由的 `requirePermission()`。

插件后台的列表要拖动排序时（2.1.0），用核心的共用部件 `admin/includes/row_sort.php`，与文章、产品、案例、下载分类和客户评价同一套：每行输出 `adminRowSortAttrs($id, $parentId)`，名称前放 `adminRowSortHandle()`，排序号单元格加 `data-sort-cell`，页尾 `echo adminRowSortScript('tbody 的 id')`；POST `action=sort` 时 `adminRowSortApply($model, adminRowSortIds(fn (int $id): ?array => 本页可管理的行或 null), '日志模块名')`。只能在同一上级、同一语言的行之间移动，服务端按提交顺序写 `sort_order = 0、1、2…`。

## 8. 配置、数据和升级

- 读取配置：`config('acme_key', $default)`；插件独立设置可使用 `settingModel()->set('acme_key', $value, 'plugin')`。多个值需事务时沿用模型/数据库能力。
- 核心出厂设置才加入核心 defaults；第三方插件不要要求客户手改 `config/defaults.php` 或包含密码的 `config/config.php`。
- 业务 SQL 通过模型和 `db()`，表名使用 `DB_PREFIX`，输入用 `?` 参数。禁止拼用户输入、CTE、窗口函数和 MySQL 8 专用排序规则。
- 自建表使用插件前缀并有明确的 schema version。升级先检查是否已应用，重复执行安全；数据库迁移不能偷偷在每个访客请求里触发。
- CMS 核心迁移由 `Migrator::loadAll()` 管理。插件目录内放一个 migrations 文件夹，并不会自动被核心扫描；需明确自己受控的升级入口或经审核的核心迁移接入。
- 整站模板可以声明插件依赖。插件只有在明确提供可移植数据时才参与数据导出：用 `site_template_plugin_export` filter 返回符合当前契约的数据，并用 `site_template_plugin_import` action 接收导入数据；默认空结果表示不导出。只包含可公开迁移的数据，不包含凭据、订单、支付通知或会员地址。可参考 `plugins/shop/register.php` 与 `plugins/shop/lib/site-template.php`，完整契约见 [整站模板中的插件数据](./SITE-TEMPLATE-PLUGIN-DATA.md)。
- 导入整站模板时，包里声明的插件会列在导入步骤里、默认勾选：本站已有的直接启用，官方插件市场有的由站点下载校验后安装启用（与插件页同一条链），然后才导入它们的数据。适配器读取自己的表之前应先确保表已建好——插件可能刚被启用、还没打开过自己的页面（参考商城插件在 `shopSiteTemplateSchema()` 里调用 `shopEnsureSchema()`）。
- 停用不等于清空数据。卸载/清除数据应是另一个有明确提示和授权的动作。
- 当前 ZIP 安装可能替换已有同名插件目录，**不要把用户上传、配置数据库、授权密钥或业务数据写进插件源码目录**。使用模型或站点运行数据目录，并设计访问控制。
- 输出变化要处理缓存；含会员或个人信息的输出不可进入公共整页缓存。不要以禁用全站缓存代替正确的缓存边界。

### 8.1 扩展字段（2.0.4）

站长在「外观 → 扩展字段」里给内容、产品、自定义模型（专业版另有栏目、产品分类、全站选项）定义的字段，插件可以直接读写，不要自己去解析 `metas` 表：

- 字段定义：`ExtFields::fields($owner)`（带解码后的 `config`：重复器 / 字段组的 `sub_fields`、关联的 `target`、条件 `conditions`、挂载位置 `location`）、`ExtFields::field($owner, $key)`。归属取值：`content`、`product`、自定义模型键、`channel`、`product_category`、`site`（全站选项，条目 id 为 0）；内容条目的归属用 `resolveExtFieldOwner($type)` 算，不要写死 `content`。
- 读值：`ExtFields::raw($owner, $id, $key)`（存储原文）、`ExtFields::decode($type, $stored)`（重复器 = 行数组，字段组 / 链接 = 关联数组，多选 / 多图 / 关联 = 列表）、`ExtFields::textFor($owner, $id, $key, $sub)`（纯文本：链接取网址、下拉取显示名）、`ExtFields::rows($owner, $id, $key)`（重复器的行）。前台输出仍要 `e()` 转义；`ExtFields::html()` 给出的是已转义 / 已净化的展示片段。
- 写值：`ExtFields::save($owner, $id, $_POST['ext_fields'] ?? [])` 只写已定义的字段并按类型校验（链接、图片、文件网址过 `safeUrl`，富文本过 `sanitizeHtml`，下拉只收选项里的键）；单个值可用 `ExtFields::sanitize($field, $raw)` 后再 `setMeta()`。必填检查：`ExtFields::missingRequired($owner, $posted, $termId)`。
- 在插件自己的后台页渲染字段区：`require_once ROOT_PATH . '/admin/includes/extfield_helpers.php'; efRenderFields($owner, $id);`，表单字段名为 `ext_fields[...]`。
- 不要往扩展字段的配置（`metas` 里 `owner_type = 'extfield'`）写数据，也不要绕过 `BloxFeaturePolicy::allows('advanced_fields')` 去创建重复器、关联等专业版字段；插件自己的业务数据仍放插件自己的表或设置。

### 8.2 保存密钥（2.1）

接口令牌、第三方密码这类值用核心的统一密钥存储，不要明文写进设置：

- 写：`SecretStore::put('acme_api_token', $value)`（AES-256-GCM 加密，空串 = 清空）；读：`SecretStore::get('acme_api_token')`。
- 2.2.0 起加密不可用（缺有效 `ENCRYPT_KEY` 或 OpenSSL 不支持 AES-256-GCM）时 `put()` 抛 `SecretStoreException`，不会写入；保存前可用 `SecretStore::available()` 判断。捕获后整次不保存并把原因告诉站长，**不要退回明文写设置**（参考 `plugins/seo` 1.3.3）。
- 后台表单不回显：输入框显示 `SecretStore::masked($value)`（只露末四位），提交留空或仍是掩码时不修改。
- 插件要兼容 2.0.x 核心时用 `class_exists('SecretStore')` 判断，旧核心退回 `config()` / `settingModel()->set()`（参考 `plugins/seo/lib.php` 的 `seo_baidu_token()`）。
- 键名按下划线分段，有一段是 `key`、`secret`、`token`、`pass`、`password`、`auth` 等（规则见 `isSensitiveSettingKey()`）的设置不会随整站模板与配方导出，所以起名用 `acme_api_token` 而不是 `acme_apitoken`；不要把密钥写进日志或错误信息。

## 9. 安装、调试和打包

本地使用合法目录后，在后台插件管理页安装/启用；启用和停用会改数据库，请仅在开发站进行。现有 CLI：

```text
php bin/yikai.php plugin:list
php bin/yikai.php plugin:enable acme-note
php bin/yikai.php plugin:disable acme-note
```

ZIP 应包含唯一插件目录，例如 `acme-note/plugin.json`，不能把 plugin.json 裸放 ZIP 根部。包中不应有其他插件或站点路径，不包含 config.php、.git、依赖缓存、日志、测试登录态和密钥。

v1.20.0 起安装由 `PluginInstaller` 统一处理，并在插件目录写入来源回执 `.yikai-market-origin.json`（local / official / community）：

- 回执由站点生成。包内不得自带该文件，含此路径的 ZIP 会被拒绝。
- 本地上传的插件记为 local。之后市场不会以官方或社区更新覆盖它（来源不符会拒绝），因此**不要使用官方插件已占用的 slug**，也不要把本地改版冒充官方版本。
- 从插件市场安装时：只接受官方包地址（更新服务器 `packages/plugins/`，2.0.4 起另认 OSS `https://down.yikai.cn/soft/yikaicms/plugins/` 与带签名参数的 `plugins-pro/`）或市场下载令牌，单包不超过 20 MB（`PluginMarketPackage::MAX_PACKAGE_BYTES`），并拒绝安装低于已装版本的包。v2.0.0 起这条链统一在 `PluginMarketInstall`：插件页的「安装 / 升级」与整站模板导入时的「一并安装所需插件」共用，依次检查下载状态、来源、官方地址、不降级、限量下载、sha256 与签名，再交给 `PluginInstaller`。包下载用 GET，市场目录用 POST（授权码与域名放正文）；2.3.4 的包下载误发 POST、被 OSS 包源以 405 拒绝，2.3.5 已修。2.3.5 起安装失败在管理日志记一行 `market_install_failed`（模块 `plugin`），写明阶段 `catalog` / `download` / `verify` / `install`、插件、版本、原因码与 HTTP 状态码，不含下载地址、令牌、授权码或域名；排查「装不上」先看这一行。
- 替换已有目录前安装器会备份原目录，但这不改变「不要把业务数据写进插件目录」的要求。

v1.20.1 起，安装种子（`install/sql/*.sql`）只登记随完整包提供的插件；不随包的插件（含官方市场插件）不得写进种子或迁移里预先启用，否则新装站点会留下没有目录的启用记录。需要预装的插件应随包分发，其余由站点从插件市场按需安装。


如果只是新增文本设置，不反复运行全站测试；涉及权限、数据库或渲染共用路径时增加针对性测试。正式合并/发布前仍按项目完整门禁执行。

官方市场的目录、包、哈希和发布权限属于发行流程。开发完成不等于已获发布授权；不要从开发机直接覆盖市场生产文件。

## 10. 常见问题

| 现象 | 先检查 |
|---|---|
| 安装后没效果 | 数据库是否启用、slug 是否合法、入口是否 register/main、主题是否调用钩子 |
| 后台看不到配置页 | 是否有 admin.php、正确 plugin 参数、登录/权限、启用状态 |
| 保存 403 | CSRF 字段/请求头、会话是否过期，不要关掉鉴权 |
| 改完前台不变 | 公共 HTML 缓存、静态页、资源版本、当前主题和路由 |
| 升级后数据丢失 | 数据是否误存在被替换的插件目录 |
| 钩子从不触发 | 找真实触发位置，不能只看示例注释或注册代码 |

## 11. 源码索引

- [插件加载器](../includes/plugin.php)
- [钩子 API](../includes/hooks.php)
- [插件管理与 ZIP 安装](../admin/plugin.php)
- [插件安装器](../includes/PluginInstaller.php)
- [插件市场安装链](../includes/PluginMarketInstall.php)
- [整站模板的插件处理](../includes/SiteTemplateService.php)（`pluginActions()`、`installRequiredPlugins()`）
- [安装来源回执](../includes/MarketInstallOrigin.php)
- [AI 调用](../includes/AiService.php)、[多套 AI 配置与主 API](../includes/AiProfiles.php)（2.1.2）
- [市场插件包限制](../includes/PluginMarketPackage.php)
- [后台插件路由](../admin/plugin_page.php)
- [后台鉴权](../admin/includes/auth.php)
- [设置模型](../includes/models/SettingModel.php)
- [后台菜单接口](../admin/includes/sidebar_menu_api.php)
- [插件 CLI](../includes/commands/plugin.php)
- [语言注册表](../includes/i18n/LanguageRegistry.php)、[繁体整页转换](../includes/i18n/S2T.php)、[多语言部署](./LANGUAGES.md)
- [扩展字段](../includes/ExtFields.php)、[字段区渲染](../admin/includes/extfield_helpers.php)（2.0.4）
- [301 跳转与前缀规则](../includes/Redirects.php)、[旧地址兜底](../includes/LegacyUrls.php)（2.0.4）

后续维护：接口发生变化时同时更新本指南和对应示例；历史插件中的宽松 HTML 输出、旧 PHP 注释、未验证钩子不能当作新开发的安全标准。
