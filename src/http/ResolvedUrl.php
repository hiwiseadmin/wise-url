<?php

declare(strict_types=1);

namespace wise\url\http;

/**
 * 解析结果 DTO
 *
 * 包只负责「路径 → 实体」，forward 到具体控制器由宿主完成，
 * 因此这里不出现任何控制器类名。
 *
 * 规则引擎 2.0 起增加：
 *   - `kind`：`entity`（默认，解析到实体）/ `handler`（规则直接交处理器）
 *   - `tokens`：规则捕获的 token（handler 规则透传给处理器）
 */
final class ResolvedUrl
{
    public const KIND_ENTITY   = 'entity';
    public const KIND_HANDLER  = 'handler';
    public const KIND_REDIRECT = 'redirect';

    /**
     * @param array<string, string> $tokens
     */
    public function __construct(
        public readonly string $type = '',
        public readonly int $id = 0,
        public readonly int $page = 1,
        public readonly ?string $redirect = null,
        public readonly int $status = 200,
        public readonly string $kind = self::KIND_ENTITY,
        public readonly array $tokens = [],
    ) {
    }

    public static function ok(string $type, int $id, int $page = 1): self
    {
        return new self($type, $id, max(1, $page), null, 200, self::KIND_ENTITY);
    }

    /**
     * 规则级 handler 命中（不依赖实体表，携带捕获 tokens 给处理器）
     *
     * @param array<string, string> $tokens
     */
    public static function handler(string $type, array $tokens = []): self
    {
        return new self($type, 0, 1, null, 200, self::KIND_HANDLER, $tokens);
    }

    public static function redirect(string $target, int $status = 301): self
    {
        return new self('', 0, 1, $target, $status, self::KIND_REDIRECT);
    }

    public static function gone(): self
    {
        return new self('', 0, 1, null, 410, '');
    }

    public static function notFound(): self
    {
        return new self('', 0, 1, null, 404, '');
    }

    public function isRedirect(): bool
    {
        return $this->redirect !== null && $this->redirect !== '';
    }

    public function isFound(): bool
    {
        return $this->status === 200 && $this->type !== '';
    }

    public function isHandler(): bool
    {
        return $this->kind === self::KIND_HANDLER;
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
