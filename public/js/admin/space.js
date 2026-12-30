/**
 * wise-url 控制台：URL 空间管理
 *
 * 由包内视图 view/admin/space/index.html 以经典 script 引入
 * （经 wise:vendor:publish 发布到 /statics/plugins/wise-url/js/admin/space.js）。
 *
 * 请求优先走框架壳的 Wise.util.http.post（自带 CSRF 与统一响应拦截），
 * 不可用时退化为原生 fetch（同样带 csrf-token 头）。
 *
 * 「插件」与「初始方案」两个字段用 ws-select（wise-bundle 全局装载，
 * 见 window.WsSelect）：候选只来自后端下发的已安装插件 / 内置方案，
 * 副标题展示状态与版本；组件缺失时退化为原生 select（不静默失效）。
 */
(function () {
    'use strict';

    var BASE = '/admin/url/space';

    var state = {
        rows: [],
        hostOptions: [],
        // [{ident, title, version, installed, enabled}]
        apps: [],
        // [{id, label, owner, version, mode, suffix, rule_count}]
        presets: [],
        defaultPreset: 'system.html',
        enable: false
    };

    var ERROR_TEXT = {
        URL_SPACE_TAKEN: '该域名 + 前缀已被其它空间占用',
        URL_SPACE_CONFLICT: '根空间独占该域名，或空间状态冲突',
        URL_HOST_NOT_ALLOWED: '域名不在白名单或格式不合法',
        URL_PREFIX_RESERVED: '前缀属于系统保留路径（仅未绑定域名时受限，填域名后可用）',
        URL_CANONICAL_REQUIRED: '规范域必须绑定具体域名',
        URL_NOT_FOUND: '空间不存在'
    };

    // ── 基础工具 ────────────────────────────────────────────────

    function esc(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function csrf() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function parse(res) {
        if (!res || typeof res.code === 'undefined') {
            throw new Error('响应格式异常');
        }
        if (res.code !== 0) {
            var err = new Error(res.msg || '操作失败');
            err.payload = res.data || {};
            throw err;
        }
        return res;
    }

    function post(url, data) {
        if (window.Wise && window.Wise.util && window.Wise.util.http && window.Wise.util.http.post) {
            return window.Wise.util.http.post(url, data || {}, { interceptor: false }).then(parse);
        }

        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf()
            },
            body: JSON.stringify(data || {})
        }).then(function (r) { return r.json(); }).then(parse);
    }

    function get(url) {
        return fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': csrf() }
        }).then(function (r) { return r.json(); }).then(parse);
    }

    function toast(msg, type) {
        if (window.Wise && window.Wise.ui && typeof window.Wise.ui.toast === 'function') {
            window.Wise.ui.toast(msg, type || 'info');
            return;
        }

        var box = document.createElement('div');
        box.className = 'alert alert-' + (type === 'danger' ? 'danger' : (type === 'success' ? 'success' : 'info'))
            + ' position-fixed top-0 start-50 translate-middle-x mt-3';
        box.style.zIndex = 20000;
        box.textContent = msg;
        document.body.appendChild(box);
        setTimeout(function () { box.remove(); }, 2800);
    }

    /**
     * 统一弹层入口（禁用原生 alert / confirm）
     *
     * 走框架壳的 Wise.ui.dialog：内部用 ws-layer 在顶层窗口出具，
     * 样式、层级、焦点与后台其它页面一致；原生弹窗会被浏览器当成
     * 「页面阻塞」拦截，且长文案里 \n 不换行，很割裂。
     */
    function uiDialog() {
        return (window.Wise && window.Wise.ui && window.Wise.ui.dialog) || null;
    }

    /**
     * 提示框（html 允许，调用方自行 esc）
     */
    function alertDialog(html, title) {
        var dialog = uiDialog();
        if (dialog && typeof dialog.alert === 'function') {
            dialog.alert(html, { title: title || '提示' });
            return;
        }

        // 兜底也不回落到 window.alert：去掉标签后走页面 toast
        toast(String(html).replace(/<[^>]+>/g, ' '), 'warning');
    }

    /**
     * 确认框（Promise<boolean>）
     *
     * 拿不到弹层组件时返回 false 并提示刷新，绝不静默执行危险操作。
     */
    function confirmDialog(message, title) {
        var dialog = uiDialog();
        if (dialog && typeof dialog.confirm === 'function') {
            return dialog.confirm(message, { title: title || '确认操作' });
        }

        toast('弹层组件未加载，请刷新页面后重试', 'danger');
        return Promise.resolve(false);
    }

    /**
     * 多条告警 → 列表 HTML（单条直接返回文本）
     */
    function warningsHtml(list) {
        if (!list || !list.length) {
            return '';
        }
        if (list.length === 1) {
            return esc(list[0]);
        }

        return '<ul class="mb-0 ps-3">' + list.map(function (item) {
            return '<li>' + esc(item) + '</li>';
        }).join('') + '</ul>';
    }

    function value(id) {
        var el = document.getElementById(id);
        return el ? String(el.value || '').trim() : '';
    }

    // ── 数据加载 ────────────────────────────────────────────────

    function load() {
        get(BASE + '/spaces').then(function (res) {
            var data = res.data || {};
            state.rows = data.list || [];
            state.hostOptions = data.host_options || [];
            state.apps = data.apps || [];
            state.presets = data.presets || [];
            state.defaultPreset = data.default_preset || 'system.html';
            state.enable = !!data.space_enable;

            renderAlert();
            renderHostOptions();
            appField.sync(appOptionItems());
            presetField.sync(presetOptionItems());
            renderRows();
        }).catch(function (err) {
            toast(err.message || '加载失败', 'danger');
        });
    }

    function renderAlert() {
        var box = document.getElementById('url-space-alert');
        if (!box) {
            return;
        }

        box.innerHTML = state.enable ? '' :
            '<div class="alert alert-warning d-flex align-items-center gap-2">'
            + '<i class="bi bi-exclamation-triangle"></i>'
            + '<div>空间能力当前未启用（<code>wise-url.space.enable=false</code>）：本页仍可配置，但前台不会按空间解析。</div>'
            + '</div>';
    }

    function renderHostOptions() {
        var hosts = document.getElementById('space-host-options');
        if (hosts) {
            hosts.innerHTML = state.hostOptions.map(function (host) {
                return '<option value="' + esc(host) + '"></option>';
            }).join('');
        }
    }

    // ── 下拉字段（ws-select）──────────────────────────────────────
    //
    // 「插件」与「初始方案」共用同一套构建逻辑：组件由 wise-bundle 以 ESM
    // 装载，本脚本是经典 defer，加载时序难以保证，故首次用到时再建；
    // 组件缺失时退化为原生 select 并打印警告（不静默失效）。

    function nativeOptionsMarkup(items) {
        return items.map(function (opt) {
            var text = opt.secondary ? (opt.label + '（' + opt.secondary + '）') : opt.label;

            return '<option value="' + esc(opt.value) + '"' + (opt.disabled ? ' disabled' : '') + '>'
                + esc(text) + '</option>';
        }).join('');
    }

    /**
     * 懒初始化的下拉字段。
     *
     * @param {string} hostId    ws-select 容器 id（视图里的 div）
     * @param {string} nativeId  降级用原生 select 的 id
     * @param {Object} settings  ws-select 配置
     */
    function SelectField(hostId, nativeId, settings) {
        this.hostId = hostId;
        this.nativeId = nativeId;
        this.settings = settings || {};
        this.instance = null;
    }

    /** 构建（幂等）并刷新候选 */
    SelectField.prototype.sync = function (items) {
        var host = document.getElementById(this.hostId);
        if (!host) {
            return;
        }

        var native = document.getElementById(this.nativeId);
        if (native) {
            // 重建下拉会丢掉当前选择，先存后还（读值前也会走到这里）
            var keep = native.value;
            native.innerHTML = nativeOptionsMarkup(items);
            native.value = keep || '';
            return;
        }

        if (window.WsSelect && window.jQuery) {
            if (!this.instance) {
                window.jQuery(host).wsSelect(window.jQuery.extend({ options: items }, this.settings));
                this.instance = window.jQuery(host).data('wsSelect') || null;
            } else {
                this.instance.updateOptions(items);
            }

            if (this.instance) {
                return;
            }
        }

        if (window.console && window.console.warn) {
            window.console.warn('[wise-url] ws-select 未就绪，' + this.hostId + ' 已退化为原生 select');
        }

        host.innerHTML = '<select class="form-select" id="' + this.nativeId + '">'
            + nativeOptionsMarkup(items) + '</select>';
    };

    SelectField.prototype.setValue = function (value) {
        var next = value === null || value === undefined ? '' : String(value);

        if (this.instance) {
            this.instance.setValue(next === '' ? null : next);
            return;
        }

        var native = document.getElementById(this.nativeId);
        if (native) {
            native.value = next;
        }
    };

    SelectField.prototype.getValue = function () {
        if (this.instance) {
            var current = this.instance.getValue();

            return current === null || current === undefined ? '' : String(current);
        }

        var native = document.getElementById(this.nativeId);

        return native ? String(native.value || '').trim() : '';
    };

    SelectField.prototype.setDisabled = function (disabled) {
        var flag = !!disabled;

        if (this.instance) {
            if (flag) {
                this.instance.disable();
            } else {
                this.instance.enable();
            }

            return;
        }

        var native = document.getElementById(this.nativeId);
        if (native) {
            native.disabled = flag;
        }
    };

    var appField = new SelectField('space-app-select', 'space-app-native', {
        searchable: true,
        // 副标题独占一行，作为「是否启用」的标记位
        secondaryColumn: true,
        // 空间必须归属某个插件，不提供「清空」
        allowClear: false,
        clearable: false,
        placeholder: '请选择插件'
    });

    var presetField = new SelectField('space-preset-select', 'space-preset-native', {
        searchable: false,
        // 副标题独占一行：方案 id 与规则条数
        secondaryColumn: true,
        allowClear: false,
        clearable: false,
        placeholder: '请选择初始方案'
    });

    /**
     * 后端下发的插件条目 → 选项。
     *
     * 副标题承载「启用状态 · 版本 · 标识」：
     * 是否启用是选空间时最需要看的信息，不能只看标题。
     */
    function appOptionItems() {
        return state.apps.map(function (item) {
            // 兼容旧响应（纯标识字符串数组）
            if (!item || typeof item !== 'object') {
                return {
                    value: String(item),
                    label: String(item),
                    secondary: '未知插件'
                };
            }

            var installed = item.installed !== false;
            var meta = [];

            meta.push(installed ? (item.enabled ? '已启用' : '未启用') : '未检测到安装');
            if (item.version) {
                meta.push('v' + item.version);
            }
            meta.push(item.ident);

            return {
                value: item.ident,
                label: item.title || item.ident,
                secondary: meta.join(' · '),
                icon: !installed
                    ? 'bi bi-question-circle'
                    : (item.enabled ? 'bi bi-puzzle' : 'bi bi-pause-circle'),
                // 未安装的只在编辑历史空间时占位，不可被重新选中
                disabled: !installed
            };
        });
    }

    /**
     * 内置方案条目 → 选项。
     *
     * 副标题承载「id · 版本 · 规则条数」：id 才是提交给后端、并记录到
     * `source_preset` 的稳定键，label 只是给人看的。
     */
    function presetOptionItems() {
        return state.presets.map(function (item) {
            if (!item || typeof item !== 'object') {
                return {
                    value: String(item),
                    label: String(item),
                    secondary: '内置方案'
                };
            }

            var meta = [item.id];

            if (item.version) {
                meta.push('v' + item.version);
            }
            if (item.rule_count) {
                meta.push(item.rule_count + ' 类规则');
            }
            if (item.suffix) {
                meta.push('后缀 ' + item.suffix);
            }

            return {
                value: item.id,
                label: item.label || item.id,
                secondary: meta.join(' · '),
                icon: 'bi bi-diagram-3'
            };
        });
    }

    /**
     * 新建时的默认方案：`wise-url.space.default_preset`；
     * 该 id 若不在候选里（配置写错 / 方案未注册），退回第一条候选，
     * 避免下拉空白却提交出一个后端不认识的 preset。
     */
    function defaultPresetId(items) {
        var hit = items.filter(function (opt) {
            return opt.value === state.defaultPreset;
        })[0];

        if (hit) {
            return hit.value;
        }

        return items.length ? items[0].value : '';
    }

    function renderRows() {
        var tbody = document.getElementById('space-rows');
        if (!tbody) {
            return;
        }

        if (!state.rows.length) {
            tbody.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4">还没有空间，点击右上角「新增空间」开始。</td></tr>';
            return;
        }

        tbody.innerHTML = state.rows.map(function (row) {
            return '<tr>'
                + '<td>' + esc(row.id) + '</td>'
                + '<td><code>' + esc(row.host || '*') + '</code></td>'
                + '<td><code>' + esc(row.prefix) + '</code></td>'
                + '<td>' + esc(row.app) + '</td>'
                + '<td>' + esc(row.site_id) + '</td>'
                + '<td>' + (row.canonical ? '<span class="badge bg-info text-dark">是</span>' : '<span class="text-muted">—</span>') + '</td>'
                + '<td>' + (row.status
                    ? '<span class="badge bg-success">启用</span>'
                    : '<span class="badge bg-secondary">停用</span>') + '</td>'
                + '<td>' + esc(row.active_scheme_id || '—') + '</td>'
                + '<td class="text-end">'
                + '<button type="button" class="btn btn-sm btn-outline-primary me-1" data-edit="' + esc(row.id) + '">编辑</button>'
                + '<button type="button" class="btn btn-sm btn-outline-danger" data-del="' + esc(row.id) + '" data-scheme="' + esc(row.active_scheme_id || 0) + '">删除</button>'
                + '</td>'
                + '</tr>';
        }).join('');
    }

    // ── 表单 ────────────────────────────────────────────────────

    function openForm(row) {
        document.getElementById('space-id').value = row ? row.id : 0;
        document.getElementById('space-host').value = row ? row.host : '';
        document.getElementById('space-prefix').value = row ? row.prefix : '/';
        document.getElementById('space-site-id').value = row ? row.site_id : 1;
        document.getElementById('space-canonical').value = row && row.canonical ? '1' : '0';
        setStatus(row && row.status === 0 ? 0 : 1);

        // 插件下拉：先刷新候选（列表可能刚刚重载），再回填当前值
        appField.sync(appOptionItems());
        appField.setValue(row ? row.app : '');

        // 初始方案只在新建时写入（SpaceService::update 不读 preset）
        var presets = presetOptionItems();
        presetField.sync(presets);
        presetField.setValue(row ? '' : defaultPresetId(presets));
        presetField.setDisabled(!!row);

        document.getElementById('space-modal-title').textContent = row ? ('编辑空间 #' + row.id) : '新增空间';

        hideFormError();

        document.getElementById('space-modal').style.display = 'block';
    }

    function setStatus(status) {
        var id = String(status) === '0' ? 'space-status-0' : 'space-status-1';
        var el = document.getElementById(id);
        if (el) {
            el.checked = true;
        }
    }

    function getStatus() {
        var el = document.querySelector('input[name="space-status"]:checked');
        return el ? parseInt(el.value, 10) : 1;
    }

    function hideFormError() {
        var box = document.getElementById('space-form-error');
        if (!box) {
            return;
        }

        box.style.display = 'none';
        box.textContent = '';
    }

    function showFormError(text) {
        var box = document.getElementById('space-form-error');
        if (!box) {
            toast(text, 'danger');
            return;
        }

        box.textContent = text;
        box.style.display = 'block';
    }

    function closeForm() {
        document.getElementById('space-modal').style.display = 'none';
    }

    function save() {
        var id = parseInt(value('space-id') || '0', 10);
        var app = appField.getValue();

        // 后端也会拦（SpaceValidator），这里先拦一次避免白跑一趟请求
        if (app === '') {
            showFormError('请选择插件');
            return;
        }

        var payload = {
            id: id,
            host: value('space-host'),
            prefix: value('space-prefix') || '/',
            app: app,
            site_id: parseInt(value('space-site-id') || '0', 10),
            canonical: parseInt(value('space-canonical') || '0', 10),
            status: getStatus()
        };

        if (id === 0) {
            var preset = presetField.getValue();

            // 空值让后端按 wise-url.space.default_preset 回落
            if (preset !== '') {
                payload.preset = preset;
            }
        }

        post(BASE + '/save', payload).then(function (res) {
            closeForm();
            toast('已保存', 'success');

            var warnings = (res.data && res.data.warnings) || [];
            if (warnings.length) {
                alertDialog(warningsHtml(warnings), '保存成功，但有以下提醒');
            }

            load();
        }).catch(function (err) {
            var code = err.payload && (err.payload.code || err.payload.error_code);
            // 优先用后端返回的具体原因（如「站点 %d 的 %s 已有...」），
            // 错误码文案只作兜底：同一错误码可能来自多条不同校验规则，泛化提示会误导排查。
            showFormError(err.message || ERROR_TEXT[code] || '保存失败');
        });
    }

    function remove(row) {
        var tip = row.schemeId > 0
            ? '该空间已绑定方案，删除后将失去前台入口。确认强制删除？'
            : '确认删除该空间？';

        confirmDialog(tip, '删除空间').then(function (ok) {
            if (!ok) {
                return;
            }

            return post(BASE + '/delete', {
                id: row.id,
                force: row.schemeId > 0 ? 1 : 0
            }).then(function () {
                toast('已删除', 'success');
                load();
            }).catch(function (err) {
                var code = err.payload && (err.payload.code || err.payload.error_code);
                toast(err.message || ERROR_TEXT[code] || '删除失败', 'danger');
            });
        });
    }

    // ── 事件绑定 ────────────────────────────────────────────────

    document.addEventListener('DOMContentLoaded', function () {
        document.getElementById('btn-refresh').addEventListener('click', load);
        document.getElementById('btn-create').addEventListener('click', function () { openForm(null); });
        document.getElementById('space-save').addEventListener('click', save);

        document.querySelectorAll('[data-space-close]').forEach(function (btn) {
            btn.addEventListener('click', closeForm);
        });

        document.getElementById('space-rows').addEventListener('click', function (event) {
            var edit = event.target.closest('[data-edit]');
            if (edit) {
                var id = parseInt(edit.getAttribute('data-edit'), 10);
                var row = state.rows.filter(function (item) { return item.id === id; })[0];
                if (row) {
                    openForm(row);
                }
                return;
            }

            var del = event.target.closest('[data-del]');
            if (del) {
                remove({
                    id: parseInt(del.getAttribute('data-del'), 10),
                    schemeId: parseInt(del.getAttribute('data-scheme') || '0', 10)
                });
            }
        });

        load();
    });
})();
