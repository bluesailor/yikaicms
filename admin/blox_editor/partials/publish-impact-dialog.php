<?php
/**
 * 发布确认框（2.4.0 执行单第 03 项）：首页与产品详情模板发布前列出受影响的语言与共享内容。
 * 摘要只读（publish_summary），取消不会保存或发布任何东西。方法见 publish-check-methods.php。
 */
declare(strict_types=1);
?>
    <template x-if="publishImpact.open">
        <div tabindex="-1" x-ref="publishImpactDialog" x-init="focusDialog($refs.publishImpactDialog)"
             data-testid="blox-publish-impact-dialog" :data-kind="publishImpact.kind"
             :data-state="publishImpact.loading ? 'loading' : (publishImpact.error ? 'error' : 'ready')"
             @keydown="dialogKeydown($event, $refs.publishImpactDialog, () => answerPublishImpact(false))"
             role="dialog" aria-modal="true" aria-labelledby="blox-publish-impact-title"
             class="fixed inset-0 z-[150] flex items-center justify-center p-6">
            <div class="absolute inset-0 bg-black/50" @click="answerPublishImpact(false)"></div>
            <div class="relative w-full max-w-[560px] max-h-[86vh] overflow-y-auto rounded-xl bg-white shadow-2xl">
                <div class="px-5 py-4 border-b border-gray-200">
                    <h3 id="blox-publish-impact-title" class="font-semibold text-gray-900" x-text="publishImpactText.title"></h3>
                    <p class="mt-1 text-xs text-gray-500" x-text="publishImpact.kind === 'home' ? publishImpactText.homeNote : (publishImpact.kind === 'component' ? publishImpactText.componentNote : publishImpactText.templateNote)"></p>
                </div>
                <div class="p-5 space-y-4 text-sm text-gray-700">
                    <p x-show="publishImpact.loading" class="inline-flex items-center gap-2 text-gray-500" data-testid="blox-publish-impact-loading">
                        <i class="ti ti-loader-2 animate-spin" aria-hidden="true"></i><span x-text="publishImpactText.loading"></span>
                    </p>
                    <p x-show="publishImpact.error" x-cloak class="text-amber-700" data-testid="blox-publish-impact-error" x-text="publishImpact.error"></p>
                    <?php // 2.4.x 第 10 项：组件母版——使用位置与发布后会失效的实例值 ?>
                    <template x-if="publishImpact.summary && publishImpact.kind === 'component'">
                        <div class="space-y-4">
                            <section>
                                <h4 class="mb-1 font-medium text-gray-900" x-text="publishImpactText.componentPlaces"></h4>
                                <ul class="mt-1 space-y-0.5" data-testid="blox-publish-impact-places">
                                    <template x-for="row in publishImpactPlaceRows()" :key="row.key">
                                        <li :data-doc="row.key" x-text="row.text"></li>
                                    </template>
                                </ul>
                                <p x-show="publishImpactPlaceRows().length === 0" class="text-gray-500"
                                   data-testid="blox-publish-impact-no-places" x-text="publishImpactText.componentNoPlaces"></p>
                            </section>
                            <section>
                                <h4 class="mb-1 font-medium text-gray-900" x-text="publishImpactText.componentOverrides"></h4>
                                <ul class="mt-1 space-y-0.5 text-amber-800" data-testid="blox-publish-impact-overrides">
                                    <template x-for="row in publishImpactOverrideRows()" :key="row.key">
                                        <li :data-prop="row.key" :data-change="row.change" x-text="row.text"></li>
                                    </template>
                                </ul>
                                <p x-show="publishImpactOverrideRows().length === 0" class="text-gray-500"
                                   data-testid="blox-publish-impact-overrides-kept" x-text="publishImpactText.componentOverridesKept"></p>
                                <label x-show="publishImpactOverrideRows().length > 0" class="mt-2 flex items-start gap-2 text-gray-900">
                                    <input type="checkbox" class="mt-0.5" x-model="publishImpact.acknowledged" data-testid="blox-publish-impact-ack">
                                    <span x-text="publishImpactText.componentAck"></span>
                                </label>
                            </section>
                        </div>
                    </template>
                    <template x-if="publishImpact.summary && publishImpact.kind !== 'component'">
                        <div class="space-y-4">
                            <section>
                                <h4 class="mb-1 font-medium text-gray-900" x-text="publishImpactText.languagesHeading"></h4>
                                <p class="text-xs text-gray-500" x-show="publishImpactLanguageNote() !== ''" x-text="publishImpactLanguageNote()"></p>
                                <ul class="mt-1 space-y-0.5" data-testid="blox-publish-impact-languages">
                                    <template x-for="row in publishImpactLanguageRows()" :key="row.code">
                                        <li :data-lang="row.code" x-text="row.text"></li>
                                    </template>
                                </ul>
                                <p x-show="publishImpactLanguageRows().length === 0" class="text-gray-500"
                                   data-testid="blox-publish-impact-no-language" x-text="publishImpactText.noLanguageChanges"></p>
                            </section>
                            <section>
                                <h4 class="mb-1 font-medium text-gray-900" x-text="publishImpactText.sharedHeading"></h4>
                                <p class="text-xs text-gray-500" x-text="publishImpact.kind === 'home' ? publishImpactText.homeSharedNote : publishImpactText.templateSharedNote"></p>
                                <ul class="mt-1 space-y-0.5" data-testid="blox-publish-impact-shared">
                                    <template x-for="(line, index) in publishImpactSharedLines()" :key="index">
                                        <li x-text="line"></li>
                                    </template>
                                </ul>
                                <p x-show="publishImpactSharedLines().length === 0" class="text-gray-500"
                                   data-testid="blox-publish-impact-no-shared" x-text="publishImpactText.noShared"></p>
                            </section>
                        </div>
                    </template>
                </div>
                <div class="px-5 py-4 border-t border-gray-200 flex justify-end gap-2">
                    <button type="button" @click="answerPublishImpact(false)" data-testid="blox-publish-impact-cancel"
                            class="h-9 rounded border border-gray-300 px-3 text-sm text-gray-700 hover:bg-gray-50" x-text="publishImpactText.cancel"></button>
                    <button type="button" x-ref="publishImpactConfirm" @click="answerPublishImpact(true)" data-testid="blox-publish-impact-confirm"
                            :disabled="publishImpact.loading || publishImpactNeedsAck()"
                            class="h-9 rounded bg-green-600 px-3 text-sm font-medium text-white hover:bg-green-500 disabled:opacity-50" x-text="publishImpactText.confirm"></button>
                </div>
            </div>
        </div>
    </template>
