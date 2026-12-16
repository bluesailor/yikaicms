# YikaiCMS 扩展开发：AI 阅读入口

更新于 2026-12-16，按 v2.4.1 候选核对（上一轮为 v2.4.0 `2594336a`，再上一轮为 v2.3.6 `3994a26c`）。适用于不同 AI 编程助手和人工开发者，不依赖特定工具、账号或本机路径。

## 阅读顺序

1. 先读本文。仓库根目录目前没有 AGENTS.md；目标仓库另有协作说明时一并阅读。
2. 开发业务插件：读 [插件开发指南](./PLUGIN-DEVELOPMENT.md)。
3. 开发网站模板/主题/整站模板：先读 [模板制作入口](./TEMPLATE-AUTHORING.md)（规则摘要、格式版本、检查命令、任务卡），再按交付物读 [模板开发指南](./THEME-DEVELOPMENT.md) 或 [整站模板工作流](./SITE-TEMPLATE-WORKFLOW.md)。
4. 插件要让自己的公开数据随整站模板导出导入：再读 [整站模板中的插件数据](./SITE-TEMPLATE-PLUGIN-DATA.md)（英文）。
5. 阅读指南指定的实际源码和相邻实现，再给出修改范围并动手。

2.0.4 起常用的现成能力，先查它们再决定要不要自己写：扩展字段（`includes/ExtFields.php`，插件指南 8.1、模板指南 8.5）、自定义网址与 301 跳转（`ProductRouteModel`、`includes/Redirects.php`，支持 `/旧目录/*` 前缀规则）、从 WordPress 迁移（命令行 `tools/wp-import.php`，含 Contact Form 7 表单、菜单、ACF 字段与旧地址兜底；2.0.5 起支持 Betheme / Muffin 页面、`--type-map` 自定义类型映射与迁移程度报告）。
2.1.0 起：网页构建器组件（母版 + 引用实例，可嵌套、锁定版本、变体，模板包带母版，模板指南 9.5）与预置组件；插件密钥统一存 `SecretStore`（插件指南 8.2）；AI 能力注册必须声明权限键与确认档位（插件指南 6.2）；`AiService::describeImage($bytes, $mime, $instruction)` 让模型看一张图（OpenAI 兼容与 Anthropic 两种格式，媒体库的 AI 替代文字用它，`includes/media/MediaAltAi.php`）；界面语言包按需下载（[多语言部署](./LANGUAGES.md) 第五节）；客户评价独立成表（`testimonialModel()`，模板指南 9.6）。2.1.1：组件固定的版本不再清理、导出时带上固定的那一版（模板指南 9.5）；后台脚本错误记进错误日志（级别 JS）与站点健康，排查编辑器问题先看这里；改了前台模板或插件后台页，提交前跑 `bash tools/premerge-check.sh --full --browser` 的浏览器阶段。
2.1.2：AI 设置可保存多套 API 配置、选一套为主 API（`includes/AiProfiles.php`，存在设置 `ai_profiles` / `ai_active_profile`）。主 API 照旧写回 `ai_provider` / `ai_base_url` / `ai_api_key` / `ai_model` / `ai_translation_model`，扩展用 `aiService()` 或读这几个键就跟随主 API；**不要自己写这几个键**（与配置列表脱节，下次切换主 API 时被覆盖），也不要导出、打印它们（已列入敏感设置，不随配方与整站模板走）。`new AiService($provider, $key, $model, $baseUrl)`：参数传 `null` 读当前设置（模型与地址只在服务商与当前设置相同时沿用），传 `''` 用该服务商的默认值；指定另一家服务商时必须同时传它自己的 Key，不要拿当前 Key 去调别家。`chat($prompt, $system, $temperature, $jsonObject)` 第 4 个参数要求 JSON 输出（接口不支持时自动退回普通请求，返回内容仍要自己解析、校验）。翻译专用模型在 `ai_translation_model`，为空时用默认模型（传 `null`，不要传 `''`）。内容的 AI 翻译新建的译文一律是草稿（`status = 0`），站长在后台私有预览（`admin/draft_preview.php`）检查后发布；AI重译已有译文时（2.2.1 起，`includes/TranslationWrite.php`）只直接覆盖机器写入、没人改过的草稿，已上线（任何非草稿状态）、人改过或审过的一律存为待审译文，由站长在编辑页逐字段采用，发布状态不变（2.2.0 及更早会把已上线译文改回草稿）；新建的产品译文按分类的翻译组换成目标语言分类，没有对应分类时放未分类；前台模板里的栏目列表、分类、站内链接要用 `contentListUrl()`、`draftPreviewEntityUrl()`、`adminPreviewContentHref()`，GET 表单加 `adminDraftPreviewHiddenInputs()`（`includes/frontend_preview.php`，模板指南 8.3），否则预览里点链接会跳出预览、落到公开页或 404。
2.2.0：外部 AI 接入（MCP，`mcp/`、`includes/ai-access/`，默认关闭）给 AI 客户端签发令牌，按能力读取或提交草稿/内容提案，令牌不能发布；没有插件钩子。`SecretStore::put()` 加密不可用时抛 `SecretStoreException`、不再明文保存（插件指南 8.2）。
2.2.1：产品修改草稿（已上架版本照常展示，草稿用私有预览渲染前台产品模板，`includes/ProductEditDraft.php`）；译文来源追踪与待审译文（`includes/TranslationState.php`）、产品批量翻译任务（`includes/TranslationBatches.php`）；MCP 增加产品读取与内容提案。扩展接口不变。
2.3.1：`AiService::setBeforeRequest(?Closure $hook)` 在每次真正发出 HTTP 请求前调用钩子（含分段、校对与 JSON 模式被拒后的兼容重试；钩子抛出的普通异常会让这次请求不发出，`chat()` 返回失败结果），只设在自己 `new` 的实例上，不要设在 `aiService()` 的共享实例上（插件指南 6.3）。批量翻译的上限改按模型请求计（`translation_batches.requests`，默认每项 `TranslationBatches::REQUESTS_PER_ITEM` = 16 次；升级前的批次 `requests_known = 0`，页面显示「未知」）。只有数值和单位的规格参数（如 `±0.02 mm`、`Ø320 mm`）不送模型、原样保留（`translationIsMeasurement()`，`includes/content_translation.php`）。外部 AI 接入：MCP 说明覆盖全部提案工具；站长可在 `config.php` 定义 `YK_AI_ACCESS_DISABLED` 全站关闭 AI 外部访问——这是站长的操作，AI 编程助手按下文「不修改 config/config.php」不得自行添加或删除。产品图片比例与填充（首页产品区块、产品目录卡片、详情主图与相册各一份，`BloxImageFraming::productControls()` / `productFrame()`，模板指南开头的 2.3.1 说明）；媒体库设置「显示官方素材」（设置键 `media_official_assets`，缺省开启，`RemoteOfficialMedia::enabled()`），关闭时两个选图弹窗都只开本站媒体、官方目录接口直接拒绝。扩展接口不变，整站模板可移植表结构不变。
2.3.2：新增「企业内容管理员」角色预设（权限键 `enterprise_content`，`includes/permissions.php` 的 `enterpriseContentPermissions()` / `isEnterpriseContentAdmin()`），只管新闻、产品、案例；可另开 `enterprise_ai_translation`（后台 AI 翻译）与 `enterprise_case_seo`（案例 SEO 字段），两项互不依赖。会话里的权限按这个预设收窄，角色上多存的键（含插件权限键）不生效；前台每次请求开头用 `refreshFrontendAdminIdentity()` 按账号当前角色刷新会话权限，后台照旧在 `refreshAdminIdentity()` 刷新。企业账号看不到前台工具条与就地编辑，页面编辑器与 AI 助手接口在服务端返回 403。控制台「最新询盘」只给有 `form` 权限的账号（所有非超管角色都按这条）。首页产品区块新增卡片圆角 `product_card_radius`（模板指南开头的 2.3.2 说明）。扩展接口不变，整站模板可移植表结构不变。
2.3.3：首页「数据统计」「我们的优势」两个 `home-block` 的条目文字按语言存储（`includes/builder/HomeItemTextLocalization.php`）：某语言改过的文字存在区块数据 `stats_labels` / `advantage_texts`（`{语言: {条目下标: {字段: 文字}}}`），`stats_items` / `advantage_items` 里只留各语言共用的数字、图标与旧版不分语言的自定义文字；不要再把文字直接写进条目数组。优势条目没存条目时取「首页设置」的 `home_adv_N_*`（与数据统计一致）。首页编辑器的本地恢复副本按编辑语言分键（`…:home:<语言>`）。简体站点的繁体视图（`displayLang()` 为 zh-TW、`siteLang()` 为 zh-CN）画布在输出时整页简→繁，`<html lang>` 用 `displayLang()`，画布内不做内联改字。关于区块自带按钮渲染时走 `LocalizedUrl::siteLink()`。扩展接口不变，整站模板可移植表结构不变。
2.3.4：结构化产品参数。新表 `product_spec_defs`（参数定义：代码、类型、单位、各语言名称与选项、可筛选、卡片显示、停用）与 `product_spec_values`（已发布的参数值），迁移 `20261201_product_spec_tables`；读写用 `includes/ProductSpecs.php` 的 `ProductSpecDefs` / `ProductSpecValues`，不要直接拼 SQL。值存在翻译组的规范产品键上（`translation_group_id`，为空时用 `id`），各语言共用；文本类型的值按语言存。产品修改草稿带参数值（快照 `specv`），应用后才写进值表；旧的 `products.specs` 不改、不自动转换，旧规格行可在参数面板里对应到参数（产品元数据 `spec_legacy_map`）。前台：详情页先列结构化参数再列旧规格行（`ProductSpecValues::displayRows()`）；产品目录按 `spec_<代码>` 筛选（筛选页 noindex，canonical 指向不带筛选的目录页，`ProductCatalogRequest`）；产品卡片最多显示 3 个卡片参数（`ProductSpecValues::withCardLabels()`，片段 `includes/partials/product-spec-cards.php`）；询盘在 `extra.product_specs` 存提交时已发布参数的文字快照。这两张表不在整站模板可移植表里：有参数定义的站点导出版本 3 的模板包，参数放在 `core_data.product_specs`（`includes/SiteTemplateProductSpecs.php`）；产品导入包可带 `spec_definitions` 与各产品的 `spec_values`。扩展接口不变。本版带一条数据库迁移：无人值守与远程升级会回滚文件并转人工，由站长在后台发起升级并执行迁移。同版起首页动态区块（`home-block`：行动号召、关于、客户评价、优势、合作伙伴、栏目、自定义区块）的覆盖文字也按语言存（`includes/builder/HomeBlockTextLocalization.php`）：某语言自己的 `override_*` / `custom_*` 文字存在区块数据 `_home_block_i18n`（`{语言: {字段: 文字}}`，空串 = 这种语言跟随首页设置），原来的 `override_*` 只作没有自己文字的语言的回落；首页 FAQ 与关于区块另有 `_home_faq_i18n`、`_home_about_i18n`。不要把编辑语言的文字直接写进共享的 `override_*`，否则会盖到其他语言的首页。
2.3.5（维护版）：插件包下载改回 GET（2.3.4 对无正文的请求也设了 `CURLOPT_POSTFIELDS`，cURL 因此发 POST，OSS 包源回 405，市场安装、升级与整站模板「一并安装所需插件」全部失败）；市场目录仍是 POST（授权码与域名放正文）。自己写的 cURL 请求同样注意：只在确有正文时才设 `CURLOPT_POST` / `CURLOPT_POSTFIELDS`，设成 `null` 也会变成 POST。市场安装失败写一行管理日志 `market_install_failed`（`includes/PluginMarketInstallLog.php`，`stage=catalog|download|verify|install`，不含下载地址与授权信息）。网页构建器「栏目 / 分类导航」（`category-nav`）在紧凑列表样式下新增「浅色链接」（数据键 `light_links`，默认关闭，模板指南开头的 2.3.5 说明）。扩展接口不变，没有数据库迁移，整站模板可移植表结构不变。
2.3.6（维护版）：整站模板市场「预览并导入」失败时按阶段写服务器错误日志（`storage/logs/error-Ym.log`，后台「系统信息 → 错误日志」），一行 `[site-template-market] prepare_market failed ref=… stage=catalog|download|verify|preview code=… class=…`，下载失败另带 HTTP 状态、传输错误类别（按 cURL errno 归类）、应收/实收字节；不记网址、异常原文、本机路径或授权信息（`includes/SiteTemplateMarketDiagnostics.php`）。页面显示文案加 `(#参考编号)`，与日志对应；验包与准备预览阶段的无代码异常改显示「操作失败」，不再一律说「模板下载未完成」。nginx / 宝塔部署样例在 server 级加 `charset utf-8; charset_types text/plain;`，让中文 `llms.txt` / `robots.txt` 带上 UTF-8（nginx 不读根目录 `.htaccess` 的 `AddCharset`）。扩展接口不变，没有数据库迁移，整站模板可移植表结构不变。
2.4.0（功能版）：多语言产品目录与询盘。没有数据库迁移，表结构不变，新数据都放在已有的元数据、设置和 JSON 字段里。①产品起订量与价格区间是产品元数据 `_yk_moq` / `_yk_moq_unit` / `_yk_price_range`（按语言行各存一份，读写用 `includes/ProductOffer.php`；前台正式页一次读出，后台私有预览逐键走 `getMeta()` 以便用草稿值），下划线开头，扩展字段不能用这几个键。②新设置：`product_card_inquiry`、`product_inquiry_bar`（没有设置行时视为开启）、`product_key_specs`（`0` 关闭或 4–8，缺省 6）、`translation_glossary_<语言>`（JSON 术语表，`includes/TranslationGlossary.php`，接在 `translationTerms()` 上，单条与批量翻译同一规则）。③询盘来源存在 `forms.extra._yk_inquiry`（页面语言、产品、型号、可移植的站内来源路径、通知邮件日志编号；`includes/InquiryAttribution.php`），表单字段名 `page_lang` 与 `_yk_inquiry` 保留；`renderFormSecurityFields($slug, $signed = true)` 传 `false` 时不签发产品签名，供预览页使用。④翻译批次 `translation_batches.content_type` 新增 `article`、`page`、`category`，按种类判权（`translationBatchTypes()`，`includes/permissions.php`）；已上线、人改过或审过的目标只生成待审提案，不直接写入。⑤结构化参数定义多了 `translate_rule`（`keep` / `label` / `value`，未设置时与 2.3.4 相同，`includes/ProductSpecTranslation.php`）。⑥网页构建器新可选元素 `product-highlights`（`includes/product_highlights.php`，已发布模板不受影响）；首页产品区块的手选结果按语言存在 `data.product_selection[<语言>] = {manual, slugs}`，旧区块不带这个键时照旧显示最新产品。⑦产品模板的登录态前台预览入口 `admin/product_template_preview.php`，通过 `YK_ADMIN_DRAFT_PREVIEW`（含 `product_meta`）把草稿值交给 `getMeta()`。⑧两项已发布缺陷修正：`ChannelModel::getNav()` 返回完整的栏目树（2.0.5–2.3.6 排在产品中心之后的栏目丢子栏目），语言版本栏不再覆盖单页编辑页的 `$page`。⑨「单页管理 → 新建」（含构建器顶栏新建）建出的单页先是隐藏状态（`status = 0`），并在 `metas` 里记 `channel` / `_yk_awaiting_first_publish`（`includes/PagePublication.php`）；第一次在构建器里发布、或在单页列表里点「启用」，才设为可见并清掉标记。导航、站点地图与公开网址只认 `status = 1`，草稿预览照常可用；之后的草稿保存不改访客看到的已发布版本。人为隐藏的老页面没有这个标记，构建器发布不会把它重新打开。直接写 `channels` 建页的插件不受影响。⑩首页发布确认框的摘要（`PublishImpactSummary::home()`）多了 `scope`（`all` / `languages` / `none`）：首次发布或共享部分有改动时列出全部已启用语言，每行带 `own` 标出是否改了自己的文字。插件与主题接口没有不兼容的改动。
2.4.1（维护版）：本版带一条数据库迁移 `20261212_blox_component_revision_unique`：给 `blox_component_revisions` 的 `(component_uuid, version)` 加唯一索引（先删同号重复，每组留 id 最大的一份），不加表不加列、整站模板可移植表结构不变；带迁移的版本无人值守与远程升级会回滚文件并转人工，由站长在后台发起升级并执行迁移。①组件发布在锁内进行（`BloxComponents::lockForPublish` 锁住全部母版行），版本号越过已有修订；扩展代码不要自己往 `blox_component_revisions` 插行。②组件发布影响（`includes/builder/BloxComponentPublishImpact.php`）：会让实例已填覆盖值失效的改动（删属性、改类型等）要求发布请求带 `override_ack`，否则接口返回 409；已发布过的属性键在编辑器里只读。③产品详情模板发布历史（`includes/builder/DetailTemplateHistory.php`，每模板留 10 份，恢复只写草稿）与客户只读审阅链接（`includes/builder/TemplateReviewLinks.php`，新的根目录公开入口 `review.php?t=<编号>.<随机串>`，1–30 天到期、可撤销、每模板最多 20 条有效、库里只存令牌的 HMAC）都存在私有表 `content_revisions`（`target_type` 为 `detail_template` / `tpl_review`），不进整站模板导出；渲染审阅页时定义常量 `YK_PRODUCT_TEMPLATE_REVIEW`，`product.php` 据此不计浏览量、不进整页缓存、询价表单只读。④单页的「首次发布前隐藏」标记现在由任何显式的可见性决定清除（`PagePublication::decide()`：行锁 + 写状态 + 清标记同一事务）：在「网站页面」里启停或发布审过的译文之后，构建器发布不会再把有意隐藏的页面打开；插件改单页可见性请走它。⑤后台 AI 助手的两个界面统一处理 HTML 错误页、超时、会话过期与 JSON 错误；SEO 快捷指令改为询问真实的文章标题或编号。插件加载、钩子与安装接口不变。
2.0.6（热修复）：控制台「检查更新」恢复（升级接口只认 POST + CSRF），控制台顶部提醒收进后台右上角铃铛（`includes/AdminNotices.php`，已知最新版本由 `includes/UpdateNotice.php` 记录）；扩展接口不变。
2.0.5 起：多语言网址统一走 `LocalizedUrl`（内容、产品、栏目的各语言网址、hreflang、语言切换与 canonical，插件指南 5.5），设计变量扩到间距 / 容器宽度 / 排版（`BloxDesignScale`、`BloxDesignType`，模板指南 9.x），后台文章分类可由插件接管（`admin_article_categories` 过滤器）。

