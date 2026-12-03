const test = require('node:test');
const assert = require('node:assert/strict');
const { DraftRecovery } = require('../../assets/js/yikay-draft-recovery.js');

function memoryStorage() {
    const values = new Map();
    return {
        getItem: (key) => values.has(key) ? values.get(key) : null,
        setItem: (key, value) => values.set(key, value),
        removeItem: (key) => values.delete(key),
    };
}

test('draft recovery queues, flushes and restores a newer divergent snapshot', function () {
    const storage = memoryStorage();
    const recovery = new DraftRecovery({ storage, key: 'page:1', now: () => 5000 });
    recovery.queue('{"sections":[1]}', 'abc');
    assert.equal(recovery.flush(), true);

    assert.deepEqual(recovery.read('{"sections":[]}'), {
        version: 1,
        savedAt: 5000,
        baseRevision: 'abc',
        data: '{"sections":[1]}',
    });
});

test('draft recovery clears equal, expired and malformed snapshots', function () {
    const storage = memoryStorage();
    const recovery = new DraftRecovery({ storage, key: 'home', now: () => 5000 });

    recovery.queue('same', 'rev');
    recovery.flush();
    assert.equal(recovery.read('same'), null);
    assert.equal(storage.getItem('home'), null);

    const expired = new DraftRecovery({ storage, key: 'home', now: () => 90000000, maxAge: 60000 });
    recovery.queue('old', 'rev');
    recovery.flush();
    assert.equal(expired.read('current'), null);

    storage.setItem('home', '{bad json');
    assert.equal(recovery.read('current'), null);
    assert.equal(storage.getItem('home'), null);
});

test('draft recovery rejects oversized data and clear cancels pending writes', function () {
    const storage = memoryStorage();
    const recovery = new DraftRecovery({ storage, key: 'tpl:2', maxBytes: 1024 });

    recovery.queue('x'.repeat(1025), 'rev');
    assert.equal(recovery.flush(), false);
    recovery.queue('valid', 'rev');
    recovery.clear();
    assert.equal(recovery.flush(), false);
    assert.equal(storage.getItem('tpl:2'), null);
});

// ---- R1B：可观察状态（写入成功 / 存储不可用 / 额度不足 / 文档超限） ----

function failingStorage(error, values) {
    values = values || new Map();
    return {
        values,
        failing: true,
        getItem: (key) => (values.has(key) ? values.get(key) : null),
        setItem(key, value) {
            if (this.failing) throw error;
            values.set(key, value);
        },
        removeItem: (key) => values.delete(key),
    };
}

test('R1B: failed write keeps the previous valid copy and classifies quota errors', function () {
    const quotaError = new Error('full');
    quotaError.name = 'QuotaExceededError';
    const storage = failingStorage(quotaError);
    const recovery = new DraftRecovery({ storage, key: 'page:9', now: () => 7000 });

    storage.failing = false;
    recovery.queue('first copy', 'rev1');
    assert.equal(recovery.flush(), true);
    assert.equal(recovery.getState(), 'saved');
    assert.equal(recovery.lastSavedAt, 7000);

    storage.failing = true;
    recovery.queue('second copy', 'rev2');
    assert.equal(recovery.flush(), false);
    assert.equal(recovery.getState(), 'quota');
    // 旧的有效副本必须原样保留（绝不先清空再写）
    assert.equal(JSON.parse(storage.values.get('page:9')).data, 'first copy');
    // 待写内容保留，恢复可写后重试成功
    storage.failing = false;
    assert.equal(recovery.flush(), true);
    assert.equal(recovery.getState(), 'saved');
    assert.equal(JSON.parse(storage.values.get('page:9')).data, 'second copy');
});

test('R1B: non-quota write failures and missing storage report unavailable', function () {
    const storage = failingStorage(new Error('SecurityError'));
    const recovery = new DraftRecovery({ storage, key: 'page:10' });
    recovery.queue('doc', 'rev');
    assert.equal(recovery.flush(), false);
    assert.equal(recovery.getState(), 'unavailable');

    const none = new DraftRecovery({ key: 'page:11' });
    none.queue('doc', 'rev');
    assert.equal(none.getState(), 'unavailable');
});

test('R1B: oversized documents surface toolarge and never touch the stored copy', function () {
    const storage = memoryStorage();
    const recovery = new DraftRecovery({ storage, key: 'tpl:9', maxBytes: 1024, now: () => 1 });
    recovery.queue('keep me', 'rev');
    assert.equal(recovery.flush(), true);

    recovery.queue('x'.repeat(2048), 'rev');
    assert.equal(recovery.getState(), 'toolarge');
    assert.equal(recovery.flush(), false, 'oversized data must not stay pending');
    assert.equal(JSON.parse(storage.getItem('tpl:9')).data, 'keep me');
});

