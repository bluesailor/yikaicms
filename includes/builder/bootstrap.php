<?php
/**
 * YikaiCMS 页面构建器引导：加载基类 + 元素 + 注册表 + 渲染器。
 * 从 includes/init.php require。设计见 yikaicms-docs/design-page-builder.md 与 plan-page-builder-p1.md。
 */

declare(strict_types=1);

require_once __DIR__ . '/../TagEngine.php';
require_once __DIR__ . '/../UrlPolicy.php';   // AbstractElement::safeHref/cssImageUrl 的权威实现
require_once __DIR__ . '/../HtmlPolicy.php';
require_once __DIR__ . '/../PageHeroStyleResolver.php';
require_once __DIR__ . '/../PageHeroDesignDraft.php';
require_once __DIR__ . '/BloxResponsiveValue.php';
require_once __DIR__ . '/BloxCssCompiler.php';
require_once __DIR__ . '/AbstractElement.php';
require_once __DIR__ . '/BloxHeaderStates.php';
require_once __DIR__ . '/BloxIcon.php';
require_once __DIR__ . '/BloxImageFraming.php';
require_once __DIR__ . '/../BloxNavIconMatcher.php';   // 语义词典在 includes/ 顶层（非 Blox UI 文案）
require_once __DIR__ . '/../NavCurrent.php';   // 导航当前位置（主题页头与导航元素共用）
require_once __DIR__ . '/BloxPluginRegistry.php';
require_once __DIR__ . '/BloxAssetCollector.php';
require_once __DIR__ . '/DynamicListItemSchema.php';
require_once __DIR__ . '/DynamicSiteData.php';
require_once __DIR__ . '/BloxDynamicTags.php';   // 动态标签 {{provider.field}}（v1.24）
require_once __DIR__ . '/SiteCopyrightSettings.php';
require_once __DIR__ . '/ProductTemplateDocument.php';
require_once __DIR__ . '/DetailTemplateResolver.php';   // 详情模板条件判定（v2 纯判定层，自包含无依赖）
require_once __DIR__ . '/DetailTemplateProvider.php';   // 候选模板 + 内容上下文准备（唯一取数处）
require_once __DIR__ . '/DetailTemplateHistory.php';    // 产品详情模板的发布历史与恢复（2.4.x）
require_once __DIR__ . '/TemplateReviewLinks.php';      // 产品详情模板的客户只读审阅链接（2.4.x）
require_once __DIR__ . '/DetailScopeSummary.php';       // 作用域只读摘要（后台展示用，不参与判定）
require_once __DIR__ . '/ArticleTemplateDocument.php';  // 文章详情模板渲染/起始布局
require_once __DIR__ . '/BloxQueryLoopPolicy.php';
require_once __DIR__ . '/BloxQuerySpec.php';   // 查询循环规格归一（2.0.3）
require_once __DIR__ . '/BloxQueryRunner.php';   // 查询循环执行器：计划 → 参数化 SQL（2.0.3）
require_once __DIR__ . '/BloxQueryFilters.php';   // 前台查询筛选：URL 参数 → 计划叠加（2.0.3）
require_once __DIR__ . '/BloxQueryFragment.php';   // 查询循环片段响应：AJAX 分页/加载更多/筛选（2.0.3）
require_once __DIR__ . '/BloxLoopQuery.php';   // 容器 Loop 查询（v1.25）：_query 归一/取数复用/分页参数
require_once __DIR__ . '/BloxInteractions.php';  // 元素交互（v1.28）：归一/授权/序列化
require_once __DIR__ . '/BloxGlobalQueries.php';   // 全局查询（v1.25）：可复用查询定义 + 用量索引
require_once __DIR__ . '/BloxComponents.php';      // 组件（v2.1）：母版目录 / 属性 / 实例展开 / 用量索引
require_once __DIR__ . '/BloxDocumentIndexes.php'; // 文档保存后的反向索引统一维护点
require_once __DIR__ . '/BloxElementPolicy.php';
require_once __DIR__ . '/BloxDisplayConditions.php';
require_once __DIR__ . '/BloxDesignSystem.php';
require_once __DIR__ . '/BloxCustomCode.php';      // 建站人员的高级配置：ID / 类 / 属性 / 自定义 CSS
require_once __DIR__ . '/BloxGlobalClasses.php';    // 全局样式类（v1.23）：目录/归一/CSS 输出/用量索引
require_once __DIR__ . '/BloxAurora.php';         // 极光动态背景（2.0.4）：容器与布局块
require_once __DIR__ . '/BloxStateStyles.php';     // 元素级交互状态颜色（2.0.4）：按钮、导航链接
require_once __DIR__ . '/BloxPresetClasses.php';   // 样式预设收编为全局类（RFC-1 第 4 点，2.0.4）
require_once __DIR__ . '/BloxDesignTheme.php';
require_once __DIR__ . '/BloxDesignDependencies.php';
require_once __DIR__ . '/HomeBloxBlockSchema.php';
require_once __DIR__ . '/ProductCatalogLayout.php';   // 产品目录排版设置解析（product-catalog 元素与渲染 partial 共用）