本文档中的源码路径相对于项目根目录。指南是接入说明，不覆盖用户授权或目标版本真实接口；找不到接口时说明差异，不要虚构替代 API。

## 范围

只覆盖普通 CMS 业务插件与 PHP 网站主题。**不涉及易开网页构建器（Yikay Builder）的编辑器插件开发**：不开发元素注册器、编辑器控件、画布扩展、编辑器模板提供器或修改编辑器内核。v1.20.0 起可视化编辑器对外名称为「易开网页构建器」，源码类名、模板包格式和数据表仍沿用 BLOX/Blox 命名（如 `BloxTemplateModel`、`yikaicms-blox-template`），搜索代码时两个名称都要查。网站主题应保留已有系统兼容调用，但这不构成编辑器扩展任务。

专业授权能力（渲染永远免费，收费的只是作者端的创建与修改）：

- 易开网页构建器的循环模板（含 2.0.3 新增的查询筛选元素）、显示条件、样式预设、表格、价格方案、全局类、元素交互，由 `yikai-builder`（易开网页构建器 Pro）插件提供，经插件市场分发、不随完整包。
- v2.0.0 起，内容维护模式、单页外框覆盖（本页内容宽度、两侧留白、内容背景）与整站模板导出同属专业授权；2.0.4 起高级字段（重复器、字段组、关联、条件逻辑、按分类挂载，以及栏目 / 产品分类 / 全站选项字段）也在此列，只限新建与修改字段定义，已有字段照常显示和填写。这几项代码在核心、按注册码判定（`config/blox-feature-policy.php` 的 `licensed_core` 档，以及 `license_allows_site_template_export()`），不需要 Pro 插件。
- 免费：整站模板导入与模板市场、商城插件（`shop`）以及其余全部能力。

