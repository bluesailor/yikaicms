    </main>

<?php
$siteName = configRawLang('site_name', 'Yikai CMS');
// lang-aware：根据当前 siteLang 自动读 footer_nav_en / footer_nav_ja
$footerNavRaw = function_exists('configJsonLang')
    ? configJsonLang('footer_nav')
    : (config('footer_nav') ?: '');
$footerNav = function_exists('footerNavigationGroups')
    ? footerNavigationGroups($footerNavRaw)
    : ($footerNavRaw ? (json_decode($footerNavRaw, true) ?: []) : []);
?>

    <?php do_action('ik_footer_before'); ?>

    <?php if (empty($GLOBALS['ykBloxPageFrame']['page_footer_hidden'])): ?>
    <!-- footer -->
    <?php $ykBloxFooter = function_exists('bloxAreaHtml') ? bloxAreaHtml('footer') : ''; ?>
    <?php if ($ykBloxFooter !== ''): ?>
    <?php echo $ykBloxFooter; // Blox 页脚接管；未发布时保留主题原生页脚 ?>
    <?php else: ?>
    <footer class="bg-slate-900 text-gray-400">
        <?php if (!empty($footerNav)): ?>
        <div class="border-b border-slate-800">
            <div class="container mx-auto px-4 py-4">
                <div class="flex flex-wrap gap-x-8 gap-y-3 justify-center text-sm">
                    <?php foreach ($footerNav as $group): ?>
                    <?php foreach (($group['links'] ?? []) as $li => $link): ?>
                    <?php if ($li > 0): ?><span class="opacity-30" aria-hidden="true">|</span><?php endif; ?>
                    <a href="<?php echo e(safeUrl((string) ($link['url'] ?? ''))); ?>"<?php echo ($link['target'] ?? '_self') === '_blank' ? ' target="_blank" rel="nofollow noopener"' : ''; ?> class="hover:text-white transition"><?php echo e($link['name']); ?></a>
                    <?php endforeach; ?>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php
        $footerPhone = trim((string) configRawLang('contact_phone'));
        $footerDial = (string) preg_replace('/[^0-9+]/', '', $footerPhone);
        $footerEmail = trim((string) configRawLang('contact_email'));
        $footerAddress = trim((string) configRawLang('contact_address'));
        ?>
        <?php if ($footerPhone !== '' || $footerEmail !== '' || $footerAddress !== ''): ?>
        <div class="border-b border-slate-800">
            <address class="container mx-auto px-4 py-6 flex flex-wrap justify-center gap-x-8 gap-y-3 text-sm not-italic">
                <?php if ($footerPhone !== ''): ?>
                <span><?php echo e(__('contact_phone_label')); ?>:
                    <?php if (strlen($footerDial) >= 3): ?><a href="tel:<?php echo e($footerDial); ?>" class="text-gray-300 hover:text-white transition"><?php echo e($footerPhone); ?></a><?php else: ?><?php echo e($footerPhone); ?><?php endif; ?></span>
                <?php endif; ?>
                <?php if ($footerEmail !== ''): ?>
                <span><?php echo e(__('contact_email_label')); ?>:
                    <?php if (filter_var($footerEmail, FILTER_VALIDATE_EMAIL) !== false): ?><a href="mailto:<?php echo e($footerEmail); ?>" class="text-gray-300 hover:text-white transition break-all"><?php echo e($footerEmail); ?></a><?php else: ?><?php echo e($footerEmail); ?><?php endif; ?></span>
                <?php endif; ?>
                <?php if ($footerAddress !== ''): ?>
                <span><?php echo e(__('contact_address_label')); ?>: <?php echo e($footerAddress); ?></span>
                <?php endif; ?>
            </address>
        </div>
        <?php endif; ?>

        <div class="container mx-auto px-4 py-6">
            <div class="flex flex-wrap items-center justify-between gap-4 text-sm">
                <div>
                    <?php
                    $copyrightTpl = function_exists('configRawLang') ? configRawLang('footer_copyright_text', '') : config('footer_copyright_text', '');
                    if ($copyrightTpl) {
                        echo e(str_replace(['{year}', '{site_name}'], [date('Y'), $siteName], $copyrightTpl));
                    } else {
                        echo '&copy; ' . date('Y') . ' ' . e($siteName) . ' ' . __('footer_copyright') . '.';
                    }
                    ?>
                </div>
                <div class="flex flex-wrap gap-4">
                    <?php if ((function_exists('displayLang') ? displayLang() : siteLang()) === 'zh-CN' && ($icp = config('site_icp'))): ?>
                    <a href="https://beian.miit.gov.cn/" target="_blank" rel="nofollow" class="hover:text-white transition"><?php echo e($icp); ?></a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </footer>
    <?php endif; ?>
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

    // Scroll-in effects and number count-up; visitors who ask for less motion get the final state at once.
    (function() {
        if (!('IntersectionObserver' in window) || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            document.querySelectorAll('[data-animate], [data-stagger]').forEach(function(el) { el.classList.add('animated'); });
            return;
        }
        var observer = new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('animated');
                    observer.unobserve(entry.target);
                    entry.target.querySelectorAll('.stat-number[data-count]').forEach(function(el) {
                        animateNumber(el);
                    });
                }
            });
        }, { threshold: 0.15, rootMargin: '0px 0px -40px 0px' });

        document.querySelectorAll('[data-animate], [data-stagger]').forEach(function(el) {
            observer.observe(el);
        });

        function animateNumber(el) {
            var text = el.dataset.count;
            var num = parseInt(text.replace(/[^0-9]/g, ''));
            if (!num || num < 2) return;
            var suffix = text.replace(/[0-9]/g, '');
            var duration = Math.min(1500, Math.max(800, num * 2));
            var start = performance.now();
            function tick(now) {
                var progress = Math.min((now - start) / duration, 1);
                var eased = 1 - Math.pow(1 - progress, 3);
                el.textContent = Math.floor(num * eased) + suffix;
                if (progress < 1) requestAnimationFrame(tick);
                else el.textContent = text;
            }
            requestAnimationFrame(tick);
        }
    })();
    </script>
    <?php if (!empty($isHomePage)): ?>
    <script src="<?php echo e(assetVer('/themes/business/assets/js/header.js')); ?>"></script>
    <?php endif; ?>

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

    <?php if (!empty($extraJs)): ?>
    <?php echo $extraJs; ?>
    <?php endif; ?>
    <?php do_action('ik_footer_scripts'); ?>
    <?php do_action('render_footer'); ?>
    <?php renderCustomerService(); ?>
    <?php echo config('custom_body_code', ''); ?>
</body>
</html>