foreach (glob(__DIR__ . '/elements/*.php') ?: [] as $__elFile) {
    require_once $__elFile;
}

require_once __DIR__ . '/BuilderRegistry.php';
require_once __DIR__ . '/BloxDocumentValidator.php';
require_once __DIR__ . '/BloxValueSanitizer.php';
require_once __DIR__ . '/BloxUnknownKeys.php';
require_once __DIR__ . '/BloxMaintenanceMode.php';
require_once __DIR__ . '/BloxEmptyBinding.php';
require_once __DIR__ . '/BloxEdgeSamples.php';
require_once __DIR__ . '/BloxDocumentPipeline.php';
require_once __DIR__ . '/BloxAreaDocument.php';
require_once __DIR__ . '/BloxThemeHeaderDocument.php';
require_once __DIR__ . '/BloxPopupDocument.php';
require_once __DIR__ . '/../UploadReferences.php';
require_once __DIR__ . '/BloxTemplateMedia.php';   // 模板包携带图片（2.0.3）
require_once __DIR__ . '/BloxTemplateImporter.php';
require_once __DIR__ . '/BloxTemplateEditPolicy.php';
require_once __DIR__ . '/BloxAreaTemplatePresets.php';
require_once __DIR__ . '/BloxComponentPresets.php';
require_once __DIR__ . '/BloxSectionMetadata.php';
require_once __DIR__ . '/BloxBuiltinTemplateProvider.php';
require_once __DIR__ . '/BloxEditorContentDefaults.php';
require_once __DIR__ . '/BloxRemoteTemplateProvider.php';
require_once __DIR__ . '/BloxImportReview.php';
require_once __DIR__ . '/BloxRemoteTemplateInstaller.php';
require_once __DIR__ . '/BloxTemplateCatalog.php';
require_once __DIR__ . '/BloxAreaResolver.php';
require_once __DIR__ . '/BloxAreaAssignmentManager.php';
require_once __DIR__ . '/BloxAreaAssignmentMatrix.php';
require_once __DIR__ . '/BloxAreaLanguageManager.php';
require_once __DIR__ . '/BloxAreaEditorLanguageLinks.php';
require_once __DIR__ . '/BloxAreaEditorTarget.php';
require_once __DIR__ . '/BloxAreaConditions.php';
require_once __DIR__ . '/DynamicLoopTemplateRenderer.php';
require_once __DIR__ . '/BlocksLibrary.php';
require_once __DIR__ . '/BlocksLibraryMigration.php';   // 旧块库下线（2.1.0）：报告 → 预览 → 迁移
require_once __DIR__ . '/BloxDocumentWriteLock.php';
require_once __DIR__ . '/HomeBloxDocument.php';
require_once __DIR__ . '/PageBloxDocument.php';
require_once __DIR__ . '/BloxPageLayout.php';
require_once __DIR__ . '/BloxMotion.php';
require_once __DIR__ . '/BloxDotNav.php';
require_once __DIR__ . '/BloxSectionDivider.php';
require_once __DIR__ . '/BloxImageShape.php';
require_once __DIR__ . '/BloxOverlap.php';
require_once __DIR__ . '/ChannelBloxDocument.php';
require_once __DIR__ . '/BloxPublicationStatus.php';
require_once __DIR__ . '/HomeAboutContent.php';
require_once __DIR__ . '/HomeAboutLocalization.php';
require_once __DIR__ . '/HomeItemListLocalization.php';
require_once __DIR__ . '/HomeFaqContent.php';
require_once __DIR__ . '/HomeTestimonialsContent.php';
require_once __DIR__ . '/HomeCtaContent.php';
require_once __DIR__ . '/HomeBlockTextLocalization.php';
require_once __DIR__ . '/HomeItemTextLocalization.php';
require_once __DIR__ . '/HomeLayoutDocument.php';
require_once __DIR__ . '/HomeBloxRenderContext.php';
require_once __DIR__ . '/BloxFrontendEditTarget.php';
require_once __DIR__ . '/BlockRenderer.php';
require_once __DIR__ . '/HomeBloxRenderer.php';
require_once __DIR__ . '/BloxPopupRuntime.php';
require_once __DIR__ . '/BloxErrorPageRuntime.php';   // 404 模板（v1.26）：render404 挂接
require_once __DIR__ . '/BloxArchiveTemplateRuntime.php'; // archive 模板（v1.26）：list.php 挂接
require_once __DIR__ . '/BloxSearchTemplateRuntime.php';  // search 模板（v1.26）：search.php 挂接

BloxAssetCollector::bootstrap();
if (function_exists('add_action')) add_action('ik_head', [BloxPageLayout::class, 'renderHead'], 30);
if (function_exists('add_action')) add_action('ik_head', [BloxMotion::class, 'renderHead'], 31);
if (function_exists('add_action')) add_action('ik_head', [BloxMotion::class, 'renderTransitionHead'], 32);
BloxDesignSystem::bootstrap();
BloxGlobalClasses::bootstrap();
BloxPopupRuntime::bootstrap();
