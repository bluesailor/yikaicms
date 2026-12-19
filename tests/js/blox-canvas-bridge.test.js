const assert = require("node:assert/strict");
const test = require("node:test");

const listeners = Object.create(null);
global.window = global;
global.addEventListener = function (type, listener) {
    listeners[type] = listeners[type] || new Set();
    listeners[type].add(listener);
};
global.removeEventListener = function (type, listener) {
    if (listeners[type]) listeners[type].delete(listener);
};

require("../../assets/js/yikay-canvas-bridge.js");

function fixture(overrides = {}) {
    const sent = [];
    const frameWindow = {
        postMessage: function (message, target) { sent.push({ message, target }); },
    };
    const frame = { contentWindow: frameWindow };
    const calls = [];
    const bridge = new global.BloxCanvasBridge(Object.assign({
        getFrame: function () { return frame; },
        onPickSection: function (target) { calls.push(["section", target]); },
        onPickColumn: function (si, ci) { calls.push(["column", si, ci]); },
        onPickElement: function (target) { calls.push(["element", target]); },
        onDrop: function (payload) { calls.push(["drop", payload.dropId]); },
        onTemplateDrop: function (payload) { calls.push(["template-drop", payload.key, payload.index, payload.dropId]); },
        onColumnRatio: function (payload) { calls.push(["ratio", payload]); },
        onGapDrag: function (payload) { calls.push(["gap", payload]); },
        onContext: function (payload) { calls.push(["context", payload]); },
        onInlineEdit: function (payload) { calls.push(["inline", payload.value]); },
    }, overrides));
    return { bridge, frame, frameWindow, calls, sent };
}

test('table canvas actions require the current frame, stable identity and bounded coordinates', () => {
    const calls = [];
    const current = fixture({onTableAction: data => calls.push(data)});
    const data = {id:'table-1',path:'0.0.0',row:0,column:9,action:'expand'};
    assert.equal(current.bridge.handleMessage({source:{},data:{ykTableAction:data}}), false);
    assert.equal(current.bridge.handleMessage({source:current.frameWindow,data:{ykTableAction:data}}), true);
    for (const invalid of [{...data,action:'publish'}, {...data,column:12}, {...data,id:''}, {...data,row:-1}]) {
        assert.equal(current.bridge.handleMessage({source:current.frameWindow,data:{ykTableAction:invalid}}), false);
    }
    assert.deepEqual(calls, [data]);
    const cell = {kind:'tableCell',id:'table-1',path:'0.0.0',row:1,column:0,base:'old',value:'new'};
    assert.equal(current.bridge.handleMessage({source:current.frameWindow,data:{ykInlineEdit:cell}}), true);
    assert.equal(current.bridge.handleMessage({source:current.frameWindow,data:{ykInlineEdit:{...cell,value:'x'.repeat(4001)}}}), false);
});

test("只接受当前画布 iframe 的消息", function () {
    const current = fixture();
    assert.equal(current.bridge.handleMessage({ source: {}, data: { ykPick: 2 } }), false);
    assert.deepEqual(current.calls, []);

    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykPick: 2 } }), true);
    assert.deepEqual(current.calls, [["section", { id: "", si: 2 }]]);
});

test("稳定区块 ID 与索引一起通过画布边界", function () {
    const current = fixture();
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykPickSection: { id: "s_process_2026", si: 4, ignored: true },
    } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykPickSection: { id: "", si: 4 },
    } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykPickSection: { id: "bad\u0000id", si: 4 },
    } }), false);
    assert.deepEqual(current.calls, [["section", { id: "s_process_2026", si: 4 }]]);
});

test("稳定元素 ID 与临时路径一起通过画布边界", function () {
    const current = fixture();
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykPickElement: { id: "e_logo_2026", path: "1.0.2", ignored: true },
    } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykPickElement: { id: "", path: "1.0.2" },
    } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykPickElement: { id: "bad\u0000id", path: "1.0.2" },
    } }), false);
    assert.deepEqual(current.calls, [["element", { id: "e_logo_2026", path: "1.0.2" }]]);
});

