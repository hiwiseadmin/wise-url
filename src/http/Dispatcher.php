<?php

declare(strict_types=1);

namespace wise\url\http;

use wise\url\core\Compiler;
use wise\url\core\Normalizer;
use wise\url\core\RedirectTarget;
use wise\url\core\Scheme;
use wise\url\storage\repository\AliasRepository;
use wise\url\storage\repository\RedirectRepository;
use wise\url\storage\repository\SchemeRepository;

/**
 * 路径解析器（解析瀑布）
 *
 * ```
 * 1. 最长前缀匹配 → 剥离
 * 2. 手工别名（tracked / indexed）
 * 3. 当前索引（仅 indexed）
 * 4. 当前方案规则反解（所有模式）
 * 5. 历史 URL → 301 / 410（tracked / indexed）
 * 6. 手工 301（tracked / indexed）
 * 7. 404
 * ```
 *
 * `stateless` 模式只做规则反解，不读账本表；`enabled=false` 时直接回落 404（由宿主旧路由承接）。
 */
class Dispatcher
{
    /**
     * 同站点前缀列表（实例级缓存）
     *
     * 注意作用域：Url::dispatcher() 每次调用都新建实例，因此这里只在
     * 「同一次 resolve 内多次调用 splitPrefix」时生效，不承担跨请求缓存
     * ——跨请求缓存会在常驻运行时（Swoole）导致新增/停用空间不生效。
     */
    private array $cachedPrefixes = [];

    /**
     * 生效方案实例缓存（siteId|prefix|host）
     *
     * `SpaceDispatcher` 会先问 {@see activeRuleTypes()} 再 {@see resolve()}，
     * 两次都要读方案；缓存避免同一请求重复查库。与 `$cachedPrefixes` 同作用域：
     * 只在一个 Dispatcher 实例内有效（`Url::dispatcher()` 每次新建，常驻运行时安全）。
     *
     * @var array<string, \wise\url\core\Scheme|null>
     */
    private array $cachedSchemes = [];

    /** @var array<int, array<string, mixed>> 最近一次 resolve 的规则匹配轨迹（供 --trace / 测试） */
    private array $trace = [];

    /** @var callable|null 轨迹回调 */
    private $traceCallback = null;

    public function __construct(
        private SchemeRepository $schemes,
        private AliasRepository $aliases,
        private RedirectRepository $redirects,
        private EntityRegistry $entities,
        private ?Generator $generator = null,
        private bool $enabled = true,
    ) {
    }

    /**
     * @param string        $query 原请求查询串（keep_query 的 redirect 规则使用）
     * @param callable|null $trace 轨迹回调：每尝试一条规则调用一次
     */
    public function resolve(
        string $path,
        int $siteId = 0,
        string $host = '',
        string $app = '',
        string $query = '',
        ?callable $trace = null
    ): ResolvedUrl {
        $this->trace         = [];
        $this->traceCallback = $trace;

        if (!$this->enabled) {
            return ResolvedUrl::notFound();
        }

        [$prefix, $rest] = $this->splitPrefix($path, $siteId, $host);

        if ($prefix === null) {
            return ResolvedUrl::notFound();
        }

        $mode       = $this->modeFor($siteId, $prefix, $host);
        $useLedger  = $mode !== Scheme::MODE_STATELESS;
        $useCurrent = $mode === Scheme::MODE_INDEXED;

        if ($useLedger) {
            $alias = $this->aliases->findAlias($siteId, $prefix, $rest, $host);
            if ($alias !== null) {
                return ResolvedUrl::ok((string) $alias['entity_type'], (int) $alias['entity_id']);
            }

            if ($useCurrent) {
                $current = $this->aliases->findCurrent($siteId, $prefix, $rest, $host);
                if ($current !== null) {
                    return ResolvedUrl::ok((string) $current['entity_type'], (int) $current['entity_id']);
                }
            }
        }

        $resolved = $this->resolveByScheme($rest, $siteId, $prefix, $host, $app, $query);
        if ($resolved !== null) {
            return $resolved;
        }

        if (!$useLedger) {
            return ResolvedUrl::notFound();
        }

        $history = $this->aliases->findHistory($siteId, $prefix, $rest, $host);

        if ($history === null && $prefix !== '/') {
            $history = $this->aliases->findHistory($siteId, '/', $rest, $host);
        }
        if ($history !== null) {
            if ((int) ($history['orphan'] ?? 0) === 1) {
                return ResolvedUrl::gone();
            }

            $this->aliases->touchHistory((int) $history['id']);

            $target = $this->historyTarget($history, $siteId, $prefix, $host, $app, $useCurrent);
            if ($target !== null && Normalizer::path($target) !== Normalizer::path($rest)) {
                return ResolvedUrl::redirect($this->external(Normalizer::join($prefix, $target)));
            }
        }

        $redirect = $this->redirects->match($siteId, $prefix, $rest, $host);
        if ($redirect !== null) {
            $raw = (string) $redirect['target'];

            $target = preg_match('#^(?:https?:)?//#i', $raw) === 1
                ? $raw
                : $this->external(Normalizer::join($prefix, $raw));

            return ResolvedUrl::redirect($target, $redirect['status']);
        }

        return ResolvedUrl::notFound();
    }

