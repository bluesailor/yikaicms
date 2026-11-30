(function (root, factory) {
    "use strict";
    var api = factory();
    if (typeof module === "object" && module.exports) module.exports = api;
    else root.BloxDraftRecovery = api;
})(typeof globalThis !== "undefined" ? globalThis : this, function () {
    "use strict";

    var VERSION = 1;
    var DEFAULT_MAX_BYTES = 2_000_000;
    var DEFAULT_MAX_AGE = 7 * 24 * 60 * 60 * 1000;

    function DraftRecovery(options) {
        options = options || {};
        this.storage = options.storage;
        this.key = String(options.key || "");
        // 可选的内容作用域（首页按编辑语言：home:zh-CN / home:en）。写入的副本带上它，
        // 读取时作用域不同的副本既不提供也不删除——那是别的语言的未保存内容。
        this.scope = typeof options.scope === "string" ? options.scope : "";
        this.delay = Math.max(100, Number(options.delay) || 1200);
        this.maxBytes = Math.max(1024, Number(options.maxBytes) || DEFAULT_MAX_BYTES);
        this.maxAge = Math.max(60000, Number(options.maxAge) || DEFAULT_MAX_AGE);
        this.now = typeof options.now === "function" ? options.now : Date.now;
        this.timer = null;
        this.pending = null;
        // 可观察状态：idle | saved | unavailable | quota | toolarge。
        // 只在状态变化时回调一次，避免每次输入重复提示。
        this.state = "idle";
        this.lastSavedAt = 0;
        this.onStateChange = typeof options.onStateChange === "function" ? options.onStateChange : null;
    }

    DraftRecovery.prototype.getState = function () {
        return this.state;
    };

    DraftRecovery.prototype._setState = function (state) {
        if (state === this.state) return;
        this.state = state;
        if (this.onStateChange) {
            try { this.onStateChange(state, this); } catch (_) {}
        }
    };

    function isQuotaError(error) {
        if (!error) return false;
        return error.name === "QuotaExceededError" || error.name === "NS_ERROR_DOM_QUOTA_REACHED"
            || error.code === 22 || error.code === 1014;
    }

    DraftRecovery.prototype.available = function () {
        return !!(this.storage && this.key);
    };

    /** 解析一份副本：格式不对或已过保留期返回 null（调用方据此清理），否则返回副本对象。 */
    DraftRecovery.prototype._parse = function (raw) {
        try {
            var snapshot = JSON.parse(raw);
            if (!snapshot || snapshot.version !== VERSION || typeof snapshot.data !== "string"
                || snapshot.data.length > this.maxBytes || !Number.isFinite(snapshot.savedAt)
                || ("scope" in snapshot && typeof snapshot.scope !== "string")) {
                return null;
            }
            // 客户端时钟不能和服务器时间直接比较；只按同一客户端的保留期清理。
            if (snapshot.savedAt < this.now() - this.maxAge) return null;
            return snapshot;
        } catch (_) {
            return null;
        }
    };

    DraftRecovery.prototype.read = function (currentData) {
        if (!this.available()) return null;
        var raw;
        try { raw = this.storage.getItem(this.key); } catch (_) { return null; }
        if (!raw) return null;
        var snapshot = this._parse(raw);
        if (!snapshot) {
            this.clear();
            return null;
        }
        // 副本声明的作用域与当前不符：不是这次编辑的内容，原样留着，也不提供恢复。
        // 没写作用域的副本由键本身限定（旧版本与普通页面的副本都是这样）。
        if (typeof snapshot.scope === "string" && snapshot.scope !== this.scope) return null;
        if (snapshot.data === currentData) {
            this.clear();
            return null;
        }
        return snapshot;
    };

    /**
     * 把旧的、不带作用域的键迁到当前键：只有调用方能确定旧副本属于当前作用域时（legacyScope === this.scope）
     * 才迁移，迁移后删除旧键；确定不了就原样保留，绝不把它当作当前语言的内容。
     * 过期或损坏的旧副本按原有保留期规则清理。当前键已有副本时不覆盖。返回是否迁移。
     */
    DraftRecovery.prototype.adoptLegacy = function (legacyKey, legacyScope) {
        legacyKey = String(legacyKey || "");
        if (!this.available() || legacyKey === "" || legacyKey === this.key) return false;
        var raw;
        try { raw = this.storage.getItem(legacyKey); } catch (_) { return false; }
        if (!raw) return false;
        var snapshot = this._parse(raw);
        if (!snapshot) {
            try { this.storage.removeItem(legacyKey); } catch (_) {}
            return false;
        }
        if (typeof legacyScope !== "string" || legacyScope === "" || legacyScope !== this.scope) return false;
        if (typeof snapshot.scope === "string" && snapshot.scope !== this.scope) return false;
        try {
            if (this.storage.getItem(this.key)) return false;
            snapshot.scope = this.scope;
            this.storage.setItem(this.key, JSON.stringify(snapshot));
        } catch (_) {
            return false;
        }
        try { this.storage.removeItem(legacyKey); } catch (_) {}
        return true;
    };

    DraftRecovery.prototype.queue = function (data, baseRevision) {
        if (typeof data !== "string") return;
        if (!this.available()) {
            this._setState("unavailable");
            return;
        }
        if (data.length > this.maxBytes) {
            // 超限：不更新恢复稿，但保留已有的有效副本；状态可观察。
            clearTimeout(this.timer);
            this.timer = null;
            this.pending = null;
            this._setState("toolarge");
            return;
        }
        this.pending = { data: data, baseRevision: String(baseRevision || "") };
        clearTimeout(this.timer);
        var self = this;
        this.timer = setTimeout(function () { self.flush(); }, this.delay);
    };

    DraftRecovery.prototype.flush = function () {
        clearTimeout(this.timer);
        this.timer = null;
        if (!this.pending) return false;
        if (!this.available()) {
            this._setState("unavailable");
            return false;
        }
        var snapshot = {
            version: VERSION,
            savedAt: this.now(),
            baseRevision: this.pending.baseRevision,
            data: this.pending.data,
        };
        if (this.scope) snapshot.scope = this.scope;
        var pending = this.pending;
        this.pending = null;
        try {
            // setItem 失败会原子地保留旧值：绝不先 removeItem 再写。
            this.storage.setItem(this.key, JSON.stringify(snapshot));
            this.lastSavedAt = snapshot.savedAt;
            this._setState("saved");
            return true;
        } catch (error) {
            // 写失败保留待写内容，下次 flush 可重试；旧的有效副本仍在。
            this.pending = pending;
            this._setState(isQuotaError(error) ? "quota" : "unavailable");
            return false;
        }
    };

    DraftRecovery.prototype.clear = function () {
        clearTimeout(this.timer);
        this.timer = null;
        this.pending = null;
        if (!this.available()) return;
        try { this.storage.removeItem(this.key); } catch (_) {}
    };

    DraftRecovery.prototype.dispose = function (flushPending) {
        if (flushPending === true) this.flush();
        else {
            clearTimeout(this.timer);
            this.timer = null;
            this.pending = null;
        }
    };

    return { DraftRecovery: DraftRecovery, VERSION: VERSION };
});
