/**
 * JS 冒烟测试（零依赖，node 直接运行）
 *
 *   node tests/js/smoke.mjs
 *
 * 源文件是 .js（ESM 语法但无 package type），这里用 data: URL 动态导入，
 * 避免引入构建工具。
 */

import { readFileSync } from 'node:fs';

function loadModule(relativePath) {
    const url = new URL(relativePath, import.meta.url);
    const source = readFileSync(url, 'utf8');
    const encoded = Buffer.from(source, 'utf8').toString('base64');

    return import('data:text/javascript;base64,' + encoded);
}

function assert(condition, message) {
    if (!condition) {
        throw new Error('断言失败: ' + message);
    }
}

const { createUrlApi, UrlApiError } = await loadModule('../../public/js/url-api.js');
const { mountUrlPreview } = await loadModule('../../public/js/url-preview.js');

const calls = [];

const fetchImpl = async (url, init) => {
    calls.push({ url: String(url), init });

    if (String(url).includes('/rule/check')) {
        return {
            ok: false,
            status: 409,
            json: async () => ({
                ok: false,
                code: 'URL_RULE_INVALID',
                message: '规则校验未通过',
                data: { errors: ['未知占位符 {unknown}'] },
            }),
        };
    }

    if (String(url).includes('/preview')) {
        return {
            ok: true,
            status: 200,
            json: async () => ({
                ok: true,
                code: 'URL_PREVIEW_OK',
                message: '',
                data: { url: '/cms/article/news/hello.html', path: 'article/news/hello.html', status: 200 },
            }),
        };
    }

    return {
        ok: true,
        status: 200,
        json: async () => ({ ok: true, code: 'OK', message: '', data: { ok: true } }),
    };
};

const api = createUrlApi({ base: '/admin/url/api', fetchImpl, timeout: 0 });

// 1. preview 正常返回 data
const preview = await api.preview({ app: 'wisecms', prefix: '/cms/', type: 'content', id: 12 });
assert(preview.url === '/cms/article/news/hello.html', 'preview 返回 url');
assert(calls[0].url.includes('app=wisecms'), 'query 带 app');
assert(calls[0].url.includes('prefix=%2Fcms%2F'), 'query 带 prefix');

// 2. 业务错误抛 UrlApiError 且带 code / data
let captured = null;
try {
    await api.checkRule({ type: 'content', pattern: '/{unknown}/{id}.html' });
} catch (error) {
    captured = error;
}
assert(captured instanceof UrlApiError, '抛出 UrlApiError');
assert(captured.code === 'URL_RULE_INVALID', '错误码透传');
assert(Array.isArray(captured.data.errors), '错误 data 透传');

// 3. mountUrlPreview 写入已有 input，不新建 DOM
const input = {
    value: '',
    attributes: {},
    setAttribute(name, value) {
        this.attributes[name] = value;
    },
};

let loadedPath = '';
const previewer = mountUrlPreview(input, api, {
    app: 'wisecms',
    prefix: '/cms/',
    type: 'content',
    id: 12,
    onLoaded: (path) => {
        loadedPath = path;
    },
});

await new Promise((resolve) => setTimeout(resolve, 20));
assert(input.value === '/cms/article/news/hello.html', 'input 被写入预览地址');
assert(loadedPath === '/cms/article/news/hello.html', 'onLoaded 回调触发');
assert(input.attributes.readonly === 'readonly', 'input 设为只读');

// 4. destroy 后不再写入
previewer.destroy();
input.value = '';
await previewer.refresh();
assert(input.value === '', 'destroy 后不再刷新');

console.log('JS smoke: 全部通过');
