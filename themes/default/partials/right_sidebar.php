<?php
/**
 * 右侧导航侧边栏
 *
 * 需要变量: $rightSidebarTitle, $rightSidebarChannels, $channelId
 * 可选变量: $rightSidebarActiveId (覆盖高亮ID，用于下载子分类等场景)
 *          $rightSidebarItems  预构建链接 [{label,url,active}]，用于下载分类等
 *                              非 channel 场景；设置后优先于 $rightSidebarChannels
 */
$activeId = $rightSidebarActiveId ?? $channelId;
$sidebarItems = $rightSidebarItems ?? null;
?>
<div class="w-full lg:w-64">
    <div class="bg-white rounded-lg shadow">
        <div class="bg-white text-gray-900 px-4 py-4 text-lg font-semibold border-b border-gray-200 rounded-t-lg">
            <?php echo e($rightSidebarTitle); ?>
        </div>
        <nav class="divide-y" aria-label="<?php echo e($rightSidebarTitle); ?>">
            <?php if (is_array($sidebarItems)): ?>
                <?php foreach ($sidebarItems as $it): ?>
                <a href="<?php echo e($it['url']); ?>"<?php echo !empty($it['active']) ? ' aria-current="page"' : ''; ?>
                   class="block px-4 py-3 hover:bg-gray-50 transition <?php echo !empty($it['active']) ? 'text-primary bg-blue-50 font-medium' : 'text-gray-700 hover:text-primary'; ?>">
                    <?php echo e($it['label']); ?>
                </a>
                <?php endforeach; ?>
            <?php else: ?>
                <?php foreach ($rightSidebarChannels as $sub): ?>
                <a href="<?php echo e(contentListUrl($sub)); ?>"<?php echo (int)$sub['id'] === $activeId ? ' aria-current="page"' : ''; ?>
                   class="block px-4 py-3 hover:bg-gray-50 transition <?php echo (int)$sub['id'] === $activeId ? 'text-primary bg-blue-50 font-medium' : 'text-gray-700 hover:text-primary'; ?>">
                    <?php echo e($sub['name']); ?>
                </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </nav>
    </div>

    <?php /* Contact Information */ ?>
    <div class="bg-white rounded-lg shadow mt-6">
        <div class="px-4 py-3 border-b font-bold text-dark"><?php echo __('footer_contact'); ?></div>
        <div class="p-4 space-y-3 text-sm">
            <?php if ($phone = configRawLang('contact_phone')): ?>
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 flex-shrink-0 text-primary" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"></path>
                </svg>
                <?php $phoneDial = preg_replace('/[^0-9+]/', '', (string) $phone); ?>
                <?php if (strlen((string) $phoneDial) >= 3): ?>
                <a href="tel:<?php echo e($phoneDial); ?>" class="yk-default-contact hover:text-primary transition"><?php echo e($phone); ?></a>
                <?php else: ?>
                <span><?php echo e($phone); ?></span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($email = configRawLang('contact_email')): ?>
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 flex-shrink-0 text-primary" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>
                </svg>
                <?php if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false): ?>
                <a href="mailto:<?php echo e($email); ?>" class="yk-default-contact min-w-0 break-all hover:text-primary transition"><?php echo e($email); ?></a>
                <?php else: ?>
                <span class="min-w-0 break-all"><?php echo e($email); ?></span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($address = configRawLang('contact_address')): ?>
            <div class="flex items-start gap-2">
                <svg class="w-4 h-4 flex-shrink-0 text-primary mt-0.5" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path>
                </svg>
                <span><?php echo e($address); ?></span>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
