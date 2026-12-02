<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 消费方上下文（隔离键）
 *
 * 所有「配置类」读写都必须携带本对象：
 *   - app    ：消费方标识（wisecms / wisedocs / 空=全局）
 *   - siteId ：站点
 *   - prefix ：URL 前缀（同时也是 URL 空间边界）
 *
 * 运行时映射（alias / history / current）不使用 app：
 * 同一 URL 空间内一个路径只能对应一个实体，按 app 再切分会产生解析歧义。
 */
final class UrlContext
{
    public readonly string $app;

    public readonly int $siteId;

    public readonly string $prefix;

    /** 请求级空间维度：具体域名或空串（空串 = 主域名空间标识） */
    public readonly string $host;

    /** 绝对 URL 的协议 + 域名，空串表示只输出路径 */
    public readonly string $base;

    public function __construct(
        string $app = '',
        int $siteId = 0,
        string $prefix = '/',
        string $host = '',
        string $base = '',
    ) {
        $this->app    = trim($app);
        $this->siteId = $siteId;
        $this->prefix = Normalizer::prefix($prefix);
        $this->host   = Normalizer::host($host);
        $this->base   = rtrim(trim($base), '/');
    }

    /**
     * 创建并规范化（前缀统一为 `/xxx/`）
     */
    public static function make(string $app = '', int $siteId = 0, string $prefix = '/', string $host = '', string $base = ''): self
    {
        return new self($app, $siteId, $prefix, $host, $base);
    }

    public function withApp(string $app): self
    {
        return new self($app, $this->siteId, $this->prefix, $this->host, $this->base);
    }

    public function withPrefix(string $prefix): self
    {
        return new self($this->app, $this->siteId, $prefix, $this->host, $this->base);
    }

    public function withSite(int $siteId): self
    {
        return new self($this->app, $siteId, $this->prefix, $this->host, $this->base);
    }

    public function withHost(string $host): self
    {
        return new self($this->app, $this->siteId, $this->prefix, $host, $this->base);
    }

    public function withBase(string $base): self
    {
        return new self($this->app, $this->siteId, $this->prefix, $this->host, $base);
    }

    /**
     * 是否为全局作用域
     */
    public function isGlobal(): bool
    {
        return $this->app === '';
    }

    /**
     * 稳定标识（用于锁键、确认令牌）
     */
    public function key(): string
    {
        $key = $this->app . '|' . $this->siteId . '|' . $this->prefix;

        return $this->host === '' ? $key : $key . '|' . $this->host;
    }

    /**
     * 归属校验：绑定行的 app 是否属于本上下文
     *
     * app 为空表示「全局配置」，任何消费方都可读；写操作另行校验。
     */
    public function owns(string $ownerApp): bool
    {
        $ownerApp = trim($ownerApp);

        return $ownerApp === '' || $this->app === '' || $ownerApp === $this->app;
    }

    /**
     * @return array{app:string,site_id:int,prefix:string,host:string}
     */
    public function toArray(): array
    {
        return [
            'app'     => $this->app,
            'site_id' => $this->siteId,
            'prefix'  => $this->prefix,
            'host'    => $this->host,
        ];
    }
}
