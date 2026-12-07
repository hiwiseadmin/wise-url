<?php

declare(strict_types=1);

namespace wise\url\exception;

/**
 * 结构化业务异常
 *
 * 不携带 HTTP 语义：消费方自行把 code 映射为状态码（409/400/403…），
 * CLI 直接输出 code，AI Agent 依据 code 决策。
 */
class UrlException extends \RuntimeException
{
    public const PREFIX_TAKEN       = 'URL_PREFIX_TAKEN';
    public const SCOPE_DENIED       = 'URL_SCOPE_DENIED';
    public const SCHEME_MISSING     = 'URL_SCHEME_MISSING';
    public const RULE_INVALID       = 'URL_RULE_INVALID';
    public const RULE_CONFLICT      = 'URL_RULE_CONFLICT';
    public const NOT_FOUND          = 'URL_NOT_FOUND';
    public const SPACE_TAKEN        = 'URL_SPACE_TAKEN';
    public const SPACE_CONFLICT     = 'URL_SPACE_CONFLICT';
    public const HOST_NOT_ALLOWED   = 'URL_HOST_NOT_ALLOWED';
    public const CANONICAL_REQUIRED = 'URL_CANONICAL_REQUIRED';
    public const PREFIX_RESERVED    = 'URL_PREFIX_RESERVED';
    public const SPACE_NOT_BOUND    = 'URL_SPACE_NOT_BOUND';

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string $errorCode,
        string $message = '',
        public readonly array $context = [],
    ) {
        parent::__construct($message !== '' ? $message : $errorCode);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function code(string $code, string $message, array $context = []): self
    {
        return new self($code, $message, $context);
    }

    /**
     * @return array{ok:bool,code:string,message:string,data:array<string,mixed>}
     */
    public function toArray(): array
    {
        return [
            'ok'      => false,
            'code'    => $this->errorCode,
            'message' => $this->getMessage(),
            'data'    => $this->context,
        ];
    }
}
