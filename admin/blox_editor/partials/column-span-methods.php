<?php

declare(strict_types=1);
?>
            // 响应式跨度 {d:桌面, t:平板, m:手机, w:宽屏}：存储标量优先——只有差异档才升级为对象，
            // 存量文档保持标量形态不被改写（黄金对拍同款纪律）。
            // m 缺省=整行堆叠（不是继承桌面）；w 缺省继承桌面，等值不落盘。
            rawSpanD(col) {
                if (!col || col.span == null) return 0;
                if (typeof col.span === "object") return parseInt(col.span.d || 0, 10) || 0;
                return parseInt(col.span || 0, 10) || 0;
            },

            rawSpanT(col) {
                if (!col || col.span == null || typeof col.span !== "object") return null;
                var t = parseInt(col.span.t || 0, 10);
                return t >= 1 && t <= 12 ? t : null;
            },

            rawSpanM(col) {
                if (!col || col.span == null || typeof col.span !== "object") return null;
                var m = parseInt(col.span.m || 0, 10);
                return m >= 1 && m <= 12 ? m : null;
            },

            rawSpanW(col) {
                if (!col || col.span == null || typeof col.span !== "object") return null;
                var w = parseInt(col.span.w || 0, 10);
                return w >= 1 && w <= 12 ? w : null;
            },

            // 第 4、5 参可省略（undefined = 保留列上已有的 m/w 档），传 null 表示清除该档。
            writeSpan(col, d, t, m, w) {
                d = Math.min(12, Math.max(1, parseInt(d, 10) || 12));
                t = t == null ? null : Math.min(12, Math.max(1, parseInt(t, 10) || d));
                if (m === undefined) m = this.rawSpanM(col);
                if (w === undefined) w = this.rawSpanW(col);
                m = m == null ? null : Math.min(12, Math.max(1, parseInt(m, 10) || 12));
                w = w == null ? null : Math.min(12, Math.max(1, parseInt(w, 10) || d));
                if (w === d) w = null;
                if ((t === null || t === d) && m === null && w === null) {
                    col.span = d;
                    return;
                }
                var span = { d: d };
                if (t !== null && t !== d) span.t = t;
                if (m !== null) span.m = m;
                if (w !== null) span.w = w;
                col.span = span;
            },

            columnSpan(col) {
                var span = this.rawSpanD(col);
                if (!span) {
                    var s = this.sel;
                    span = s && s.columns && s.columns.length ? Math.floor(12 / Math.max(1, s.columns.length)) : 12;
                }
                return Math.min(12, Math.max(1, span));
            },

            columnSpanT(col) {
                return this.rawSpanT(col);
            },

            columnSpanM(col) {
                return this.rawSpanM(col);
            },

            columnSpanW(col) {
                return this.rawSpanW(col);
            },

            setColumnSpan(span) {
                var col = this.selectedCol();
                if (!col) return;
                this.writeSpan(col, span, this.rawSpanT(col));
                if (this.rawSpanD(col) >= 12) delete col.position;
            },

            // 结构树逐区块标列宽：没存宽度时按这一区块自己的列数平分，余数给前几列（与画布 data-yk-col-span 一致）；
            // columnSpan() 的兜底只看选中的区块，放在树里会标错
            columnSpanIn(section, ci) {
                var columns = section && Array.isArray(section.columns) ? section.columns : [];
                var span = this.rawSpanD(columns[ci]);
                if (!span) {
                    var n = Math.max(1, columns.length);
                    span = Math.floor(12 / n) + (ci < 12 % n ? 1 : 0);
                }
                return Math.min(12, Math.max(1, span));
            },

            // 某设备上这一列前台实际的跨度与来源（2.4.0），规则与 BlockRenderer 一致：
            //   手机：区块里有列设了手机宽度才启用手机栅格，这一列取自己的 m，没有就整行；否则整行堆叠
            //   平板：区块「平板堆叠」时整行；否则 t → 继承桌面
            //   宽屏：w（宽屏档开启时）→ 继承桌面
            //   没存宽度、或宽度合计超过 12：渲染器不用自定义跨度，按列数平分（手机仍整行堆叠）
            //   单列：只有宽度不足整行时才按宽度占位，否则各设备都整行
            // 此前面板比例按钮与结构树只看桌面值：手机预览里两列已满宽，仍显示「1/2」（2.4.0 执行单第 03 项）。
            // source：own 本设备设置 / desktop 继承桌面 / stack 手机默认整行 / tablet_stack 区块平板堆叠 /
            //         equal 按列数平分 / full 单列整行
            effectiveColumnSpan(section, ci, device) {
                var columns = section && Array.isArray(section.columns) ? section.columns : [];
                var col = columns[ci];
                var settings = section && section.settings && typeof section.settings === "object" ? section.settings : {};
                var total = 0, hasCustom = false, hasMobile = false;
                for (var i = 0; i < columns.length; i++) {
                    if (!columns[i] || columns[i].span == null) continue;
                    hasCustom = true;
                    total += this.rawSpanD(columns[i]);
                    if (this.rawSpanM(columns[i]) !== null) hasMobile = true;
                }
                var custom = hasCustom && total > 0 && total <= 12;
                var d = this.rawSpanD(col);
                var t = this.rawSpanT(col);
                var m = this.rawSpanM(col);
                var w = this.wideTierEnabled() ? this.rawSpanW(col) : null;
                var own = function (span) { return { span: span, source: "own" }; };
                var inherit = function (span) { return { span: span, source: "desktop" }; };
                device = device === "wide" || device === "tablet" || device === "mobile" ? device : "desktop";
                if (columns.length <= 1) {
                    if (!(custom && d >= 1 && d < 12)) return { span: 12, source: "full" };
                    if (device === "mobile") return m !== null && m < 12 ? own(m) : { span: 12, source: "stack" };
                    if (device === "tablet") {
                        if (settings.tablet_stack) return { span: 12, source: "tablet_stack" };
                        return t !== null ? own(t) : inherit(d);
                    }
                    if (device === "wide") return w !== null ? own(w) : inherit(d);
                    return own(d);
                }
                if (device === "mobile") {
                    return custom && hasMobile && m !== null ? own(m) : { span: 12, source: "stack" };
                }
                if (device === "tablet" && settings.tablet_stack) return { span: 12, source: "tablet_stack" };
                if (!custom) {
                    // 渲染器按列数出 grid-cols-N（N=2..6）：五列就是真五等分（每列 1/5），不能拆成十二栅格的整数
                    // （3/12、2/12 会显示成 1/4、1/6）。N 超过 6 时没有对应网格类，退成 12 栅格里各占 1 格。
                    // 存了宽度但合计超过 12 时同样按列数平分，不回显存的桌面值。
                    var n = columns.length;
                    return n >= 2 && n <= 6
                        ? { span: 12 / n, source: "equal", fraction: "1/" + n }
                        : { span: 1, source: "equal", fraction: "1/12" };
                }
                var desktop = this.columnSpanIn(section, ci);
                if (device === "tablet") return t !== null ? own(t) : inherit(desktop);
                if (device === "wide") return w !== null ? own(w) : inherit(desktop);
                return own(desktop);
            },

            // 当前预览设备上选中列的实际跨度（面板示意条与说明行用）
            selectedColumnEffective() {
                var s = this.sel;
                if (!s || !Array.isArray(s.columns) || this.selectedCi == null || this.selectedCi < 0) {
                    return { span: 12, source: "full" };
                }
                return this.effectiveColumnSpan(s, this.selectedCi, this.previewDevice);
            },

            columnSpanSourceText(source) {
                var map = runtimeText.colSpanSource || {};
                return map[source] || "";
            },

            // 实际宽度的文字：等分时直接用列数（1/5），其余按十二栅格约分
            effectiveSpanLabel(effective) {
                if (effective && effective.fraction) return effective.fraction;
                var span = Math.min(12, Math.max(1, parseInt(effective && effective.span, 10) || 12));
                return span === 12 ? runtimeText.colFullWidth : this.spanFraction(span);
            },

            effectiveSpanTwelfths(effective) {
                var span = Number(effective && effective.span) || 12;
                return Math.round(span * 100) / 100 + "/12";
            },

            previewDeviceLabel() {
                var key = this.previewDevice;
                var device = (this.devices || []).find(function (item) { return item.key === key; });
                return device ? device.label : "";
            },

            // 面板说明行：「手机 · 满宽 · 未设手机宽度，默认整行堆叠」
            selectedColumnEffectiveText() {
                var effective = this.selectedColumnEffective();
                var parts = [this.previewDeviceLabel(), this.effectiveSpanLabel(effective), this.columnSpanSourceText(effective.source)];
                return parts.filter(function (part) { return part !== ""; }).join(" · ");
            },

            // 结构树：按当前预览设备标实际列宽（桌面视图与此前相同），悬停说明来源
            treeColumnSpanText(section, ci) {
                return this.effectiveSpanLabel(this.effectiveColumnSpan(section, ci, this.previewDevice));
            },

            treeColumnSpanTitle(section, ci) {
                var effective = this.effectiveColumnSpan(section, ci, this.previewDevice);
                var parts = [this.previewDeviceLabel(), this.effectiveSpanTwelfths(effective), this.columnSpanSourceText(effective.source)];
                return parts.filter(function (part) { return part !== ""; }).join(" · ");
            },

            // 只有一列、宽度又不足整行（2.1.0）：渲染器按宽度占位，面板相应给出位置与各设备宽度
            singleColumnNarrow() {
                var s = this.sel;
                if (!s || !Array.isArray(s.columns) || s.columns.length !== 1) return false;
                var d = this.rawSpanD(s.columns[0]);
                return d >= 1 && d < 12;
            },

            columnSizingVisible() {
                var s = this.sel;
                return !!(s && Array.isArray(s.columns) && (s.columns.length > 1 || this.singleColumnNarrow()));
            },

            // 宽度按钮与下拉的文字：3 → "1/4 · 25%"，12 → 「满宽」
            spanFraction(n) {
                n = Math.min(12, Math.max(1, parseInt(n, 10) || 12));
                var a = n, b = 12;
                while (b) { var r = a % b; a = b; b = r; }
                return (n / a) + "/" + (12 / a);
            },

            spanOptionLabel(n) {
                n = Math.min(12, Math.max(1, parseInt(n, 10) || 12));
                if (n === 12) return runtimeText.colFullWidth;
                return this.spanFraction(n) + " · " + Math.round(n / 12 * 100) + "%";
            },

            columnPosition() {
                var col = this.selectedCol();
                return col && (col.position === "center" || col.position === "right") ? col.position : "left";
            },

            setColumnPosition(position) {
                var col = this.selectedCol();
                if (!col) return;
                if (position === "center" || position === "right") col.position = position;
                else delete col.position;
            },

            // 列的最小高度 px（2.1.0）：面板填写或画布拖底边；空 / 0 不落盘
            setColumnMinHeight(value) {
                var col = this.selectedCol();
                if (!col) return;
                var px = parseInt(value, 10);
                if (Number.isInteger(px) && px > 0) col.min_height = Math.min(1200, px);
                else delete col.min_height;
            },

            setColumnSpanT(t) {
                var col = this.selectedCol();
                if (!col) return;
                this.writeSpan(col, this.columnSpan(col), t === "" ? null : t);
            },

            setColumnSpanM(m) {
                var col = this.selectedCol();
                if (!col) return;
                this.writeSpan(col, this.columnSpan(col), this.rawSpanT(col), m === "" ? null : m);
            },

            setColumnSpanW(w) {
                var col = this.selectedCol();
                if (!col) return;
                this.writeSpan(col, this.columnSpan(col), this.rawSpanT(col), undefined, w === "" ? null : w);
            },
