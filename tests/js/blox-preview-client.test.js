const assert = require("node:assert/strict");

global.window = global;
global.requestAnimationFrame = function (callback) { callback(); };

class FakeAbortController {
    constructor() {
        this.signal = { aborted: false };
    }

    abort() {
        this.signal.aborted = true;
    }
}

global.AbortController = FakeAbortController;
require("../../assets/js/yikay-preview-client.js");

function deferred() {
    let resolve;
    let reject;
    const promise = new Promise(function (onResolve, onReject) {
        resolve = onResolve;
        reject = onReject;
    });
    return { promise, resolve, reject };
}

function response(html, status = 200) {
    return {
        ok: status >= 200 && status < 300,
        status,
        text: function () { return Promise.resolve(html); },
    };
}

function fakeFrame() {
    const listeners = new Set();
    const style = { scrollBehavior: "smooth" };
    return {
        srcdoc: "",
        contentDocument: { documentElement: { style } },
        contentWindow: {
            scrollX: 0,
            scrollY: 0,
            scrollTo: function (left, top) {
                assert.equal(style.scrollBehavior, "auto", "preview restoration must not animate");
                this.scrollX = left;
                this.scrollY = top;
            },
        },
        addEventListener: function (type, listener) {
            if (type === "load") listeners.add(listener);
        },
        removeEventListener: function (type, listener) {
            if (type === "load") listeners.delete(listener);
        },
        fireLoad: function () {
            Array.from(listeners).forEach(function (listener) { listener(); });
        },
    };
}

