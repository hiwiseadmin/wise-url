<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 形状签名与冲突检测
 *
 * 目标：在**保存规则时**发现「两条模板可能匹配同一路径」的情况
 * （如 `/{catid}/{id}.html` 与 `/{year}/{month}.html`）。
 *
 * 约束＼�：
 *   - `{catdir}` 只允许出现在模板开头且最多一次；
 *   - 检测时按 `catdir_max_depth` 展开为固定段数。
 */
final class Shape
{
    private string $suffix;
    private int $catdirMaxDepth;

    public function __construct(int $catdirMaxDepth = 5, string $suffix = '.html')
    {
        $this->catdirMaxDepth = max(1, $catdirMaxDepth);
        $this->suffix         = $suffix;
    }

    /**
     * 两个模板是否可能匹配同一路径
     */
    public function overlaps(string $a, string $b): bool
    {
        $normA = $this->normalizePattern($a);
        $normB = $this->normalizePattern($b);

        if ($normA === $normB) {
            return true;
        }

        foreach ($this->expand($normA) as $segmentsA) {
            foreach ($this->expand($normB) as $segmentsB) {
                if (count($segmentsA) !== count($segmentsB)) {
                    continue;
                }
                if ($this->allSegmentsOverlap($segmentsA, $segmentsB)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 冲突原因（用于保存期报错文案）
     */
    public function conflictReason(string $a, string $b): ?string
    {
        if (!$this->overlaps($a, $b)) {
            return null;
        }

        return sprintf('两条规则可能匹配同一路径：%s ↔ %s', $a, $b);
    }

    /**
     * 展开为若干「段序列」，每段为形状描述
     *
     * @return array<int, array<int, array{literals:array<int,string>,min:int,max:int|null,numeric:bool,raw:string,pure:bool}>>
     */
    public function expand(string $pattern): array
    {
        $pattern  = $this->normalizePattern($pattern);
        $segments = $pattern === '' ? [] : explode('/', $pattern);

        if ($segments === []) {
            return [];
        }

        $catdirIndex = null;
        foreach ($segments as $i => $segment) {
            if (str_contains($segment, '{catdir}')) {
                $catdirIndex = $i;
                break;
            }
        }

        $variants = [];
        if ($catdirIndex === null) {
            $variants[] = $segments;
        } else {
            for ($depth = 1; $depth <= $this->catdirMaxDepth; $depth++) {
                $expanded = array_merge(
                    array_slice($segments, 0, $catdirIndex),
                    array_fill(0, $depth, '{catsegsingle}'),
                    array_slice($segments, $catdirIndex + 1)
                );
                $variants[] = $expanded;
            }
        }

        return array_map(
            fn (array $segs): array => array_map(fn (string $s): array => $this->shapeSegment($s), $segs),
            $variants
        );
    }


    private function normalizePattern(string $pattern): string
    {
        $pattern = str_replace('{suffix}', $this->suffix, $pattern);

        return trim((string) preg_replace('#/+#', '/', $pattern), '/');
    }

    /**
     * @return array{literals:array<int,string>,min:int,max:int|null,numeric:bool,raw:string,pure:bool}
     */
    private function shapeSegment(string $segment): array
    {
        $parts = preg_split(
            '/(\{[a-z_]+\})/',
            $segment,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
        ) ?: [];

        $literals = [];
        $min      = 0;
        $max      = 0;
        $numeric  = true;
        $hasToken = false;

        foreach ($parts as $part) {
            if (preg_match('/^\{([a-z_]+)\}$/', $part, $m) === 1) {
                $hasToken = true;
                $shape    = str_contains($m[1], 'catsegsingle')
                    ? ['numeric' => false, 'min' => 1, 'max' => null]
                    : Token::shapeOf($m[1]);

                $min    += $shape['min'];
                $max     = ($max === null || $shape['max'] === null) ? null : $max + $shape['max'];
                $numeric = $numeric && $shape['numeric'];
            } else {
                $literals[] = $part;
                $len     = strlen($part);
                $min    += $len;
                $max     = $max === null ? null : $max + $len;
                $numeric = $numeric && ctype_digit($part);
            }
        }

        return [
            'literals' => $literals,
            'min'      => $min,
            'max'      => $max,
            'numeric'  => $numeric,
            'raw'      => $segment,
            'pure'     => $literals !== [] && !$hasToken,
        ];
    }

    /**
     * @param array<int, array> $a
     * @param array<int, array> $b
     */
    private function allSegmentsOverlap(array $a, array $b): bool
    {
        foreach ($a as $i => $segA) {
            if (!$this->segmentOverlap($segA, $b[$i])) {
                return false;
            }
        }

        return true;
    }

    private function segmentOverlap(array $a, array $b): bool
    {
        if ($a['pure'] && $b['pure']) {
            return $a['raw'] === $b['raw'];
        }

        if ($a['pure'] && !$b['pure']) {
            return $this->literalMatches($a['raw'], $b['raw']);
        }
        if (!$a['pure'] && $b['pure']) {
            return $this->literalMatches($b['raw'], $a['raw']);
        }

        if ($a['literals'] !== [] && $b['literals'] !== []) {
            if (array_intersect($a['literals'], $b['literals']) === []) {
                return false;
            }
        }

        return $this->rangesIntersect($a, $b);
    }

    private function literalMatches(string $literal, string $shapePattern): bool
    {
        $regex = $this->segmentRegex($shapePattern);

        return $regex !== null && preg_match($regex, $literal) === 1;
    }

    /**
     * 把段模板编译为段级正则（token → 字符类）
     */
    private function segmentRegex(string $segment): ?string
    {
        $quoted = preg_quote($segment, '#');
        $quoted = (string) preg_replace_callback(
            '/\\\\\{([a-z_]+)\\\\\}/',
            static function (array $m): string {
                $token = $m[1];
                if (str_contains($token, 'catsegsingle')) {
                    return '[^/]+';
                }

                return Token::pattern($token) ?? '[^/]+';
            },
            $quoted
        );

        return '#^' . $quoted . '$#u';
    }

    private function rangesIntersect(array $a, array $b): bool
    {
        $min = max($a['min'], $b['min']);
        $maxA = $a['max'];
        $maxB = $b['max'];

        if ($maxA === null && $maxB === null) {
            return true;
        }

        $max = $maxA === null ? $maxB : ($maxB === null ? $maxA : min($maxA, $maxB));

        return $min <= (int) $max;
    }
}
