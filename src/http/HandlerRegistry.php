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

    public function entry(string $path, string|callable $handler, string $app = ''): void
    {
        $this->entries[trim($app)][Normalizer::path($path)] = $handler;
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
        $path    = Normalizer::path($path);
        $app     = trim($app);
        $entries = $this->entries[$app] ?? [];

        if ($entries !== []) {
            $handler = $this->matchEntry($entries, $path);
            if ($handler !== null) {
                return $handler;
            }
        }

        if ($app !== '' && isset($this->entries[''])) {
            return $this->matchEntry($this->entries[''], $path);
        }

        return null;
    }

    /**
     * 在一组入口里做最长路径匹配
     *
     * @param array<string, string|callable> $entries
     */
    private function matchEntry(array $entries, string $path): string|callable|null
    {
        if ($path === '') {
            return $entries[''] ?? null;
        }

        uksort($entries, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($entries as $key => $handler) {
            if ($path === $key || str_starts_with($path, $key . '/')) {
                return $handler;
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
        $this->handlers    = [];
        $this->appHandlers = [];
        $this->entries     = [];
        $this->fallbacks   = [];
    }
}
