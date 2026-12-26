<?php

declare(strict_types=1);

namespace wise\url\http;

/**
 * 实体类型注册表
 *
 * 插件在 ServiceProvider::boot() 中调用 Url::extend() 注册。
 *
 * app 维度与 {@see HandlerRegistry} 同口径：
 *   - app 为空 = 全局注册（所有消费方共用，兼容旧调用）；
 *   - 传 app 时只对该插件的空间生效，并优先于全局注册 —— 两个插件注册同一
 *     type 时不再互相覆盖（否则后 boot() 的插件会静默抢走别人的 provider，
 *     生成/解析侧都用错实体语义）。
 */
final class EntityRegistry
{
    /** @var array<string, EntityProviderInterface> 全局（app 为空注册） */
    private array $providers = [];

    /** @var array<string, array<string, EntityProviderInterface>> app => type => provider */
    private array $appProviders = [];

    public function register(EntityProviderInterface $provider, string $app = ''): void
    {
        $app = trim($app);
        if ($app === '') {
            $this->providers[$provider->type()] = $provider;

            return;
        }

        $this->appProviders[$app][$provider->type()] = $provider;
    }

    public function get(string $type, string $app = ''): ?EntityProviderInterface
    {
        $app = trim($app);
        if ($app !== '' && isset($this->appProviders[$app][$type])) {
            return $this->appProviders[$app][$type];
        }

        return $this->providers[$type] ?? null;
    }

    public function has(string $type, string $app = ''): bool
    {
        return $this->get($type, $app) !== null;
    }

    /**
     * @param string $app 空 = 全局视图（全局 + 全部 app，诊断用）；非空 = 全局 + 该 app 专属
     * @return array<string, EntityProviderInterface>
     */
    public function all(string $app = ''): array
    {
        $app = trim($app);

        if ($app === '') {
            $merged = $this->providers;
            foreach ($this->appProviders as $scoped) {
                $merged = array_replace($merged, $scoped);
            }

            return $merged;
        }

        return array_replace($this->providers, $this->appProviders[$app] ?? []);
    }

    public function clear(): void
    {
        $this->providers    = [];
        $this->appProviders = [];
    }
}
