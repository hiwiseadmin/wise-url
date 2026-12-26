<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 模板 token 定义
 *
 * Core 层不依赖框架，token 的字符类在此收口，
 * 渲染（Template）与编译（Compiler）必须共用同一份定义，避免生成/解析不一致。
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

    public static function exists(string $token): bool
    {
        return isset(self::RULES[$token]) || in_array($token, self::SPECIAL, true);
    }

    public static function pattern(string $token): ?string
    {
        return self::RULES[$token] ?? null;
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
        $pattern = self::RULES[$token] ?? '[^/]+';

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
