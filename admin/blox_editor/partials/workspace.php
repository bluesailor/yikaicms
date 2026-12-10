<?php

declare(strict_types=1);
?>
    <?php /* ===== 三栏主体 ===== */ ?>
    <div class="flex" style="height: calc(100vh - 3.5rem);">

        <?php // 左栏：元素库 ↔ 设置在同一容器切换。选中区块/元素自动进设置，
              // 「＋ 元素」把 libOpen 置真强制回元素库；结构树移右栏常驻。 ?>
        <aside data-testid="blox-left-panel"
               class="blox-mobile-panel blox-property-panel w-72 shrink-0 bg-white border-r border-gray-200 flex flex-col"
               :class="mobilePanel === 'library' || mobilePanel === 'settings' ? 'is-open' : ''"
               :style="leftPanelStyle()">
            <div x-show="!leftPanelContentVisible()" x-cloak class="h-10 flex items-center justify-center border-b border-gray-100 shrink-0">
                <?php require __DIR__ . '/left-panel-toggle.php'; ?>
            </div>
            <div id="blox-left-panel-content" x-show="leftPanelContentVisible()" class="flex-1 flex flex-col min-h-0">

            <?php /* ── 元素库（无选中或 libOpen） ── */ ?>
            <div x-show="!sel || libOpen" class="flex-1 flex flex-col min-h-0">
                <div class="h-10 px-3 flex items-center justify-between border-b border-gray-100 shrink-0">
                    <span class="text-xs font-semibold text-gray-500 tracking-wide inline-flex items-center gap-1">
                        <i class="ti ti-category text-sm"></i><?= __('blox_element_library') ?>
                    </span>
                    <button type="button" x-show="sel && libOpen" @click="libOpen = false"
                            class="text-[10px] text-gray-400 hover:text-blue-500 inline-flex items-center gap-0.5">
                        <i class="ti ti-arrow-back-up text-xs"></i><?= __('blox_back_to_settings') ?>
                    </button>
                    <?php require __DIR__ . '/left-panel-toggle.php'; ?>
                </div>
                <?php // v2.1 组件：元素 / 组件两个标签（2.1.0 起编辑母版时也显示：组件里可以放别的组件） ?>
                <div class="flex border-b border-gray-100 shrink-0 text-[11px]" role="tablist">
                    <button type="button" role="tab" @click="libTab = 'elements'" :aria-selected="libTab === 'elements'"
                            data-testid="blox-lib-tab-elements"
                            class="flex-1 py-1.5 border-b-2 transition"
                            :class="libTab === 'elements' ? 'border-blue-500 text-blue-600 font-medium' : 'border-transparent text-gray-500 hover:text-gray-700'"
                            x-text="componentText.tabElements"></button>
                    <button type="button" role="tab" @click="openComponentLibrary()" :aria-selected="libTab === 'components'"
                            data-testid="blox-lib-tab-components"
                            class="flex-1 py-1.5 border-b-2 transition inline-flex items-center justify-center gap-1"
                            :class="libTab === 'components' ? 'border-violet-500 text-violet-600 font-medium' : 'border-transparent text-gray-500 hover:text-gray-700'">
                        <i class="ti ti-components text-xs" aria-hidden="true"></i><span x-text="componentText.tabComponents"></span>
                    </button>
                </div>
                <?php require __DIR__ . '/component-library.php'; ?>
                <div x-show="libTab === 'elements'" class="p-2 border-b border-gray-100 shrink-0">
                    <div class="flex items-center gap-1.5">
                        <div class="relative flex-1 min-w-0">
                            <i class="ti ti-search text-sm text-gray-300 absolute left-2 top-1/2 -translate-y-1/2"></i>
                            <input type="text" x-ref="libSearch" x-model="libQuery" placeholder="<?= e(__('blox_search_elements')) ?>" aria-label="<?= e(__('blox_search_elements')) ?>"
                                   class="w-full border border-gray-200 rounded pl-7 pr-2 py-1.5 text-xs">
                        </div>
                        <select x-model="libCategory" data-testid="blox-element-category"
                                title="<?= e(__('blox_element_category_filter')) ?>"
                                aria-label="<?= e(__('blox_element_category_filter')) ?>"
                                class="w-24 shrink-0 border border-gray-200 rounded bg-white px-2 py-1.5 text-xs text-gray-600">
                            <template x-for="option in elementCategoryOptions" :key="option.value">
                                <option :value="option.value" x-text="option.label"></option>
                            </template>
                        </select>
                    </div>
                    <?php // 触屏插入目标：空白页可直接点元素，已有区块但未选中时提示选择目标。 ?>
                    <template x-if="sections.length === 0">
                        <p class="text-[10px] text-blue-500 mt-1.5 leading-relaxed">
                            <?= __('blox_blank_auto_section') ?>
                        </p>
                    </template>
                    <template x-if="selectedSi < 0 && sections.length > 0">
                        <p data-testid="blox-pick-section-hint"
                           class="text-[10px] text-amber-600 mt-1.5 leading-relaxed">
                            <?= __('blox_pick_section_first') ?>
                        </p>
                    </template>
                    <template x-if="selTopEl && elSchema(selTopEl.type).container && (!isHomeBlockHost(selTopEl) || isHomeBannerHost(selTopEl))">
                        <p class="text-[10px] text-blue-500 mt-1.5 leading-relaxed">
                            <i class="ti ti-corner-down-right"></i> <?= __('blox_insert_into_container') ?>
                        </p>
                    </template>
                    <template x-if="sel && sel.columns.length > 1">
                        <div class="mt-2">
                            <div class="text-[10px] text-gray-400 mb-1"><?= __('blox_insert_which_column') ?></div>
                            <div class="flex gap-1">
                                <template x-for="(col, ci) in sel.columns" :key="col.id">
                                    <button type="button" @click="targetCi = ci"
                                            class="flex-1 h-7 rounded text-[11px] border transition"
                                            :class="colIndex() === ci ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'"
                                            x-text="<?= e($jt('blox_col_word')) ?>.replace(':n', ci + 1)"></button>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
                <?php // pb-24：滚动到底时给最后一排瓦片留出充足空位（用户 2026-08-20 反馈 pb-16 仍紧） ?>
                <div x-show="libTab === 'elements' || componentMasterMode" class="flex-1 overflow-y-auto blox-scroll p-2 pb-24" data-testid="blox-element-scroll">
                    <template x-for="grp in filteredLib()" :key="grp.cat">
                        <div class="mb-3" :data-testid="'blox-element-group-' + grp.cat">
                            <?php // 分类标题可折叠；搜索或单类筛选时忽略折叠态全部展开 ?>
                            <button type="button" @click="catOpen[grp.cat] = !isCatOpen(grp.cat)"
                                    class="w-full flex items-center justify-between px-1 mb-1.5 text-[11px] font-medium text-gray-500 hover:text-gray-700">
                                <span class="inline-flex items-center gap-1">
                                    <i x-show="grp.icon" class="ti text-xs" :class="'ti-' + grp.icon"></i>
                                    <span x-text="grp.label"></span>
                                </span>
                                <i class="ti ti-chevron-down text-xs transition-transform" :class="isCatOpen(grp.cat) || libQuery.trim() || libCategory !== 'all' ? '' : '-rotate-90'"></i>
                            </button>
                            <div x-show="isCatOpen(grp.cat) || libQuery.trim() || libCategory !== 'all'" class="grid grid-cols-2 gap-1.5">
                                <template x-for="el in grp.items" :key="el.type">
                                    <?php // 桌面点击只选中并提示拖拽，键盘/触屏则沿用选中目标插入，兼顾防误触与可访问性。 ?>
                                    <div class="relative min-w-0">
                                        <button type="button" @click="activatePaletteElement(el, $event)"
                                                :data-testid="(grp.quick ? 'blox-quick-element-' : 'blox-add-element-') + el.type"
                                                :draggable="el.locked ? 'false' : 'true'"
                                                :aria-disabled="el.locked ? 'true' : null"
                                                :data-pro="el.proFeature ? (el.locked ? 'locked' : 'available') : null"
                                                @dragstart="startPaletteDrag(el, $event)"
                                                @dragend="finishPaletteDrag()"
                                                class="w-full h-16 rounded-md border text-gray-700 hover:border-blue-400 hover:text-blue-500 hover:bg-blue-50/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-400 transition flex flex-col items-center justify-center gap-1"
                                                :class="[paletteSelected === el.type ? 'border-blue-500 bg-blue-50 text-blue-600 ring-1 ring-blue-200' : (el.proFeature ? 'border-amber-200 bg-amber-50/60' : 'border-gray-200'), el.locked ? 'cursor-pointer' : 'cursor-grab active:cursor-grabbing']"
                                                :title="el.locked ? professionalLockedMessage(el.proFeature) : el.label + <?= e($jt('blox_el_drag_hint')) ?>">
                                            <i class="ti text-lg" :class="'ti-' + el.icon"></i>
                                            <span class="max-w-full px-2 text-[11px] leading-tight text-center truncate" x-text="el.label"></span>
                                        </button>
                                        <?php // 易开网页构建器 Pro 元素：角标链到授权页（授权与否都显示，与免费元素区分） ?>
                                        <a x-show="el.proFeature" href="license.php" target="_blank" rel="noopener" @click.stop
                                           :data-testid="'blox-pro-badge-' + el.type"
                                           title="<?= e(__('blox_pro_badge_title')) ?>" aria-label="<?= e(__('blox_pro_badge_title')) ?>"
                                           class="absolute top-1 left-1 px-1 rounded text-[9px] font-bold leading-4 tracking-wide bg-amber-500 text-white hover:bg-amber-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-400">PRO</a>
                                        <button type="button" @click.stop="toggleElementFavorite(el.type)"
                                                :data-testid="(grp.quick ? 'blox-quick-favorite-element-' : 'blox-favorite-element-') + el.type"
                                                :aria-pressed="isElementFavorite(el.type)"
                                                :title="(isElementFavorite(el.type) ? elementLibraryText.removeFavorite : elementLibraryText.addFavorite).replace(':label', el.label)"
                                                :aria-label="(isElementFavorite(el.type) ? elementLibraryText.removeFavorite : elementLibraryText.addFavorite).replace(':label', el.label)"
                                                class="absolute top-0.5 right-0.5 w-7 h-7 inline-flex items-center justify-center rounded hover:text-amber-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-400 transition"
                                                :class="isElementFavorite(el.type) ? 'bg-amber-50 text-amber-600' : 'text-gray-400'">
                                            <i class="ti ti-star text-sm" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>
                    <template x-if="filteredLib().length === 0">
                        <p class="text-xs text-gray-400 text-center py-8"><?= __('blox_no_matching_elements') ?></p>
                    </template>
                    <p class="text-[10px] text-gray-400 leading-relaxed border-t border-gray-100 pt-2 mt-1">
                        <?= __('blox_library_drag_hint') ?>
                        <?= __('blox_banner_hint') ?>
                    </p>
                </div>
            </div>

            <?php /* ── 同级多选批量操作条（R2：删除/复制/剪切/粘贴；每操作一次 runCommand） ── */ ?>
            <div x-show="multiSelActive() || !!batchClipboard" x-cloak class="flex-1 flex flex-col min-h-0" data-testid="blox-batch-bar">
                <div class="h-10 px-3 flex items-center gap-2 border-b border-gray-100 shrink-0">
                    <i class="ti ti-checks text-sm shrink-0 text-blue-500"></i>
                    <span class="text-xs font-semibold text-gray-500 tracking-wide" data-testid="blox-batch-count"
                          x-text="multiSelActive() ? multiText.count.replace(':count', multiSelCount()) : multiText.clipboardCount.replace(':count', batchClipboardCount())"></span>
                </div>
                <div class="flex-1 overflow-y-auto blox-scroll p-3 space-y-3">
                    <div class="grid grid-cols-2 gap-1.5">
                        <button type="button" @click="batchDelete()" data-testid="blox-batch-delete" :disabled="!multiSelActive()" :class="multiSelActive() ? '' : 'opacity-40 cursor-not-allowed'"
                                class="h-8 rounded border border-red-200 text-red-600 hover:border-red-400 hover:bg-red-50 text-xs font-medium transition disabled:cursor-not-allowed">
                            <?php echo e(__('blox_batch_delete')); ?>
                        </button>
                        <button type="button" @click="batchDuplicate()" data-testid="blox-batch-duplicate" :disabled="!multiSelActive()" :class="multiSelActive() ? '' : 'opacity-40 cursor-not-allowed'"
                                class="h-8 rounded border border-gray-200 text-gray-600 hover:border-blue-400 hover:text-blue-600 text-xs font-medium transition disabled:cursor-not-allowed">
                            <?php echo e(__('blox_batch_duplicate')); ?>
                        </button>
                        <button type="button" @click="batchCut()" data-testid="blox-batch-cut" :disabled="!multiSelActive()" :class="multiSelActive() ? '' : 'opacity-40 cursor-not-allowed'"
                                class="h-8 rounded border border-gray-200 text-gray-600 hover:border-blue-400 hover:text-blue-600 text-xs font-medium transition disabled:cursor-not-allowed">
                            <?php echo e(__('blox_batch_cut')); ?>
                        </button>
                        <button type="button" @click="batchPaste()" data-testid="blox-batch-paste"
                                :disabled="!batchClipboard" :class="batchClipboard ? '' : 'opacity-40 cursor-not-allowed'"
                                class="h-8 rounded border border-gray-200 text-gray-600 hover:border-blue-400 hover:text-blue-600 text-xs font-medium transition disabled:cursor-not-allowed">
                            <?php echo e(__('blox_batch_paste')); ?>
                        </button>
                    </div>
                    <p class="text-[11px] leading-relaxed text-gray-400" x-text="multiText.hint"></p>

                    <template x-if="window.YikaiBloxBatchProperties && multiSelActive()">
                        <div class="border-t border-gray-100 pt-3" data-testid="blox-batch-style-panel">
                            <div class="flex items-center justify-between gap-2">
                                <span class="inline-flex min-w-0 items-center gap-1.5 text-xs font-semibold text-gray-600">
                                    <i class="ti ti-adjustments-horizontal shrink-0 text-sm text-blue-500"></i>
                                    <span><?= e(__('blox_batch_style_title')) ?></span>
                                </span>
                                <span x-show="batchPropertySameType()"
                                      class="max-w-28 truncate text-[10px] text-gray-400"
                                      x-text="batchPropertyTypeLabel()"></span>
                            </div>

                            <p x-show="multiSel.level === 'section'"
                               class="mt-2 text-[11px] leading-relaxed text-gray-400"><?= e(__('blox_batch_style_sections_unsupported')) ?></p>
                            <p x-show="multiSel.level !== 'section' && !batchPropertySameType()"
                               class="mt-2 text-[11px] leading-relaxed text-amber-600"><?= e(__('blox_batch_style_same_type_required')) ?></p>

                            <div x-show="batchPropertySameType()" class="mt-3 space-y-3">
                                <template x-for="ctrl in batchStyleControls()" :key="'batch-'+ctrl.key">
                                    <label class="block">
                                        <span class="mb-1 block text-[11px] font-medium text-gray-500" x-text="ctrl.label"></span>
                                        <select :value="batchControlDisplay(ctrl)"
                                                @change="batchApplyControl(ctrl, $event.target.value, <?= e($jt('blox_batch_style_done')) ?>)"
                                                :data-testid="'blox-batch-style-' + ctrl.key"
                                                class="w-full rounded border border-gray-200 bg-white px-2 py-1.5 text-xs">
                                            <option value="__mixed__" disabled :hidden="!batchControlState(ctrl).mixed"><?= e(__('blox_batch_style_mixed')) ?></option>
                                            <template x-for="option in batchControlOptions(ctrl)" :key="ctrl.key+'-'+option.value">
                                                <option :value="option.value" x-text="option.label"></option>
                                            </template>
                                        </select>
                                    </label>
                                </template>

                                <template x-for="kind in batchBoxKinds()" :key="'batch-spacing-'+kind.key">
                                    <label class="block">
                                        <span class="mb-1 block text-[11px] font-medium text-gray-500" x-text="kind.label"></span>
                                        <select :value="batchSpacingDisplay(kind.key)"
                                                @change="batchApplySpacing(kind.key, $event.target.value, <?= e($jt('blox_batch_style_done')) ?>)"
                                                :data-testid="'blox-batch-spacing-' + kind.key"
                                                class="w-full rounded border border-gray-200 bg-white px-2 py-1.5 text-xs">
                                            <option value="__mixed__" disabled :hidden="!batchSpacingState(kind.key).mixed"><?= e(__('blox_batch_style_mixed')) ?></option>
                                            <template x-for="option in batchSpacingOptions(kind.key)" :key="kind.key+'-'+option.k">
                                                <option :value="option.k" x-text="option.label"></option>
                                            </template>
                                        </select>
                                    </label>
                                </template>

                                <p x-show="batchStyleControls().length === 0 && batchBoxKinds().length === 0"
                                   class="text-[11px] leading-relaxed text-gray-400"><?= e(__('blox_batch_style_empty')) ?></p>
                                <p x-show="batchHasResponsiveControls()"
                                   class="text-[10px] leading-relaxed text-blue-500"
                                   x-text="<?= e($jt('blox_batch_current_device')) ?>.replace(':device', responsiveDeviceTitle(previewDevice))"></p>
                                <p x-show="batchBoxKinds().length > 0"
                                   class="text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_batch_spacing_hint')) ?></p>
                            </div>
                        </div>
                    </template>
                </div>
            </div>

            <?php /* ── 设置（选中区块/元素且未打开元素库；多选时让位给批量操作条） ── */ ?>
            <div x-show="sel && !libOpen && !multiSelActive()" class="flex-1 flex flex-col min-h-0">
                <div class="h-10 px-3 flex items-center gap-2 border-b border-gray-100 shrink-0">
                    <span class="text-xs font-semibold text-gray-500 tracking-wide inline-flex items-center gap-1 min-w-0 flex-1">
                        <i class="ti ti-adjustments text-sm shrink-0"></i>
                        <span class="truncate" x-text="panelTitle()" :title="panelTitle()"></span>
                    </span>
                    <?php // 元素背景统一归所在区块；从任意元素可一步进入区块样式。 ?>
                    <button type="button"
                            x-show="selEl && selEl.type === 'home-banner-item'"
                            @click="openContentParent('banner')"
                            data-testid="blox-banner-overall-settings"
                            class="text-[10px] text-amber-600 hover:text-amber-700 inline-flex items-center gap-0.5 shrink-0">
                        <i class="ti ti-arrow-left text-xs"></i><?= __('blox_banner_overall_settings') ?>
                    </button>
                    <?php // 只留图标：文字版会把元素名挤成「标…」，名称比这个快捷入口重要 ?>
                    <button type="button" x-show="selEl && selEl.type !== 'home-banner-item'"
                            @click="openContentParent('background')"
                            data-testid="blox-edit-section-background"
                            title="<?= e(__('blox_edit_section_background')) ?>"
                            class="w-7 h-7 rounded text-gray-500 hover:bg-blue-50 hover:text-blue-600 inline-flex items-center justify-center shrink-0">
                        <i class="ti ti-photo-video text-sm" aria-hidden="true"></i><span class="sr-only"><?= e(__('blox_edit_section_background')) ?></span>
                    </button>
                    <button type="button" @click="libOpen = true" data-testid="blox-library-open"
                            class="shrink-0 text-xs font-medium text-blue-500 hover:text-blue-600 border border-blue-200 hover:border-blue-400 rounded px-2.5 py-1 inline-flex items-center gap-1">
                        <i class="ti ti-plus text-sm"></i><?= __('blox_element_label') ?>
                    </button>
                    <button type="button" @click="deselectAll()" data-testid="blox-deselect"
                            title="<?= e(__('blox_deselect_append')) ?>"
                            aria-label="<?= e(__('blox_deselect_append')) ?>"
                            class="shrink-0 text-gray-400 hover:text-blue-600">
                        <i class="ti ti-x text-sm" aria-hidden="true"></i>
                    </button>
                    <?php require __DIR__ . '/left-panel-toggle.php'; ?>
                </div>

                <?php /* 内容 / 样式 页签 */ ?>
                <template x-if="contentReturnAvailable()">
                    <button type="button" @click="returnToContent()" data-testid="blox-return-content"
                            class="px-3 py-2 text-xs text-blue-700 hover:bg-blue-50 inline-flex items-center gap-2 border-b border-gray-100">
                        <i class="ti ti-arrow-left" aria-hidden="true"></i>
                        <span><?= e(__('blox_return_content')) ?></span>
                        <span class="truncate min-w-0" x-text="contentReturnTarget.label"></span>
                    </button>
                </template>
                <div class="flex items-stretch border-b border-gray-100 shrink-0">
                    <button type="button" @click="panelTab = 'content'" data-testid="blox-content-tab"
                            class="flex-1 h-9 text-xs font-semibold border-b-2 transition"
                            :class="panelTab === 'content' ? 'border-blue-500 text-blue-600' : 'border-transparent text-gray-400 hover:text-gray-600'"><?= __('blox_tab_content') ?></button>
                    <button type="button" @click="panelTab = 'style'" data-testid="blox-style-tab"
                            class="flex-1 h-9 text-xs font-semibold border-b-2 transition"
                            :class="panelTab === 'style' ? 'border-blue-500 text-blue-600' : 'border-transparent text-gray-400 hover:text-gray-600'"><span class="inline-flex items-center gap-1"><?= __('blox_tab_style') ?><span x-show="styleTabDot()" data-testid="blox-style-tab-dot" class="w-1.5 h-1.5 rounded-full bg-blue-500" aria-hidden="true"></span></span></button>
                </div>

                <?php // 设置搜索 + 只看已修改：仅元素设置（数据驱动才筛得动）；区块设置项少不筛 ?>
                <?php require __DIR__ . '/professional-features.php'; ?>
                <div x-show="selEl && panelTab !== 'condition'" class="p-2 border-b border-gray-100 shrink-0 flex items-center gap-1">
                    <div class="relative flex-1">
                        <i class="ti ti-search text-sm text-gray-300 absolute left-2 top-1/2 -translate-y-1/2"></i>
                        <input type="text" x-model="ctrlQuery" placeholder="<?= e(__('blox_search_settings')) ?>" aria-label="<?= e(__('blox_search_settings')) ?>"
                               class="w-full border border-gray-200 rounded pl-7 pr-2 py-1.5 text-xs">
                    </div>
                    <button type="button" @click="modifiedOnly = !modifiedOnly" title="<?= e(__('blox_modified_only')) ?>" data-testid="blox-modified-only"
                            class="w-7 h-7 rounded border inline-flex items-center justify-center transition shrink-0"
                            :class="modifiedOnly ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-400 hover:text-gray-600'">
                        <i class="ti ti-adjustments-check text-sm"></i>
                    </button>
                </div>

                <div class="flex-1 overflow-y-auto blox-scroll p-4" data-testid="blox-property-scroll">
                    <?php require __DIR__ . '/cta-quick.php'; ?>
                    <template x-if="panelTab === 'content' && isNavigationElementSelected()">
                        <div class="mb-4 space-y-3 border-b border-gray-100 pb-4" data-testid="blox-navigation-quick-settings">
                            <div>
                                <div class="mb-1.5 text-[10px] font-semibold text-gray-500"><?= e(__('blox_nav_type')) ?></div>
                                <div class="grid grid-cols-2 rounded border border-gray-200 bg-gray-50 p-0.5">
                                    <button type="button" @click="switchNavigationType('nav')"
                                            data-testid="blox-nav-type-normal"
                                            class="h-8 min-w-0 rounded-sm px-2 text-[11px] font-medium inline-flex items-center justify-center gap-1.5 transition"
                                            :class="selEl && selEl.type === 'nav' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500 hover:text-gray-700'">
                                        <i class="ti ti-menu-2 text-sm shrink-0"></i>
                                        <span class="truncate"><?= e(__('blox_nav_type_normal')) ?></span>
                                    </button>
                                    <button type="button" @click="switchNavigationType('nav-mega')"
                                            data-testid="blox-nav-type-mega"
                                            class="h-8 min-w-0 rounded-sm px-2 text-[11px] font-medium inline-flex items-center justify-center gap-1.5 transition"
                                            :class="selEl && selEl.type === 'nav-mega' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500 hover:text-gray-700'">
                                        <i class="ti ti-layout-navbar-expand text-sm shrink-0"></i>
                                        <span class="truncate"><?= e(__('blox_nav_type_mega')) ?></span>
                                    </button>
                                </div>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-[10px] font-semibold text-gray-500"><?= e(__('blox_element_order')) ?></span>
                                <div class="inline-flex rounded border border-gray-200 bg-white overflow-hidden">
                                    <button type="button" @click="moveSelectedElement(-1)" :disabled="!canMoveSelectedElement(-1)"
                                            data-testid="blox-selected-element-up"
                                            class="w-8 h-8 inline-flex items-center justify-center text-gray-500 hover:bg-gray-50 hover:text-blue-600 disabled:opacity-25 disabled:pointer-events-none"
                                            title="<?= e(__('blox_ctx_move_up')) ?>" aria-label="<?= e(__('blox_ctx_move_up')) ?>">
                                        <i class="ti ti-arrow-up text-sm"></i>
                                    </button>
                                    <button type="button" @click="moveSelectedElement(1)" :disabled="!canMoveSelectedElement(1)"
                                            data-testid="blox-selected-element-down"
                                            class="w-8 h-8 border-l border-gray-200 inline-flex items-center justify-center text-gray-500 hover:bg-gray-50 hover:text-blue-600 disabled:opacity-25 disabled:pointer-events-none"
                                            title="<?= e(__('blox_ctx_move_down')) ?>" aria-label="<?= e(__('blox_ctx_move_down')) ?>">
                                        <i class="ti ti-arrow-down text-sm"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </template>

                    <?php // 元素/区块显示条件编辑面板由 yikai-builder 作者端模块输出 ?>
                    <?php if (function_exists('do_action')) do_action('blox_editor_panel', 'element_condition'); ?>
                    <?php // 元素交互（v1.28）面板同属"条件"页签（行为类配置聚拢） ?>
                    <?php if (function_exists('do_action')) do_action('blox_editor_panel', 'element_interactions'); ?>

                    <?php /* ── 元素设置：按 BuilderRegistry 的 controls() 生成 ── */ ?>
                    <template x-if="selEl && panelTab !== 'condition'">
                        <div class="space-y-3">
                            <?php // 元素重命名：标题即输入框（借鉴思路来自可视化构建器惯例）；
                                  // 存 el.name（blocks_data 顶层扩展键，渲染器只读 type/data 不受影响） ?>
                            <div class="flex items-center gap-2 pb-2 border-b border-gray-100">
                                <span class="h-8 w-8 shrink-0 rounded-lg border border-blue-100 bg-blue-50 text-blue-600 inline-flex items-center justify-center">
                                    <i class="ti text-base" :class="'ti-' + elIcon(selEl ? selEl.type : '')"></i>
                                </span>
                                <input type="text" :value="selEl ? (selEl.name || '') : ''"
                                       @input="selEl && (selEl.name = $event.target.value)"
                                       :placeholder="selEl ? (elSchema(selEl.type).label || selEl.type) : ''"
                                       title="<?= e(__('blox_el_name_hint')) ?>"
                                       class="flex-1 min-w-0 text-sm font-semibold text-gray-800 border-0 border-b border-transparent focus:border-blue-300 outline-none p-0 bg-transparent">
                                <template x-if="canCopyElementStyle(selEl)">
                                    <div class="flex items-center gap-0.5 shrink-0">
                                        <button type="button" @click="copyElementStyle(selEl)" data-testid="blox-style-copy"
                                                title="<?= e(__('blox_style_copy')) ?>" aria-label="<?= e(__('blox_style_copy')) ?>"
                                                class="w-7 h-7 rounded inline-flex items-center justify-center text-gray-400 hover:text-blue-600 hover:bg-blue-50 transition">
                                            <i class="ti ti-brush text-sm"></i>
                                        </button>
                                        <button type="button" @click="resetElementStyle(selEl)" data-testid="blox-style-reset"
                                                title="<?= e(__('blox_style_reset')) ?>" aria-label="<?= e(__('blox_style_reset')) ?>"
                                                class="w-7 h-7 rounded inline-flex items-center justify-center text-gray-400 hover:text-red-600 hover:bg-red-50 transition">
                                            <i class="ti ti-eraser text-sm"></i>
                                        </button>
                                        <button type="button" @click="pasteElementStyle(selEl)" data-testid="blox-style-paste"
                                                :disabled="!canPasteElementStyle(selEl)"
                                                :title="pasteStyleDisabledReason(selEl) || <?= e($jt('blox_style_paste')) ?>"
                                                :aria-label="pasteStyleDisabledReason(selEl) || <?= e($jt('blox_style_paste')) ?>"
                                                class="w-7 h-7 rounded inline-flex items-center justify-center text-gray-400 hover:text-blue-600 hover:bg-blue-50 disabled:opacity-30 disabled:cursor-not-allowed disabled:hover:bg-transparent transition">
                                            <i class="ti ti-clipboard text-sm"></i>
                                        </button>
                                    </div>
                                </template>
                            </div>

                            <?php // 样式页签的编辑目标（此元素 / 已挂载的全局类）与类属性表单来自作者端模块；
                                  // 选中类时下方元素样式整体让位（elementStyleTab() 为假） ?>
                            <?php if (function_exists('do_action')) do_action('blox_editor_panel', 'element_style_target'); ?>
                            <?php require __DIR__ . '/style-groups.php'; ?>
                            <?php require __DIR__ . '/visual-select.php'; ?>

                            <template x-if="selEl && elementStyleTab() && commonStyleVisible()">
                                <div data-testid="blox-element-visible-devices" class="rounded border border-gray-200 bg-gray-50 p-3">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= e(__('blox_visible_devices')) ?></label>
                                    <div class="grid gap-1" :class="wideTierEnabled() ? 'grid-cols-4' : 'grid-cols-3'">
                                        <template x-for="dev in [{k:'w',l:<?= e($jt('blox_device_wide')) ?>},{k:'d',l:<?= e($jt('blox_device_desktop')) ?>},{k:'t',l:<?= e($jt('blox_device_tablet')) ?>},{k:'m',l:<?= e($jt('blox_device_mobile')) ?>}].filter(dev => dev.k !== 'w' || wideTierEnabled())" :key="'elvis-'+dev.k">
                                            <button type="button" @click="toggleElementDevice(dev.k)"
                                                    class="h-9 rounded border text-xs inline-flex items-center justify-center transition"
                                                    :class="elementDeviceVisible(dev.k) ? 'border-green-400 bg-green-50 text-green-700' : 'border-gray-200 bg-white text-gray-400 line-through'"
                                                    :aria-pressed="elementDeviceVisible(dev.k) ? 'true' : 'false'"
                                                    x-text="dev.l"></button>
                                        </template>
                                    </div>
                                    <p class="text-[10px] leading-relaxed text-gray-400 mt-1.5"><?= e(__('blox_visible_hint')) ?></p>
                                </div>
                            </template>

                            <template x-if="selEl && contactManage[selEl.type] && ['contact_cards', 'contact_form'].indexOf(selEl.type) === -1 && panelTab === 'content'">
                                <div data-testid="blox-contact-source" class="rounded border border-emerald-200 bg-emerald-50/60 p-3 space-y-2.5">
                                    <div class="flex items-start gap-2.5">
                                        <span class="w-8 h-8 rounded bg-white border border-emerald-200 text-emerald-600 inline-flex items-center justify-center shrink-0">
                                            <i class="ti text-base" :class="'ti-' + contactManage[selEl.type].icon"></i>
                                        </span>
                                        <p class="text-[10px] leading-relaxed text-gray-500"><?= e(__('page_contact_dynamic_source')) ?></p>
                                    </div>
                                    <a :href="contactManage[selEl.type].url" target="_blank" rel="noopener"
                                       class="w-full h-8 rounded border border-emerald-200 bg-white text-emerald-700 hover:bg-emerald-600 hover:text-white text-xs font-medium inline-flex items-center justify-center gap-1.5 transition">
                                        <i class="ti ti-external-link text-sm"></i>
                                        <span x-text="contactManage[selEl.type].label"></span>
                                    </a>
                                </div>
                            </template>

                            <template x-if="selEl && selEl.type === 'contact_cards' && panelTab === 'content'">
                                <div data-testid="blox-contact-cards-editor" class="space-y-3">
                                    <div class="flex items-center justify-between gap-2">
                                        <div class="min-w-0">
                                            <p class="text-xs font-semibold text-gray-700"><?= e(__('setting_contact_cards')) ?></p>
                                            <p class="text-[10px] text-gray-400">
                                                <span x-text="contactCards.length"></span>/4 <?= e(__('contact_cards_unit')) ?>
                                            </p>
                                        </div>
                                        <button type="button" @click="addContactCard()" :disabled="contactCards.length >= 4"
                                                data-testid="blox-contact-card-add"
                                                class="h-7 px-2 rounded border border-blue-200 bg-white text-blue-600 hover:bg-blue-50 disabled:opacity-40 text-[10px] font-medium inline-flex items-center gap-1">
                                            <i class="ti ti-plus text-sm"></i><?= e(__('blox_contact_cards_add')) ?>
                                        </button>
                                    </div>

                                    <template x-if="contactCards.length === 0">
                                        <button type="button" @click="addContactCard()"
                                                class="w-full min-h-20 rounded border border-dashed border-gray-300 text-gray-400 hover:border-blue-300 hover:text-blue-500 text-xs inline-flex flex-col items-center justify-center gap-1.5">
                                            <i class="ti ti-address-book-off text-xl"></i>
                                            <?= e(__('blox_contact_cards_empty')) ?>
                                        </button>
                                    </template>

                                    <div class="space-y-2.5">
                                        <template x-for="(card, cardIndex) in contactCards" :key="card._key">
                                            <div class="rounded border border-gray-200 bg-white overflow-hidden" :data-testid="'blox-contact-card-' + cardIndex">
                                                <div class="h-8 px-2 flex items-center gap-1 border-b border-gray-100 bg-gray-50">
                                                    <span class="w-5 h-5 rounded bg-blue-50 text-blue-600 text-[10px] font-semibold inline-flex items-center justify-center"
                                                          x-text="cardIndex + 1"></span>
                                                    <span class="min-w-0 flex-1 text-[10px] font-medium text-gray-500 truncate"
                                                          x-text="card.label || <?= e($jt('blox_contact_cards_new')) ?>"></span>
                                                    <button type="button" @click="moveContactCard(cardIndex, -1)" :disabled="cardIndex === 0"
                                                            class="w-6 h-6 rounded text-gray-400 hover:text-blue-600 disabled:opacity-25 inline-flex items-center justify-center"
                                                            title="<?= e(__('admin_move')) ?>"><i class="ti ti-arrow-up text-sm"></i></button>
                                                    <button type="button" @click="moveContactCard(cardIndex, 1)" :disabled="cardIndex === contactCards.length - 1"
                                                            class="w-6 h-6 rounded text-gray-400 hover:text-blue-600 disabled:opacity-25 inline-flex items-center justify-center"
                                                            title="<?= e(__('admin_move')) ?>"><i class="ti ti-arrow-down text-sm"></i></button>
                                                    <button type="button" @click="removeContactCard(cardIndex)"
                                                            class="w-6 h-6 rounded text-gray-400 hover:bg-red-50 hover:text-red-600 inline-flex items-center justify-center"
                                                            title="<?= e(__('admin_delete')) ?>"><i class="ti ti-trash text-sm"></i></button>
                                                </div>
                                                <div class="p-2.5 space-y-2">
                                                    <div>
                                                        <label class="block text-[10px] font-medium text-gray-500 mb-1"><?= e(__('contact_icon')) ?></label>
                                                        <div class="flex items-center gap-1.5">
                                                            <span class="w-8 h-8 rounded border border-gray-200 bg-gray-50 text-blue-600 inline-flex items-center justify-center shrink-0">
                                                                <i class="ti text-base" :class="'ti-' + contactCardIcon(card.icon)"></i>
                                                            </span>
                                                            <select x-model="card.icon" @change="contactCardsChanged = true"
                                                                    class="min-w-0 flex-1 border border-gray-200 rounded px-2 py-1.5 text-xs bg-white">
                                                                <template x-for="option in contactCardIconOptions" :key="option.value">
                                                                    <option :value="option.value" x-text="option.label"></option>
                                                                </template>
                                                            </select>
                                                        </div>
                                                    </div>
                                                    <div>
                                                        <label class="block text-[10px] font-medium text-gray-500 mb-1"><?= e(__('label_title')) ?></label>
                                                        <input type="text" x-model="card.label" @input="contactCardsChanged = true" maxlength="80"
                                                               placeholder="<?= e(__('scontact_card_label_ph')) ?>"
                                                               class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs">
                                                    </div>
                                                    <div>
                                                        <div class="flex items-center justify-between gap-2 mb-1">
                                                            <label class="text-[10px] font-medium text-gray-500"><?= e(__('contact_value')) ?></label>
                                                            <button type="button" @click="pickContactCardImage(card)"
                                                                    class="text-[10px] text-blue-500 hover:text-blue-600 inline-flex items-center gap-1">
                                                                <i class="ti ti-photo text-xs"></i><?= e(__('admin_media')) ?>
                                                            </button>
                                                        </div>
                                                        <textarea x-model="card.value" @input="contactCardsChanged = true" maxlength="1000" rows="2"
                                                                  placeholder="<?= e(__('scontact_card_value_ph')) ?>"
                                                                  class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs resize-y"></textarea>
                                                    </div>
                                                </div>
                                            </div>
                                        </template>
                                    </div>

                                    <button type="button" @click="saveContactCards()"
                                            :disabled="contactCardsSaving || !contactCardsChanged"
                                            data-testid="blox-contact-cards-save"
                                            class="w-full h-9 rounded bg-blue-600 hover:bg-blue-500 disabled:bg-gray-200 disabled:text-gray-400 text-white text-xs font-medium inline-flex items-center justify-center gap-1.5 transition">
                                        <i class="ti text-sm" :class="contactCardsSaving ? 'ti-loader-2 animate-spin' : 'ti-device-floppy'"></i>
                                        <span x-text="contactCardsSaving ? <?= e($jt('blox_saving')) ?> : <?= e($jt('blox_contact_cards_save')) ?>"></span>
                                    </button>

                                    <a :href="contactManage.contact_cards.url" target="_blank" rel="noopener"
                                       class="w-full h-8 rounded border border-gray-200 bg-white text-gray-500 hover:border-blue-200 hover:text-blue-600 text-[10px] inline-flex items-center justify-center gap-1.5">
                                        <i class="ti ti-adjustments text-sm"></i><?= e(__('page_contact_manage_cards')) ?>
                                    </a>
                                </div>
                            </template>

                            <template x-if="selEl && selEl.type === 'contact_form' && panelTab === 'content'">
                                <div data-testid="blox-contact-form-editor" class="space-y-3">
                                    <div class="flex items-start gap-2.5 rounded border border-emerald-200 bg-emerald-50/60 p-3">
                                        <span class="w-8 h-8 rounded bg-white border border-emerald-200 text-emerald-600 inline-flex items-center justify-center shrink-0">
                                            <i class="ti ti-forms text-base"></i>
                                        </span>
                                        <div class="min-w-0 flex-1">
                                            <p class="text-xs font-semibold text-gray-700"><?= e(__('blox_contact_form_editor_title')) ?></p>
                                            <p class="mt-0.5 text-[10px] leading-relaxed text-gray-500"><?= e(__('blox_contact_form_editor_desc')) ?></p>
                                        </div>
                                    </div>

                                    <template x-if="!contactFormCanEdit">
                                        <div class="rounded border border-amber-200 bg-amber-50 p-3 text-[10px] leading-relaxed text-amber-700">
                                            <?= e(__('blox_contact_form_permission')) ?>
                                        </div>
                                    </template>

                                    <template x-if="contactFormCanEdit && !contactFormVisual">
                                        <div class="rounded border border-amber-200 bg-amber-50 p-3 space-y-2">
                                            <p class="text-[10px] leading-relaxed text-amber-700"><?= e(__('blox_contact_form_advanced_locked')) ?></p>
                                            <a :href="contactManage.contact_form.url" target="_blank" rel="noopener"
                                               class="w-full h-8 rounded border border-amber-200 bg-white text-amber-700 hover:bg-amber-100 text-[10px] font-medium inline-flex items-center justify-center gap-1.5">
                                                <i class="ti ti-external-link text-sm"></i><?= e(__('page_contact_manage_form')) ?>
                                            </a>
                                        </div>
                                    </template>

                                    <template x-if="contactFormCanEdit && contactFormVisual">
                                        <div class="space-y-3">
                                            <div class="space-y-2">
                                                <div>
                                                    <label class="block text-[10px] font-medium text-gray-500 mb-1"><?= e(__('setting_contact_form_title')) ?></label>
                                                    <input type="text" data-testid="blox-contact-form-title" x-model="contactForm.title" @input="contactFormChanged = true" maxlength="100"
                                                           class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs">
                                                </div>
                                                <div>
                                                    <label class="block text-[10px] font-medium text-gray-500 mb-1"><?= e(__('setting_contact_form_desc')) ?></label>
                                                    <textarea data-testid="blox-contact-form-description" x-model="contactForm.description" @input="contactFormChanged = true" maxlength="1000" rows="2"
                                                              class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs resize-y"></textarea>
                                                </div>
                                            </div>

                                            <div class="flex items-center justify-between gap-2 pt-1 border-t border-gray-100">
                                                <div>
                                                    <p class="text-[10px] font-semibold text-gray-600"><?= e(__('setting_contact_form_fields')) ?></p>
                                                    <p class="text-[9px] text-gray-400"><span x-text="contactForm.fields.length"></span>/12</p>
                                                </div>
                                                <button type="button" @click="addContactFormField()" :disabled="contactForm.fields.length >= 12"
                                                        data-testid="blox-contact-form-field-add"
                                                        class="h-7 px-2 rounded border border-blue-200 bg-white text-blue-600 hover:bg-blue-50 disabled:opacity-40 text-[10px] font-medium inline-flex items-center gap-1">
                                                    <i class="ti ti-plus text-sm"></i><?= e(__('blox_contact_form_add_field')) ?>
                                                </button>
                                            </div>

                                            <div class="space-y-2.5">
                                                <template x-for="(field, fieldIndex) in contactForm.fields" :key="field._key">
                                                    <div class="rounded border border-gray-200 bg-white overflow-hidden" :data-testid="'blox-contact-form-field-' + fieldIndex">
                                                        <div class="h-8 px-2 flex items-center gap-1 border-b border-gray-100 bg-gray-50">
                                                            <span class="w-5 h-5 rounded bg-emerald-50 text-emerald-600 text-[10px] font-semibold inline-flex items-center justify-center" x-text="fieldIndex + 1"></span>
                                                            <span class="min-w-0 flex-1 text-[10px] font-medium text-gray-500 truncate" x-text="field.label || contactFormText.newField"></span>
                                                            <span class="text-[9px]" :class="field.enabled ? 'text-emerald-600' : 'text-gray-400'" x-text="field.enabled ? <?= e($jt('status_enabled')) ?> : <?= e($jt('status_disabled')) ?>"></span>
                                                            <button type="button" @click="moveContactFormField(fieldIndex, -1)" :disabled="fieldIndex === 0"
                                                                    class="w-6 h-6 rounded text-gray-400 hover:text-blue-600 disabled:opacity-25 inline-flex items-center justify-center"
                                                                    title="<?= e(__('admin_move')) ?>"><i class="ti ti-arrow-up text-sm"></i></button>
                                                            <button type="button" @click="moveContactFormField(fieldIndex, 1)" :disabled="fieldIndex === contactForm.fields.length - 1"
                                                                    class="w-6 h-6 rounded text-gray-400 hover:text-blue-600 disabled:opacity-25 inline-flex items-center justify-center"
                                                                    title="<?= e(__('admin_move')) ?>"><i class="ti ti-arrow-down text-sm"></i></button>
                                                            <button type="button" @click="removeContactFormField(fieldIndex)"
                                                                    class="w-6 h-6 rounded text-gray-400 hover:bg-red-50 hover:text-red-600 inline-flex items-center justify-center"
                                                                    title="<?= e(__('admin_delete')) ?>"><i class="ti ti-trash text-sm"></i></button>
                                                        </div>
                                                        <div class="p-2.5 space-y-2">
                                                            <div class="grid grid-cols-2 gap-2">
                                                                <div>
                                                                    <label class="block text-[10px] font-medium text-gray-500 mb-1"><?= e(__('label_title')) ?></label>
                                                                    <input type="text" data-testid="blox-contact-field-label" x-model="field.label" @input="contactFormChanged = true" maxlength="80"
                                                                           class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs">
                                                                </div>
                                                                <div>
                                                                    <label class="block text-[10px] font-medium text-gray-500 mb-1"><?= e(__('blox_contact_form_key')) ?></label>
                                                                    <input type="text" data-testid="blox-contact-field-key" x-model="field.key" @input="contactFormChanged = true" maxlength="40" spellcheck="false"
                                                                           class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs font-mono">
                                                                </div>
                                                            </div>
                                                            <div>
                                                                <label class="block text-[10px] font-medium text-gray-500 mb-1"><?= e(__('admin_type')) ?></label>
                                                                <select x-model="field.type" @change="contactFormChanged = true"
                                                                        class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs bg-white">
                                                                    <template x-for="option in contactFormFieldTypes" :key="option.value">
                                                                        <option :value="option.value" x-text="option.label"></option>
                                                                    </template>
                                                                </select>
                                                            </div>
                                                            <div>
                                                                <label class="block text-[10px] font-medium text-gray-500 mb-1"><?= e(__('blox_contact_form_placeholder')) ?></label>
                                                                <input type="text" data-testid="blox-contact-field-placeholder" x-model="field.placeholder" @input="contactFormChanged = true" maxlength="160"
                                                                       class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs">
                                                            </div>
                                                            <div class="grid grid-cols-2 gap-2">
                                                                <button type="button" role="switch" :aria-checked="field.required" @click="field.required = !field.required; contactFormChanged = true"
                                                                        class="h-8 px-2 rounded border text-[10px] inline-flex items-center justify-between gap-2"
                                                                        :class="field.required ? 'border-blue-200 bg-blue-50 text-blue-700' : 'border-gray-200 bg-white text-gray-500'">
                                                                    <span><?= e(__('required')) ?></span>
                                                                    <i class="ti text-sm" :class="field.required ? 'ti-toggle-right' : 'ti-toggle-left'"></i>
                                                                </button>
                                                                <button type="button" role="switch" :aria-checked="field.enabled" @click="field.enabled = !field.enabled; contactFormChanged = true"
                                                                        class="h-8 px-2 rounded border text-[10px] inline-flex items-center justify-between gap-2"
                                                                        :class="field.enabled ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-gray-200 bg-white text-gray-500'">
                                                                    <span><?= e(__('status_enabled')) ?></span>
                                                                    <i class="ti text-sm" :class="field.enabled ? 'ti-toggle-right' : 'ti-toggle-left'"></i>
                                                                </button>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </template>
                                            </div>

                                            <div class="space-y-2 pt-1 border-t border-gray-100">
                                                <div>
                                                    <label class="block text-[10px] font-medium text-gray-500 mb-1"><?= e(__('setting_contact_form_success')) ?></label>
                                                    <input type="text" data-testid="blox-contact-form-success" x-model="contactForm.success_message" @input="contactFormChanged = true" maxlength="255"
                                                           class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs">
                                                </div>
                                                <button type="button" role="switch" :aria-checked="contactForm.captcha" @click="contactForm.captcha = !contactForm.captcha; contactFormChanged = true"
                                                        class="w-full h-8 px-2 rounded border text-[10px] inline-flex items-center justify-between gap-2"
                                                        :class="contactForm.captcha ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-gray-200 bg-white text-gray-500'">
                                                    <span><?= e(__('fd_enable_captcha')) ?></span>
                                                    <i class="ti text-sm" :class="contactForm.captcha ? 'ti-toggle-right' : 'ti-toggle-left'"></i>
                                                </button>
                                            </div>

                                            <button type="button" @click="saveContactForm()" :disabled="contactFormSaving || !contactFormChanged"
                                                    data-testid="blox-contact-form-save"
                                                    class="w-full h-9 rounded bg-blue-600 hover:bg-blue-500 disabled:bg-gray-200 disabled:text-gray-400 text-white text-xs font-medium inline-flex items-center justify-center gap-1.5 transition">
                                                <i class="ti text-sm" :class="contactFormSaving ? 'ti-loader-2 animate-spin' : 'ti-device-floppy'"></i>
                                                <span x-text="contactFormSaving ? <?= e($jt('blox_saving')) ?> : <?= e($jt('blox_contact_form_save')) ?>"></span>
                                            </button>

                                            <a :href="contactManage.contact_form.url" target="_blank" rel="noopener"
                                               class="w-full h-8 rounded border border-gray-200 bg-white text-gray-500 hover:border-blue-200 hover:text-blue-600 text-[10px] inline-flex items-center justify-center gap-1.5">
                                                <i class="ti ti-adjustments text-sm"></i><?= e(__('page_contact_manage_form')) ?>
                                            </a>
                                        </div>
                                    </template>
                                </div>
                            </template>

                            <?php require __DIR__ . '/source-link.php'; ?>
                            <?php require __DIR__ . '/partners-manager.php'; ?>
                            <?php if ($isHomeBlox): require __DIR__ . '/home-product-manager.php'; endif; ?>
                            <template x-if="selEl && selEl.type === 'home-block' && panelTab === 'content' && !isManualHomeProductSelection()">
                                <div class="rounded border border-blue-200 bg-blue-50/60 p-3">
                                    <div class="flex items-start gap-3">
                                        <span class="w-9 h-9 rounded bg-white border border-blue-200 text-blue-600 inline-flex items-center justify-center shrink-0">
                                            <i class="ti text-lg" :class="'ti-' + homeBlockSourceIcon()"></i>
                                        </span>
                                        <div class="min-w-0 flex-1">
                                            <div class="flex items-center gap-2">
                                                <p class="text-xs font-semibold text-gray-700 truncate" x-text="homeBlockSourceLabel()"></p>
                                                <span class="text-[9px] px-1.5 py-0.5 rounded border"
                                                      :class="selEl.data.enabled !== false ? 'border-emerald-200 bg-emerald-50 text-emerald-600' : 'border-gray-200 bg-white text-gray-400'"
                                                      x-text="selEl.data.enabled === false ? homeDynamicText.disabled : ((hasCustomBannerItems() || (isPartnersBlock() && selEl.data.partners_custom)) ? homeDynamicText.customItems : homeDynamicText.liveData)"></span>
                                            </div>
                                            <p class="mt-1 text-[10px] text-gray-500 leading-relaxed" x-text="homeBlockSummary()"></p>
                                        </div>
                                    </div>
                                </div>
                            </template>

                            <template x-if="homeMode && selEl && selEl.type === 'home-block' && String((selEl.data || {}).block_type || '') === 'about' && panelTab === 'content'">
                                <button type="button" @click="convertHomeAbout()" :disabled="convertingHomeAbout"
                                        data-testid="blox-convert-about" class="w-full px-3 py-2 rounded border border-blue-200 text-blue-600 text-xs">
                                    <?= e(__('blox_about_convert_standard')) ?>
                                </button>
                            </template>
                            <template x-if="selEl && selectedHomeColumn && !selectedHomeField && selEl.type === 'home-block' && String((selEl.data || {}).block_type || '') === 'about' && panelTab === 'content'">
                                <div data-home-column-editor class="rounded border border-cyan-200 bg-cyan-50/60 p-3">
                                    <div class="flex items-center gap-2">
                                        <span class="w-8 h-8 rounded bg-white border border-cyan-200 text-cyan-600 inline-flex items-center justify-center shrink-0">
                                            <i class="ti ti-columns-2 text-base"></i>
                                        </span>
                                        <div class="min-w-0 flex-1">
                                            <p class="text-xs font-semibold text-gray-700 truncate" x-text="selectedHomeColumnLabel()"></p>
                                            <p class="mt-0.5 text-[10px] text-gray-400" x-text="homeGroupSpanLabel(selEl, {key: selectedHomeColumn})"></p>
                                        </div>
                                        <button type="button" @click="swapAboutColumns()"
                                                :title="homeDynamicText.swapColumns"
                                                class="w-8 h-8 rounded border border-cyan-200 bg-white text-cyan-600 hover:bg-blue-600 hover:text-white inline-flex items-center justify-center transition">
                                            <i class="ti ti-arrows-exchange text-base"></i>
                                        </button>
                                    </div>
                                </div>
                            </template>

                            <template x-if="isCustomHomeBlock(selEl) && (customHomeColumnGroups(selEl).length || customFaqRepeaters(selEl).length) && panelTab === 'content'">
                                <div data-custom-home-columns data-testid="blox-custom-columns" class="rounded border border-cyan-200 bg-cyan-50/40 p-2.5 space-y-1.5">
                                    <div class="flex items-center justify-between gap-2 px-1">
                                        <p class="text-[10px] font-semibold uppercase text-cyan-700"><?= e(__('blox_home_custom_columns')) ?></p>
                                        <template x-if="customFaqRepeaters(selEl).length">
                                            <div class="flex items-center gap-1">
                                                <button type="button"
                                                        x-show="customFaqIsCustomized(selEl, customFaqRepeaters(selEl)[0])"
                                                        @click="restoreCustomFaq(customFaqRepeaters(selEl)[0].key)"
                                                        data-testid="blox-faq-restore"
                                                        :title="homeDynamicText.faqRestore"
                                                        class="w-7 h-7 rounded border border-cyan-200 bg-white text-cyan-600 hover:bg-cyan-50 inline-flex items-center justify-center">
                                                    <i class="ti ti-history text-sm"></i>
                                                </button>
                                                <button type="button"
                                                        @click="addCustomFaqItem(customFaqRepeaters(selEl)[0].key)"
                                                        data-testid="blox-faq-add"
                                                        class="h-7 px-2 rounded border border-cyan-200 bg-white text-[10px] font-medium text-cyan-700 hover:bg-cyan-50 inline-flex items-center gap-1">
                                                    <i class="ti ti-plus text-sm"></i>
                                                    <span x-text="homeDynamicText.faqAdd"></span>
                                                </button>
                                            </div>
                                        </template>
                                        <template x-if="customColumnRepeaters(selEl).length">
                                            <div class="flex items-center gap-1">
                                                <button type="button"
                                                        x-show="customColumnIsCustomized(selEl, customColumnRepeaters(selEl)[0])"
                                                        @click="restoreCustomColumns(customColumnRepeaters(selEl)[0].key)"
                                                        data-testid="blox-plan-restore"
                                                        :title="homeDynamicText.planRestore"
                                                        :aria-label="homeDynamicText.planRestore"
                                                        class="w-7 h-7 rounded border border-cyan-200 bg-white text-cyan-600 hover:bg-cyan-50 inline-flex items-center justify-center">
                                                    <i class="ti ti-history text-sm"></i>
                                                </button>
                                                <button type="button"
                                                        @click="duplicateCustomColumn(null, customColumnRepeaters(selEl)[0].key)"
                                                        data-testid="blox-plan-add"
                                                        class="h-7 px-2 rounded border border-cyan-200 bg-white text-[10px] font-medium text-cyan-700 hover:bg-cyan-50 inline-flex items-center gap-1">
                                                    <i class="ti ti-plus text-sm"></i>
                                                    <span x-text="homeDynamicText.planAdd"></span>
                                                </button>
                                            </div>
                                        </template>
                                    </div>
                                    <template x-for="group in customHomeColumnGroups(selEl)" :key="group.key">
                                        <div class="rounded border border-cyan-100 bg-white overflow-hidden">
                                            <div class="flex items-stretch">
                                                <button type="button" @click="selectCustomHomeGroup(group)"
                                                        :data-testid="'blox-custom-column-' + group.key"
                                                        class="min-w-0 flex-1 flex items-center gap-2 px-2.5 py-2 text-left transition"
                                                        :class="selectedHomeColumn === group.key ? 'bg-cyan-50 text-cyan-700' : 'text-gray-600 hover:bg-gray-50'">
                                                    <i class="ti text-sm shrink-0" :class="'ti-' + (group.icon || 'columns-1')"></i>
                                                    <span class="min-w-0 flex-1 text-xs font-medium truncate" x-text="group.displayLabel"></span>
                                                    <i class="ti text-xs" :class="selectedHomeColumn === group.key ? 'ti-chevron-up' : 'ti-chevron-down'"></i>
                                                </button>
                                                <button type="button" x-show="group.faqRepeaterKey"
                                                        @click.stop="moveCustomFaqItem(group, -1)"
                                                        :disabled="!customFaqCanMove(group, -1)"
                                                        data-testid="blox-faq-move-up"
                                                        title="<?= e(__('blox_ctx_move_up')) ?>"
                                                        aria-label="<?= e(__('blox_ctx_move_up')) ?>"
                                                        class="w-8 border-l border-cyan-100 text-gray-400 hover:bg-cyan-50 hover:text-cyan-700 disabled:cursor-not-allowed disabled:text-gray-200 disabled:hover:bg-white inline-flex items-center justify-center shrink-0">
                                                    <i class="ti ti-arrow-up text-sm"></i>
                                                </button>
                                                <button type="button" x-show="group.faqRepeaterKey"
                                                        @click.stop="moveCustomFaqItem(group, 1)"
                                                        :disabled="!customFaqCanMove(group, 1)"
                                                        data-testid="blox-faq-move-down"
                                                        title="<?= e(__('blox_ctx_move_down')) ?>"
                                                        aria-label="<?= e(__('blox_ctx_move_down')) ?>"
                                                        class="w-8 border-l border-cyan-100 text-gray-400 hover:bg-cyan-50 hover:text-cyan-700 disabled:cursor-not-allowed disabled:text-gray-200 disabled:hover:bg-white inline-flex items-center justify-center shrink-0">
                                                    <i class="ti ti-arrow-down text-sm"></i>
                                                </button>
                                                <button type="button" x-show="group.faqRepeaterKey"
                                                        @click.stop="deleteCustomFaqItem(group)"
                                                        data-testid="blox-faq-delete"
                                                        :title="homeDynamicText.faqDelete"
                                                        :aria-label="homeDynamicText.faqDelete"
                                                        class="w-8 border-l border-cyan-100 text-gray-400 hover:bg-red-50 hover:text-red-600 inline-flex items-center justify-center shrink-0">
                                                    <i class="ti ti-trash text-sm"></i>
                                                </button>
                                                <button type="button" x-show="group.columnRepeaterKey"
                                                        @click.stop="moveCustomColumn(group, -1)"
                                                        :disabled="!customColumnCanMove(group, -1)"
                                                        data-testid="blox-plan-move-up"
                                                        title="<?= e(__('blox_ctx_move_up')) ?>"
                                                        aria-label="<?= e(__('blox_ctx_move_up')) ?>"
                                                        class="w-8 border-l border-cyan-100 text-gray-400 hover:bg-cyan-50 hover:text-cyan-700 disabled:cursor-not-allowed disabled:text-gray-200 disabled:hover:bg-white inline-flex items-center justify-center shrink-0">
                                                    <i class="ti ti-arrow-up text-sm"></i>
                                                </button>
                                                <button type="button" x-show="group.columnRepeaterKey"
                                                        @click.stop="moveCustomColumn(group, 1)"
                                                        :disabled="!customColumnCanMove(group, 1)"
                                                        data-testid="blox-plan-move-down"
                                                        title="<?= e(__('blox_ctx_move_down')) ?>"
                                                        aria-label="<?= e(__('blox_ctx_move_down')) ?>"
                                                        class="w-8 border-l border-cyan-100 text-gray-400 hover:bg-cyan-50 hover:text-cyan-700 disabled:cursor-not-allowed disabled:text-gray-200 disabled:hover:bg-white inline-flex items-center justify-center shrink-0">
                                                    <i class="ti ti-arrow-down text-sm"></i>
                                                </button>
                                                <button type="button" x-show="group.columnRepeaterKey"
                                                        @click.stop="duplicateCustomColumn(group)"
                                                        data-testid="blox-plan-duplicate"
                                                        :title="homeDynamicText.planDuplicate"
                                                        :aria-label="homeDynamicText.planDuplicate"
                                                        class="w-8 border-l border-cyan-100 text-gray-400 hover:bg-cyan-50 hover:text-cyan-700 inline-flex items-center justify-center shrink-0">
                                                    <i class="ti ti-copy text-sm"></i>
                                                </button>
                                                <button type="button" x-show="group.columnRepeaterKey"
                                                        @click.stop="deleteCustomColumn(group)"
                                                        data-testid="blox-plan-delete"
                                                        :title="homeDynamicText.planDelete"
                                                        :aria-label="homeDynamicText.planDelete"
                                                        class="w-8 border-l border-cyan-100 text-gray-400 hover:bg-red-50 hover:text-red-600 inline-flex items-center justify-center shrink-0">
                                                    <i class="ti ti-trash text-sm"></i>
                                                </button>
                                            </div>
                                            <div x-show="selectedHomeColumn === group.key" x-collapse class="border-t border-cyan-100 p-1">
                                                <template x-for="field in group.fields" :key="field.key">
                                                    <button type="button" @click="selectHomeField(selectedPath(), field.key)"
                                                            data-testid="blox-custom-field" :data-home-custom-field="field.key"
                                                            class="w-full flex items-center gap-2 rounded px-2 py-1.5 text-left transition"
                                                            :class="selectedHomeField === field.key ? 'bg-blue-50 text-blue-700' : 'text-gray-500 hover:bg-gray-50 hover:text-gray-700'">
                                                        <i class="ti text-xs shrink-0" :class="'ti-' + field.icon"></i>
                                                        <span class="min-w-0 flex-1 text-[11px] truncate" x-text="field.label"></span>
                                                    </button>
                                                </template>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </template>

                            <template x-if="selectedHomeFieldDefinition() && selectedHomeField.indexOf('.') !== -1 && panelTab === 'content'">
                                <div data-home-field-editor class="rounded border border-cyan-200 bg-cyan-50/60 p-3 space-y-3">
                                    <div class="flex items-start gap-2">
                                        <span class="w-8 h-8 rounded bg-white border border-cyan-200 text-cyan-600 inline-flex items-center justify-center shrink-0">
                                            <i class="ti text-base" :class="'ti-' + selectedHomeFieldDefinition().icon"></i>
                                        </span>
                                        <div class="min-w-0 flex-1">
                                            <p class="text-xs font-semibold text-gray-700" x-text="selectedHomeFieldDefinition().label"></p>
                                            <p class="mt-0.5 text-[10px] text-gray-400" x-text="selectedHomeFieldDefinition().groupLabel"></p>
                                        </div>
                                        <span x-show="selectedHomeFieldInherited()" class="text-[9px] px-1.5 py-0.5 rounded border border-cyan-200 bg-white text-cyan-600"
                                              x-text="homeDynamicText.inherit"></span>
                                        <button type="button"
                                                data-testid="blox-custom-field-reset"
                                                x-show="!selectedHomeFieldInherited() && !selectedCustomStructuralField() && selectedHomeField.indexOf('custom_overrides.') === 0"
                                                @click="resetSelectedCustomHomeField()"
                                                :title="homeDynamicText.inherit"
                                                class="w-7 h-7 rounded border border-cyan-200 bg-white text-cyan-600 hover:bg-cyan-50 inline-flex items-center justify-center shrink-0">
                                            <i class="ti ti-history text-sm"></i>
                                        </button>
                                    </div>
                                    <template x-if="selectedHomeFieldDefinition().control === 'icon'">
                                        <div class="space-y-2" data-home-icon-library>
                                            <div class="flex items-center gap-2">
                                                <span class="w-10 h-10 rounded border border-cyan-200 bg-white text-cyan-600 inline-flex items-center justify-center shrink-0">
                                                    <i class="text-xl" :class="iconClass(selectedHomeFieldValue())"></i>
                                                </span>
                                                <input type="text" :value="selectedHomeFieldValue()"
                                                       @input="setSelectedHomeFieldValue($event.target.value)"
                                                       :placeholder="selectedHomeFieldDefinition().label"
                                                       class="min-w-0 flex-1 border border-cyan-200 bg-white rounded px-2.5 py-2 text-sm">
                                                <button type="button"
                                                        @click="toggleIconPicker('home:' + selectedHomeField, selectedHomeFieldValue())"
                                                        class="shrink-0 h-9 px-2.5 rounded border border-cyan-200 bg-white text-xs text-cyan-600 hover:border-cyan-300 hover:bg-cyan-50 hover:text-cyan-700 transition"
                                                        x-text="iconPick === ('home:' + selectedHomeField) ? homeDynamicText.iconLibraryClose : homeDynamicText.iconLibrary"></button>
                                            </div>
                                            <div>
                                                <p class="mb-1.5 text-[10px] font-medium text-gray-500" x-text="homeDynamicText.iconRecommended"></p>
                                                <div class="grid grid-cols-6 gap-1.5 max-h-32 overflow-y-auto blox-scroll">
                                                    <template x-for="icon in selectedHomeFieldDefinition().options || []" :key="'recommended-' + icon">
                                                        <button type="button" @click="setSelectedHomeFieldValue(icon)"
                                                                :title="icon"
                                                                class="h-9 rounded border inline-flex items-center justify-center transition"
                                                                :class="selectedHomeFieldValue() === icon ? 'border-cyan-500 bg-cyan-500 text-white' : 'border-gray-200 bg-white text-gray-500 hover:border-cyan-300 hover:text-cyan-600'">
                                                            <i class="text-lg" :class="iconClass(icon)"></i>
                                                        </button>
                                                    </template>
                                                </div>
                                            </div>
                                            <div x-show="iconPick === ('home:' + selectedHomeField)" x-cloak
                                                 class="rounded border border-cyan-200 bg-white p-2">
                                                <div class="grid grid-cols-2 gap-1 mb-2" role="group" aria-label="Icon library">
                                                    <button type="button" @click="setIconProvider('tabler')" data-testid="blox-home-icon-provider-tabler"
                                                            class="h-7 rounded border text-[10px] font-medium transition"
                                                            :class="iconProvider === 'tabler' ? 'border-blue-500 bg-blue-500 text-white' : 'border-gray-200 text-gray-600 hover:border-blue-300'">Tabler</button>
                                                    <button type="button" @click="setIconProvider('bootstrap')" data-testid="blox-home-icon-provider-bootstrap"
                                                            class="h-7 rounded border text-[10px] font-medium transition"
                                                            :class="iconProvider === 'bootstrap' ? 'border-blue-500 bg-blue-500 text-white' : 'border-gray-200 text-gray-600 hover:border-blue-300'">Bootstrap</button>
                                                    <template x-for="set in iconSets" :key="'icon-set-' + set.prefix">
                                                        <button type="button" @click="setIconProvider(set.prefix)" :data-testid="'blox-home-icon-provider-' + set.prefix"
                                                                class="h-7 rounded border text-[10px] font-medium transition truncate px-1"
                                                                :class="iconProvider === set.prefix ? 'border-blue-500 bg-blue-500 text-white' : 'border-gray-200 text-gray-600 hover:border-blue-300'"
                                                                x-text="set.label"></button>
                                                    </template>
                                                </div>
                                                <input type="text" x-model="iconQuery"
                                                       :placeholder="homeDynamicText.iconSearch"
                                                       class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs mb-2">
                                                <div class="grid grid-cols-6 gap-1 max-h-48 overflow-y-auto blox-scroll">
                                                    <template x-for="icon in iconMatches()" :key="'library-' + icon">
                                                        <button type="button" @click="setSelectedHomeFieldValue(icon)"
                                                                :title="icon"
                                                                class="h-8 rounded border inline-flex items-center justify-center transition"
                                                                :class="selectedHomeFieldValue() === icon ? 'border-blue-500 bg-blue-500 text-white' : 'border-gray-200 bg-white text-gray-600 hover:border-blue-400 hover:text-blue-600'">
                                                            <i class="text-base" :class="iconClass(icon)"></i>
                                                        </button>
                                                    </template>
                                                </div>
                                                <p class="mt-1.5 text-[10px] text-gray-400" x-text="iconHint()"></p>
                                            </div>
                                        </div>
                                    </template>
                                    <template x-if="selectedHomeFieldDefinition().control === 'textarea'">
                                        <textarea rows="4" :value="selectedHomeFieldValue()"
                                                  @input="setSelectedHomeFieldValue($event.target.value)"
                                                  class="w-full border border-cyan-200 bg-white rounded px-2.5 py-2 text-sm"></textarea>
                                    </template>
                                    <template x-if="selectedHomeFieldDefinition().control === 'faq_answer'">
                                        <div data-testid="blox-home-faq-answer">
                                            <template x-for="fieldKey in [selEl.id + ':' + selectedHomeField]" :key="fieldKey">
                                                <?php $compactRichtextHomeFaq = true; require __DIR__ . '/compact-richtext.php'; $compactRichtextHomeFaq = false; ?>
                                            </template>
                                        </div>
                                    </template>
                                    <template x-if="selectedHomeFieldDefinition().control === 'richtext'">
                                        <div class="space-y-2">
                                            <button type="button"
                                                    @click="openRte(() => String(selectedHomeFieldValue() || ''), v => setSelectedHomeFieldValue(v))"
                                                    class="w-full inline-flex items-center justify-center gap-1.5 text-sm text-white bg-blue-600 hover:bg-blue-500 rounded py-2 transition">
                                                <i class="ti ti-edit text-base"></i><?= __('blox_edit_content') ?>
                                            </button>
                                            <p class="text-xs text-gray-500 bg-white border border-cyan-100 rounded px-2 py-1.5 leading-relaxed break-words"
                                               x-text="(String(selectedHomeFieldValue() || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim() || <?= e($jt('blox_no_content_yet')) ?>).slice(0, 100)"></p>
                                        </div>
                                    </template>
                                    <template x-if="selectedHomeFieldDefinition().control === 'color'">
                                        <button type="button"
                                                @click="openEditorColorPicker($event, 'home-' + selectedHomeFieldDefinition().key, selectedHomeFieldDefinition().label, selectedHomeFieldValue(), '#ffffff', true, value => setSelectedHomeFieldValue(value))"
                                                class="flex h-10 w-full items-center gap-2 rounded border border-cyan-200 bg-white px-2 text-left hover:border-cyan-400 focus:outline-none focus:ring-2 focus:ring-cyan-100">
                                            <span class="h-7 w-9 shrink-0 rounded border border-black/10" :style="'background:' + colorFieldPreview(selectedHomeFieldValue(), '#ffffff')"></span>
                                            <span class="min-w-0 flex-1 truncate text-sm text-gray-700" x-text="colorFieldLabel(selectedHomeFieldValue(), <?= e($jt('blox_empty_default')) ?>)"></span>
                                            <i class="ti ti-chevron-down text-sm text-gray-400"></i>
                                        </button>
                                    </template>
                                    <template x-if="selectedHomeFieldDefinition().control === 'url'">
                                        <div class="mb-1 flex justify-end">
                                            <?php $linkPickerId = "'home-field-' + selectedHomeFieldDefinition().key"; $linkPickerSet = 'url => setSelectedHomeFieldValue(url)'; require __DIR__ . '/link-picker.php'; ?>
                                        </div>
                                    </template>
                                    <template x-if="selectedHomeFieldDefinition().control === 'text' || selectedHomeFieldDefinition().control === 'url'">
                                        <input type="text" :value="selectedHomeFieldValue()"
                                               @input="setSelectedHomeFieldValue($event.target.value)"
                                               :placeholder="selectedHomeFieldDefinition().control === 'url' ? '/contact.html' : ''"
                                               class="w-full border border-cyan-200 bg-white rounded px-2.5 py-2 text-sm">
                                    </template>
                                </div>
                            </template>

                            <?php require __DIR__ . '/banner-manager.php'; ?>

                            <?php // 动态循环模板面板由 yikai-builder 作者端模块输出 ?>
                            <?php if (function_exists('do_action')) do_action('blox_editor_panel', 'element_loop_template'); ?>

                            <template x-if="processHost() && panelTab === 'content'">
                                <div class="overflow-hidden rounded-lg border border-gray-200 bg-white" data-testid="blox-process-manager">
                                    <div class="flex items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-3 py-2.5">
                                        <span class="inline-flex min-w-0 items-center gap-1.5 text-xs font-semibold text-gray-700">
                                            <i class="ti ti-route text-sm text-blue-600"></i>
                                            <span x-text="processText.title"></span>
                                            <span class="text-[10px] font-normal text-gray-400" x-text="processItems().length"></span>
                                        </span>
                                        <button type="button" @click="renumberProcessItems()" :title="processText.renumber" :aria-label="processText.renumber"
                                                data-testid="blox-process-renumber"
                                                class="h-7 w-7 rounded border border-gray-200 bg-white text-gray-500 hover:border-blue-300 hover:text-blue-600 inline-flex items-center justify-center">
                                            <i class="ti ti-list-numbers text-sm"></i>
                                        </button>
                                    </div>
                                    <div class="divide-y divide-gray-100" data-testid="blox-process-items">
                                        <template x-for="(item, pi) in processItems()" :key="item.id">
                                            <div class="px-3 py-3 transition" :class="selectedSubEi === pi ? 'bg-blue-50/60' : ''"
                                                 data-testid="blox-process-item" :data-process-index="pi">
                                                <div class="mb-2 flex items-center gap-2">
                                                    <button type="button" @click="selectProcessItem(pi)" :title="processText.iconSettings"
                                                            class="h-8 w-8 shrink-0 rounded border border-gray-200 bg-white text-blue-600 hover:border-blue-300 inline-flex items-center justify-center">
                                                        <i :class="iconClass((item.data || {}).icon || 'route')" class="text-base"></i>
                                                    </button>
                                                    <input type="text" x-model.debounce.300ms="item.data.number" @focus="selectProcessItem(pi)"
                                                           :aria-label="processText.number" :title="processText.number" maxlength="12"
                                                           class="h-8 w-12 shrink-0 rounded border border-gray-200 bg-white px-2 text-center text-xs font-semibold text-blue-600 focus:border-blue-400 focus:outline-none">
                                                    <input type="text" x-model.debounce.300ms="item.data.title" @focus="selectProcessItem(pi)"
                                                           :aria-label="processText.stepTitle" :placeholder="processText.stepTitle" maxlength="120"
                                                           class="h-8 min-w-0 flex-1 rounded border border-gray-200 bg-white px-2.5 text-xs font-medium text-gray-800 focus:border-blue-400 focus:outline-none">
                                                </div>
                                                <textarea x-model.debounce.300ms="item.data.text" @focus="selectProcessItem(pi)"
                                                          :aria-label="processText.description" :placeholder="processText.description" rows="2" maxlength="500"
                                                          class="block w-full resize-y rounded border border-gray-200 bg-white px-2.5 py-2 text-xs leading-relaxed text-gray-600 focus:border-blue-400 focus:outline-none"></textarea>
                                                <div class="mt-2 flex items-center justify-end gap-1">
                                                    <button type="button" @click.stop="moveProcessItem(pi, -1)" :disabled="pi === 0"
                                                            :title="ctxText.moveUp" :aria-label="ctxText.moveUp"
                                                            class="h-7 w-7 rounded text-gray-400 hover:bg-white hover:text-blue-600 disabled:opacity-25 inline-flex items-center justify-center">
                                                        <i class="ti ti-arrow-up text-sm"></i>
                                                    </button>
                                                    <button type="button" @click.stop="moveProcessItem(pi, 1)" :disabled="pi === processItems().length - 1"
                                                            :title="ctxText.moveDown" :aria-label="ctxText.moveDown"
                                                            class="h-7 w-7 rounded text-gray-400 hover:bg-white hover:text-blue-600 disabled:opacity-25 inline-flex items-center justify-center">
                                                        <i class="ti ti-arrow-down text-sm"></i>
                                                    </button>
                                                    <button type="button" @click.stop="duplicateProcessItem(pi)" :title="processText.duplicate" :aria-label="processText.duplicate"
                                                            class="h-7 w-7 rounded text-gray-400 hover:bg-white hover:text-blue-600 inline-flex items-center justify-center">
                                                        <i class="ti ti-copy text-sm"></i>
                                                    </button>
                                                    <button type="button" @click.stop="deleteProcessItem(pi)" :disabled="processItems().length <= 1"
                                                            :title="ctxText.deleteItem" :aria-label="ctxText.deleteItem"
                                                            class="h-7 w-7 rounded text-gray-400 hover:bg-red-50 hover:text-red-600 disabled:opacity-25 inline-flex items-center justify-center">
                                                        <i class="ti ti-trash text-sm"></i>
                                                    </button>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                    <div class="border-t border-gray-200 bg-gray-50 p-2.5">
                                        <button type="button" @click="addProcessItem()" :disabled="processItems().length >= 20"
                                                data-testid="blox-process-add"
                                                class="h-8 w-full rounded border border-blue-200 bg-white text-xs font-medium text-blue-600 hover:border-blue-400 disabled:opacity-40 inline-flex items-center justify-center gap-1.5">
                                            <i class="ti ti-plus text-sm"></i><span x-text="processText.add"></span>
                                        </button>
                                    </div>
                                </div>
                            </template>

                            <template x-if="isSelectedContainerEl() && elementStyleTab()">
                                <div class="space-y-4">
                                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                                        <div class="flex items-center justify-between mb-2">
                                            <span class="text-xs font-medium text-gray-600"><?= __('blox_layout_preview') ?></span>
                                            <span class="text-[10px] text-gray-400" x-text="<?= e($jt('blox_n_children')) ?>.replace(':n', containerChildCount())"></span>
                                        </div>
                                        <div class="blox-layout-preview rounded border border-dashed border-gray-300 min-h-24 transition"
                                             data-testid="blox-layout-preview"
                                             :class="containerPreviewClass()"
                                             :style="containerPreviewStyle()">
                                            <template x-for="n in containerPreviewItemCount()" :key="n">
                                                <div class="blox-layout-preview-item rounded bg-white/90 border border-gray-200 shadow-sm text-[10px] text-gray-400"
                                                     data-testid="blox-layout-preview-item" :style="containerPreviewItemStyle(n)"
                                                     :data-placeholder="n > containerChildCount()"
                                                     :title="n <= containerChildCount() ? <?= e($jt('blox_element_word')) ?>.replace(':n', n) : <?= e($jt('blox_placeholder')) ?>"
                                                     :aria-label="n <= containerChildCount() ? <?= e($jt('blox_element_word')) ?>.replace(':n', n) : <?= e($jt('blox_placeholder')) ?>"
                                                     x-text="n <= containerChildCount() ? n : ''"></div>
                                            </template>
                                        </div>
                                    </div>

                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-medium text-gray-600"><?= e(__('blox_responsive_layout')) ?></span>
                                        <div class="inline-flex rounded border border-gray-200 bg-gray-50 p-0.5">
                                            <template x-for="d in devices" :key="'container-responsive-' + d.key">
                                                <button type="button" @click="previewDevice = d.key" :title="d.label" :aria-label="d.label"
                                                        :data-testid="'blox-container-responsive-device-' + d.key"
                                                        :data-responsive-state="containerHasResponsiveOverride(d.key) ? 'override' : 'inherit'"
                                                        class="relative w-7 h-6 rounded inline-flex items-center justify-center"
                                                        :class="previewDevice === d.key ? 'bg-blue-600 text-white' : 'text-gray-400 hover:text-blue-600'">
                                                    <i class="ti text-xs" :class="d.icon"></i>
                                                    <span x-show="containerHasResponsiveOverride(d.key)"
                                                          class="absolute top-0 right-0 w-1.5 h-1.5 rounded-full bg-amber-400 ring-1 ring-white"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </div>

                                    <div x-show="selEl && selEl.type === 'div'">
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_display_mode') ?></label>
                                        <div class="grid grid-cols-2 gap-1">
                                            <button type="button" @click="selEl.data.display = 'block'"
                                                    class="h-9 rounded border inline-flex items-center justify-center gap-1.5 text-xs transition"
                                                    :class="(selEl.data.display || 'block') === 'block' ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'">
                                                <i class="ti ti-square text-base"></i><span><?= __('blox_block_level') ?></span>
                                            </button>
                                            <button type="button" @click="selEl.data.display = 'flex'"
                                                    class="h-9 rounded border inline-flex items-center justify-center gap-1.5 text-xs transition"
                                                    :class="selEl.data.display === 'flex' ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'">
                                                <i class="ti ti-layout-columns text-base"></i><span>Flex</span>
                                            </button>
                                            <button type="button" @click="selEl.data.display = 'overlay'"
                                                    class="h-9 rounded border inline-flex items-center justify-center gap-1.5 text-xs transition"
                                                    :class="selEl.data.display === 'overlay' ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'">
                                                <i class="ti ti-layers-intersect text-base"></i><span><?= e(__('blox_layout_overlay')) ?></span>
                                            </button>
                                        </div>
                                    </div>

                                    <div x-show="selEl && !containerIsGrid() && (selEl.type !== 'div' || (selEl.data.display || 'block') === 'flex')">
                                        <div class="flex items-center justify-between gap-2 mb-1.5">
                                            <label class="block text-xs font-medium text-gray-600"><?= __('blox_direction') ?></label>
                                            <div class="flex items-center gap-1">
                                                <span x-show="previewDevice !== 'desktop'" class="text-[10px] text-gray-400"
                                                      x-text="responsiveStatusText(containerControlState('direction'))"></span>
                                                <button type="button" x-show="previewDevice !== 'desktop' && containerControlState('direction').overridden"
                                                        @click="inheritContainerControl('direction')" :title="responsiveText.resetInherit"
                                                        data-testid="blox-container-direction-inherit"
                                                        class="w-6 h-6 rounded border border-gray-200 text-gray-400 hover:border-blue-300 hover:text-blue-600 inline-flex items-center justify-center">
                                                    <i class="ti ti-link text-xs"></i>
                                                </button>
                                            </div>
                                        </div>
                                        <div class="grid grid-cols-2 gap-1">
                                            <template x-for="opt in containerDirectionOptions" :key="'dir'+opt.k">
                                                <button type="button" @click="setContainerControlValue('direction', opt.k)" :title="opt.label"
                                                        class="h-9 rounded border inline-flex items-center justify-center gap-1.5 text-xs transition"
                                                        :class="containerControlValue('direction') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200 hover:text-blue-500'">
                                                    <i class="ti text-base" :class="'ti-' + opt.icon"></i><span x-text="opt.short"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </div>

                                    <div x-show="selEl && !containerIsGrid() && (selEl.type !== 'div' || (selEl.data.display || 'block') === 'flex')">
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5"><?php echo e(__('blox_flex_wrap')); ?></label>
                                        <div class="grid grid-cols-3 gap-1">
                                            <template x-for="opt in containerWrapOptions" :key="'cw'+opt.k">
                                                <button type="button" @click="selEl.data.wrap = opt.k" :title="opt.label"
                                                        class="h-8 rounded border text-xs transition"
                                                        :class="(selEl.data.wrap || 'auto') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'"
                                                        x-text="opt.short"></button>
                                            </template>
                                        </div>
                                    </div>

                                    <div x-show="selEl && (selEl.type !== 'div' || (selEl.data.display || 'block') === 'flex')">
                                        <div class="flex items-center justify-between gap-2 mb-1.5">
                                            <label class="block text-xs font-medium text-gray-600"><?= __('blox_child_gap') ?></label>
                                            <div class="flex items-center gap-1">
                                                <span x-show="previewDevice !== 'desktop'" class="text-[10px] text-gray-400"
                                                      x-text="responsiveStatusText(containerControlState('gap'))"></span>
                                                <button type="button" x-show="previewDevice !== 'desktop' && containerControlState('gap').overridden"
                                                        @click="inheritContainerControl('gap')" :title="responsiveText.resetInherit"
                                                        data-testid="blox-container-gap-inherit"
                                                        class="w-6 h-6 rounded border border-gray-200 text-gray-400 hover:border-blue-300 hover:text-blue-600 inline-flex items-center justify-center">
                                                    <i class="ti ti-link text-xs"></i>
                                                </button>
                                            </div>
                                        </div>
                                        <div class="grid grid-cols-5 gap-1">
                                            <template x-for="opt in containerSizeOptions" :key="'cg'+opt.k">
                                                <button type="button" @click="setContainerControlValue('gap', opt.k)"
                                                        :data-testid="'blox-container-gap-' + opt.k"
                                                        class="h-8 rounded text-xs border transition"
                                                        :class="containerControlValue('gap') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'"
                                                        x-text="opt.label"></button>
                                            </template>
                                        </div>
                                    </div>

                                    <div x-show="selEl && (selEl.type !== 'div' || (selEl.data.display || 'block') === 'flex')" class="space-y-3">
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_cross_align') ?></label>
                                            <div class="grid grid-cols-5 gap-1">
                                                <template x-for="opt in containerAlignOptions" :key="'ca'+opt.k">
                                                    <button type="button" @click="selEl.data.align = opt.k" :title="opt.label"
                                                            class="h-8 rounded border inline-flex items-center justify-center transition"
                                                            :class="(selEl.data.align || 'stretch') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200 hover:text-blue-500'">
                                                        <i class="ti text-base" :class="'ti-' + opt.icon"></i>
                                                    </button>
                                                </template>
                                            </div>
                                        </div>
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_main_distribute') ?></label>
                                            <div class="grid grid-cols-6 gap-1">
                                                <template x-for="opt in containerJustifyOptions" :key="'cj'+opt.k">
                                                    <button type="button" @click="selEl.data.justify = opt.k" :title="opt.label"
                                                            class="h-8 rounded border inline-flex items-center justify-center transition"
                                                            :class="(selEl.data.justify || 'start') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200 hover:text-blue-500'">
                                                        <i class="ti text-base" :class="'ti-' + opt.icon"></i>
                                                    </button>
                                                </template>
                                            </div>
                                        </div>
                                    </div>

                                    <?php // 背景（色/图/遮罩）自第 4 轮起由共享背景组经通用控件循环渲染
                                          // （visibleCtrls 对容器只放行 group=background），此处不再重复色板 ?>

                                    <div class="grid grid-cols-2 gap-3">
                                        <div>
                                            <div class="flex items-center justify-between gap-1 mb-1.5">
                                                <label class="block text-xs font-medium text-gray-600"><?= __('blox_padding') ?></label>
                                                <button type="button" x-show="previewDevice !== 'desktop' && containerControlState('padding').overridden"
                                                        @click="inheritContainerControl('padding')" :title="responsiveText.resetInherit"
                                                        data-testid="blox-container-padding-inherit"
                                                        class="w-6 h-6 rounded border border-gray-200 text-gray-400 hover:border-blue-300 hover:text-blue-600 inline-flex items-center justify-center">
                                                    <i class="ti ti-link text-xs"></i>
                                                </button>
                                            </div>
                                            <div class="grid grid-cols-4 gap-1">
                                                <template x-for="opt in containerSizeOptions" :key="'cp'+opt.k">
                                                    <button type="button" @click="setContainerControlValue('padding', opt.k)"
                                                            :data-testid="'blox-container-padding-' + opt.k"
                                                            class="h-8 rounded text-xs border transition"
                                                            :class="containerControlValue('padding') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'"
                                                            x-text="opt.label"></button>
                                                </template>
                                            </div>
                                        </div>
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_radius') ?></label>
                                            <?php $styleSourceControl = "{ key: 'radius', default: 'none' }"; require __DIR__ . '/style-source.php'; ?>
                                            <div class="grid grid-cols-3 gap-1">
                                                <template x-for="opt in containerRadiusOptions" :key="'er'+opt.k">
                                                    <button type="button" @click="selEl.data.radius = opt.k"
                                                            :data-testid="'blox-container-radius-' + opt.k"
                                                            class="h-8 rounded text-xs border transition"
                                                            :class="(selEl.data.radius || 'none') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'"
                                                            x-text="opt.label"></button>
                                                </template>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </template>

                            <template x-if="selEl && elementStyleTab() && commonStyleVisible() && supportsBoxStyles(selEl.type)">
                                <div class="rounded border border-gray-200 bg-gray-50 p-3 space-y-3">
                                    <?php // 全局命名样式选择由 yikai-builder 作者端模块输出 ?>
                                    <?php if (function_exists('do_action')) do_action('blox_editor_panel', 'element_style_preset'); ?>
                                    <?php // 容器 Loop（v1.25）查询配置面板（仅 container/div 显示，作者端模块输出） ?>
                                    <?php if (function_exists('do_action')) do_action('blox_editor_panel', 'element_loop_query'); ?>
                                    <div class="flex items-center justify-between">
                                        <span class="text-xs font-semibold text-gray-600 inline-flex items-center gap-1.5">
                                            <i class="ti ti-box-margin text-sm text-blue-500"></i>
                                            <?php echo e(__('blox_spacing')); ?>
                                        </span>
                                        <button type="button" @click="resetBoxSpacing()"
                                                title="<?php echo e(__('blox_reset_spacing')); ?>"
                                                class="w-7 h-7 inline-flex items-center justify-center rounded text-gray-400 hover:text-red-500 hover:bg-white transition">
                                            <i class="ti ti-restore text-sm"></i>
                                        </button>
                                    </div>
                                    <?php /* 间距来源（2.0.4）：挂着的全局类设了哪些边距、本元素压过了哪些 */ ?>
                                    <div x-data="{ so: { classes: [], overridden: [] } }" x-effect="so = spacingOrigin()" x-show="so.classes.length" x-cloak
                                         data-testid="blox-spacing-origin" :data-overridden="so.overridden.length ? 'yes' : ''" class="space-y-0.5 text-[10px] leading-4 text-gray-500">
                                        <template x-for="item in so.classes" :key="item.id">
                                            <div class="flex items-start gap-1">
                                                <i class="ti ti-hash text-[11px]" aria-hidden="true"></i>
                                                <span><span><?= e(__('blox_origin_label')) ?></span> <span class="font-medium text-gray-700" x-text="styleOriginText.class + ' .' + item.name"></span>
                                                    <span class="text-gray-400" x-text="'· ' + item.items.map(function (i) { return spacingItemText(i); }).join('、')"></span></span>
                                            </div>
                                        </template>
                                        <div x-show="so.overridden.length" class="flex items-start gap-1 text-amber-700" data-testid="blox-spacing-overrides">
                                            <i class="ti ti-arrow-back-up text-[11px]" aria-hidden="true"></i>
                                            <span><span><?= e(__('blox_origin_spacing_local')) ?></span> <span x-text="so.overridden.map(function (i) { return spacingItemText(i); }).join('、')"></span></span>
                                        </div>
                                    </div>
                                    <p x-show="boxDeviceHint() !== ''" x-cloak data-blox-spacing-device
                                       class="text-[11px] leading-snug text-blue-600 inline-flex items-center gap-1">
                                        <i class="ti ti-device-mobile text-xs"></i>
                                        <span><?php echo e(__('blox_spacing_device_hint')); ?></span>
                                        <span class="font-semibold" x-text="boxDeviceHint()"></span>
                                    </p>

                                    <template x-for="kind in boxKinds" :key="'all-'+kind.key">
                                        <div>
                                            <label class="grid grid-cols-[5.5rem_1fr] items-center gap-2">
                                                <span class="text-[11px] font-medium inline-flex items-center gap-1.5"
                                                      :class="kind.key === 'margin' ? 'text-amber-700' : 'text-blue-700'">
                                                    <span class="w-2 h-2 rounded-sm"
                                                          :class="kind.key === 'margin' ? 'bg-amber-400' : 'bg-blue-400'"></span>
                                                    <span x-text="kind.label"></span>
                                                </span>
                                                <select :value="spacingSelectValue(kind.key, '')"
                                                        @change="setBoxSpacing(kind.key, '', $event.target.value)"
                                                        class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs bg-white">
                                                    <template x-for="opt in boxSpacingOptions(kind.allowAuto)" :key="kind.key+'-'+opt.k">
                                                        <option :value="opt.k" x-text="opt.label"></option>
                                                    </template>
                                                </select>
                                            </label>
                                            <div x-show="kindExactVisible(kind.key)" x-collapse
                                                 class="mt-1.5 grid grid-cols-[5.5rem_1fr] items-center gap-2">
                                                <span class="text-[10px] text-gray-400"><?php echo e(__('blox_spacing_exact')); ?></span>
                                                <input type="text" :value="boxOverallDisplay(kind.key)"
                                                       @change="setBoxOverall(kind.key, $event)"
                                                       placeholder="<?php echo e(__('blox_spacing_custom_ph')); ?>"
                                                       :title="kind.key"
                                                       class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs bg-white font-mono">
                                            </div>
                                            <?php // 该类的四边独立编辑环：选「四边独立」展开；margin 琥珀 / padding 蓝 ?>
                                            <div x-show="kindBoxVisible(kind.key)" x-collapse class="mt-1">
                                                <div class="rounded-lg border p-1 relative"
                                                     :class="kind.key === 'margin' ? 'border-amber-300 bg-amber-50/70' : 'border-blue-300 bg-blue-50/80'">
                                                    <span class="absolute top-1 left-2 text-[8px] font-bold tracking-wider uppercase pointer-events-none"
                                                          :class="kind.key === 'margin' ? 'text-amber-500' : 'text-blue-500'" x-text="kind.key"></span>
                                                    <div class="flex justify-center mb-1">
                                                        <input type="text" :value="boxSideDisplay(kind.key,'top')" @change="setBoxSide(kind.key,'top',$event)"
                                                               placeholder="—" :title="kind.key + '-top'" class="yk-box-in"
                                                               :class="kind.key === 'margin' ? 'border-amber-300' : 'border-blue-300'">
                                                    </div>
                                                    <div class="flex items-center gap-0.5">
                                                        <input type="text" :value="boxSideDisplay(kind.key,'left')" @change="setBoxSide(kind.key,'left',$event)"
                                                               placeholder="—" :title="kind.key + '-left'" class="yk-box-in"
                                                               :class="kind.key === 'margin' ? 'border-amber-300' : 'border-blue-300'">
                                                        <div class="flex-1 min-w-0 h-8 rounded bg-white border border-gray-200 flex items-center justify-center">
                                                            <i class="ti text-sm text-gray-300" :class="'ti-' + elIcon(selEl.type)"></i>
                                                        </div>
                                                        <input type="text" :value="boxSideDisplay(kind.key,'right')" @change="setBoxSide(kind.key,'right',$event)"
                                                               placeholder="—" :title="kind.key + '-right'" class="yk-box-in"
                                                               :class="kind.key === 'margin' ? 'border-amber-300' : 'border-blue-300'">
                                                    </div>
                                                    <div class="flex justify-center mt-1">
                                                        <input type="text" :value="boxSideDisplay(kind.key,'bottom')" @change="setBoxSide(kind.key,'bottom',$event)"
                                                               placeholder="—" :title="kind.key + '-bottom'" class="yk-box-in"
                                                               :class="kind.key === 'margin' ? 'border-amber-300' : 'border-blue-300'">
                                                    </div>
                                                </div>
                                                <div class="flex items-start justify-between gap-2 mt-1">
                                                    <p class="text-[9px] text-gray-400 leading-relaxed flex-1"><?php echo e(__('blox_spacing_box_hint')); ?></p>
                                                    <button type="button" x-show="!hasKindSides(kind.key)" @click="boxOpen[kind.key] = false"
                                                            class="text-[9px] text-gray-400 hover:text-gray-600 shrink-0"><?= __('blox_collapse') ?></button>
                                                </div>
                                            </div>
                                        </div>
                                    </template>

                                                                    </div>
                            </template>

                            <template x-if="selEl && elSchema(selEl.type).missing">
                                <div class="rounded border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800">
                                    <div class="font-medium"><?= __('blox_plugin_missing_title') ?></div>
                                    <div class="mt-1 text-amber-700"><?= __('blox_plugin_missing_body') ?></div>
                                </div>
                            </template>

                            <template x-if="selEl && panelTab !== 'style' && visibleCtrls().length === 0 && !elSchema(selEl.type).missing">
                                <p class="text-xs text-gray-400 leading-relaxed"
                                   x-text="ctrlQuery.trim() || modifiedOnly ? <?= e($jt('blox_no_matching_settings')) ?>
                                       : (elSchema(selEl.type).container && panelTab === 'content'
                                           ? (elSchema(selEl.type).label + <?= e($jt('blox_container_content_hint')) ?>)
                                           : (panelTab === 'style' ? <?= e($jt('blox_no_style_settings')) ?> : <?= e($jt('blox_no_settings')) ?>))"></p>
                            </template>

                            <template x-if="selEl && ['nav', 'nav-mega', 'nav-drawer'].includes(selEl.type) && panelTab === 'content' && !ctrlQuery.trim() && !modifiedOnly">
                                <div class="space-y-2 border-b border-gray-100 pb-3" data-testid="blox-nav-content-source">
                                    <div class="flex items-center gap-1.5 text-[11px] font-medium text-gray-600">
                                        <i class="ti ti-menu-2 text-sm text-blue-500" aria-hidden="true"></i>
                                        <span><?= e(__('blox_nav_content_source_title')) ?></span>
                                    </div>
                                    <p class="text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_nav_content_source_hint')) ?></p>
                                    <?php if ($canManageGlobalSettings): ?>
                                    <a :href="(window.YK_BASE || '') + (Number((selEl.data || {}).menu_group || 0) > 0 ? '/admin/nav_menu.php?group=' + Number(selEl.data.menu_group) : '/admin/nav_menu.php')"
                                       target="_blank" rel="noopener" data-testid="blox-nav-content-manage"
                                       class="h-8 inline-flex items-center gap-1.5 rounded bg-blue-600 px-2.5 text-[11px] font-medium text-white hover:bg-blue-700 transition">
                                        <i class="ti ti-list-details text-sm" aria-hidden="true"></i>
                                        <span><?= e(__('blox_nav_content_manage')) ?></span>
                                    </a>
                                    <?php endif; ?>
                                </div>
                            </template>

                            <template x-if="selEl && selEl.type === 'site-search' && panelTab === 'content' && !ctrlQuery.trim() && !modifiedOnly">
                                <div class="space-y-2 border-b border-gray-100 pb-3" data-testid="blox-search-content-source">
                                    <div class="flex items-center gap-1.5 text-[11px] font-medium text-gray-600">
                                        <i class="ti ti-search text-sm text-blue-500" aria-hidden="true"></i>
                                        <span><?= e(__('blox_search_content_source_title')) ?></span>
                                    </div>
                                    <p class="text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_search_content_source_hint')) ?></p>
                                </div>
                            </template>

                            <template x-if="selEl && selEl.type === 'language-switcher' && panelTab === 'content' && !ctrlQuery.trim() && !modifiedOnly">
                                <div class="space-y-2 border-b border-gray-100 pb-3" data-testid="blox-language-content-source">
                                    <div class="flex items-center gap-1.5 text-[11px] font-medium text-gray-600">
                                        <i class="ti ti-language text-sm text-blue-500" aria-hidden="true"></i>
                                        <span><?= e(__('blox_language_content_source_title')) ?></span>
                                    </div>
                                    <p class="text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_language_content_source_hint')) ?></p>
                                    <?php if ($canManageGlobalSettings): ?>
                                    <a href="/admin/setting_lang.php" target="_blank" rel="noopener"
                                       data-testid="blox-language-content-manage"
                                       class="h-8 inline-flex items-center gap-1.5 rounded bg-blue-600 px-2.5 text-[11px] font-medium text-white hover:bg-blue-700 transition">
                                        <i class="ti ti-settings text-sm" aria-hidden="true"></i>
                                        <span><?= e(__('blox_language_content_manage')) ?></span>
                                    </a>
                                    <?php endif; ?>
                                </div>
                            </template>

                            <?php // 站点资料在面板内直接改：按画布预览语言读写，保存即全站生效（不随模板草稿） ?>
                            <template x-if="selEl && selEl.type === 'site-copyright' && panelTab === 'content' && !ctrlQuery.trim() && !modifiedOnly">
                                <div class="space-y-2 border-b border-gray-100 pb-3" data-testid="blox-copyright-content-source">
                                    <div class="flex items-center gap-1.5 text-[11px] font-medium text-gray-600">
                                        <i class="ti ti-copyright text-sm text-blue-500" aria-hidden="true"></i>
                                        <span><?= e(__('blox_copyright_content_source_title')) ?></span>
                                    </div>
                                    <p class="text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_copyright_content_source_hint')) ?></p>
                                    <label class="block space-y-1" data-testid="blox-copyright-text-field">
                                        <span class="flex items-center justify-between gap-2 text-[11px] text-gray-600">
                                            <span><?= e(__('blox_site_copyright_text')) ?></span>
                                            <span class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] text-gray-500" x-text="siteCopyright.language_label"></span>
                                        </span>
                                        <input type="text" maxlength="255" x-model="siteCopyright.copyright"
                                               @input="siteCopyrightChanged = true"
                                               @keydown.enter.prevent="saveSiteCopyright()"
                                               :readonly="!siteCopyright.can_edit"
                                               placeholder="© {year} {site_name}"
                                               data-testid="blox-copyright-text-input"
                                               class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs bg-white read-only:bg-gray-50 read-only:text-gray-500">
                                        <span class="block text-[10px] text-gray-400"><?= e(__('blox_site_copyright_tokens')) ?></span>
                                    </label>
                                    <template x-if="copyrightHasFiling() && siteCopyrightFilingEditable()">
                                        <div class="rounded border border-amber-200 bg-amber-50 p-2 space-y-1.5" data-testid="blox-copyright-legacy-filing">
                                            <p class="text-[10px] leading-relaxed text-amber-800"><?= e(__('blox_copyright_legacy_filing_hint')) ?></p>
                                            <button type="button" @click="splitCopyrightFiling()"
                                                    data-testid="blox-copyright-split-filing"
                                                    class="h-7 inline-flex items-center gap-1.5 rounded border border-amber-300 bg-white px-2 text-[11px] font-medium text-amber-800 hover:bg-amber-100 transition">
                                                <i class="ti ti-arrows-split-2 text-sm" aria-hidden="true"></i>
                                                <span><?= e(__('blox_copyright_split_filing')) ?></span>
                                            </button>
                                        </div>
                                    </template>
                                    <?php $siteDataSaveTestId = 'blox-copyright-save'; require __DIR__ . '/site-data-save.php'; ?>
                                </div>
                            </template>

                            <template x-if="selEl && selEl.type === 'site-filing' && panelTab === 'content' && !ctrlQuery.trim() && !modifiedOnly">
                                <div class="space-y-2 border-b border-gray-100 pb-3" data-testid="blox-filing-content-source">
                                    <div class="flex items-center gap-1.5 text-[11px] font-medium text-gray-600">
                                        <i class="ti ti-shield-check text-sm text-blue-500" aria-hidden="true"></i>
                                        <span><?= e(__('blox_filing_content_source_title')) ?></span>
                                    </div>
                                    <p class="text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_filing_content_source_hint')) ?></p>
                                    <template x-if="siteCopyrightFilingEditable()">
                                        <div class="space-y-2" data-testid="blox-filing-fields">
                                            <label class="block space-y-1">
                                                <span class="block text-[11px] text-gray-600"><?= e(__('blox_site_icp')) ?></span>
                                                <input type="text" maxlength="100" x-model="siteCopyright.icp"
                                                       @input="siteCopyrightChanged = true"
                                                       @keydown.enter.prevent="saveSiteCopyright()"
                                                       :readonly="!siteCopyright.can_edit"
                                                       data-testid="blox-filing-icp-input"
                                                       class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs bg-white read-only:bg-gray-50 read-only:text-gray-500">
                                            </label>
                                            <label class="block space-y-1">
                                                <span class="block text-[11px] text-gray-600"><?= e(__('blox_site_police')) ?></span>
                                                <input type="text" maxlength="100" x-model="siteCopyright.police"
                                                       @input="siteCopyrightChanged = true"
                                                       @keydown.enter.prevent="saveSiteCopyright()"
                                                       :readonly="!siteCopyright.can_edit"
                                                       data-testid="blox-filing-police-input"
                                                       class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs bg-white read-only:bg-gray-50 read-only:text-gray-500">
                                            </label>
                                        </div>
                                    </template>
                                    <p x-show="!siteCopyrightFilingEditable()" class="text-[10px] leading-relaxed text-gray-400" data-testid="blox-filing-hidden-note">
                                        <?= e(__('blox_site_filing_language_hidden')) ?>
                                    </p>
                                    <p x-show="!siteCopyright.language_fixed"
                                       class="text-[10px] leading-relaxed text-gray-400" data-testid="blox-filing-shared-note">
                                        <?= e(__('blox_site_filing_zh_only')) ?>
                                    </p>
                                    <?php $siteDataSaveTestId = 'blox-filing-save'; require __DIR__ . '/site-data-save.php'; ?>
                                </div>
                            </template>

                            <?php // 内容目录：把内置文章卡片拆成独立子元素（封面/标题/日期/摘要），各自单独设置样式 ?>
                            <template x-if="selEl && selEl.type === 'content-catalog' && selectedSubEi < 0 && panelTab === 'content' && !ctrlQuery.trim() && !modifiedOnly">
                                <div class="space-y-2 border-b border-gray-100 pb-3" data-testid="blox-content-catalog-items">
                                    <div class="flex items-center gap-1.5 text-[11px] font-medium text-gray-600">
                                        <i class="ti ti-layout-list text-sm text-blue-500" aria-hidden="true"></i>
                                        <span><?= e(__('blox_catalog_items_title')) ?></span>
                                    </div>
                                    <p class="text-[10px] leading-relaxed text-gray-400"
                                       x-text="hasLoopTemplate() ? <?= e($jt('blox_catalog_items_split_done')) ?> : <?= e($jt('blox_catalog_items_split_hint')) ?>"></p>
                                    <button type="button" x-show="!hasLoopTemplate()" @click="splitContentCatalogItems()"
                                            data-testid="blox-content-catalog-split"
                                            class="h-8 inline-flex items-center gap-1.5 rounded bg-blue-600 px-2.5 text-[11px] font-medium text-white hover:bg-blue-700 transition">
                                        <i class="ti ti-arrows-split-2 text-sm" aria-hidden="true"></i>
                                        <span><?= e(__('blox_catalog_items_split')) ?></span>
                                    </button>
                                </div>
                            </template>

                            <template x-if="selEl && selEl.type === 'site-contact' && panelTab === 'content' && !ctrlQuery.trim() && !modifiedOnly">
                                <div class="space-y-2 border-b border-gray-100 pb-3" data-testid="blox-contact-content-source">
                                    <div class="flex items-center gap-1.5 text-[11px] font-medium text-gray-600">
                                        <i class="ti ti-address-book text-sm text-blue-500" aria-hidden="true"></i>
                                        <span><?= e(__('blox_contact_content_source_title')) ?></span>
                                    </div>
                                    <p class="text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_contact_content_source_hint')) ?></p>
                                    <?php if ($canManageGlobalSettings): ?>
                                    <a href="/admin/setting_contact.php" target="_blank" rel="noopener"
                                       data-testid="blox-contact-content-manage"
                                       class="h-8 inline-flex items-center gap-1.5 rounded bg-blue-600 px-2.5 text-[11px] font-medium text-white hover:bg-blue-700 transition">
                                        <i class="ti ti-settings text-sm" aria-hidden="true"></i>
                                        <span><?= e(__('blox_contact_content_manage')) ?></span>
                                    </a>
                                    <?php endif; ?>
                                </div>
                            </template>

                            <template x-if="selEl && selEl.type === 'social-links' && panelTab === 'content' && !ctrlQuery.trim() && !modifiedOnly">
                                <div class="space-y-2 border-b border-gray-100 pb-3" data-testid="blox-social-content-source">
                                    <div class="flex items-center gap-1.5 text-[11px] font-medium text-gray-600">
                                        <i class="ti ti-brand-instagram text-sm text-blue-500" aria-hidden="true"></i>
                                        <span><?= e(__('blox_social_content_source_title')) ?></span>
                                    </div>
                                    <p class="text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_social_content_source_hint')) ?></p>
                                    <?php if ($canManageGlobalSettings): ?>
                                    <a href="/admin/setting_social.php" target="_blank" rel="noopener"
                                       data-testid="blox-social-content-manage"
                                       class="h-8 inline-flex items-center gap-1.5 rounded bg-blue-600 px-2.5 text-[11px] font-medium text-white hover:bg-blue-700 transition">
                                        <i class="ti ti-settings text-sm" aria-hidden="true"></i>
                                        <span><?= e(__('blox_social_content_manage')) ?></span>
                                    </a>
                                    <?php endif; ?>
                                </div>
                            </template>

                            <template x-if="selEl && selEl.type === 'logo' && panelTab === 'content' && !ctrlQuery.trim() && !modifiedOnly">
                                <div class="space-y-2 border-b border-gray-100 pb-3"
                                     data-testid="blox-logo-maker-recommendation">
                                    <div class="flex items-center gap-1.5 text-[11px] font-medium text-gray-600">
                                        <i class="ti ti-world text-sm text-blue-500" aria-hidden="true"></i>
                                        <span><?= e(__('blox_logo_site_source_title')) ?></span>
                                    </div>
                                    <p class="text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_logo_site_source_hint')) ?></p>
                                    <div class="flex flex-wrap gap-1.5">
                                        <?php if ($canManageSiteLogo): ?>
                                        <a href="/admin/setting.php#input_site_logo" target="_blank" rel="noopener"
                                           data-testid="blox-site-logo-settings"
                                           class="h-8 inline-flex items-center gap-1.5 rounded bg-blue-600 px-2.5 text-[11px] font-medium text-white hover:bg-blue-700 transition">
                                            <i class="ti ti-photo-edit text-sm" aria-hidden="true"></i>
                                            <span><?= e(__('blox_logo_site_settings')) ?></span>
                                        </a>
                                        <?php endif; ?>
                                        <?php if ($canManageLogoMaker): ?>
                                        <a href="<?= e($logoMakerActionUrl) ?>" target="_blank" rel="noopener"
                                           data-testid="blox-logo-maker-action"
                                           data-logo-maker-state="<?= e($logoMakerActionState) ?>"
                                           class="h-8 inline-flex items-center gap-1.5 rounded border border-blue-200 bg-white px-2.5 text-[11px] font-medium text-blue-600 hover:border-blue-400 hover:text-blue-700 transition">
                                            <i class="ti ti-brush text-sm" aria-hidden="true"></i>
                                            <span><?= e($logoMakerActionLabel) ?></span>
                                        </a>
                                        <?php endif; ?>
                                        <a href="https://logo.yikaicms.com/#icon" target="_blank" rel="noopener"
                                           data-testid="blox-logo-lab-action"
                                           class="h-8 inline-flex items-center gap-1.5 rounded border border-gray-200 bg-white px-2.5 text-[11px] font-medium text-gray-600 hover:border-blue-300 hover:text-blue-600 transition">
                                            <span><?= e(__('blox_logo_lab_open')) ?></span>
                                            <i class="ti ti-external-link text-sm" aria-hidden="true"></i>
                                        </a>
                                    </div>
                                    <p class="text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_logo_tools_hint')) ?></p>
                                </div>
                            </template>

                            <?php require __DIR__ . '/component-panels.php'; ?>
                            <?php require __DIR__ . '/banner-control-groups.php'; ?>
                            <?php require __DIR__ . '/home-content-groups.php'; ?>
                            <?php require __DIR__ . '/heading-content.php'; ?>
                            <?php // 容器 / 布局块的「拆分」（2.1.0）：在里面放一个按比例分好的网格，与列面板同一个选择器 ?>
                            <div x-show="selEl && (selEl.type === 'container' || selEl.type === 'div')" x-cloak
                                 class="mb-3 flex items-center justify-between gap-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2">
                                <span class="text-[11px] leading-snug text-gray-500"><?= e(__('blox_split_title')) ?></span>
                                <button type="button" @click.stop="openSplitForSelection($event)" data-testid="blox-element-split" aria-haspopup="dialog"
                                        class="h-7 shrink-0 inline-flex items-center gap-1 rounded border border-gray-200 bg-white px-2 text-[11px] text-gray-600 hover:border-blue-300 hover:text-blue-600">
                                    <i class="ti ti-layout-columns text-xs" aria-hidden="true"></i><?= e(__('blox_split_layout')) ?>
                                </button>
                            </div>
                            <div class="blox-property-pair-grid" data-testid="blox-element-property-grid" x-show="!headingPanelVisible()">
                            <template x-for="(ctrl, ctrlIndex) in visibleCtrls()" :key="ctrl.compact_richtext ? selEl.id + ':' + ctrl.key : ctrl.key">
                                <div class="contents">
                                <template x-if="controlSectionStart(ctrl, ctrlIndex)">
                                    <div class="col-span-full flex items-center gap-2 pt-1 text-[10px] font-semibold uppercase tracking-wide text-gray-400">
                                        <i class="ti text-sm text-blue-400" :class="'ti-' + (ctrl.section_icon || 'adjustments')" aria-hidden="true"></i>
                                        <span x-text="ctrl.section"></span>
                                        <span class="h-px flex-1 bg-gray-100"></span>
                                    </div>
                                </template>
                                <div :data-control-key="ctrl.key" x-show="!ctrl.option_preview && !(isManualHomeProductSelection() && ['sort', 'limit'].includes(ctrl.key))"
                                     :class="ctrl.responsive || ctrl.key === 'faq_style' || ctrl.key === 'table_style' || ctrl.key === 'custom_style' || ['textarea','richtext','image','about_layout','faq_repeater','org_repeater','pricing_plans','table_grid','items_repeater'].indexOf(ctrl.type) !== -1 ? 'blox-property-span-full' : ''">
                                    <template x-if="ctrl.type !== 'checkbox' && !ctrl.compact_richtext">
                                        <div class="flex items-center justify-between gap-2 mb-1.5">
                                            <label class="block text-[11px] font-semibold text-gray-700"
                                                   :for="ctrl.allow_empty ? 'blox-number-' + ctrl.key : null" x-text="ctrl.label"></label>
                                            <div class="ml-auto flex items-center gap-0.5">
                                            <template x-if="ctrl.type === 'url'">
                                                <?php $linkPickerId = 'ctrl.key'; $linkPickerSet = 'url => selEl.data[ctrl.key] = url'; require __DIR__ . '/link-picker.php'; ?>
                                            </template>
                                            <template x-if="ctrl.dynamic_tags && ctrl.type !== 'richtext'">
                                                <?php $dynamicTagKey = 'ctrl.key'; $dynamicTagLinks = "ctrl.type === 'url'"; require __DIR__ . '/dynamic-tag-picker.php'; ?>
                                            </template>
                                            <?php // 组件母版：把这个字段导出为组件属性（实例可覆盖） ?>
                                            <template x-if="componentExposable(ctrl)">
                                                <button type="button" @click="exposedProp(ctrl) ? unexposeControl(ctrl) : exposeControl(ctrl)"
                                                        :data-testid="'blox-component-expose-inline-' + ctrl.key"
                                                        :aria-pressed="!!exposedProp(ctrl)"
                                                        :title="exposedProp(ctrl) ? componentText.unexpose : componentText.expose"
                                                        :aria-label="exposedProp(ctrl) ? componentText.unexpose : componentText.expose"
                                                        class="w-6 h-6 inline-flex items-center justify-center rounded hover:bg-violet-50"
                                                        :class="exposedProp(ctrl) ? 'text-violet-600' : 'text-gray-300 hover:text-violet-500'">
                                                    <i class="ti ti-components text-sm" aria-hidden="true"></i>
                                                </button>
                                            </template>
                                            </div>
                                            <div x-show="ctrl.responsive" class="flex items-center gap-1">
                                                <div class="inline-flex rounded border border-gray-200 bg-gray-50 p-0.5">
                                                    <template x-for="d in devices" :key="ctrl.key + '-' + d.key">
                                                        <button type="button" @click="previewDevice = d.key" :title="d.label" :aria-label="d.label"
                                                                class="relative w-6 h-5 rounded inline-flex items-center justify-center"
                                                                :data-testid="'blox-control-' + ctrl.key + '-device-' + d.key"
                                                                :data-responsive-state="controlResponsiveState(ctrl, d.key).overridden ? 'override' : 'inherit'"
                                                                :class="previewDevice === d.key ? 'bg-blue-600 text-white' : 'text-gray-400 hover:text-blue-600'">
                                                            <i class="ti text-[11px]" :class="d.icon"></i>
                                                            <span x-show="controlResponsiveState(ctrl, d.key).overridden"
                                                                  class="absolute top-0 right-0 w-1.5 h-1.5 rounded-full bg-amber-400 ring-1 ring-white"></span>
                                                        </button>
                                                    </template>
                                                </div>
                                                <button type="button"
                                                        x-show="previewDevice !== 'desktop' && controlResponsiveState(ctrl).overridden"
                                                        @click="inheritControlValue(ctrl)"
                                                        :title="responsiveText.resetInherit" :aria-label="responsiveText.resetInherit"
                                                        :data-testid="'blox-control-' + ctrl.key + '-inherit'"
                                                        class="w-6 h-6 rounded border border-gray-200 text-gray-400 hover:border-blue-300 hover:text-blue-600 inline-flex items-center justify-center">
                                                    <i class="ti ti-link text-xs"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </template>

                                    <?php $styleSourceControl = 'ctrl'; require __DIR__ . '/style-source.php'; ?>
                                    <?php require __DIR__ . '/home-content-source.php'; ?>
                                    <p x-show="ctrl.responsive && previewDevice !== 'desktop'"
                                       class="-mt-0.5 mb-1.5 text-[10px] text-gray-400 flex items-center gap-1">
                                        <i class="ti" :class="controlResponsiveState(ctrl).overridden ? 'ti-adjustments' : 'ti-link'"></i>
                                        <span x-text="responsiveStatusText(controlResponsiveState(ctrl))"></span>
                                    </p>

                                    <template x-if="ctrl.type === 'about_layout'">
                                        <div data-about-layout-control class="space-y-3 rounded border border-blue-200 bg-blue-50/60 p-3">
                                            <div class="relative flex gap-3">
                                                <template x-for="column in aboutColumnCards()" :key="column.key">
                                                    <div class="flex-1 min-w-0 h-16 rounded border border-blue-200 bg-white px-3 flex flex-col items-center justify-center gap-1 text-blue-700">
                                                        <i class="ti text-lg" :class="'ti-' + column.icon"></i>
                                                        <span class="text-[11px] font-medium truncate max-w-full" x-text="column.label"></span>
                                                    </div>
                                                </template>
                                                <button type="button" @click="swapAboutColumns()"
                                                        :title="homeDynamicText.swapColumns"
                                                        class="absolute left-1/2 top-1/2 -translate-x-1/2 -translate-y-1/2 w-8 h-8 rounded-full border border-blue-300 bg-white shadow-sm text-blue-600 hover:bg-blue-600 hover:text-white inline-flex items-center justify-center transition">
                                                    <i class="ti ti-arrows-exchange text-base"></i>
                                                </button>
                                            </div>
                                            <div>
                                                <p class="mb-1.5 text-[10px] font-medium text-gray-500" x-text="homeDynamicText.aboutRatio"></p>
                                                <div class="grid grid-cols-5 gap-1">
                                                    <template x-for="ratio in aboutRatioOptions" :key="ratio.value">
                                                        <button type="button" @click="setAboutRatio(ratio.value)" :title="ratio.label"
                                                                class="h-11 rounded border bg-white px-1.5 py-1 transition"
                                                                :class="aboutRatioValue() === ratio.value ? 'border-blue-500 ring-1 ring-blue-200 text-blue-700' : 'border-gray-200 text-gray-500 hover:border-blue-300'">
                                                            <span class="flex h-4 gap-0.5">
                                                                <span class="rounded-sm bg-current opacity-70" :style="'flex:' + aboutRatioPreviewSpans(ratio)[0]"></span>
                                                                <span class="rounded-sm bg-current opacity-35" :style="'flex:' + aboutRatioPreviewSpans(ratio)[1]"></span>
                                                            </span>
                                                            <span class="mt-0.5 block text-[9px]" x-text="ratio.label"></span>
                                                        </button>
                                                    </template>
                                                </div>                                                <div class="mt-2 flex items-center gap-2">
                                                    <button type="button" @click="adjustAboutRatio(-1)"
                                                            :disabled="aboutRatioIndex() <= 0"
                                                            title="<?php echo e(__('blox_home_about_text_narrower')); ?>"
                                                            class="w-8 h-8 shrink-0 rounded border border-blue-200 bg-white text-blue-600 hover:bg-blue-600 hover:text-white disabled:opacity-30 disabled:cursor-not-allowed inline-flex items-center justify-center transition">
                                                        <i class="ti ti-chevron-left text-sm"></i>
                                                    </button>
                                                    <input type="range" min="0" max="4" step="1"
                                                           :value="aboutRatioIndex()"
                                                           @change="setAboutRatioIndex($event.target.value)"
                                                           :aria-label="homeDynamicText.aboutRatio"
                                                           class="block h-4 min-w-0 flex-1 cursor-ew-resize accent-blue-600">
                                                    <button type="button" @click="adjustAboutRatio(1)"
                                                            :disabled="aboutRatioIndex() >= aboutRatioOptions.length - 1"
                                                            title="<?php echo e(__('blox_home_about_text_wider')); ?>"
                                                            class="w-8 h-8 shrink-0 rounded border border-blue-200 bg-white text-blue-600 hover:bg-blue-600 hover:text-white disabled:opacity-30 disabled:cursor-not-allowed inline-flex items-center justify-center transition">
                                                        <i class="ti ti-chevron-right text-sm"></i>
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </template>

                                    <template x-if="ctrl.type === 'about_breakpoint'">
                                        <div class="grid grid-cols-2 gap-1 rounded border border-gray-200 bg-gray-50 p-1">
                                            <button type="button" @click="selEl.data[ctrl.key] = 'md'"
                                                    class="h-9 rounded text-xs transition inline-flex items-center justify-center gap-1.5"
                                                    :class="String(selEl.data[ctrl.key] || 'lg') === 'md' ? 'bg-white text-blue-600 shadow-sm ring-1 ring-blue-200' : 'text-gray-500 hover:text-blue-600'">
                                                <i class="ti ti-layout-columns text-sm"></i><?= __('blox_keep_two_columns') ?>
                                            </button>
                                            <button type="button" @click="selEl.data[ctrl.key] = 'lg'"
                                                    class="h-9 rounded text-xs transition inline-flex items-center justify-center gap-1.5"
                                                    :class="String(selEl.data[ctrl.key] || 'lg') === 'lg' ? 'bg-white text-blue-600 shadow-sm ring-1 ring-blue-200' : 'text-gray-500 hover:text-blue-600'">
                                                <i class="ti ti-layout-list text-sm"></i><?= __('blox_stack_single') ?>
                                            </button>
                                        </div>
                                    </template>

                                    <?php // 视频 URL 统一走可上传/选择的媒体控件；Banner 另有带封面预览的专用控件。 ?>
                                    <template x-if="['text','url'].indexOf(ctrl.type) !== -1">
                                        <input type="text" x-model="selEl.data[ctrl.key]" :placeholder="homeContentPlaceholder(ctrl)"
                                               :data-dynamic-key="ctrl.dynamic_tags ? ctrl.key : null" @input="ctrl.dynamic_tags && siteTagInput($event, ctrl.key)"
                                               :class="homeContentField(ctrl.key) ? 'placeholder:text-gray-600' : ''"
                                               class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm">
                                    </template>

                                    <template x-if="ctrl.type === 'video_url' && selEl && selEl.type === 'home-banner-item' && ctrl.key === 'video'">
                                        <?php require __DIR__ . '/banner-video-control.php'; ?>
                                    </template>

                                    <template x-if="ctrl.type === 'video_url' && !(selEl && selEl.type === 'home-banner-item' && ctrl.key === 'video')">
                                        <?php $videoControl = ['scope' => 'element', 'key' => 'ctrl.key', 'id' => 'blox-element-video', 'urlId' => 'blox-element-video-url']; require __DIR__ . '/video-control.php'; ?>
                                    </template>

                                    <template x-if="ctrl.type === 'textarea' && !ctrl.compact_richtext">
                                        <textarea x-model="selEl.data[ctrl.key]" rows="3" :placeholder="homeContentPlaceholder(ctrl)"
                                                  :class="homeContentField(ctrl.key) ? 'placeholder:text-gray-600' : ''"
                                                  class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm"></textarea>
                                    </template>
                                    <template x-if="ctrl.compact_richtext">
                                        <?php require __DIR__ . '/compact-richtext.php'; ?>
                                    </template>

                                    <template x-if="ctrl.type === 'faq_repeater'">
                                        <div data-testid="blox-accordion-items" class="space-y-2">
                                            <div class="flex items-center justify-between gap-2">
                                                <span class="text-[10px] text-gray-400"
                                                      x-text="accordionItems(selEl).length + ' / ' + (ctrl.max || 30)"></span>
                                                <button type="button" @click="addAccordionItem()"
                                                        data-testid="blox-accordion-add"
                                                        class="h-7 rounded border border-blue-200 bg-white px-2 text-[10px] font-medium text-blue-600 hover:border-blue-400 hover:bg-blue-50 inline-flex items-center gap-1">
                                                    <i class="ti ti-plus text-sm"></i>
                                                    <span x-text="ctrl.add_label || homeDynamicText.faqAdd"></span>
                                                </button>
                                            </div>
                                            <template x-for="(item, index) in accordionItems(selEl)" :key="accordionAnswerKey(index)">
                                                <div data-testid="blox-accordion-item" class="rounded border border-gray-200 bg-gray-50/70 p-2.5 space-y-2">
                                                    <div class="flex items-center gap-1">
                                                        <span class="min-w-0 flex-1 text-[10px] font-semibold text-gray-500"
                                                              x-text="(index + 1) + '. ' + (item.question || ctrl.new_title || homeDynamicText.faqNewQuestion)"></span>
                                                        <button type="button" @click.stop="moveAccordionItem(index, -1)"
                                                                :disabled="!accordionItemCanMove(index, -1)"
                                                                data-testid="blox-accordion-move-up"
                                                                title="<?= e(__('blox_ctx_move_up')) ?>" aria-label="<?= e(__('blox_ctx_move_up')) ?>"
                                                                class="w-7 h-7 rounded text-gray-400 hover:bg-white hover:text-blue-600 disabled:cursor-not-allowed disabled:text-gray-200 inline-flex items-center justify-center">
                                                            <i class="ti ti-arrow-up text-sm"></i>
                                                        </button>
                                                        <button type="button" @click.stop="moveAccordionItem(index, 1)"
                                                                :disabled="!accordionItemCanMove(index, 1)"
                                                                data-testid="blox-accordion-move-down"
                                                                title="<?= e(__('blox_ctx_move_down')) ?>" aria-label="<?= e(__('blox_ctx_move_down')) ?>"
                                                                class="w-7 h-7 rounded text-gray-400 hover:bg-white hover:text-blue-600 disabled:cursor-not-allowed disabled:text-gray-200 inline-flex items-center justify-center">
                                                            <i class="ti ti-arrow-down text-sm"></i>
                                                        </button>
                                                        <button type="button" @click.stop="deleteAccordionItem(index)"
                                                                data-testid="blox-accordion-delete"
                                                                :title="ctrl.delete_label || homeDynamicText.faqDelete" :aria-label="ctrl.delete_label || homeDynamicText.faqDelete"
                                                                class="w-7 h-7 rounded text-gray-400 hover:bg-red-50 hover:text-red-600 inline-flex items-center justify-center">
                                                            <i class="ti ti-trash text-sm"></i>
                                                        </button>
                                                    </div>
                                                    <div>
                                                        <label class="mb-1 block text-[10px] font-medium text-gray-500"
                                                               x-text="ctrl.title_label || homeDynamicText.faqQuestion"></label>
                                                        <input type="text" :value="item.question"
                                                               @input="setAccordionItem(index, 'question', $event.target.value)"
                                                               data-testid="blox-accordion-question"
                                                               class="w-full rounded border border-gray-200 bg-white px-2 py-1.5 text-sm">
                                                    </div>
                                                    <div data-testid="blox-accordion-answer">
                                                        <?php $compactRichtextFaq = true; require __DIR__ . '/compact-richtext.php'; $compactRichtextFaq = false; ?>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                    </template>

                                    <template x-if="ctrl.type === 'table_grid' && professionalFeatures.table.allowed">
                                        <button type="button" @click="openTableExpanded()" data-testid="blox-table-expand"
                                                class="w-full h-9 inline-flex items-center justify-center gap-2 rounded border border-gray-300 bg-white text-sm text-gray-700 hover:border-blue-400 hover:text-blue-700">
                                            <i class="ti ti-arrows-maximize" aria-hidden="true"></i><?= e(__('blox_table_expand')) ?>
                                        </button>
                                    </template>

                                    <?php require __DIR__ . '/items-repeater-control.php'; ?>

                                    <?php // 价格方案套餐编辑器由 yikai-builder 作者端模块输出 ?>
                                    <?php if (function_exists('do_action')) do_action('blox_editor_panel', 'pricing_plans'); ?>

                                    <template x-if="ctrl.type === 'org_repeater'">
                                        <div data-testid="blox-org-nodes" class="space-y-2">
                                            <div class="flex items-center justify-between gap-2 rounded border border-blue-100 bg-blue-50/60 px-2.5 py-2">
                                                <span class="text-[10px] leading-relaxed text-blue-700"
                                                      x-text="orgNodes(selEl).length + ' / ' + (ctrl.max || 100)"></span>
                                                <span class="text-[10px] text-blue-500"><?= e(__('blox_org_add_child')) ?> / <?= e(__('blox_org_add_sibling')) ?></span>
                                            </div>
                                            <template x-for="(item, index) in orgNodes(selEl)" :key="item.id">
                                                <div data-testid="blox-org-node"
                                                     class="rounded border border-gray-200 bg-gray-50/70 p-2.5 space-y-2"
                                                     :style="'margin-left:' + Math.min(orgNodeDepth(index) * 12, 36) + 'px'">
                                                    <div class="flex items-center gap-1">
                                                        <i class="ti text-sm text-gray-400"
                                                           :class="index === 0 ? 'ti-crown' : 'ti-git-branch'"></i>
                                                        <span class="min-w-0 flex-1 truncate text-[10px] font-semibold text-gray-500"
                                                              x-text="orgNodeLevelText(index) + ' · ' + (item.name || orgText.newName)"></span>
                                                        <button type="button" @click.stop="moveOrgNode(index, -1)"
                                                                :disabled="!orgNodeCanMove(index, -1)"
                                                                data-testid="blox-org-move-up"
                                                                title="<?= e(__('blox_ctx_move_up')) ?>" aria-label="<?= e(__('blox_ctx_move_up')) ?>"
                                                                class="w-6 h-6 rounded text-gray-400 hover:bg-white hover:text-blue-600 disabled:cursor-not-allowed disabled:text-gray-200 inline-flex items-center justify-center">
                                                            <i class="ti ti-arrow-up text-xs"></i>
                                                        </button>
                                                        <button type="button" @click.stop="moveOrgNode(index, 1)"
                                                                :disabled="!orgNodeCanMove(index, 1)"
                                                                data-testid="blox-org-move-down"
                                                                title="<?= e(__('blox_ctx_move_down')) ?>" aria-label="<?= e(__('blox_ctx_move_down')) ?>"
                                                                class="w-6 h-6 rounded text-gray-400 hover:bg-white hover:text-blue-600 disabled:cursor-not-allowed disabled:text-gray-200 inline-flex items-center justify-center">
                                                            <i class="ti ti-arrow-down text-xs"></i>
                                                        </button>
                                                        <button type="button" @click.stop="deleteOrgNode(index)"
                                                                :disabled="index === 0"
                                                                data-testid="blox-org-delete"
                                                                :title="orgText.deleteNode" :aria-label="orgText.deleteNode"
                                                                class="w-6 h-6 rounded text-gray-400 hover:bg-red-50 hover:text-red-600 disabled:cursor-not-allowed disabled:text-gray-200 inline-flex items-center justify-center">
                                                            <i class="ti ti-trash text-xs"></i>
                                                        </button>
                                                    </div>
                                                    <div class="grid grid-cols-1 gap-1.5">
                                                        <label class="block">
                                                            <span class="mb-1 block text-[9px] font-medium text-gray-400" x-text="orgText.name"></span>
                                                            <input type="text" :value="item.name"
                                                                   @input="setOrgNode(index, 'name', $event.target.value)"
                                                                   data-testid="blox-org-name"
                                                                   class="w-full rounded border border-gray-200 bg-white px-2 py-1.5 text-xs">
                                                        </label>
                                                        <label class="block">
                                                            <span class="mb-1 block text-[9px] font-medium text-gray-400" x-text="orgText.title"></span>
                                                            <input type="text" :value="item.title"
                                                                   @input="setOrgNode(index, 'title', $event.target.value)"
                                                                   data-testid="blox-org-title"
                                                                   class="w-full rounded border border-gray-200 bg-white px-2 py-1.5 text-xs">
                                                        </label>
                                                    </div>
                                                    <div class="flex gap-1.5">
                                                        <button type="button" @click.stop="addOrgNode(index, 'child')"
                                                                data-testid="blox-org-add-child"
                                                                class="flex-1 h-7 rounded border border-blue-200 bg-white text-[10px] font-medium text-blue-600 hover:border-blue-400 hover:bg-blue-50 inline-flex items-center justify-center gap-1">
                                                            <i class="ti ti-corner-down-right text-xs"></i><span x-text="orgText.addChild"></span>
                                                        </button>
                                                        <button type="button" @click.stop="addOrgNode(index, 'sibling')"
                                                                :disabled="index === 0"
                                                                data-testid="blox-org-add-sibling"
                                                                class="flex-1 h-7 rounded border border-gray-200 bg-white text-[10px] font-medium text-gray-600 hover:border-blue-300 hover:text-blue-600 disabled:cursor-not-allowed disabled:text-gray-300 inline-flex items-center justify-center gap-1">
                                                            <i class="ti ti-git-branch text-xs"></i><span x-text="orgText.addSibling"></span>
                                                        </button>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                    </template>

                                    <?php // richtext：系统编辑器是主入口（点开即 TinyMCE 弹窗），
                                          // 下方摘要预览让人不点开也知道内容；HTML 源码收进折叠当备用 ?>
                                    <template x-if="ctrl.type === 'richtext'">
                                        <div x-data="{ showSrc: false }">
                                            <button type="button"
                                                    @click="openRte(() => selEl.data[ctrl.key], v => selEl.data[ctrl.key] = v, !!ctrl.dynamic_tags)"
                                                    data-testid="blox-richtext-edit"
                                                    class="w-full inline-flex items-center justify-center gap-1.5 text-sm text-white bg-blue-600 hover:bg-blue-500 rounded-lg py-2 transition">
                                                <i class="ti ti-edit text-base"></i><?= __('blox_edit_content') ?>
                                            </button>
                                            <p class="mt-1.5 text-xs text-gray-500 bg-gray-50 border border-gray-100 rounded px-2 py-1.5 leading-relaxed break-words"
                                               x-text="(String(selEl.data[ctrl.key] || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim() || <?= e($jt('blox_no_content_yet')) ?>).slice(0, 80)"></p>
                                            <button type="button" @click="showSrc = !showSrc"
                                                    class="mt-1 text-[10px] text-gray-400 hover:text-gray-600"
                                                    x-text="showSrc ? <?= e($jt('blox_collapse_html')) ?> : 'HTML'"></button>
                                            <textarea x-show="showSrc" x-cloak x-model="selEl.data[ctrl.key]" rows="5"
                                                      class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs font-mono mt-1"></textarea>
                                        </div>
                                    </template>

                                    <template x-if="ctrl.type === 'select' && !ctrl.option_icons && !ctrl.option_preview && ctrl.key !== 'faq_style'">
                                        <select :value="controlValue(ctrl)"
                                                @change="setControlValue(ctrl, $event.target.value)"
                                                :data-testid="'blox-control-' + ctrl.key"
                                                class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm bg-white">
                                            <template x-for="(lbl, val) in controlOptions(ctrl)" :key="val">
                                                <option :value="val" :selected="controlValue(ctrl) === val" x-text="lbl"></option>
                                            </template>
                                        </select>
                                    </template>

                                    <template x-if="ctrl.type === 'select' && ctrl.key === 'faq_style'">
                                        <div class="grid gap-2" role="group" :aria-label="ctrl.label" data-testid="blox-control-faq_style">
                                            <template x-for="(lbl, val) in controlOptions(ctrl)" :key="val">
                                                <button type="button" @click="setControlValue(ctrl, val)"
                                                        :data-testid="'blox-faq-style-' + val" :aria-label="lbl"
                                                        :aria-pressed="controlValue(ctrl) === val"
                                                        class="flex min-h-[68px] min-w-0 items-center gap-3 rounded-lg border bg-white px-3 py-2 text-left transition hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100"
                                                        :class="controlValue(ctrl) === val ? 'border-blue-500 bg-blue-50/60 ring-1 ring-blue-200' : 'border-gray-200'">
                                                    <span aria-hidden="true" class="flex h-11 w-16 shrink-0 flex-col"
                                                          :class="val === 'default' ? 'divide-y divide-gray-200 rounded border border-gray-200 bg-white' : (val === 'divided' ? 'divide-y divide-gray-300' : 'gap-1')">
                                                        <span class="flex min-h-0 flex-1 items-center justify-between px-1.5"
                                                              :class="val === 'soft' ? 'rounded border border-gray-200 bg-gray-100' : ''">
                                                            <span class="h-1 w-6 rounded-sm bg-gray-400"></span>
                                                            <i class="ti text-[10px] text-gray-500" :class="val === 'default' ? 'ti-chevron-down' : 'ti-minus'"></i>
                                                        </span>
                                                        <span class="flex min-h-0 flex-1 items-center justify-between px-1.5"
                                                              :class="val === 'soft' ? 'rounded border border-gray-200 bg-gray-100' : ''">
                                                            <span class="h-1 w-8 rounded-sm bg-gray-300"></span>
                                                            <i class="ti text-[10px] text-gray-500" :class="val === 'default' ? 'ti-chevron-down' : 'ti-plus'"></i>
                                                        </span>
                                                    </span>
                                                    <span class="min-w-0 break-words text-xs font-medium leading-5 text-gray-700" x-text="lbl"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </template>

                                    <?php // 按钮样式使用真实的小按钮预览，让新手按视觉选择，不必先理解变体术语。 ?>
                                    <template x-if="ctrl.type === 'button_style'">
                                        <div class="grid grid-cols-2 gap-2" role="group" :aria-label="ctrl.label"
                                             :data-testid="'blox-control-' + ctrl.key">
                                            <template x-for="(lbl, val) in controlOptions(ctrl)" :key="val">
                                                <button type="button" @click="setControlValue(ctrl, val)"
                                                        :data-testid="'blox-button-style-' + val"
                                                        :aria-label="lbl" :aria-pressed="controlValue(ctrl) === val"
                                                        class="flex min-h-[72px] min-w-0 flex-col items-center justify-center rounded-lg border bg-white px-2 py-2 text-center transition hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100"
                                                        :class="controlValue(ctrl) === val ? 'border-blue-500 bg-blue-50/60 ring-1 ring-blue-200' : 'border-gray-200'">
                                                    <span class="mx-auto inline-flex w-16 min-w-0 max-w-full items-center justify-center rounded-md border px-1.5 py-1 text-[11px] font-medium leading-4 transition"
                                                          :style="buttonStylePreviewStyle(val)"><?= e(__('blox_el_button')) ?></span>
                                                    <span class="mt-1.5 block max-w-full break-words text-[11px] font-medium leading-4 text-gray-600" x-text="lbl"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </template>

                                    <?php // 按钮图标位置使用左右排列示意图，避免用户凭文字猜测图标会出现在哪里。 ?>
                                    <template x-if="ctrl.type === 'button_icon_position'">
                                        <div class="grid grid-cols-2 gap-2" role="group" :aria-label="ctrl.label"
                                             :data-testid="'blox-control-' + ctrl.key">
                                            <template x-for="(lbl, val) in controlOptions(ctrl)" :key="val">
                                                <button type="button" @click="setControlValue(ctrl, val)"
                                                        :data-testid="'blox-button-icon-position-' + val"
                                                        :aria-label="lbl" :aria-pressed="controlValue(ctrl) === val"
                                                        class="flex min-h-[72px] min-w-0 flex-col items-center justify-center rounded-lg border bg-white px-2 py-2 text-center transition hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100"
                                                        :class="controlValue(ctrl) === val ? 'border-blue-500 bg-blue-50/60 ring-1 ring-blue-200' : 'border-gray-200'">
                                                    <span class="mx-auto inline-flex w-16 min-w-0 max-w-full items-center justify-center gap-1 rounded-md border border-gray-300 bg-white px-1.5 py-1 text-[11px] font-medium leading-4 text-gray-700 shadow-sm">
                                                        <template x-if="val === 'left'"><i aria-hidden="true" class="ti ti-star shrink-0 text-blue-500"></i></template>
                                                        <span><?= e(__('blox_el_button')) ?></span>
                                                        <template x-if="val === 'right'"><i aria-hidden="true" class="ti ti-star shrink-0 text-blue-500"></i></template>
                                                    </span>
                                                    <span class="mt-1.5 block max-w-full break-words text-[11px] font-medium leading-4 text-gray-600" x-text="lbl"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </template>

                                    <?php // 悬停效果用静态小预览表达变化，实际效果由按钮元素保存的值控制。 ?>
                                    <template x-if="ctrl.type === 'button_hover_effect'">
                                        <div class="grid grid-cols-2 gap-2" role="group" :aria-label="ctrl.label"
                                             :data-testid="'blox-control-' + ctrl.key">
                                            <template x-for="(lbl, val) in controlOptions(ctrl)" :key="val">
                                                <button type="button" @click="setControlValue(ctrl, val)"
                                                        :data-testid="'blox-button-hover-effect-' + val"
                                                        :aria-label="lbl" :aria-pressed="controlValue(ctrl) === val"
                                                        class="flex min-h-[72px] min-w-0 flex-col items-center justify-center rounded-lg border bg-white px-2 py-2 text-center transition hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100"
                                                        :class="controlValue(ctrl) === val ? 'border-blue-500 bg-blue-50/60 ring-1 ring-blue-200' : 'border-gray-200'">
                                                    <span class="mx-auto inline-flex w-16 min-w-0 max-w-full items-center justify-center rounded-md border border-gray-300 bg-primary px-1.5 py-1 text-[11px] font-medium leading-4 text-white"
                                                          :style="val === 'lift' ? 'transform:translateY(-3px);box-shadow:0 4px 10px rgba(15,23,42,.24)' : (val === 'bright' ? 'filter:brightness(.82);box-shadow:inset 0 0 0 999px rgba(0,0,0,.08)' : (val === 'none' ? 'opacity:.55;background:#94a3b8;border-color:#94a3b8' : ''))">
                                                        <?= e(__('blox_el_button')) ?>
                                                    </span>
                                                    <span class="mt-1.5 flex max-w-full items-center justify-center gap-1 text-[11px] font-medium leading-4 text-gray-600">
                                                        <template x-if="val === 'lift'"><i aria-hidden="true" class="ti ti-arrow-up shrink-0 text-[10px] text-blue-500"></i></template>
                                                        <template x-if="val === 'bright'"><i aria-hidden="true" class="ti ti-sun shrink-0 text-[10px] text-blue-500"></i></template>
                                                        <template x-if="val === 'none'"><i aria-hidden="true" class="ti ti-ban shrink-0 text-[10px] text-gray-400"></i></template>
                                                        <span class="min-w-0 break-words" x-text="lbl"></span>
                                                    </span>
                                                </button>
                                            </template>
                                        </div>
                                    </template>

                                    <?php // schema 带 option_icons 的 select → 图标按钮组（方向/对齐这类
                                          // 方位语义选项，图标比文字下拉直观；悬停出完整文字说明） ?>
                                    <template x-if="ctrl.type === 'select' && ctrl.option_icons">
                                        <div :class="ctrl.option_columns === 3 ? 'grid grid-cols-3 gap-1' : (ctrl.key === 'animation' ? 'grid grid-cols-4 gap-1' : 'flex gap-1')">
                                            <template x-for="(lbl, val) in controlOptions(ctrl)" :key="val">
                                                <button type="button" @click="setControlValue(ctrl, val)" :title="lbl"
                                                        :aria-label="lbl"
                                                        :aria-pressed="controlValue(ctrl) === val"
                                                        class="flex-1 h-8 rounded border inline-flex items-center justify-center transition"
                                                        :class="controlValue(ctrl) === val ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200 hover:text-blue-500'">
                                                    <i class="ti text-base" :class="'ti-' + ctrl.option_icons[val]"></i>
                                                </button>
                                            </template>
                                        </div>
                                    </template>

                                    <template x-if="ctrl.type === 'number'">
                                        <input type="number" :value="controlValue(ctrl)"
                                               :id="ctrl.allow_empty ? 'blox-number-' + ctrl.key : null"
                                               :aria-describedby="ctrl.allow_empty && ctrl.help ? 'blox-number-help-' + ctrl.key : null"
                                               @input="setControlValue(ctrl, ctrl.allow_empty && $event.target.value === '' ? '' : Number($event.target.value))"
                                               :min="ctrl.min ?? null" :max="ctrl.max ?? null" :step="ctrl.step ?? null"
                                               :placeholder="ctrl.placeholder ?? (ctrl.default ?? '')"
                                               class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm">
                                    </template>

                                    <template x-if="ctrl.type === 'css_length'">
                                        <div class="flex items-center gap-2" :data-testid="'blox-control-' + ctrl.key">
                                            <input type="number" :value="cssLengthValue(ctrl)" @input="setCssLengthValue(ctrl, $event.target.value)"
                                                   :min="ctrl.min ?? null" :max="ctrl.max ?? null" :step="ctrl.step ?? 1"
                                                   :placeholder="cssLengthPlaceholder(ctrl)"
                                                   class="min-w-0 flex-1 border border-gray-200 rounded px-2 py-1.5 text-sm">
                                            <span x-show="ctrl.unit" class="shrink-0 text-xs text-gray-400" x-text="ctrl.unit"></span>
                                        </div>
                                    </template>

                                    <template x-if="ctrl.type === 'range'">
                                        <div class="flex items-center gap-3" :data-testid="'blox-control-' + ctrl.key">
                                            <input type="range" :value="controlValue(ctrl)"
                                                   @input="setControlValue(ctrl, Number($event.target.value))"
                                                   :min="ctrl.min ?? 0" :max="ctrl.max ?? 100" :step="ctrl.step ?? 1"
                                                   class="block h-4 min-w-0 flex-1 cursor-ew-resize accent-blue-600">
                                            <output class="w-11 shrink-0 rounded border border-gray-200 bg-gray-50 px-1.5 py-1 text-center text-xs text-gray-600"
                                                    x-text="controlValue(ctrl) + '%'">0%</output>
                                        </div>
                                    </template>

                                    <template x-if="ctrl.type === 'checkbox'">
                                        <label class="flex items-center gap-2 cursor-pointer">
                                            <input type="checkbox" class="rounded border-gray-300"
                                                   :checked="BloxControlRules.checkboxValue(controlValue(ctrl))"
                                                   @change="setControlValue(ctrl, $event.target.checked)">
                                            <span class="text-xs font-medium text-gray-600" x-text="ctrl.label"></span>
                                        </label>
                                    </template>

                                    <template x-if="ctrl.type === 'color'">
                                        <div>
                                            <button type="button"
                                                    @click="openEditorColorPicker($event, 'control-' + ctrl.key, ctrl.label, controlValue(ctrl), '#000000', true, value => setControlValue(ctrl, value))"
                                                    data-testid="blox-color-picker-trigger"
                                                    class="flex h-10 w-full items-center gap-2 rounded border border-gray-200 bg-white px-2 text-left hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100">
                                                <span class="h-7 w-9 shrink-0 rounded border border-black/10" :style="'background:' + colorFieldPreview(controlValue(ctrl), '#000000')"></span>
                                                <span class="min-w-0 flex-1 truncate text-sm text-gray-700" x-text="colorFieldLabel(controlValue(ctrl), <?= e($jt('blox_empty_default')) ?>)"></span>
                                                <i class="ti ti-chevron-down text-sm text-gray-400"></i>
                                            </button>
                                            <p x-show="selEl && selEl.type === 'home-block' && selEl.data.block_type === 'cta' && ctrl.key === 'bg_color' && homeContentImageValue('bg_image')"
                                               class="mt-1 text-[10px] leading-relaxed text-amber-700">
                                                <?= e(__('blox_home_cta_color_covered_hint')) ?>
                                            </p>
                                        </div>
                                    </template>

                                    <?php // icon：旧值无前缀时使用 Tabler；Bootstrap 图标保存为 bi:<name>。 ?>
                                    <template x-if="ctrl.type === 'icon'">
                                        <div>
                                            <div class="flex items-center gap-1.5">
                                                <span class="w-9 h-9 rounded border border-gray-200 flex items-center justify-center text-gray-600 shrink-0">
                                                    <i class="text-lg" :class="iconClass(selEl.data[ctrl.key])"></i>
                                                </span>
                                                <input type="text" x-model="selEl.data[ctrl.key]" data-testid="blox-icon-value" placeholder="<?= e(__('blox_icon_ph')) ?>"
                                                       class="flex-1 min-w-0 border border-gray-200 rounded px-2 py-1.5 text-sm focus:border-blue-400 focus:outline-none focus:ring-2 focus:ring-blue-50">
                                                <button type="button" x-show="String(selEl.data[ctrl.key] || 'none') !== 'none'"
                                                        @click="selEl.data[ctrl.key] = 'none'"
                                                        data-testid="blox-icon-clear"
                                                        title="<?= e(__('blox_clear')) ?>" aria-label="<?= e(__('blox_clear')) ?>"
                                                        class="h-9 w-8 shrink-0 rounded border border-gray-200 bg-white text-gray-400 hover:border-red-200 hover:bg-red-50 hover:text-red-500 inline-flex items-center justify-center transition">
                                                    <i class="ti ti-x text-sm"></i>
                                                </button>
                                                <button type="button" data-testid="blox-icon-library-toggle"
                                                        @click="toggleIconPicker(ctrl.key, selEl.data[ctrl.key])"
                                                        class="shrink-0 text-xs text-blue-500 hover:text-blue-600 border border-blue-200 hover:border-blue-400 rounded px-2 py-1.5 transition"
                                                        x-text="iconPick === ctrl.key ? <?= e($jt('blox_collapse')) ?> : <?= e($jt('blox_icon_library')) ?>"></button>
                                            </div>
                                            <div x-show="iconPick === ctrl.key" x-cloak
                                                 class="mt-2 border border-gray-200 rounded-lg p-2 bg-gray-50">
                                                <div class="mb-2" data-testid="blox-business-icon-presets">
                                                    <div class="mb-1.5 flex items-center justify-between gap-2">
                                                        <span class="text-[10px] font-semibold text-gray-600"><?= e(__('blox_business_icons')) ?></span>
                                                        <span class="text-[10px] text-gray-400"><?= e(__('blox_business_icons_hint')) ?></span>
                                                    </div>
                                                    <div class="grid grid-cols-3 gap-1">
                                                        <template x-for="preset in businessIconPresets" :key="preset.icon">
                                                            <button type="button" @click="selectBusinessIcon(ctrl.key, preset)"
                                                                    :title="preset.label" :data-testid="'blox-business-icon-' + preset.icon"
                                                                    class="yk-icon-interactive min-h-10 rounded border border-gray-200 bg-white px-1 py-1 text-gray-600 transition hover:border-blue-400 hover:text-blue-600 focus:outline-none focus:ring-2 focus:ring-blue-100">
                                                                <i aria-hidden="true" class="text-base" :class="[iconClass(preset.icon), 'yk-icon-motion yk-icon-motion--' + preset.motion]"></i>
                                                                <span class="mt-0.5 block truncate text-[10px] leading-tight" x-text="preset.label"></span>
                                                            </button>
                                                        </template>
                                                    </div>
                                                </div>
                                                <div class="grid grid-cols-2 gap-1 mb-2" role="group" aria-label="Icon library">
                                                    <button type="button" @click="setIconProvider('tabler')" data-testid="blox-icon-provider-tabler"
                                                            class="h-7 rounded border text-[10px] font-medium transition"
                                                            :class="iconProvider === 'tabler' ? 'border-blue-500 bg-blue-500 text-white' : 'border-gray-200 text-gray-600 hover:border-blue-300'">Tabler</button>
                                                    <button type="button" @click="setIconProvider('bootstrap')" data-testid="blox-icon-provider-bootstrap"
                                                            class="h-7 rounded border text-[10px] font-medium transition"
                                                            :class="iconProvider === 'bootstrap' ? 'border-blue-500 bg-blue-500 text-white' : 'border-gray-200 text-gray-600 hover:border-blue-300'">Bootstrap</button>
                                                    <template x-for="set in iconSets" :key="'icon-set-' + set.prefix">
                                                        <button type="button" @click="setIconProvider(set.prefix)" :data-testid="'blox-icon-provider-' + set.prefix"
                                                                class="h-7 rounded border text-[10px] font-medium transition truncate px-1"
                                                                :class="iconProvider === set.prefix ? 'border-blue-500 bg-blue-500 text-white' : 'border-gray-200 text-gray-600 hover:border-blue-300'"
                                                                x-text="set.label"></button>
                                                    </template>
                                                </div>
                                                <input type="text" x-model="iconQuery" data-testid="blox-icon-search" placeholder="<?= e(__('blox_icon_search_ph')) ?>"
                                                       class="w-full border border-gray-200 rounded px-2 py-1 text-xs mb-2">
                                                <div class="flex flex-wrap gap-1 max-h-40 overflow-y-auto blox-scroll">
                                                    <template x-for="ic in iconMatches()" :key="ic">
                                                        <button type="button" @click="selEl.data[ctrl.key] = ic" :title="ic" :data-testid="'blox-icon-option-' + ic.replace(':', '-')"
                                                                class="w-8 h-8 flex items-center justify-center rounded border transition"
                                                                :class="selEl.data[ctrl.key] === ic ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 bg-white text-gray-600 hover:border-blue-400 hover:text-blue-500'">
                                                            <i class="text-base" :class="iconClass(ic)"></i>
                                                        </button>
                                                    </template>
                                                </div>
                                                <p class="text-[10px] text-gray-400 mt-1.5" x-text="iconHint()"></p>
                                            </div>
                                        </div>
                                    </template>

                                    <?php // image：图片地址 + 缩略预览 + 媒体库选图（复用 openMedia 弹窗） ?>
                                    <template x-if="ctrl.type === 'image'">
                                        <div>
                                            <?php require __DIR__ . '/home-image-control.php'; ?>
                                            <?php require __DIR__ . '/banner-image-control.php'; ?>
                                            <template x-if="selEl && selEl.type !== 'home-banner-item' && !BloxHomeContentPanel.isImage(selEl, ctrl.key)">
                                                <?php $imageControl = ['scope' => 'element', 'key' => 'ctrl.key', 'id' => 'blox-element-image', 'urlId' => 'blox-element-image-url']; require __DIR__ . '/image-control.php'; ?>
                                            </template>
                                        </div>
                                    </template>

                                    <?php // 未覆盖的控件类型：明说，而不是静默留空 ?>
                                    <template x-if="['text','url','video_url','textarea','richtext','select','button_style','button_icon_position','button_hover_effect','number','range','css_length','checkbox','color','icon','image','about_layout','about_breakpoint','faq_repeater','org_repeater','pricing_plans','table_grid','items_repeater'].indexOf(ctrl.type) === -1">
                                        <p class="text-[10px] text-amber-600 leading-relaxed">
                                            <?= __('blox_ctrl_unsupported_pre') ?>（<span x-text="ctrl.type"></span>）<?= __('blox_ctrl_unsupported_post') ?>
                                        </p>
                                    </template>
                                    <template x-if="ctrl.help">
                                        <p class="mt-1 text-[10px] text-gray-400 leading-relaxed"
                                           :id="ctrl.allow_empty ? 'blox-number-help-' + ctrl.key : null"
                                           :data-testid="ctrl.key === 'bg_image' ? 'blox-element-background-image-help' : null"
                                           x-text="ctrl.help"></p>
                                    </template>
                                </div>
                                </div>
                            </template>
                            </div>
                            <?php // 高级配置放在样式页签最后：ID / 类 / 属性 / 自定义 CSS ?>
                            <?php require __DIR__ . '/element-advanced.php'; ?>
                        </div>
                    </template>

                    <?php /* 区块标题字段：按元素式交互单独编辑，不再混入整块设置。sel 用面板别名，见 sectionPanelScope() */ ?>
                    <template x-if="sel && selectedSectionField">
                        <div class="space-y-5" x-data="sectionPanelScope()">
                            <div x-show="panelTab === 'content'" class="space-y-4">
                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"
                                           x-text="sectionFieldName(selectedSectionField)"></label>
                                    <textarea rows="4" x-model="sel.settings[selectedSectionField]"
                                              :placeholder="selectedSectionField === 'subtitle' ? <?= e($jt('blox_ph_section_subtitle')) ?> : <?= e($jt('blox_ph_section_title')) ?>"
                                              class="w-full resize-y border border-gray-200 rounded px-2.5 py-2 text-sm leading-relaxed"></textarea>
                                </div>
                                <div x-show="selectedSectionField === 'title'">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_heading_level') ?></label>
                                    <div class="grid grid-cols-3 gap-1">
                                        <template x-for="tag in ['h2', 'h3', 'h4']" :key="tag">
                                            <button type="button" @click="sel.settings.title_tag = tag"
                                                    class="h-8 rounded border text-xs font-semibold uppercase transition"
                                                    :class="(sel.settings.title_tag || 'h2') === tag ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'"
                                                    x-text="tag"></button>
                                        </template>
                                    </div>
                                </div>
                                <button type="button" @click="sel.settings[selectedSectionField] = ''"
                                        class="w-full h-9 rounded border border-red-200 text-xs text-red-500 hover:bg-red-50 transition inline-flex items-center justify-center gap-1.5">
                                    <i class="ti ti-trash text-sm"></i><?= __('blox_clear_field') ?>
                                </button>
                            </div>

                            <?php // 与首页动态区块标题一致：外观选项在「内容」页签直接可见，「样式」页签同样可改 ?>
                            <div x-show="panelTab === 'content' || panelTab === 'style'" class="space-y-5" data-testid="blox-section-field-style">
                                <p x-show="panelTab === 'content'" class="border-t border-gray-100 pt-4 text-[11px] font-semibold uppercase tracking-wide text-gray-400"><?= e(__('blox_tab_style')) ?></p>
                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_align') ?></label>
                                    <div class="grid grid-cols-3 gap-1">
                                        <template x-for="opt in [{k:'left',i:'align-left'},{k:'center',i:'align-center'},{k:'right',i:'align-right'}]" :key="opt.k">
                                            <button type="button" @click="sel.settings.title_align = opt.k"
                                                    class="h-8 rounded border inline-flex items-center justify-center transition"
                                                    :class="(sel.settings.title_align || 'center') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'">
                                                <i class="ti text-base" :class="'ti-' + opt.i"></i>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_font_size') ?></label>
                                    <div class="grid grid-cols-4 gap-1">
                                        <template x-for="opt in (selectedSectionField === 'subtitle' ? [{k:'sm',l:<?= e($jt('blox_spacing_sm')) ?>},{k:'md',l:<?= e($jt('blox_spacing_md')) ?>},{k:'lg',l:<?= e($jt('blox_spacing_lg')) ?>}] : [{k:'sm',l:<?= e($jt('blox_spacing_sm')) ?>},{k:'md',l:<?= e($jt('blox_spacing_md')) ?>},{k:'lg',l:<?= e($jt('blox_spacing_lg')) ?>},{k:'xl',l:<?= e($jt('blox_spacing_xl')) ?>}])" :key="opt.k">
                                            <button type="button" @click="sel.settings[selectedSectionField + '_size'] = opt.k"
                                                    class="h-8 rounded border text-xs transition"
                                                    :class="(sel.settings[selectedSectionField + '_size'] || 'md') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'"
                                                    x-text="opt.l"></button>
                                        </template>
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_text_color') ?></label>
                                    <button type="button"
                                            @click="openEditorColorPicker($event, 'section-field-color', <?= e($jt('blox_text_color')) ?>, sel.settings[selectedSectionField + '_color'], selectedSectionField === 'subtitle' ? '#6b7280' : '#111827', true, value => sel.settings[selectedSectionField + '_color'] = value)"
                                            class="flex h-10 w-full items-center gap-2 rounded border border-gray-200 bg-white px-2 text-left hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100">
                                        <span class="h-7 w-9 shrink-0 rounded border border-black/10" :style="'background:' + colorFieldPreview(sel.settings[selectedSectionField + '_color'], selectedSectionField === 'subtitle' ? '#6b7280' : '#111827')"></span>
                                        <span class="min-w-0 flex-1 truncate text-sm text-gray-700" x-text="colorFieldLabel(sel.settings[selectedSectionField + '_color'], <?= e($jt('blox_empty_theme_default')) ?>)"></span>
                                        <i class="ti ti-chevron-down text-sm text-gray-400"></i>
                                    </button>
                                </div>
                                <div data-testid="blox-section-title-animation">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= e(__('blox_anim')) ?></label>
                                    <select x-model="sel.settings.title_animation" class="w-full h-9 border border-gray-200 rounded px-2 text-sm bg-white">
                                        <?php foreach (['' => 'blox_anim_default_fade_up', 'none' => 'blox_anim_none', 'fade' => 'blox_anim_fade', 'fade-up' => 'blox_anim_fade_up', 'fade-down' => 'blox_anim_fade_down', 'fade-left' => 'blox_anim_fade_left', 'fade-right' => 'blox_anim_fade_right', 'zoom-in' => 'blox_anim_zoom'] as $animKey => $animLabel): ?>
                                        <option value="<?= e($animKey) ?>"><?= e(__($animLabel)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <p class="mt-1 text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_section_title_animation_help')) ?></p>
                                </div>
                                <?php // 标题装饰：与首页动态区块同一套选项，普通区块标题也能单独定义 ?>
                                <template x-if="selectedSectionField === 'title'">
                                    <div class="space-y-5 border-t border-gray-100 pt-4" data-testid="blox-section-title-decor">
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= e(__('blox_home_title_decor')) ?></label>
                                            <div class="grid grid-cols-4 gap-1">
                                                <?php foreach (['inherit' => 'settings', 'line' => 'minus', 'dot' => 'point', 'none' => 'ban'] as $decorKey => $decorIcon): ?>
                                                <button type="button" @click="sel.settings.title_decor_style = '<?= $decorKey ?>'"
                                                        title="<?= e(__('blox_home_title_decor_' . $decorKey)) ?>" aria-label="<?= e(__('blox_home_title_decor_' . $decorKey)) ?>"
                                                        class="h-8 rounded border inline-flex items-center justify-center transition"
                                                        :class="(sel.settings.title_decor_style || 'inherit') === '<?= $decorKey ?>' ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'">
                                                    <i class="ti ti-<?= $decorIcon ?> text-base"></i>
                                                </button>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                        <template x-if="sel.settings.title_decor_style !== 'none'">
                                            <div class="space-y-5">
                                                <div>
                                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= e(__('blox_home_title_decor_align')) ?></label>
                                                    <div class="grid grid-cols-4 gap-1">
                                                        <?php foreach (['inherit' => 'settings', 'left' => 'align-left', 'center' => 'align-center', 'right' => 'align-right'] as $decorKey => $decorIcon): ?>
                                                        <button type="button" @click="sel.settings.title_decor_align = '<?= $decorKey ?>'"
                                                                title="<?= e(__('blox_home_title_decor_' . $decorKey)) ?>" aria-label="<?= e(__('blox_home_title_decor_' . $decorKey)) ?>"
                                                                class="h-8 rounded border inline-flex items-center justify-center transition"
                                                                :class="(sel.settings.title_decor_align || 'inherit') === '<?= $decorKey ?>' ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'">
                                                            <i class="ti ti-<?= $decorIcon ?> text-base"></i>
                                                        </button>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </div>
                                                <div>
                                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= e(__('blox_home_title_decor_color')) ?></label>
                                                    <button type="button"
                                                            @click="openEditorColorPicker($event, 'section-title-decor-color', <?= e($jt('blox_home_title_decor_color')) ?>, sel.settings.title_decor_color, '#3b82f6', true, value => sel.settings.title_decor_color = value)"
                                                            class="flex h-10 w-full items-center gap-2 rounded border border-gray-200 bg-white px-2 text-left hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100">
                                                        <span class="h-7 w-9 shrink-0 rounded border border-black/10" :style="'background:' + colorFieldPreview(sel.settings.title_decor_color, '#3b82f6')"></span>
                                                        <span class="min-w-0 flex-1 truncate text-sm text-gray-700" x-text="colorFieldLabel(sel.settings.title_decor_color, <?= e($jt('blox_empty_theme_default')) ?>)"></span>
                                                        <i class="ti ti-chevron-down text-sm text-gray-400"></i>
                                                    </button>
                                                </div>
                                                <div class="grid grid-cols-2 gap-3">
                                                    <label class="block text-xs font-medium text-gray-600"><?= e(__('blox_home_title_decor_width')) ?>
                                                        <input type="number" min="0" max="240" x-model.number="sel.settings.title_decor_width"
                                                               class="mt-1.5 w-full h-8 border border-gray-200 rounded px-2 text-sm">
                                                    </label>
                                                    <label class="block text-xs font-medium text-gray-600"><?= e(__('blox_home_title_decor_gap')) ?>
                                                        <input type="number" min="0" max="80" x-model.number="sel.settings.title_decor_gap"
                                                               class="mt-1.5 w-full h-8 border border-gray-200 rounded px-2 text-sm">
                                                    </label>
                                                </div>
                                                <p class="text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_home_title_decor_default_help')) ?></p>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                                <?php // 与标题元素一致：样式页签最后是 ID / 类 / 属性 / 自定义 CSS ?>
                                <?php require __DIR__ . '/section-field-advanced.php'; ?>
                            </div>
                        </div>
                    </template>

                    <?php /* ── 区块设置：内容 / 样式 两页签。sel 用面板别名，见 sectionPanelScope() ── */ ?>
                    <template x-if="sel && !selEl && !selectedSectionField && panelTab !== 'condition'">
                        <div x-data="sectionPanelScope()">
                            <div x-show="panelTab === 'content' && (!ctaQuickTarget() || ctaQuickDetails || ctrlQuery.trim() || modifiedOnly)" class="space-y-5">
                                <template x-if="selLayer === 'con'">
                                    <p class="text-xs text-gray-400 leading-relaxed">
                                        <?= __('blox_container_help') ?>
                                    </p>
                                </template>
                                <template x-if="selLayer === 'col'">
                                    <p class="text-xs text-gray-400 leading-relaxed">
                                        <?= __('blox_column_help') ?>
                                    </p>
                                </template>
                                <div x-show="selLayer === 'sec'" data-testid="blox-section-name-control">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"
                                           for="blox-section-name"><?= e(__('blox_section_name')) ?></label>
                                    <div class="flex items-center gap-2">
                                        <input id="blox-section-name" type="text" x-model="sel.name"
                                               maxlength="<?= BloxDocumentPipeline::SECTION_NAME_MAX ?>"
                                               @blur="normalizeSectionName(sel)"
                                               @keydown.enter.prevent="$event.target.blur()"
                                               data-testid="blox-section-name"
                                               :placeholder="automaticSectionLabel(sel, selectedSi)"
                                               class="flex-1 min-w-0 h-9 border border-gray-200 rounded px-2.5 text-sm">
                                        <button type="button" x-show="sectionLabelText(sel.name || '', sectionLabelPolicy.titleMax)"
                                                @click="clearSectionName(sel)"
                                                data-testid="blox-section-name-reset"
                                                title="<?= e(__('blox_section_name_reset')) ?>"
                                                aria-label="<?= e(__('blox_section_name_reset')) ?>"
                                                class="w-9 h-9 shrink-0 rounded border border-gray-200 text-gray-500 hover:border-blue-300 hover:text-blue-600 transition inline-flex items-center justify-center">
                                            <i class="ti ti-refresh text-base" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                    <p class="mt-1.5 text-[10px] text-gray-500 leading-relaxed">
                                        <span><?= e(__('blox_section_name_auto')) ?></span>
                                        <span class="font-medium text-gray-600" data-testid="blox-section-auto-name"
                                              x-text="automaticSectionLabel(sel, selectedSi)"></span>
                                    </p>
                                    <p class="mt-1 text-[10px] text-gray-400 leading-relaxed">
                                        <?= e(__('blox_section_name_hint')) ?>
                                    </p>
                                </div>
                                <div x-show="selLayer === 'sec'">
                                    <?php $backgroundSwitcherMode = 'content'; require __DIR__ . '/background-layer-switcher.php'; ?>
                                </div>
                                <?php /* 区块标题 / 副标题：渲染器会输出成居中的段落头 */ ?>
                                <div x-show="selLayer === 'sec'">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_field_section_title') ?></label>
                                    <input type="text" x-model="sel.settings.title" placeholder="<?= e(__('blox_empty_hidden')) ?>"
                                           class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm">
                                    <input type="text" x-model="sel.settings.subtitle" placeholder="<?= e(__('blox_subtitle_optional')) ?>"
                                           class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm mt-1.5">
                                </div>
                                <div x-show="selLayer === 'sec'">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= e(__('blox_section_anchor')) ?></label>
                                    <div class="flex items-center">
                                        <span class="h-8 px-2 border border-r-0 border-gray-200 rounded-l bg-gray-50 text-xs text-gray-400 inline-flex items-center">#</span>
                                        <input type="text" x-model.trim="sel.settings.anchor_id" maxlength="64"
                                               data-testid="blox-section-anchor" placeholder="features"
                                               class="w-full h-8 border border-gray-200 rounded-r px-2 text-sm font-mono">
                                    </div>
                                    <p class="mt-1 text-[10px] text-gray-400"><?= e(__('blox_section_anchor_hint')) ?></p>
                                    <p x-show="sel.settings.anchor_id && !anchorIdValid(sel.settings.anchor_id)"
                                       class="mt-1 text-[10px] text-red-500"><?= e(__('blox_section_anchor_invalid')) ?></p>
                                    <div class="mt-3 space-y-2" data-testid="blox-section-dotnav">
                                        <label class="flex items-center justify-between gap-3 text-xs text-gray-600">
                                            <span><?= e(__('blox_dotnav_section_on')) ?></span>
                                            <input type="checkbox" class="h-4 w-4" data-testid="blox-section-dotnav-on"
                                                   :checked="!!sel.settings.dot_nav_on"
                                                   @change="sel.settings.dot_nav_on = $event.target.checked">
                                        </label>
                                        <template x-if="sel.settings.dot_nav_on">
                                            <input type="text" x-model.trim="sel.settings.dot_nav_title" maxlength="60"
                                                   placeholder="<?= e(__('blox_dotnav_title_ph')) ?>" data-testid="blox-section-dotnav-title"
                                                   class="w-full border border-gray-200 rounded px-2 py-1.5 text-xs">
                                        </template>
                                    </div>
                                    <p x-show="anchorIdDuplicate(sel.settings.anchor_id)"
                                       class="mt-1 text-[10px] text-amber-600"><?= e(__('blox_section_anchor_duplicate')) ?></p>
                                </div>
                                <?php /* 当前区块的元素概览；具体元素在右侧结构树中选择。 */ ?>
                                <div x-show="selLayer === 'sec'" class="pt-3 border-t border-gray-100">
                                    <div class="text-xs text-gray-400" x-text="<?= e($jt('blox_section_el_hint')) ?>.replace(':n', elCount(sel))"></div>
                                </div>
                            </div>

                            <div x-show="panelTab === 'style'" class="space-y-5">
                                <?php // 分层随结构树选中：树里选「区块」→ 全宽背景层设置，
                                      // 选「容器」节点 → 内容层设置。一次只显示当前层。 ?>
                                <div x-show="selLayer === 'sec' || selLayer === 'con'">
                                    <?php $backgroundSwitcherMode = 'style'; require __DIR__ . '/background-layer-switcher.php'; ?>
                                </div>
                                <div x-show="selLayer === 'sec'" class="blox-property-pair-grid" data-testid="blox-section-property-grid">
                                <?php /* 背景色 */ ?>
                                <div class="blox-property-span-full">
                                    <?php $sourceField = 'bg_color'; $sourceFallback = ''; require __DIR__ . '/section-style-source.php'; ?>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_bg_color') ?></label>
                                    <button type="button"
                                            @click="openEditorColorPicker($event, 'section-bg', <?= e($jt('blox_bg_color')) ?>, sel.settings.bg_color, '#ffffff', true, value => sel.settings.bg_color = value)"
                                            data-testid="blox-section-color-picker-trigger"
                                            class="flex h-10 w-full items-center gap-2 rounded border border-gray-200 bg-white px-2 text-left hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100">
                                        <span class="h-7 w-9 shrink-0 rounded border border-black/10" :style="'background:' + colorFieldPreview(sel.settings.bg_color, '#ffffff')"></span>
                                        <span class="min-w-0 flex-1 truncate text-sm text-gray-700" x-text="colorFieldLabel(sel.settings.bg_color, <?= e($jt('blox_empty_transparent')) ?>)"></span>
                                        <i class="ti ti-chevron-down text-sm text-gray-400"></i>
                                    </button>
                                    <p class="mt-1 text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_background_color_hint')) ?></p>
                                </div>
                                <?php /* 渐变背景：无/预置色板/自定义双色。叠在背景色/背景图之上 */ ?>
                                <div class="blox-property-span-full">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_gradient_bg') ?></label>
                                    <div class="grid grid-cols-5 gap-1.5">
                                        <?php // 显式「无」清除项：比「再点一次取消」可发现得多 ?>
                                        <button type="button" title="<?= e(__('blox_no_gradient')) ?>" @click="sel.settings.bg_gradient = ''"
                                                class="h-8 rounded border transition inline-flex items-center justify-center"
                                                :class="!sel.settings.bg_gradient ? 'border-blue-500 ring-2 ring-blue-200 text-blue-500' : 'border-gray-200 text-gray-400 hover:border-blue-300'">
                                            <i class="ti ti-ban text-sm"></i>
                                        </button>
                                        <template x-for="g in gradientPresets" :key="g.label">
                                            <button type="button" :title="g.label"
                                                    @click="sel.settings.bg_gradient = g.css"
                                                    class="h-8 rounded border transition"
                                                    :class="sel.settings.bg_gradient === g.css ? 'border-blue-500 ring-2 ring-blue-200' : 'border-gray-200 hover:border-blue-300'"
                                                    :style="'background:' + g.css"></button>
                                        </template>
                                    </div>
                                    <?php // 自定义双色渐变：改任意一项立即生效（画布实时预览即所见） ?>
                                    <div class="mt-2 flex items-center gap-1.5">
                                        <span class="text-[10px] text-gray-400 shrink-0"><?= __('admin_custom') ?></span>
                                        <input type="color" x-model="gradA" @input="applyCustomGrad()"
                                               class="w-8 h-8 rounded border border-gray-200 cursor-pointer p-0.5" title="<?= e(__('blox_grad_from')) ?>">
                                        <input type="color" x-model="gradB" @input="applyCustomGrad()"
                                               class="w-8 h-8 rounded border border-gray-200 cursor-pointer p-0.5" title="<?= e(__('blox_grad_to')) ?>">
                                        <select x-model="gradDir" @change="applyCustomGrad()"
                                                class="flex-1 border border-gray-200 rounded px-1.5 py-1.5 text-xs bg-white">
                                            <option value="135">↘ <?= __('blox_grad_diag') ?></option>
                                            <option value="90">→ <?= __('blox_dir_row_short') ?></option>
                                            <option value="180">↓ <?= __('blox_dir_column_short') ?></option>
                                        </select>
                                        <span class="w-8 h-8 rounded border border-gray-200 shrink-0"
                                              :style="'background:linear-gradient(' + gradDir + 'deg,' + gradA + ' 0%,' + gradB + ' 100%)'"
                                              title="<?= e(__('blox_custom_preview')) ?>"></span>
                                    </div>
                                    <p class="text-[10px] text-gray-400 mt-1" x-show="sel.settings.bg_gradient"
                                       x-text="<?= e($jt('blox_current_gradient')) ?>.replace(':g', (gradientPresets.find(g => g.css === sel.settings.bg_gradient) || {}).label || <?= e($jt('blox_custom_gradient')) ?>)"></p>
                                </div>
                                <?php /* 背景图 + 独立遮罩 + 焦点 */ ?>
                                <div class="blox-property-span-full">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_bg_image') ?></label>
                                    <?php $imageControl = ['scope' => 'section', 'key' => "'bg_image'", 'id' => 'blox-section-background-image', 'urlId' => 'blox-section-bg-image']; require __DIR__ . '/image-control.php'; ?>
                                    <p x-show="sel.settings.bg_video" data-testid="blox-section-background-image-help"
                                       class="mt-1 text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_bg_video_poster_help')) ?></p>
                                </div>
                                <div class="blox-property-span-full">
                                    <label for="blox-section-bg-video" class="block text-xs font-medium text-gray-600 mb-1.5"><?= e(__('blox_bg_video')) ?></label>
                                    <?php $videoControl = ['scope' => 'section', 'key' => "'bg_video'", 'id' => 'blox-section-background-video', 'urlId' => 'blox-section-bg-video']; require __DIR__ . '/video-control.php'; ?>
                                    <p class="mt-1 text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_bg_video_help')) ?></p>
                                </div>
                                <div x-show="sel.settings.bg_video" class="blox-property-span-full">
                                    <label for="blox-section-bg-video-mobile" class="block text-xs font-medium text-gray-600 mb-1.5"><?= e(__('blox_bg_video_mobile_mode')) ?></label>
                                    <select id="blox-section-bg-video-mobile"
                                            :value="sel.settings.bg_video_mobile_mode || 'poster'"
                                            @change="sel.settings.bg_video_mobile_mode = $event.target.value"
                                            data-testid="blox-section-bg-video-mobile"
                                            class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm bg-white">
                                        <option value="poster"><?= e(__('blox_bg_video_mobile_poster')) ?></option>
                                        <option value="video"><?= e(__('blox_bg_video_mobile_play')) ?></option>
                                    </select>
                                    <p class="mt-1 text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_bg_video_mobile_help')) ?></p>
                                </div>
                                <div x-cloak
                                     x-show="sectionBackgroundVideoObstructionCount() > 0"
                                     data-testid="blox-bg-video-obstruction"
                                     role="status"
                                     aria-live="polite"
                                     class="blox-property-span-full border-l-2 border-amber-400 bg-amber-50 px-3 py-2.5 text-amber-900">
                                    <div class="flex items-start gap-2">
                                        <i class="ti ti-layers-subtract mt-0.5 shrink-0" aria-hidden="true"></i>
                                        <p class="min-w-0 text-[11px] leading-relaxed"
                                           x-text="backgroundVideoObstructionText.warning.replace(':count', String(sectionBackgroundVideoObstructionCount()))"></p>
                                    </div>
                                    <button type="button"
                                            @click="clearSectionBackgroundVideoObstructions()"
                                            data-testid="blox-clear-bg-video-obstructions"
                                            class="mt-2 inline-flex h-8 items-center gap-1.5 rounded border border-amber-300 bg-white px-2.5 text-xs font-medium text-amber-900 hover:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-200">
                                        <i class="ti ti-eraser" aria-hidden="true"></i>
                                        <span><?= e(__('blox_bg_video_obstruction_clear')) ?></span>
                                    </button>
                                </div>
                                <div x-show="sel.settings.bg_image || sel.settings.bg_video" class="blox-property-span-full space-y-3">
                                    <div>
                                        <div class="mb-1">
                                            <label class="block text-xs font-medium text-gray-600"><?= e(__('blox_bg_overlay_color')) ?></label>
                                        </div>
                                        <div>
                                            <button type="button"
                                                    @click="openEditorColorPicker($event, 'section-overlay', <?= e($jt('blox_bg_overlay_color')) ?>, sel.settings.bg_overlay_color, '#000000', true, value => sel.settings.bg_overlay_color = value)"
                                                    class="flex h-9 w-full items-center gap-2 rounded border border-gray-200 bg-white px-2 text-left hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100">
                                                <span class="h-6 w-8 shrink-0 rounded border border-black/10" :style="'background:' + colorFieldPreview(sel.settings.bg_overlay_color, '#000000')"></span>
                                                <span class="min-w-0 flex-1 truncate text-sm text-gray-700" x-text="colorFieldLabel(sel.settings.bg_overlay_color, '#000000')"></span>
                                                <i class="ti ti-chevron-down text-sm text-gray-400"></i>
                                            </button>
                                        </div>
                                        <div class="flex items-center justify-between text-[10px] text-gray-400 mb-1">
                                            <span><?= __('blox_overlay_opacity') ?></span>
                                            <span x-text="(sel.settings.bg_overlay_opacity ?? 0) + '%'"></span>
                                        </div>
                                        <input type="range" min="0" max="100" step="5" class="w-full"
                                               :value="sel.settings.bg_overlay_opacity ?? 0"
                                               @input="sel.settings.bg_overlay_opacity = parseInt($event.target.value, 10)"
                                               data-testid="blox-section-overlay-opacity">
                                        <div x-show="sel.settings.bg_image">
                                            <label class="block text-[10px] text-gray-400 mb-1.5"><?= e(__('blox_bg_focal_point')) ?></label>
                                            <div class="grid grid-cols-3 gap-1 w-24">
                                                <template x-for="position in bgPositionOptions" :key="position.key">
                                                    <button type="button" @click="sel.settings.bg_position = position.key"
                                                            :title="position.label" :aria-label="position.label"
                                                            :data-testid="'blox-bg-position-' + position.key"
                                                            class="h-7 rounded border inline-flex items-center justify-center transition"
                                                            :class="(sel.settings.bg_position || 'center') === position.key ? 'border-blue-500 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-300 hover:border-blue-300'">
                                                        <i class="ti ti-point text-[9px]"></i>
                                                    </button>
                                                </template>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="blox-property-span-full">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= e(__('blox_page_hero_text_tone')) ?></label>
                                    <div class="grid grid-cols-3 overflow-hidden rounded border border-gray-200 bg-white"
                                         role="group" aria-label="<?= e(__('blox_page_hero_text_tone')) ?>">
                                        <template x-for="tone in [
                                            {key:'auto', label:<?= e($jt('blox_page_hero_tone_auto')) ?>, icon:'adjustments'},
                                            {key:'light', label:<?= e($jt('blox_page_hero_tone_light')) ?>, icon:'sun'},
                                            {key:'dark', label:<?= e($jt('blox_page_hero_tone_dark')) ?>, icon:'moon'}
                                        ]" :key="tone.key">
                                            <button type="button"
                                                    @click="sel.settings.text_tone = tone.key"
                                                    :aria-pressed="(sel.settings.text_tone || 'auto') === tone.key"
                                                    :data-testid="'blox-section-text-tone-' + tone.key"
                                                    class="h-9 min-w-0 border-r border-gray-200 px-1.5 text-xs last:border-r-0 inline-flex items-center justify-center gap-1 transition"
                                                    :class="(sel.settings.text_tone || 'auto') === tone.key ? 'bg-gray-900 text-white' : 'text-gray-500 hover:bg-gray-50'">
                                                <i class="ti text-sm shrink-0" :class="'ti-' + tone.icon" aria-hidden="true"></i>
                                                <span class="truncate" x-text="tone.label"></span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= e(__('blox_section_min_height')) ?></label>
                                    <select :value="sel.settings.min_height || ''" @change="sel.settings.min_height = $event.target.value"
                                            data-testid="blox-section-min-height"
                                            class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm bg-white">
                                        <option value=""><?= e(__('blox_height_auto')) ?></option>
                                        <option value="sm"><?= e(__('blox_height_compact')) ?></option>
                                        <option value="md"><?= e(__('blox_height_medium')) ?></option>
                                        <option value="lg"><?= e(__('blox_height_tall')) ?></option>
                                        <option value="screen"><?= e(__('blox_height_screen')) ?></option>
                                    </select>
                                    <div x-show="sel.settings.min_height" class="mt-2">
                                        <label class="block text-[10px] text-gray-400 mb-1.5"><?= e(__('blox_content_vertical_align')) ?></label>
                                        <div class="grid grid-cols-3 gap-1">
                                            <button type="button" @click="sel.settings.content_v_align = 'start'"
                                                    class="h-8 rounded border text-xs" title="<?= e(__('blox_align_top')) ?>" aria-label="<?= e(__('blox_align_top')) ?>"
                                                    :class="sel.settings.content_v_align === 'start' ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500'">
                                                <i class="ti ti-align-box-top-center"></i>
                                            </button>
                                            <button type="button" @click="sel.settings.content_v_align = 'center'"
                                                    class="h-8 rounded border text-xs" title="<?= e(__('blox_align_vcenter')) ?>" aria-label="<?= e(__('blox_align_vcenter')) ?>"
                                                    :class="(sel.settings.content_v_align || 'center') === 'center' ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500'">
                                                <i class="ti ti-align-box-center-middle"></i>
                                            </button>
                                            <button type="button" @click="sel.settings.content_v_align = 'end'"
                                                    class="h-8 rounded border text-xs" title="<?= e(__('blox_align_bottom')) ?>" aria-label="<?= e(__('blox_align_bottom')) ?>"
                                                    :class="sel.settings.content_v_align === 'end' ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500'">
                                                <i class="ti ti-align-box-bottom-center"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                                <?php /* 区块边界预设（V2.0.1 A）：顶/底的弧线、波浪、斜切装饰面 */ ?>
                                <?php require __DIR__ . '/section-divider.php'; ?>
                                <?php /* 上下内边距 */ ?>
                                <div>
                                    <label class="mb-2 flex items-center gap-2 text-xs text-gray-600">
                                        <input type="checkbox" data-testid="blox-section-padding-global"
                                               :checked="sel.settings.padding == null"
                                               @change="if ($event.target.checked) { delete sel.settings.padding; } else { sel.settings.padding = 'md'; }">
                                        <?= e(__('blox_section_spacing_global')) ?>
                                    </label>
                                    <div x-show="sel.settings.padding != null">
                                    <div class="flex items-center justify-between gap-2 mb-1.5">
                                        <label class="block text-xs font-medium text-gray-600"><?= __('blox_section_spacing') ?></label>
                                        <div class="flex items-center gap-1">
                                            <div class="inline-flex rounded border border-gray-200 bg-gray-50 p-0.5">
                                                <template x-for="d in devices" :key="'section-padding-' + d.key">
                                                    <button type="button" @click="previewDevice = d.key" :title="d.label" :aria-label="d.label"
                                                            :data-testid="'blox-section-padding-device-' + d.key"
                                                            :data-responsive-state="sectionResponsiveState('padding', 'md', d.key).overridden ? 'override' : 'inherit'"
                                                            class="relative w-6 h-5 rounded inline-flex items-center justify-center"
                                                            :class="previewDevice === d.key ? 'bg-blue-600 text-white' : 'text-gray-400 hover:text-blue-600'">
                                                        <i class="ti text-[11px]" :class="d.icon"></i>
                                                        <span x-show="sectionResponsiveState('padding', 'md', d.key).overridden"
                                                              class="absolute top-0 right-0 w-1.5 h-1.5 rounded-full bg-amber-400 ring-1 ring-white"></span>
                                                    </button>
                                                </template>
                                            </div>
                                            <button type="button" x-show="previewDevice !== 'desktop' && sectionResponsiveState('padding', 'md').overridden"
                                                    @click="inheritSectionResponsiveValue('padding', 'md')"
                                                    :title="responsiveText.resetInherit" :aria-label="responsiveText.resetInherit"
                                                    data-testid="blox-section-padding-inherit"
                                                    class="w-6 h-6 rounded border border-gray-200 text-gray-400 hover:border-blue-300 hover:text-blue-600 inline-flex items-center justify-center">
                                                <i class="ti ti-link text-xs"></i>
                                            </button>
                                        </div>
                                    </div>
                                    <div class="grid grid-cols-3 gap-1">
                                        <template x-for="opt in padOptions" :key="opt.k">
                                            <button type="button" @click="setSectionResponsiveValue('padding', opt.k, 'md')"
                                                    :data-testid="'blox-section-padding-' + opt.k"
                                                    class="h-8 rounded text-xs border transition"
                                                    :class="sectionResponsiveValue('padding', 'md') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'"
                                                    x-text="opt.label"></button>
                                        </template>
                                    </div>
                                    <p x-show="previewDevice !== 'desktop'" class="mt-1 text-[10px] text-gray-400 flex items-center gap-1">
                                        <i class="ti" :class="sectionResponsiveState('padding', 'md').overridden ? 'ti-adjustments' : 'ti-link'"></i>
                                        <span x-text="responsiveStatusText(sectionResponsiveState('padding', 'md'))"></span>
                                    </p>
                                    </div>
                                </div>
                                <div class="blox-property-span-full">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_visible_devices') ?></label>
                                    <div class="flex gap-1">
                                        <template x-for="dev in [{k:'w',l:<?= e($jt('blox_device_wide')) ?>},{k:'d',l:<?= e($jt('blox_device_desktop')) ?>},{k:'t',l:<?= e($jt('blox_device_tablet')) ?>},{k:'m',l:<?= e($jt('blox_device_mobile')) ?>}].filter(dev => dev.k !== 'w' || wideTierEnabled())" :key="'secvis'+dev.k">
                                            <button type="button" @click="toggleDevice(sel, dev.k, false)"
                                                    class="flex-1 h-8 rounded text-xs border transition"
                                                    :class="deviceVisible(sel, dev.k, false) ? 'border-green-400 bg-green-50 text-green-700' : 'border-gray-200 text-gray-400 line-through'"
                                                    x-text="dev.l"></button>
                                        </template>
                                    </div>
                                    <p class="text-[10px] text-gray-400 mt-1"><?= __('blox_visible_hint') ?></p>
                                </div>

                                </div>

                                <div x-show="selLayer === 'col'" class="blox-property-pair-grid" data-testid="blox-column-property-grid">
                                    <div class="blox-property-span-full rounded-lg border border-gray-200 bg-gray-50 p-3">
                                        <div class="flex items-center justify-between mb-2">
                                            <span class="text-xs font-medium text-gray-600 inline-flex items-center gap-1">
                                                <i class="ti ti-columns-1 text-sm text-green-500"></i><?= __('blox_col_settings') ?>
                                            </span>
                                            <span class="ml-auto mr-2 text-[10px] text-gray-400" x-text="<?= e($jt('blox_col_word')) ?>.replace(':n', selectedCi + 1)"></span>
                                            <?php // 拆分（2.1.0）：在这一列里放一个网格容器，按比例分成几栏 ?>
                                            <button type="button" @click.stop="openSplitForSelection($event)" data-testid="blox-column-split" aria-haspopup="dialog"
                                                    title="<?= e(__('blox_split_title')) ?>"
                                                    class="h-6 inline-flex items-center gap-1 rounded border border-gray-200 bg-white px-1.5 text-[11px] text-gray-600 hover:border-green-300 hover:text-green-700">
                                                <i class="ti ti-layout-columns text-xs" aria-hidden="true"></i><?= e(__('blox_split_layout')) ?>
                                            </button>
                                        </div>
                                        <?php /* 示意条按实际占位画：宽度占整行的比例；单列不足整行时按位置靠左/居中/靠右 */ ?>
                                        <div class="flex h-8 rounded bg-white border border-gray-200 p-1" data-testid="blox-column-span-visual"
                                             :class="singleColumnNarrow() ? { center: 'justify-center', right: 'justify-end' }[columnPosition()] || 'justify-start' : 'justify-start'">
                                            <span class="rounded bg-green-400" :style="'width:' + (selectedColumnEffective().span / 12 * 100) + '%'"></span>
                                        </div>
                                        <?php // 示意条与这行都按当前预览设备的实际宽度（2.4.0）：手机上两列满宽就写满宽，并说明来自哪里 ?>
                                        <p class="mt-1 text-[11px] text-gray-500" data-testid="blox-column-span-effective"
                                           :data-device="previewDevice" :data-span="selectedColumnEffective().span" :data-source="selectedColumnEffective().source"
                                           x-text="selectedColumnEffectiveText()"></p>
                                    </div>
                                    <div class="blox-property-span-full">
                                        <?php // 比例按钮写的是桌面宽度；不在桌面视图时标明，避免和上面的实际宽度混看 ?>
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5" data-testid="blox-column-ratio-label"
                                               x-text="previewDevice === 'desktop' ? <?= e($jt('blox_col_ratio')) ?> : <?= e($jt('blox_col_ratio_desktop')) ?>"><?= __('blox_col_ratio') ?></label>
                                        <div class="grid grid-cols-4 gap-1">
                                            <template x-for="n in [2,3,4,6,8,9,10,12]" :key="'span'+n">
                                                <button type="button" @click="setColumnSpan(n)" :title="n + '/12'" :data-testid="'blox-column-span-' + n"
                                                        class="h-10 rounded border transition inline-flex flex-col items-center justify-center leading-tight"
                                                        :class="columnSpan(selectedCol()) === n ? 'border-green-400 bg-green-50 text-green-700' : 'border-gray-200 text-gray-500 hover:border-green-300'">
                                                    <span class="text-xs font-medium" x-text="n === 12 ? <?= e($jt('blox_col_full_width')) ?> : spanFraction(n)"></span>
                                                    <span class="text-[10px] opacity-70" x-text="Math.round(n / 12 * 100) + '%'"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </div>
                                    <div x-show="singleColumnNarrow()" x-cloak class="blox-property-span-full" data-testid="blox-column-position">
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= e(__('blox_col_position')) ?></label>
                                        <div class="grid grid-cols-3 gap-1">
                                            <template x-for="opt in [{k:'left',icon:'layout-align-left',l:<?= e($jt('blox_align_left')) ?>},{k:'center',icon:'layout-align-center',l:<?= e($jt('blox_align_center')) ?>},{k:'right',icon:'layout-align-right',l:<?= e($jt('blox_align_right')) ?>}]" :key="'colpos'+opt.k">
                                                <button type="button" @click="setColumnPosition(opt.k)" :title="opt.l" :aria-label="opt.l"
                                                        :aria-pressed="columnPosition() === opt.k ? 'true' : 'false'"
                                                        :data-testid="'blox-column-position-' + opt.k"
                                                        class="h-8 rounded border inline-flex items-center justify-center transition"
                                                        :class="columnPosition() === opt.k ? 'border-green-400 bg-green-50 text-green-700' : 'border-gray-200 text-gray-500 hover:border-green-300'">
                                                    <i class="ti text-base" :class="'ti-' + opt.icon" aria-hidden="true"></i>
                                                </button>
                                            </template>
                                        </div>
                                        <p class="text-[10px] text-gray-400 mt-1"><?= e(__('blox_col_position_hint')) ?></p>
                                    </div>
                                    <div class="blox-property-span-full" data-testid="blox-column-min-height">
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5" for="blox-column-min-height-input"><?= e(__('blox_min_height_px')) ?></label>
                                        <div class="flex items-center gap-2">
                                            <input id="blox-column-min-height-input" type="number" min="0" max="1200" step="1" inputmode="numeric"
                                                   class="w-28 border border-gray-200 rounded px-2 py-1.5 text-sm"
                                                   :value="selectedColData().min_height || ''"
                                                   @change="setColumnMinHeight($event.target.value)">
                                            <span class="text-xs text-gray-400">px</span>
                                        </div>
                                        <p class="text-[10px] text-gray-400 mt-1"><?= e(__('blox_min_height_hint')) ?></p>
                                    </div>
                                    <div class="blox-property-span-full">
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_col_bg') ?></label>
                                        <button type="button"
                                                @click="openEditorColorPicker($event, 'column-bg', <?= e($jt('blox_col_bg')) ?>, selectedColData().card_bg, '#ffffff', true, value => selectedColData().card_bg = value)"
                                                data-testid="blox-column-color-picker-trigger"
                                                class="flex h-10 w-full items-center gap-2 rounded border border-gray-200 bg-white px-2 text-left hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100">
                                            <span class="h-7 w-9 shrink-0 rounded border border-black/10" :style="'background:' + colorFieldPreview(selectedColData().card_bg, '#ffffff')"></span>
                                            <span class="min-w-0 flex-1 truncate text-sm text-gray-700" x-text="colorFieldLabel(selectedColData().card_bg, <?= e($jt('blox_empty_default')) ?>)"></span>
                                            <i class="ti ti-chevron-down text-sm text-gray-400"></i>
                                        </button>
                                        <p class="text-[10px] text-gray-400 mt-1"><?= __('blox_col_bg_hint') ?></p>
                                        <div class="mt-3" data-testid="blox-column-background-image">
                                            <label class="block text-[10px] font-medium text-gray-500 mb-1.5"><?= __('blox_bg_image') ?></label>
                                            <?php $imageControl = ['scope' => 'column', 'key' => "'card_bg_image'", 'id' => 'blox-column-background-image', 'urlId' => 'blox-column-background-image-url']; require __DIR__ . '/image-control.php'; ?>
                                            <div x-show="selectedColData().card_bg_image" class="mt-3 space-y-3">
                                                <div>
                                                    <label class="block text-[10px] text-gray-400 mb-1"><?= e(__('blox_bg_overlay_color')) ?></label>
                                                    <button type="button"
                                                            @click="openEditorColorPicker($event, 'column-overlay', <?= e($jt('blox_bg_overlay_color')) ?>, selectedColData().card_bg_overlay_color, '#000000', true, value => selectedColData().card_bg_overlay_color = value)"
                                                            data-testid="blox-column-overlay-color"
                                                            class="flex h-9 w-full items-center gap-2 rounded border border-gray-200 bg-white px-2 text-left hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100">
                                                        <span class="h-6 w-8 shrink-0 rounded border border-black/10" :style="'background:' + colorFieldPreview(selectedColData().card_bg_overlay_color, '#000000')"></span>
                                                        <span class="min-w-0 flex-1 truncate text-sm text-gray-700" x-text="colorFieldLabel(selectedColData().card_bg_overlay_color, '#000000')"></span>
                                                        <i class="ti ti-chevron-down text-sm text-gray-400"></i>
                                                    </button>
                                                </div>
                                                <div>
                                                    <div class="flex items-center justify-between text-[10px] text-gray-400 mb-1">
                                                        <span><?= __('blox_overlay_opacity') ?></span>
                                                        <span x-text="(selectedColData().card_bg_overlay_opacity ?? 0) + '%'"></span>
                                                    </div>
                                                    <input type="range" min="0" max="100" step="5" class="w-full"
                                                           :value="selectedColData().card_bg_overlay_opacity ?? 0"
                                                           @input="selectedColData().card_bg_overlay_opacity = parseInt($event.target.value, 10)"
                                                           data-testid="blox-column-overlay-opacity">
                                                </div>
                                            </div>
                                        </div>
                                        <?php // 区块列的极光背景（2.0.5）：与容器 / 布局块同一组选项，渲染见 BlockRenderer、存储见 BloxAurora::normalizeStored ?>
                                        <div class="mt-3 space-y-3" data-testid="blox-column-aurora">
                                            <label class="flex items-center justify-between gap-3 text-xs text-gray-600">
                                                <span><?= e(__('blox_aurora')) ?></span>
                                                <input type="checkbox" class="h-4 w-4" data-testid="blox-column-aurora-enabled"
                                                       :checked="!!selectedColData().bg_aurora"
                                                       @change="if ($event.target.checked) { selectedColData().bg_aurora = true; } else { Object.keys(selectedColData()).filter(k => k.indexOf('bg_aurora') === 0).forEach(k => delete selectedColData()[k]); }">
                                            </label>
                                            <div x-show="selectedColData().bg_aurora" x-cloak class="space-y-3">
                                                <div class="grid grid-cols-2 gap-2">
                                                    <?php for ($auroraIndex = 1; $auroraIndex <= 4; $auroraIndex++): $auroraKey = 'bg_aurora_color_' . $auroraIndex; ?>
                                                    <button type="button"
                                                            @click="openEditorColorPicker($event, 'column-aurora-<?= $auroraIndex ?>', <?= e((string) json_encode(__('blox_aurora_color', ['n' => $auroraIndex]), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>, selectedColData().<?= $auroraKey ?>, '', true, value => { if (value) selectedColData().<?= $auroraKey ?> = value; else delete selectedColData().<?= $auroraKey ?>; })"
                                                            data-testid="blox-column-aurora-color-<?= $auroraIndex ?>"
                                                            class="flex h-8 items-center gap-2 rounded border border-gray-200 bg-white px-2 text-left text-xs text-gray-600 hover:border-blue-300">
                                                        <span class="h-5 w-6 shrink-0 rounded border border-black/10" :style="'background:' + colorFieldPreview(selectedColData().<?= $auroraKey ?>, '#e5e7eb')"></span>
                                                        <span class="min-w-0 flex-1 truncate" x-text="colorFieldLabel(selectedColData().<?= $auroraKey ?>, <?= e($jt('blox_empty_default')) ?>)"></span>
                                                    </button>
                                                    <?php endfor; ?>
                                                </div>
                                                <?php foreach (['bg_aurora_speed' => ['blox_aurora_speed', ['slow' => 'blox_aurora_slow', 'medium' => 'blox_aurora_medium', 'fast' => 'blox_aurora_fast'], 'medium'],
                                                    'bg_aurora_size' => ['blox_aurora_size', ['sm' => 'blox_spacing_sm', 'md' => 'blox_spacing_md', 'lg' => 'blox_spacing_lg'], 'md'],
                                                    'bg_aurora_blur' => ['blox_aurora_blur', ['none' => 'blox_spacing_none', 'sm' => 'blox_spacing_sm', 'md' => 'blox_spacing_md', 'lg' => 'blox_spacing_lg'], 'md']] as $auroraKey => [$auroraLabel, $auroraOptions, $auroraDefault]): ?>
                                                <label class="flex items-center justify-between gap-3 text-xs text-gray-600">
                                                    <span><?= e(__($auroraLabel)) ?></span>
                                                    <select class="w-28 border border-gray-200 rounded px-2 py-1 text-xs" data-testid="blox-column-<?= e(str_replace('_', '-', $auroraKey)) ?>"
                                                            :value="selectedColData().<?= $auroraKey ?> || '<?= $auroraDefault ?>'"
                                                            @change="selectedColData().<?= $auroraKey ?> = $event.target.value">
                                                        <?php foreach ($auroraOptions as $auroraValue => $auroraOptionLabel): ?>
                                                        <option value="<?= e($auroraValue) ?>"><?= e(__($auroraOptionLabel)) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </label>
                                                <?php endforeach; ?>
                                                <div>
                                                    <div class="flex items-center justify-between text-[10px] text-gray-400 mb-1">
                                                        <span><?= e(__('blox_aurora_opacity')) ?></span>
                                                        <span x-text="(selectedColData().bg_aurora_opacity ?? 60) + '%'"></span>
                                                    </div>
                                                    <input type="range" min="10" max="100" step="5" class="w-full" data-testid="blox-column-aurora-opacity"
                                                           :value="selectedColData().bg_aurora_opacity ?? 60"
                                                           @input="selectedColData().bg_aurora_opacity = parseInt($event.target.value, 10)">
                                                </div>
                                                <p class="text-[10px] text-gray-400"><?= e(__('blox_aurora_help')) ?></p>
                                            </div>
                                        </div>
                                    </div>
                                    <div x-show="columnSizingVisible() && !sel.settings.tablet_stack">
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_span_tablet') ?></label>
                                        <select class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm"
                                                :value="columnSpanT(selectedCol()) === null ? '' : columnSpanT(selectedCol())"
                                                @change="setColumnSpanT($event.target.value)">
                                            <option value=""><?= e(__('blox_inherit_desktop')) ?></option>
                                            <template x-for="n in 12" :key="'tspan'+n"><option :value="n" x-text="spanOptionLabel(n)"></option></template>
                                        </select>
                                    </div>
                                    <div x-show="columnSizingVisible()">
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_span_mobile') ?></label>
                                        <select class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm"
                                                data-testid="blox-column-span-mobile"
                                                :value="columnSpanM(selectedCol()) === null ? '' : columnSpanM(selectedCol())"
                                                @change="setColumnSpanM($event.target.value)">
                                            <option value=""><?= e(__('blox_span_mobile_stack')) ?></option>
                                            <template x-for="n in 12" :key="'mspan'+n"><option :value="n" x-text="spanOptionLabel(n)"></option></template>
                                        </select>
                                    </div>
                                    <div x-show="columnSizingVisible() && wideTierEnabled()">
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_span_wide') ?></label>
                                        <select class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm"
                                                data-testid="blox-column-span-wide"
                                                :value="columnSpanW(selectedCol()) === null ? '' : columnSpanW(selectedCol())"
                                                @change="setColumnSpanW($event.target.value)">
                                            <option value=""><?= e(__('blox_inherit_desktop')) ?></option>
                                            <template x-for="n in 12" :key="'wspan'+n"><option :value="n" x-text="spanOptionLabel(n)"></option></template>
                                        </select>
                                    </div>
                                    <div :class="columnSizingVisible() && !sel.settings.tablet_stack ? '' : 'blox-property-span-full'">
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_visible_devices') ?></label>
                                        <div class="flex gap-1">
                                            <template x-for="dev in [{k:'w',l:<?= e($jt('blox_device_wide')) ?>},{k:'d',l:<?= e($jt('blox_device_desktop')) ?>},{k:'t',l:<?= e($jt('blox_device_tablet')) ?>},{k:'m',l:<?= e($jt('blox_device_mobile')) ?>}].filter(dev => dev.k !== 'w' || wideTierEnabled())" :key="'colvis'+dev.k">
                                                <button type="button" @click="toggleDevice(selectedColData(), dev.k, true)"
                                                        class="flex-1 h-8 rounded text-xs border transition"
                                                        :class="deviceVisible(selectedColData(), dev.k, true) ? 'border-green-400 bg-green-50 text-green-700' : 'border-gray-200 text-gray-400 line-through'"
                                                        x-text="dev.l"></button>
                                            </template>
                                        </div>
                                        <p class="text-[10px] text-gray-400 mt-1"><?= __('blox_visible_hint') ?></p>
                                    </div>
                                </div>
                                <div x-show="selLayer === 'con'" class="blox-property-pair-grid" data-testid="blox-container-property-grid">
                                <?php /* 容器背景优先展示：从区块摘要进入后无需越过布局设置即可看到实际 URL。 */ ?>
                                <div class="blox-property-span-full">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_container_bg') ?></label>
                                    <button type="button"
                                            @click="openEditorColorPicker($event, 'container-bg', <?= e($jt('blox_container_bg')) ?>, sel.settings.container_bg, '#ffffff', true, value => sel.settings.container_bg = value)"
                                            data-testid="blox-container-color-picker-trigger"
                                            class="flex h-10 w-full items-center gap-2 rounded border border-gray-200 bg-white px-2 text-left hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100">
                                        <span class="h-7 w-9 shrink-0 rounded border border-black/10" :style="'background:' + colorFieldPreview(sel.settings.container_bg, '#ffffff')"></span>
                                        <span class="min-w-0 flex-1 truncate text-sm text-gray-700" x-text="colorFieldLabel(sel.settings.container_bg, <?= e($jt('blox_empty_transparent')) ?>)"></span>
                                        <i class="ti ti-chevron-down text-sm text-gray-400"></i>
                                    </button>
                                    <p class="mt-1 text-[10px] leading-relaxed text-gray-400"><?= e(__('blox_background_color_hint')) ?></p>
                                    <div class="mt-3" data-testid="blox-container-background-image">
                                        <label class="block text-[10px] font-medium text-gray-500 mb-1.5"><?= __('blox_bg_image') ?></label>
                                        <?php $imageControl = ['scope' => 'container', 'key' => "'container_bg_image'", 'id' => 'blox-container-background-image', 'urlId' => 'blox-container-background-image-url']; require __DIR__ . '/image-control.php'; ?>
                                        <div x-show="sel.settings.container_bg_image" class="mt-3 space-y-3">
                                            <div>
                                                <label class="block text-[10px] text-gray-400 mb-1"><?= e(__('blox_bg_overlay_color')) ?></label>
                                                <button type="button"
                                                        @click="openEditorColorPicker($event, 'container-overlay', <?= e($jt('blox_bg_overlay_color')) ?>, sel.settings.container_bg_overlay_color, '#000000', true, value => sel.settings.container_bg_overlay_color = value)"
                                                        data-testid="blox-container-overlay-color"
                                                        class="flex h-9 w-full items-center gap-2 rounded border border-gray-200 bg-white px-2 text-left hover:border-blue-300 focus:outline-none focus:ring-2 focus:ring-blue-100">
                                                    <span class="h-6 w-8 shrink-0 rounded border border-black/10" :style="'background:' + colorFieldPreview(sel.settings.container_bg_overlay_color, '#000000')"></span>
                                                    <span class="min-w-0 flex-1 truncate text-sm text-gray-700" x-text="colorFieldLabel(sel.settings.container_bg_overlay_color, '#000000')"></span>
                                                    <i class="ti ti-chevron-down text-sm text-gray-400"></i>
                                                </button>
                                            </div>
                                            <div>
                                                <div class="flex items-center justify-between text-[10px] text-gray-400 mb-1">
                                                    <span><?= __('blox_overlay_opacity') ?></span>
                                                    <span x-text="(sel.settings.container_bg_overlay_opacity ?? 0) + '%'"></span>
                                                </div>
                                                <input type="range" min="0" max="100" step="5" class="w-full"
                                                       :value="sel.settings.container_bg_overlay_opacity ?? 0"
                                                       @input="sel.settings.container_bg_overlay_opacity = parseInt($event.target.value, 10)"
                                                       data-testid="blox-container-overlay-opacity">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="blox-property-span-full rounded-lg border border-gray-200 bg-gray-50 p-3">
                                    <div class="flex items-center justify-between mb-2">
                                        <span class="text-xs font-medium text-gray-600 inline-flex items-center gap-1">
                                            <i class="ti ti-layout-columns text-sm text-blue-500"></i><?= __('blox_layout_section_label') ?>
                                        </span>
                                        <span class="text-[10px] text-gray-400" x-text="<?= e($jt('blox_n_cols')) ?>.replace(':n', sel.columns.length)"></span>
                                    </div>
                                    <div class="grid grid-cols-2 gap-2">
                                        <template x-for="preset in layoutPresets" :key="'con-layout-'+preset.label">
                                            <button type="button" @click="applyLayoutToSelected(preset.spans)" :title="preset.label"
                                                    class="h-12 rounded border p-2 transition bg-white"
                                                    :class="layoutPresetActive(preset.spans) ? 'border-blue-400 ring-1 ring-blue-200' : 'border-gray-200 hover:border-blue-300 hover:bg-blue-50'">
                                                <span class="flex h-full gap-1">
                                                    <template x-for="(span, idx) in preset.spans" :key="idx">
                                                        <span class="rounded bg-gray-300" :class="layoutPresetActive(preset.spans) ? 'bg-blue-400' : ''" :style="'flex:' + span"></span>
                                                    </template>
                                                </span>
                                            </button>
                                        </template>
                                    </div>
                                    <p class="mt-2 text-[10px] leading-snug text-gray-400" data-testid="blox-layout-apply-hint"><?= e(__('blox_layout_apply_hint')) ?></p>
                                    <template x-if="sel.columns.length === 2">
                                        <div class="mt-3 rounded border border-gray-200 bg-white p-2.5">
                                            <div class="mb-3">
                                                <div class="mb-1.5 flex items-center justify-between gap-2">
                                                    <span class="text-[10px] font-medium text-gray-500"><?php echo e(__('blox_columns_ratio')); ?></span>
                                                    <span class="text-[10px] font-semibold text-blue-600 tabular-nums" x-text="twoColumnRatioLabel()"></span>
                                                </div>
                                                <div class="flex items-center gap-2">
                                                    <button type="button" @click="adjustTwoColumnDivider(-1)"
                                                            :disabled="twoColumnLeftSpan() <= 2"
                                                            title="<?php echo e(__('blox_columns_decrease_left')); ?>"
                                                            class="w-8 h-8 shrink-0 rounded border border-gray-200 text-gray-500 hover:border-blue-300 hover:text-blue-600 disabled:opacity-30 disabled:cursor-not-allowed inline-flex items-center justify-center transition">
                                                        <i class="ti ti-chevron-left text-sm"></i>
                                                    </button>
                                                    <div class="min-w-0 flex-1">
                                                        <div class="mb-1 flex h-6 gap-1 rounded bg-gray-100 p-1 text-[9px] font-medium text-white">
                                                            <span class="min-w-0 rounded bg-blue-500 text-center leading-4" :style="'flex:' + twoColumnLeftSpan()">1</span>
                                                            <span class="min-w-0 rounded bg-cyan-500 text-center leading-4" :style="'flex:' + (12 - twoColumnLeftSpan())">2</span>
                                                        </div>
                                                        <input type="range" min="2" max="10" step="1"
                                                               :value="twoColumnLeftSpan()"
                                                               @change="setTwoColumnDivider($event.target.value)"
                                                               aria-label="<?php echo e(__('blox_columns_ratio')); ?>"
                                                               class="block h-4 w-full cursor-ew-resize accent-blue-600">
                                                    </div>
                                                    <button type="button" @click="adjustTwoColumnDivider(1)"
                                                            :disabled="twoColumnLeftSpan() >= 10"
                                                            title="<?php echo e(__('blox_columns_increase_left')); ?>"
                                                            class="w-8 h-8 shrink-0 rounded border border-gray-200 text-gray-500 hover:border-blue-300 hover:text-blue-600 disabled:opacity-30 disabled:cursor-not-allowed inline-flex items-center justify-center transition">
                                                        <i class="ti ti-chevron-right text-sm"></i>
                                                    </button>
                                                </div>
                                            </div>
                                            <div class="mb-2 flex items-center justify-between">
                                                <span class="text-[10px] font-medium text-gray-500"><?php echo e(__('blox_columns_order')); ?></span>
                                                <button type="button" @click="swapSelectedColumns()"
                                                        title="<?php echo e(__('blox_columns_swap')); ?>"
                                                        class="h-7 px-2 rounded border border-blue-200 text-blue-600 hover:bg-blue-600 hover:text-white inline-flex items-center gap-1 text-[10px] transition">
                                                    <i class="ti ti-arrows-exchange text-sm"></i><?php echo e(__('blox_columns_swap')); ?>
                                                </button>
                                            </div>
                                            <div class="relative flex gap-2">
                                                <template x-for="(col, ci) in sel.columns" :key="'order-' + col.id">
                                                    <div class="flex-1 min-w-0 rounded border border-gray-200 bg-gray-50 px-2 py-2 text-center">
                                                        <i class="ti ti-columns-1 text-sm text-gray-400"></i>
                                                        <p class="mt-0.5 truncate text-[10px] text-gray-600"
                                                           x-text="col.elements && col.elements.length ? elLabel(col.elements[0]) : <?= e($jt('blox_col_word')) ?>.replace(':n', ci + 1)"></p>
                                                    </div>
                                                </template>
                                            </div>
                                        </div>
                                    </template>
                                    <div x-show="sel.columns.length > 1" class="mt-3 border-t border-gray-200 pt-3">
                                        <div class="mb-1.5 flex items-center justify-between gap-2">
                                            <span class="text-[10px] font-medium text-gray-500"><?= __('blox_tablet_layout') ?></span>
                                            <span class="text-[10px] text-gray-400"><?= __('blox_mobile_single') ?></span>
                                        </div>
                                        <div class="grid grid-cols-2 gap-1">
                                            <button type="button" @click="sel.settings.tablet_stack = false"
                                                    class="h-9 rounded border text-xs transition inline-flex items-center justify-center gap-1.5"
                                                    :class="!sel.settings.tablet_stack ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 bg-white text-gray-500 hover:border-blue-200'">
                                                <i class="ti ti-layout-columns text-sm"></i><?= __('blox_keep_columns') ?>
                                            </button>
                                            <button type="button" @click="sel.settings.tablet_stack = true"
                                                    class="h-9 rounded border text-xs transition inline-flex items-center justify-center gap-1.5"
                                                    :class="sel.settings.tablet_stack ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 bg-white text-gray-500 hover:border-blue-200'">
                                                <i class="ti ti-layout-list text-sm"></i><?= __('blox_stack_single') ?>
                                            </button>
                                        </div>
                                    </div>
                                    <p class="mt-2 text-[10px] text-gray-400 leading-relaxed"><?= __('blox_container_layout_hint') ?></p>
                                </div>
                                <?php /* 容器宽度：预设四档 + 自定义 px */ ?>
                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_container_width') ?></label>
                                    <?php $sourceField = 'max_width'; $sourceFallback = 'default'; require __DIR__ . '/section-style-source.php'; ?>
                                    <select x-model="sel.settings.max_width"
                                            class="w-full border border-gray-200 rounded px-2 py-1.5 text-sm bg-white">
                                        <option value="default"><?= __('blox_width_default') ?></option>
                                        <option value="narrow"><?= __('blox_width_narrow') ?></option>
                                        <option value="wide"><?= __('blox_width_wide') ?></option>
                                        <option value="full"><?= __('blox_width_full') ?></option>
                                        <?php // 2.0.5 设计系统 2.0：全站容器宽度刻度（设计系统 → 尺寸与效果） ?>
                                        <?php foreach (BloxDesignSystem::snapshot()['containers'] as $ykContainerToken): if (($ykContainerToken['status'] ?? '') === 'archived') continue; ?>
                                        <option value="<?= e('token:' . $ykContainerToken['id']) ?>"><?= e(__('blox_design_containers') . ' · ' . $ykContainerToken['name'] . ' (' . $ykContainerToken['value'] . ')') ?></option>
                                        <?php endforeach; ?>
                                        <option value="custom"><?= __('blox_width_custom') ?></option>
                                    </select>
                                    <div x-show="sel.settings.max_width === 'custom'" class="mt-1.5 flex items-center gap-2">
                                        <input type="number" min="320" max="3840" step="10" placeholder="1280"
                                               x-model.number="sel.settings.max_width_px"
                                               class="flex-1 border border-gray-200 rounded px-2 py-1.5 text-sm">
                                        <span class="text-xs text-gray-400 shrink-0">px（320–3840）</span>
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?php echo e(__('blox_container_gutter')); ?></label>
                                    <div class="grid grid-cols-2 gap-1">
                                        <button type="button" @click="sel.settings.container_gutter = 'default'"
                                                class="h-8 rounded text-xs border transition"
                                                :class="(sel.settings.container_gutter || 'default') === 'default' ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'">
                                            <?php echo e(__('blox_container_gutter_default')); ?>
                                        </button>
                                        <button type="button" @click="sel.settings.container_gutter = 'none'"
                                                class="h-8 rounded text-xs border transition"
                                                :class="sel.settings.container_gutter === 'none' ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'">
                                            <?php echo e(__('blox_container_gutter_none')); ?>
                                        </button>
                                    </div>
                                </div>
                                <div class="blox-property-span-full grid grid-cols-2 gap-3">
                                    <div>
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_container_padding') ?></label>
                                        <div class="grid grid-cols-4 gap-1">
                                            <template x-for="opt in [{k:'',l:<?= e($jt('blox_spacing_none')) ?>},{k:'sm',l:<?= e($jt('blox_spacing_sm')) ?>},{k:'md',l:<?= e($jt('blox_spacing_md')) ?>},{k:'lg',l:<?= e($jt('blox_spacing_lg')) ?>}]" :key="'cp'+opt.k">
                                                <button type="button" @click="sel.settings.container_padding = opt.k"
                                                        class="h-8 rounded text-xs border transition"
                                                        :class="(sel.settings.container_padding || '') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'"
                                                        x-text="opt.l"></button>
                                            </template>
                                        </div>
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_container_radius') ?></label>
                                        <div class="grid grid-cols-3 gap-1">
                                            <template x-for="opt in [{k:'',l:<?= e($jt('blox_spacing_none')) ?>},{k:'md',l:<?= e($jt('blox_spacing_md')) ?>},{k:'xl',l:<?= e($jt('blox_spacing_lg')) ?>}]" :key="'cr'+opt.k">
                                                <button type="button" @click="sel.settings.container_radius = opt.k"
                                                        class="h-8 rounded text-xs border transition"
                                                        :class="(sel.settings.container_radius || '') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'"
                                                        x-text="opt.l"></button>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                                <?php /* 列间距 */ ?>
                                <div class="blox-property-span-full">
                                    <div class="flex items-center justify-between gap-2 mb-1.5">
                                        <label class="block text-xs font-medium text-gray-600"><?= __('blox_col_gap') ?></label>
                                        <div class="flex items-center gap-1">
                                            <div class="inline-flex rounded border border-gray-200 bg-gray-50 p-0.5">
                                                <template x-for="d in devices" :key="'section-gap-' + d.key">
                                                    <button type="button" @click="previewDevice = d.key" :title="d.label" :aria-label="d.label"
                                                            :data-testid="'blox-section-gap-device-' + d.key"
                                                            :data-responsive-state="sectionResponsiveState('gap', 'lg', d.key).overridden ? 'override' : 'inherit'"
                                                            class="relative w-6 h-5 rounded inline-flex items-center justify-center"
                                                            :class="previewDevice === d.key ? 'bg-blue-600 text-white' : 'text-gray-400 hover:text-blue-600'">
                                                        <i class="ti text-[11px]" :class="d.icon"></i>
                                                        <span x-show="sectionResponsiveState('gap', 'lg', d.key).overridden"
                                                              class="absolute top-0 right-0 w-1.5 h-1.5 rounded-full bg-amber-400 ring-1 ring-white"></span>
                                                    </button>
                                                </template>
                                            </div>
                                            <button type="button" x-show="previewDevice !== 'desktop' && sectionResponsiveState('gap', 'lg').overridden"
                                                    @click="inheritSectionResponsiveValue('gap', 'lg')"
                                                    :title="responsiveText.resetInherit" :aria-label="responsiveText.resetInherit"
                                                    data-testid="blox-section-gap-inherit"
                                                    class="w-6 h-6 rounded border border-gray-200 text-gray-400 hover:border-blue-300 hover:text-blue-600 inline-flex items-center justify-center">
                                                <i class="ti ti-link text-xs"></i>
                                            </button>
                                        </div>
                                    </div>
                                    <div class="grid grid-cols-5 gap-1">
                                        <template x-for="opt in padOptions.filter(opt => opt.k !== 'xs')" :key="'g'+opt.k">
                                            <button type="button" @click="setSectionResponsiveValue('gap', opt.k, 'lg')"
                                                    :data-testid="'blox-section-gap-' + opt.k"
                                                    class="h-8 rounded text-xs border transition"
                                                    :class="sectionResponsiveValue('gap', 'lg') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200'"
                                                    x-text="opt.label"></button>
                                        </template>
                                    </div>
                                    <p x-show="previewDevice !== 'desktop'" class="mt-1 text-[10px] text-gray-400 flex items-center gap-1">
                                        <i class="ti" :class="sectionResponsiveState('gap', 'lg').overridden ? 'ti-adjustments' : 'ti-link'"></i>
                                        <span x-text="responsiveStatusText(sectionResponsiveState('gap', 'lg'))"></span>
                                    </p>
                                </div>

                                <?php /* 对齐 */ ?>
                                <div class="blox-property-span-full">
                                    <label class="block text-xs font-medium text-gray-600 mb-1.5"><?= __('blox_col_align') ?></label>
                                    <div class="text-[10px] text-gray-400 mb-1"><?= __('blox_v_axis') ?></div>
                                    <div class="grid grid-cols-4 gap-1">
                                        <template x-for="opt in alignVOptions" :key="'a'+opt.k">
                                            <button type="button" @click="sel.settings.align_items = opt.k" :title="opt.label"
                                                    class="h-8 rounded border inline-flex items-center justify-center transition"
                                                    :class="(sel.settings.align_items || 'stretch') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200 hover:text-blue-500'">
                                                <i class="ti text-base" :class="'ti-' + opt.icon"></i>
                                            </button>
                                        </template>
                                    </div>
                                    <div class="text-[10px] text-gray-400 mb-1 mt-2"><?= __('blox_h_axis') ?></div>
                                    <div class="grid grid-cols-4 gap-1">
                                        <template x-for="opt in alignHOptions" :key="'j'+opt.k">
                                            <button type="button" @click="sel.settings.justify_items = opt.k" :title="opt.label"
                                                    class="h-8 rounded border inline-flex items-center justify-center transition"
                                                    :class="(sel.settings.justify_items || 'stretch') === opt.k ? 'border-blue-400 bg-blue-50 text-blue-600' : 'border-gray-200 text-gray-500 hover:border-blue-200 hover:text-blue-500'">
                                                <i class="ti text-base" :class="'ti-' + opt.icon"></i>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                                <?php /* 列卡片化：渲染器仅在列数 > 1 时生效 */ ?>
                                <div x-show="sel.columns.length > 1" class="blox-property-span-full">
                                    <label class="flex items-center gap-2 cursor-pointer">
                                        <input type="checkbox" class="rounded border-gray-300"
                                               :checked="!!sel.settings.col_card"
                                               @change="sel.settings.col_card = $event.target.checked">
                                        <span class="text-xs font-medium text-gray-600"><?= __('blox_col_card') ?></span>
                                    </label>
                                    <p class="text-[10px] text-gray-400 mt-1"><?= __('blox_col_card_hint') ?></p>
                                </div>
                                </div>
                                <?php // 区块高级配置：ID / CSS 类 / 自定义 CSS（只在选中区块层时显示） ?>
                                <?php require __DIR__ . '/section-advanced.php'; ?>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
            </div>
        </aside>

        <div data-testid="blox-left-panel-resizer"
             x-show="!leftPanelCollapsed"
             class="blox-panel-resizer"
             :class="leftPanelResizing ? 'is-active' : ''"
             role="separator" aria-orientation="vertical" tabindex="0"
             aria-valuemin="240" :aria-valuemax="leftPanelMaximum()"
             :aria-valuenow="leftPanelWidth" :aria-valuetext="leftPanelWidth + 'px'"
             aria-controls="blox-canvas-workspace"
             title="<?= e(__('blox_resize_element_panel_hint')) ?>"
             aria-label="<?= e(__('blox_resize_element_panel')) ?>"
             @pointerdown="startLeftPanelResize($event)"
             @pointermove="resizeLeftPanel($event)"
             @pointerup="finishLeftPanelResize($event)"
             @pointercancel="finishLeftPanelResize($event)"
             @dblclick="resetLeftPanelWidth()"
             @keydown.left.prevent="resizeLeftPanelBy(-16)"
             @keydown.right.prevent="resizeLeftPanelBy(16)"
             @keydown.home.prevent="resetLeftPanelWidth()">
            <span aria-hidden="true"></span>
        </div>

        <?php /* 中：画布 */ ?>
        <main id="blox-canvas-workspace" x-ref="canvasHost" data-testid="blox-canvas-host"
              class="flex-1 min-w-0 bg-gray-200 flex flex-col"
              :class="canvasDragActive ? 'overflow-hidden' : 'overflow-auto'"
              @contextmenu.prevent="openCtx($event, 'canvas', {})">
            <?php if (!$isHomeBlox && !$templateId): ?>
            <?php $visibilityChannel = $redirectedFromPage ?? $page; require ROOT_PATH . '/admin/includes/page_visibility_notice.php'; ?>
            <?php endif; ?>
            <div x-show="legacyPageContent" x-cloak data-testid="blox-legacy-page-notice"
                 class="shrink-0 border-b border-amber-200 bg-amber-50 px-3 py-2.5 text-amber-900 sm:px-4">
                <div class="mx-auto flex max-w-4xl flex-wrap items-center gap-x-4 gap-y-2">
                    <span class="inline-flex min-w-0 flex-1 items-start gap-2 text-xs leading-relaxed">
                        <i class="ti ti-file-code mt-0.5 shrink-0 text-base text-amber-600"></i>
                        <span><strong class="font-semibold"><?= e(__('blox_legacy_page_title')) ?></strong> <?= e(__('blox_legacy_page_desc')) ?></span>
                    </span>
                    <button type="button" @click="openPageTemplates()" data-testid="blox-legacy-page-templates"
                            class="h-8 shrink-0 rounded bg-amber-900 px-3 text-xs font-medium text-white hover:bg-amber-800 inline-flex items-center gap-1.5">
                        <i class="ti ti-layout-grid-add text-sm"></i><?= e(__('blox_legacy_page_action')) ?>
                    </button>
                </div>
            </div>
            <?php /* 2.0.3 自动封面陷阱：前台会在 Blox 内容前插入整宽封面图，画布里看不到，提示并可一键关闭 */ ?>
            <div x-show="pageHero && pageHero.cover_applicable && pageHero.show_cover && !pageCoverNoticeDismissed" x-cloak
                 data-testid="blox-page-cover-notice"
                 class="shrink-0 border-b border-amber-200 bg-amber-50 px-3 py-2.5 text-amber-900 sm:px-4">
                <div class="mx-auto flex max-w-4xl flex-wrap items-center gap-x-4 gap-y-2">
                    <span class="inline-flex min-w-0 flex-1 items-start gap-2 text-xs leading-relaxed">
                        <i class="ti ti-photo mt-0.5 shrink-0 text-base text-amber-600"></i>
                        <span><strong class="font-semibold"><?= e(__('blox_page_cover_notice_title')) ?></strong> <?= e(__('blox_page_cover_notice_desc')) ?></span>
                    </span>
                    <button type="button" @click="disablePageCover()" :disabled="pageHeroSaving" data-testid="blox-page-cover-off"
                            class="h-8 shrink-0 rounded bg-amber-900 px-3 text-xs font-medium text-white hover:bg-amber-800 disabled:opacity-50"><?= e(__('blox_page_cover_off')) ?></button>
                    <button type="button" @click="pageCoverNoticeDismissed = true" data-testid="blox-page-cover-keep"
                            class="h-8 shrink-0 rounded border border-amber-300 px-3 text-xs text-amber-900 hover:bg-amber-100"><?= e(__('blox_page_cover_keep')) ?></button>
                </div>
            </div>
            <?php /* r14 面包屑：选择模型的另一个视图（稳定派生自 selected*，重排/undo 后天然正确）；点父级只改选择 */ ?>
            <div x-show="breadcrumb().length > 0" x-cloak data-testid="blox-breadcrumb"
                 class="sticky top-0 z-40 flex items-center gap-0.5 px-3 py-1 bg-white/95 backdrop-blur border-b border-gray-200 text-xs shrink-0">
                <template x-for="(c, idx) in breadcrumb()" :key="idx">
                    <span class="flex items-center gap-0.5">
                        <span x-show="idx > 0" class="text-gray-300">›</span>
                        <button type="button" @click="crumbGo(c)"
                                class="px-1.5 py-0.5 rounded hover:bg-gray-100 max-w-[10rem] truncate"
                                :class="idx === breadcrumb().length - 1 ? 'text-blue-600 font-medium' : 'text-gray-500'"
                                x-text="c.label"></button>
                    </span>
                </template>
            </div>
            <div x-ref="canvasViewport" data-testid="blox-canvas-viewport"
                 :style="previewViewportStyle()"
                 class="flex-1 min-h-0 flex items-start justify-center p-3" @click.self="deselectAll()">
            <div class="relative" :style="previewShellStyle()">
                <iframe x-ref="canvas" data-testid="blox-canvas" title="<?= e(__('blox_editor_canvas_title')) ?>"
                        class="bg-white shadow-xl border-0 rounded"
                        :style="previewFrameStyle()"></iframe>
                <?php // 原生 HTML5 拖放无法可靠跨 iframe。拖动期间由父页面透明层接收事件，
                      // 再把画布坐标交给预览页解析，普通点击时保持 pointer-events:none。 ?>
                <div data-testid="blox-canvas-drop-bridge"
                     aria-hidden="true"
                     @dragover.prevent.stop="canvasPaletteDragOver($event)"
                     @dragleave="canvasPaletteDragLeave($event)"
                     @drop.prevent.stop="canvasPaletteDrop($event)"
                     class="absolute inset-0 z-30"
                     :class="canvasDragActive ? 'pointer-events-auto' : 'pointer-events-none'"></div>
                <?php // 2.3.4：预览失败常驻提示。没有可显示的预览 → 盖住空白画布的错误面板；
                      // 还留着上一次成功的预览 → 顶部横条，预览本身不动。两者都带重试。 ?>
                <div x-show="previewError && !previewError.kept" x-cloak data-testid="blox-canvas-preview-error"
                     role="alert" class="absolute inset-0 z-40 flex items-center justify-center bg-white/95 p-6 rounded">
                    <div class="max-w-md text-center">
                        <i class="ti ti-alert-triangle text-3xl text-amber-500" aria-hidden="true"></i>
                        <p class="mt-2 text-sm font-semibold text-gray-800"><?= e(__('blox_preview_error_title')) ?></p>
                        <p class="mt-1 text-sm text-gray-600 break-words" data-testid="blox-canvas-preview-error-message" x-text="previewError ? previewError.message : ''"></p>
                        <button type="button" @click="refreshPreview()" :disabled="previewLoading" data-testid="blox-canvas-preview-error-retry"
                                class="mt-4 inline-flex min-h-11 items-center gap-1.5 rounded bg-blue-600 px-4 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-50">
                            <i class="ti ti-refresh" aria-hidden="true"></i><span><?= e(__('blox_preview_retry')) ?></span>
                        </button>
                    </div>
                </div>
                <div x-show="previewError && previewError.kept" x-cloak data-testid="blox-canvas-preview-stale"
                     role="alert" class="absolute inset-x-0 top-0 z-40 flex items-start gap-2 border-b border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 shadow-sm">
                    <i class="ti ti-alert-triangle mt-0.5 shrink-0" aria-hidden="true"></i>
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold"><?= e(__('blox_preview_error_kept')) ?></p>
                        <p class="break-words" data-testid="blox-canvas-preview-stale-message" x-text="previewError ? previewError.message : ''"></p>
                    </div>
                    <button type="button" @click="refreshPreview()" :disabled="previewLoading" data-testid="blox-canvas-preview-stale-retry"
                            class="shrink-0 inline-flex min-h-8 items-center gap-1 rounded border border-amber-400 bg-white px-2 font-medium hover:bg-amber-100 disabled:opacity-50">
                        <i class="ti ti-refresh" aria-hidden="true"></i><span><?= e(__('blox_preview_retry')) ?></span>
                    </button>
                </div>
                <?php
                // 空画布的提示只保留一处 —— 由预览页自己渲染（BloxCanvasPreview 的
                // .yk-empty-doc：「画布还是空的 / 从模板库导入 / 从空白区块开始」）。
                //
                // 这里原先还有一层编辑器侧的浮层（快捷加区块/分栏/元素库 + 一行提示），
                // 与 iframe 内那张卡片触发条件相同、位置又几乎重合，新建单页时两段文字
                // 直接叠在一起糊成一团（2026-08-24 用户反馈）。iframe 内那套更靠谱：
                // 它随预览缩放定位、带「从模板库导入」这个最有用的首动作，且有单元测试
                // 覆盖（BloxEditorPreviewContractTest）；浮层这套没有任何测试引用。
                //
                // 分栏快捷选择在元素库的「布局」分类里仍可用，不是唯一入口。
                ?>
            </div>
            </div>
        </main>

        <div x-show="!rightPanelCollapsed"
             data-testid="blox-right-panel-resizer"
             class="blox-panel-resizer is-right"
             :class="rightPanelResizing ? 'is-active' : ''"
             role="separator" aria-orientation="vertical" tabindex="0"
             aria-valuemin="224" :aria-valuemax="rightPanelMaximum()"
             :aria-valuenow="rightPanelWidth" :aria-valuetext="rightPanelWidth + 'px'"
             aria-controls="blox-structure-panel"
             title="<?= e(__('blox_resize_structure_panel_hint')) ?>"
             aria-label="<?= e(__('blox_resize_structure_panel')) ?>"
             @pointerdown="startRightPanelResize($event)"
             @pointermove="resizeRightPanel($event)"
             @pointerup="finishRightPanelResize($event)"
             @pointercancel="finishRightPanelResize($event)"
             @dblclick="resetRightPanelWidth()"
             @keydown.left.prevent="resizeRightPanelBy(16)"
             @keydown.right.prevent="resizeRightPanelBy(-16)"
             @keydown.home.prevent="resetRightPanelWidth()">
            <span aria-hidden="true"></span>
        </div>

        <?php /* 右：常驻结构树 */ ?>
        <aside id="blox-structure-panel" data-testid="blox-right-panel"
               class="blox-mobile-panel blox-structure-panel w-64 shrink-0 bg-white border-l border-gray-200 flex flex-col"
               :class="mobilePanel === 'structure' ? 'is-open' : ''" :style="rightPanelStyle()">
            <div class="h-10 px-2 flex items-center border-b border-gray-100 shrink-0"
                 :class="rightPanelContentVisible() ? 'justify-between' : 'justify-center'">
                <span x-show="rightPanelContentVisible()" class="text-xs font-semibold text-gray-500 tracking-wide inline-flex items-center gap-1">
                    <i class="ti ti-list-tree text-sm"></i><?= __('blox_mobile_structure') ?>
                    <span class="text-[10px] font-normal opacity-70" x-text="sections.length"></span>
                </span>
                <button type="button" x-show="rightPanelContentVisible() && selectedSi >= 0" @click="deselectAll()" data-testid="blox-clear-selection"
                        title="<?= e(__('blox_deselect_append')) ?>" aria-label="<?= e(__('blox_deselect_append')) ?>"
                        class="h-8 w-8 ml-auto shrink-0 rounded text-gray-500 hover:bg-gray-100 inline-flex items-center justify-center"><i class="ti ti-square-off" aria-hidden="true"></i></button>
                <button type="button" data-testid="blox-right-panel-toggle"
                        class="blox-structure-collapse h-7 w-7 shrink-0 rounded text-gray-400 hover:bg-gray-100 hover:text-gray-700 inline-flex items-center justify-center"
                        :title="structurePanelExpanded() ? rightPanelText.collapse : rightPanelText.expand"
                        :aria-label="structurePanelExpanded() ? rightPanelText.collapse : rightPanelText.expand"
                        :aria-expanded="String(structurePanelExpanded())" aria-controls="blox-structure-panel"
                        @click="toggleRightPanel()">
                    <i class="ti text-sm" :class="structurePanelExpanded() ? 'ti-chevron-right' : 'ti-chevron-left'"></i>
                </button>
            </div>
            <div x-show="rightPanelContentVisible()" class="border-b border-gray-100 p-2 shrink-0">
