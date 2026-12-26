/**
 * wise-url API 客户端
 *
 * 只做请求封装与错误归一，不做任何 UI 决策（不弹提示、不改样式）。
 * 无第三方依赖，ES Module。
 *
 * 端点约定（包不提供控制器，消费方自建控制器时对齐路径，或用 base 覆盖）：
 *
 *   所有上下文参数统一包含 app / site_id / prefix / host（host 空串=主域名空间）
 *
 *   GET  {base}/preview            ?app&site_id&prefix&host&type&id
 *   GET  {base}/presets            ?app&site_id&prefix&host
 *   GET  {base}/rules              ?app&site_id&prefix&host&scheme_id
 *   GET  {base}/diagnose           ?app&site_id&prefix&host
 *   POST {base}/rule/check         {app,site_id,prefix,host,type,pattern}
 *   POST {base}/scheme/rules       {app,site_id,prefix,host,scheme_id,rules}
 *   POST {base}/scheme/preview     {app,site_id,prefix,host,target_scheme_id}
 *   POST {base}/scheme/switch      {app,site_id,prefix,host,target_scheme_id,token}
 *   POST {base}/scheme/rollback    {app,site_id,prefix,host}
 *   POST {base}/alias              {app,site_id,prefix,host,type,id,path}
 *
 * 写请求自动读取页面 `<meta name="csrf-token">` 注入 `X-CSRF-TOKEN`（可用 headers 覆盖）。
 *
 * 统一响应：{ok:boolean, code:string, message:string, data:object}
 */

const DEFAULTS = {
    base: '/admin/url/api',
    timeout: 10000,
    headers: {},
};

/**
 * 业务错误：携带 code / data，供调用方决定如何提示
 */
export class UrlApiError extends Error {
    constructor(code, message, data = null, status = 0) {
        super(message || code);
        this.name = 'UrlApiError';
        this.code = code;
        this.data = data;
        this.status = status;
    }
}

function currentOrigin() {
    if (typeof window !== 'undefined' && window.location && window.location.origin) {
        return window.location.origin;
    }
    return 'http://localhost';
}

function defaultCsrfHeaders() {
    if (typeof document === 'undefined' || !document || typeof document.querySelector !== 'function') {
        return {};
    }

    const meta = document.querySelector('meta[name="csrf-token"]');
    const token = meta && typeof meta.getAttribute === 'function' ? meta.getAttribute('content') : '';

    return token ? { 'X-CSRF-TOKEN': token } : {};
}

function buildQuery(params) {
    const search = new URLSearchParams();

    Object.keys(params || {}).forEach((key) => {
        const value = params[key];
        if (value === undefined || value === null || value === '') {
            return;
        }
        search.set(key, String(value));
    });

    const query = search.toString();
    return query === '' ? '' : '?' + query;
}

/**
 * @param {object} [options]
 * @param {string} [options.base]      端点前缀
 * @param {number} [options.timeout]   超时毫秒
 * @param {object} [options.headers]   额外请求头（如 CSRF token）
 * @param {Function} [options.fetchImpl] 自定义 fetch（测试用）
 */
