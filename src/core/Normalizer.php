<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 路径 / 前缀规范化
 *
 * 全包唯一实现：生成与解析必须共用，否则会出现「看着一样但不命中」。
 */
final class Normalizer
{
    /**
     * 规范化 URL 路径：去查询串与锚点、折叠重复斜杠、去首尾斜杠
     *
     * 注意：不做 URL 解码，解码由调用方在入口完成一次。
     */
    public static function path(string $path): string
    {
        $path = (string) preg_replace('#[?\#].*$#', '', $path);
        $path = str_replace('\\', '/', $path);
        $path = (string) preg_replace('#/+#', '/', $path);

        return trim($path, '/');
    }

    /**
     * 规范化前缀：空 → '/'，否则首尾各一个斜杠
     */
    public static function prefix(string $prefix): string
    {
        $prefix = trim($prefix);
        $prefix = trim($prefix, '/');

        return $prefix === '' ? '/' : '/' . $prefix . '/';
    }

    /**
     * 去掉前缀，返回剩余路径
     *
     * 前缀匹配为「段级」：/cms/ 不匹配 /cmsx/。
     */
    public static function stripPrefix(string $path, string $prefix): ?string
    {
        $norm   = self::path($path);
        $prefix = trim(self::prefix($prefix), '/');

        if ($prefix === '') {
            return $norm;
        }

        if ($norm === $prefix) {
            return '';
        }

        if (str_starts_with($norm, $prefix . '/')) {
            return substr($norm, strlen($prefix) + 1);
        }

        return null;
    }

    /**
     * 拼接前缀与路径
     */
    public static function join(string $prefix, string $path): string
    {
        $prefix = trim(self::prefix($prefix), '/');
        $path   = self::path($path);

        if ($prefix === '') {
            return $path;
        }

        return $path === '' ? $prefix : $prefix . '/' . $path;
    }

    /**
     * 规范化主机名：小写、去协议、去端口、去末尾点，保留 `*.` 通配前缀
     *
     * 空串表示「主域名空间标识」，不做 www / 非 www 归并（由服务器层处理）。
     */
    public static function host(string $host): string
    {
        $host = strtolower(trim($host));

        if ($host === '') {
            return '';
        }

        $host = (string) preg_replace('#^[a-z][a-z0-9+.\-]*://#', '', $host);
        $host = (string) preg_replace('#[/?\#].*$#', '', $host);

        if (!str_starts_with($host, '[')) {
            $host = (string) preg_replace('#:\d+$#', '', $host);
        }

        return rtrim($host, '.');
    }

    /**
     * 主机名匹配：精确优先，支持 `*.example.com` 后缀通配
     *
     * 通配只匹配「至少一级子域」，`*.a.com` 不命中 `a.com`。
     */
    public static function hostMatches(string $pattern, string $host): bool
    {
        $pattern = self::host($pattern);
        $host    = self::host($host);

        if ($pattern === '') {
            return $host === '';
        }

        if ($pattern === $host) {
            return true;
        }

        if (str_starts_with($pattern, '*.')) {
            $suffix = substr($pattern, 1);

            return strlen($host) > strlen($suffix) && str_ends_with($host, $suffix);
        }

        return false;
    }
}
