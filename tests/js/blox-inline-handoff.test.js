// 侧栏改标题后立刻在画布内联输入：编辑器在内联开始时暂停画布重绘、把最新文字送给画布；
// 最新文字没赶在打字前送到时，提交按 base 合并，两边的修改都留下（参照 Bricks 2.5.1）。
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../assets/js/yikay-editor-runtime.js'), 'utf8');

function app(elements) {
  const window = {};
  vm.runInNewContext(source, { window });
  const editor = window.BloxEditorRuntime.create({
    sections: [{ settings: {}, columns: [{ elements }] }], docSettings: {}, runtimeText: {}, cmdText: {}, devices: [],
  });
  const calls = [];
  const posted = [];
  editor.previewClient = () => ({ hold: () => calls.push('hold'), release: () => calls.push('release') });
  editor.canvasBridge = () => ({ post: (message) => posted.push(JSON.parse(JSON.stringify(message))) });
  editor.selectPath = () => {};
  return { editor, calls, posted };
}

const heading = (text) => ({ id: 'h', type: 'heading', data: { text, level: 'h2' } });
const commit = (value, base) => ({ kind: 'element', path: '0.0.0', field: 'text', format: 'text', value, base });

test('starting inline on stale canvas text pauses redraws and sends the newer panel text', () => {
  const { editor, calls, posted } = app([heading('Panel edit')]);
  editor.handleInlineSession({ active: true, kind: 'element', path: '0.0.0', field: 'text', format: 'text', base: 'Panel heading' });
  assert.deepEqual(calls, ['hold']);
  assert.deepEqual(posted, [{ ykInlineSync: { path: '0.0.0', field: 'text', value: 'Panel edit' } }]);
  editor.handleInlineSession({ active: false });
  assert.deepEqual(calls, ['hold', 'release']);
});

test('a canvas that already shows the data gets no sync; multi-line and spaced headings compare as the canvas shows them', () => {
  const { editor, posted } = app([heading('First line\nSecond   line'), heading('Top line\n\nBottom line')]);
  editor.handleInlineSession({ active: true, kind: 'element', path: '0.0.0', field: 'text', format: 'text', base: 'First line\nSecond line' });
  editor.handleInlineSession({ active: true, kind: 'element', path: '0.0.1', field: 'text', format: 'text', base: 'Top line\n\nBottom line' });
  editor.handleInlineSession({ active: true, kind: 'other' });
  assert.deepEqual(posted, []);
});

test('inline text typed before the sync arrived is appended to the newer panel text', () => {
  const { editor } = app([heading('Panel edit')]);
  editor.applyInlineEdit(commit('Panel heading plus inline', 'Panel heading'));
  assert.equal(editor.sections[0].columns[0].elements[0].data.text, 'Panel edit plus inline');
});

test('a prefix typed on stale text is kept in front of the newer panel text', () => {
  const { editor } = app([heading('Panel edit')]);
  editor.applyInlineEdit(commit('New: Panel heading', 'Panel heading'));
  assert.equal(editor.sections[0].columns[0].elements[0].data.text, 'New: Panel edit');
});

test('an inline rewrite of the middle wins, and an up-to-date or base-less commit is taken as typed', () => {
  const stale = app([heading('Panel edit')]);
  stale.editor.applyInlineEdit(commit('Totally different', 'Panel heading'));
  assert.equal(stale.editor.sections[0].columns[0].elements[0].data.text, 'Totally different');

  const current = app([heading('First line\nSecond line')]);
  current.editor.applyInlineEdit(commit('First line\nSecond line edited', 'First line\nSecond line'));
  assert.equal(current.editor.sections[0].columns[0].elements[0].data.text, 'First line\nSecond line edited');

  const legacy = app([heading('Panel edit')]);
  legacy.editor.applyInlineEdit({ kind: 'element', path: '0.0.0', field: 'text', format: 'text', value: 'From an old canvas' });
  assert.equal(legacy.editor.sections[0].columns[0].elements[0].data.text, 'From an old canvas');
});
