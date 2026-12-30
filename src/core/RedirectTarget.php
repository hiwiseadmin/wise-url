<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * redirect 规则目标渲染器（规则引擎 2.0 · Phase 3）
 *
 * 与 {@see Template::render()} 的区别：
 *   - 不经过 Normalizer::path()：保留 target 自带查询串 `?`、锚点 `#` 与外部协议；
 *   - 只支持站内绝对路径 `/...` 与完整 `http(s)://...` 外链；
 *     不支持协议相对 `//host/...`（http/https 是不同 URL，不能猜 scheme；宿主同样拦截）；
 *   - token 值按段 rawurlencode（`catdir` 保留 `/` 分段编码）；
 *   - `keep_query=true` 且目标无查询串时追加原请求查询串；
 *   - 非法目标（空 / 控制字符 / 危险协议 / 缺失 token）返回 null。
 */
final class RedirectTarget
{
    /**
     * @param array<string, string> $tokens 捕获的 token 值（已 rawurldecode）
     * @param string                $originalQuery 原请求查询串（不含 `?` 亦可）
     */
    public static function render(
        string $target,
        array $tokens,
        string $originalQuery = '',
        bool $keepQuery = false
    ): ?string {
        $target = trim($target);
        if ($target === '') {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $target) === 1) {
            return null;
        }

        if (str_contains($target, '\\')) {
            return null;
        }
        $isInternal = str_starts_with($target, '/') && !str_starts_with($target, '//');
        $isHttp     = preg_match('#^https?://#i', $target) === 1;
        if (!$isInternal && !$isHttp) {
            return null;
        }

        $missing  = false;
        $rendered = preg_replace_callback(
            '/\{([a-z_]+)\}/',
            static function (array $m) use ($tokens, &$missing): string {
                if (!array_key_exists($m[1], $tokens)) {
                    $missing = true;

                    return '';
                }

                $value = (string) $tokens[$m[1]];
                if ($value === '') {
                    return '';
                }

                if ($m[1] === 'catdir') {
                    return implode('/', array_map('rawurlencode', explode('/', $value)));
                }

                return rawurlencode($value);
            },
            $target
        );

        if ($missing || $rendered === null || str_contains($rendered, '{')) {
            return null;
        }

        if ($keepQuery && $originalQuery !== '') {
            $query = ltrim($originalQuery, '?');
            if ($query !== '') {
                $hashPos = strpos($rendered, '#');
                $base    = $hashPos === false ? $rendered : substr($rendered, 0, $hashPos);
                $fragment = $hashPos === false ? '' : substr($rendered, $hashPos);

                if (!str_contains($base, '?')) {
                    $base .= '?' . $query;
                }
                $rendered = $base . $fragment;
            }
        }

        return $rendered;
    }

    /**
     * 是否外部目标（仅完整 http(s)://，协议相对 //host/... 不算）
     */
    public static function isExternal(string $target): bool
    {
        return preg_match('#^https?://#i', trim($target)) === 1;
    }

    /**
     * 自环保护：站内目标规范化后与源路径相同视为循环跳转
     */
    public static function isSelfLoop(string $sourcePath, string $target): bool
    {
        $target = trim($target);
        if (!str_starts_with($target, '/') || str_starts_with($target, '//')) {
            return false;
        }

        return Normalizer::path($sourcePath) === Normalizer::path($target);
    }
}
