<?php

declare(strict_types=1);
?>
    <?php /* ===== 顶栏 ===== */ ?>
    <header class="blox-editor-header h-14 bg-gray-900 text-white flex items-center justify-between px-4 gap-4 select-none">
        <div class="blox-header-brand flex items-center gap-3 min-w-0">
            <?php
            // 前台来源优先；没有来源时保留 back=home 与对象管理页的既有返回路径。
            $hasFrontendReturn = ($editorReturnTo ?? '') !== '';
            $templateManagerBack = $templateId && in_array(($templateType ?? ''), ['header', 'footer'], true)
                ? '/admin/blox_templates.php?type=' . rawurlencode((string) $templateType)
                    . ($areaEditorLanguage !== '' ? '&area_lang=' . rawurlencode($areaEditorLanguage) : '')
                    . '#blox-language-areas'
                : '/admin/blox_templates.php';
            $bloxBackUrl = $hasFrontendReturn
                ? $editorReturnTo
                : (($editorBackTo ?? '') === 'home'
                    ? '/admin/blox_editor.php?home=1'
                    : ($templateId ? $templateManagerBack : ($isHomeBlox ? '/admin/site_setup.php' : '/admin/page.php')));
            if ($templateId && $templateType === 'product-detail' && !$hasFrontendReturn) $bloxBackUrl = '/admin/product_design.php';
            $bloxBackTitle = $hasFrontendReturn
                ? __('blox_return_to_page')
                : (($editorBackTo ?? '') === 'home' ? __('blox_back_to_home_editor') : __('admin_back'));
            ?>
            <a href="<?php echo e($bloxBackUrl); ?>" data-testid="blox-back"
               @click="requestEditorBack($event)"
               data-frontend-return="<?= $hasFrontendReturn ? '1' : '0' ?>"
               class="text-gray-300 hover:text-white inline-flex items-center gap-1 text-sm shrink-0" title="<?= e($bloxBackTitle) ?>">
                <i class="ti ti-chevron-left text-lg"></i>
                <?php if ($hasFrontendReturn || ($editorBackTo ?? '') === 'home'): ?>
                <span class="text-xs whitespace-nowrap"><?php echo e($bloxBackTitle); ?></span>
                <?php endif; ?>
            </a>
            <span class="blox-header-brand-copy hidden min-[1920px]:inline-flex items-center gap-1.5 font-bold tracking-wide shrink-0">
                <?php // 2.0 起构建器是正式主力编辑器：顶栏用产品名 Page Builder，右上角挂品牌角标，不再挂「实验」标签 ?>
                <i class="ti ti-stack-2 text-blue-400"></i>
                <span class="relative pr-6" data-testid="blox-header-brand">Page Builder<span
                      class="absolute -top-2 right-0 rounded bg-blue-500 px-1 text-[9px] font-semibold leading-4 tracking-normal text-white"><?php echo e(__('blox_header_brand_badge')); ?></span></span>
            </span>
            <?php if ($bloxPageSwitcher !== []): ?>
            <?php // 页面切换器：不离开 Page Builder 直接换到其他页面；有未保存改动时沿用离开确认 ?>
            <div class="blox-header-page relative min-w-0" x-data="{ open: false }" data-testid="blox-page-switcher"
                 @keydown.escape.stop="open = false" @click.outside="open = false">
                <button type="button" data-testid="blox-page-switcher-toggle"
                        @click="open = !open; if (open) { pageSwitcherQuery = ''; $nextTick(() => $refs.pageSwitcherSearch.focus()); }"
                        :aria-expanded="open ? 'true' : 'false'" aria-haspopup="true"
                        title="<?= e(__('blox_page_switch') . ' · ' . ($isHomeBlox ? __('blox_page_switch_home') : $page['name'])) ?>"
                        class="inline-flex max-w-full min-w-0 items-center gap-1 rounded px-1 text-sm text-gray-400 hover:bg-gray-800 hover:text-white">
                    <?php // 只说「在编辑哪个页面」；草稿/发布状态由右侧的保存状态与「未发布变更」徽标表达 ?>
                    <span class="truncate">/ <?php echo e($isHomeBlox ? __('blox_page_switch_home') : $page['name']); ?></span>
                    <i class="ti ti-selector shrink-0 text-xs" aria-hidden="true"></i>
                </button>
                <div x-show="open" x-cloak class="absolute left-0 top-full z-50 mt-2 w-72 rounded border border-gray-700 bg-gray-900 p-2 shadow-xl"
                     data-testid="blox-page-switcher-menu">
                    <input type="search" x-ref="pageSwitcherSearch" x-model="pageSwitcherQuery" data-testid="blox-page-switcher-search"
                           placeholder="<?= e(__('blox_page_switch_search')) ?>" aria-label="<?= e(__('blox_page_switch_search')) ?>"
                           @keydown.enter.prevent="const first = $el.parentElement.querySelector('a[data-testid=blox-page-switcher-item]'); if (first) first.click()"
                           class="mb-2 w-full rounded border border-gray-700 bg-gray-800 px-2 py-1.5 text-xs text-gray-100 placeholder:text-gray-500 focus:border-blue-500 focus:outline-none">
                    <div class="max-h-80 overflow-y-auto blox-scroll">
                        <template x-for="item in pageSwitcherMatches()" :key="item.url">
                            <a :href="item.url" @click="requestEditorNavigation($event)" data-testid="blox-page-switcher-item"
                               :aria-current="item.current ? 'page' : null"
                               class="flex items-center gap-2 rounded px-2 py-1.5 text-xs"
                               :class="[item.current ? 'bg-blue-600 text-white' : 'text-gray-300 hover:bg-gray-800 hover:text-white', item.level ? 'pl-6' : '']">
                                <i class="ti shrink-0" :class="item.url.indexOf('home=1') !== -1 ? 'ti-home' : 'ti-file'" aria-hidden="true"></i>
                                <span class="min-w-0 flex-1 truncate" x-text="item.name"></span>
                                <span x-show="item.slug" class="shrink-0 font-mono text-[10px] text-gray-500" x-text="item.slug"></span>
                            </a>
                        </template>
                        <p x-show="!pageSwitcherMatches().length" class="px-2 py-1.5 text-xs text-gray-500"><?= e(__('blox_page_switch_empty')) ?></p>
                    </div>
                    <div x-show="pageSwitcherCreate.can" class="mt-2 border-t border-gray-700 pt-2" x-data="{ adding: false, name: '' }">
                        <button type="button" x-show="!adding" data-testid="blox-page-switcher-create"
                                @click="adding = true; name = pageSwitcherQuery.trim(); $nextTick(() => $refs.newPageName.focus())"
                                class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-xs text-blue-300 hover:bg-gray-800 hover:text-white">
                            <i class="ti ti-plus shrink-0" aria-hidden="true"></i><span><?= e(__('blox_page_switch_create')) ?></span>
                        </button>
                        <form x-show="adding" x-cloak @submit.prevent="createPageFromSwitcher(name)" class="flex items-center gap-1.5"
                              data-testid="blox-page-switcher-create-form">
                            <input type="text" x-ref="newPageName" x-model="name" maxlength="100"
                                   placeholder="<?= e(__('blox_page_switch_create_placeholder')) ?>"
                                   aria-label="<?= e(__('blox_page_switch_create_placeholder')) ?>"
                                   @keydown.escape.stop="adding = false; name = ''"
                                   class="min-w-0 flex-1 rounded border border-gray-700 bg-gray-800 px-2 py-1.5 text-xs text-gray-100 placeholder:text-gray-500 focus:border-blue-500 focus:outline-none">
                            <button type="submit" :disabled="!name.trim() || pageSwitcherCreating"
                                    class="shrink-0 rounded bg-blue-600 px-2.5 py-1.5 text-xs font-medium text-white hover:bg-blue-700 disabled:opacity-50">
                                <?= e(__('blox_page_switch_create_submit')) ?>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
            <?php else: ?>
            <span class="blox-header-page min-w-0 text-gray-400 text-sm truncate">/ <?php echo e($isHomeBlox ? __('blox_page_switch_home') : $page['name']); ?></span>
            <?php endif; ?>
            <?php
            // 顶栏要说清"我在编辑哪种对象"（TASK-003 A）：名字来自 BloxAreaTemplatePresets::displayName()
            // （真实模板名，不是样本标题）。
            // 覆盖范围与"避免重复徽标"的取舍：
            // - 产品/文章详情模板、弹窗、单页（模板或页面编辑器）→ 本徽标；
            // - 页头/页脚 → 已有的区域语言+上下文徽标（blox-area-language-context）已说明类型，不再叠加；
            // - 首页 → 名称位已写「首页草稿」，同样不叠加。
            // 窄屏隐藏（hidden sm:inline-flex）：小屏优先保住名称与右侧动作按钮，不挤压不覆盖。
            $editorTypeBadge = '';
            if ($templateId) {
                $editorTypeBadge = match ($templateType) {
                    'product-detail' => __('blox_editor_type_product_detail'),
                    'article-detail' => __('blox_editor_type_article_detail'),
                    'popup' => __('blox_tpl_type_popup'),
                    'page' => __('blox_editor_type_page'),
                    'component' => __('blox_component_editing'),
                    default => '',
                };
            } elseif (!$isHomeBlox && $id > 0) {
                $editorTypeBadge = __('blox_editor_type_page');
            }
            ?>
            <?php if ($editorTypeBadge !== ''): ?>
            <span data-testid="blox-editor-type-badge"
                  class="hidden sm:inline-flex shrink-0 items-center gap-1 rounded bg-gray-700/60 px-1.5 py-0.5 text-[10px] font-medium text-gray-300"
                  title="<?php echo e($editorTypeBadge); ?>">
                <i class="ti ti-template" aria-hidden="true"></i><?php echo e($editorTypeBadge); ?>
            </span>
            <?php endif; ?>
            <?php if ($areaEditorLanguage !== ''): ?>
            <?php
            // 网页头/网页脚的语言切换：与模板库多语言面板同一判定，跳到各语言实际使用的设计
            $areaLanguageLinks = isset($templateRow) && is_array($templateRow)
                ? BloxAreaEditorLanguageLinks::build($templateRow, $areaEditorLanguage)
                : [];
            ?>
            <span data-testid="blox-area-language-context"
                  class="blox-header-area-language inline-flex shrink-0 items-center gap-1 rounded bg-cyan-400/10 px-1.5 py-0.5 text-[10px] font-medium text-cyan-200"
                  title="<?php echo e($areaEditorContextTitle); ?>">
                <i class="ti ti-language"></i><span class="<?= $areaLanguageLinks !== [] ? 'hidden min-[1920px]:inline' : '' ?>"><?php echo e($areaEditorContextLabel); ?></span>
            </span>
            <?php if ($areaLanguageLinks !== []): ?>
            <?php
                $languageItems = [];
                foreach ($areaLanguageLinks as $areaLanguageLink) {
                    $areaLanguageHref = $areaLanguageLink['url'];
                    if (str_starts_with($areaLanguageHref, '/admin/blox_editor.php') && ($editorBackTo ?? '') === 'home') {
                        $areaLanguageHref .= '&back=home';
                    }
                    $areaLanguageHref = BloxAreaEditorTarget::withReturnTo($areaLanguageHref, (string) ($editorReturnTo ?? ''));
                    $languageItems[] = array_merge($areaLanguageLink, [
                        'url' => $areaLanguageHref,
                        'testid' => 'blox-area-language-' . $areaLanguageLink['code'],
                        'note' => $areaLanguageLink['current'] ? __('lse_current') : $areaLanguageLink['title'],
                    ]);
                }
                $languageTestId = 'blox-area-language-switch';
                require __DIR__ . '/language-switch.php';
            ?>
            <?php endif; ?>
            <?php endif; ?>
            <?php if ($redirectedFromPage !== null): ?>
            <span data-testid="blox-redirect-source"
                  class="hidden lg:inline-flex items-center gap-1 text-[10px] font-medium bg-blue-500/15 text-blue-200 px-1.5 py-0.5 rounded shrink-0"
                  title="<?php echo e(__('blox_redirected_from_parent_tip', ['parent' => $redirectedFromPage['name'], 'target' => $page['name']])); ?>">
                <i class="ti ti-corner-down-right"></i><?php echo e(__('blox_redirected_from_parent', ['parent' => $redirectedFromPage['name']])); ?>
            </span>
            <?php endif; ?>
            <?php
            // 首页各语言共用一份文档：切换语言 = 以该语言重新打开编辑器（画布、字段与保存都跟随）
            $homeLanguages = $isHomeBlox && function_exists('enabledLanguages') ? enabledLanguages() : [];
            ?>
            <?php if (count($homeLanguages) > 1): ?>
            <?php
                $languageItems = [];
                foreach ($homeLanguages as $homeLangCode => $homeLangLabel) {
                    $homeLangCurrent = $homeLangCode === $homeEditorLanguage;
                    $languageItems[] = ['current' => $homeLangCurrent, 'label' => (string) $homeLangLabel,
                        'short' => LanguageRegistry::shortLabel((string) $homeLangCode),
                        'url' => '/admin/blox_editor.php?home=1' . ($homeLangCode !== (string) config('site_lang', 'zh-CN') ? '&lang=' . rawurlencode((string) $homeLangCode) : ''),
                        'testid' => 'blox-home-language-' . $homeLangCode, 'title' => (string) $homeLangLabel,
                        'note' => $homeLangCurrent ? __('lse_current') : ''];
                }
                $languageTestId = 'blox-home-language-switch';
                require __DIR__ . '/language-switch.php';
            ?>
            <?php endif; ?>
            <?php if ($pageLanguageVersions !== []): ?>
            <?php
                $languageItems = [];
                foreach ($pageLanguageVersions as $languageVersion) {
                    $note = $languageVersion['id'] > 0
                        ? ($languageVersion['has_blox'] ? '' : __('blox_language_no_blox'))
                        : __('lse_create_version');
                    $languageItems[] = array_merge($languageVersion, [
                        'url' => $languageVersion['id'] > 0
                            ? BloxAreaEditorTarget::withReturnTo('/admin/blox_editor.php?id=' . (int) $languageVersion['id'], (string) ($editorReturnTo ?? ''))
                            : '/admin/page_edit.php?id=' . (int) $page['id'],
                        'testid' => 'blox-language-' . $languageVersion['code'],
                        'title' => $languageVersion['label'] . ($note !== '' ? ' · ' . $note : ''),
                        'note' => $languageVersion['current'] ? __('lse_current') : $note,
                    ]);
                }
                $languageTestId = 'blox-language-switch';
                require __DIR__ . '/language-switch.php';
            ?>
            <?php endif; ?>
            <?php if ($isHomeBlox): ?>
            <?php // 只在构建器首页尚未发布时提示——已发布后访客看到的就是本页，再挂着会让新手以为出了问题 ?>
            <span x-show="!homePublished" x-cloak data-testid="blox-legacy-home-badge" class="blox-header-legacy text-[10px] font-medium bg-amber-500/15 text-amber-300 px-1.5 py-0.5 rounded shrink-0"><?= __('blox_legacy_home_online') ?></span>
            <?php endif; ?>
            <?php if ($templateId && $templateType === 'header' && !$customHeaderEnabled): ?>
            <a href="/admin/blox_templates.php?type=header"
               @click="requestEditorNavigation($event)"
               data-testid="blox-header-disabled-status"
               title="<?= e(__('blox_custom_header_disabled_hint')) ?>"
               class="text-[10px] font-medium bg-amber-500/15 text-amber-300 px-1.5 py-0.5 rounded shrink-0 hover:bg-amber-500/25">
                <i class="ti ti-player-pause mr-0.5"></i><?= e(__('blox_custom_header_disabled_badge')) ?>
            </a>
            <?php endif; ?>
        </div>

        <?php /* 设备切换 */ ?>
        <div class="flex items-center gap-1 bg-gray-800 rounded-lg p-1">
            <template x-for="d in devices" :key="d.key">
                <button type="button" @click="previewDevice = d.key" :title="responsiveDeviceTitle(d.key)" :aria-label="responsiveDeviceTitle(d.key)"
                        :data-testid="'blox-device-' + d.key"
                        :data-responsive-state="selectedResponsiveOverrideCount(d.key) > 0 ? 'override' : 'inherit'"
                        :data-responsive-overrides="selectedResponsiveOverrideCount(d.key)"
                        class="relative w-8 h-7 rounded-md inline-flex items-center justify-center transition"
                        :class="previewDevice === d.key ? 'bg-blue-600 text-white' : 'text-gray-400 hover:text-white'">
                    <i class="ti text-base" :class="d.icon"></i>
                    <span x-show="selectedResponsiveOverrideCount(d.key) > 0"
                          class="absolute top-0.5 right-0.5 w-1.5 h-1.5 rounded-full bg-amber-400 ring-1 ring-gray-800"></span>
                </button>
            </template>
            <div class="hidden lg:flex items-center gap-1 pl-1 border-l border-gray-700 ml-0.5" data-testid="blox-preview-width">
                <input type="number" min="320" max="2560" step="10" inputmode="numeric"
                       :value="previewCustomWidth > 0 ? previewCustomWidth : ''"
                       :placeholder="previewEffectiveWidth()"
                       @change="setPreviewCustomWidth($event.target.value); $event.target.value = previewCustomWidth > 0 ? previewCustomWidth : ''"
                       @keydown.enter.prevent="setPreviewCustomWidth($event.target.value); $event.target.blur()"
                       title="<?= e(__('blox_preview_width_hint')) ?>" aria-label="<?= e(__('blox_preview_width')) ?>"
                       data-testid="blox-preview-width-input"
                       class="w-16 h-7 rounded-md bg-gray-900 border border-gray-700 text-xs text-gray-200 text-center outline-none focus:border-blue-500 [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none">
                <span class="text-[10px] text-gray-500">px</span>
                <span class="hidden min-[1920px]:inline text-[10px] text-gray-400 whitespace-nowrap" data-testid="blox-preview-width-tier"
                      :title="<?= e($jt('blox_preview_width_tier_hint')) ?>"
                      x-text="responsiveDeviceRangeLabel(previewWidthDevice())"></span>
                <button type="button" x-show="previewCustomWidth > 0" x-cloak @click="clearPreviewCustomWidth()"
                        title="<?= e(__('blox_preview_width_auto')) ?>" aria-label="<?= e(__('blox_preview_width_auto')) ?>"
                        data-testid="blox-preview-width-clear"
                        class="w-6 h-6 rounded inline-flex items-center justify-center text-gray-400 hover:text-white hover:bg-gray-800">
                    <i class="ti ti-x text-xs"></i>
                </button>
            </div>
        </div>
        <?php /* 宽度与档位不一致时，同时亮出「编辑档位」与「预览宽度」，避免误以为改了档位 */ ?>
        <div x-show="previewCustomWidth > 0" x-cloak data-testid="blox-preview-width-chip"
             class="hidden lg:flex items-center gap-1 ml-2 px-2 h-6 rounded-full bg-gray-800 text-[10px] text-gray-300 shrink-0">
            <span><?= e(__('blox_preview_edit_tier')) ?><span x-text="responsiveDeviceTitle(previewDevice)"></span></span>
            <span class="text-gray-600">·</span>
            <span><?= e(__('blox_preview_width_label')) ?><span x-text="previewCustomWidth + 'px'"></span></span>
        </div>

        <div class="blox-header-actions flex items-center gap-2 shrink-0" data-testid="blox-desktop-actions">
            <span class="text-xs max-w-28 truncate" :class="dirty || saveOutcome === 'failed' || conflictOpen ? 'text-amber-300' : 'text-gray-300'"
                  role="status" aria-live="polite" :title="saveStatusText()" x-text="saveStatusText()" :data-state="saveStatusState()" data-testid="blox-dirty"></span>
            <button type="button" x-show="saveStatusState() === 'failed' && failedAction !== 'publish'" x-cloak
                    @click="save()" data-testid="blox-save-retry"
                    class="text-xs text-amber-300 underline decoration-dotted underline-offset-2 hover:text-white shrink-0">
                <?= __('blox_save_retry') ?>
            </button>
            <button type="button" x-show="saveStatusState() === 'failed' && failedAction === 'save' && saveFailure !== ''" x-cloak
                    @click="copySaveFailure()" :title="saveFailure" data-testid="blox-save-diagnostics"
                    class="text-xs text-amber-300 underline decoration-dotted underline-offset-2 hover:text-white shrink-0">
                <?= e(__('health_info_copy')) ?>
            </button>
            <span x-show="recoveryStateMessage() !== ''" x-cloak class="text-amber-300" role="status"
                  :title="recoveryStateMessage()" :data-state="recoveryState" data-testid="blox-recovery-state">
                <i class="ti ti-alert-triangle text-sm" aria-hidden="true"></i>
                <span class="sr-only" x-text="recoveryStateMessage()"></span>
            </span>
            <div class="flex items-center gap-0.5 border-r border-gray-700 pr-2 mr-0.5">
                <button type="button" @click="undo()" :disabled="!canUndo()" data-testid="blox-undo"
                        title="<?php echo e(__('blox_undo_shortcut')); ?>" aria-label="<?php echo e(__('blox_undo')); ?>"
                        class="w-8 h-8 rounded inline-flex items-center justify-center text-gray-300 hover:text-white hover:bg-gray-800 disabled:opacity-30 disabled:cursor-not-allowed disabled:hover:bg-transparent transition">
                    <i class="ti ti-arrow-back-up text-base"></i>
                </button>
                <button type="button" @click="redo()" :disabled="!canRedo()" data-testid="blox-redo"
                        title="<?php echo e(__('blox_redo_shortcut')); ?>" aria-label="<?php echo e(__('blox_redo')); ?>"
                        class="w-8 h-8 rounded inline-flex items-center justify-center text-gray-300 hover:text-white hover:bg-gray-800 disabled:opacity-30 disabled:cursor-not-allowed disabled:hover:bg-transparent transition">
                    <i class="ti ti-arrow-forward-up text-base"></i>
                </button>
            </div>
