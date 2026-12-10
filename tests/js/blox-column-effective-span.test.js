// 2.4.0 执行单第 03 项：面板与结构树按当前预览设备显示列的实际宽度与来源（与 BlockRenderer 同一规则）
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../assets/js/yikay-editor-runtime.js'), 'utf8');

const runtimeText = {
  colFullWidth: 'Full width',
  colSpanSource: { own: 'own', desktop: 'inherit desktop', stack: 'stack', tablet_stack: 'tablet stack', equal: 'equal', full: 'single' },
};
const devices = [
  { key: 'wide', label: 'Wide' }, { key: 'desktop', label: 'Desktop' },
  { key: 'tablet', label: 'Tablet' }, { key: 'mobile', label: 'Mobile' },
];

function app(extra = {}) {
  const window = {};
  vm.runInNewContext(source, { window });
  return window.BloxEditorRuntime.create(Object.assign({
    sections: [], docSettings: {}, runtimeText, cmdText: {}, devices,
    previewDevice: 'desktop', wideTierEnabled: () => true,
  }, extra));
}

const section = (spans, settings = {}) => ({ settings, columns: spans.map((span) => (span === undefined ? { elements: [] } : { span, elements: [] })) });
const plain = (spans) => JSON.parse(JSON.stringify(spans));

test('two half-width columns stack full width at 390 px and keep their own desktop value', () => {
  const editor = app();
  const twoHalves = section([6, 6]);
  assert.deepEqual(plain(editor.effectiveColumnSpan(twoHalves, 0, 'mobile')), { span: 12, source: 'stack' });
  assert.deepEqual(plain(editor.effectiveColumnSpan(twoHalves, 1, 'mobile')), { span: 12, source: 'stack' });
  assert.deepEqual(plain(editor.effectiveColumnSpan(twoHalves, 0, 'desktop')), { span: 6, source: 'own' });
  assert.deepEqual(plain(editor.effectiveColumnSpan(twoHalves, 0, 'tablet')), { span: 6, source: 'desktop' });
  assert.deepEqual(plain(editor.effectiveColumnSpan(twoHalves, 0, 'wide')), { span: 6, source: 'desktop' });

  editor.previewDevice = 'mobile';
  assert.equal(editor.treeColumnSpanText(twoHalves, 0), 'Full width');
  assert.equal(editor.treeColumnSpanTitle(twoHalves, 0), 'Mobile · 12/12 · stack');
  editor.previewDevice = 'desktop';
  assert.equal(editor.treeColumnSpanText(twoHalves, 0), '1/2');
});

test('an explicit mobile span turns on the mobile grid; columns without one stay full width', () => {
  const editor = app();
  const mixed = section([{ d: 6, m: 6 }, 6]);
  assert.deepEqual(plain(editor.effectiveColumnSpan(mixed, 0, 'mobile')), { span: 6, source: 'own' });
  assert.deepEqual(plain(editor.effectiveColumnSpan(mixed, 1, 'mobile')), { span: 12, source: 'stack' });
});

test('tablet stacking and tablet overrides follow the section setting and the column value', () => {
  const editor = app();
  assert.deepEqual(plain(editor.effectiveColumnSpan(section([6, 6], { tablet_stack: true }), 0, 'tablet')), { span: 12, source: 'tablet_stack' });
  assert.deepEqual(plain(editor.effectiveColumnSpan(section([{ d: 4, t: 6 }, { d: 8, t: 6 }]), 0, 'tablet')), { span: 6, source: 'own' });
  assert.deepEqual(plain(editor.effectiveColumnSpan(section([{ d: 4, w: 3 }, 8]), 0, 'wide')), { span: 3, source: 'own' });
});

test('five equal columns show 1/5, not a twelve-column approximation', () => {
  const editor = app();
  const five = section([undefined, undefined, undefined, undefined, undefined]);
  for (const device of ['desktop', 'tablet', 'wide']) {
    for (let ci = 0; ci < 5; ci++) {
      const effective = editor.effectiveColumnSpan(five, ci, device);
      assert.equal(effective.source, 'equal');
      assert.equal(effective.fraction, '1/5');
      assert.equal(effective.span, 12 / 5);
    }
  }
  editor.previewDevice = 'desktop';
  assert.equal(editor.treeColumnSpanText(five, 0), '1/5');
  assert.equal(editor.treeColumnSpanText(five, 4), '1/5');
  editor.previewDevice = 'mobile';
  assert.equal(editor.treeColumnSpanText(five, 0), 'Full width');
});

test('stored widths that add up to more than 12 render as an equal split', () => {
  const editor = app();
  const overflow = section([8, 8]);
  assert.equal(editor.effectiveColumnSpan(overflow, 0, 'desktop').fraction, '1/2');
  assert.equal(editor.effectiveColumnSpan(overflow, 0, 'desktop').source, 'equal');
});

test('a single column is full width unless narrower than the row', () => {
  const editor = app();
  assert.deepEqual(plain(editor.effectiveColumnSpan(section([undefined]), 0, 'desktop')), { span: 12, source: 'full' });
  const narrow = section([{ d: 8, m: 10 }]);
  assert.deepEqual(plain(editor.effectiveColumnSpan(narrow, 0, 'desktop')), { span: 8, source: 'own' });
  assert.deepEqual(plain(editor.effectiveColumnSpan(narrow, 0, 'mobile')), { span: 10, source: 'own' });
  assert.deepEqual(plain(editor.effectiveColumnSpan(section([8]), 0, 'mobile')), { span: 12, source: 'stack' });
});

test('the panel line names the device, the effective width and where it comes from', () => {
  const twoHalves = section([6, 6]);
  const editor = app({ sections: [twoHalves], previewDevice: 'mobile' });
  editor.selectedSi = 0;
  editor.selectedCi = 1;
  Object.defineProperty(editor, 'sel', { get: () => twoHalves, configurable: true });
  assert.equal(editor.selectedColumnEffectiveText(), 'Mobile · Full width · stack');
  editor.previewDevice = 'desktop';
  assert.equal(editor.selectedColumnEffectiveText(), 'Desktop · 1/2 · own');
});
