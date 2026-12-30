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

                if (is_array($value)) {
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
     * 同一段内出现多个 token 时，判断是否可被可靠区分
     *
     * 规则引擎 2.0：不再一律拒绝同段多 token；只有「相邻 token 之间没有字面量分隔符」
     * 或「分隔符可被任一侧 token 的字符类匹配（可能被吞进 token 值）」时才判冲突。
     * 传入 `$constraints`（token => 正则）后按约束后的字符类判定，例如
     * `{catid}-{id}` 两个 `\d+` 可安全分隔；`{catdir}-{id}` 默认 catdir 可含 `-`，
     * 需要给 catdir 加 `[^-]+` 之类约束才放行。
     *
     * @param array<string, string> $constraints token => 正则约束
     * @return array<int, string> 冲突的 token 对，如 ['{id}|{page}']
     */
    public function sameClassConflicts(string $pattern, array $constraints = []): array
    {
        $conflicts = [];

        foreach (explode('/', trim($pattern, '/')) as $segment) {
            preg_match_all('/\{([a-z_]+)\}/', $segment, $m, PREG_OFFSET_CAPTURE);
            $matches = $m[1] ?? [];
            if (count($matches) < 2) {
                continue;
            }

            $count = count($matches);
            for ($i = 0; $i < $count - 1; $i++) {
                $nameA  = (string) $matches[$i][0];
                $offsetA = (int) $matches[$i][1];
                $endA   = $offsetA + strlen($nameA) + 1;
                $nameB  = (string) $matches[$i + 1][0];
                $startB = (int) $matches[$i + 1][1] - 1;
                $sep    = (string) substr($segment, $endA, $startB - $endA);

                if ($sep === '') {
                    $conflicts[] = '{' . $nameA . '}|{' . $nameB . '}';
                    continue;
                }

                if (
                    $this->tokenCanContain($nameA, $sep, $constraints[$nameA] ?? null)
                    || $this->tokenCanContain($nameB, $sep, $constraints[$nameB] ?? null)
                ) {
                    $conflicts[] = '{' . $nameA . '}|{' . $nameB . '}';
                }
            }
        }

        return array_values(array_unique($conflicts));
    }

    /**
     * token 的有效字符类是否可能包含分隔符（含则正则切分存在歧义）
     */
    private function tokenCanContain(string $token, string $separator, ?string $constraint = null): bool
    {
        $class = $constraint !== null && trim($constraint) !== ''
            ? trim($constraint)
            : (Token::pattern($token) ?? '[^/]+');

        $escaped = str_replace('#', '\\#', $class);
        $regex   = '#^(?:' . $escaped . ')$#u';
        if (@preg_match($regex, '') === false) {
            return true;
        }

        $probes = [
            $separator,
            'x' . $separator . 'x',
            'x' . $separator,
            $separator . 'x',
            '1' . $separator . '1',
            'a' . $separator . 'b',
        ];

        foreach ($probes as $probe) {
            if (@preg_match($regex, $probe) === 1) {
                return true;
            }
        }

        return false;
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