export function createUrlApi(options = {}) {
    const config = Object.assign({}, DEFAULTS, options);
    const doFetch = config.fetchImpl || (typeof fetch === 'function' ? fetch.bind(null) : null);

    if (!doFetch) {
        throw new Error('当前环境没有 fetch，请传入 options.fetchImpl');
    }

    async function request(path, { method = 'GET', query = null, body = null } = {}) {
        const url = new URL(config.base + path + buildQuery(query), currentOrigin());
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        const timer = controller && config.timeout > 0
            ? setTimeout(() => controller.abort(), config.timeout)
            : null;

        const headers = Object.assign(
            { Accept: 'application/json' },
            body !== null ? { 'Content-Type': 'application/json' } : {},
            defaultCsrfHeaders(),
            config.headers
        );

        let response;
        try {
            response = await doFetch(url.toString(), {
                method,
                headers,
                credentials: 'same-origin',
                body: body !== null ? JSON.stringify(body) : undefined,
                signal: controller ? controller.signal : undefined,
            });
        } catch (error) {
            throw new UrlApiError('URL_NETWORK_ERROR', error && error.message ? error.message : '网络请求失败');
        } finally {
            if (timer) {
                clearTimeout(timer);
            }
        }

        const payload = await response.json().catch(() => null);

        if (!payload || typeof payload !== 'object') {
            throw new UrlApiError('URL_BAD_RESPONSE', '响应不是合法 JSON', null, response.status);
        }

        if (response.ok === false || payload.ok === false) {
            throw new UrlApiError(
                payload.code || 'URL_HTTP_' + response.status,
                payload.message || '请求失败',
                payload.data || null,
                response.status
            );
        }

        return payload.data === undefined ? payload : payload.data;
    }

    const ctxQuery = ({ app = '', siteId = 0, prefix = '/', host = '' }) => ({
        app,
        site_id: siteId,
        prefix,
        host,
    });

    const ctxBody = ({ app = '', siteId = 0, prefix = '/', host = '' }) => ({
        app,
        site_id: siteId,
        prefix,
        host,
    });

    return {
        /** 实体 URL 预览：{ url, path, status } */
        preview({ app = '', siteId = 0, prefix = '/', host = '', type, id }) {
            return request('/preview', { query: Object.assign(ctxQuery({ app, siteId, prefix, host }), { type, id }) });
        },

        /** 可用内置方案列表 */
        presets({ app = '', siteId = 0, prefix = '/', host = '' } = {}) {
            return request('/presets', { query: ctxQuery({ app, siteId, prefix, host }) });
        },

        /** 当前方案规则 */
        rules({ app = '', siteId = 0, prefix = '/', host = '', schemeId = 0 } = {}) {
            return request('/rules', {
                query: Object.assign(ctxQuery({ app, siteId, prefix, host }), { scheme_id: schemeId }),
            });
        },

        /** 单条规则校验（未知 token / 字符类冲突 / 形状冲突） */
        checkRule({ app = '', siteId = 0, prefix = '/', host = '', type = 'content', pattern = '' }) {
            return request('/rule/check', {
                method: 'POST',
                body: Object.assign(ctxBody({ app, siteId, prefix, host }), { type, pattern }),
            });
        },

        /** 保存方案规则（服务端会先校验再落库） */
        saveRules({ app = '', siteId = 0, prefix = '/', host = '', schemeId, rules }) {
            return request('/scheme/rules', {
                method: 'POST',
                body: Object.assign(ctxBody({ app, siteId, prefix, host }), {
                    scheme_id: schemeId,
                    rules,
                }),
            });
        },

        /** 切换预演：{ rule_diff, affected, errors, warnings, can_switch, confirm_token } */
        previewSwitch({ app = '', siteId = 0, prefix = '/', host = '', targetSchemeId }) {
            return request('/scheme/preview', {
                method: 'POST',
                body: Object.assign(ctxBody({ app, siteId, prefix, host }), { target_scheme_id: targetSchemeId }),
            });
        },

        /** 执行切换（token 来自预演；force 已从 HTTP/前端契约移除） */
        switchScheme({ app = '', siteId = 0, prefix = '/', host = '', targetSchemeId, token = '' }) {
            return request('/scheme/switch', {
                method: 'POST',
                body: Object.assign(ctxBody({ app, siteId, prefix, host }), {
                    target_scheme_id: targetSchemeId,
                    token,
                }),
            });
        },

        /** 回滚到上一方案 */
        rollback({ app = '', siteId = 0, prefix = '/', host = '' } = {}) {
            return request('/scheme/rollback', { method: 'POST', body: ctxBody({ app, siteId, prefix, host }) });
        },

        /** 保存手工别名 */
        alias({ app = '', siteId = 0, prefix = '/', host = '', type, id, path }) {
            return request('/alias', {
                method: 'POST',
                body: Object.assign(ctxBody({ app, siteId, prefix, host }), { type, id, path }),
            });
        },

        /** 诊断 */
        diagnose({ app = '', siteId = 0, prefix = '/', host = '' } = {}) {
            return request('/diagnose', { query: ctxQuery({ app, siteId, prefix, host }) });
        },
    };
}
