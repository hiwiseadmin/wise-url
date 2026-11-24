<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 空间解析（纯函数）
 *
 * 匹配优先级：
 *   1. 精确 host > 通配 host（`*.example.com`）> 空 host 兜底
 *   2. 同一 host 下前缀最长优先
 *   3. 仍并列时 id 小者优先（保证结果稳定）
 *
 * 不依赖框架与数据库，宿主可自行决定空间列表的取数方式。
 */
final class SpaceResolver
{
    /**
     * @param Space[] $spaces
     */
    public static function resolve(string $host, string $path, array $spaces): ?Space
    {
        $host = Normalizer::host($host);

        $matched = [];
        foreach ($spaces as $space) {
            if (!$space instanceof Space || !$space->status) {
                continue;
            }
            if (!self::matchesHost($space->host, $host)) {
                continue;
            }
            if (Normalizer::stripPrefix($path, $space->prefix) === null) {
                continue;
            }

            $matched[] = $space;
        }

        if ($matched === []) {
            return null;
        }

        usort($matched, static function (Space $a, Space $b) use ($host): int {
            $rank = self::hostRank($a->host, $host) <=> self::hostRank($b->host, $host);
            if ($rank !== 0) {
                return $rank;
            }

            $length = strlen(Normalizer::prefix($b->prefix)) <=> strlen(Normalizer::prefix($a->prefix));
            if ($length !== 0) {
                return $length;
            }

            return $a->id <=> $b->id;
        });

        return $matched[0];
    }

    /**
     * 去掉空间前缀后的剩余路径（未命中返回 null）
     */
    public static function rest(Space $space, string $path): ?string
    {
        return Normalizer::stripPrefix($path, $space->prefix);
    }

    /**
     * 空 host 视为「任意域名兜底」
     */
    private static function matchesHost(string $pattern, string $host): bool
    {
        $pattern = Normalizer::host($pattern);

        return $pattern === '' || Normalizer::hostMatches($pattern, $host);
    }

    /**
     * 0=精确，1=通配，2=空 host 兜底
     */
    private static function hostRank(string $pattern, string $host): int
    {
        $pattern = Normalizer::host($pattern);

        if ($pattern === '') {
            return 2;
        }
        if (str_starts_with($pattern, '*.')) {
            return 1;
        }

        return Normalizer::hostMatches($pattern, $host) ? 0 : 3;
    }
}