<?php if (!$isHomeBlox && !$templateId): ?>
            <button type="button" @click="openRevisions()" data-testid="blox-revisions-open"
                    class="text-gray-300 hover:text-white text-sm inline-flex items-center gap-1 px-2 py-1.5" title="<?= e(__('revision_history')) ?>">
                <i class="ti ti-history text-base"></i>
            </button>
<?php endif; ?>
<?php if ($isHomeBlox): ?>
            <span x-show="homePublished" x-cloak class="text-[10px] text-emerald-300 inline-flex items-center gap-1">
                <i class="ti ti-world-check"></i><?php echo e(__('blox_published')); ?>
            </span>
            <span x-show="!homePublished" x-cloak class="text-[10px] text-amber-300 inline-flex items-center gap-1" title="<?php echo e(__('blox_legacy_active')); ?>">
                <i class="ti ti-history-toggle"></i><span class="hidden min-[1920px]:inline"><?php echo e(__('blox_legacy_active')); ?></span>
            </span>
            <button type="button" @click="rollbackHome()" :disabled="homeActionBusy || !homePublished" data-testid="blox-rollback"
                    class="text-amber-300 hover:text-white disabled:opacity-30 text-xs inline-flex items-center gap-1 px-2 py-1.5"
                    title="<?php echo e(__('blox_rollback')); ?>" aria-label="<?php echo e(__('blox_rollback')); ?>">
                <i class="ti ti-restore"></i><span class="hidden min-[1920px]:inline"><?php echo e(__('blox_rollback')); ?></span>
            </button>
