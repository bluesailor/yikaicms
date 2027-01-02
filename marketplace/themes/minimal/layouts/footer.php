    </main>

    <?php do_action('ik_footer_before'); ?>

    <?php if (empty($GLOBALS['ykBloxPageFrame']['page_footer_hidden'])): ?>
    <!-- Footer -->
    <?php $ykBloxFooter = function_exists('bloxAreaHtml') ? bloxAreaHtml('footer') : ''; ?>
    <?php if ($ykBloxFooter !== ''): ?>
    <?php echo $ykBloxFooter; // Blox 页脚接管；未发布时保留主题原生页脚 ?>
    <?php else: ?>
    <footer class="minimal-footer" data-testid="minimal-theme-footer">
        <div class="minimal-footer-inner">
            <div class="minimal-footer-legal">
                <?php echo (new SiteCopyrightElement())->render(['show_icp' => true, 'show_police' => true, 'align' => 'center', 'tone' => 'dark']); ?>
            </div>
        </div>
    </footer>
    <?php endif; ?>
    <?php endif; ?>

    <script>
        // Mobile menu: button, link click, Escape and resize all keep aria-expanded right.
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

    <!-- scroll-in animation（滚动入场；缺它则 data-animate/stagger 元素停留在 opacity:0 → 看不到内容）-->
    <script>
    (function(){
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

    <?php if (!empty($extraJs)): ?>
    <?php echo $extraJs; ?>
    <?php endif; ?>
    <?php do_action('ik_footer_scripts'); ?>
    <?php do_action('render_footer'); ?>
    <?php renderCustomerService(); ?>
    <?php echo config('custom_body_code', ''); ?>
</body>
</html>