<?php if ($templateId && in_array(($templateType ?? ''), ['header', 'footer'], true)): ?>
                <button type="button" @click="openHeaderPresets()"
                        data-testid="blox-<?php echo e((string) $templateType); ?>-presets-open"
                        class="h-9 w-full rounded-md border border-blue-200 bg-blue-50 px-2.5 text-xs font-medium text-blue-700 hover:border-blue-300 hover:bg-blue-100 inline-flex items-center justify-center gap-1.5 transition"
                        title="<?php echo e(__($templateType === 'footer' ? 'blox_footer_presets' : 'blox_header_presets')); ?>"
                        aria-label="<?php echo e(__($templateType === 'footer' ? 'blox_footer_presets' : 'blox_header_presets')); ?>">
                    <i class="ti <?php echo $templateType === 'footer' ? 'ti-layout-bottombar' : 'ti-layout-navbar'; ?> text-base"></i>
                    <span class="truncate"><?php echo e(__($templateType === 'footer' ? 'blox_footer_presets' : 'blox_header_presets')); ?></span>
                </button>
<?php elseif (!$templateId || !in_array(($templateType ?? ''), ['header', 'footer'], true)): ?>
                <div class="grid gap-2 <?php echo !$isHomeBlox && !$templateId ? 'grid-cols-2' : 'grid-cols-1'; ?>">
                <button type="button" @click="openPrebuiltSections()" data-testid="blox-prebuilt-open"
                        class="h-9 min-w-0 rounded-md border border-blue-200 bg-blue-50 px-2 text-xs font-medium text-blue-700 hover:border-blue-300 hover:bg-blue-100 inline-flex items-center justify-center gap-1.5 transition"
                        title="<?php echo e(__('blox_prebuilt_sections')); ?>" aria-label="<?php echo e(__('blox_prebuilt_sections')); ?>">
                    <i class="ti ti-layout-grid-add text-base"></i><span class="truncate"><?php echo e(__('blox_prebuilt_sections')); ?></span>
                </button>
