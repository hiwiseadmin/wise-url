<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 模板渲染（token → 路径）
 *
 * 纯逻辑、无框架依赖；与 {@see Compiler} 共用 {@see Token} 的定义，
 * 保证「渲染出的路径一定能被自身正则命中」。
 */
final class Template
{
    private string $suffix;

    public function __construct(string $suffix = '.html')
    {
        $this->suffix = $suffix;
    }

    public function suffix(): string
    {
        return $this->suffix;
    }

    /**
     * 渲染模板为规范化路径（无前导斜杠）
     *
     * @param array<string, scalar|null> $tokens token 值
     */
    public function render(string $pattern, array $tokens = []): string
    {
        $pattern = $this->assertSingle($pattern);

        $pattern = str_replace('{suffix}', $this->suffix, $pattern);

        $path = (string) preg_replace_callback(
            '/\{([a-z_]+)\}/',
            function (array $m) use ($tokens): string {
                $token = $m[1];
                $value = $tokens[$token] ?? '';

                if ($value === null || is_array($value)) {
                    return '';
                }

                $value = (string) $value;
                if ($value !== '' && in_array($token, Token::PAD_TOKENS, true) && ctype_digit($value)) {
                    return str_pad($value, 2, '0', STR_PAD_LEFT);
                }

                if ($token === 'catdir') {
                    return implode('/', array_map(
                        static fn (string $seg): string => rawurlencode($seg),
                        explode('/', $value)
                    ));
                }

                return rawurlencode($value);
            },
            $pattern
        );

        return Normalizer::path($path);
    }

    /**
     * 模板中出现的 token 列表（去重）
     *
     * @return array<int, string>
     */
    public function tokens(string $pattern): array
    {
        preg_match_all('/\{([a-z_]+)\}/', $pattern, $m);

        return array_values(array_unique($m[1] ?? []));
    }

    /**
     * 无法识别的 token
     *
     * @return array<int, string>
     */
    public function unknownTokens(string $pattern): array
    {
        return array_values(array_filter(
            $this->tokens($pattern),
            static fn (string $t): bool => !Token::exists($t)
        ));
    }

    /**
     * 必填 token（排除 page / suffix，它们允许缺省）
     *
     * @return array<int, string>
     */
    public function requiredTokens(string $pattern): array
    {
        return array_values(array_filter(
            $this->tokens($pattern),
            static fn (string $t): bool => $t !== 'page' && $t !== 'suffix'
        ));
    }

    /**
     * 模板是否含分页占位
     */
    public function hasPage(string $pattern): bool
    {
        return str_contains($pattern, '{page}');
    }

    /**
     * 同一段内出现两个字符类相同的 token（无法区分，必须拒绝）
     *
     * @return array<int, string> 冲突的 token 对，如 ['{id}|{page}']
     */
    public function sameClassConflicts(string $pattern): array
    {
        $conflicts = [];

        foreach (explode('/', trim($pattern, '/')) as $segment) {
            preg_match_all('/\{([a-z_]+)\}/', $segment, $m);
            $tokens = $m[1] ?? [];
            if (count($tokens) < 2) {
                continue;
            }

            $seen = [];
            foreach ($tokens as $token) {
                $class = Token::pattern($token);
                if ($class === null) {
                    continue;
                }
                if (isset($seen[$class])) {
                    $conflicts[] = '{' . $seen[$class] . '}|{' . $token . '}';
                }
                $seen[$class] = $token;
            }
        }

        return array_values(array_unique($conflicts));
    }

    /**
     * 含 `|` 的规则必须先经 RuleParser 拆分
     */
    private function assertSingle(string $pattern): string
    {
        if (str_contains($pattern, '|')) {
            throw new \InvalidArgumentException('模板含 "|"，请先经 RuleParser 拆分：' . $pattern);
        }

        return $pattern;
    }
}
