<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 空间解析（纯函数）
 *
 * 匹配优先级：
 *   1. 精确 host > 通配 host（`*.example.com`）> 空 host 主域名空间
 *   2. 同一 host 下前缀最长优先
 *   3. 仍并列时 id 小者优先（保证结果稳定）
 *
 * 空 host 不再作为任意域名兜底：主域名请求会被映射成空串参与匹配，
 * 其它域名只认显式的 host / 通配 host 空间。
 *
 * 不依赖框架与数据库，宿主可自行决定空间列表的取数方式。
 */
final class SpaceResolver
{
    /**
     * @param Space[] $spaces
     */
    public static function resolve(
        string $host,
        string $path,
        array $spaces,
        string $primaryHost = ''
    ): ?Space {
        $host        = Normalizer::host($host);
        $primaryHost = Normalizer::host($primaryHost);

        $matchHost = ($primaryHost !== '' && $host === $primaryHost) ? '' : $host;

        $matched = [];
        foreach ($spaces as $space) {
            if (!$space instanceof Space || !$space->status) {
                continue;
            }
            if (!self::matchesHost($space->host, $matchHost)) {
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

        usort($matched, static function (Space $a, Space $b) use ($matchHost): int {
            $rank = self::hostRank($a->host, $matchHost) <=> self::hostRank($b->host, $matchHost);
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
     * 空 host 只匹配主域名标识（空串），不再匹配任意域名
     */
    private static function matchesHost(string $pattern, string $host): bool
    {
        $pattern = Normalizer::host($pattern);
        $host    = Normalizer::host($host);

        return $pattern === ''
            ? $host === ''
            : Normalizer::hostMatches($pattern, $host);
    }

    /**
     * 0=精确，1=通配，2=空 host 主域名空间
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
