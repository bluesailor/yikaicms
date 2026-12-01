(function (global) {
    "use strict";

    var SPEC_RANGE = /^(spec_[a-z][a-z0-9_]{1,63})\[(min|max)\]$/;
    var SPEC_KEY = /^spec_[a-z][a-z0-9_]{1,63}$/;

    // 结构化参数（2.3.3）：数值表单的 spec_x[min] / spec_x[max] 合成 spec_x=min~max；spec_* 按代码排序、放在 sort 前，
    // 与服务端的规范网址一致（不一致时服务端会 302 到规范网址）。「~」「,」不转义，链接好读也好分享。
    function buildFormUrl(action, entries) {
        var url = new URL(action || global.location.href, global.location.href);
        var plain = [];
        var spec = {};
        Array.from(entries).forEach(function (entry) {
            var name = String(entry[0]);
            var value = String(entry[1]).trim();
            var range = SPEC_RANGE.exec(name);
            if (range) {
                spec[range[1]] = spec[range[1]] || { min: "", max: "" };
                spec[range[1]][range[2]] = value;
                return;
            }
            if (value === "" || name === "page") return;
            if (SPEC_KEY.test(name)) spec[name] = value;
            else plain.push([name, value]);
        });
        var specPairs = Object.keys(spec).sort().map(function (name) {
            var item = spec[name];
            var value = typeof item === "string" ? item : (item.min !== "" || item.max !== "" ? item.min + "~" + item.max : "");
            return [name, value];
        }).filter(function (pair) { return pair[1] !== ""; });
        var sort = plain.filter(function (pair) { return pair[0] === "sort"; });
        var pairs = plain.filter(function (pair) { return pair[0] !== "sort"; }).concat(specPairs, sort);
        url.search = pairs.map(function (pair) {
            return encodeURIComponent(pair[0]) + "=" + encodeURIComponent(pair[1]).replace(/%2C/gi, ",");
        }).join("&");
        return url.toString();
    }

    function createLoader(fetcher) {
        var controller = null;
        var sequence = 0;
        return {
            abort: function () { if (controller) controller.abort(); },
            load: async function (url) {
                if (controller) controller.abort();
                controller = typeof AbortController !== "undefined" ? new AbortController() : null;
                var current = ++sequence;
                var response = await fetcher(url, {
                    method: "GET", credentials: "same-origin",
                    headers: { "X-Requested-With": "XMLHttpRequest", "Accept": "text/html" },
                    signal: controller ? controller.signal : undefined,
                });
                if (!response.ok) throw new Error("catalog-http");
                var html = await response.text();
                return current === sequence ? { html: html, url: response.url || url } : null;
            },
        };
    }

    function ensureStatus(root) {
        var doc = root.ownerDocument || document;
        var host = root.previousElementSibling;
        if (!host || !host.hasAttribute("data-catalog-status")) {
            host = doc.createElement("div");
            host.setAttribute("data-catalog-status", "");
            root.before(host);
        }
        var live = host.querySelector("[data-catalog-live]");
        if (!live) {
            live = doc.createElement("p");
            live.className = "sr-only";
            live.setAttribute("data-catalog-live", "");
            live.setAttribute("aria-live", "polite");
            live.setAttribute("aria-atomic", "true");
            host.append(live);
        }
        var error = host.querySelector("[data-catalog-error-box]");
        if (!error) {
            error = doc.createElement("div");
            error.hidden = true;
            error.setAttribute("data-catalog-error-box", "");
            error.setAttribute("role", "alert");
            error.className = "mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700";
            var message = doc.createElement("span");
            message.setAttribute("data-catalog-error-message", "");
            message.textContent = root.dataset.catalogError || "";
            var retry = doc.createElement("button");
            retry.type = "button";
            retry.setAttribute("data-catalog-retry-button", "");
            retry.className = "ml-3 font-semibold underline";
            retry.textContent = root.dataset.catalogRetry || "";
            error.append(message, retry);
            host.append(error);
        } else {
            var existingMessage = error.querySelector("[data-catalog-error-message]");
            var existingRetry = error.querySelector("[data-catalog-retry-button]");
            if (existingMessage) existingMessage.textContent = root.dataset.catalogError || "";
            if (existingRetry) existingRetry.textContent = root.dataset.catalogRetry || "";
        }
        return { live: live, error: error };
    }

    function controlledLink(link, root) {
        if (!link || !root.contains(link) || link.target || link.hasAttribute("download")) return false;
        return !!link.closest("[data-catalog-facets],[data-catalog-sort],[data-catalog-pagination]");
    }

    function syncHeadMetadata(doc, parsed) {
        if (!doc || !parsed) return;
        var nextCanonical = parsed.querySelector("link[rel=\"canonical\"]");
        var canonicalHref = nextCanonical ? nextCanonical.getAttribute("href") : "";
        var canonical = doc.querySelector("link[rel=\"canonical\"]");
        if (canonical && canonicalHref) canonical.setAttribute("href", canonicalHref);
        // 结构化参数筛选页是 noindex,follow（2.3.3），清掉筛选后去掉
        var nextRobots = parsed.querySelector("meta[name=\"robots\"]");
        var robots = doc.querySelector("meta[name=\"robots\"]");
        if (nextRobots && robots) robots.setAttribute("content", nextRobots.getAttribute("content") || "");
        else if (nextRobots && doc.head) doc.head.appendChild(doc.importNode ? doc.importNode(nextRobots, true) : nextRobots.cloneNode(true));
        else if (!nextRobots && robots) robots.remove();
        if (typeof parsed.title === "string" && parsed.title !== "") doc.title = parsed.title;
    }

    // 语言切换链接在页头、不在目录区域里：AJAX 换了筛选后按取回的页面更新（2.3.3：筛选随语言切换带过去）
    var LANGUAGE_LINKS = "[data-yk-language-menu] a[hreflang],[data-yk-language-switcher] a[hreflang]";
    function syncLanguageLinks(doc, parsed) {
        if (!doc || !parsed) return;
        var targets = {};
        Array.from(parsed.querySelectorAll(LANGUAGE_LINKS)).forEach(function (a) {
            var lang = a.getAttribute("hreflang");
            if (lang && !(lang in targets)) targets[lang] = a.getAttribute("href");
        });
        Array.from(doc.querySelectorAll(LANGUAGE_LINKS)).forEach(function (a) {
            var href = targets[a.getAttribute("hreflang")];
            if (href) a.setAttribute("href", href);
        });
    }

    // ---- 筛选抽屉（2.3.3）：窄屏的侧栏面板、顶栏布局的面板。没有脚本时面板原位显示；有脚本时由这里的样式收起 ----
    // 按钮在标记里带 hidden（没有脚本时不出现）；Tailwind 的 [hidden] 是 display:none!important，样式盖不过，所以由脚本去掉 hidden、交给下面的样式控制
    var DRAWER_CSS = ""
        + ".yk-catalog-js [data-catalog-drawer-open],.yk-catalog-js [data-catalog-drawer-close]{display:none}"
        + ".yk-catalog-js [data-catalog-drawer-backdrop]{position:fixed;inset:0;background:rgba(17,24,39,.45);z-index:59}"
        + ".yk-catalog-js [data-catalog-drawer-backdrop][hidden]{display:none}"
        + ".yk-catalog-js [data-catalog-filter-panel][data-open]{position:fixed;top:0;bottom:0;inset-inline-start:0;width:min(24rem,90vw);"
        + "z-index:60;overflow-y:auto;border-radius:0;box-shadow:0 10px 40px rgba(0,0,0,.25)}"
        + ".yk-catalog-js [data-catalog-drawer-open][data-mode=drawer]{display:inline-flex}"
        + ".yk-catalog-js [data-catalog-filter-panel][data-mode=drawer]:not([data-open]){display:none}"
        + ".yk-catalog-js [data-catalog-filter-panel][data-mode=drawer] [data-catalog-drawer-close]{display:inline-flex}"
        + "@media (max-width:1023.98px){"
        + ".yk-catalog-js [data-catalog-drawer-open]{display:inline-flex}"
        + ".yk-catalog-js [data-catalog-filter-panel]:not([data-open]){display:none}"
        + ".yk-catalog-js [data-catalog-drawer-close]{display:inline-flex}}";

    function drawerPanel(doc) { return doc.querySelector("[data-catalog-filter-panel]"); }

    function setupDrawer(doc) {
        if (!doc || !doc.documentElement || doc.documentElement.hasAttribute("data-catalog-drawer-ready")) return null;
        doc.documentElement.setAttribute("data-catalog-drawer-ready", "");
        doc.documentElement.classList.add("yk-catalog-js");
        var style = doc.createElement("style");
        style.textContent = DRAWER_CSS;
        (doc.head || doc.documentElement).appendChild(style);
        var backdrop = doc.createElement("div");
        backdrop.hidden = true;
        backdrop.setAttribute("data-catalog-drawer-backdrop", "");
        doc.body.appendChild(backdrop);
        var opener = null;

        function buttons() { return Array.from(doc.querySelectorAll("[data-catalog-drawer-open]")); }
        function reveal() {
            Array.from(doc.querySelectorAll("[data-catalog-drawer-open][hidden],[data-catalog-drawer-close][hidden]")).forEach(function (b) { b.removeAttribute("hidden"); });
        }
        reveal();
        function isOpen() { var panel = drawerPanel(doc); return !!(panel && panel.hasAttribute("data-open")); }
        function open(trigger, options) {
            var panel = drawerPanel(doc);
            if (!panel) return;
            opener = trigger || opener;
            panel.setAttribute("data-open", "");
            panel.setAttribute("role", "dialog");
            panel.setAttribute("aria-modal", "true");
            backdrop.hidden = false;
            doc.body.style.overflow = "hidden";
            buttons().forEach(function (b) { b.setAttribute("aria-expanded", "true"); });
            panel.setAttribute("tabindex", "-1");
            // 打开时焦点进面板第一项；AJAX 换掉面板后焦点落在面板本身，读屏从面板开头读起
            var first = options && options.focus === false ? null : panel.querySelector("a[href],button:not([hidden]),input,select");
            (first || panel).focus({ preventScroll: true });
        }
        function close(restoreFocus) {
            var panel = drawerPanel(doc);
            if (panel) {
                panel.removeAttribute("data-open");
                panel.setAttribute("role", "region");
                panel.removeAttribute("aria-modal");
            }
            backdrop.hidden = true;
            doc.body.style.overflow = "";
            buttons().forEach(function (b) { b.setAttribute("aria-expanded", "false"); });
            if (restoreFocus !== false) {
                var target = opener && doc.contains(opener) ? opener : buttons()[0];
                if (target) target.focus({ preventScroll: true });
            }
        }
        doc.addEventListener("click", function (event) {
            var trigger = event.target.closest("[data-catalog-drawer-open]");
            if (trigger) { event.preventDefault(); open(trigger); return; }
            if (event.target.closest("[data-catalog-drawer-close]") || event.target === backdrop) { event.preventDefault(); close(); }
        });
        doc.addEventListener("keydown", function (event) {
            if (event.key === "Escape" && isOpen()) { event.preventDefault(); close(); }
        });
        // 宽屏侧栏模式下面板本来就在侧栏里：窗口拉宽时收起抽屉
        if (global.matchMedia) {
            var wide = global.matchMedia("(min-width: 1024px)");
            var onWide = function () {
                var panel = drawerPanel(doc);
                if (wide.matches && panel && panel.getAttribute("data-mode") !== "drawer" && isOpen()) close(false);
            };
            if (wide.addEventListener) wide.addEventListener("change", onWide);
        }
        return { open: open, close: close, isOpen: isOpen, reveal: reveal };
    }

    function boot(doc) {
        var drawer = doc && doc.querySelector("[data-catalog-filter-panel]") ? setupDrawer(doc) : null;
        if (!doc || !doc.querySelector("[data-product-catalog][data-catalog-ajax]")) return null;
        if (typeof global.fetch !== "function") return null;
        var loader = createLoader(global.fetch.bind(global));
        var debounce = 0;
        var announceTimer = 0;
        var lastUrl = global.location.href;
        var navigation = 0;

        function currentRoot() {
            return doc.querySelector("[data-product-catalog][data-catalog-ajax]");
        }

        function announce(live, message) {
            global.clearTimeout(announceTimer);
            live.textContent = "";
            announceTimer = global.setTimeout(function () { live.textContent = message; }, 0);
        }

        function setLoading(root, loading) {
            root.setAttribute("aria-busy", loading ? "true" : "false");
            root.style.opacity = loading ? "0.55" : "";
            var status = ensureStatus(root);
            if (loading) {
                status.error.hidden = true;
                announce(status.live, root.dataset.catalogLoading || "");
            }
        }

        async function navigate(url, options) {
            options = options || {};
            global.clearTimeout(debounce);
            debounce = 0;
            var root = currentRoot();
            if (!root) return false;
            var request = ++navigation;
            var active = doc.activeElement;
            var focusName = active && root.contains(active) && active.name ? active.name : "";
            var selection = focusName && typeof active.selectionStart === "number" ? active.selectionStart : null;
            setLoading(root, true);
            lastUrl = url;
            try {
                var loaded = await loader.load(url);
                if (!loaded || request !== navigation) return false;
                var finalUrl = new URL(loaded.url, global.location.href);
                if (finalUrl.origin !== global.location.origin) throw new Error("catalog-origin");
                var parsed = new DOMParser().parseFromString(loaded.html, "text/html");
                var next = parsed.querySelector("[data-product-catalog][data-catalog-ajax]");
                if (!next) throw new Error("catalog-fragment");
                var imported = doc.importNode ? doc.importNode(next, true) : next.cloneNode(true);
                var drawerWasOpen = !!(drawer && drawer.isOpen());
                root.replaceWith(imported);
                if (drawer) drawer.reveal();
                if (drawerWasOpen) {
                    if (drawerPanel(doc)) { drawer.open(null, { focus: false }); options.focus = false; }
                    else drawer.close(false);
                }
                syncHeadMetadata(doc, parsed);
                syncLanguageLinks(doc, parsed);
                var status = ensureStatus(imported);
                announce(status.live, imported.dataset.catalogUpdated || "");
                if (options.history === "replace") global.history.replaceState({ yikaiCatalog: true }, "", finalUrl.href);
                else if (options.history !== false) global.history.pushState({ yikaiCatalog: true }, "", finalUrl.href);
                if (focusName) {
                    var escapedName = global.CSS && typeof global.CSS.escape === "function"
                        ? global.CSS.escape(focusName) : focusName.replace(/[^a-zA-Z0-9_-]/g, "");
                    var input = imported.querySelector('[name="' + escapedName + '"]');
                    if (input) {
                        input.focus({ preventScroll: true });
                        if (selection !== null && typeof input.setSelectionRange === "function") input.setSelectionRange(selection, selection);
                    }
                } else if (options.focus !== false) {
                    imported.focus({ preventScroll: true });
                }
                return true;
            } catch (error) {
                if (request !== navigation || (error && error.name === "AbortError")) return false;
                var latest = currentRoot();
                if (latest) {
                    setLoading(latest, false);
                    var status = ensureStatus(latest);
                    status.error.hidden = false;
                    announce(status.live, latest.dataset.catalogError || "");
                }
                return false;
            } finally {
                if (request === navigation) {
                    var latest = currentRoot();
                    if (latest) setLoading(latest, false);
                }
            }
        }

        doc.addEventListener("click", function (event) {
            var root = currentRoot();
            if (!root) return;
            var retry = event.target.closest("[data-catalog-retry-button]");
            var statusHost = root.previousElementSibling;
            if (retry && statusHost && statusHost.hasAttribute("data-catalog-status") && statusHost.contains(retry)) {
                event.preventDefault(); navigate(lastUrl); return;
            }
            var toggle = event.target.closest(".category-toggle");
            if (event.yikaiCatalogToggleHandled) return;
            if (toggle && root.contains(toggle)) {
                event.preventDefault();
                var item = toggle.closest(".category-item");
                var children = item ? item.querySelector(".category-children") : null;
                if (children) {
                    var expanded = toggle.dataset.expanded === "true";
                    children.classList.toggle("hidden", expanded);
                    // 箭头跟着转：展开朝上、收起朝下（以前只开合不转，箭头一直朝上）
                    var icon = toggle.querySelector("svg");
                    if (icon) icon.classList.toggle("rotate-180", !expanded);
                    toggle.dataset.expanded = expanded ? "false" : "true";
                    toggle.setAttribute("aria-expanded", expanded ? "false" : "true");
                }
                return;
            }
            var link = event.target.closest("a[href]");
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
                || !controlledLink(link, root)) return;
            var url = new URL(link.href, global.location.href);
            if (url.origin !== global.location.origin) return;
            event.preventDefault();
            navigate(url.href);
        });

        doc.addEventListener("submit", function (event) {
            var root = currentRoot();
            var form = event.target;
            if (!root || !root.contains(form) || form.method.toLowerCase() !== "get") return;
            event.preventDefault();
            navigate(buildFormUrl(form.action, new FormData(form).entries()));
        });

        doc.addEventListener("input", function (event) {
            var root = currentRoot();
            var input = event.target;
            if (!root || !root.contains(input) || input.name !== "keyword" || input.form === null || event.isComposing) return;
            global.clearTimeout(debounce);
            loader.abort();
            navigation += 1;
            setLoading(root, false);
            debounce = global.setTimeout(function () {
                navigate(buildFormUrl(input.form.action, new FormData(input.form).entries()), { focus: false, history: "replace" });
            }, 350);
        });

        global.addEventListener("popstate", function () { navigate(global.location.href, { history: false }); });
        ensureStatus(currentRoot());
        return { navigate: navigate, loader: loader };
    }

    var api = {
        buildFormUrl: buildFormUrl, createLoader: createLoader, controlledLink: controlledLink,
        syncHeadMetadata: syncHeadMetadata, boot: boot, setupDrawer: setupDrawer, syncLanguageLinks: syncLanguageLinks,
    };
    global.YikaiProductCatalog = api;
    if (typeof module !== "undefined" && module.exports) module.exports = api;
    if (global.document) {
        if (global.document.readyState === "loading") global.document.addEventListener("DOMContentLoaded", function () { boot(global.document); }, { once: true });
        else boot(global.document);
    }
})(typeof window !== "undefined" ? window : globalThis);
