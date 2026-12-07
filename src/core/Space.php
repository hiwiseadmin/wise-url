<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * URL 空间（只读 DTO）
 *
 * 一个空间 = `(host, prefix, site_id)` 的唯一组合，归属唯一插件（app）。
 * 空间只描述「对外 URL 长什么样」，不参与 DNS、站点归属与跳转决策。
 */
final class Space
{
    public function __construct(
        public readonly int $id = 0,
        public readonly string $host = '',
        public readonly string $prefix = '/',
        public readonly int $siteId = 0,
        public readonly string $app = '',
        public readonly int $schemeId = 0,
        public readonly bool $canonical = false,
        public readonly bool $status = true,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            Normalizer::host((string) ($row['host'] ?? '')),
            Normalizer::prefix((string) ($row['prefix'] ?? '/')),
            (int) ($row['site_id'] ?? 0),
            trim((string) ($row['app'] ?? '')),
            (int) ($row['active_scheme_id'] ?? $row['scheme_id'] ?? 0),
            (int) ($row['canonical'] ?? 0) === 1,
            (int) ($row['status'] ?? 1) === 1,
        );
    }

    /**
     * @return array{id:int,host:string,prefix:string,site_id:int,app:string,active_scheme_id:int,canonical:int,status:int}
     */
    public function toArray(): array
    {
        return [
            'id'               => $this->id,
            'host'             => $this->host,
            'prefix'           => $this->prefix,
            'site_id'          => $this->siteId,
            'app'              => $this->app,
            'active_scheme_id' => $this->schemeId,
            'canonical'        => $this->canonical ? 1 : 0,
            'status'           => $this->status ? 1 : 0,
        ];
    }

    public function isRoot(): bool
    {
        return $this->prefix === '/';
    }

    public function isActive(): bool
    {
        return $this->status;
    }

    public function withStatus(bool $status): self
    {
        return new self(
            $this->id,
            $this->host,
            $this->prefix,
            $this->siteId,
            $this->app,
            $this->schemeId,
            $this->canonical,
            $status,
        );
    }

    public function withScheme(int $schemeId): self
    {
        return new self(
            $this->id,
            $this->host,
            $this->prefix,
            $this->siteId,
            $this->app,
            $schemeId,
            $this->canonical,
            $this->status,
        );
    }

    /**
     * 人类可读标识：`host/prefix`
     */
    public function label(): string
    {
        return ($this->host === '' ? '*' : $this->host) . $this->prefix;
    }
}
