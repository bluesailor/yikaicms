const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../assets/js/yikay-editor-runtime.js'), 'utf8');

test('cached runtime defines methods without boot data or instance side effects', () => {
  const window = {};
  vm.runInNewContext(source, { window });
  assert.deepEqual(Object.keys(window), ['BloxEditorRuntime']);
  const sections = [], settings = {};
  const state = { sections, docSettings: settings, runtimeText: {}, cmdText: {} };
  const app = window.BloxEditorRuntime.create(state);
  assert.equal(app, state);
  assert.equal(app.sections, sections);
  assert.equal(app.docSettings, settings);
  assert.equal(typeof app.initTreeSortable, 'function');
  assert.equal(app.documentData(), '{"schema":1,"settings":{},"sections":[]}');
});

test('draft summary caches remain private to each editor instance', () => {
  let calls = 0;
  const window = { BloxDraftSummary: { summarize: () => ({ total: ++calls }) } };
  vm.runInNewContext(source, { window });
  const make = () => window.BloxEditorRuntime.create({ sections: [], docSettings: {}, publishedDocument: {}, draftRevision: 0, runtimeText: {}, cmdText: {} });
  const first = make(), second = make();
  assert.equal(first.draftSummary().total, 1);
  assert.equal(first.draftSummary().total, 1);
  assert.equal(second.draftSummary().total, 2);
  assert.equal(first.draftSummary().total, 1);
});

test('element data loaded as an empty PHP array becomes an object so control edits are kept (2.3.1)', () => {
  const window = {};
  vm.runInNewContext(source, { window });
  // PHP encodes an empty {} as []; built-in templates (Classic Product Detail gallery) arrive like this
  const sections = [{ id: 's1', columns: [{ id: 'c1', elements: [
    { id: 'e1', type: 'product-gallery', data: [] },
    { id: 'e2', type: 'container', data: { children: [{ id: 'e3', type: 'text', data: [] }] } },
    { id: 'e4', type: 'heading' },
  ] }] }];
  const app = window.BloxEditorRuntime.create({ sections, docSettings: {}, runtimeText: {}, cmdText: {}, uid: (p) => p + Math.random() });
  app.normalizeIds();
  const [gallery, container, heading] = sections[0].columns[0].elements;
  assert.equal(Array.isArray(gallery.data), false);
  gallery.data.image_ratio = 'square';
  assert.equal(JSON.stringify(gallery.data), '{"image_ratio":"square"}');
  assert.equal(Array.isArray(container.data.children[0].data), false);
  assert.equal(JSON.stringify(heading.data), '{}');
});

test('preview failures map to the canvas message, and a stale-token 403 after expiry stays a session error (2.3.4)', () => {
  const window = {};
  vm.runInNewContext(source, { window });
  const uiText = {
    previewFailed: 'failed', previewSessionExpired: 'session', previewEmptyResponse: 'empty',
    previewPrepareFailed: 'prepare', previewNetworkError: 'network', previewHttpError: 'http :status',
  };
  const app = window.BloxEditorRuntime.create({ sections: [], docSettings: {}, runtimeText: {}, cmdText: {}, uiText, previewError: null });
  // vm 上下文里的对象与本地字面量原型不同，按 JSON 比较
  const state = (error) => JSON.parse(JSON.stringify(app.previewErrorState(error)));
  assert.deepEqual(state({ kind: 'rejected', serverMessage: 'Protected', hasPreview: false }), { kind: 'rejected', message: 'Protected', kept: false });
  assert.deepEqual(state({ kind: 'http', status: 502, hasPreview: true }), { kind: 'http', message: 'http 502', kept: true });
  assert.equal(state({ kind: 'empty' }).message, 'empty');
  assert.equal(state({ kind: 'serialize' }).message, 'prepare');
  assert.equal(state({ kind: 'network' }).message, 'network');
  assert.equal(state({ kind: 'session', serverMessage: 'Please sign in first' }).message, 'session', 'session text wins over the raw server message');
  assert.equal(state(new Error('odd')).message, 'failed');
  // 403 on its own keeps the server's reason (permission, CSRF on a live session)…
  assert.equal(state({ kind: 'rejected', status: 403, serverMessage: 'Invalid request' }).message, 'Invalid request');
  // …but right after a session expiry it is the stale token of the old session
  app.previewError = app.previewErrorState({ kind: 'session', status: 401 });
  assert.deepEqual(state({ kind: 'rejected', status: 403, serverMessage: 'Invalid request', hasPreview: true }), { kind: 'session', message: 'session', kept: true });
});

test('repeated IDs in older drafts are renamed exactly like the server baseline (2.3.3)', () => {
  const window = {};
  vm.runInNewContext(source, { window });
  // Same fixture as tests/Unit/BloxDuplicateNodeIdsTest.php (BloxDocumentPipeline::deduplicateNodeIds)
  const fixture = JSON.parse(fs.readFileSync(path.join(__dirname, '../fixtures/blox-duplicate-node-ids.json'), 'utf8'));
  const app = window.BloxEditorRuntime.create({ sections: fixture.sections, docSettings: {}, runtimeText: {}, cmdText: {} });
  const ids = (sections) => {
    const out = [];
    const element = (e) => { out.push(String(e.id)); ((e.data || {}).children || []).forEach(element); };
    sections.forEach((s) => { out.push(String(s.id)); s.columns.forEach((c) => { out.push(String(c.id)); c.elements.forEach(element); }); });
    return out;
  };
  app.normalizeIds();
  assert.deepEqual(ids(app.sections), fixture.expected);
  app.normalizeIds();
  assert.deepEqual(ids(app.sections), fixture.expected, 'idempotent');
  assert.equal(app.sections[0].columns[0].elements[1].data.children[0].data.children[0].data.constructor.name, 'Object');
});
