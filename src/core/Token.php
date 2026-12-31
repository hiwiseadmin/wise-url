<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 模板 token 定义
 *
 * Core 层不依赖框架，token 的字符类在此收口，
 * 渲染（Template）与编译（Compiler）必须共用同一份定义，避免生成/解析不一致。
 *
 * 规则引擎 2.0 起支持运行时注册自定义 token（`Url::token()` / 预设 `tokens`），
 * 自定义 token 名只允许 a-z 与下划线（与模板解析正则 `\{[a-z_]+\}` 对齐）。
 */
final class Token
{
    /** token => 正则字符类（suffix 为字面量，单独处理） */
    public const RULES = [
        'id'     => '\d+',
        'catid'  => '\d+',
        'model'  => '\d+',
        'page'   => '\d+',
        'year'   => '\d{4}',
        'month'  => '\d{2}',
        'day'    => '\d{2}',
        'catdir' => '[^/]+(?:/[^/]+)*',
        'slug'   => '[^/]+',
        'alias'  => '[^/]+',
        'tag'    => '[^/]+',
    ];

    /** 渲染时需要左补零的 token */
    public const PAD_TOKENS = ['month', 'day'];

    /** 可跨段的 token（形状检测需特殊处理） */
    public const MULTI_SEGMENT = ['catdir'];

    /** 解析时需要的 token（分页除外） */
    public const SPECIAL = ['suffix'];

    /** @var array<string, string> 运行时注册的自定义 token：name => 正则体（不含定界符） */
    private static array $custom = [];

    public static function exists(string $token): bool
    {
        return isset(self::RULES[$token])
            || isset(self::$custom[$token])
            || in_array($token, self::SPECIAL, true);
    }

    public static function isBuiltin(string $token): bool
    {
        return isset(self::RULES[$token]) || in_array($token, self::SPECIAL, true);
    }

    public static function isCustom(string $token): bool
    {
        return isset(self::$custom[$token]);
    }

    public static function pattern(string $token): ?string
    {
        return self::$custom[$token] ?? self::RULES[$token] ?? null;
    }

    /**
     * 注册自定义 token（进程级；同名校验与编译期校验在注册时完成）
     *
     * @throws \InvalidArgumentException 名称非法 / 与内置冲突 / 正则非法 / 重名不同正则
     */
    public static function register(string $name, string $regex): void
    {
        $name = trim($name);
        if (preg_match('/^[a-z_]+$/', $name) !== 1) {
            throw new \InvalidArgumentException('自定义 token 名只允许 a-z 与下划线：' . $name);
        }
        if (self::isBuiltin($name)) {
            throw new \InvalidArgumentException('自定义 token 不能与内置 token 重名：' . $name);
        }

        $regex = trim($regex);
        if ($regex === '') {
            throw new \InvalidArgumentException('自定义 token 正则不能为空：' . $name);
        }
        if (self::constraintRegex($regex) === null) {
            throw new \InvalidArgumentException('自定义 token 正则非法：' . $name);
        }

        if (isset(self::$custom[$name]) && self::$custom[$name] !== $regex) {
            throw new \InvalidArgumentException(
                sprintf('自定义 token {%s} 已注册且正则不同：%s vs %s', $name, self::$custom[$name], $regex)
            );
        }

        self::$custom[$name] = $regex;
    }

    /**
     * 批量注册自定义 token
     *
     * @param array<string, mixed> $tokens name => 正则
     */
    public static function registerMany(array $tokens): void
    {
        foreach ($tokens as $name => $regex) {
            if (!is_string($name) || !is_string($regex)) {
                throw new \InvalidArgumentException('自定义 tokens 必须为 {name: regex} 字符串映射');
            }
            self::register($name, $regex);
        }
    }

    /**
     * 已注册的自定义 token（诊断 / 测试用）
     *
     * @return array<string, string>
     */
    public static function custom(): array
    {
        return self::$custom;
    }

    /**
     * 清空自定义 token（测试隔离 / Url::reset）
     */
    public static function reset(): void
    {
        self::$custom = [];
    }

    /**
     * 把 token 约束正则体编译为带锚定的完整 PCRE；非法返回 null
     */
    public static function constraintRegex(string $body): ?string
    {
        $body = trim($body);
        if ($body === '') {
            return null;
        }

        $escaped = str_replace('#', '\\#', $body);
        $full    = '#^(?:' . $escaped . ')$#u';

        return @preg_match($full, '') === false ? null : $full;
    }

    /**
     * 校验 token 约束正则是否合法
     */
    public static function isValidConstraint(string $body): bool
    {
        return self::constraintRegex($body) !== null;
    }

    /**
     * 校验 token 值是否满足约束正则
     */
    public static function matchesConstraint(string $body, string $value): bool
    {
        $compiled = self::constraintRegex($body);
        if ($compiled === null) {
            return false;
        }

        return @preg_match($compiled, $value) === 1;
    }

    public static function isPaginated(string $token): bool
    {
        return $token === 'page';
    }

    /**
     * token 归一为可用于形状比较的描述
     *
     * @return array{numeric:bool, min:int, max:int|null}
     */
    public static function shapeOf(string $token): array
    {
        $pattern = self::pattern($token) ?? '[^/]+';

        if ($pattern === '\d+') {
            return ['numeric' => true, 'min' => 1, 'max' => null];
        }
        if (preg_match('/^\\\\d\{(\d+)\}$/', $pattern, $m) === 1) {
            $len = (int) $m[1];

            return ['numeric' => true, 'min' => $len, 'max' => $len];
        }

        return ['numeric' => false, 'min' => 1, 'max' => null];
    }

    /**
     * 字面量段归一为形状描述
     *
     * @return array{numeric:bool, min:int, max:int|null, literal:string}
     */
    public static function shapeOfLiteral(string $literal): array
    {
        $len = mb_strlen($literal);

        return [
            'numeric' => $literal !== '' && ctype_digit($literal),
            'min'     => $len,
            'max'     => $len,
            'literal' => $literal,
        ];
    }
}