插件与主题不要依赖上述专业能力，也不要复制或绕过它们的授权检查（`BloxFeaturePolicy`、`license_*` 函数）。

## 通用要求

- **命名约定（2.0.4 起）**：可视化构建器的英文及所有外语名称是 **Yikay Builder**，中文仍叫「易开网页构建器」，界面文案里不再出现「Blox」。核心的构建器前台 / 编辑器静态资源由 `assets/js/blox-*.js`、`assets/css/blox-*.css` 改名为 `assets/js/yikay-*.js`、`assets/css/yikay-*.css`；新增资源用 `yikay-` 前缀。老主题经 `BloxAssetCollector::addScript()` / `addStyle()` 登记的旧文件名会自动换成新文件，模板里直接写死的旧地址需要自己改。源码类名（`Blox*`）、数据表与设置键（`blox_*`）、钩子名（`blox_icon_sets` 等）、前台 CSS 类名（`blox-*`）、模板包格式（`yikaicms-blox-template`）、后台地址（`admin/blox_*.php`）**保持不变**，不要自行改名。

- **运行下限 PHP 8.2（2.1.3 起；此前是 8.0）**（`RuntimeRequirements::PHP_MINIMUM`、composer `php >=8.2`），推荐 8.3 或更高。核心代码可以使用 8.1 / 8.2 的特性（enum、readonly 属性与类、`never` 返回类型、first-class callable、`array_is_list()` 等），改到旧代码时顺手换成新写法即可，不做全仓批量改写。扩展（插件 / 主题）要看面向谁：还要装到 2.1.2 及更早站点的，仍须能在 PHP 8.0 上加载——`requires_php` 写 8.0，不用上述 8.1+ 特性（CI 用 `tools/check-php80-runtime.php` 在 8.0 上编译随包插件与主题）；只面向 2.1.3+ 的，在 plugin.json / theme.json 写 `requires_cms` >= 2.1.3、`requires_php` >= 8.2 后可以用新特性。
- 原生 PHP，不引入框架。SQL 兼容 MySQL 5.7 / MariaDB 10.x；需要支持 SQLite 的路径使用现有数据库分支。
- 不使用 CTE、窗口函数、JSON_TABLE 或 MySQL 8 专属排序规则。表名使用 DB_PREFIX，值使用参数绑定。
- 新 PHP 文件声明 strict_types；复用模型、db()、配置、权限、CSRF、多语言和缓存接口，不另造一套用户或数据库连接。
- 普通 HTML 文本和属性输出必须 e() 转义；URL 校验与 HTML 转义是不同步骤。富文本仅使用系统受控渲染链。
- 后台富文本编辑器自 v1.20.0 起为随包 HugeRTE（`assets/hugerte/`），`/assets/tinymce/` 已移除。新代码使用全局 `hugerte`；`assets/js/rich-editor.js` 仅为第三方旧代码保留 `window.tinymce` 别名。不要硬编码 TinyMCE 资源路径；依赖编辑器插件或 API 的扩展需在目标版本实测。
- 中文、英文、日文界面文案齐全。资源自托管，不依赖公共 CDN。
- 多语言：语言代码只用 `includes/i18n/LanguageRegistry.php` 登记的，不另写语言列表；站内链接用 `langUrl()` / `langPrefix()`，不手拼 `/en/`（站点可能启用了语言域名）；前台样式用逻辑方向（`ms-*`、`text-start` 等），阿拉伯语页面才能镜像。繁体中文（zh-TW）是简体页面的整页转换，会原样提交回服务器比对的数据按 [多语言部署](./LANGUAGES.md) 第四节处理。
- 繁体中文：界面文案写进 `lang/zh-CN.php` 后用 `php tools/i18n/zh-tw.php` 生成 `zh-TW.php`（2.0.4 起，单测会拦过期的繁体包）；内容只存简体，不要另建繁体内容。
- 无障碍：新页面与模板按 WCAG 2.2 AA 写——表单控件有关联标签、图标按钮有 `aria-label`、标题不跳级、小字对比度至少 4.5:1、点击区域不小于 24px；要点见主题指南 8.6 与插件指南 5.6。
- 不修改 config/config.php、管理员凭据、安装锁或用户数据；不重置站点图片、视频、配色和内容。
- 不修改核心文件（升级会覆盖的文件，含 `themes/default/` 与随包插件），定制放插件、非默认主题或 `overrides/`。2.0.3 起升级前会按包内哈希清单（`config/release-manifest.php`，2.0.3 时叫 `config/release-files.php`）比对：新版本要覆盖的文件若被本站改过，在线升级列出文件、等站长确认，自动升级与远程升级直接跳过这次升级。
- 只修改被授权的目录；发现已有改动不得回退。遵守目标仓库的工作树与提交约定。
- 未获明确授权不安装启用、不改生产数据库、不部署、不上架市场。开发交付与市场发布分开。

## 可交给 AI 的任务模板

```text
请先阅读 deploy/AI-DEVELOPMENT.md，以及其中对应的插件或主题指南。
目标 CMS 版本：由我指定；未指定时读取 config/version.php 并报告。
扩展类型：普通业务插件 / PHP 网站主题。
名称与 slug：……（不得与官方插件/主题同名）
业务目标及页面：……
允许修改的目录：……
参考界面或现有模块：……
需要保留的站点数据：……
是否允许安装到开发站：……

先核对真实接口，不涉及易开网页构建器（Yikay Builder）编辑器插件开发。
代码须兼容扩展声明的最低 PHP（要支持 2.1.2 及更早站点时为 8.0）；完成代码、必要的本地资源、README 和 CHANGELOG；
报告修改清单、最低兼容版本（CMS/PHP）、简单验证结果及未验证项，不自动发布。
```

## 交付要求

交付完整插件/主题目录，说明安装入口、配置项、依赖、数据存储和升级行为。日常只做相关 PHP 语法与功能冒烟（至少在扩展声明的最低 PHP 版本下做一次 `php -l`）；正式合并或发布时遵守仓库完整门禁。未执行的测试不能标为通过，参考截图不能当作实际成品截图。