<?php elseif ($templateId): ?>
<?php if ($templateId && $templateType === 'header'): ?>
            <?php // 默认收起：进入页头编辑不应自动弹出设置层盖住画布，由用户点「网页头设置」展开。 ?>
            <details class="relative" data-testid="blox-sticky-settings">
                <summary class="list-none rounded bg-cyan-500/15 text-cyan-100 hover:bg-cyan-500/25 hover:text-white text-xs inline-flex items-center gap-1.5 px-2.5 py-1.5 cursor-pointer font-normal">
                    <i class="ti ti-layout-navbar"></i><?php echo e(__('blox_header_settings')); ?>
                </summary>
                <div class="absolute right-0 top-full z-50 mt-2 w-96 max-w-[calc(100vw-1rem)] border border-gray-700 bg-gray-900 p-3 shadow-2xl">
                    <label class="flex items-start gap-3 border border-gray-700 bg-gray-800 px-3 py-2.5 cursor-pointer"
                           title="<?php echo e(__('blox_sticky_header_hint')); ?>" data-testid="blox-sticky-toggle">
                        <input type="checkbox" x-model="docSettings.sticky" @change="markDocumentSettingsChanged(); refreshPreview()"
                               class="mt-0.5 rounded border-gray-600 bg-gray-800 text-blue-500 focus:ring-blue-500 focus:ring-offset-gray-900">
                        <span class="min-w-0">
                            <span class="block text-xs font-medium text-white"><?php echo e(__('blox_sticky_header')); ?></span>
                            <span class="mt-0.5 block text-[10px] leading-relaxed text-gray-400"><?php echo e(__('blox_sticky_header_hint')); ?></span>
                        </span>
                    </label>
                    <div x-show="docSettings.sticky" class="mt-3" data-testid="blox-sticky-options">
                        <label class="mb-3 flex items-start gap-2 text-xs text-gray-200">
                            <input type="checkbox" x-model="docSettings.sticky_compact"
                                   @change="markDocumentSettingsChanged(); refreshPreview()"
                                   data-testid="blox-sticky-compact"
                                   class="mt-0.5 rounded border-gray-600 bg-gray-800 text-blue-500">
                            <span>
                                <span class="block font-medium"><?php echo e(__('blox_sticky_compact')); ?></span>
                                <span class="mt-0.5 block text-[10px] leading-relaxed text-gray-400"><?php echo e(__('blox_sticky_compact_hint')); ?></span>
                            </span>
                        </label>
                        <label class="block text-xs text-gray-400 mb-1.5"><?php echo e(__('blox_sticky_behavior')); ?></label>
                        <select x-model="docSettings.sticky_behavior"
                                @change="markDocumentSettingsChanged(); refreshPreview()"
                                data-testid="blox-sticky-behavior"
                                class="w-full border border-gray-600 bg-gray-800 px-2 py-1.5 text-xs text-white">
                            <option value="always"><?php echo e(__('blox_sticky_always')); ?></option>
                            <option value="scroll-up"><?php echo e(__('blox_sticky_scroll_up')); ?></option>
                        </select>
                        <p class="mt-1 text-[10px] leading-relaxed text-gray-500"><?php echo e(__('blox_sticky_behavior_hint')); ?></p>
                        <div class="mt-3 text-xs text-gray-400 mb-1.5"><?php echo e(__('blox_sticky_devices')); ?></div>
                        <div class="grid grid-cols-3 gap-1.5">
                            <label class="flex min-w-0 items-center gap-1.5 whitespace-nowrap border border-gray-700 bg-gray-800 px-2 py-2 text-xs text-gray-200">
                                <input type="checkbox" :checked="stickyDeviceEnabled('desktop')"
                                       @change="toggleStickyDevice('desktop', $event.target.checked)"
                                       data-testid="blox-sticky-device-desktop"
                                       class="rounded border-gray-600 bg-gray-800 text-blue-500">
                                <span><?php echo e(__('blox_device_desktop')); ?></span>
                            </label>
                            <label class="flex min-w-0 items-center gap-1.5 whitespace-nowrap border border-gray-700 bg-gray-800 px-2 py-2 text-xs text-gray-200">
                                <input type="checkbox" :checked="stickyDeviceEnabled('tablet')"
                                       @change="toggleStickyDevice('tablet', $event.target.checked)"
                                       data-testid="blox-sticky-device-tablet"
                                       class="rounded border-gray-600 bg-gray-800 text-blue-500">
                                <span><?php echo e(__('blox_device_tablet')); ?></span>
                            </label>
                            <label class="flex min-w-0 items-center gap-1.5 whitespace-nowrap border border-gray-700 bg-gray-800 px-2 py-2 text-xs text-gray-200">
                                <input type="checkbox" :checked="stickyDeviceEnabled('mobile')"
                                       @change="toggleStickyDevice('mobile', $event.target.checked)"
                                       data-testid="blox-sticky-device-mobile"
                                       class="rounded border-gray-600 bg-gray-800 text-blue-500">
                                <span><?php echo e(__('blox_device_mobile')); ?></span>
                            </label>
                        </div>
                    </div>
                </div>
            </details>
            <details class="relative" data-testid="blox-header-state-settings">
                <summary class="list-none text-cyan-300 hover:text-white text-xs inline-flex items-center gap-1 px-2 py-1.5 cursor-pointer"
                         title="<?php echo e(__('blox_header_states')); ?>" aria-label="<?php echo e(__('blox_header_states')); ?>">
                    <i class="ti ti-layers-difference"></i><span class="hidden min-[1920px]:inline"><?php echo e(__('blox_header_states')); ?></span>
                </summary>
                <div class="absolute right-0 top-full z-50 mt-2 w-80 border border-gray-700 bg-gray-900 p-3 shadow-2xl">
                    <div class="grid grid-cols-3 gap-1 rounded border border-gray-700 bg-gray-800 p-1">
                        <button type="button" @click="setHeaderPreviewState('normal')"
                                data-testid="blox-header-state-normal"
                                :class="headerPreviewState === 'normal' ? 'bg-blue-600 text-white' : 'text-gray-400 hover:text-white'"
                                class="h-8 text-xs inline-flex items-center justify-center gap-1">
                            <i class="ti ti-layout-navbar"></i><?php echo e(__('blox_header_state_normal')); ?>
                        </button>
                        <button type="button" @click="setHeaderPreviewState('overlay')"
                                data-testid="blox-header-state-overlay"
                                :class="headerPreviewState === 'overlay' ? 'bg-blue-600 text-white' : 'text-gray-400 hover:text-white'"
                                class="h-8 text-xs inline-flex items-center justify-center gap-1">
                            <i class="ti ti-layers-intersect"></i><?php echo e(__('blox_header_state_overlay')); ?>
                        </button>
                        <button type="button" @click="setHeaderPreviewState('stuck')"
                                data-testid="blox-header-state-stuck"
                                :class="headerPreviewState === 'stuck' ? 'bg-blue-600 text-white' : 'text-gray-400 hover:text-white'"
                                class="h-8 text-xs inline-flex items-center justify-center gap-1">
                            <i class="ti ti-pin"></i><?php echo e(__('blox_header_state_stuck')); ?>
                        </button>
                    </div>
                    <label class="mt-3 flex items-center gap-2 text-xs text-gray-300">
                        <input type="checkbox" x-model="docSettings.header_overlay_enabled"
                               data-testid="blox-header-overlay-enabled"
                               @change="markDocumentSettingsChanged(); refreshPreview()"
                               class="rounded border-gray-600 bg-gray-800 text-blue-500">
                        <?php echo e(__('blox_header_overlay_enabled')); ?>
                    </label>
                    <div class="mt-3 grid grid-cols-[5rem_1fr] items-center gap-x-2 gap-y-2 text-xs">
                        <label class="text-gray-400"><?php echo e(__('blox_header_state_background')); ?></label>
                        <input type="text" x-model="docSettings.header_states[headerPreviewState].background"
                               data-testid="blox-header-state-background"
                               @change="markDocumentSettingsChanged(); refreshPreview()"
                               placeholder="transparent / #ffffff"
                               class="border border-gray-600 bg-gray-800 px-2 py-1.5 font-mono text-white">
                        <label class="text-gray-400"><?php echo e(__('blox_header_state_opacity')); ?></label>
                        <div class="flex items-center gap-2">
                            <input type="range" min="0" max="100" step="1"
                                   :value="headerStateOpacity()"
                                   @input.debounce.120ms="setHeaderStateOpacity($event.target.value)"
                                   data-testid="blox-header-state-opacity"
                                   class="min-w-0 flex-1 accent-blue-500">
                            <span class="w-10 text-right font-mono text-[10px] text-gray-300" x-text="headerStateOpacity() + '%'"></span>
                        </div>
                        <label class="text-gray-400"><?php echo e(__('blox_header_state_text')); ?></label>
                        <input type="text" x-model="docSettings.header_states[headerPreviewState].text"
                               data-testid="blox-header-state-text"
                               @change="markDocumentSettingsChanged(); refreshPreview()"
                               placeholder="#111827"
                               class="border border-gray-600 bg-gray-800 px-2 py-1.5 font-mono text-white">
                        <label class="text-gray-400"><?php echo e(__('blox_header_state_border')); ?></label>
                        <input type="text" x-model="docSettings.header_states[headerPreviewState].border"
                               data-testid="blox-header-state-border"
                               @change="markDocumentSettingsChanged(); refreshPreview()"
                               placeholder="transparent"
                               class="border border-gray-600 bg-gray-800 px-2 py-1.5 font-mono text-white">
                        <label class="text-gray-400"><?php echo e(__('blox_header_state_shadow')); ?></label>
                        <select x-model="docSettings.header_states[headerPreviewState].shadow"
                                data-testid="blox-header-state-shadow"
                                @change="markDocumentSettingsChanged(); refreshPreview()"
                                class="border border-gray-600 bg-gray-800 px-2 py-1.5 text-white">
                            <option value="none"><?php echo e(__('blox_spacing_none')); ?></option>
                            <option value="sm"><?php echo e(__('blox_spacing_sm')); ?></option>
                            <option value="md"><?php echo e(__('blox_spacing_md')); ?></option>
                            <option value="lg"><?php echo e(__('blox_spacing_lg')); ?></option>
                        </select>
                    </div>
                    <p class="mt-2 text-[10px] leading-relaxed text-gray-500"><?php echo e(__('blox_header_state_opacity_hint')); ?></p>
                    <p class="mt-1 text-[10px] leading-relaxed text-gray-500"><?php echo e(__('blox_header_states_hint')); ?></p>
                </div>
            </details>
