<?php
declare(strict_types=1);
?>
<template x-if="isHomeProductBlock() && panelTab === 'content'">
    <div class="rounded border border-gray-200 bg-white p-3 space-y-3" data-testid="blox-home-product-manager"
         x-effect="syncHomeProductPicker(selEl && selEl.id, isManualHomeProductSelection())">
        <fieldset class="space-y-2">
            <legend class="text-xs font-semibold text-gray-700 mb-2"><?= e(__('blox_home_products_source')) ?></legend>
            <div class="flex flex-wrap gap-3 text-xs text-gray-700">
                <label class="inline-flex items-center gap-1.5">
                    <input type="radio" name="blox-home-product-source" :checked="!isManualHomeProductSelection()"
                           @change="setHomeProductMode(false)" data-testid="blox-home-products-auto">
                    <?= e(__('blox_home_products_auto')) ?>
                </label>
                <label class="inline-flex items-center gap-1.5">
                    <input type="radio" name="blox-home-product-source" :checked="isManualHomeProductSelection()"
                           @change="setHomeProductMode(true)" data-testid="blox-home-products-manual">
                    <?= e(__('blox_home_products_manual')) ?>
                </label>
            </div>
        </fieldset>
        <template x-if="isManualHomeProductSelection() && homeProductPicker && homeProductPicker.id === selEl.id">
            <div class="space-y-3">
                <p class="text-xs text-gray-600"><?= e(__('blox_home_products_hint', ['n' => HomeBloxBlockSchema::MAX_ITEMS])) ?></p>
                <label class="block text-xs font-medium text-gray-700">
                    <span class="block mb-1"><?= e(__('blox_home_products_search')) ?></span>
                    <input type="search" class="w-full rounded border border-gray-200 px-2 py-1.5"
                           :value="homeProductPicker.query" @input.debounce.250ms="searchHomeProducts($event.target.value, false)"
                           data-testid="blox-home-products-search">
                </label>
                <div class="max-h-40 overflow-auto border border-gray-200 rounded" data-testid="blox-home-product-results"
                     :aria-busy="homeProductPicker.loading">
                    <template x-for="(item, index) in homeProductPicker.items" :key="item.slug + ':' + index">
                        <button type="button" @click="changeHomeProduct('add', item.slug)"
                                :disabled="homeProductSelection().slugs.includes(item.slug) || homeProductSelection().slugs.length >= homeProductMax"
                                data-testid="blox-home-product-add"
                                class="w-full flex items-center justify-between gap-2 border-b border-gray-100 px-2 py-1.5 text-left text-xs text-gray-700 hover:bg-blue-50 disabled:opacity-50">
                            <span x-text="item.title"></span>
                            <i class="ti" :class="homeProductSelection().slugs.includes(item.slug) ? 'ti-check' : 'ti-plus'" aria-hidden="true"></i>
                        </button>
                    </template>
                    <p x-show="homeProductPicker.loading" role="status" class="px-2 py-1.5 text-xs text-gray-600"><?= e(__('blox_home_products_loading')) ?></p>
                    <p x-show="!homeProductPicker.loading && !homeProductPicker.error && homeProductPicker.items.length === 0"
                       class="px-2 py-1.5 text-xs text-gray-600"><?= e(__('blox_home_products_no_matches')) ?></p>
                    <button type="button" x-show="homeProductPicker.error"
                            @click="searchHomeProducts(homeProductPicker.query, false)"
                            class="w-full px-2 py-1.5 text-left text-xs text-red-600"><?= e(__('blox_home_products_retry')) ?></button>
                    <button type="button" x-show="homeProductPicker.more && !homeProductPicker.loading && !homeProductPicker.error"
                            @click="searchHomeProducts(homeProductPicker.query, true)"
                            class="w-full px-2 py-1.5 text-left text-xs text-blue-700"><?= e(__('blox_home_products_more')) ?></button>
                </div>
                <p class="text-xs font-semibold text-gray-700">
                    <?= e(__('blox_home_product_selected')) ?>
                    <span x-text="homeProductSelection().slugs.length + ' / ' + homeProductMax" aria-live="polite"></span>
                </p>
                <p x-show="homeProductSelection().slugs.length === 0" class="text-xs text-gray-600"><?= e(__('blox_home_products_empty')) ?></p>
                <ol class="space-y-1" data-testid="blox-home-products-order">
                    <template x-for="(slug, index) in homeProductSelection().slugs" :key="slug">
                        <li class="flex items-center gap-1 rounded border border-gray-200 px-1 py-1 text-xs text-gray-700"
                            :class="homeProductDrag === slug ? 'opacity-50' : ''"
                            @dragover.stop="if (homeProductDrag) $event.preventDefault()"
                            @drop.stop.prevent="dropHomeProduct($event, slug)"
                            :data-product-slug="slug" data-testid="blox-home-product-row">
                            <span draggable="true" @dragstart.stop="startHomeProductDrag($event, slug)"
                                  @dragend.stop="homeProductDrag = ''" data-testid="blox-home-product-drag"
                                  aria-hidden="true" class="cursor-move px-1 text-gray-500">
                                <i class="ti ti-grip-vertical"></i>
                            </span>
                            <span x-text="homeProductTitle(slug)" class="min-w-0 flex-1 break-words"></span>
                            <?php foreach (['up' => ['arrow-up', 'blox_ctx_move_up'], 'down' => ['arrow-down', 'blox_ctx_move_down'], 'remove' => ['x', 'blox_home_products_remove']] as $action => [$icon, $label]): ?>
                                <button type="button" @click="changeHomeProduct('<?= e($action) ?>', slug)"
                                        <?php if ($action !== 'remove'): ?>:disabled="<?= $action === 'up' ? 'index === 0' : 'index === homeProductSelection().slugs.length - 1' ?>"<?php endif; ?>
                                        data-testid="blox-home-product-<?= e($action) ?>"
                                        title="<?= e(__($label)) ?>" aria-label="<?= e(__($label)) ?>"
                                        class="w-7 h-7 shrink-0 rounded hover:bg-gray-100 disabled:opacity-40">
                                    <i class="ti ti-<?= e($icon) ?>" aria-hidden="true"></i>
                                </button>
                            <?php endforeach; ?>
                        </li>
                    </template>
                </ol>
            </div>
        </template>
    </div>
</template>
