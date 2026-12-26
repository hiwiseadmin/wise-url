<?php

declare(strict_types=1);

namespace wise\url\http;

use wise\url\core\Compiler;
use wise\url\core\Normalizer;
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

    public function __construct(
        private SchemeRepository $schemes,
        private AliasRepository $aliases,
        private RedirectRepository $redirects,
        private EntityRegistry $entities,
        private ?Generator $generator = null,
        private bool $enabled = true,
    ) {
    }

    public function resolve(string $path, int $siteId = 0, string $host = '', string $app = ''): ResolvedUrl
    {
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

        $resolved = $this->resolveByScheme($rest, $siteId, $prefix, $host, $app);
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

        return $types;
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

    private function resolveByScheme(string $rest, int $siteId, string $prefix, string $host = '', string $app = ''): ?ResolvedUrl
    {
        $scheme = $this->schemeFor($siteId, $prefix, $host);
        if ($scheme === null) {
            return null;
        }

        $candidates = [];
        foreach ($scheme->rules as $type => $variants) {
            foreach ($variants as $variant => $pattern) {
                $candidates[] = [
                    'type'    => (string) $type,
                    'variant' => (string) $variant,
                    'pattern' => (string) $pattern,
                    'tokens'  => substr_count($pattern, '{'),
                ];
            }
        }

        usort($candidates, static function (array $a, array $b): int {
            return $a['tokens'] <=> $b['tokens'] ?: strlen($b['pattern']) <=> strlen($a['pattern']);
        });

        $compiler = new Compiler($scheme->suffix);

        foreach ($candidates as $candidate) {
            $tokens = $compiler->match($candidate['pattern'], $rest);
            if ($tokens === null) {
                continue;
            }

            $provider = $this->entities->get($candidate['type'], $app);
            if ($provider === null) {
                continue;
            }

            $entity = $provider->resolve($tokens, $siteId);
            if ($entity === null) {
                continue;
            }

            $id = (int) ($entity['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            return ResolvedUrl::ok(
                $candidate['type'],
                $id,
                max(1, (int) ($tokens['page'] ?? 1))
            );
        }

        return null;
    }
}
