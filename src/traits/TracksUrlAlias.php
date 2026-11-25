<?php

declare(strict_types=1);

namespace wise\url\traits;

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

            $origin = $this->urlTrackOrigin();
            if ($origin === []) {
                return;
            }

            $id = (int) $this->getKey();
            if ($id <= 0) {
                return;
            }

            $generator = Url::generator($siteId, $prefix);

            $oldPath = $generator->relative($type, $origin);
            $newPath = $generator->relative($type, $this->getData());

            if ($oldPath === null || $newPath === null) {
                return;
            }
            if ($oldPath === $newPath) {
                return;
            }

            Url::aliases()->pushHistory($siteId, $prefix, $type, $id, $oldPath, $this->urlTrackVersion());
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

            Url::aliases()->markOrphan($this->urlTrackSiteId(), $this->urlTrackPrefix(), $type, $id);
        } catch (\Throwable) {
        }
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
        $app = $this->urlTrackApp();

        if ($app !== '') {
            try {
                $spaces = Url::spaces()->list($this->urlTrackSiteId(), $app);
                if (count($spaces) === 1) {
                    return $spaces[0]->prefix;
                }
            } catch (\Throwable) {
            }
        }

        return (string) (Url::config()['web']['prefix'] ?? '/');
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