    /**
     * 跳转目标必须是「站内绝对路径」
     *
     * `Normalizer::join()` 产出的是内部路径（无首尾斜杠），直接作为 301 目标
     * 会被宿主的安全校验判为非站内地址，也会被浏览器按相对路径解析。
     */
    private function external(string $path): string
    {
        return '/' . ltrim($path, '/');
    }
    
    /**
     * 前缀匹配：最长优先
     *
     * @return array{0:?string,1:string}
     */
    public function splitPrefix(string $path, int $siteId = 0, string $host = ''): array
    {
        $host     = Normalizer::host($host);
        $cacheKey = $siteId . '|' . $host;

        if (!isset($this->cachedPrefixes[$cacheKey])) {
            $this->cachedPrefixes[$cacheKey] = $this->schemes->allPrefixes($siteId, $host);
        }

        $prefixes = [];
        foreach ($this->cachedPrefixes[$cacheKey] as $row) {
            $value = (string) ($row['prefix'] ?? '');
            if ($value !== '') {
                $prefixes[] = $value;
            }
        }

        if ($prefixes === []) {
            $prefixes = ['/'];
        }

        $prefixes = array_values(array_unique($prefixes));
        usort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($prefixes as $candidate) {
            $rest = Normalizer::stripPrefix($path, $candidate);
            if ($rest !== null) {
                return [Normalizer::prefix($candidate), $rest];
            }
        }

        return [null, ''];
    }

    /**
     * @param array<string, mixed> $history
     */
    private function historyTarget(array $history, int $siteId, string $prefix, string $host = '', string $app = '', bool $useCurrent = true): ?string
    {
        $type = (string) ($history['entity_type'] ?? '');
        $id   = (int) ($history['entity_id'] ?? 0);

        if ($type === '' || $id <= 0) {
            return null;
        }

        if ($useCurrent) {
            $current = $this->aliases->currentPath($siteId, $prefix, $type, $id, $host);
            if ($current !== null) {
                return $current;
            }
        }

        if ($this->generator === null) {
            return null;
        }

        $provider = $this->entities->get($type, $app);
        if ($provider === null) {
            return null;
        }

        $entity = $provider->find($id);
        if ($entity === null) {
            return null;
        }

        return $this->generator->withApp($app)->withContext($siteId, $prefix, '', $host)->relative($type, $entity);
    }