test("路径和索引在进入编辑器前完成校验", function () {
    const current = fixture();
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykPickEl: "0.1" } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykPickCol: "0.bad" } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykPick: -1 } }), false);

    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykPickEl: "0.1.2.3" } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykPickCol: "4.5" } }), true);
    assert.deepEqual(current.calls, [["element", { id: "", path: "0.1.2.3" }], ["column", 4, 5]]);
});

test("0b 深路径：嵌套容器内元素可选中，段数超过服务端深度上限即拒", function () {
    const current = fixture();
    // 3+7 段 = 服务端 MAX_ELEMENT_DEPTH(8) 对应的最深路径
    const deepest = "0.1.2.0.1.0.2.1.0.3";
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykPickEl: deepest } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykPickEl: deepest + ".0" } }), false);
    assert.deepEqual(current.calls, [["element", { id: "", path: deepest }]]);
});

test("0b 子级右键上下文可携带深路径，非法路径被剥除", function () {
    const current = fixture();
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykContext: { kind: "child", target: { si: 0, ci: 1, ei: 2, cei: 0, path: "0.1.2.0.3" }, x: 10, y: 20 },
    } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykContext: { kind: "child", target: { si: 0, ci: 1, ei: 2, cei: 0, path: "bad.path" }, x: 10, y: 20 },
    } }), true);
    assert.deepEqual(current.calls, [
        ["context", { kind: "child", target: { si: 0, ci: 1, ei: 2, cei: 0, path: "0.1.2.0.3" }, x: 10, y: 20 }],
        ["context", { kind: "child", target: { si: 0, ci: 1, ei: 2, cei: 0 }, x: 10, y: 20 }],
    ]);
});

test("列宽和右键载荷先标准化再回调", function () {
    const current = fixture();
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykColumnRatio: { kind: "home", path: "0.0.0", index: 9 },
    } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykContext: { kind: "element", target: { si: 1, ci: 0, ei: 2 }, x: "12", y: 30 },
    } }), false);

    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykColumnRatio: { kind: "section", si: 2, spans: [5, 7], ignored: true },
    } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykContext: { kind: "element", target: { si: 1, ci: 0, ei: 2, ignored: true }, x: 12, y: 30 },
    } }), true);
    assert.deepEqual(current.calls, [
        ["ratio", { kind: "section", si: 2, spans: [5, 7] }],
        ["context", { kind: "element", target: { si: 1, ci: 0, ei: 2 }, x: 12, y: 30 }],
    ]);
});
test("拖放只接受 v1 且按 dropId 去重", function () {
    const current = fixture();
    const payload = {
        version: 1,
        source: "palette",
        dropId: "drop-1",
        sec: 1,
        col: 0,
        type: "heading",
        target: { kind: "column", sec: 1, col: 0, position: "end" },
    };
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykDrop: Object.assign({}, payload, { version: 2 }) } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykDrop: Object.assign({}, payload, { target: { kind: "element", path: "bad", position: "after" } }) } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykDrop: payload } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykDrop: payload } }), true);
    const containerPayload = Object.assign({}, payload, {
        dropId: "drop-2",
        target: { kind: "container", path: "1.0.2" },
    });
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykDrop: containerPayload } }), true);
    // 0b：嵌套容器（4..9 段）是合法落点；第 8 层容器（10 段）不能再收子级
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykDrop: Object.assign({}, containerPayload, { dropId: "drop-3", target: { kind: "container", path: "1.0.2.0" } }),
    } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykDrop: Object.assign({}, containerPayload, { dropId: "drop-4", target: { kind: "container", path: "1.0.2.0.1.0.2.1.0.3" } }),
    } }), false);
    assert.deepEqual(current.calls, [["drop", "drop-1"], ["drop", "drop-2"], ["drop", "drop-3"]]);
});

test("预制区块拖放只接受白名单模板键和插入索引", function () {
    const current = fixture();
    const payload = { version: 1, key: "builtin:hero-intro", index: 3, dropId: "template-drop-1" };
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykTemplateDrop: Object.assign({}, payload, { key: "bad key" }),
    } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykTemplateDrop: Object.assign({}, payload, { index: -1 }),
    } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykTemplateDrop: payload } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykTemplateDrop: payload } }), true);
    assert.deepEqual(current.calls, [["template-drop", "builtin:hero-intro", 3, "template-drop-1"]]);
});

