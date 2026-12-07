<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 规则解析（PHPCMS v9 风格 `|` 语法）
 *
 * ```
 * /{catdir}/|/{catdir}/list_{page}.html
 *   ↑ 第 1 页     ↑ 第 N 页
 * ```
 *
 * 解析结果是「一个类型的一组模板」，入库时展开为多行（variant = list / archive / detail）。
 */
final class RuleParser
{
    public const DETAIL  = 'detail';
    public const LIST    = 'list';
    public const ARCHIVE = 'archive';

    /**
     * @param array<int, string> $paginatedTypes 具备分页语义的实体类型
     */
    public function __construct(
        private array $paginatedTypes = ['category', 'tag', 'list'],
    ) {
    }

    /**
     * 解析一条规则
     *
     * @return array<string, string> variant => pattern
     *
     * @throws \InvalidArgumentException 规则非法
     */
    public function parse(string $type, string $rule): array
    {
        $rule = trim($rule);
        if ($rule === '') {
            return [];
        }

        if (!str_contains($rule, '|')) {
            if (str_contains($rule, '{page}')) {
                return [self::ARCHIVE => $rule];
            }

            return $this->isPaginated($type)
                ? [self::LIST => $rule]
                : [self::DETAIL => $rule];
        }

        $parts = explode('|', $rule);
        if (count($parts) !== 2) {
            throw new \InvalidArgumentException('规则中 "|" 最多出现一次：' . $rule);
        }

        [$left, $right] = array_map('trim', $parts);

        if ($left === '' || $right === '') {
            throw new \InvalidArgumentException('"|" 两侧都不能为空：' . $rule);
        }
        if (str_contains($left, '{page}')) {
            throw new \InvalidArgumentException('"|" 左侧（第 1 页）不得含 {page}：' . $rule);
        }
        if (!str_contains($right, '{page}')) {
            throw new \InvalidArgumentException('"|" 右侧（第 N 页）必须含 {page}：' . $rule);
        }

        return [
            self::LIST    => $left,
            self::ARCHIVE => $right,
        ];
    }

    /**
     * 保存期校验（不抛异常，返回告警）
     *
     * @return array<int, string>
     */
    public function warnings(string $type, string $rule): array
    {
        if (!str_contains($rule, '|')) {
            return [];
        }

        $warnings = [];
        [$left, $right] = array_map('trim', explode('|', $rule, 2));

        $headLeft  = $this->literalHead($left);
        $headRight = $this->literalHead($right);

        if ($headLeft !== $headRight) {
            $warnings[] = sprintf(
                '"|" 两侧的字面量前缀段不一致（%s vs %s），第 1 页与第 N 页不在同一路径族，建议保持一致',
                '/' . implode('/', $headLeft),
                '/' . implode('/', $headRight)
            );
        }

        return $warnings;
    }

    public function isPaginated(string $type): bool
    {
        return in_array($type, $this->paginatedTypes, true);
    }

    /**
     * 取模板中第一个 token 之前的字面量段
     *
     * @return array<int, string>
     */
    private function literalHead(string $pattern): array
    {
        $head = [];

        foreach (explode('/', trim($pattern, '/')) as $segment) {
            if (preg_match('/\{[a-z_]+\}/', $segment) === 1) {
                break;
            }
            $head[] = $segment;
        }

        return $head;
    }
}