    /**
     * 当前前缀生效方案覆盖的实体类型
     *
     * 供 `SpaceDispatcher` 判定「本空间能否走规则引擎」：只有**本空间方案里出现、
     * 且宿主注册过 handler** 的类型，才说明该插件已 Provider 化。不能用全局
     * `HandlerRegistry::hasHandlers()` —— handler 按 type 全局注册，没有 app 维度，
     * 任一插件注册都会把其它插件尚未 Provider 化的空间推进引擎，反解到别人的实体。
     *
     * @return array<int, string>
     */
    public function activeRuleTypes(int $siteId, string $prefix, string $host = ''): array
    {
        if (!$this->enabled) {
            return [];
        }

        $scheme = $this->schemeFor($siteId, $prefix, $host);
        if ($scheme === null) {
            return [];
        }

        $types = [];
        foreach (array_keys($scheme->rules) as $type) {
            $type = (string) $type;
            if ($type !== '') {
                $types[] = $type;
            }
        }

        foreach ($scheme->ruleList as $rule) {
            if (!$rule->status) {
                continue;
            }
            if (($rule->isEntity() || $rule->isHandler()) && $rule->type !== '' && !in_array($rule->type, $types, true)) {
                $types[] = $rule->type;
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * 当前空间生效方案的运行模式（无方案时按 tracked 处理，保留旧账本兼容）
     */
    private function modeFor(int $siteId, string $prefix, string $host = ''): string
    {
        $mode = $this->schemeFor($siteId, $prefix, $host)?->mode ?? Scheme::MODE_TRACKED;

        return in_array($mode, [Scheme::MODE_STATELESS, Scheme::MODE_TRACKED, Scheme::MODE_INDEXED], true)
            ? $mode
            : Scheme::MODE_TRACKED;
    }

    /**
     * 生效方案（同实例内按 siteId|prefix|host 缓存一次查询）
     */
    private function schemeFor(int $siteId, string $prefix, string $host = ''): ?Scheme
    {
        $key = $siteId . '|' . Normalizer::prefix($prefix) . '|' . Normalizer::host($host);

        if (!array_key_exists($key, $this->cachedSchemes)) {
            $this->cachedSchemes[$key] = $this->schemes->activeByPrefix($siteId, $prefix, $host);
        }

        return $this->cachedSchemes[$key];
    }

    /**
     * 最近一次 resolve 的规则匹配轨迹
     *
     * @return array<int, array<string, mixed>>
     */
    public function trace(): array
    {
        return $this->trace;
    }

    /**
     * 按方案有序规则解析（规则引擎 2.0）
     *
     * 顺序：Scheme::ruleList 已按 priority DESC / 字面量权重 DESC / token 数 ASC / id ASC 排序；
     * 命中流程：regex|pattern 匹配 → constraints 校验 → kind 分派（entity/handler/redirect）。
     */
    private function resolveByScheme(
        string $rest,
        int $siteId,
        string $prefix,
        string $host = '',
        string $app = '',
        string $query = ''
    ): ?ResolvedUrl {
        $scheme = $this->schemeFor($siteId, $prefix, $host);
        if ($scheme === null) {
            return null;
        }

        $compiler = new Compiler($scheme->suffix);

        foreach ($scheme->ruleList as $rule) {
            if (!$rule->status) {
                continue;
            }

            $trace = [
                'rule_id'  => $rule->id,
                'type'     => $rule->type,
                'variant'  => $rule->variant,
                'name'     => $rule->name,
                'kind'     => $rule->kind,
                'pattern'  => $rule->pattern,
                'regex'    => $rule->regex,
                'priority' => $rule->priority,
                'outcome'  => '',
            ];

            $tokens = null;
            if ($rule->regex !== null && $rule->regex !== '') {
                $tokens = $compiler->matchRegex($rule->regex, $rest);
                if ($tokens === null) {
                    $this->recordTrace($trace, 'regex_miss');
                    continue;
                }
            } elseif ($rule->pattern !== '') {
                $tokens = $compiler->match($rule->pattern, $rest);
                if ($tokens === null) {
                    $this->recordTrace($trace, 'pattern_miss');
                    continue;
                }
            } else {
                $this->recordTrace($trace, 'no_matcher');
                continue;
            }

            if (!$compiler->constraintsPass($tokens, $rule->constraints)) {
                $this->recordTrace($trace, 'constraint_miss');
                continue;
            }

            if ($rule->isRedirect()) {
                $rendered = RedirectTarget::render(
                    (string) ($rule->target ?? ''),
                    $tokens,
                    $query,
                    $rule->keepQuery
                );
                if ($rendered === null) {
                    $this->recordTrace($trace, 'redirect_invalid');
                    continue;
                }
                if (RedirectTarget::isSelfLoop($rest, $rendered)) {
                    $this->recordTrace($trace, 'self_loop', ['target' => $rendered]);
                    continue;
                }

                $target = $this->schemeRedirectTarget($prefix, $rendered);
                if ($target === null) {
                    $this->recordTrace($trace, 'redirect_unsafe', ['target' => $rendered]);
                    continue;
                }

                $this->recordTrace($trace, 'redirect', [
                    'target' => $target,
                    'status' => $rule->statusCode,
                ]);

                return ResolvedUrl::redirect($target, $rule->statusCode);
            }

            if ($rule->isHandler()) {
                $this->recordTrace($trace, 'handler');
                return ResolvedUrl::handler($rule->type, $tokens);
            }

            $provider = $this->entities->get($rule->type, $app);
            if ($provider === null) {
                if ($rule->stop) {
                    $this->recordTrace($trace, 'stop', ['reason' => 'provider_missing']);
                    return ResolvedUrl::notFound();
                }
                $this->recordTrace($trace, 'provider_missing');
                continue;
            }

            $entity = $provider->resolve($tokens, $siteId);
            $id     = $entity === null ? 0 : (int) ($entity['id'] ?? 0);
            if ($entity === null || $id <= 0) {
                if ($rule->stop) {
                    $this->recordTrace($trace, 'stop', ['reason' => 'provider_miss']);
                    return ResolvedUrl::notFound();
                }
                $this->recordTrace($trace, 'provider_miss');
                continue;
            }

            $this->recordTrace($trace, 'matched', ['entity_id' => $id]);
            return ResolvedUrl::ok(
                $rule->type,
                $id,
                max(1, (int) ($tokens['page'] ?? 1))
            );
        }

        return null;
    }

    /**
     * 记录一条匹配轨迹（追加到 trace 并通知回调）
     *
     * @param array<string, mixed> $trace
     * @param array<string, mixed> $extra
     */
    private function recordTrace(array $trace, string $outcome, array $extra = []): void
    {
        $entry = array_merge($trace, ['outcome' => $outcome], $extra);
        $this->trace[] = $entry;

        if ($this->traceCallback !== null) {
            ($this->traceCallback)($entry);
        }
    }

    /**
     * scheme redirect 目标适配空间前缀
     *
     * 外部目标（http(s)://、//host/...）原样返回；站内目标按空间前缀拼接，
     * 同时保留目标自带的查询串与锚点（不走 Normalizer::path 以免被裁掉）。
     */
    private function schemeRedirectTarget(string $prefix, string $rendered): ?string
    {
        $rendered = trim($rendered);
        if ($rendered === '') {
            return null;
        }
        if (RedirectTarget::isExternal($rendered)) {
            return $rendered;
        }
        if (!str_starts_with($rendered, '/')) {
            return null;
        }

        if (!preg_match('#^([^?\#]*)(\?[^\#]*)?(\#.*)?$#', $rendered, $m)) {
            return null;
        }

        $path   = (string) ($m[1] ?? '');
        $suffix = (string) ($m[2] ?? '') . (string) ($m[3] ?? '');
        if ($path === '') {
            return null;
        }

        return $this->external(Normalizer::join($prefix, $path)) . $suffix;
    }
}