<?php endif; ?>
<?php if ($templateId && $templateType === 'component'): ?>
            <?php // v2.1 组件母版：属性定义（实例能改的就是这些）。字段在左侧控件标签旁的组件图标导出 ?>
            <details class="relative" data-testid="blox-component-props">
                <summary class="list-none text-violet-300 hover:text-white text-xs inline-flex items-center gap-1 px-2 py-1.5 cursor-pointer">
                    <i class="ti ti-components"></i><?php echo e(__('blox_component_props')); ?>
                    <span class="rounded bg-violet-500/30 px-1 text-[10px]" x-text="masterProps().length"></span>
                </summary>
                <div class="absolute right-0 top-full z-50 mt-2 w-96 border border-gray-700 bg-gray-900 p-3 shadow-2xl text-xs">
                    <p class="mb-2 text-[10px] leading-relaxed text-gray-400"><?php echo e(__('blox_component_props_hint')); ?></p>
                    <template x-if="masterProps().length === 0">
                        <p class="py-3 text-center text-gray-500"><?php echo e(__('blox_component_props_empty')); ?></p>
                    </template>
                    <div class="space-y-2">
                        <template x-for="(prop, index) in masterProps()" :key="index + ':' + prop.key">
                            <div class="grid grid-cols-[1fr_1fr_auto] items-center gap-1.5" :data-testid="'blox-master-prop-' + prop.key">
                                <input type="text" :value="prop.label" @change="renameMasterProp(prop, 'label', $event.target.value)"
                                       aria-label="<?php echo e(__('blox_component_prop_label')); ?>"
                                       class="border border-gray-600 bg-gray-800 px-2 py-1 text-white">
                                <input type="text" :value="prop.key" @change="renameMasterProp(prop, 'key', $event.target.value)"
                                       :readonly="masterPropKeyLocked(prop)" :title="masterPropKeyLocked(prop) ? componentText.keyLocked : ''"
                                       :data-locked="masterPropKeyLocked(prop) ? '1' : '0'"
                                       :data-testid="'blox-master-prop-key-' + prop.key"
                                       aria-label="<?php echo e(__('blox_component_prop_key')); ?>"
                                       class="border border-gray-600 bg-gray-800 px-2 py-1 font-mono text-gray-300"
                                       :class="masterPropKeyLocked(prop) ? 'cursor-not-allowed opacity-60' : ''">
                                <div class="flex items-center gap-0.5 text-gray-400">
                                    <span class="w-14 truncate text-[10px]" x-text="prop.type"></span>
                                    <button type="button" @click="moveMasterProp(index, -1)" class="hover:text-white" aria-label="<?php echo e(__('blox_ctx_move_up')); ?>"><i class="ti ti-arrow-up"></i></button>
                                    <button type="button" @click="moveMasterProp(index, 1)" class="hover:text-white" aria-label="<?php echo e(__('blox_ctx_move_down')); ?>"><i class="ti ti-arrow-down"></i></button>
                                    <button type="button" @click="removeMasterProp(index)" class="hover:text-red-400" aria-label="<?php echo e(__('admin_delete')); ?>"><i class="ti ti-trash"></i></button>
                                </div>
                                <?php // 多语言：文案类属性可按语言给默认值（结构只有一份） ?>
                                <template x-if="masterPropLocalizable(prop) && Object.keys(componentLanguages).length">
                                    <div class="col-span-3 space-y-1 pl-2 border-l border-gray-700">
                                        <label class="inline-flex items-center gap-1.5 text-[10px] text-gray-400">
                                            <input type="checkbox" :checked="!!prop.localizable" @change="toggleMasterPropLanguages(prop)"
                                                   :data-testid="'blox-master-prop-i18n-' + prop.key">
                                            <span x-text="componentText.byLanguage"></span>
                                        </label>
                                        <template x-if="prop.localizable">
                                            <div class="space-y-1">
                                                <template x-for="(label, lang) in componentLanguages" :key="lang">
                                                    <label class="flex items-center gap-1.5">
                                                        <span class="w-14 shrink-0 truncate text-[10px] text-gray-400" x-text="label"></span>
                                                        <input type="text" :value="(prop.default_i18n || {})[lang] || ''"
                                                               :placeholder="componentText.langValue"
                                                               @change="setMasterPropLanguageDefault(prop, lang, $event.target.value)"
                                                               class="min-w-0 flex-1 border border-gray-600 bg-gray-800 px-2 py-0.5 text-white">
                                                    </label>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                    <?php // 变体（2.1.0）：具名的一组属性值，实例选了变体后仍可逐项改 ?>
                    <div class="mt-3 border-t border-gray-700 pt-3" data-testid="blox-master-variants">
                        <div class="mb-1 flex items-center justify-between">
                            <span class="font-semibold text-gray-200"><?php echo e(__('blox_component_variants')); ?></span>
                            <button type="button" @click="addMasterVariant()" x-show="masterProps().length" data-testid="blox-master-variant-add"
                                    class="text-violet-300 hover:text-white inline-flex items-center gap-0.5"><i class="ti ti-plus"></i><?php echo e(__('blox_component_variant_add')); ?></button>
                        </div>
                        <p class="mb-2 text-[10px] leading-relaxed text-gray-400"><?php echo e(__('blox_component_variant_hint')); ?></p>
                        <div class="space-y-2">
                            <template x-for="(variant, vIndex) in masterVariants()" :key="vIndex + ':' + variant.key">
                                <div class="border border-gray-700 p-2" :data-testid="'blox-master-variant-' + variant.key">
                                    <div class="mb-1.5 flex items-center gap-1.5">
                                        <input type="text" :value="variant.label" @change="renameMasterVariant(variant, $event.target.value)"
                                               aria-label="<?php echo e(__('blox_component_variant_label')); ?>"
                                               class="min-w-0 flex-1 border border-gray-600 bg-gray-800 px-2 py-1 text-white">
                                        <span class="font-mono text-[10px] text-gray-500" x-text="variant.key"></span>
                                        <button type="button" @click="removeMasterVariant(vIndex)" class="text-gray-400 hover:text-red-400" aria-label="<?php echo e(__('admin_delete')); ?>"><i class="ti ti-trash"></i></button>
                                    </div>
                                    <template x-for="prop in masterProps()" :key="variant.key + ':' + prop.key">
                                        <label class="flex items-center gap-1.5 py-0.5">
                                            <span class="w-24 shrink-0 truncate text-[10px] text-gray-400" x-text="prop.label"></span>
                                            <?php // 2.1.1：开关与下拉属性用下拉框——「默认」= 用母版默认值，开关选「否」就是关，不再要手填 0/1 ?>
                                            <template x-if="masterVariantChoices(prop)">
                                                <select :data-testid="'blox-master-variant-value-' + variant.key + '-' + prop.key"
                                                        @change="setMasterVariantValue(variant, prop, $event.target.value)"
                                                        class="min-w-0 flex-1 border border-gray-600 bg-gray-800 px-2 py-0.5 text-white">
                                                    <option value="" :selected="!masterVariantHas(variant, prop)"><?php echo e(__('blox_component_variant_default')); ?></option>
                                                    <template x-for="choice in masterVariantChoices(prop)" :key="choice.value">
                                                        <option :value="choice.value" x-text="choice.label"
                                                                :selected="masterVariantHas(variant, prop) && String(variant.values[prop.key]) === choice.value"></option>
                                                    </template>
                                                </select>
                                            </template>
                                            <template x-if="!masterVariantChoices(prop)">
                                                <input type="text" :value="(variant.values || {})[prop.key] || ''" :placeholder="String(prop.default || '')"
                                                       :data-testid="'blox-master-variant-value-' + variant.key + '-' + prop.key"
                                                       @change="setMasterVariantValue(variant, prop, $event.target.value)"
                                                       class="min-w-0 flex-1 border border-gray-600 bg-gray-800 px-2 py-0.5 text-white">
                                            </template>
                                        </label>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
            </details>