async function run() {
    const signatureClient = new window.BloxPreviewClient({});
    const shell = { outerHTML: '<header>Theme header</header>', hasAttribute: () => false };
    const section = { outerHTML: '<section>Content</section>', hasAttribute: (key) => key === 'data-yk-sec' };
    const rail = { outerHTML: '<div class="yk-insert-rail">Add section</div>', hasAttribute: () => false, classList: { contains: (name) => name === 'yk-insert-rail' } };
    const sourceDoc = { head: { children: [] }, body: { children: [shell, section] } };
    const liveDoc = { head: { children: [] }, body: { children: [shell, rail, section, rail] } };
    assert.equal(signatureClient.documentSignature(liveDoc), signatureClient.documentSignature(sourceDoc), 'outside insertion controls must not invalidate section patching');
    const pending = [];
    const loading = [];
    const errors = [];
    const frame = fakeFrame();
    const host = { scrollLeft: 0, scrollTop: 0 };
    let loaded = 0;

    const client = new global.BloxPreviewClient({
        endpoint: "/preview",
        csrf: "token",
        getFrame: function () { return frame; },
        getHost: function () { return host; },
        getDocument: function () { return [{ id: "section" }]; },
        getParams: function () { return { header_state: "overlay" }; },
        setLoading: function (value) { loading.push(value); },
        onLoaded: function () { loaded++; },
        onError: function (error) { errors.push(error); },
        fetch: function (url, request) {
            const item = deferred();
            item.url = url;
            item.request = request;
            pending.push(item);
            return item.promise;
        },
    });

    const first = client.refresh();
    const firstSignal = pending[0].request.signal;
    const second = client.refresh();

    assert.equal(firstSignal.aborted, true, "a newer refresh must abort the previous request");
    assert.equal(pending[1].url, "/preview");
    assert.equal(pending[1].request.body.get("action"), "preview");
    assert.equal(pending[1].request.body.get("blox"), "1");
    assert.equal(pending[1].request.body.get("_token"), "token");
    assert.equal(pending[1].request.body.get("blocks_data"), '[{"id":"section"}]');
    assert.equal(pending[1].request.body.get("header_state"), "overlay");
    // 2.1.3：multipart 发送（urlencoded 会把 JSON 百分号编码成 3–4 倍大）
    assert.ok(pending[1].request.body instanceof FormData, "preview body must be multipart FormData");

    // 调用方给了现成的 JSON 字符串：原样发出，不再序列化一遍
    const jsonRequests = [];
    const jsonClient = new global.BloxPreviewClient({
        endpoint: "/preview",
        csrf: "token",
        getFrame: function () { return fakeFrame(); },
        getHost: function () { return { scrollLeft: 0, scrollTop: 0 }; },
        getDocument: function () { throw new Error("getDocument must not run when getDocumentJson is given"); },
        getDocumentJson: function () { return '{"schema":1,"settings":{},"sections":[{"id":"中文"}]}'; },
        fetch: function (url, request) { jsonRequests.push(request); return new Promise(function () {}); },
    });
    jsonClient.refresh();
    assert.equal(jsonRequests[0].body.get("blocks_data"), '{"schema":1,"settings":{},"sections":[{"id":"中文"}]}');

    host.scrollLeft = 12;
    host.scrollTop = 34;
    frame.contentWindow.scrollX = 56;
    frame.contentWindow.scrollY = 78;
    pending[1].resolve(response("second"));
    assert.equal(await second, true);
    assert.equal(frame.srcdoc, "second");

    host.scrollLeft = 0;
    host.scrollTop = 0;
    frame.contentWindow.scrollX = 0;
    frame.contentWindow.scrollY = 0;
    frame.fireLoad();
    assert.equal(frame.contentDocument.documentElement.style.scrollBehavior, "smooth", "restore the original scroll style");
    assert.deepEqual([host.scrollLeft, host.scrollTop], [12, 34]);
    assert.deepEqual([frame.contentWindow.scrollX, frame.contentWindow.scrollY], [56, 78]);
    assert.equal(loaded, 1);

    pending[0].resolve(response("stale"));
    assert.equal(await first, false);
    assert.equal(frame.srcdoc, "second", "a stale response must not replace the current preview");
    assert.equal(errors.length, 0);
    assert.equal(loading.at(-1), false);

    const patchPending = deferred();
    const patchFrame = fakeFrame();
    patchFrame.srcdoc = "existing-preview";
    patchFrame.contentDocument = { ready: true };
    let patchCalls = 0;
    let patchLoaded = 0;
    const patchClient = new global.BloxPreviewClient({
        endpoint: "/preview",
        csrf: "token",
        getFrame: function () { return patchFrame; },
        getHost: function () { return host; },
        getDocument: function () { return [{ id: "patched" }]; },
        onLoaded: function () { patchLoaded++; },
        fetch: function () { return patchPending.promise; },
    });
    patchClient.patchFrame = function (target, html) {
        patchCalls++;
        assert.equal(target, patchFrame);
        assert.equal(html, "patched-preview");
        return true;
    };
    const patched = patchClient.refresh();
    patchPending.resolve(response("patched-preview"));
    assert.equal(await patched, true);
    assert.equal(patchCalls, 1);
    assert.equal(patchLoaded, 1);
    assert.equal(patchFrame.srcdoc, "existing-preview", "a section patch must not reload the iframe document");

    {
        const model = { sections: [{ columns: [{ elements: [{ id: 'e1', type: 'heading', data: { text: 'Old' } }] }] }] };
        const requests = [];
        let language = 'zh-CN';
        const scoped = new global.BloxPreviewClient({
            endpoint: '/preview', csrf: 'token', getFrame: () => patchFrame, getHost: () => host,
            getDocument: () => model, getParams: () => ({ language }),
            fetch: (url, request) => { requests.push(request.body); return Promise.resolve(response('full-preview')); },
        });
        scoped.patchFrame = () => true;
        await scoped.refresh();
        model.sections[0].columns[0].elements[0].data.text = 'New';
        assert.equal(scoped.lastDocument.sections[0].columns[0].elements[0].data.text, 'Old', 'source snapshot must not share live editor objects');
        await scoped.refresh();
        assert.equal(requests[1].get('preview_element'), 'e1');
        language = 'en';
        model.sections[0].columns[0].elements[0].data.text = 'English';
        await scoped.refresh();
        assert.equal(requests[2].get('preview_scope'), null, 'changed context requires authoritative full rendering');
        model.sections[0].columns[0].elements[0].data.background_type = 'video';
        await scoped.refresh();
        assert.equal(requests[3].get('preview_scope'), null, 'new resource requirements must not use a static fragment');
    }

    const scheduledRequests = [];
    const scheduledClient = new global.BloxPreviewClient({
        endpoint: "/preview",
        csrf: "token",
        delay: 1,
        quickDelay: 1,
        getFrame: function () { return frame; },
        getHost: function () { return host; },
        getDocument: function () { return []; },
        fetch: function () {
            const item = deferred();
            scheduledRequests.push(item);
            return item.promise;
        },
    });
    scheduledClient.schedule();
    scheduledClient.schedule();
    await new Promise(function (resolve) { setTimeout(resolve, 10); });
    assert.equal(scheduledRequests.length, 1, "schedule must debounce rapid changes");
    scheduledRequests[0].resolve(response("scheduled"));
    scheduledClient.schedule();
    const immediate = scheduledClient.refresh();
    await new Promise(function (resolve) { setTimeout(resolve, 10); });
    assert.equal(scheduledRequests.length, 2, 'immediate refresh consumes the pending scheduled refresh');
    scheduledRequests[1].resolve(response('immediate'));
    await immediate;

    // 2.1.1：同一时间只发一个请求；在途时的改动积下来，结束后发最新的一份，不中途取消；
    // 刚整页重建过才用长延迟；还积着改动时不发 settled。
    {
        const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
        const coalRequests = [];
        let version = 0;
        const coalFrame = fakeFrame();
        const coalClient = new global.BloxPreviewClient({
            endpoint: "/preview",
            csrf: "token",
            delay: 200, // well above Windows timer granularity (~16 ms per wait), so the checks below do not race the clock
            quickDelay: 1,
            getFrame: function () { return coalFrame; },
            getHost: function () { return { scrollLeft: 0, scrollTop: 0 }; },
            getDocument: function () { return [{ id: "v" + version }]; },
            fetch: function (url, request) {
                const item = deferred();
                item.request = request;
                coalRequests.push(item);
                return item.promise;
            },
        });
        const settledEvents = [];
        const previousDispatch = global.dispatchEvent;
        global.dispatchEvent = function (event) { settledEvents.push(event.type); return true; };
        try {
            coalClient.schedule();
            await wait(8);
            assert.equal(coalRequests.length, 1, "an edit goes out after the short delay");
            const firstSignal = coalRequests[0].request.signal;
            version = 1;
            coalClient.schedule();
            version = 2;
            coalClient.schedule();
            await wait(8);
            assert.equal(coalRequests.length, 1, "edits while a request is in flight wait for it");
            assert.equal(firstSignal.aborted, false, "the in-flight request is not cancelled");
            assert.equal(coalClient.pending, true);

            coalRequests[0].resolve(response("<p>v0</p>"));
            await wait(1);
            coalFrame.fireLoad();
            assert.deepEqual(settledEvents, [], "not settled while newer edits are queued");
            await wait(10);
            assert.equal(coalRequests.length, 1, "right after a full reload the long delay applies");
            await wait(300);
            assert.equal(coalRequests.length, 2, "the queued edits go out in one request");
            assert.equal(coalRequests[1].request.body.get("blocks_data"), '[{"id":"v2"}]', "carrying the latest document");

            coalRequests[1].resolve(response("<p>v2</p>"));
            await wait(1);
            coalFrame.fireLoad();
            assert.deepEqual(settledEvents, ["blox:preview-settled"]);
            assert.equal(coalClient.pending, false);
        } finally {
            global.dispatchEvent = previousDispatch;
        }
    }

    // 2.1.1 候选 CI 测出：重建中途被 cancel()，「重建结束」不会再来；之后的改动不能卡住不发。
    {
        const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
        const stuckRequests = [];
        const stuckFrame = fakeFrame();
        const stuckClient = new global.BloxPreviewClient({
            endpoint: "/preview",
            csrf: "token",
            delay: 5,
            quickDelay: 1,
            getFrame: function () { return stuckFrame; },
            getHost: function () { return { scrollLeft: 0, scrollTop: 0 }; },
            getDocument: function () { return [{ id: "s" + stuckRequests.length }]; },
            fetch: function () {
                const item = deferred();
                stuckRequests.push(item);
                return item.promise;
            },
        });
        stuckClient.schedule();
        await wait(5);
        stuckRequests[0].resolve(response("<p>reload</p>"));
        await wait(1);
        assert.equal(stuckClient.rebuilding, true, "a full reload is in progress");
        stuckClient.cancel();   // 重建的 load 监听被移除，rebuilding 不会再被清掉
        stuckClient.schedule();
        await wait(20);
        assert.equal(stuckRequests.length, 2, "an edit after a cancelled rebuild is still sent");
    }

    const errorClient = new global.BloxPreviewClient({
        endpoint: "/preview",
        csrf: "token",
        getFrame: function () { return frame; },
        getHost: function () { return host; },
        getDocument: function () { return []; },
        onError: function (error) { errors.push(error); },
        fetch: function () { return Promise.resolve(response("failed", 500)); },
    });
    assert.equal(await errorClient.refresh(), false);
    assert.equal(errors.length, 1);

    const cancelPending = deferred();
    const cancelLoading = [];
    const cancelClient = new global.BloxPreviewClient({
        endpoint: "/preview",
        csrf: "token",
        getFrame: function () { return frame; },
        getHost: function () { return host; },
        getDocument: function () { return []; },
        setLoading: function (value) { cancelLoading.push(value); },
        fetch: function () { return cancelPending.promise; },
    });
    const cancelled = cancelClient.refresh();
    const cancelSignal = cancelClient.controller.signal;
    cancelClient.cancel();
    assert.equal(cancelSignal.aborted, true);
    assert.equal(cancelLoading.at(-1), false);
    cancelPending.resolve(response("cancelled"));
    assert.equal(await cancelled, false);

    // 文档有区块、响应的内容区却是空的（CI 42187217171）：不换上画布，同一份文档重发一次；
    // 重发仍为空才接受（如引用的块库区块已删除）。
    {
        const emptyFrame = fakeFrame();
        const emptyBodies = [];
        const emptyDiagnostics = [];
        const emptyPage = '<!doctype html><body><header>H</header><main><div class="yk-canvas-region" data-yk-region="content" data-yk-preview-label="Page"></div></main></body>';
        const fullPage = '<!doctype html><body><main><div data-yk-region="content"><section data-yk-sec="0"></section></div></main></body>';
        const replies = [emptyPage, fullPage, emptyPage, emptyPage];
        const emptyClient = new global.BloxPreviewClient({
            endpoint: "/preview",
            csrf: "token",
            delay: 0,
            quickDelay: 0,
            getFrame: function () { return emptyFrame; },
            getHost: function () { return host; },
            getDocument: function () { return { schema: 1, settings: {}, sections: [{ id: "s1" }] }; },
            onDiagnostic: function (item) { emptyDiagnostics.push(item.reason); },
            fetch: function (url, request) { emptyBodies.push(request.body); return Promise.resolve(response(replies.shift())); },
        });
        assert.equal(await emptyClient.refresh(), false, "a contentless render of a non-empty document is not applied");
        assert.equal(emptyFrame.srcdoc, "", "the canvas keeps its previous content");
        assert.deepEqual(emptyDiagnostics, ["empty-render"]);
        await new Promise(function (resolve) { setTimeout(resolve, 5); });
        assert.equal(emptyBodies.length, 2, "the same document is requested once more");
        assert.equal(emptyFrame.srcdoc, fullPage);

        emptyFrame.srcdoc = "";
        emptyFrame.fireLoad();
        assert.equal(await emptyClient.refresh(), false);
        await new Promise(function (resolve) { setTimeout(resolve, 5); });
        assert.equal(emptyBodies.length, 4);
        assert.equal(emptyFrame.srcdoc, emptyPage, "a second empty render of the same document is accepted");
    }

    // ── 滚动恢复产品级修复（r16-r17 终审裁决落地）────────────────────────
    // 场景 A：srcdoc 重建把宿主夹到 0 的窗口内，另一轮响应采样必须用
    // 最后稳定值兜底，settled 后滚动不得被恢复为 0。
    {
        const scrollPending = [];
        const scrollFrame = fakeFrame();
        const scrollHost = { scrollLeft: 0, scrollTop: 0 };
        const scrollClient = new global.BloxPreviewClient({
            endpoint: "/preview",
            csrf: "token",
            getFrame: function () { return scrollFrame; },
            getHost: function () { return scrollHost; },
            getDocument: function () { return []; },
            fetch: function () {
                const item = deferred();
                scrollPending.push(item);
                return item.promise;
            },
        });

        const roundOne = scrollClient.refresh();
        scrollHost.scrollTop = 340;
        scrollPending[0].resolve(response("round-one"));
        assert.equal(await roundOne, true);
        // srcdoc 已替换、load 未触发：浏览器此刻把宿主夹到 0
        scrollHost.scrollTop = 0;

        const roundTwo = scrollClient.refresh();
        scrollPending[1].resolve(response("round-two"));
        assert.equal(await roundTwo, true);
        assert.equal(scrollFrame.srcdoc, "round-two");
        scrollFrame.fireLoad();
        assert.equal(scrollHost.scrollTop, 340,
            "a response sampled inside the rebuild window must not restore scroll to the clamped 0");
    }

    // 场景 B：请求在途时用户继续向下滚动，恢复取 max(捕获, 当前)，
    // 不得把用户拉回捕获位置上方。
    {
        const userPending = [];
        const userFrame = fakeFrame();
        const userHost = { scrollLeft: 0, scrollTop: 120 };
        const userClient = new global.BloxPreviewClient({
            endpoint: "/preview",
            csrf: "token",
            getFrame: function () { return userFrame; },
            getHost: function () { return userHost; },
            getDocument: function () { return []; },
            fetch: function () {
                const item = deferred();
                userPending.push(item);
                return item.promise;
            },
        });
        const round = userClient.refresh();
        userPending[0].resolve(response("user-round"));
        assert.equal(await round, true);
        userHost.scrollTop = 500; // 用户在 load 前继续下滚
        userFrame.fireLoad();
        assert.equal(userHost.scrollTop, 500,
            "restore must keep the user's newer (larger) scroll position");
    }

    // 2.3.3 回归：服务端拒绝预览时回 {code,msg} 错误信封（HTTP 200）。不能写进画布显示成原始 JSON，
    // 要把原因交给 onError；页面 HTML 与元素片段协议不受影响。
    {
        const rejectFrame = fakeFrame();
        rejectFrame.srcdoc = "previous";
        const rejectErrors = [];
        const rejectClient = new global.BloxPreviewClient({
            endpoint: "/preview",
            csrf: "token",
            getFrame: function () { return rejectFrame; },
            getHost: function () { return { scrollLeft: 0, scrollTop: 0 }; },
            getDocument: function () { return []; },
            onError: function (error) { rejectErrors.push(error); },
            fetch: function () {
                return Promise.resolve(response('{"code":1,"msg":"Existing professional settings are protected.","data":null}'));
            },
        });
        assert.equal(await rejectClient.refresh(), false);
        assert.equal(rejectFrame.srcdoc, "previous", "an error envelope must never be written into the canvas");
        assert.equal(rejectErrors.length, 1);
        assert.equal(rejectErrors[0].serverMessage, "Existing professional settings are protected.");

        const parse = global.BloxPreviewClient.errorMessage;
        assert.equal(parse('{"code":1,"msg":"Denied","data":null}'), "Denied");
        assert.equal(parse('{"code":409,"msg":"Conflict"}'), "Conflict");
        assert.equal(parse('{"code":0,"msg":"ok","data":{}}'), null, "success envelopes are not errors");
        assert.equal(parse('{"protocol":"blox-element-v1","element_id":"e1","html":"<p></p>","code":1,"msg":"x"}'), null);
        assert.equal(parse("<!doctype html><p>{}</p>"), null);
        assert.equal(parse("{not json"), null);
    }

    // 2.3.4：预览失败的各种状态都要带 kind 交给 onError，不写画布、不卡在加载中，并说明画布上
    // 是否还留着上一次成功的预览（hasPreview）；之后重试成功照常渲染。
    {
        function failureClient(reply, options = {}) {
            const failFrame = fakeFrame();
            if (options.previous) failFrame.srcdoc = options.previous;
            const failLoading = [];
            const failErrors = [];
            const requests = [];
            let loadedCount = 0;
            let currentReply = reply;
            const failClient = new global.BloxPreviewClient({
                endpoint: "/admin/blox_page_api.php?id=7",
                csrf: "token",
                getFrame: function () { return failFrame; },
                getHost: function () { return { scrollLeft: 0, scrollTop: 0 }; },
                getDocument: function () { return [{ id: "s1" }]; },
                getDocumentJson: options.getDocumentJson,
                setLoading: function (value) { failLoading.push(value); },
                onLoaded: function () { loadedCount++; },
                onError: function (error) { failErrors.push(error); },
                fetch: function (url, request) {
                    requests.push(request);
                    return typeof currentReply === "function" ? currentReply() : Promise.resolve(currentReply);
                },
            });
            return {
                client: failClient, frame: failFrame, loading: failLoading, errors: failErrors, requests,
                loaded: function () { return loadedCount; },
                reply: function (next) { currentReply = next; },
            };
        }

        // 首次预览就被服务端拒绝：画布空白，hasPreview=false → 编辑器显示错误面板
        const firstRejected = failureClient(response('{"code":1,"msg":"Existing professional settings are protected.","data":null}'));
        assert.equal(await firstRejected.client.refresh(), false);
        assert.equal(firstRejected.frame.srcdoc, "", "a rejected first preview leaves nothing in the canvas");
        assert.equal(firstRejected.errors[0].kind, "rejected");
        assert.equal(firstRejected.errors[0].hasPreview, false, "no earlier preview: the editor must show the error panel");
        assert.equal(firstRejected.errors[0].serverMessage, "Existing professional settings are protected.");
        assert.deepEqual(firstRejected.loading, [true, false], "loading ends after a rejection");
        assert.equal(firstRejected.requests[0].headers["X-Requested-With"], "XMLHttpRequest",
            "session expiry must come back as 401 JSON instead of a followed login redirect");

        // 重试成功：画布渲染、onLoaded 让编辑器清掉错误
        firstRejected.reply(response("<!doctype html><body>fixed</body>"));
        assert.equal(await firstRejected.client.refresh(), true);
        assert.equal(firstRejected.frame.srcdoc, "<!doctype html><body>fixed</body>");
        firstRejected.frame.fireLoad();
        assert.equal(firstRejected.loaded(), 1, "retry after an error renders and reports loaded");
        // 之后再失败：上一次成功的预览留在画布上，hasPreview=true
        firstRejected.reply(response('{"code":1,"msg":"Denied again"}'));
        assert.equal(await firstRejected.client.refresh(), false);
        assert.equal(firstRejected.frame.srcdoc, "<!doctype html><body>fixed</body>", "the last good preview is kept");
        assert.equal(firstRejected.errors[1].hasPreview, true);

        // 非 2xx 的 JSON：保住服务端原因与状态码
        const forbidden = failureClient(response('{"code":403,"msg":"Permission denied","data":null}', 403), { previous: "old page" });
        assert.equal(await forbidden.client.refresh(), false);
        assert.equal(forbidden.errors[0].kind, "rejected");
        assert.equal(forbidden.errors[0].status, 403);
        assert.equal(forbidden.errors[0].serverMessage, "Permission denied", "a non-2xx JSON error keeps its message");
        assert.equal(forbidden.errors[0].hasPreview, true);
        assert.equal(forbidden.frame.srcdoc, "old page");

        // 非 2xx 且不是 JSON：http + 状态码
        const serverError = failureClient(response("<h1>Internal Server Error</h1>", 500));
        assert.equal(await serverError.client.refresh(), false);
        assert.equal(serverError.errors[0].kind, "http");
        assert.equal(serverError.errors[0].status, 500);
        assert.equal(serverError.errors[0].serverMessage, undefined);
        assert.equal(serverError.frame.srcdoc, "");

        // 会话过期：401 JSON，或者（请求头被中间层丢掉时）被跟随到登录页的 200
        const expired = failureClient(response('{"code":401,"msg":"Please sign in first","data":null}', 401));
        assert.equal(await expired.client.refresh(), false);
        assert.equal(expired.errors[0].kind, "session");
        const redirected = response("<!doctype html><form id=login></form>");
        redirected.redirected = true;
        redirected.url = "http://127.0.0.1/admin/login.php";
        const loginPage = failureClient(redirected, { previous: "old page" });
        assert.equal(await loginPage.client.refresh(), false);
        assert.equal(loginPage.errors[0].kind, "session");
        assert.equal(loginPage.frame.srcdoc, "old page", "the login page must never be written into the canvas");
        const otherRedirect = response("<!doctype html><body>page</body>");
        otherRedirect.redirected = true;
        otherRedirect.url = "http://127.0.0.1/admin/blox_page_api.php?id=7";
        const sameEndpoint = failureClient(otherRedirect);
        assert.equal(await sameEndpoint.client.refresh(), true, "other redirects are not treated as session expiry");

        // 空的 HTTP 200 不算成功
        for (const empty of ["", "   \n"]) {
            const blank = failureClient(response(empty));
            assert.equal(await blank.client.refresh(), false);
            assert.equal(blank.errors[0].kind, "empty", "an empty HTTP 200 is an error, not a blank page");
            assert.equal(blank.frame.srcdoc, "");
            assert.equal(blank.loaded(), 0);
        }

        // 网络错误；同步抛错的 fetch 也不能从 refresh() 逃出去
        const offline = failureClient(function () { return Promise.reject(new TypeError("Failed to fetch")); });
        assert.equal(await offline.client.refresh(), false);
        assert.equal(offline.errors[0].kind, "network");
        assert.deepEqual(offline.loading, [true, false]);
        const throwing = failureClient(function () { throw new TypeError("bad request init"); });
        assert.equal(await throwing.client.refresh(), false);
        assert.equal(throwing.errors[0].kind, "network");
        // 主动中止不报错
        const aborted = failureClient(function () { const e = new Error("aborted"); e.name = "AbortError"; return Promise.reject(e); });
        assert.equal(await aborted.client.refresh(), false);
        assert.equal(aborted.errors.length, 0, "an aborted request is not an error");

        // 文档序列化失败：不发请求、不进入加载中，报 serialize
        const unserializable = failureClient(response("<!doctype html><body>never</body>"), {
            getDocumentJson: function () { throw new TypeError("Converting circular structure to JSON"); },
        });
        assert.equal(await unserializable.client.refresh(), false);
        assert.equal(unserializable.requests.length, 0, "nothing is sent when the document cannot be serialized");
        assert.deepEqual(unserializable.loading, [], "loading never starts, so it cannot get stuck");
        assert.equal(unserializable.errors[0].kind, "serialize");
        assert.equal(unserializable.errors[0].hasPreview, false);
        assert.equal(unserializable.client.controller, null);
        const badJson = failureClient(response("<!doctype html><body>never</body>"), { getDocumentJson: function () { return "{broken"; } });
        assert.equal(await badJson.client.refresh(), false);
        assert.equal(badJson.errors[0].kind, "serialize");
        assert.equal(badJson.requests.length, 0);

        // 合法的空页面（文档没有区块，服务端回完整 HTML）照常渲染
        const emptyDocFrame = fakeFrame();
        const emptyDoc = new global.BloxPreviewClient({
            endpoint: "/preview",
            csrf: "token",
            getFrame: function () { return emptyDocFrame; },
            getHost: function () { return { scrollLeft: 0, scrollTop: 0 }; },
            getDocument: function () { return { schema: 1, sections: [] }; },
            onError: function (error) { assert.fail("a valid empty page must not be an error: " + error.message); },
            fetch: function () { return Promise.resolve(response('<!doctype html><body><div data-yk-region="content"></div><div class="yk-empty-doc">Empty</div></body>')); },
        });
        assert.equal(await emptyDoc.refresh(), true);
        assert.match(emptyDocFrame.srcdoc, /yk-empty-doc/);
    }

    {
        // 画布内联编辑期间（hold）不换画布：排队的、在途的都只记成待更新；release 后按最新文档取一次
        const heldFrame = fakeFrame();
        const heldRequests = [];
        let documentText = "before";
        const held = new global.BloxPreviewClient({
            endpoint: "/preview",
            csrf: "token",
            quickDelay: 0,
            getFrame: function () { return heldFrame; },
            getHost: function () { return { scrollLeft: 0, scrollTop: 0 }; },
            getDocument: function () { return { schema: 1, sections: [{ text: documentText }] }; },
            fetch: function (url, request) {
                const item = deferred();
                item.request = request;
                heldRequests.push(item);
                return item.promise;
            },
        });
        const inFlight = held.refresh();
        held.hold();
        documentText = "after";
        held.schedule();
        assert.equal(held.timer, null, "a held canvas queues no redraw");
        assert.equal(await held.refresh(), false, "a direct refresh waits while held");
        assert.equal(heldRequests.length, 1);
        heldRequests[0].resolve(response("<!doctype html><body>stale</body>"));
        assert.equal(await inFlight, false, "a response that lands during inline editing is not applied");
        assert.equal(heldFrame.srcdoc, "", "the frame under the inline edit is untouched");
        assert.equal(held.pending, true);

        held.release();
        await new Promise(function (resolve) { setTimeout(resolve, 5); });
        assert.equal(heldRequests.length, 2, "release sends one refresh with the latest document");
        assert.match(heldRequests[1].request.body.get("blocks_data"), /after/);
        held.release();
        await new Promise(function (resolve) { setTimeout(resolve, 5); });
        assert.equal(heldRequests.length, 2, "a second release is a no-op");

        // hold 时已有排好的计时器：取消它并记成待更新
        const timed = new global.BloxPreviewClient({
            endpoint: "/preview", csrf: "token", quickDelay: 1000,
            getFrame: function () { return fakeFrame(); },
            getHost: function () { return { scrollLeft: 0, scrollTop: 0 }; },
            getDocument: function () { return {}; },
            fetch: function () { assert.fail("a held canvas must not fetch"); },
        });
        timed.schedule();
        assert.notEqual(timed.timer, null);
        timed.hold();
        assert.equal(timed.timer, null);
        assert.equal(timed.pending, true);
        timed.held = false;
        timed.pending = false;
    }

    console.log("BloxPreviewClient tests OK");
}

run().catch(function (error) {
    console.error(error);
    process.exitCode = 1;
});