<?php if (!$isHomeBlox && !$templateId): ?>
                <button type="button" @click="openPageTemplates()" data-testid="blox-page-library-open"
                        class="h-9 min-w-0 rounded-md border border-gray-200 bg-white px-2 text-xs font-medium text-gray-600 hover:border-blue-300 hover:text-blue-700 inline-flex items-center justify-center gap-1.5 transition"
                        title="<?php echo e(__('blox_page_library')); ?>" aria-label="<?php echo e(__('blox_page_library')); ?>">
                    <i class="ti ti-files text-base"></i><span class="truncate"><?php echo e(__('blox_page_library')); ?></span>
                </button>
<?php endif; ?>
                </div>
<?php endif; ?>
<?php if ($templateId && in_array(($templateType ?? ''), ['header', 'footer'], true)): ?>
                <div x-show="ctxMatch" x-cloak class="mt-2 border border-blue-200 bg-blue-50/70 px-2.5 py-2"
                     data-testid="blox-area-current-match">
                    <p class="text-[10px] font-semibold uppercase text-blue-500" x-text="areaMatchText.current"></p>
                    <p class="mt-0.5 truncate text-xs font-medium text-blue-900" x-text="ctxMatch ? ctxMatch.name : ''"></p>
                    <p class="mt-0.5 text-[10px] text-blue-700">
                        <span x-text="ctxMatch ? (areaMatchText[ctxMatch.scope] || areaMatchText.unknown) : ''"></span>
                        <span x-show="ctxMatch && ctxMatch.languageSpecific" x-text="' · ' + areaMatchText.language"></span>
                    </p>
                    <a href="/admin/blox_templates.php?type=<?php echo e((string) $templateType); ?>#blox-current-areas"
                       @click="requestEditorNavigation($event)" data-testid="blox-area-current-manage"
                       class="mt-1.5 inline-flex items-center gap-1 text-[10px] font-medium text-blue-700 hover:text-blue-900">
                        <i class="ti ti-adjustments-horizontal" aria-hidden="true"></i><span x-text="areaMatchText.manage"></span>
                    </a>
                </div>
