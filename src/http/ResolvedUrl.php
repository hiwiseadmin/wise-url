<?php

declare(strict_types=1);

namespace wise\url\http;

/**
 * 解析结果 DTO
 *
 * 包只负责「路径 → 实体」，forward 到具体控制器由宿主完成，
 * 因此这里不出现任何控制器类名。
 */
final class ResolvedUrl
{
    public function __construct(
        public readonly string $type = '',
        public readonly int $id = 0,
        public readonly int $page = 1,
        public readonly ?string $redirect = null,
        public readonly int $status = 200,
    ) {
    }

    public static function ok(string $type, int $id, int $page = 1): self
    {
        return new self($type, $id, max(1, $page));
    }

    public static function redirect(string $target, int $status = 301): self
    {
        return new self('', 0, 1, $target, $status);
    }

    public static function gone(): self
    {
        return new self('', 0, 1, null, 410);
    }

    public static function notFound(): self
    {
        return new self('', 0, 1, null, 404);
    }

    public function isRedirect(): bool
    {
        return $this->redirect !== null && $this->redirect !== '';
    }

    public function isFound(): bool
    {
        return $this->status === 200 && $this->type !== '';
    }

    /**
     * @return array{type:string,id:int,page:int,redirect:?string,status:int}
     */
    public function toArray(): array
    {
        return [
            'type'     => $this->type,
            'id'       => $this->id,
            'page'     => $this->page,
            'redirect' => $this->redirect,
            'status'   => $this->status,
        ];
    }
}