<?php endif; ?>
<?php if ($templateId && $templateType === 'popup'): ?>
            <details class="relative" data-testid="blox-popup-settings">
                <summary class="list-none text-fuchsia-300 hover:text-white text-xs inline-flex items-center gap-1 px-2 py-1.5 cursor-pointer">
                    <i class="ti ti-adjustments"></i><?php echo e(__('blox_popup_settings')); ?>
                </summary>
                <div class="absolute right-0 top-full z-50 mt-2 w-80 border border-gray-700 bg-gray-900 p-3 shadow-2xl">
                    <div class="grid grid-cols-2 gap-3 text-xs">
                        <label class="space-y-1"><span class="text-gray-400"><?php echo e(__('blox_popup_trigger')); ?></span>
                            <select x-model="docSettings.trigger" @change="markDocumentSettingsChanged()" class="w-full border border-gray-600 bg-gray-800 px-2 py-1.5 text-white">
                                <option value="delay"><?php echo e(__('blox_popup_trigger_delay')); ?></option>
                                <option value="exit"><?php echo e(__('blox_popup_trigger_exit')); ?></option>
                                <option value="click"><?php echo e(__('blox_popup_trigger_click')); ?></option>
                                <option value="scroll"><?php echo e(__('blox_popup_trigger_scroll')); ?></option>
                            </select>
                        </label>
                        <label x-show="docSettings.trigger === 'delay'" class="space-y-1"><span class="text-gray-400"><?php echo e(__('blox_popup_delay_seconds')); ?></span>
                            <input type="number" min="0" max="60" x-model.number="docSettings.delay" @change="markDocumentSettingsChanged()" class="w-full border border-gray-600 bg-gray-800 px-2 py-1.5 text-white">
                        </label>
                        <label x-show="docSettings.trigger === 'scroll'" class="space-y-1"><span class="text-gray-400"><?php echo e(__('blox_popup_scroll_depth')); ?></span>
                            <input type="number" min="10" max="100" step="5" x-model.number="docSettings.scroll_depth" @change="markDocumentSettingsChanged()" class="w-full border border-gray-600 bg-gray-800 px-2 py-1.5 text-white">
                        </label>
                        <label x-show="docSettings.trigger === 'click'" class="col-span-2 space-y-1"><span class="text-gray-400"><?php echo e(__('blox_popup_selector')); ?></span>
                            <input type="text" x-model="docSettings.selector" @change="markDocumentSettingsChanged()" placeholder="#offer-button" class="w-full border border-gray-600 bg-gray-800 px-2 py-1.5 font-mono text-white">
                        </label>
                        <label class="space-y-1"><span class="text-gray-400"><?php echo e(__('blox_popup_frequency')); ?></span>
                            <select x-model="docSettings.frequency" @change="markDocumentSettingsChanged()" class="w-full border border-gray-600 bg-gray-800 px-2 py-1.5 text-white">
                                <option value="every"><?php echo e(__('blox_popup_frequency_every')); ?></option>
                                <option value="session"><?php echo e(__('blox_popup_frequency_session')); ?></option>
                                <option value="hours"><?php echo e(__('blox_popup_frequency_hours')); ?></option>
                            </select>
                        </label>
                        <label x-show="docSettings.frequency === 'hours'" class="space-y-1"><span class="text-gray-400"><?php echo e(__('blox_popup_hours')); ?></span>
                            <input type="number" min="1" max="720" x-model.number="docSettings.hours" @change="markDocumentSettingsChanged()" class="w-full border border-gray-600 bg-gray-800 px-2 py-1.5 text-white">
                        </label>
                        <label class="space-y-1"><span class="text-gray-400"><?php echo e(__('blox_popup_device')); ?></span>
                            <select x-model="docSettings.device" @change="markDocumentSettingsChanged()" class="w-full border border-gray-600 bg-gray-800 px-2 py-1.5 text-white">
                                <option value="all"><?php echo e(__('blox_popup_device_all')); ?></option>
                                <option value="desktop"><?php echo e(__('blox_popup_device_desktop')); ?></option>
                                <option value="mobile"><?php echo e(__('blox_popup_device_mobile')); ?></option>
                            </select>
                        </label>
                        <label class="space-y-1"><span class="text-gray-400"><?php echo e(__('blox_popup_width')); ?></span>
                            <select x-model="docSettings.width" @change="markDocumentSettingsChanged()" class="w-full border border-gray-600 bg-gray-800 px-2 py-1.5 text-white">
                                <option value="sm">S</option><option value="md">M</option><option value="lg">L</option><option value="xl">XL</option>
                            </select>
                        </label>
                        <label class="col-span-2 inline-flex items-center gap-2 text-gray-300"><input type="checkbox" x-model="docSettings.overlay_close" @change="markDocumentSettingsChanged()"><?php echo e(__('blox_popup_overlay_close')); ?></label>
                        <label class="col-span-2 inline-flex items-center gap-2 text-gray-300"><input type="checkbox" x-model="docSettings.show_close" @change="markDocumentSettingsChanged()"><?php echo e(__('blox_popup_show_close')); ?></label>
                    </div>
                </div>
            </details>
<?php endif; ?>
            <span x-show="ctxHit !== null && ctxHit !== <?php echo (int) $templateId; ?>" x-cloak
                  data-testid="blox-ctx-warn"
                  class="text-[10px] text-amber-300 inline-flex items-center gap-1 max-w-[14rem]"
                  :title="ctxHit === 0 ? <?= e($jt('blox_ctx_hit_none')) ?> : <?= e($jt('blox_ctx_hit_other')) ?>.replace(':id', ctxHit)">
                <i class="ti ti-eye-off"></i>
                <span class="hidden min-[1920px]:inline" x-text="ctxHit === 0 ? <?= e($jt('blox_ctx_hit_none')) ?> : <?= e($jt('blox_ctx_hit_other')) ?>.replace(':id', ctxHit)"></span>
            </span>
<?php endif; ?>
            <button type="button" x-show="draftSummary().changed" x-cloak @click="openDraftSummary()"
                    data-testid="blox-draft-summary-open"
                    class="h-8 max-w-52 rounded border border-amber-400/30 bg-amber-400/10 px-2.5 text-xs font-medium text-amber-200 inline-flex items-center gap-1.5 hover:border-amber-300/60 hover:bg-amber-400/15 hover:text-white transition-colors"
                    :title="draftSummaryText.title" :aria-label="draftSummaryCountText()">
                <i class="ti ti-list-details shrink-0 text-sm"></i>
                <span class="truncate" x-text="draftSummaryCountText()"></span>
            </button>
            <span class="text-xs text-gray-400" x-show="previewLoading"><?= __('blox_refreshing') ?></span>
            <?php $previewRetryId = 'blox-preview-retry'; require __DIR__ . '/preview-retry.php'; ?>
            <div class="inline-flex items-center gap-0.5 border-r border-gray-700 pr-2 mr-0.5"
                 role="group" aria-label="<?php echo e(__('blox_add_content')); ?>">
                <button type="button" @click="openElementLibrary()" data-testid="blox-elements-open"
                        class="w-8 h-8 rounded inline-flex items-center justify-center text-gray-300 hover:text-white hover:bg-gray-800 transition"
                        title="<?php echo e(__('blox_open_elements')); ?>" aria-label="<?php echo e(__('blox_open_elements')); ?>">
                    <i class="ti ti-circle-plus text-lg"></i>
                </button>
                <?php // 添加布局（2.1.0）：与画布区块之间的「+」同一个选择器，等分或按比例新建一个区块 ?>
                <button type="button" @click.stop="openLayoutPicker($event)" data-testid="blox-layout-open" aria-haspopup="dialog"
                        class="w-8 h-8 rounded inline-flex items-center justify-center text-gray-300 hover:text-white hover:bg-gray-800 transition"
                        title="<?php echo e(__('blox_add_layout')); ?>" aria-label="<?php echo e(__('blox_add_layout')); ?>">
                    <i class="ti ti-layout-columns text-lg"></i>
                </button>
            </div>
<?php if (!$isHomeBlox && !$templateId && ($pageType ?? '') === 'page'): ?>
            <button type="button" @click="openPageFrame()" data-testid="blox-page-frame-open"
                    class="w-8 h-8 rounded inline-flex items-center justify-center text-gray-300 hover:text-white hover:bg-gray-800"
                    title="<?= e(__('blox_page_frame')) ?>" aria-label="<?= e(__('blox_page_frame')) ?>">
                <i class="ti ti-layout text-lg"></i>
            </button>
<?php endif; ?>
<?php if (!BloxAreaDocument::isArea($templateType) && $templateType !== 'popup'): ?>
            <?php // 页面自定义 CSS：随页面保存；无「全站设计」权限时只读 ?>
            <button type="button" @click="openPageCode()" data-testid="blox-page-code-open"
                    class="relative text-gray-300 hover:text-sky-300 text-sm inline-flex items-center gap-1 px-2 py-1.5 transition-colors"
                    title="<?php echo e(__('blox_page_code')); ?>" aria-label="<?php echo e(__('blox_page_code')); ?>">
                <i class="ti ti-code text-base"></i><span class="hidden min-[1920px]:inline text-xs"><?php echo e(__('blox_page_code')); ?></span>
                <span x-show="docSettings && docSettings.custom_css" class="absolute right-1 top-1 h-1.5 w-1.5 rounded-full bg-sky-400" aria-hidden="true"></span>
            </button>
<?php endif; ?>
<?php if ($canManageBloxDesign): ?>
            <button type="button" @click="openDesignSystem()" data-testid="blox-design-open"
                    class="text-gray-300 hover:text-emerald-300 text-sm inline-flex items-center gap-1 px-2 py-1.5 transition-colors"
                    title="<?php echo e(__('blox_design_system')); ?>" aria-label="<?php echo e(__('blox_design_system')); ?>">
                <i class="ti ti-palette text-base"></i><span class="hidden min-[1920px]:inline text-xs"><?php echo e(__('blox_design_system')); ?></span>
            </button>
<?php endif; ?>
<?php if ($canManageBloxDesign): ?>
            <button type="button" @click="clearSiteCache()" :disabled="cacheClearing"
                    data-testid="blox-clear-cache"
                    class="w-8 h-8 rounded inline-flex items-center justify-center text-gray-300 hover:text-white hover:bg-gray-800 disabled:opacity-40 disabled:cursor-wait transition"
                    title="<?php echo e(__('scache_clear_now')); ?>" aria-label="<?php echo e(__('scache_clear_now')); ?>">
                <i class="ti text-base" :class="cacheClearing ? 'ti-loader-2 animate-spin' : 'ti-database-off'"></i>
            </button>
