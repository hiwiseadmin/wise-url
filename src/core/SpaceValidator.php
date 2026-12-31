<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 空间校验（纯函数）
 *
 * 只做「单条空间 + 已占用列表」的规则判断，不查库；
 * 取数与事务编排由 SpaceService 负责，便于单测与复用。
 */
final class SpaceValidator
{
    public const RESERVED_PREFIXES = [
        'admin',
        'api',
        'plugin',
        'member',
        'install',
        'captcha',
        'statics',
    ];

    /**
     * @param Space[]                $occupied 同 host 下已存在的空间（服务层负责取数）
     * @param array<string, mixed>   $config
     * @param Space[]                $siblings 同 site 下的全量空间（跨域名冲突只有它能看见）；
     *                                         为空时退化为 $occupied，保持旧调用方行为
     *
     * @return array{errors: array<int, string>, warnings: array<int, string>, duplicates: array<int, string>}
     *         duplicates 单独返回、**不并入 errors**：是否拒绝由 `space.unique_content` 决定
     *         （off 忽略 / warn 提示 / enforce 拒绝），校验函数保持无策略。
     */
    public static function validate(Space $candidate, array $occupied = [], array $config = [], array $siblings = []): array
    {
        $errors     = [];
        $warnings   = [];
        $duplicates = [];

        $host   = Normalizer::host($candidate->host);
        $prefix = Normalizer::prefix($candidate->prefix);

        if ($candidate->siteId < 0) {
            $errors[] = 'site_id 不能为负数（0 = 全局 / 插件默认站点）';
        }
        if (trim($candidate->app) === '') {
            $errors[] = 'app（插件标识）不能为空';
        } elseif (preg_match('/^[a-z][a-z0-9_.-]{0,49}$/', trim($candidate->app)) !== 1) {
            $errors[] = 'app（插件标识）格式不合法：仅允许小写字母开头的字母/数字/下划线/中划线/点，最长 50：'
                . $candidate->app;
        }

        if ($host !== '') {
            if (!self::isValidHost($host)) {
                $errors[] = '域名格式不合法：' . $host;
            }

            if (str_starts_with($host, '*.')) {
                if (empty($config['allow_wildcard'])) {
                    $errors[] = '当前配置不允许通配域名：' . $host;
                }
                if (strlen($host) <= 2) {
                    $errors[] = '通配域名不能为空：' . $host;
                }
            }

            $allowed = array_values(array_filter(array_map(
                static fn ($item): string => Normalizer::host((string) $item),
                (array) ($config['allowed_hosts'] ?? [])
            )));

            if ($allowed !== [] && !self::hostAllowed($host, $allowed)) {
                $errors[] = '域名不在白名单内：' . $host;
            }
        }

        $prefixBody = trim($prefix, '/');
        if ($prefixBody !== ''
            && preg_match('#^[a-z0-9][a-z0-9_-]*(?:/[a-z0-9][a-z0-9_-]*)*$#', $prefixBody) !== 1) {
            $errors[] = 'URL 前缀只能包含小写字母、数字、下划线、中划线，段之间用单个斜杠，且不能以斜杠结尾：'
                . $prefix;
        }

        $first = self::firstSegment($prefix);
        $reserved = array_map(
            static fn ($item): string => strtolower(trim((string) $item, '/')),
            (array) ($config['reserved_prefixes'] ?? self::RESERVED_PREFIXES)
        );

        if ($first !== '' && in_array($first, $reserved, true)) {
            if ($host === '') {
                $errors[] = '前缀属于系统保留路径：/' . $first
                    . '（空 host 是主域名空间，占用会截胡主域名后台/接口，请改用其它前缀）';
            } else {
                $warnings[] = sprintf(
                    '前缀 /%s 属于系统保留路径：因已绑定域名 %s，仅在该域名下生效；'
                    . '若后台/接口也部署在该域名，请确认此路径不会被本空间截胡',
                    $first,
                    $host
                );
            }
        }

        foreach ($occupied as $space) {
            if (!$space instanceof Space || $space->id === $candidate->id) {
                continue;
            }
            if (Normalizer::host($space->host) !== $host) {
                continue;
            }

            $occupiedPrefix = Normalizer::prefix($space->prefix);

            if ($space->app !== $candidate->app && $prefix === '/' && $occupiedPrefix === '/') {
                $errors[] = sprintf(
                    '域名 %s 的根目录已被插件 %s（站点 %d）占用：根空间独占，同一域名只允许一个根空间',
                    $host === '' ? '*' : $host,
                    $space->app,
                    $space->siteId
                );
                continue;
            }

            if ($occupiedPrefix === $prefix) {
                $errors[] = sprintf(
                    '空间 %s 已被插件 %s（站点 %d）占用',
                    ($host === '' ? '*' : $host) . $prefix,
                    $space->app,
                    $space->siteId
                );
                continue;
            }

            if ($occupiedPrefix === '/') {
                $warnings[] = sprintf(
                    '域名 %s 已有插件 %s（站点 %d）的根空间：本空间只接管 %s 前缀，'
                    . '该前缀下的请求不再回落对方，请确认两边的 URL 不重叠',
                    $host === '' ? '*' : $host,
                    $space->app,
                    $space->siteId,
                    $prefix
                );
            }
        }

        $siblings = $siblings !== [] ? $siblings : $occupied;

        $sameScope = array_filter(
            $siblings,
            static fn ($space): bool => $space instanceof Space
                && $space->id !== $candidate->id
                && $space->siteId === $candidate->siteId
                && $space->app === $candidate->app
        );

        if ($candidate->canonical && $candidate->status) {
            foreach ($sameScope as $space) {
                if ($space->status && $space->canonical) {
                    $duplicates[] = sprintf(
                        '站点 %d 的 %s 已有归一目标 %s：同一消费方只能有一条 canonical 空间',
                        $candidate->siteId,
                        $candidate->app,
                        $space->label()
                    );
                }
            }
        }

        if ($candidate->status) {
            foreach ($sameScope as $space) {
                if ($space->status && $space->prefix === $prefix && $space->host !== $host) {
                    $duplicates[] = sprintf(
                        '前缀 %s 已被 %s 绑定在域名 %s：同一前缀不能同时挂在两个域名上（重复内容）',
                        $prefix,
                        $candidate->app,
                        $space->label()
                    );
                }
            }
        }

        if ($candidate->status && $host !== '') {
            foreach ($sameScope as $space) {
                if (!$space->status || $space->host === $host || $space->prefix === $prefix) {
                    continue;
                }

                if (str_starts_with($space->prefix, $prefix) || str_starts_with($prefix, $space->prefix)) {
                    $warnings[] = sprintf(
                        '%s 的前缀 %s 与本空间的 %s 互为覆盖：若两者指向同一份内容，会同时出页面',
                        $space->label(),
                        $space->prefix,
                        $prefix
                    );
                }
            }
        }

        if ($candidate->canonical && $host === '') {
            $errors[] = 'canonical 必须绑定具体域名，空 host 只能作为兜底空间';
        }

        if ($host !== '' && str_starts_with($host, 'www.')) {
            $warnings[] = '使用 www 域名时请显式声明 canonical，非规范域将按 301 归一';
        }
        if ($prefix === '/' && $host !== '') {
            $warnings[] = '根空间会接管该域名下所有未命中路径，请确认没有其它插件共用该域名';
        }

        return [
            'errors'     => array_values(array_unique($errors)),
            'warnings'   => array_values(array_unique($warnings)),
            'duplicates' => array_values(array_unique($duplicates)),
        ];
    }

    /**
     * 域名格式：允许 `*.` 通配前缀；标签仅小写字母/数字/中划线，不以下划线开头或结尾
     */
    public static function isValidHost(string $host): bool
    {
        $host = Normalizer::host($host);
        if ($host === '') {
            return true;
        }

        $test = str_starts_with($host, '*.') ? substr($host, 2) : $host;
        if ($test === '' || strlen($test) > 253) {
            return false;
        }

        foreach (explode('.', $test) as $label) {
            if ($label === '' || strlen($label) > 63) {
                return false;
            }
            if (preg_match('/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?$/', $label) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string[] $allowed
     */
    public static function hostAllowed(string $host, array $allowed): bool
    {
        $host = Normalizer::host($host);

        foreach ($allowed as $pattern) {
            $pattern = Normalizer::host($pattern);
            if ($pattern === $host) {
                return true;
            }
            if (str_starts_with($pattern, '*.') && Normalizer::hostMatches($pattern, $host)) {
                return true;
            }
        }

        return false;
    }

    private static function firstSegment(string $prefix): string
    {
        $trimmed = trim(Normalizer::prefix($prefix), '/');
        if ($trimmed === '') {
            return '';
        }

        return explode('/', $trimmed)[0];
    }
}
