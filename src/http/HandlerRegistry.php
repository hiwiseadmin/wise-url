<?php

declare(strict_types=1);

namespace wise\url\http;

use wise\url\core\Normalizer;

/**
 * 前台处理器注册表
 *
 * 三种注册面，全部由消费方在插件 `register()` 阶段写入：
 *   - handler(type)  ：URL 规则反解成功后的实体处理器（content/category/tag/page）
 *   - entry(path)    ：空间内的固定入口（feed/search/preview），按 app 隔离
 *   - fallback(app)  ：未命中规则时的兜底入口（过渡期交给插件自己的解析器）
 *
 * 只存字符串（`Class@method`）或 callable，不做实例化——包不依赖宿主控制器类。
 */
final class HandlerRegistry
{
    /** @var array<string, string|callable> 全局（所有 app 共用） */
    private array $handlers = [];

    /** @var array<string, array<string, string|callable>> app => type => handler */
    private array $appHandlers = [];

    /** @var array<string, array<string, string|callable>> app => path => handler */
    private array $entries = [];

    /** @var array<string, array<string, string|callable>> app => path => handler（精确匹配，不接管子路径） */
    private array $exactEntries = [];

    /** @var array<string, string|callable> */
    private array $fallbacks = [];

    /**
     * 注册实体处理器
     *
     * `$app` 为空 = 全局注册（所有消费方共用，兼容旧调用）；
     * 传 app 时只对该插件的空间生效，并优先于全局注册 —— 两个插件注册同一 type
     * 时不再互相覆盖（否则后 `boot()` 的插件会静默抢走别人的实体处理器）。
     */
    public function handler(string $type, string|callable $handler, string $app = ''): void
    {
        $type = trim($type);
        if ($type === '') {
            return;
        }

        $app = trim($app);
        if ($app === '') {
            $this->handlers[$type] = $handler;

            return;
        }

        $this->appHandlers[$app][$type] = $handler;
    }

    /**
     * 注册固定入口
     *
     * `$exact=false`（默认）沿用既有前缀语义：`feed` 同时命中 `feed/2`；
     * `$exact=true` 只精确匹配该路径，不接管子路径（如 `tag` 只命中 `/tag`，
     * 把 `/tag/{alias}/` 交还规则引擎）。
     */
    public function entry(string $path, string|callable $handler, string $app = '', bool $exact = false): void
    {
        $app  = trim($app);
        $norm = Normalizer::path($path);

        if ($exact) {
            $this->exactEntries[$app][$norm] = $handler;

            return;
        }

        $this->entries[$app][$norm] = $handler;
    }

    public function fallback(string $app, string|callable $handler): void
    {
        $this->fallbacks[trim($app)] = $handler;
    }

    /**
     * 取实体处理器（先本 app 专属，再回落全局）
     */
    public function findHandler(string $type, string $app = ''): string|callable|null
    {
        $type = trim($type);
        $app  = trim($app);

        if ($app !== '' && isset($this->appHandlers[$app][$type])) {
            return $this->appHandlers[$app][$type];
        }

        return $this->handlers[$type] ?? null;
    }

    /**
     * 固定入口：最长路径优先，支持 `feed` 命中 `feed/index` / `feed/2`
     *
     * 先查本 app 专属入口；未命中再回落全局入口（app 为空注册）。
     */
    public function findEntry(string $path, string $app = ''): string|callable|null
    {
        $path  = Normalizer::path($path);
        $app   = trim($app);
        $entries = $this->entries[$app] ?? [];
        $exact   = $this->exactEntries[$app] ?? [];

        if ($entries !== [] || $exact !== []) {
            $handler = $this->matchEntry($entries, $exact, $path);
            if ($handler !== null) {
                return $handler;
            }
        }

        if ($app !== '' && (isset($this->entries['']) || isset($this->exactEntries['']))) {
            return $this->matchEntry($this->entries[''] ?? [], $this->exactEntries[''] ?? [], $path);
        }

        return null;
    }

