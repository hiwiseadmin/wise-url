<?php

declare(strict_types=1);

namespace wise\url\http;

/**
 * 空间调度决策结果
 *
 * 包只产出「该调用谁 / 该跳去哪 / 该返回什么状态」，
 * 真正的实例化与响应由宿主 dispatch 完成。
 */
final class SpaceAction
{
    /**
     * @param array<string, mixed> $params
     */
    public function __construct(
        public readonly mixed $handler = null,
        public readonly array $params = [],
        public readonly ?string $redirect = null,
        public readonly int $status = 200,
        public readonly string $type = '',
        public readonly int $id = 0,
        public readonly int $page = 1,
    ) {
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function call(mixed $handler, array $params = [], string $type = '', int $id = 0, int $page = 1): self
    {
        return new self($handler, $params, null, 200, $type, $id, $page);
    }

    public static function redirect(string $target, int $status = 301): self
    {
        return new self(null, [], $target, $status);
    }

    public static function gone(): self
    {
        return new self(null, [], null, 410);
    }

    public static function notFound(): self
    {
        return new self(null, [], null, 404);
    }

    public function isRedirect(): bool
    {
        return $this->redirect !== null && $this->redirect !== '';
    }

    public function isFound(): bool
    {
        return $this->handler !== null && $this->status === 200;
    }

    public function isGone(): bool
    {
        return $this->status === 410;
    }

    public function isNotFound(): bool
    {
        return $this->status === 404;
    }
}