<?php endif; ?>
<?php require __DIR__ . '/theme-content-panel.php'; ?>
            </div>
            <div x-show="rightPanelContentVisible()" class="flex-1 overflow-y-auto blox-scroll p-2 space-y-1" x-ref="tree" data-sort-sections data-testid="blox-tree">
                <p class="sr-only" role="status" aria-live="polite" aria-atomic="true"
                   x-text="treeDropIntent ? treeDropIntent.label : ''"></p>
                <template x-if="sections.length === 0">
                    <p class="text-xs text-gray-400 text-center py-8"><?= __('blox_click_any_element') ?></p>
                </template>
                <template x-for="(section, si) in sections" :key="section.id">
                    <div @click="treeSectionClick($event, si)"
                         @contextmenu.prevent.stop="openCtx($event, 'section', {si: si})"
                         :data-section-id="section.id" :data-section-index="si"
                         :data-selected="selectedSi === si ? '1' : '0'"
                         :data-multi-selected="isMultiSelected(section.id) ? '1' : '0'"
                         :data-section-label="sectionLabel(section, si)" data-testid="blox-tree-section"
                         class="group">
                        <div data-testid="blox-tree-section-card" class="rounded-lg border cursor-pointer transition"
                             :class="isMultiSelected(section.id) ? 'border-blue-400 bg-blue-50 ring-1 ring-blue-300' : (selectedSi === si ? 'border-blue-400 bg-blue-50' : 'border-gray-200 hover:border-blue-200')">
                        <div data-section-drag-handle class="blox-tree-drop-node flex items-center gap-2 px-2.5 py-2">
                            <span x-cloak x-show="treeDropMatches('template-section:' + si + ':before')"
                                  class="blox-tree-drop-line is-before" data-testid="blox-tree-drop-indicator"
                                  :data-drop-intent="treeDropIntent ? treeDropIntent.intent : ''"
                                  :data-drop-valid="treeDropIntent && treeDropIntent.valid ? '1' : '0'">
                                <span class="blox-tree-drop-label" x-text="treeDropIntent ? treeDropIntent.label : ''"></span>
                            </span>
                            <i class="ti ti-layout-board text-sm shrink-0"
                               :class="selectedSi === si ? 'text-blue-500' : 'text-gray-400'"></i>
                            <span class="text-sm truncate flex-1" :title="sectionLabel(section, si)"
                                  data-testid="blox-tree-section-label" x-text="sectionLabel(section, si)"></span>
                            <span class="text-[10px] text-gray-400" x-text="<?= e($jt('blox_n_elements')) ?>.replace(':n', elCount(section))"></span>
                            <span x-cloak x-show="treeDropMatches('template-section:' + si + ':after')"
                                  class="blox-tree-drop-line is-after" data-testid="blox-tree-drop-indicator"
                                  :data-drop-intent="treeDropIntent ? treeDropIntent.intent : ''"
                                  :data-drop-valid="treeDropIntent && treeDropIntent.valid ? '1' : '0'">
                                <span class="blox-tree-drop-label" x-text="treeDropIntent ? treeDropIntent.label : ''"></span>
                            </span>
                        </div>
                        <?php /* 该区块展开：容器节点 → 列 → 元素 */ ?>
                        <div x-show="selectedSi === si" x-collapse>
                            <div class="px-2 pb-1">
                                <div @click.stop="selectContainer(si)"
                                     data-testid="blox-tree-container"
                                     :data-selected="isContainerSelected(si) ? '1' : '0'"
                                     @contextmenu.prevent.stop="openCtx($event, 'container', {si: si})"
                                     @dragover="treeColumnDragOver($event, si, 0, 'section-container:' + si + '.0')"
                                     @dragleave="treeDragLeave($event)" @drop="treeDrop($event)"
                                     class="blox-tree-drop-node flex items-center gap-1.5 pl-2 pr-1 py-1 rounded cursor-pointer transition"
                                     :class="(treeDropMatches('section-container:' + si + '.0:column-end') || treeDropMatches('section-container:' + si + '.0:section-after')) ? 'blox-tree-drop-inside-valid' : (isContainerSelected(si) ? 'bg-blue-100 text-blue-700' : 'hover:bg-gray-100 text-gray-600')">
                                    <i class="ti ti-box-margin text-xs shrink-0"></i>
                                    <span class="text-xs flex-1"><?= __('blox_tree_container') ?></span>
                                    <span class="text-[10px] text-gray-400" x-text="section.columns.length > 1 ? <?= e($jt('blox_n_cols')) ?>.replace(':n', section.columns.length) : ''"></span>
                                    <span x-cloak x-show="treeDropMatches('section-container:' + si + '.0:column-end') || treeDropMatches('section-container:' + si + '.0:section-after')"
                                          class="blox-tree-drop-inside" data-testid="blox-tree-drop-indicator"
                                          :data-drop-intent="treeDropIntent ? treeDropIntent.intent : ''"
                                          :data-drop-valid="treeDropIntent && treeDropIntent.valid ? '1' : '0'"
                                          x-text="treeDropIntent ? treeDropIntent.label : ''"></span>
                                </div>
                            <div class="ml-3 pl-1.5 border-l border-gray-100 space-y-1">
                                <template x-if="section.settings && section.settings.title">
                                    <div @click.stop="selectSectionField(si, 'title')"
                                         @dblclick.stop.prevent="editSectionField(si, 'title')"
                                         @contextmenu.prevent.stop="openCtx($event, 'sectionField', {si: si, field: 'title'})"
                                         class="flex items-center gap-1.5 pl-2 pr-1 py-1 rounded cursor-pointer transition"
                                         :class="isSectionFieldSelected(si, 'title') ? 'bg-blue-100 text-blue-700' : 'hover:bg-gray-100 text-gray-600'"
                                         title="<?= e(__('blox_dbl_edit_title')) ?>">
                                        <i class="ti ti-h-2 text-xs shrink-0"></i>
                                        <span class="text-[9px] text-gray-400 shrink-0"><?= __('blox_field_title_short') ?></span>
                                        <span class="text-xs truncate flex-1" x-text="section.settings.title"></span>
                                    </div>
                                </template>
                                <template x-if="section.settings && section.settings.subtitle">
                                    <div @click.stop="selectSectionField(si, 'subtitle')"
                                         @dblclick.stop.prevent="editSectionField(si, 'subtitle')"
                                         @contextmenu.prevent.stop="openCtx($event, 'sectionField', {si: si, field: 'subtitle'})"
                                         class="flex items-center gap-1.5 pl-2 pr-1 py-1 rounded cursor-pointer transition"
                                         :class="isSectionFieldSelected(si, 'subtitle') ? 'bg-blue-100 text-blue-700' : 'hover:bg-gray-100 text-gray-600'"
                                         title="<?= e(__('blox_dbl_edit_subtitle')) ?>">
                                        <i class="ti ti-text-caption text-xs shrink-0"></i>
                                        <span class="text-[9px] text-gray-400 shrink-0"><?= __('blox_field_subtitle') ?></span>
                                        <span class="text-xs truncate flex-1" x-text="section.settings.subtitle"></span>
                                    </div>
                                </template>
                                <template x-if="isProjectedHomeColumnsSection(section)">
                                    <div class="space-y-1 py-0.5">
                                        <template x-for="(group, gi) in homeFieldGroups(projectedHomeElement(section))" :key="'about-column-' + group.key">
                                            <div class="rounded border border-gray-100 bg-white/70">
                                                <div @click.stop="selectProjectedHomeColumn(si, group)"
                                                     :data-home-column-tree="si + '.0.0.' + group.key"
                                                     @contextmenu.prevent.stop="openCtx($event, 'element', {si: si, ci: 0, ei: 0})"
                                                     class="flex items-center gap-1.5 px-2 py-1.5 rounded cursor-pointer transition"
                                                     :class="isProjectedHomeGroupSelected(si, group) ? 'bg-green-100 text-green-700' : 'hover:bg-gray-100 text-gray-600'">
                                                    <i class="ti ti-columns-1 text-xs shrink-0"></i>
                                                    <span class="text-xs font-medium" x-text="<?= e($jt('blox_col_word')) ?>.replace(':n', gi + 1)"></span>
                                                    <span class="text-[10px] truncate flex-1 text-gray-400" x-text="group.label"></span>
                                                    <span class="text-[10px] text-gray-400" x-text="homeGroupSpanLabel(projectedHomeElement(section), group)"></span>
                                                </div>
                                                <div class="ml-3 pl-1.5 border-l border-gray-200 pb-1">
                                                    <template x-for="field in group.fields" :key="field.key">
                                                        <button type="button"
                                                                @click.stop="selectHomeField(si + '.0.0', field.key)"
                                                                :data-home-field-tree="si + '.0.0.' + field.key"
                                                                class="w-full flex items-center gap-1.5 pl-2 pr-1 py-1 rounded text-left transition"
                                                                :class="isElSelected(si,0,0) && selectedHomeField === field.key ? 'bg-blue-100 text-blue-700' : 'hover:bg-gray-100 text-gray-600'">
                                                            <i class="ti text-xs shrink-0" :class="'ti-' + field.icon"></i>
                                                            <span class="text-xs truncate flex-1" x-text="field.label"></span>
                                                        </button>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                                <template x-for="(col, ci) in section.columns" :key="col.id">
                                    <div x-show="!isProjectedHomeColumnsSection(section)"
                                         @dragover="treeColumnDragOver($event, si, ci, 'column:' + si + '.' + ci)"
                                         @dragleave="treeDragLeave($event)" @drop="treeDrop($event)"
                                         :data-si="si" :data-ci="ci" data-sort-elements data-testid="blox-tree-column"
                                         :data-selected="isColumnSelected(si, ci) ? '1' : '0'"
                                         class="blox-tree-drop-node rounded transition">
                                        <?php // 单列时不显示列标题——只有一列，说「列1」是噪音 ?>
                                        <div @click.stop="selectColumn(si, ci)"
                                             @contextmenu.prevent.stop="openCtx($event, 'column', {si: si, ci: ci})"
                                             class="flex items-center gap-1 pl-1 pr-1 py-1 rounded cursor-pointer transition"
                                             :class="isColumnSelected(si, ci) ? 'bg-green-100 text-green-700' : 'hover:bg-gray-100 text-gray-500'">
                                            <i class="ti ti-columns-1 text-[11px] shrink-0"></i>
                                            <span class="text-[10px] flex-1" x-text="<?= e($jt('blox_col_word')) ?>.replace(':n', ci + 1)"></span>
                                            <span class="text-[10px] text-gray-400" data-testid="blox-tree-column-span"
                                                  :data-span="effectiveColumnSpan(section, ci, previewDevice).span" :data-source="effectiveColumnSpan(section, ci, previewDevice).source"
                                                  :title="treeColumnSpanTitle(section, ci)" x-text="treeColumnSpanText(section, ci)"></span>
                                        </div>
                                        <template x-if="col.elements.length === 0">
                                            <p class="text-[10px] text-gray-300 pl-2 py-1"><?= __('blox_tree_empty') ?></p>
                                        </template>
                                        <span x-cloak x-show="treeDropMatches('column:' + si + '.' + ci + ':column-end') || treeDropMatches('column:' + si + '.' + ci + ':section-after')"
                                              class="blox-tree-drop-line is-after" data-testid="blox-tree-drop-indicator"
                                              :class="treeDropIntent && !treeDropIntent.valid ? 'is-invalid' : ''"
                                              :data-drop-intent="treeDropIntent ? treeDropIntent.intent : ''"
                                              :data-drop-valid="treeDropIntent && treeDropIntent.valid ? '1' : '0'">
                                            <span class="blox-tree-drop-label" x-text="treeDropIntent ? treeDropIntent.label : ''"></span>
                                        </span>
                                        <template x-for="(el, ei) in col.elements" :key="el.id">
                                            <div :data-item-id="el.id"
                                                 :data-element-type="el.type"
                                                 :data-multi-selected="isMultiSelected(el.id) ? '1' : '0'"
                                                 :data-home-block-type="el.type === 'home-block' ? (((el.data || {}).block_type) || '') : ''"
                                                 data-sort-el-item data-testid="blox-tree-element"
                                                 :data-selected="(isElSelected(si, ci, ei) || isMultiSelected(el.id)) ? '1' : '0'">
                                                <div data-element-drag-handle @click.stop="treeElementClick($event, si, ci, ei)"
                                                     @contextmenu.prevent.stop="openCtx($event, 'element', {si: si, ci: ci, ei: ei})"
                                                     @dragover="treeElementDragOver($event, si, ci, ei, el)"
                                                     @dragleave="treeDragLeave($event)" @drop="treeDrop($event)"
                                                     class="blox-tree-drop-node flex items-center gap-1.5 pl-2 pr-1 py-1 rounded cursor-pointer group/el transition"
                                                     :class="treeDropMatches('element:' + si + '.' + ci + '.' + ei + ':inside') ? (treeDropIntent && treeDropIntent.valid ? 'blox-tree-drop-inside-valid' : 'blox-tree-drop-inside-invalid') : isMultiSelected(el.id) ? 'bg-blue-50 text-blue-700 ring-1 ring-blue-300' : (treeDropMatches('element:' + si + '.' + ci + '.' + ei + ':inside') ? (treeDropIntent && treeDropIntent.valid ? 'blox-tree-drop-inside-valid' : 'blox-tree-drop-inside-invalid') : (isElSelected(si,ci,ei) ? 'bg-blue-100 text-blue-700' : 'hover:bg-gray-100 text-gray-600'))">
                                                    <i class="ti text-xs shrink-0" :class="'ti-' + elIcon(el.type)"></i>
                                                    <span class="text-xs truncate flex-1" x-text="elLabel(el)"></span>
                                                    <span class="hidden group-hover/el:flex items-center gap-0.5 shrink-0">
                                                        <button type="button" @click.stop="moveElement(si,ci,ei,-1)" :disabled="ei===0"
                                                                class="p-0.5 hover:text-blue-600 disabled:opacity-25" title="<?= e(__('blox_ctx_move_up')) ?>">
                                                            <i class="ti ti-arrow-up text-xs"></i></button>
                                                        <button type="button" @click.stop="moveElement(si,ci,ei,1)" :disabled="ei===col.elements.length-1"
                                                                class="p-0.5 hover:text-blue-600 disabled:opacity-25" title="<?= e(__('blox_ctx_move_down')) ?>">
                                                            <i class="ti ti-arrow-down text-xs"></i></button>
                                                        <button type="button" @click.stop="deleteElement(si,ci,ei)"
                                                                class="p-0.5 hover:text-red-500" title="<?= e(__('delete')) ?>">
                                                            <i class="ti ti-trash text-xs"></i></button>
                                                    </span>
                                                    <span x-cloak x-show="treeDropMatches('element:' + si + '.' + ci + '.' + ei + ':before')"
                                                          class="blox-tree-drop-line is-before" data-testid="blox-tree-drop-indicator"
                                                          :class="treeDropIntent && !treeDropIntent.valid ? 'is-invalid' : ''"
                                                          data-drop-intent="before" :data-drop-valid="treeDropIntent && treeDropIntent.valid ? '1' : '0'">
                                                        <span class="blox-tree-drop-label" x-text="treeDropIntent ? treeDropIntent.label : ''"></span>
                                                    </span>
                                                    <span x-cloak x-show="treeDropMatches('element:' + si + '.' + ci + '.' + ei + ':after')"
                                                          class="blox-tree-drop-line is-after" data-testid="blox-tree-drop-indicator"
                                                          :class="treeDropIntent && !treeDropIntent.valid ? 'is-invalid' : ''"
                                                          data-drop-intent="after" :data-drop-valid="treeDropIntent && treeDropIntent.valid ? '1' : '0'">
                                                        <span class="blox-tree-drop-label" x-text="treeDropIntent ? treeDropIntent.label : ''"></span>
                                                    </span>
                                                    <span x-cloak x-show="treeDropMatches('element:' + si + '.' + ci + '.' + ei + ':inside')"
                                                          class="blox-tree-drop-inside" data-testid="blox-tree-drop-indicator"
                                                          :class="treeDropIntent && !treeDropIntent.valid ? 'is-invalid' : ''"
                                                          data-drop-intent="inside" :data-drop-valid="treeDropIntent && treeDropIntent.valid ? '1' : '0'"
                                                          x-text="treeDropIntent ? treeDropIntent.label : ''"></span>
                                                </div>
                                                <?php /* 复合元素命名区域：稳定、可选中、可展开；不是可删除的 children */ ?>
                                                <template x-if="elRegions(el.type).length > 0">
                                                    <div class="ml-3 pl-1.5 border-l border-gray-200 py-0.5"
                                                         :data-si="si" :data-ci="ci" :data-ei="ei" data-catalog-regions>
                                                        <button type="button" @click.stop="toggleRegionGroup(el)"
                                                                :data-testid="'blox-tree-regions-toggle-' + (el.id || '')"
                                                                :aria-expanded="regionGroupOpen(el) ? 'true' : 'false'"
                                                                class="w-full flex items-center gap-1 pl-1 pr-1 py-0.5 rounded text-[10px] text-gray-400 hover:text-gray-600">
                                                            <i class="ti ti-chevron-right text-[10px] transition" :class="regionGroupOpen(el) ? 'rotate-90' : ''"></i>
                                                            <span><?= e(__('blox_catalog_regions_group')) ?></span>
                                                        </button>
                                                        <div x-show="regionGroupOpen(el)" class="space-y-0.5">
                                                            <template x-for="region in elRegions(el.type)" :key="region.key">
                                                                <div @click.stop="selectElementRegion(si, ci, ei, region.key)"
                                                                     :data-testid="'blox-tree-region-' + region.key"
                                                                     :data-selected="(isElSelected(si, ci, ei) && selectedRegion === region.key) ? '1' : '0'"
                                                                     class="flex items-center gap-1.5 pl-2 pr-1 py-1 rounded cursor-pointer transition"
                                                                     :class="(isElSelected(si, ci, ei) && selectedRegion === region.key) ? 'bg-blue-100 text-blue-700' : 'hover:bg-gray-100 text-gray-600'">
                                                                    <i class="ti text-xs shrink-0" :class="'ti-' + region.icon"></i>
                                                                    <span class="text-xs truncate flex-1" x-text="region.label"></span>
                                                                </div>
                                                            </template>
                                                        </div>
                                                    </div>
                                                </template>
                                                <?php /* 容器：子元素树（0b 起随嵌套容器递归到 7 层子级；层级 1 保留全部既有交互锚点） */ ?>
                                                <?php
                                                // 深层（2..7）子树由此闭包生成：点选/右键/上下移/删除/同层拖拽排序可用；
                                                // 跨层拖放与画布 palette 落点在容器互嵌开闸批次补。
                                                $bloxChildTreeLevel = function (int $level) use (&$bloxChildTreeLevel, $jt): string {
                                                    if ($level > 7) {
                                                        return '';
                                                    }
                                                    $parentVar = $level === 2 ? 'cel' : 'cel' . ($level - 1);
                                                    $var = 'cel' . $level;
                                                    $idx = 'cei' . $level;
                                                    $indices = ['cei'];
                                                    for ($i = 2; $i <= $level; $i++) {
                                                        $indices[] = 'cei' . $i;
                                                    }
                                                    $subPath = '[' . implode(', ', $indices) . ']';
                                                    $ownerPath = '[' . implode(', ', array_slice($indices, 0, -1)) . ']';
                                                    $kids = '((' . $parentVar . '.data || {}).children || [])';
                                                    $emptyText = e($jt('blox_empty_container'));
                                                    $moveUp = e(__('blox_ctx_move_up'));
                                                    $moveDown = e(__('blox_ctx_move_down'));
                                                    $deleteLabel = e(__('delete'));
                                                    return <<<HTML
                                                <template x-if="elSchema({$parentVar}.type).container">
                                                    <div class="ml-3 pl-1.5 border-l border-gray-200" :data-si="si" :data-ci="ci" :data-ei="ei"
                                                         data-sort-children :data-sub-path="JSON.stringify({$ownerPath})">
                                                        <template x-if="{$kids}.length === 0">
                                                            <p class="text-[10px] text-gray-300 pl-2 py-0.5" x-text="{$emptyText}"></p>
                                                        </template>
                                                        <template x-for="({$var}, {$idx}) in {$kids}" :key="{$var}.id">
                                                            <div data-sort-child-item :data-item-id="{$var}.id" :data-element-type="{$var}.type"
                                                                 :data-multi-selected="isMultiSelected({$var}.id) ? '1' : '0'">
                                                                <div data-child-drag-handle @click.stop="treeChildClickAt(\$event, si, ci, ei, {$subPath})"
                                                                     @contextmenu.prevent.stop="openCtx(\$event, 'child', {si: si, ci: ci, ei: ei, cei: cei, subPath: {$subPath}})"
                                                                     class="blox-tree-drop-node flex items-center gap-1.5 pl-2 pr-1 py-1 rounded cursor-pointer group/cel transition"
                                                                     :class="isMultiSelected({$var}.id) ? 'bg-blue-50 text-blue-700 ring-1 ring-blue-300' : (isDescendantSelected(si, ci, ei, {$subPath}) ? 'bg-blue-100 text-blue-700' : 'hover:bg-gray-100 text-gray-600')">
                                                                    <i class="ti text-xs shrink-0" :class="'ti-' + elIcon({$var}.type)"></i>
                                                                    <span class="text-xs truncate flex-1" x-text="elLabel({$var})"></span>
                                                                    <span class="hidden group-hover/cel:flex items-center gap-0.5 shrink-0">
                                                                        <button type="button" @click.stop="moveNodeAt(si, ci, ei, {$subPath}, -1)" :disabled="{$idx}===0"
                                                                                class="p-0.5 hover:text-blue-600 disabled:opacity-25" title="{$moveUp}">
                                                                            <i class="ti ti-arrow-up text-xs"></i></button>
                                                                        <button type="button" @click.stop="moveNodeAt(si, ci, ei, {$subPath}, 1)" :disabled="{$idx}==={$kids}.length-1"
                                                                                class="p-0.5 hover:text-blue-600 disabled:opacity-25" title="{$moveDown}">
                                                                            <i class="ti ti-arrow-down text-xs"></i></button>
                                                                        <button type="button" @click.stop="deleteNodeAt(si, ci, ei, {$subPath})"
                                                                                class="p-0.5 hover:text-red-500" title="{$deleteLabel}">
                                                                            <i class="ti ti-trash text-xs"></i></button>
                                                                    </span>
                                                                </div>
                                                                {$bloxChildTreeLevel($level + 1)}
                                                            </div>
                                                        </template>
                                                    </div>
                                                </template>
HTML;
                                                };
                                                ?>
                                                <template x-if="elSchema(el.type).container && (el.type !== 'home-block' || String((el.data || {}).block_type || '') === 'banner')">
                                                    <div class="ml-3 pl-1.5 border-l border-gray-200" :data-si="si" :data-ci="ci" :data-ei="ei" data-sort-children data-sub-path="[]">
                                                        <template x-if="(el.data.children || []).length === 0">
                                                            <p class="text-[10px] text-gray-300 pl-2 py-0.5" x-text="el.type === 'list-dynamic' ? <?php echo htmlspecialchars(json_encode(__('blox_loop_template_empty'), JSON_UNESCAPED_UNICODE), ENT_QUOTES); ?> : (el.type === 'home-block' ? homeDynamicText.inherit : <?= e($jt('blox_empty_container')) ?>)"></p>
                                                        </template>
                                                        <template x-for="(cel, cei) in (el.data.children || [])" :key="cel.id">
                                                            <div data-sort-child-item :data-item-id="cel.id" :data-element-type="cel.type"
                                                                 :data-multi-selected="isMultiSelected(cel.id) ? '1' : '0'">
                                                                <div data-child-drag-handle @click.stop="treeChildClick($event, si, ci, ei, cei)"
                                                                     @contextmenu.prevent.stop="openCtx($event, 'child', {si: si, ci: ci, ei: ei, cei: cei})"
                                                                     @dragover="treeChildDragOver($event, si, ci, ei, cei)"
                                                                     @dragleave="treeDragLeave($event)" @drop="treeDrop($event)"
                                                                     class="blox-tree-drop-node flex items-center gap-1.5 pl-2 pr-1 py-1 rounded cursor-pointer group/cel transition"
                                                                     :class="isMultiSelected(cel.id) ? 'bg-blue-50 text-blue-700 ring-1 ring-blue-300' : (isChildSelected(si,ci,ei,cei) ? 'bg-blue-100 text-blue-700' : 'hover:bg-gray-100 text-gray-600')">
                                                                    <i class="ti text-xs shrink-0" :class="'ti-' + elIcon(cel.type)"></i>
                                                                    <span class="text-xs truncate flex-1" x-text="elLabel(cel)"></span>
                                                                    <span class="hidden group-hover/cel:flex items-center gap-0.5 shrink-0">
                                                                        <button type="button" @click.stop="moveChild(si,ci,ei,cei,-1)" :disabled="cei===0"
                                                                                class="p-0.5 hover:text-blue-600 disabled:opacity-25" title="<?= e(__('blox_ctx_move_up')) ?>">
                                                                            <i class="ti ti-arrow-up text-xs"></i></button>
                                                                        <button type="button" @click.stop="moveChild(si,ci,ei,cei,1)" :disabled="cei===(el.data.children||[]).length-1"
                                                                                class="p-0.5 hover:text-blue-600 disabled:opacity-25" title="<?= e(__('blox_ctx_move_down')) ?>">
                                                                            <i class="ti ti-arrow-down text-xs"></i></button>
                                                                        <button type="button" @click.stop="deleteChild(si,ci,ei,cei)"
                                                                                class="p-0.5 hover:text-red-500" title="<?= e(__('delete')) ?>">
                                                                            <i class="ti ti-trash text-xs"></i></button>
                                                                    </span>
                                                                    <span x-cloak x-show="treeDropMatches('child:' + si + '.' + ci + '.' + ei + '.' + cei + ':before')"
                                                                          class="blox-tree-drop-line is-before" data-testid="blox-tree-drop-indicator"
                                                                          :class="treeDropIntent && !treeDropIntent.valid ? 'is-invalid' : ''"
                                                                          data-drop-intent="before" :data-drop-valid="treeDropIntent && treeDropIntent.valid ? '1' : '0'">
                                                                        <span class="blox-tree-drop-label" x-text="treeDropIntent ? treeDropIntent.label : ''"></span>
                                                                    </span>
                                                                    <span x-cloak x-show="treeDropMatches('child:' + si + '.' + ci + '.' + ei + '.' + cei + ':after')"
                                                                          class="blox-tree-drop-line is-after" data-testid="blox-tree-drop-indicator"
                                                                          :class="treeDropIntent && !treeDropIntent.valid ? 'is-invalid' : ''"
                                                                          data-drop-intent="after" :data-drop-valid="treeDropIntent && treeDropIntent.valid ? '1' : '0'">
                                                                        <span class="blox-tree-drop-label" x-text="treeDropIntent ? treeDropIntent.label : ''"></span>
                                                                    </span>
                                                                </div>
                                                                <?= $bloxChildTreeLevel(2) ?>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </template>
                                                <template x-if="homeFieldGroups(el).length > 0">
                                                    <div class="ml-3 pl-1.5 border-l border-blue-200 space-y-1 py-1">
                                                        <div class="flex items-center gap-1.5 px-2 py-1 text-[10px] text-blue-600">
                                                            <i class="ti ti-box-multiple shrink-0"></i>
                                                            <span class="font-medium" x-text="homeFieldBlueprint(el).summary"></span>
                                                            <span x-show="String((el.data || {}).block_type || '') === 'about'"
                                                                  class="truncate text-gray-400" x-text="homeAboutLayoutLabel(el)"></span>
                                                        </div>
                                                        <template x-for="group in homeFieldGroups(el)" :key="group.key">
                                                            <details class="pl-1 group/home-fields" :open="homeFieldGroupOpen(group)">
                                                                <summary @click.stop class="list-none flex items-center gap-1.5 px-2 py-1 rounded text-[10px] font-medium text-gray-500 cursor-pointer hover:bg-gray-100">
                                                                    <i class="ti text-[11px] shrink-0" :class="'ti-' + group.icon"></i>
                                                                    <span class="truncate flex-1" x-text="group.displayLabel"></span>
                                                                    <i class="ti ti-chevron-right text-[10px] transition group-open/home-fields:rotate-90"></i>
                                                                </summary>
                                                                <template x-for="field in group.fields" :key="field.key">
                                                                    <button type="button"
                                                                            @click.stop="selectHomeField(si + '.' + ci + '.' + ei, field.key)"
                                                                            class="w-full flex items-center gap-1.5 pl-5 pr-1 py-1 rounded text-left transition"
                                                                            :class="isElSelected(si,ci,ei) && selectedHomeField === field.key ? 'bg-blue-100 text-blue-700' : 'hover:bg-gray-100 text-gray-600'">
                                                                        <i class="ti text-xs shrink-0" :class="'ti-' + field.icon"></i>
                                                                        <span class="text-xs truncate flex-1" x-text="field.label"></span>
                                                                    </button>
                                                                </template>
                                                            </details>
                                                        </template>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>
                            </div>
                        </div>
                        <?php /* 该区块的操作（选中时展开） */ ?>
                        <div x-show="selectedSi === si" class="flex items-center gap-1 px-2 pb-2 border-t border-gray-100 pt-1.5" x-collapse>
                            <button type="button" @click.stop="moveSection(si,-1)" :disabled="si===0"
                                    class="p-1 text-gray-400 hover:text-blue-500 disabled:opacity-30" title="<?= e(__('blox_ctx_move_up')) ?>">
                                <i class="ti ti-arrow-up text-sm"></i></button>
                            <button type="button" @click.stop="moveSection(si,1)" :disabled="si===sections.length-1"
                                    class="p-1 text-gray-400 hover:text-blue-500 disabled:opacity-30" title="<?= e(__('blox_ctx_move_down')) ?>">
                                <i class="ti ti-arrow-down text-sm"></i></button>
                            <button type="button" @click.stop="duplicateSection(si)"
                                    class="p-1 text-gray-400 hover:text-blue-500" title="<?= e(__('blox_copy')) ?>">
                                <i class="ti ti-copy text-sm"></i></button>
                            <div class="flex-1"></div>
                            <button type="button" @click.stop="deleteSection(si)"
                                    class="p-1 text-gray-400 hover:text-red-500" title="<?= e(__('delete')) ?>">
                                <i class="ti ti-trash text-sm"></i></button>
                        </div>
                        </div>
                        <div x-show="selectedSi === si || si === sections.length - 1" class="flex items-center gap-2 py-2" data-testid="blox-tree-section-boundary">
                            <span class="flex-1 border-t border-dashed border-gray-300" aria-hidden="true"></span>
                            <button type="button" @click.stop="openSectionInsert(si + 1, $event)" @contextmenu.stop data-testid="blox-section-insert-after"
                                    aria-haspopup="dialog" class="min-h-8 px-2 rounded border border-gray-200 bg-white text-xs text-blue-700 hover:border-blue-300 hover:bg-blue-50 inline-flex items-center justify-center gap-1">
                                <i class="ti ti-plus" aria-hidden="true"></i><?= e(__('blox_insert_section_here')) ?>
                            </button>
                            <span class="flex-1 border-t border-dashed border-gray-300" aria-hidden="true"></span>
                        </div>
                    </div>
                </template>
            </div>
        </aside>
    </div>

    <nav class="blox-mobile-toolbar" aria-label="<?= e(__('blox_mobile_panel_aria')) ?>">
        <button type="button" :class="mobilePanel === 'library' ? 'is-active' : ''" data-testid="blox-mobile-library"
                @click="mobilePanel = mobilePanel === 'library' ? '' : 'library'; libOpen = true">
            <i class="ti ti-category"></i><span x-text="mobileText.library"></span>
        </button>
        <button type="button" :class="mobilePanel === '' ? 'is-active' : ''" data-testid="blox-mobile-canvas-view"
                @click="mobilePanel = ''">
            <i class="ti ti-device-desktop"></i><span x-text="mobileText.canvas"></span>
        </button>
        <button type="button" :class="mobilePanel === 'structure' ? 'is-active' : ''" data-testid="blox-mobile-structure"
                @click="mobilePanel = mobilePanel === 'structure' ? '' : 'structure'">
            <i class="ti ti-list-tree"></i><span x-text="mobileText.structure"></span>
        </button>
        <button type="button" :disabled="!sel" data-testid="blox-mobile-settings"
                :class="mobilePanel === 'settings' ? 'is-active' : ''"
                @click="if (!sel) { mobilePanel = 'library'; libOpen = true; } else { mobilePanel = mobilePanel === 'settings' ? '' : 'settings'; libOpen = false; }">
            <i class="ti ti-adjustments"></i><span x-text="mobileText.settings"></span>
        </button>
    </nav>
    <div class="blox-mobile-backdrop" x-cloak x-show="mobilePanel !== ''" @click="mobilePanel = ''"></div>
