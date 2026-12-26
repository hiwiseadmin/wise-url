<?php

declare(strict_types=1);

namespace wise\url\service\dto;

/**
 * 切换预演报告
 *
 * 结构化返回，渲染由消费方决定（页面、CLI、Agent 各取所需）。
 */
final class SwitchReport implements \JsonSerializable
{
    /**
     * @param array<int, array{type:string,variant:string,from:string,to:string}> $ruleDiff
     * @param array<int, string> $errors   阻止切换的问题
     * @param array<int, string> $warnings 不阻止但需知悉
     */
    public function __construct(
        public readonly string $app,
        public readonly int $siteId,
        public readonly string $prefix,
        public readonly int $fromSchemeId,
        public readonly int $targetSchemeId,
        public readonly array $ruleDiff,
        public readonly int $affectedEntities,
        public readonly array $errors,
        public readonly array $warnings,
        public readonly string $confirmToken,
        public readonly int $expiresAt,
    ) {
    }

    public function canSwitch(): bool
    {
        return $this->errors === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'app'              => $this->app,
            'site_id'          => $this->siteId,
            'prefix'           => $this->prefix,
            'from_scheme_id'   => $this->fromSchemeId,
            'target_scheme_id' => $this->targetSchemeId,
            'rule_diff'        => $this->ruleDiff,
            'affected'         => $this->affectedEntities,
            'errors'           => $this->errors,
            'warnings'         => $this->warnings,
            'can_switch'       => $this->canSwitch(),
            'confirm_token'    => $this->confirmToken,
            'expires_at'       => $this->expiresAt,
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