test('ykClear 路由到 onClear，非 true 形态不路由', function () {
    let cleared = 0;
    const current = fixture({ onClear: function () { cleared += 1; } });
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykClear: true } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykClear: 'yes' } }), false);
    assert.equal(cleared, 1);
});

test('ykAreaHit 只接受非负整数（r9 上下文命中上报）', function () {
    const hits = [];
    const current = fixture({ onAreaHit: function (id) { hits.push(id); } });
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykAreaHit: 0 } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykAreaHit: 12 } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykAreaHit: -1 } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykAreaHit: 1.5 } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykAreaHit: "3" } }), false);
    assert.deepEqual(hits, [0, 12]);
});

test('ykAreaMatch 只接受完整的命中来源说明', function () {
    const matches = [];
    const current = fixture({ onAreaMatch: function (match) { matches.push(match); } });
    const valid = { id: 12, name: 'English Header', scope: 'home', languageSpecific: true };
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykAreaMatch: valid } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykAreaMatch: { ...valid, id: '12' } } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykAreaMatch: { ...valid, scope: 'evil' } } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykAreaMatch: { ...valid, languageSpecific: 1 } } }), false);
    assert.deepEqual(matches, [valid]);
});

test('ykEmptyAction 白名单：templates/section 过，其余拒', function () {
    const actions = [];
    const current = fixture({ onEmptyAction: function (a) { actions.push(a); } });
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEmptyAction: 'templates' } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEmptyAction: 'section' } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEmptyAction: 'evil' } }), false);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEmptyAction: true } }), false);
    assert.deepEqual(actions, ['templates', 'section']);
});

test('ykQuickAdd 只接受列或容器的规范目标（r18 画布空态快捷添加）', function () {
    const got = [];
    const current = fixture({ onQuickAdd: function (target) { got.push(target); } });
    const send = (target) => current.bridge.handleMessage({ source: current.frameWindow, data: { ykQuickAdd: target } });
    assert.equal(send({ kind: 'column', sec: 2, col: 1, ignored: true }), true);
    assert.equal(send({ kind: 'container', path: '3.0.2' }), true);
    assert.equal(send({ kind: 'column', sec: -1, col: 0 }), false);
    assert.equal(send({ kind: 'container', path: '3.0' }), false);
    assert.equal(send({ kind: 'element', path: '3.0.2' }), false);
    assert.deepEqual(got, [
        { kind: 'column', sec: 2, col: 1 },
        { kind: 'container', path: '3.0.2' },
    ]);
});

test('ykInsertAt 白名单：index/kind/spans 全校验（r13 插入轨道）', function () {
    const got = [];
    const current = fixture({ onInsertAt: function (p) { got.push(p); } });
    const ok = (d) => current.bridge.handleMessage({ source: current.frameWindow, data: { ykInsertAt: d } });
    assert.equal(ok({ index: 0, kind: 'layout', spans: [6, 6] }), true);
    assert.equal(ok({ index: 3, kind: 'templates' }), true);
    assert.equal(ok({ index: 1, kind: 'blank' }), true);
    assert.equal(ok({ index: -1, kind: 'blank' }), false);
    assert.equal(ok({ index: 501, kind: 'blank' }), false);
    assert.equal(ok({ index: 1, kind: 'evil' }), false);
    assert.equal(ok({ index: 1, kind: 'layout', spans: [] }), false);
    assert.equal(ok({ index: 1, kind: 'layout', spans: [13] }), false);
    assert.equal(ok({ index: 1, kind: 'layout', spans: [1, 2, 3, 4, 5, 6, 7] }), false);
    assert.deepEqual(got.map(function (p) { return p.kind; }), ['layout', 'templates', 'blank']);
});