<?php endif; ?>
            <?php
            // 前台预览目标按编辑对象定：首页 / 单页各指自身；页头/页尾模板指首页
            //（在真实页面上看头尾效果）；区块/弹窗等模板没有对应前台页——不显示。
            // 此前模板模式漏兜底，$page['slug'] 为空拼出坏链接「/.html?preview」。
            $frontPreviewUrl = null;
            if ($templateId) {
                if (in_array($templateType ?? '', ['header', 'footer'], true)) {
                    $frontPreviewUrl = $areaFrontPreviewUrl;
                }
            } elseif ($isHomeBlox) {
                // 动态网址模式下语言首页本身带查询串（/index.php?yk_route=home&lang=en），不能再拼「?preview」。
                $frontPreviewUrl = BloxAreaEditorTarget::withPreviewFlag($homeEditorLangQuery !== '' ? langUrl('/', $homeEditorLanguage) : '/');
            } else {
                $frontPreviewUrl = '/admin/draft_preview.php?type=channels&id=' . (int) $id;
            }
            ?>
            <button type="button" @click="toggleRightPanel()" data-testid="blox-toolbar-structure-toggle"
                    class="h-8 rounded text-gray-300 hover:text-white hover:bg-gray-800 inline-flex items-center gap-1 px-2"
                    :class="structurePanelExpanded() ? 'bg-gray-800 text-white' : ''"
                    :title="structurePanelExpanded() ? rightPanelText.collapse : rightPanelText.expand"
                    :aria-label="structurePanelExpanded() ? rightPanelText.collapse : rightPanelText.expand"
                    :aria-expanded="String(structurePanelExpanded())" aria-controls="blox-structure-panel">
                <i class="ti ti-list-tree text-base" aria-hidden="true"></i><span class="hidden min-[1920px]:inline text-xs"><?= e(__('blox_mobile_structure')) ?></span>
            </button>
            <button type="button" @click="restoreWorkspace()" data-testid="blox-workspace-restore"
                    class="w-8 h-8 rounded inline-flex items-center justify-center text-gray-300 hover:text-white hover:bg-gray-800 transition"
                    title="<?php echo e(__('blox_workspace_restore')); ?>" aria-label="<?php echo e(__('blox_workspace_restore')); ?>">
                <i class="ti ti-layout-sidebar-right-expand text-base" aria-hidden="true"></i>
            </button>
            <?php if ($frontPreviewUrl !== null): ?>
            <a href="<?php echo e($frontPreviewUrl); ?>" <?= !$isHomeBlox && !$templateId ? ':href="pageFrontPreviewUrl()"' : '' ?> target="_blank" rel="noopener"
               data-testid="blox-front-preview" title="<?php echo e(__('blox_front_preview')); ?>" aria-label="<?php echo e(__('blox_front_preview')); ?>"
               class="text-gray-300 hover:text-white text-sm inline-flex items-center gap-1 px-2 py-1.5">
                <i class="ti ti-eye text-base"></i><span class="hidden min-[1920px]:inline text-xs" <?php if (!$isHomeBlox && !$templateId): ?>x-text="pageIsPublishedCurrent() ? <?= e($jt('blox_page_view_published')) ?> : <?= e($jt('ab_preview_draft')) ?>"<?php endif; ?>><?php echo e(__('blox_front_preview')); ?></span>
            </a>
            <?php endif; ?>
            <div class="inline-flex items-center gap-1" data-testid="blox-save-publish-actions">
                <button type="button" @click="save()" :disabled="saving || homeActionBusy || pageActionBusy" data-testid="blox-save"
                        class="h-8 bg-blue-600 hover:bg-blue-500 disabled:opacity-50 text-white text-xs font-medium px-2 rounded inline-flex items-center justify-center gap-1 transition">
                    <i class="ti text-base" :class="saving ? 'ti-loader-2 animate-spin' : 'ti-device-floppy'"></i>
                    <span x-text="saving ? <?= e($jt('blox_saving')) ?> : '<?php echo ($isHomeBlox || !$templateId) ? __('blox_save_draft') : __('save'); ?>'"></span>
                </button>
<?php if ($isHomeBlox): ?>
                <button type="button" @click="publishHome()" :disabled="homeActionBusy || saving" data-testid="blox-publish"
                        class="h-8 bg-emerald-600 hover:bg-emerald-500 disabled:opacity-50 text-white text-xs font-medium px-3 rounded inline-flex items-center justify-center gap-1.5 transition"
                        title="<?php echo e(__('blox_publish_saves_current')); ?>">
                    <i class="ti ti-rocket text-base"></i><?php echo e(__('blox_publish')); ?>
                </button>
<?php elseif ($templateId): ?>
                <button type="button" @click="publishTemplate()" :disabled="templateActionBusy || saving" :aria-busy="templateActionBusy ? 'true' : 'false'" data-testid="blox-publish-template"
                        class="h-8 bg-emerald-600 hover:bg-emerald-500 disabled:opacity-50 text-white text-xs font-medium px-3 rounded inline-flex items-center justify-center gap-1.5 transition"
                        title="<?php echo e($replaceThemeAreaOnPublish !== '' ? __('blox_tpl_publish_and_use') : __('blox_tpl_publish_saves_current')); ?>">
                    <i class="ti text-base" :class="templateActionBusy ? 'ti-loader-2 animate-spin' : 'ti-rocket'"></i>
                    <span aria-live="polite" x-text="templateActionBusy ? <?= e($jt('blox_template_publishing')) ?> : <?= e($jt('blox_template_publish')) ?>"><?php echo e(__('blox_template_publish')); ?></span>
                </button>
<?php else: ?>
                <button type="button" @click="publishPage()" :disabled="pageActionBusy || saving || pageIsPublishedCurrent()" :aria-busy="pageActionBusy ? 'true' : 'false'" data-testid="blox-publish-page"
                        class="h-8 bg-emerald-600 hover:bg-emerald-500 disabled:opacity-50 text-white text-xs font-medium px-3 rounded inline-flex items-center justify-center gap-1.5 transition"
                        title="<?php echo e(__('blox_page_publish_saves_current')); ?>">
                    <i class="ti text-base" :class="pageActionBusy ? 'ti-loader-2 animate-spin' : (pageIsPublishedCurrent() ? 'ti-check' : 'ti-rocket')"></i>
                    <span aria-live="polite" x-text="pageActionBusy ? <?= e($jt('blox_page_publishing')) ?> : (pageIsPublishedCurrent() ? <?= e($jt('dl_published')) ?> : (pagePublished ? <?= e($jt('blox_page_publish_update')) ?> : <?= e($jt('blox_page_publish')) ?>))"><?php echo e(__('blox_page_publish')); ?></span>
                </button>
<?php endif; ?>
            </div>
        </div>
        <div class="blox-mobile-actions" data-testid="blox-mobile-actions">
            <button type="button" @click="mobileActionsOpen = !mobileActionsOpen" data-testid="blox-mobile-actions-open"
                    x-ref="mobileActionsToggle" @keydown.escape.stop.prevent="mobileActionsOpen = false"
                    :aria-expanded="mobileActionsOpen ? 'true' : 'false'"
                    aria-label="<?php echo e(__('blox_more_actions')); ?>" title="<?php echo e(__('blox_more_actions')); ?>"
                    class="w-9 h-9 rounded inline-flex items-center justify-center text-gray-200 hover:text-white hover:bg-gray-800">
                <i class="ti ti-dots-vertical text-lg"></i>
            </button>
            <div x-show="mobileActionsOpen" x-cloak @click.outside="mobileActionsOpen = false"
                 @keydown.escape.stop.prevent="mobileActionsOpen = false; $refs.mobileActionsToggle.focus()" class="blox-mobile-actions-menu">
<?php if (!$isHomeBlox && !$templateId && ($pageType ?? '') === 'page'): ?>
                <button type="button" @click="openPageFrame()"><i class="ti ti-layout"></i><?= e(__('blox_page_frame')) ?></button>
<?php endif; ?>
                <p class="px-3 py-2 text-xs text-gray-600 break-words" role="status" aria-live="polite" x-text="saveStatusText()" data-testid="blox-mobile-save-status"></p>
                <?php $previewRetryId = 'blox-mobile-preview-retry'; require __DIR__ . '/preview-retry.php'; ?>
                <button type="button" @click="undo(); mobileActionsOpen = false" :disabled="!canUndo()"
                        data-testid="blox-mobile-undo">
                    <i class="ti ti-arrow-back-up"></i><?php echo e(__('blox_undo')); ?>
                </button>
                <button type="button" @click="redo(); mobileActionsOpen = false" :disabled="!canRedo()">
                    <i class="ti ti-arrow-forward-up"></i><?php echo e(__('blox_redo')); ?>
                </button>
                <button type="button" x-show="draftSummary().changed" x-cloak @click="openDraftSummary()"
                        data-testid="blox-mobile-draft-summary-open">
                    <i class="ti ti-list-details"></i><span x-text="draftSummaryCountText()"></span>
                </button>
<?php if (!$isHomeBlox): ?>
                <button type="button" @click="openRevisions(); mobileActionsOpen = false">
                    <i class="ti ti-history"></i><?php echo e(__('revision_history')); ?>
                </button>
<?php endif; ?>
                <button type="button" @click="save(); mobileActionsOpen = false" :disabled="saving || homeActionBusy || pageActionBusy" data-testid="blox-mobile-save">
                    <i class="ti ti-device-floppy"></i><?php echo e(($isHomeBlox || !$templateId) ? __('blox_save_draft') : __('save')); ?>
                </button>
<?php if ($isHomeBlox): ?>
                <button type="button" @click="publishHome(); mobileActionsOpen = false" :disabled="homeActionBusy || saving" data-testid="blox-mobile-publish">
                    <i class="ti ti-rocket"></i><?php echo e(__('blox_publish')); ?>
                </button>
                <button type="button" @click="rollbackHome(); mobileActionsOpen = false" :disabled="homeActionBusy || !homePublished">
                    <i class="ti ti-restore"></i><?php echo e(__('blox_rollback')); ?>
                </button>
<?php elseif (!$templateId): ?>
                <button type="button" @click="publishPage(); mobileActionsOpen = false" :disabled="pageActionBusy || saving || pageIsPublishedCurrent()" :aria-busy="pageActionBusy ? 'true' : 'false'" data-testid="blox-mobile-publish-page">
                    <i class="ti" :class="pageActionBusy ? 'ti-loader-2 animate-spin' : (pageIsPublishedCurrent() ? 'ti-check' : 'ti-rocket')"></i>
                    <span x-text="pageActionBusy ? <?= e($jt('blox_page_publishing')) ?> : (pageIsPublishedCurrent() ? <?= e($jt('dl_published')) ?> : (pagePublished ? <?= e($jt('blox_page_publish_update')) ?> : <?= e($jt('blox_page_publish')) ?>))"><?php echo e(__('blox_page_publish')); ?></span>
                </button>
                <?php foreach ($pageLanguageVersions as $languageVersion): ?>
                <?php $mobileLanguageUrl = $languageVersion['id'] > 0
                    ? BloxAreaEditorTarget::withReturnTo('/admin/blox_editor.php?id=' . (int) $languageVersion['id'], (string) ($editorReturnTo ?? ''))
                    : '/admin/page_edit.php?id=' . (int) $page['id']; ?>
                <a href="<?= e($mobileLanguageUrl) ?>"
                   @click="requestEditorNavigation($event)"
                   data-testid="blox-mobile-language-<?= e($languageVersion['code']) ?>">
                    <i class="ti ti-language"></i><?= e($languageVersion['label']) ?><?= $languageVersion['current'] ? ' · ' . e(__('lse_current')) : '' ?>
                </a>
                <?php endforeach; ?>
<?php else: ?>
                <button type="button" @click="publishTemplate(); mobileActionsOpen = false" :disabled="templateActionBusy || saving" :aria-busy="templateActionBusy ? 'true' : 'false'" data-testid="blox-mobile-publish-template" title="<?php echo e($replaceThemeAreaOnPublish !== '' ? __('blox_tpl_publish_and_use') : __('blox_tpl_publish_saves_current')); ?>">
                    <i class="ti" :class="templateActionBusy ? 'ti-loader-2 animate-spin' : 'ti-rocket'"></i><span x-text="templateActionBusy ? <?= e($jt('blox_template_publishing')) ?> : <?= e($jt('blox_template_publish')) ?>"><?php echo e(__('blox_template_publish')); ?></span>
                </button>
