<?php

declare(strict_types=1);

namespace wise\url\http;

/**
 * 实体类型注册表
 *
 * 插件在 ServiceProvider::boot() 中调用 Url::extend() 注册。
 */
final class EntityRegistry
{
    /** @var array<string, EntityProviderInterface> */
    private array $providers = [];

    public function register(EntityProviderInterface $provider): void
    {
        $this->providers[$provider->type()] = $provider;
    }

    public function get(string $type): ?EntityProviderInterface
    {
        return $this->providers[$type] ?? null;
    }

    public function has(string $type): bool
    {
        return isset($this->providers[$type]);
    }

    /**
     * @return array<string, EntityProviderInterface>
     */
    public function all(): array
    {
        return $this->providers;
    }

    public function clear(): void
    {
        $this->providers = [];
    }
}