test('section picker messages require a finite nonnegative canvas anchor', function () {
    const got = [];
    const current = fixture({ onInsertAt: (p) => got.push(p) });
    const send = (anchor) => current.bridge.handleMessage({ source: current.frameWindow, data: { ykInsertAt: { index: 1, kind: 'picker', anchor } } });
    for (const anchor of [null, {}, { x: -1, y: 1 }, { x: 2, y: NaN }, { x: '2', y: 1 }, { x: 1, y: Infinity }]) {
        assert.equal(send(anchor), false);
    }
    assert.equal(send({ x: 320, y: 450 }), true);
    assert.equal(got.length, 1);
    assert.equal(got[0].kind, 'picker');
    assert.equal(got[0].anchor.x, 320);
    assert.equal(got[0].anchor.y, 450);
});

test('ykDropRejected 具名拒因白名单（r14）', function () {
    const got = [];
    const current = fixture({ onDropRejected: function (r) { got.push(r); } });
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykDropRejected: 'restricted-children' } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykDropRejected: 'no-nested-container' } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykDropRejected: 'evil' } }), false);
    assert.deepEqual(got, ['restricted-children', 'no-nested-container']);
});

test("内联编辑限制体积，发送与生命周期保持幂等", function () {
    const current = fixture();
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykInlineEdit: { kind: "element", path: "0.0.0", field: "text", format: "text", value: "ok" } } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykInlineEdit: { kind: "element", path: "0.0.0", field: "text", format: "text", value: "x".repeat(2097153) } } }), false);
    assert.deepEqual(current.calls, [["inline", "ok"]]);

    current.bridge.start();
    current.bridge.start();
    assert.equal(listeners.message.size, 1);
    assert.equal(current.bridge.post({ ykHighlight: 3 }), true);
    assert.deepEqual(current.sent, [{ message: { ykHighlight: 3 }, target: "*" }]);
    current.bridge.dispose();
    assert.equal(listeners.message.size, 0);
});
test("内联编辑开始/结束与 base：只放行规范载荷", function () {
    const sessions = [];
    const edits = [];
    const current = fixture({
        onInlineSession: function (payload) { sessions.push(payload); },
        onInlineEdit: function (payload) { edits.push(payload); },
    });
    const send = (data) => current.bridge.handleMessage({ source: current.frameWindow, data });
    const start = { active: true, kind: "element", path: "0.0.4", field: "text", format: "text", base: "Panel heading" };
    assert.equal(send({ ykInlineSession: start }), true);
    assert.equal(send({ ykInlineSession: { active: true, kind: "sectionField", si: 0, field: "title" } }), true);
    assert.equal(send({ ykInlineSession: { active: false, path: "ignored" } }), true);
    assert.equal(send({ ykInlineSession: { ...start, path: "../x" } }), true, "a malformed element target only pauses the canvas");
    assert.equal(send({ ykInlineSession: { ...start, base: "x".repeat(2097153) } }), true);
    assert.equal(send({ ykInlineSession: { active: "yes" } }), false);
    assert.equal(send({ ykInlineSession: "start" }), false);
    assert.deepEqual(sessions, [start, { active: true, kind: "other" }, { active: false }, { active: true, kind: "other" }, { active: true, kind: "other" }]);

    const edit = { kind: "element", path: "0.0.4", field: "text", format: "text", value: "Panel heading plus" };
    assert.equal(send({ ykInlineEdit: { ...edit, base: "Panel heading" } }), true);
    assert.equal(send({ ykInlineEdit: { ...edit, base: 7 } }), true);
    assert.deepEqual(edits, [{ ...edit, base: "Panel heading" }, edit]);
});

test("画布「编辑页头/页尾」入口：白名单 URL 通过并原样重建（含 back=home）", function () {
    const current = fixture({
        onEditArea: function (payload) { current.calls.push(["editArea", payload.area, payload.url]); },
    });
    // v1.18.4 原始形态
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEditArea: {
        area: "header", url: "/admin/blox_editor.php?template=2&current_header=1&open=header-settings",
    } } }), true);
    // v1.18.6：带 back=home（首页画布跳来，编辑完一键返回）——
    // 2026-08-22 曾因白名单正则没同步导致点击静默无反应
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEditArea: {
        area: "header", url: "/admin/blox_editor.php?template=2&current_header=1&back=home&open=header-settings",
    } } }), true);
    assert.deepEqual(current.calls, [
        ["editArea", "header", "/admin/blox_editor.php?template=2&current_header=1&open=header-settings"],
        ["editArea", "header", "/admin/blox_editor.php?template=2&current_header=1&back=home&open=header-settings"],
    ]);
});