<?php endif; ?>
                <button type="button" @click="openElementLibrary(); mobileActionsOpen = false"
                        data-testid="blox-mobile-add-elements">
                    <i class="ti ti-circle-plus"></i><?php echo e(__('blox_open_elements')); ?>
                </button>
                <button type="button" @click.stop="openLayoutPicker($event); mobileActionsOpen = false"
                        data-testid="blox-mobile-add-layout">
                    <i class="ti ti-layout-columns"></i><?php echo e(__('blox_add_layout')); ?>
                </button>
<?php if ($templateId && in_array(($templateType ?? ''), ['header', 'footer'], true)): ?>
                <button type="button" @click="openHeaderPresets(); mobileActionsOpen = false">
                    <i class="ti <?php echo $templateType === 'footer' ? 'ti-layout-bottombar' : 'ti-layout-navbar'; ?>"></i>
                    <?php echo e(__($templateType === 'footer' ? 'blox_footer_presets' : 'blox_header_presets')); ?>
                </button>
<?php else: ?>
                <button type="button" @click="openPrebuiltSections(); mobileActionsOpen = false">
                    <i class="ti ti-layout-grid-add"></i><?php echo e(__('blox_prebuilt_sections')); ?>
                </button>
<?php if (!$isHomeBlox && !$templateId): ?>
                <button type="button" @click="openPageTemplates(); mobileActionsOpen = false">
                    <i class="ti ti-files"></i><?php echo e(__('blox_page_library')); ?>
                </button>
<?php endif; ?>
<?php endif; ?>
<?php if ($canManageBloxDesign): ?>
                <button type="button" class="blox-secondary-action" @click="openDesignSystem(); mobileActionsOpen = false">
                    <i class="ti ti-palette"></i><?php echo e(__('blox_design_system')); ?>
                </button>
                <button type="button" class="blox-secondary-action" @click="clearSiteCache(); mobileActionsOpen = false" :disabled="cacheClearing">
                    <i class="ti" :class="cacheClearing ? 'ti-loader-2 animate-spin' : 'ti-database-off'"></i><?php echo e(__('scache_clear_now')); ?>
                </button>
<?php endif; ?>
<?php if (!BloxAreaDocument::isArea($templateType) && $templateType !== 'popup'): ?>
                <button type="button" class="blox-secondary-action" @click="openPageCode(); mobileActionsOpen = false" data-testid="blox-mobile-page-code">
                    <i class="ti ti-code" aria-hidden="true"></i><?= e(__('blox_page_code')) ?>
                </button>
