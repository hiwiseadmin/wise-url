# 配方：切换按钮

交互顺序固定：**预演 → 展示影响面 → 确认 → 执行 → 可回滚**。服务端强制，跳步会被拒。

## 按钮

```html
<div class="d-flex gap-2">
    <button class="btn btn-outline-primary btn-sm" type="button" id="btn-switch" data-target="4">
        切换 URL 方案
    </button>
    <button class="btn btn-outline-secondary btn-sm" type="button" id="btn-rollback">
        回滚
    </button>
</div>
```

## JS

```js
import { createUrlApi } from '/statics/plugins/wise-url/js/url-api.js';

const api = createUrlApi();
const ctx = { app: 'wisecms', prefix: '/cms/', host: '' };

/* ---------- 切换 ---------- */

async function switchTo(targetSchemeId) {
    // 1. 预演
    let report;
    try {
        report = await api.previewSwitch({ ...ctx, targetSchemeId });
    } catch (error) {
        return toast(`${error.code}: ${error.message}`);
    }

    // 2. 规则有错直接拦（服务端也不会签发 token）
    if (report.errors && report.errors.length) {
        return toast('规则校验未通过：\n' + report.errors.join('\n'));
    }

    // 3. 影响面确认
    const lines = [
        `目标方案：#${report.target_scheme_id}（当前 #${report.from_scheme_id}）`,
        `受影响实体（估算）：${report.affected}`,
        '',
        ...report.rule_diff.map(
            (d) => `${d.type}/${d.variant}: ${d.from || '(无)'} → ${d.to || '(移除)'}`
        ),
    ];

    if (!window.confirm(lines.join('\n'))) {
        return;
    }

    // 4. 执行：token 必须来自本次预演
    try {
        const result = await api.switchScheme({
            ...ctx,
            targetSchemeId,
            token: report.confirm_token,
        });
        toast(`切换完成（${result.duration_ms}ms）`);
    } catch (error) {
        if (error.code === 'URL_CONFIRM_REQUIRED') {
            toast('确认令牌已过期，请重新预演');
            return;
        }
        toast(`${error.code}: ${error.message}`);
    }
}

/* ---------- 回滚 ---------- */

async function rollback() {
    if (!window.confirm('回滚到上一个方案？')) {
        return;
    }

    try {
        const result = await api.rollback(ctx);
        toast(`已回滚到 #${result.to_scheme_id}`);
    } catch (error) {
        toast(`${error.code}: ${error.message}`);
    }
}

/* ---------- 绑定 ---------- */

document.querySelector('#btn-switch').addEventListener('click', (event) => {
    switchTo(Number(event.currentTarget.dataset.target));
});

document.querySelector('#btn-rollback').addEventListener('click', rollback);

/* toast：用你项目已有的提示组件替换 */
function toast(message) {
    console.log(message);
}
```

## BS5 弹窗版本（可选）

把 `window.confirm` 换成 modal，内容结构：

```html
<div class="modal fade" id="switch-modal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">确认切换 URL 方案</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-warning py-2 small" id="switch-summary"></div>
                <table class="table table-sm small">
                    <thead>
                        <tr><th>类型</th><th>变体</th><th>原规则</th><th>新规则</th></tr>
                    </thead>
                    <tbody id="switch-diff"></tbody>
                </table>
            </div>
            <div class="modal-footer">
                <button class="btn btn-secondary btn-sm" data-bs-dismiss="modal">取消</button>
                <button class="btn btn-primary btn-sm" id="switch-confirm">确认切换</button>
            </div>
        </div>
    </div>
</div>
```

把 `confirm_token` 存在闭包或 `dataset` 中，`#switch-confirm` 点击时带着它调 `switchScheme`。

## 为什么不能省掉预演

| 风险 | 服务端如何拦 |
|---|---|
| 直接调 switch | 无 token → `URL_CONFIRM_REQUIRED`（HTTP 的 force 参数被忽略；仅 CLI 非协程 `--force` 可应急，且仍校验规则、归属并记审计） |
| 拿别的上下文 token | token 绑定 `app + site + prefix + target` |
| 拿十分钟前的 token | 过期即失效 |
| 规则有冲突 | 预演阶段 `can_switch=false`，不发 token |
| 并发两人同时切 | 事务 + 行锁，后者排队 |

## 失败时的用户体验建议

| code | 提示 |
|---|---|
| `URL_CONFIRM_REQUIRED` | 确认已过期，请重新预演 |
| `URL_SCOPE_DENIED` | 该前缀属于其他应用，无权切换 |
| `URL_SCHEME_MISSING` | 方案不存在或未绑定前缀 |
| `URL_RULE_INVALID` | 逐条展示 `data.errors` |
