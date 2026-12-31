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

                $rule = str_replace('#', '\\#', $rule);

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
     * 用模板正则反解路径，返回 token 值；不匹配/约束不通过返回 null
     *
     * @param array<string, string> $constraints token => 正则约束（捕获后逐 token 校验）
     * @return array<string, string>|null
     */
    public function match(string $pattern, string $path, array $constraints = []): ?array
    {
        $regex = $this->toRegex($pattern);
        if ($regex === null) {
            return null;
        }

        $path = Normalizer::path($path);
        if (@preg_match($regex, $path, $m) !== 1) {
            return null;
        }

        $tokens = $this->capture($m);

        return $this->constraintsPass($tokens, $constraints) ? $tokens : null;
    }

    /**
     * 用规则级整路径正则反解（`regex` 模式）
     *
     * 正则约定由调用方（保存期校验）保证锚定与合法性；这里仍做防御性编译检查。
     *
     * @param array<string, string> $constraints token => 正则约束
     * @return array<string, string>|null
     */
    public function matchRegex(string $regex, string $path, array $constraints = []): ?array
    {
        $regex = trim($regex);
        if ($regex === '') {
            return null;
        }

        $path = Normalizer::path($path);
        $m    = [];
        if (@preg_match($regex, $path, $m) !== 1) {
            $m = [];
            if ($path === '' || @preg_match($regex, '/' . $path, $m) !== 1) {
                return null;
            }
        }

        $tokens = $this->capture($m);

        return $this->constraintsPass($tokens, $constraints) ? $tokens : null;
    }

    /**
     * 从 preg_match 结果提取命名捕获组并解码
     *
     * @param array<int|string, mixed> $m
     * @return array<string, string>
     */
    private function capture(array $m): array
    {
        $tokens = [];
        foreach ($m as $key => $value) {
            if (is_string($key)) {
                $tokens[$key] = rawurldecode((string) $value);
            }
        }

        return $tokens;
    }

    /**
     * 逐 token 应用约束正则；任一不通过返回 false
     *
     * 公开供 Dispatcher 分步匹配（先匹配再校验）与 trace 使用。
     *
     * @param array<string, string> $tokens
     * @param array<string, string> $constraints
     */
    public function constraintsPass(array $tokens, array $constraints): bool
    {
        foreach ($constraints as $token => $body) {
            if (!is_string($token) || !is_string($body) || trim($body) === '') {
                continue;
            }
            if (!array_key_exists($token, $tokens)) {
                continue;
            }
            if (!Token::matchesConstraint($body, (string) $tokens[$token])) {
                return false;
            }
        }

        return true;
    }
}
