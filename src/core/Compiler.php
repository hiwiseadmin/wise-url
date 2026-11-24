<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 模板编译（模板 → 命名捕获组正则）
 *
 * 与 {@see Template::render()} 共用 {@see Token} 的字符类定义。
 */
final class Compiler
{
    private string $suffix;

    /** @var array<string, string|null> 模板 => 编译结果缓存（实例级，无跨请求状态） */
    private array $regexCache = [];

    public function __construct(string $suffix = '.html')
    {
        $this->suffix = $suffix;
    }

    /**
     * 编译为可用于反解的正则；模板非法时返回 null
     */
    public function toRegex(string $pattern): ?string
    {
        $pattern = trim($pattern);

        if (!array_key_exists($pattern, $this->regexCache)) {
            $this->regexCache[$pattern] = $this->compile($pattern);
        }

        return $this->regexCache[$pattern];
    }

    /**
     * 实际编译（不含缓存）
     */
    private function compile(string $pattern): ?string
    {
        if ($pattern === '' || str_contains($pattern, '|')) {
            return null;
        }

        if (preg_match_all('/\{([a-z_]+)\}/', $pattern, $matches) > 0) {
            $names = $matches[1];
            if (count($names) !== count(array_unique($names))) {
                return null;
            }
        }

        $pattern = str_replace('{suffix}', $this->suffix, $pattern);
        $quoted  = preg_quote(rtrim($pattern, '/'), '#');

        $seen   = [];
        $quoted = (string) preg_replace_callback(
            '/\\\\\{([a-z_]+)\\\\\}/',
            static function (array $m) use (&$seen): string {
                $token = $m[1];
                $rule  = Token::pattern($token);

                if ($rule === null) {
                    return '[^/]+';
                }

                if (isset($seen[$token])) {
                    return '(?:' . $rule . ')';
                }
                $seen[$token] = true;

                return '(?P<' . $token . '>' . $rule . ')';
            },
            $quoted
        );

        $body = ltrim($quoted, '/');

        return '#^/?' . $body . '/?$#u';
    }

    /**
     * 用正则反解路径，返回 token 值；不匹配返回 null
     *
     * @return array<string, string>|null
     */
    public function match(string $pattern, string $path): ?array
    {
        $regex = $this->toRegex($pattern);
        if ($regex === null) {
            return null;
        }

        $path = Normalizer::path($path);
        if (preg_match($regex, $path, $m) !== 1) {
            return null;
        }

        $tokens = [];
        foreach ($m as $key => $value) {
            if (is_string($key)) {
                $tokens[$key] = rawurldecode((string) $value);
            }
        }

        return $tokens;
    }
}