test("画布区域编辑入口带上来源：只认 theme，其余一律按 blox", function () {
    const current = fixture({
        onEditArea: function (payload) { current.calls.push([payload.area, payload.source]); },
    });
    for (const source of ["theme", "blox", "javascript:alert(1)", undefined]) {
        assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEditArea: {
            area: "footer", url: "/admin/site_design.php#site-design-area-footer", source,
        } } }), true);
    }
    assert.deepEqual(current.calls, [["footer", "theme"], ["footer", "blox"], ["footer", "blox"], ["footer", "blox"]]);
});

test("画布区域编辑入口拒绝白名单外的 URL", function () {
    const current = fixture({
        onEditArea: function (payload) { current.calls.push(["editArea", payload.url]); },
    });
    for (const url of [
        "https://evil.com/admin/blox_editor.php?template=2",
        "/admin/blox_editor.php?template=2&back=https://evil.com",
        "/admin/blox_editor.php?template=0",
        "/admin/other.php?template=2",
    ]) {
        assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEditArea: { area: "header", url } } }), false, url);
    }
    assert.deepEqual(current.calls, []);
});

test("页面标题区入口只接受来自当前画布的布尔协议", function () {
    const current = fixture({
        onEditPageHero: function () { current.calls.push(["editPageHero"]); },
    });
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEditPageHero: true } }), true);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEditPageHero: "true" } }), false);
    assert.equal(current.bridge.handleMessage({ source: {}, data: { ykEditPageHero: true } }), false);
    assert.deepEqual(current.calls, [["editPageHero"]]);
});

test("元素点击的修饰键随载荷通过边界，非法修饰键整体丢弃", function () {
    const current = fixture();
    const message = (mods) => ({ source: current.frameWindow, data: {
        ykPickElement: Object.assign({ id: "e_1", path: "0.1.2" }, mods ? { mods } : {}),
    } });

    assert.equal(current.bridge.handleMessage(message({ shift: true, toggle: false })), true);
    assert.deepEqual(current.calls, [["element", { id: "e_1", path: "0.1.2", mods: { shift: true, toggle: false } }]]);

    current.calls.length = 0;
    assert.equal(current.bridge.handleMessage(message({ shift: "yes", toggle: false })), true);
    assert.deepEqual(current.calls, [["element", { id: "e_1", path: "0.1.2" }]]);

    current.calls.length = 0;
    assert.equal(current.bridge.handleMessage(message({ shift: 1, toggle: 0 })), true);
    assert.deepEqual(current.calls, [["element", { id: "e_1", path: "0.1.2" }]]);
});

test("区块点击同样透传修饰键", function () {
    const current = fixture();
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykPickSection: { id: "s_1", si: 0, mods: { shift: false, toggle: true } },
    } }), true);
    assert.deepEqual(current.calls, [["section", { id: "s_1", si: 0, mods: { shift: false, toggle: true } }]]);
});

test("ykMultiIds 只保留合法稳定 id，最多 100 个", function () {
    const received = [];
    const current = fixture({
        onMultiIds: function (ids) { received.push(ids); },
    });
    const garbage = ["s_ok", "", "bad\nid", 42, null, "s_fine"];
    for (let i = 0; i < 120; i += 1) garbage.push("s_bulk_" + i);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykMultiIds: garbage } }), true);
    assert.equal(received.length, 1);
    assert.equal(received[0].length, 100);
    assert.equal(received[0][0], "s_ok");
    assert.ok(received[0].includes("s_fine"));
    assert.ok(received[0].every((id) => typeof id === "string" && id.length > 0));

    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykMultiIds: "nope" } }), false);
});