<?php endif; ?>
                <button type="button" class="blox-secondary-action" @click="restoreWorkspace(); mobileActionsOpen = false" data-testid="blox-mobile-workspace-restore">
                    <i class="ti ti-layout-sidebar-right-expand" aria-hidden="true"></i><?= e(__('blox_workspace_restore')) ?>
                </button>
                <?php if ($frontPreviewUrl !== null): ?>
                <a href="<?= e($frontPreviewUrl) ?>" <?= !$isHomeBlox && !$templateId ? ':href="pageFrontPreviewUrl()"' : '' ?> target="_blank" rel="noopener"
                   @click="mobileActionsOpen = false" data-testid="blox-mobile-front-preview">
                    <i class="ti ti-eye"></i><span <?php if (!$isHomeBlox && !$templateId): ?>x-text="pageIsPublishedCurrent() ? <?= e($jt('blox_page_view_published')) ?> : <?= e($jt('ab_preview_draft')) ?>"<?php endif; ?>><?php echo e(__('blox_front_preview')); ?></span>
                </a>
                <?php endif; ?>
            </div>
        </div>
    </header>
    <?php if ($templateId && $templateType === 'product-detail'): ?>
    <?php // 预览内容是"当前编辑对象"的一部分，必须常驻可见；此前藏在折叠面板里，作者看不到在预览哪条样本 ?>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-gray-200 bg-white px-4 py-2 text-sm" data-testid="blox-preview-content-bar">
        <?php // 窄屏顶栏放不下类型徽标（会挤压按钮）：类型改在这里出现，保证小屏也知道在编辑哪种模板 ?>
        <span class="sm:hidden shrink-0 inline-flex items-center gap-1 rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600" data-testid="blox-editor-type-badge-compact"><?= e($editorTypeBadge ?? __('blox_editor_type_product_detail')) ?></span>
        <span class="shrink-0 font-medium text-gray-900"><?= e(__('blox_preview_content')) ?></span>
        <?php
        // 2.4.0 执行单第 03 项：预览语言、样品与模板作用域一眼可见。
        // 预览语言决定样品清单与画布语言；换语言 = 以该语言重开编辑器（带着同一翻译组的样品）。
        // 不在模板作用域里的语言照样能预览，但标明「不在作用域」——发布后这种语言的产品不会用这份模板。
        $productPreviewLanguages = enabledLanguages();
        if (!isset($productPreviewLanguages[$productPreviewLanguage])) {
            $productPreviewLanguages[$productPreviewLanguage] = availableLanguages()[$productPreviewLanguage] ?? $productPreviewLanguage;
        }
        ?>
        <label class="shrink-0 inline-flex items-center gap-1.5">
            <span class="text-gray-500"><?= e(__('blox_preview_language')) ?></span>
            <select data-testid="product-template-preview-language" class="border border-gray-300 rounded px-2 py-1.5"
                    :value="productPreviewLanguage"
                    @change="switchProductPreviewLanguage($event.target.value); $event.target.value = productPreviewLanguage">
                <?php foreach ($productPreviewLanguages as $previewLangCode => $previewLangLabel): ?>
                <option value="<?= e((string) $previewLangCode) ?>" <?= $previewLangCode === $productPreviewLanguage ? 'selected' : '' ?>
                        x-text="productPreviewLanguageOptionText(<?= e(json_encode((string) $previewLangCode)) ?>, <?= e(json_encode((string) $previewLangLabel, JSON_UNESCAPED_UNICODE)) ?>)"><?= e((string) $previewLangLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="min-w-0 flex-1 sm:max-w-md">
            <span class="sr-only"><?= e(__('blox_product_preview')) ?></span>
            <select x-model="productPreviewId" @change="schedulePreview()" data-testid="product-template-preview" class="w-full border border-gray-300 rounded px-2 py-1.5">
                <option value="0"><?= e(__('blox_product_choose')) ?></option>
                <?php foreach ($productPreviewItems as $previewItem): ?>
                <option value="<?= (int) $previewItem['id'] ?>"><?= e((string) $previewItem['title']) ?></option>
                <?php endforeach; ?>
                            <optgroup label="<?= e(__('blox_edge_sample_group')) ?>">
                    <?php foreach (BloxEdgeSamples::options() as $edgeKey => $edgeLabel): ?>
                    <option value="<?= e($edgeKey) ?>"><?= e($edgeLabel) ?></option>
                    <?php endforeach; ?>
                </optgroup>
                </select>
        </label>
        <?php // 2.4.0 第 04 项：用选定样品在真实前台看这份草稿（登录态、只读询价、不进缓存）；合成样本没有前台页 ?>
        <button type="button" data-testid="product-template-front-preview"
                class="shrink-0 inline-flex items-center gap-1 rounded border border-gray-300 px-2 py-1.5 text-gray-700 hover:border-blue-400 hover:text-blue-700 disabled:cursor-not-allowed disabled:opacity-50"
                :disabled="!productDraftPreviewAvailable()"
                :title="productDraftPreviewAvailable() ? templateContextText.frontPreviewTip : templateContextText.frontPreviewUnavailable"
                @click="openProductDraftPreview()">
            <i class="ti ti-external-link" aria-hidden="true"></i><?= e(__('blox_product_front_preview')) ?>
        </button>
        <?php // 2.4.x 第 11 项：发布历史——每次发布留一条，可用当前样品在前台看，或恢复到草稿（线上不变，重新发布才生效） ?>
        <div class="relative shrink-0" data-testid="product-template-history" @keydown.escape="templateHistory.open = false"
             @click.outside="templateHistory.open = false">
            <button type="button" data-testid="product-template-history-open"
                    class="inline-flex items-center gap-1 rounded border border-gray-300 px-2 py-1.5 text-gray-700 hover:border-blue-400 hover:text-blue-700"
                    :aria-expanded="templateHistory.open ? 'true' : 'false'" aria-controls="product-template-history-panel"
                    @click="toggleTemplateHistory()">
                <i class="ti ti-history" aria-hidden="true"></i><?= e(__('blox_tpl_history')) ?>
            </button>
            <div x-show="templateHistory.open" x-cloak id="product-template-history-panel" data-testid="product-template-history-panel"
                 :data-state="templateHistory.loading ? 'loading' : (templateHistory.failed ? 'failed' : 'ready')"
                 class="absolute left-0 top-full z-40 mt-1 w-96 max-w-[90vw] rounded-lg border border-gray-200 bg-white p-3 text-sm shadow-lg">
                <p class="text-xs text-gray-500"><?= e(__('blox_tpl_history_note')) ?></p>
                <p x-show="templateHistory.loading" class="py-4 text-center text-xs text-gray-400"><?= e(__('loading')) ?></p>
                <p x-show="templateHistory.failed" role="alert" class="py-4 text-center text-xs text-red-600"><?= e(__('blox_tpl_history_load_failed')) ?></p>
                <p x-show="!templateHistory.loading && !templateHistory.failed && templateHistory.entries.length === 0"
                   data-testid="product-template-history-empty" class="py-4 text-center text-xs text-gray-400"><?= e(__('blox_tpl_history_empty')) ?></p>
                <ul x-show="!templateHistory.loading && templateHistory.entries.length > 0" class="mt-2 max-h-80 space-y-2 overflow-y-auto">
                    <template x-for="entry in templateHistory.entries" :key="entry.id">
                        <li class="rounded border border-gray-200 px-3 py-2" data-testid="product-template-history-entry"
                            :data-entry="entry.id" :data-current="entry.current ? '1' : '0'" :data-draft="entry.draft ? '1' : '0'">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <span class="text-gray-800" x-text="templateHistoryMeta(entry)"></span>
                                <span x-show="entry.current" class="rounded bg-green-50 px-1.5 py-0.5 text-[11px] text-green-700"><?= e(__('blox_tpl_history_live')) ?></span>
                                <span x-show="entry.draft" class="rounded bg-blue-50 px-1.5 py-0.5 text-[11px] text-blue-700"><?= e(__('blox_tpl_history_in_draft')) ?></span>
                            </div>
                            <div class="mt-1.5 flex flex-wrap gap-2">
                                <button type="button" data-testid="product-template-history-preview"
                                        class="inline-flex items-center gap-1 rounded border border-gray-300 px-2 py-1 text-xs text-gray-700 hover:border-blue-400 hover:text-blue-700 disabled:cursor-not-allowed disabled:opacity-50"
                                        :disabled="!productDraftPreviewAvailable()"
                                        :title="productDraftPreviewAvailable() ? '' : templateContextText.frontPreviewUnavailable"
                                        @click="openTemplateHistoryPreview(entry)">
                                    <i class="ti ti-external-link" aria-hidden="true"></i><?= e(__('blox_tpl_history_preview')) ?>
                                </button>
                                <button type="button" data-testid="product-template-history-restore"
                                        class="inline-flex items-center gap-1 rounded border border-gray-300 px-2 py-1 text-xs text-gray-700 hover:border-blue-400 hover:text-blue-700 disabled:cursor-not-allowed disabled:opacity-50"
                                        :disabled="entry.draft || templateHistory.restoring > 0"
                                        @click="restoreTemplateHistory(entry)">
                                    <i class="ti" :class="templateHistory.restoring === entry.id ? 'ti-loader-2 animate-spin' : 'ti-restore'" aria-hidden="true"></i><?= e(__('blox_tpl_history_restore')) ?>
                                </button>
                            </div>
                        </li>
                    </template>
                </ul>
            </div>
        </div>
        <?php // 2.4.x 第 12 项：给客户的只读审阅链接——固定当前已保存的草稿、当前样品和它的语言；可到期、可撤销 ?>
        <?php if (hasPermission('edit_product')): ?>
        <div class="relative shrink-0" data-testid="product-template-review" @keydown.escape="customerReview.open = false"
             @click.outside="customerReview.open = false">
            <button type="button" data-testid="product-template-review-open"
                    class="inline-flex items-center gap-1 rounded border border-gray-300 px-2 py-1.5 text-gray-700 hover:border-blue-400 hover:text-blue-700"
                    :aria-expanded="customerReview.open ? 'true' : 'false'" aria-controls="product-template-review-panel"
                    @click="toggleCustomerReview()">
                <i class="ti ti-share" aria-hidden="true"></i><?= e(__('blox_tpl_review')) ?>
            </button>
            <div x-show="customerReview.open" x-cloak id="product-template-review-panel" data-testid="product-template-review-panel"
                 :data-state="customerReview.busy ? 'busy' : (customerReview.failed ? 'failed' : 'ready')"
                 class="absolute left-0 top-full z-40 mt-1 w-[28rem] max-w-[92vw] rounded-lg border border-gray-200 bg-white p-3 text-sm shadow-lg">
                <p class="text-xs text-gray-500"><?= e(__('blox_tpl_review_note')) ?></p>
                <div class="mt-2 flex flex-wrap items-end gap-2">
                    <label class="text-xs text-gray-600">
                        <span class="block mb-1"><?= e(__('blox_tpl_review_days')) ?></span>
                        <select x-model.number="customerReview.days" data-testid="product-template-review-days" class="rounded border border-gray-300 px-2 py-1.5 text-sm">
                            <?php foreach (TemplateReviewLinks::DAYS as $reviewDays): ?>
                            <option value="<?= (int) $reviewDays ?>"><?= e(__('blox_tpl_review_days_n', ['n' => (string) $reviewDays])) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="min-w-0 flex-1 text-xs text-gray-600">
                        <span class="block mb-1"><?= e(__('blox_tpl_review_note_label')) ?></span>
                        <input type="text" x-model="customerReview.note" maxlength="40" data-testid="product-template-review-note"
                               class="w-full rounded border border-gray-300 px-2 py-1.5 text-sm">
                    </label>
                    <button type="button" data-testid="product-template-review-create"
                            class="inline-flex items-center gap-1 rounded bg-blue-600 px-3 py-1.5 text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="customerReview.busy || !productDraftPreviewAvailable()"
                            :title="productDraftPreviewAvailable() ? '' : templateContextText.frontPreviewUnavailable"
                            @click="createCustomerReviewLink()">
                        <i class="ti ti-link-plus" aria-hidden="true"></i><?= e(__('blox_tpl_review_create')) ?>
                    </button>
                </div>
                <div x-show="customerReview.url" x-cloak class="mt-2 rounded border border-green-200 bg-green-50 p-2" data-testid="product-template-review-created">
                    <p class="text-xs text-green-800"><?= e(__('blox_tpl_review_created')) ?></p>
                    <div class="mt-1 flex gap-2">
                        <input type="text" readonly :value="customerReview.url" data-testid="product-template-review-url" aria-label="<?= e(__('blox_tpl_review')) ?>"
                               class="min-w-0 flex-1 rounded border border-gray-300 bg-white px-2 py-1 text-xs" @focus="$event.target.select()">
                        <button type="button" class="shrink-0 rounded border border-gray-300 bg-white px-2 py-1 text-xs text-gray-700 hover:border-blue-400"
                                @click="copyCustomerReviewLink()"><?= e(__('blox_tpl_review_copy')) ?></button>
                    </div>
                </div>
                <p x-show="customerReview.failed" role="alert" class="py-3 text-center text-xs text-red-600"><?= e(__('blox_tpl_review_failed')) ?></p>
                <p x-show="!customerReview.failed && !customerReview.busy && customerReview.links.length === 0"
                   data-testid="product-template-review-empty" class="py-3 text-center text-xs text-gray-400"><?= e(__('blox_tpl_review_empty')) ?></p>
                <ul x-show="customerReview.links.length > 0" class="mt-2 max-h-72 space-y-2 overflow-y-auto">
                    <template x-for="link in customerReview.links" :key="link.id">
                        <li class="rounded border border-gray-200 px-3 py-2" data-testid="product-template-review-link"
                            :data-link="link.id" :data-active="link.active ? '1' : '0'" :data-current="link.current ? '1' : '0'">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <span class="rounded px-1.5 py-0.5 text-[11px]" :class="link.active ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-600'"
                                      x-text="customerReviewLinkState(link)"></span>
                                <span x-show="link.active && !link.current" class="rounded bg-amber-50 px-1.5 py-0.5 text-[11px] text-amber-700"><?= e(__('blox_tpl_review_older_draft')) ?></span>
                            </div>
                            <div class="mt-1 flex items-start justify-between gap-2">
                                <span class="min-w-0 text-xs text-gray-600" x-text="customerReviewLinkMeta(link)"></span>
                                <button type="button" x-show="link.active" data-testid="product-template-review-revoke"
                                        class="shrink-0 rounded border border-gray-300 px-2 py-1 text-xs text-red-700 hover:border-red-400 disabled:opacity-50"
                                        :disabled="customerReview.busy" @click="revokeCustomerReviewLink(link)"><?= e(__('blox_tpl_review_revoke')) ?></button>
                            </div>
                        </li>
                    </template>
                </ul>
            </div>
        </div>
        <?php endif; ?>
        <span class="min-w-0 inline-flex items-center gap-1 text-gray-500" data-testid="product-template-scope-summary"
              :data-scope-lang="productTemplateScopeLang()" :data-in-scope="productPreviewLanguageInScope(productPreviewLanguage) ? '1' : '0'">
            <i class="ti ti-target" aria-hidden="true"></i>
            <span class="shrink-0"><?= e(__('blox_template_scope')) ?></span>
            <span class="min-w-0 truncate font-medium text-gray-700" x-text="templateScopeSummary()"></span>
            <span x-show="!productPreviewLanguageInScope(productPreviewLanguage)" x-cloak data-testid="product-template-preview-out-of-scope"
                  class="shrink-0 rounded bg-amber-50 px-1.5 py-0.5 text-[11px] text-amber-700" x-text="templateContextText.previewOutOfScope"></span>
        </span>
        <span class="min-w-0 truncate text-gray-500"><?= e((string) ($page['name'] ?? '')) ?></span>
    </div>
    <details class="border-b border-gray-200 bg-white px-4 py-2 text-sm" data-testid="product-template-settings">
        <summary class="cursor-pointer font-medium text-gray-900"><?= e(__('blox_product_settings')) ?></summary>
        <div class="flex flex-wrap items-end gap-4 py-3">
            <label>
                <span class="block mb-1"><?= e(__('blox_product_language')) ?></span>
                <input readonly :value="templateLanguageLabel()" data-testid="product-template-language" class="w-28 border border-gray-300 rounded px-2 py-2">
            </label>
        </div>
        <?php require __DIR__ . '/detail-conditions.php'; ?>
    </details>
    <?php endif; ?>
    <?php if ($templateId && $templateType === 'article-detail'): ?>
    <?php // 同上：预览文章常驻单列，不藏在折叠面板里 ?>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-gray-200 bg-white px-4 py-2 text-sm" data-testid="blox-preview-content-bar">
        <?php // 同上：窄屏类型徽标落在这一行 ?>
        <span class="sm:hidden shrink-0 inline-flex items-center gap-1 rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600" data-testid="blox-editor-type-badge-compact"><?= e($editorTypeBadge ?? __('blox_editor_type_article_detail')) ?></span>
        <span class="shrink-0 font-medium text-gray-900"><?= e(__('blox_preview_content')) ?></span>
        <label class="min-w-0 flex-1 sm:max-w-md">
            <span class="sr-only"><?= e(__('blox_article_preview')) ?></span>
            <select x-model="articlePreviewId" @change="schedulePreview()" data-testid="article-template-preview" class="w-full border border-gray-300 rounded px-2 py-1.5">
                <option value="0"><?= e(__('blox_article_choose')) ?></option>
                <?php foreach ($articlePreviewItems as $previewItem): ?>
                <option value="<?= (int) $previewItem['id'] ?>"><?= e((string) $previewItem['title']) ?></option>
                <?php endforeach; ?>
                            <optgroup label="<?= e(__('blox_edge_sample_group')) ?>">
                    <?php foreach (BloxEdgeSamples::options() as $edgeKey => $edgeLabel): ?>
                    <option value="<?= e($edgeKey) ?>"><?= e($edgeLabel) ?></option>
                    <?php endforeach; ?>
                </optgroup>
                </select>
        </label>
        <span class="min-w-0 truncate text-gray-500"><?= e((string) ($page['name'] ?? '')) ?></span>
    </div>
    <details class="border-b border-gray-200 bg-white px-4 py-2 text-sm" data-testid="article-template-settings">
        <summary class="cursor-pointer font-medium text-gray-900"><?= e(__('blox_article_settings')) ?></summary>
        <div class="flex flex-wrap items-end gap-4 py-3">
            <label>
                <span class="block mb-1"><?= e(__('blox_article_language')) ?></span>
                <input readonly :value="templateLanguageLabel()" data-testid="article-template-language" class="w-28 border border-gray-300 rounded px-2 py-2">
            </label>
        </div>
        <p class="pb-2 text-[11px] leading-relaxed text-gray-500"><?= e(__('blox_article_rule_priority')) ?></p>
        <?php require __DIR__ . '/detail-conditions.php'; ?>
    </details>
    <?php endif; ?>