    /**
     * 在一组入口里做最长路径匹配（精确入口只匹配自身，不接管子路径）
     *
     * @param array<string, string|callable> $entries
     * @param array<string, string|callable> $exactEntries
     */
    private function matchEntry(array $entries, array $exactEntries, string $path): string|callable|null
    {
        if ($path === '') {
            return $entries[''] ?? $exactEntries[''] ?? null;
        }

        $candidates = [];
        foreach ($entries as $key => $handler) {
            if ((string) $key !== '') {
                $candidates[] = ['key' => (string) $key, 'handler' => $handler, 'exact' => false];
            }
        }
        foreach ($exactEntries as $key => $handler) {
            if ((string) $key !== '') {
                $candidates[] = ['key' => (string) $key, 'handler' => $handler, 'exact' => true];
            }
        }

        usort($candidates, static function (array $a, array $b): int {
            return strlen($b['key']) <=> strlen($a['key'])
                ?: ($b['exact'] ? 1 : 0) <=> ($a['exact'] ? 1 : 0);
        });

        foreach ($candidates as $candidate) {
            $key = $candidate['key'];
            if ($candidate['exact']) {
                if ($path === $key) {
                    return $candidate['handler'];
                }
                continue;
            }
            if ($path === $key || str_starts_with($path, $key . '/')) {
                return $candidate['handler'];
            }
        }

        return null;
    }

    public function findFallback(string $app): string|callable|null
    {
        return $this->fallbacks[trim($app)] ?? null;
    }

    /**
     * 已注册 handler 的实体类型
     *
     * `$app` 为空 = 全局视图（诊断用）；传 app 时 = 本 app 专属 ∪ 全局。
     *
     * 解析侧据此判断「本空间能否走规则引擎」：
     * `array_intersect(types($space->app), Dispatcher::activeRuleTypes(...))` 为空 =
     * 该空间的生效方案没有任何已注册处理器，说明插件尚未 Provider 化，应整段交给 fallback。
     *
     * @return array<int, string>
     */
    public function types(?string $app = null): array
    {
        $types = array_map('strval', array_keys($this->handlers));

        $app = trim((string) $app);
        if ($app !== '') {
            $types = array_merge($types, array_map('strval', array_keys($this->appHandlers[$app] ?? [])));
        }

        return array_values(array_unique($types));
    }

    /**
     * 是否已注册任何实体处理器
     *
     * ⚠️ 全局表统计，仅用于诊断 / CLI 展示；**不要用它做调度决策**（会漏掉 app 专属注册）。
     * 调度判定请用 {@see types($app)} 与 {@see Dispatcher::activeRuleTypes()} 的交集。
     */
    public function hasHandlers(): bool
    {
        return $this->handlers !== [];
    }

    /**
     * 已注册入口路径清单（普通入口 + 精确入口，不含空路径的空间根入口）
     *
     * 供诊断命令检查「public/ 根物理文件是否遮蔽了空间入口」等场景。
     *
     * @return array<int, string>
     */
    public function entryPaths(): array
    {
        $paths = [];

        foreach ([$this->entries, $this->exactEntries] as $groups) {
            foreach ($groups as $appEntries) {
                foreach ($appEntries as $path => $handler) {
                    $path = (string) $path;
                    if ($path !== '') {
                        $paths[$path] = true;
                    }
                }
            }
        }

        return array_keys($paths);
    }

    /**
     * @return array{handlers: array<string, string|callable>, entries: array<string, array<string, string|callable>>, fallbacks: array<string, string|callable>}
     */
    public function all(): array
    {
        return [
            'handlers'  => $this->handlers,
            'entries'   => $this->entries,
            'fallbacks' => $this->fallbacks,
        ];
    }

    public function reset(): void
    {
        $this->handlers     = [];
        $this->appHandlers  = [];
        $this->entries      = [];
        $this->exactEntries = [];
        $this->fallbacks    = [];
    }
}
