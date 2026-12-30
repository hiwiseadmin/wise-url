<?php

declare(strict_types=1);

namespace wise\url\http;

/**
 * 按站点过滤的实体提供者（可选能力）
 *
 * 默认的 {@see EntityProviderInterface::ids()} / count() 是全局的；
 * 多站点插件在重建索引 / 估算切换影响面时，需要只处理当前 site_id 的实体。
 * 实现本接口后，wise-url 会优先调用 idsForSite() / countForSite()。
 */
interface SiteScopedEntityProviderInterface extends EntityProviderInterface
{
    /**
     * 指定站点需要重建索引的实体主键
     *
     * @return iterable<int|string>
     */
    public function idsForSite(int $siteId): iterable;

    /**
     * 指定站点的实体总数
     */
    public function countForSite(int $siteId): int;
}
