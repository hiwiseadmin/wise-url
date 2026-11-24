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
    /** @var array<string, string|callable> */
    private array $handlers = [];

    /** @var array<string, array<string, string|callable>> app => path => handler */
    private array $entries = [];

    /** @var array<string, string|callable> */
    private array $fallbacks = [];

    public function handler(string $type, string|callable $handler): void
    {
        $type = trim($type);
        if ($type !== '') {
            $this->handlers[$type] = $handler;
        }
    }

    public function entry(string $path, string|callable $handler, string $app = ''): void
    {
        $this->entries[trim($app)][Normalizer::path($path)] = $handler;
    }

    public function fallback(string $app, string|callable $handler): void
    {
        $this->fallbacks[trim($app)] = $handler;
    }

    public function findHandler(string $type): string|callable|null
    {
        return $this->handlers[trim($type)] ?? null;
    }

    /**
     * 固定入口：最长路径优先，支持 `feed` 命中 `feed/index` / `feed/2`
     */
    public function findEntry(string $path, string $app = ''): string|callable|null
    {
        $path    = Normalizer::path($path);
        $entries = $this->entries[trim($app)] ?? [];
        if ($entries === []) {
            return null;
        }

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
     * 是否已注册任何实体处理器
     *
     * 过渡期优化：插件只注册 fallback、尚未 Provider 化时，直接交给插件自己的
     * 解析器，避免 wise-url 规则与旧实现不一致产生错误 301。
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
        $this->handlers  = [];
        $this->entries   = [];
        $this->fallbacks = [];
    }
}
