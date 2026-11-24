<?php

declare(strict_types=1);

namespace wise\url\service\dto;

/**
 * 切换/回滚执行结果
 */
final class SwitchResult implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly bool $ok,
        public readonly string $code,
        public readonly string $message = '',
        public readonly int $fromSchemeId = 0,
        public readonly int $toSchemeId = 0,
        public readonly int $durationMs = 0,
        public readonly array $data = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function done(int $from, int $to, int $durationMs, array $data = []): self
    {
        return new self(true, 'URL_SWITCH_DONE', '切换完成', $from, $to, $durationMs, $data);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ok'             => $this->ok,
            'code'           => $this->code,
            'message'        => $this->message,
            'from_scheme_id' => $this->fromSchemeId,
            'to_scheme_id'   => $this->toSchemeId,
            'duration_ms'    => $this->durationMs,
            'data'           => $this->data,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