test('R1B: onStateChange fires once per transition, not per keystroke', function () {
    const transitions = [];
    const storage = memoryStorage();
    const recovery = new DraftRecovery({
        storage, key: 'tpl:10', maxBytes: 1024,
        onStateChange: (state) => transitions.push(state),
    });
    recovery.queue('x'.repeat(2000), 'rev');
    recovery.queue('y'.repeat(2001), 'rev');
    recovery.queue('z'.repeat(2002), 'rev');
    assert.deepEqual(transitions, ['toolarge']);

    recovery.queue('small', 'rev');
    recovery.flush();
    recovery.queue('small2', 'rev');
    recovery.flush();
    assert.deepEqual(transitions, ['toolarge', 'saved']);
});

// ---- 首页多语言：恢复副本跟着创建它的编辑语言走 ----

test('scoped recovery writes its scope and never offers or clears another scope', function () {
    const storage = memoryStorage();
    const zh = new DraftRecovery({ storage, key: 'home:zh-CN', scope: 'home:zh-CN', now: () => 5000 });
    zh.queue('{"sections":["zh"]}', 'rev-zh');
    assert.equal(zh.flush(), true);
    assert.equal(JSON.parse(storage.getItem('home:zh-CN')).scope, 'home:zh-CN');

    // 键被误读到别的语言（或被复制过去）：作用域不符就不提供，也不删
    storage.setItem('home:en', storage.getItem('home:zh-CN'));
    const en = new DraftRecovery({ storage, key: 'home:en', scope: 'home:en', now: () => 5000 });
    assert.equal(en.read('{"sections":[]}'), null);
    assert.notEqual(storage.getItem('home:en'), null);

    // 源语言仍能恢复；en 的保存/丢弃不碰 zh 的副本
    en.queue('{"sections":["en"]}', 'rev-en');
    en.flush();
    en.clear();
    assert.equal(zh.read('{"sections":[]}').data, '{"sections":["zh"]}');
});

test('a malformed scope is treated like any other corrupt snapshot', function () {
    const storage = memoryStorage();
    storage.setItem('home:en', JSON.stringify({ version: 1, savedAt: 5000, baseRevision: '', data: 'x', scope: 7 }));
    const en = new DraftRecovery({ storage, key: 'home:en', scope: 'home:en', now: () => 5000 });
    assert.equal(en.read('current'), null);
    assert.equal(storage.getItem('home:en'), null);
});

test('legacy unscoped homepage snapshot moves only when its source scope is established', function () {
    const legacy = JSON.stringify({ version: 1, savedAt: 5000, baseRevision: 'rev', data: '{"sections":["old"]}' });

    // 多语言站点：来源确定不了，旧副本原样保留，当前语言既不迁移也不提供
    const multi = memoryStorage();
    multi.setItem('home', legacy);
    const en = new DraftRecovery({ storage: multi, key: 'home:en', scope: 'home:en', now: () => 5000 });
    assert.equal(en.adoptLegacy('home', ''), false);
    assert.equal(en.read('{"sections":[]}'), null);
    assert.equal(multi.getItem('home'), legacy);

    // 单语言站点：来源就是这唯一语言，迁到带语言的键并删除旧键
    const single = memoryStorage();
    single.setItem('home', legacy);
    const zh = new DraftRecovery({ storage: single, key: 'home:zh-CN', scope: 'home:zh-CN', now: () => 5000 });
    assert.equal(zh.adoptLegacy('home', 'home:zh-CN'), true);
    assert.equal(single.getItem('home'), null);
    const adopted = zh.read('{"sections":[]}');
    assert.equal(adopted.data, '{"sections":["old"]}');
    assert.equal(adopted.scope, 'home:zh-CN');
    assert.equal(adopted.baseRevision, 'rev');

    // 当前键已有更新的副本：不覆盖，旧键保留
    const both = memoryStorage();
    both.setItem('home', legacy);
    const current = new DraftRecovery({ storage: both, key: 'home:zh-CN', scope: 'home:zh-CN', now: () => 6000 });
    current.queue('{"sections":["new"]}', 'rev2');
    current.flush();
    assert.equal(current.adoptLegacy('home', 'home:zh-CN'), false);
    assert.equal(both.getItem('home'), legacy);
    assert.equal(current.read('{"sections":[]}').data, '{"sections":["new"]}');
});

test('expired or corrupt legacy snapshots are cleaned under the normal retention rule', function () {
    const storage = memoryStorage();
    storage.setItem('home', JSON.stringify({ version: 1, savedAt: 1000, baseRevision: '', data: 'x' }));
    const en = new DraftRecovery({ storage, key: 'home:en', scope: 'home:en', now: () => 90000000, maxAge: 60000 });
    assert.equal(en.adoptLegacy('home', ''), false);
    assert.equal(storage.getItem('home'), null);

    storage.setItem('home', '{bad json');
    assert.equal(en.adoptLegacy('home', ''), false);
    assert.equal(storage.getItem('home'), null);
});
