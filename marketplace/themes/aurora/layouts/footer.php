    </main>

    <?php do_action('ik_footer_before'); ?>

    <?php if (empty($GLOBALS['ykBloxPageFrame']['page_footer_hidden'])): ?>
    <?php
    $_siteName = configRawLang('site_name', 'Yikai CMS');
    $_siteLogo = SiteAsset::availableUrl((string) configRawLang('site_logo', ''));
    $_phone = trim((string) configRawLang('contact_phone'));
    $_dial = (string) preg_replace('/[^0-9+]/', '', $_phone);
    $_email = trim((string) configRawLang('contact_email'));
    $_address = trim((string) configRawLang('contact_address'));
    // The footer navigation set in the admin; without one, the first entries of the main navigation.
    $_footerGroups = footerNavigationGroups();
    if ($_footerGroups === []) {
        $_links = [];
        foreach (array_slice($navChannels ?? getDefaultNavigation(null), 0, 6) as $_nav) {
            $_links[] = ['name' => (string) $_nav['name'], 'url' => getChannelUrl($_nav), 'target' => ($_nav['type'] ?? '') === 'link' ? (string) ($_nav['link_target'] ?? '_self') : '_self'];
        }
        $_footerGroups = $_links === [] ? [] : [['title' => __('pea_nav'), 'links' => $_links]];
    }
    ?>
    <!-- Footer -->
    <footer class="mt-auto border-t border-slate-800/60 bg-slate-950/50 backdrop-blur-sm relative">
        <div aria-hidden="true" class="absolute inset-x-0 top-0 h-px bg-gradient-to-r from-transparent via-indigo-500/50 to-transparent"></div>

        <div class="container mx-auto px-6 lg:px-8 py-12">
            <div class="aurora-footer-grid mb-10">
                <div class="aurora-footer-brand">
                    <a href="<?php echo e(isDynamicUrlMode() ? dynamicUrl('home') : langPrefix() . '/'); ?>" class="inline-flex min-h-11 items-center gap-2.5">
                        <?php if ($_siteLogo): ?>
                        <img src="<?php echo e($_siteLogo); ?>" alt="<?php echo e(configRawLang('site_logo_alt', '') ?: $_siteName); ?>" class="h-7 w-auto" loading="lazy">
                        <?php else: ?>
                        <span aria-hidden="true" class="w-7 h-7 rounded-lg bg-gradient-to-br from-indigo-500 to-purple-600 flex items-center justify-center text-white text-xs font-bold"><?php echo e(mb_substr($_siteName, 0, 1)); ?></span>
                        <span class="text-sm font-semibold text-slate-100"><?php echo e($_siteName); ?></span>
                        <?php endif; ?>
                    </a>
                    <p class="mt-4 text-sm text-slate-400 leading-relaxed max-w-md"><?php echo e(configJsonLang('site_description') ?: config('site_description', '')); ?></p>
                </div>

                <?php if ($_phone !== '' || $_email !== '' || $_address !== ''): ?>
                <address class="not-italic">
                    <h2 class="text-sm text-slate-200 font-semibold mb-3"><?php echo e(__('nav_contact')); ?></h2>
                    <ul class="space-y-2 text-sm text-slate-400">
                        <?php if ($_phone !== ''): ?>
                        <li class="flex items-start gap-2">
                            <svg class="w-4 h-4 mt-0.5 flex-shrink-0" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                            <?php if (strlen($_dial) >= 3): ?><a href="tel:<?php echo e($_dial); ?>" class="hover:text-white transition"><?php echo e($_phone); ?></a><?php else: ?><span><?php echo e($_phone); ?></span><?php endif; ?>
                        </li>
                        <?php endif; ?>
                        <?php if ($_email !== ''): ?>
                        <li class="flex items-start gap-2">
                            <svg class="w-4 h-4 mt-0.5 flex-shrink-0" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                            <?php if (filter_var($_email, FILTER_VALIDATE_EMAIL) !== false): ?><a href="mailto:<?php echo e($_email); ?>" class="hover:text-white transition break-all"><?php echo e($_email); ?></a><?php else: ?><span><?php echo e($_email); ?></span><?php endif; ?>
                        </li>
                        <?php endif; ?>
                        <?php if ($_address !== ''): ?>
                        <li class="flex items-start gap-2">
                            <svg class="w-4 h-4 mt-0.5 flex-shrink-0" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                            <span><?php echo e($_address); ?></span>
                        </li>
                        <?php endif; ?>
                    </ul>
                </address>
                <?php endif; ?>

                <?php foreach ($_footerGroups as $_group): ?>
                <?php $_groupTitle = trim((string) ($_group['title'] ?? '')) ?: __('pea_nav'); ?>
                <nav aria-label="<?php echo e($_groupTitle); ?>">
                    <h2 class="text-sm text-slate-200 font-semibold mb-3"><?php echo e($_groupTitle); ?></h2>
                    <ul class="space-y-2 text-sm">
                        <?php foreach ((array) ($_group['links'] ?? []) as $_link): ?>
                        <li><a href="<?php echo e(safeUrl((string) ($_link['url'] ?? ''))); ?>"<?php echo ($_link['target'] ?? '_self') === '_blank' ? ' target="_blank" rel="nofollow noopener"' : ''; ?> class="text-slate-400 hover:text-white transition"><?php echo e($_link['name'] ?? ''); ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </nav>
                <?php endforeach; ?>
            </div>

            <div class="aurora-footer-legal pt-6 border-t border-slate-800/60">
                <?php // Copyright wording, ICP and police records follow the site settings and the displayed language. ?>
                <?php echo (new SiteCopyrightElement())->render(['show_icp' => true, 'show_police' => true, 'align' => 'center', 'tone' => 'light']); ?>
            </div>
        </div>
    </footer>
    <?php endif; ?>

    <script>
        (function() {
            const button = document.getElementById('mobileMenuBtn');
            const menu = document.getElementById('mobileMenu');
            const hamburger = document.getElementById('hamburgerIcon');
            if (!button || !menu) return;

            function setOpen(open) {
                menu.classList.toggle('hidden', !open);
                hamburger?.classList.toggle('active', open);
                button.setAttribute('aria-expanded', open ? 'true' : 'false');
            }

            button.addEventListener('click', function() {
                setOpen(button.getAttribute('aria-expanded') !== 'true');
            });
            menu.addEventListener('click', function(event) {
                if (event.target.closest('a')) setOpen(false);
            });
            document.addEventListener('keydown', function(event) {
                if (event.key !== 'Escape' || button.getAttribute('aria-expanded') !== 'true') return;
                setOpen(false);
                button.focus();
            });
            window.addEventListener('resize', function() {
                if (window.innerWidth >= 1280) setOpen(false);
            });
        })();
    </script>

    <?php // Shared lightbox (previous/next, focus return): fetched only when the page has a lightbox link. ?>
    <script>
    (function () {
        if (!document.querySelector('a[data-lightbox]:not([data-lightbox="album"])')) return;
        var css = document.createElement('link');
        css.rel = 'stylesheet';
        css.href = '<?php echo BasePath::url(assetVer('/assets/css/yikay-lightbox.css')); ?>';
        document.head.appendChild(css);
        var script = document.createElement('script');
        script.src = '<?php echo BasePath::url(assetVer('/assets/js/yikay-lightbox.js')); ?>';
        script.defer = true;
        document.head.appendChild(script);
    })();
    </script>
    <?php BloxAssetCollector::addScript('/assets/js/scroll-anim.js'); ?>

    <?php if (!empty($extraJs)): ?>
    <?php echo $extraJs; ?>
    <?php endif; ?>
    <?php do_action('ik_footer_scripts'); ?>
    <?php do_action('render_footer'); ?>
    <?php renderCustomerService(); ?>
    <?php echo config('custom_body_code', ''); ?>
</body>
</html>
