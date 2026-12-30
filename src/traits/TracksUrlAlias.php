<?php

declare(strict_types=1);

namespace wise\url\traits;

use wise\url\core\Scheme;
use wise\url\core\Space;
use wise\url\Url;

/**
 * 实体 URL 变更记账
 *
 * 用法（插件模型）：
 *
 * ```php
 * class Content extends Model
 * {
 *     use \wise\url\traits\TracksUrlAlias;
 *
 *     protected function urlTrackType(): string { return 'content'; }
 *
 *     // 两个钩子由模型自行实现并转发（见下方说明与 README）
 *     protected static function onAfterWrite($model): void { $model->urlTrackSync(); }
 *     protected static function onAfterDelete($model): void { $model->urlTrackOrphan(); }
 * }
 * ```
 *
 * 采用「重算比对」而非字段监听：
 * 改 slug、换栏目、改发布时间、改规则模板导致 URL 变化，都能被捕获。
 *
 * 铁律：任何异常都不得冒泡到业务写入路径。
 */
trait TracksUrlAlias
{

    protected function urlTrackSync(): void
    {
        try {
            if (!$this->urlTrackEnabled()) {
                return;
            }

            $type = $this->urlTrackType();
            if ($type === '') {
                return;
            }

            $siteId = $this->urlTrackSiteId();
            $prefix = $this->urlTrackPrefix();
            $host   = $this->urlTrackHost();

            if ($this->urlTrackMode($siteId, $prefix, $host) === Scheme::MODE_STATELESS) {
                return;
            }

            $origin = $this->urlTrackOrigin();
            if ($origin === []) {
                return;
            }

            $id = (int) $this->getKey();
            if ($id <= 0) {
                return;
            }

            $generator = Url::generator($siteId, $prefix, null, $host, $this->urlTrackApp());

            $oldPath = $generator->relative($type, $origin);
            $newPath = $generator->relative($type, $this->getData());

            if ($oldPath === null || $newPath === null) {
                return;
            }
            if ($oldPath === $newPath) {
                return;
            }

            Url::aliases()->pushHistory($siteId, $prefix, $type, $id, $oldPath, $this->urlTrackVersion(), false, $host);
            Url::aliases()->purgeCurrentEntity($siteId, $prefix, $type, $id, $host);
        } catch (\Throwable) {
        }
    }

    protected function urlTrackOrphan(): void
    {
        try {
            $type = $this->urlTrackType();
            if ($type === '') {
                return;
            }

            $id = (int) $this->getKey();
            if ($id <= 0) {
                return;
            }

            $siteId = $this->urlTrackSiteId();
            $prefix = $this->urlTrackPrefix();
            $host   = $this->urlTrackHost();

            if ($this->urlTrackMode($siteId, $prefix, $host) === Scheme::MODE_STATELESS) {
                return;
            }

            $aliases = Url::aliases();

            $aliases->markOrphan($siteId, $prefix, $type, $id, $host);

            $data = is_array($this->getData()) ? $this->getData() : [];
            if ($data === []) {
                $data = $this->urlTrackOrigin();
            }
            if ($data !== []) {
                try {
                    $path = Url::generator($siteId, $prefix, null, $host, $this->urlTrackApp())
                        ->relative($type, $data);
                    if ($path !== null && $path !== '') {
                        $aliases->pushHistory($siteId, $prefix, $type, $id, $path, $this->urlTrackVersion(), true, $host);
                    }
                } catch (\Throwable) {
                }
            }

            $aliases->purgeCurrentEntity($siteId, $prefix, $type, $id, $host);
        } catch (\Throwable) {
        }
    }

    /**
     * 实体所属生效方案的运行模式（无方案 / 读取失败按 tracked 处理）
     */
    protected function urlTrackMode(int $siteId, string $prefix, string $host = ''): string
    {
        try {
            $mode = Url::schemes()->activeByPrefix($siteId, $prefix, $host)?->mode;
        } catch (\Throwable) {
            $mode = null;
        }

        return in_array($mode, [Scheme::MODE_STATELESS, Scheme::MODE_TRACKED, Scheme::MODE_INDEXED], true)
            ? $mode
            : Scheme::MODE_TRACKED;
    }

    /**
     * 变更前的数据快照（用于重算旧 URL）
     *
     * @return array<string, mixed>
     */
    protected function urlTrackOrigin(): array
    {
        if (!method_exists($this, 'getOrigin')) {
            return [];
        }

        $origin = $this->getOrigin();

        return is_array($origin) ? $origin : [];
    }

    protected function urlTrackEnabled(): bool
    {
        return true;
    }

    /**
     * 实体类型（必须覆写，与插件注册的类型一致）
     */
    protected function urlTrackType(): string
    {
        return '';
    }

    protected function urlTrackSiteId(): int
    {
        $data = $this->getData();

        return (int) ($data['site_id'] ?? 0);
    }

    protected function urlTrackPrefix(): string
    {
        $space = $this->urlTrackSpace();

        if ($space !== null) {
            return $space->prefix;
        }

        return (string) (Url::config()['web']['prefix'] ?? '/');
    }

    /**
     * 实体所属空间域名（空串 = 主域名空间 / 无法判定时的兜底）
     *
     * 账本按 (site, host, prefix, path) 隔离：写入必须带精确 host，
     * 否则双域名部署下两个空间会共享同一份 history（跨域名 301 串用）。
     */
    protected function urlTrackHost(): string
    {
        return $this->urlTrackSpace()?->host ?? '';
    }

    /**
     * 实体所属空间（站点 + app）
     *
     * 解析顺序：
     *   1. 当前请求命中的空间（`request->url_space`，前台 / 空间内编辑）——最准确；
     *   2. 该站点该 app 的唯一空间（单空间站点的后台编辑）；
     *   3. 无法判定（多空间且无请求上下文）→ null，调用方退回配置默认。
     */
    protected function urlTrackSpace(): ?Space
    {
        $app = $this->urlTrackApp();
        if ($app === '') {
            return null;
        }

        $siteId = $this->urlTrackSiteId();

        try {
            if (function_exists('request')) {
                $current = request()->url_space ?? null;

                if (is_array($current)
                    && trim((string) ($current['app'] ?? '')) === $app
                    && (int) ($current['site_id'] ?? 0) === $siteId) {
                    return new Space(
                        0,
                        (string) ($current['host'] ?? ''),
                        (string) ($current['prefix'] ?? '/'),
                        $siteId,
                        $app
                    );
                }
            }
        } catch (\Throwable) {
        }

        try {
            $spaces = Url::spaces()->list($siteId, $app);
            if (count($spaces) === 1) {
                return $spaces[0];
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * 实体所属插件的空间标识
     *
     * 覆写后按「站点 + app」唯一定位空间，使写入前缀与解析前缀同口径。
     */
    protected function urlTrackApp(): string
    {
        return '';
    }

    protected function urlTrackVersion(): int
    {
        return 1;
    }
}