test("画布 Escape 上报清空多选", function () {
    const escapes = [];
    const current = fixture({
        onEscape: function () { escapes.push(1); },
    });
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEscape: true } }), true);
    assert.equal(escapes.length, 1);
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykEscape: "yes" } }), false);
    assert.equal(escapes.length, 1);
});

// v1.29 间距拖拽载荷：路径形态 + 0–160 整数；越界/浮点/坏路径整体拒绝
test('gap drag payload enforces element path and clamped integer value', function () {
    const current = fixture();
    for (const bad of [
        { path: '0.0', value: 12 },          // 路径不足 3 段
        { path: '0.0.1', value: 999 },       // 超上限
        { path: '0.0.1', value: -1 },        // 负值
        { path: '0.0.1', value: 12.5 },      // 非整数
        { path: 'x.y.z', value: 12 },        // 坏路径
        'junk',
    ]) {
        assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: { ykGapDrag: bad } }), false);
    }
    assert.equal(current.bridge.handleMessage({ source: current.frameWindow, data: {
        ykGapDrag: { path: '0.0.1.2', value: 24, ignored: true },
    } }), true);
    assert.deepEqual(current.calls, [["gap", { path: '0.0.1.2', value: 24 }]]);
});


test('ykSplitAt 只接受规范的拆分目标和画布坐标（2.1.0）', function () {
    const got = [];
    const current = fixture({ onSplitAt: function (payload) { got.push(payload); } });
    const send = (value) => current.bridge.handleMessage({ source: current.frameWindow, data: { ykSplitAt: value } });
    assert.equal(send({ target: { kind: 'column', sec: 0, col: 1, extra: 1 }, anchor: { x: 10, y: 20 } }), true);
    assert.equal(send({ target: { kind: 'container', path: '0.1.0.2.0' }, anchor: { x: 0, y: 5.5 } }), true);
    assert.equal(send({ target: { kind: 'container', path: '0.1' }, anchor: { x: 1, y: 1 } }), false, '路径太短');
    assert.equal(send({ target: { kind: 'column', sec: 0, col: 0 }, anchor: { x: -1, y: 1 } }), false, '坐标越界');
    assert.equal(send({ target: { kind: 'column', sec: 0, col: 0 } }), false, '缺坐标');
    assert.equal(send({ target: { kind: 'section', sec: 0 }, anchor: { x: 1, y: 1 } }), false);
    assert.deepEqual(got, [
        { target: { kind: 'column', sec: 0, col: 1 }, anchor: { x: 10, y: 20 } },
        { target: { kind: 'container', path: '0.1.0.2.0' }, anchor: { x: 0, y: 5.5 } },
    ]);
});

test('ykSizeDrag：最小高度 0–1200，列宽只给列且 1–12（2.1.0）', function () {
    const got = [];
    const current = fixture({ onSizeDrag: function (payload) { got.push(payload); } });
    const send = (value) => current.bridge.handleMessage({ source: current.frameWindow, data: { ykSizeDrag: value } });
    assert.equal(send({ target: { kind: 'column', sec: 1, col: 0 }, prop: 'min_height', value: 166 }), true);
    assert.equal(send({ target: { kind: 'container', path: '1.0.0' }, prop: 'min_height', value: 0 }), true);
    assert.equal(send({ target: { kind: 'column', sec: 1, col: 0 }, prop: 'span', value: 3 }), true);
    assert.equal(send({ target: { kind: 'container', path: '1.0.0' }, prop: 'span', value: 3 }), false, '元素没有列宽');
    assert.equal(send({ target: { kind: 'column', sec: 1, col: 0 }, prop: 'min_height', value: 1201 }), false);
    assert.equal(send({ target: { kind: 'column', sec: 1, col: 0 }, prop: 'span', value: 13 }), false);
    assert.equal(send({ target: { kind: 'column', sec: 1, col: 0 }, prop: 'width', value: 3 }), false);
    assert.equal(send({ target: { kind: 'column', sec: 1, col: 0 }, prop: 'min_height', value: 1.5 }), false);
    assert.deepEqual(got.map((p) => p.prop + ':' + p.value), ['min_height:166', 'min_height:0', 'span:3']);
});
