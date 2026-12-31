<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 根文件匹配结果（只读 DTO）
 *
 * 状态语义：
 *   - miss      ：不命中，调用方应放行到原有调度链路
 *   - hit       ：命中，可服务
 *   - denied    ：文件存在但不可服务（越界 / 扩展名不在白名单等），返回 404
 *   - too_large ：文件存在但超过大小上限，返回 413
 */
final class RootFile
{
    public const STATUS_MISS      = 'miss';
    public const STATUS_HIT       = 'hit';
    public const STATUS_DENIED    = 'denied';
    public const STATUS_TOO_LARGE = 'too_large';

    public function __construct(
        public readonly string $status = self::STATUS_MISS,
        public readonly string $path = '',
        public readonly string $name = '',
        public readonly string $ext = '',
        public readonly int $size = 0,
        public readonly int $mtime = 0,
    ) {
    }

    public static function miss(): self
    {
        return new self(self::STATUS_MISS);
    }

    public static function denied(string $name = '', string $ext = ''): self
    {
        return new self(self::STATUS_DENIED, '', $name, $ext);
    }

    public static function tooLarge(string $name, string $ext, int $size, int $mtime): self
    {
        return new self(self::STATUS_TOO_LARGE, '', $name, $ext, $size, $mtime);
    }

    public static function hit(string $path, string $name, string $ext, int $size, int $mtime): self
    {
        return new self(self::STATUS_HIT, $path, $name, $ext, $size, $mtime);
    }

    public function isHit(): bool
    {
        return $this->status === self::STATUS_HIT;
    }

    public function isMiss(): bool
    {
        return $this->status === self::STATUS_MISS;
    }
}
