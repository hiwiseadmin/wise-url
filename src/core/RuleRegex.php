<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 规则级整路径正则的静态校验工具
 *
 * 约定：规则 `regex` 为完整 PCRE（含定界符与修饰符），必须 `^...$` 锚定，
 * 例如 `#^/old/(?P<catdir>[a-z0-9-]+)/(?P<page>\d+)\.html$#u`。
 */
final class RuleRegex
{
    /**
     * 是否为合法 PCRE
     */
    public static function isValid(string $regex): bool
    {
        $regex = trim($regex);
        if ($regex === '') {
            return false;
        }

        return @preg_match($regex, '') !== false;
    }

    /**
     * 是否以 ^ 开头、$ 结尾锚定（含定界符与修饰符）
     */
    public static function isAnchored(string $regex): bool
    {
        $parts = self::split($regex);
        if ($parts === null) {
            return false;
        }

        [$body] = $parts;

        return str_starts_with($body, '^') && str_ends_with($body, '$');
    }

    /**
     * 提取命名捕获组名（去重，按出现顺序）
     *
     * @return array<int, string>
     */
    public static function namedGroups(string $regex): array
    {
        if (@preg_match_all('/\(\?(?:P<|<)([a-zA-Z_][a-zA-Z0-9_]*)>/', $regex, $m) < 1) {
            return [];
        }

        return array_values(array_unique($m[1] ?? []));
    }

    /**
     * 拆分 PCRE 为 [body, modifiers]；非法格式返回 null
     *
     * @return array{0:string,1:string}|null
     */
    private static function split(string $regex): ?array
    {
        $regex = trim($regex);
        if ($regex === '') {
            return null;
        }

        $open = $regex[0];
        if (ctype_alnum($open) || $open === '\\' || ctype_space($open)) {
            return null;
        }

        $length = strlen($regex);
        $pos    = null;

        for ($i = $length - 1; $i > 0; $i--) {
            if ($regex[$i] !== $open) {
                continue;
            }
            $backslashes = 0;
            for ($j = $i - 1; $j >= 1 && $regex[$j] === '\\'; $j--) {
                $backslashes++;
            }
            if ($backslashes % 2 === 0) {
                $pos = $i;
                break;
            }
        }

        if ($pos === null) {
            return null;
        }

        return [substr($regex, 1, $pos - 1), substr($regex, $pos + 1)];
    }
}
