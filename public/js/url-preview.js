/**
 * URL 预览挂载
 *
 * 只读写调用方传入的 input 的 value，不创建 DOM、不注入样式、不带 CSS 类，
 * 因此 BS5 / Tailwind / 自研 UI 都能直接用。
 *
 * 用法：
 *
 *   import { createUrlApi } from '/statics/plugins/wise-url/js/url-api.js';
 *   import { mountUrlPreview } from '/statics/plugins/wise-url/js/url-preview.js';
 *
 *   const api = createUrlApi();
 *   const preview = mountUrlPreview(document.querySelector('#url-preview'), api, {
 *       app: 'wisecms', prefix: '/cms/', type: 'content', id: 123,
 *       onError: (err) => { ... },
 *   });
 *
 *   // 需要时手动刷新
 *   preview.refresh();
 */

/**
 * @param {HTMLInputElement} input
 * @param {ReturnType<import('./url-api.js').createUrlApi>} api
 * @param {object} options
 * @param {string} [options.app]
 * @param {number} [options.siteId]
 * @param {string} [options.prefix]
 * @param {string} [options.host]
 * @param {string} options.type       实体类型
 * @param {number|string} options.id  实体 ID
 * @param {boolean} [options.autoRun] 挂载后是否立即刷新，默认 true
 * @param {(path: string) => void} [options.onLoaded]
 * @param {(error: Error) => void} [options.onError]
 */
export function mountUrlPreview(input, api, options = {}) {
    if (!input) {
        throw new Error('mountUrlPreview: 需要传入 input 元素');
    }
    if (!api || typeof api.preview !== 'function') {
        throw new Error('mountUrlPreview: 需要传入 createUrlApi() 的实例');
    }

    const config = Object.assign(
        { app: '', siteId: 0, prefix: '/', host: '', type: '', id: 0, autoRun: true },
        options
    );

    let destroyed = false;
    let pending = 0;

    async function refresh() {
        if (destroyed) {
            return '';
        }

        const ticket = ++pending;
        input.setAttribute('readonly', 'readonly');

        try {
            const data = await api.preview({
                app: config.app,
                siteId: config.siteId,
                prefix: config.prefix,
                host: config.host,
                type: config.type,
                id: config.id,
            });

            if (destroyed || ticket !== pending) {
                return '';
            }

            const path = (data && (data.url || data.path)) || '';
            input.value = path;

            if (typeof config.onLoaded === 'function') {
                config.onLoaded(path);
            }

            return path;
        } catch (error) {
            if (destroyed || ticket !== pending) {
                return '';
            }

            input.value = '';

            if (typeof config.onError === 'function') {
                config.onError(error);
            }

            return '';
        }
    }

    /** 切换实体（同一页面复用时调用，避免重新挂载） */
    function update(next = {}) {
        if (next.type !== undefined) {
            config.type = next.type;
        }
        if (next.id !== undefined) {
            config.id = next.id;
        }
        if (next.app !== undefined) {
            config.app = next.app;
        }
        if (next.prefix !== undefined) {
            config.prefix = next.prefix;
        }
        if (next.host !== undefined) {
            config.host = next.host;
        }
        if (next.siteId !== undefined) {
            config.siteId = next.siteId;
        }

        return refresh();
    }

    function destroy() {
        destroyed = true;
    }

    if (config.autoRun) {
        refresh();
    }

    return { refresh, update, destroy };
}
