<?php

declare(strict_types=1);

namespace wise\url\http;

/**
 * 实体类型提供者
 *
 * 插件通过实现此接口把「自己的实体」接入 URL 引擎：
 *   - 提供 token 取值（生成 URL）
 *   - 提供 token 回查（反解 URL）
 *   - 提供实体读取（301 目标计算）
 */
interface EntityProviderInterface
{
    /**
     * 实体类型标识，如 content / category / doc
     */
    public function type(): string;

    /**
     * 生成 URL 所需的 token
     *
     * @param mixed $entity 模型对象或数组
     * @return array<string, scalar|null>
     */
    public function tokens($entity): array;

    /**
     * 反解：token → 实体（至少返回 ['id' => int]）
     *
     * @param array<string, string> $tokens
     * @param int                   $siteId
     * @return array<string, mixed>|null
     */
    public function resolve(array $tokens, int $siteId = 0): ?array;

    /**
     * 按主键取实体（用于 history → 当前 URL 的 301 目标计算）
     *
     * @return mixed|null
     */
    public function find(int $id);

    /**
     * 该类型是否具备分页语义
     */
    public function paginated(): bool;

    /**
     * 重建索引用：返回全部实体主键（可迭代，支持大表分批）
     *
     * @return iterable<int|string>
     */
    public function ids(): iterable;

    /**
     * 实体总数（切换预演时估算影响面，应走 COUNT 而非全量拉取）
     */
    public function count(): int;
}
