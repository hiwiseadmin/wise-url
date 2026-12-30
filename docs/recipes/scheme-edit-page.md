# 配方：方案编辑页

BS5 结构；换 Tailwind / 自研 UI 只需替换 class，JS 逻辑不变。

## 布局

| 区域 | 内容 |
|---|---|
| 左列 | 每类型一行规则输入 |
| 右列 | 该行校验结果 + 本地样例预览（近似值） |
| 底部 | 保存 + 整体提示 |

## 页面

```html
<div class="container-fluid py-3" id="scheme-editor"
     data-app="wisecms"
     data-prefix="/cms/"
     data-host=""
     data-scheme-id="3">

    <div class="row g-3">
        <div class="col-12 col-lg-7">
            <div id="rule-rows"></div>

            <div class="d-flex align-items-center gap-2 mt-3">
                <button class="btn btn-primary btn-sm" id="btn-save" type="button">保存</button>
                <span class="small text-muted" id="save-hint"></span>
            </div>
        </div>

        <div class="col-12 col-lg-5">
            <div class="card">
                <div class="card-header py-2 small text-muted">样例预览（本地近似）</div>
                <div class="card-body p-2 small" id="sample-preview"></div>
            </div>
        </div>
    </div>
</div>
```

## JS

```js
import { createUrlApi } from '/statics/plugins/wise-url/js/url-api.js';

const api = createUrlApi();
const root = document.querySelector('#scheme-editor');

const ctx = { app: root.dataset.app, prefix: root.dataset.prefix, host: root.dataset.host || '' };
const schemeId = Number(root.dataset.schemeId);

const TYPES = ['content', 'category', 'tag', 'page'];

// 本地样例 token：只用于即时反馈，真实 URL 以 /preview 为准
const SAMPLES = {
    id: '12', catid: '3', slug: 'hello', alias: 'hello', tag: 'php',
    catdir: 'news/tech', year: '2026', month: '05', day: '09', page: '1',
};

const rules = {};

/* ---------- 渲染行 ---------- */

function row(type) {
    return `
    <div class="mb-3" data-type="${type}">
        <label class="form-label small text-muted mb-1">${type}</label>
        <input type="text" class="form-control form-control-sm" data-rule="${type}">
        <div class="form-text" data-hint="${type}"></div>
        <div class="small mt-1" data-sample="${type}"></div>
    </div>`;
}

document.querySelector('#rule-rows').innerHTML = TYPES.map(row).join('');

/* ---------- 本地样例预览 ---------- */

function sampleOf(pattern, page) {
    if (!pattern) return '';

    const half = pattern.includes('|') ? pattern.split('|')[page > 1 ? 1 : 0] : pattern;

    return '/' + half
        .replace(/\{suffix\}/g, '')
        .replace(/\{(\w+)\}/g, (_, token) => SAMPLES[token] ?? '')
        .replace(/^\/+|\/+$/g, '')
        .replace(/\/{2,}/g, '/');
}

function refreshSample(type) {
    const page2 = document.querySelector(`[data-sample="${type}"]`);
    page2.textContent = [1, 2]
        .map((page) => `第 ${page} 页：${sampleOf(rules[type], page)}`)
        .join(' ｜ ');
}

/* ---------- 实时校验 ---------- */

const timers = {};

function scheduleCheck(type) {
    clearTimeout(timers[type]);

    timers[type] = setTimeout(async () => {
        const hint = document.querySelector(`[data-hint="${type}"]`);
        const input = document.querySelector(`[data-rule="${type}"]`);

        if (!rules[type]) {
            input.classList.remove('is-invalid', 'is-valid');
            hint.textContent = '';
            return;
        }

        try {
            await api.checkRule({ ...ctx, type, pattern: rules[type] });
            input.classList.remove('is-invalid');
            input.classList.add('is-valid');
            hint.textContent = '';
        } catch (error) {
            input.classList.remove('is-valid');
            input.classList.add('is-invalid');
            hint.textContent = (error.data && error.data.errors ? error.data.errors : [error.message]).join('；');
        }
    }, 300);
}

/* ---------- 事件绑定 ---------- */

document.querySelector('#rule-rows').addEventListener('input', (event) => {
    const type = event.target.dataset.rule;
    if (!type) return;

    rules[type] = event.target.value.trim();
    refreshSample(type);
    scheduleCheck(type);
});

/* ---------- 初始化与保存 ---------- */

async function load() {
    const data = await api.rules({ ...ctx, schemeId });

    Object.entries(data.rules || {}).forEach(([type, variants]) => {
        // 已拆分的 list/archive 还原成 `|` 写法
        rules[type] = variants.archive
            ? `${variants.list || ''}|${variants.archive}`
            : (variants.detail || variants.list || '');
    });

    TYPES.forEach((type) => {
        const input = document.querySelector(`[data-rule="${type}"]`);
        input.value = rules[type] || '';
        refreshSample(type);
    });
}

document.querySelector('#btn-save').addEventListener('click', async () => {
    const hint = document.querySelector('#save-hint');

    try {
        await api.saveRules({ ...ctx, schemeId, rules });
        hint.textContent = '已保存';
        hint.className = 'small text-success';
    } catch (error) {
        const errors = error.data && error.data.errors ? error.data.errors : [error.message];
        hint.textContent = errors.join('；');
        hint.className = 'small text-danger';
    }
});

load();
```

## 要点

| 项 | 说明 |
|---|---|
| 本地预览是**近似值** | 只做 token 替换，真实 URL 由 `/preview` 用真实实体计算 |
| 校验必须走服务端 | 形状冲突、前缀重复只有服务端能判断 |
| 保存由服务端再校验一次 | `updateRules` 内部会重跑 `validateRules`，前端校验只是提前反馈 |
| `list` / `archive` 还原 | 后端存两行，UI 用 `list\|archive` 一条输入还原 |
| 多域名空间 | `ctx` 必须带 `host`（留空=主域名空间），与控制器 `UrlContext` 同口径 |
| CSRF | `createUrlApi()` 默认读取页面 `<meta name="csrf-token">` 注入 `X-CSRF-TOKEN` |
