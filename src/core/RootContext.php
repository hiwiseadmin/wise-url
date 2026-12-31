<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 虚拟根目录解析上下文
 *
 * 插件注册的根目录解析器（`Url::rootDir()`）通过本对象决定：
 *   - 当前是哪个插件 / 域名 / 前缀；
 *   - 入口来自 URL 空间（`space`）还是插件路由（`plugin`，即 `/plugin/{ident}/`）；
 *   - 对应站点与空间 ID（插件路由入口为 0）。
 *
 * 只读 DTO，不依赖框架与数据库；是否按空间区分目录完全由插件决定。
 */
final class RootContext
{
    public const ENTRY_SPACE  = 'space';
    public const ENTRY_PLUGIN = 'plugin';

    public readonly string $app;
    public readonly string $host;
    public readonly string $prefix;
    public readonly string $entry;
    public readonly int $siteId;
    public readonly int $spaceId;

    public function __construct(
        string $app,
        string $host = '',
        string $prefix = '/',
        string $entry = self::ENTRY_SPACE,
        int $siteId = 0,
        int $spaceId = 0,
    ) {
        $this->app     = trim($app);
        $this->host    = Normalizer::host($host);
        $this->prefix  = Normalizer::prefix($prefix);
        $this->entry   = $entry === self::ENTRY_PLUGIN ? self::ENTRY_PLUGIN : self::ENTRY_SPACE;
        $this->siteId  = max(0, $siteId);
        $this->spaceId = max(0, $spaceId);
    }

    /**
     * URL 空间入口（SpaceDispatch）
     */
    public static function forSpace(Space $space): self
    {
        return new self(
            $space->app,
            $space->host,
            $space->prefix,
            self::ENTRY_SPACE,
            $space->siteId,
            $space->id,
        );
    }

    /**
     * 插件路由入口（`/plugin/{ident}/`）
     */
    public static function forPlugin(string $app, string $host = '', string $mountPrefix = ''): self
    {
        $app    = trim($app);
        $prefix = trim($mountPrefix) !== '' ? $mountPrefix : '/plugin/' . $app . '/';

        return new self($app, $host, $prefix, self::ENTRY_PLUGIN, 0, 0);
    }

    /**
     * 请求级缓存键（不含根目录值，仅标识上下文）
     */
    public function key(): string
    {
        return implode('|', [$this->app, $this->entry, $this->spaceId, $this->host, $this->prefix]);
    }
}
