<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 空间内链接合成（纯函数，不读 Request）
 *
 * 职责边界：
 *   - **实体 URL**（内容 / 栏目 / 标签 / 单页）由 {@see \wise\url\http\Generator} 按方案渲染，
 *     伪静态与分页的差异都在那里收口；
 *   - **空间内固定入口**（首页 / tag / search / feed / 插件自有介绍页）不走规则模板，
 *     它们由 `Url::entry()` 注册、由 `SpaceDispatcher` 直接匹配，只受空间前缀影响。
 *
 * 后者如果手写成 `/features`、`/tag`，站点一旦挂到子前缀（`/blog/`）或独立域名，
 * 链接就会跳出空间；本类负责把「空间内的相对入口」拼成当前空间下的地址。
 *
 * 入参一律是 `Space::toArray()` / `request->url_space` 的结构
 * （`app` / `site_id` / `prefix` / `host`），便于视图层直接传 Request 上的快照。
 */
final class SpaceLink
{
    /**
     * 归一化空间结构；`$app` 非空时只有该消费方的空间才算命中
     *
     * @param mixed       $space `Space::toArray()` 形态的空间数组
     * @param string|null $app   消费方标识；null/空串 = 任意插件空间
     *
     * @return array{app:string,site_id:int,prefix:string,host:string}|null 未命中返回 null
     */
    public static function match(mixed $space, ?string $app = null): ?array
    {
        if (!is_array($space) || $space === []) {
            return null;
        }

        $owner = trim((string) ($space['app'] ?? ''));

        if ($app !== null && $app !== '' && $owner !== $app) {
            return null;
        }

        return [
            'app'     => $owner,
            'site_id' => (int) ($space['site_id'] ?? 0),
            'prefix'  => Normalizer::prefix((string) ($space['prefix'] ?? '/')),
            'host'    => Normalizer::host((string) ($space['host'] ?? '')),
        ];
    }

    /**
     * 空间前缀（`/` 或 `/xxx/`）；未命中空间按根前缀处理
     */
    public static function prefix(mixed $space): string
    {
        return self::match($space)['prefix'] ?? '/';
    }

    /**
     * 归一化「显式空间引用」（不做任何与当前请求的合并）
     *
     * 用于模板/脚本跨空间生成链接：调用方给多少就只用多少，
     * 缺失键一律取固定默认（app='', site_id=0, prefix='/', host=''），
     * 绝不拿当前空间的值补齐 —— 否则会拼出「A 空间前缀 + B 站点方案」的混搭。
     *
     * @param array{app?:string,site_id?:int,prefix?:string,host?:string,base?:string} $space
     * @param string $base 绝对地址基址（显式优先，空串=调用方自行处理）
     *
     * @return array{app:string,site_id:int,prefix:string,host:string,base:string}
     */
    public static function fromArray(array $space, string $base = ''): array
    {
        $ref = self::match([
            'app'     => $space['app'] ?? '',
            'site_id' => $space['site_id'] ?? 0,
            'prefix'  => $space['prefix'] ?? '/',
            'host'    => $space['host'] ?? '',
        ]) ?? ['app' => '', 'site_id' => 0, 'prefix' => '/', 'host' => ''];

        $base = trim($base !== '' ? $base : (string) ($space['base'] ?? ''));
        $ref['base'] = $base === '' ? '' : rtrim($base, '/');

        return $ref;
    }

    /**
     * 拼绝对地址（`$base` 为空时原样返回路径）
     *
     * `$path` 已带前导斜杠（{@see entry()} 的产物），外链不参与拼接。
     */
    public static function absolute(string $path, string $base = ''): string
    {
        if ($base === '' || $path === '') {
            return $path;
        }

        if (preg_match('#^(?:[a-z][a-z0-9+.\-]*:|//)#i', $path) === 1) {
            return $path;
        }

        return rtrim($base, '/') . '/' . ltrim($path, '/');
    }

    /**
     * 空间内固定入口地址
     *
     * 约定：
     *   - 返回值**带前导斜杠**（可直接放进 `href`），根空间 `/features`、子前缀空间 `/blog/features`；
     *   - `$path` 为空 = 空间首页（根空间 `/`、子前缀空间 `/blog/`）；
     *   - `$path` 可携带 `#锚点`（`'features#crud'`），与 `$fragment` 二者取其一；
     *   - 外链（`https://` / `mailto:` / `//cdn`）原样返回，不参与前缀拼接；
     *   - 作者已写出完整前缀（`/blog/features`）时不再重复拼接。
     *
     * @param mixed                $space    空间数组
     * @param string               $path     空间内入口路径，如 `features` / `tag` / `feed/category`
     * @param array<string, mixed> $query    查询参数
     * @param string               $fragment 锚点（不含 `#`）
     */
    public static function entry(mixed $space, string $path = '', array $query = [], string $fragment = ''): string
    {
        if (preg_match('#^(?:[a-z][a-z0-9+.\-]*:|//)#i', $path) === 1) {
            return $path;
        }

        if ($fragment === '' && ($pos = strpos($path, '#')) !== false) {
            $fragment = substr($path, $pos + 1);
            $path     = substr($path, 0, $pos);
        }

        $prefix = self::prefix($space);
        $path   = Normalizer::path($path);

        if ($prefix !== '/') {
            $bare = trim($prefix, '/');

            if ($path === $bare) {
                $path = '';
            } elseif (str_starts_with($path, $bare . '/')) {
                $path = (string) substr($path, strlen($bare) + 1);
            }
        }

        $base = $prefix === '/' ? '/' : $prefix;
        $url  = $path === '' ? $base : $base . $path;

        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        if ($fragment !== '') {
            $url .= '#' . ltrim($fragment, '#');
        }

        return $url;
    }
}
