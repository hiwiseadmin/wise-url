<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 规则值对象（规则引擎 2.0）
 *
 * 与 `ws_wise_url_rule` 行一一对应，兼容 1.0 的「模板型实体规则」默认值：
 *   - kind = entity / generate = true / stop = false / priority = 0 / status = 1
 *
 * 排序语义（解析候选顺序，也是形状交叠告警里的「先命中」判定）：
 *   priority DESC → 字面量权重 DESC → token 数 ASC → id ASC（同值保持输入顺序）
 */
final class Rule
{
    public const KIND_ENTITY   = 'entity';
    public const KIND_HANDLER  = 'handler';
    public const KIND_REDIRECT = 'redirect';

    public const KINDS = [
        self::KIND_ENTITY,
        self::KIND_HANDLER,
        self::KIND_REDIRECT,
    ];

    public const STATUS_CODES = [301, 302, 303, 307, 308];

    public const VARIANT_REDIRECT = 'redirect';

    /**
     * @param array<string, string> $constraints token => 正则约束
     */
    public function __construct(
        public readonly int $id = 0,
        public readonly string $type = '',
        public readonly string $variant = RuleParser::DETAIL,
        public readonly string $pattern = '',
        public readonly string $name = '',
        public readonly string $kind = self::KIND_ENTITY,
        public readonly ?string $regex = null,
        public readonly array $constraints = [],
        public readonly ?string $target = null,
        public readonly int $statusCode = 301,
        public readonly bool $keepQuery = false,
        public readonly bool $generate = true,
        public readonly bool $stop = false,
        public readonly int $priority = 0,
        public readonly string $pairKey = '',
        public readonly string $owner = '',
        public readonly int $status = 1,
    ) {
    }

    /**
     * 从库行 / 规范化规则数组构造（缺失字段按 1.0 默认值补齐）
     *
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        $rawConstraints = $row['constraints'] ?? [];
        if (is_string($rawConstraints)) {
            $decoded        = json_decode($rawConstraints, true);
            $rawConstraints = is_array($decoded) ? $decoded : [];
        }

        $constraints = [];
        foreach ((array) $rawConstraints as $token => $regex) {
            if (!is_string($token) || $token === '' || !is_string($regex)) {
                continue;
            }
            $regex = trim($regex);
            if ($regex !== '') {
                $constraints[$token] = $regex;
            }
        }

        $kind = trim((string) ($row['kind'] ?? self::KIND_ENTITY));

        return new self(
            id: (int) ($row['id'] ?? 0),
            type: trim((string) ($row['type'] ?? '')),
            variant: trim((string) ($row['variant'] ?? RuleParser::DETAIL)) ?: RuleParser::DETAIL,
            pattern: trim((string) ($row['pattern'] ?? '')),
            name: trim((string) ($row['name'] ?? '')),
            kind: $kind !== '' ? $kind : self::KIND_ENTITY,
            regex: self::nullableString($row['regex'] ?? null),
            constraints: $constraints,
            target: self::nullableString($row['target'] ?? null),
            statusCode: (int) ($row['status_code'] ?? 301),
            keepQuery: self::toBool($row['keep_query'] ?? false),
            generate: array_key_exists('generate', $row) ? self::toBool($row['generate']) : true,
            stop: self::toBool($row['stop'] ?? false),
            priority: (int) ($row['priority'] ?? 0),
            pairKey: (string) ($row['pair_key'] ?? ''),
            owner: (string) ($row['owner'] ?? ''),
            status: array_key_exists('status', $row) ? (int) $row['status'] : 1,
        );
    }

    /**
     * 规范化规则数组（可用于二次 normalize / 方案比对）
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'type'        => $this->type,
            'variant'     => $this->variant,
            'pattern'     => $this->pattern,
            'name'        => $this->name,
            'kind'        => $this->kind,
            'regex'       => $this->regex,
            'constraints' => $this->constraints,
            'target'      => $this->target,
            'status_code' => $this->statusCode,
            'keep_query'  => $this->keepQuery,
            'generate'    => $this->generate,
            'stop'        => $this->stop,
            'priority'    => $this->priority,
            'pair_key'    => $this->pairKey,
            'owner'       => $this->owner,
            'status'      => $this->status,
        ];
    }

    /**
     * 库写入行（不含 id；constraints 编码为 JSON；布尔转 tinyint）
     *
     * @return array<string, mixed>
     */
    public function toRow(): array
    {
        $row = $this->toArray();
        unset($row['id']);

        $row['constraints'] = $this->constraints === []
            ? null
            : json_encode($this->constraints, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $row['keep_query']  = $this->keepQuery ? 1 : 0;
        $row['generate']    = $this->generate ? 1 : 0;
        $row['stop']        = $this->stop ? 1 : 0;

        return $row;
    }

    public function isEntity(): bool
    {
        return $this->kind === self::KIND_ENTITY;
    }

    public function isHandler(): bool
    {
        return $this->kind === self::KIND_HANDLER;
    }

    public function isRedirect(): bool
    {
        return $this->kind === self::KIND_REDIRECT;
    }

    /**
     * 展示标签：[type/variant]（name 非空时附名称）
     */
    public function label(): string
    {
        $base = sprintf('[%s/%s]', $this->type, $this->variant);

        return $this->name !== '' ? $base . ' ' . $this->name : $base;
    }

    /**
     * 模板字面量权重（不含 token 的字面量字符数）：越具体越优先
     */
    public function literalWeight(): int
    {
        if ($this->pattern === '') {
            return 0;
        }

        $literal = preg_replace('/\{[a-z_]+\}/', '', $this->pattern) ?? '';

        return strlen($literal);
    }

    public function tokenCount(): int
    {
        return substr_count($this->pattern, '{');
    }

    /**
     * 候选规则排序比较器（<0 表示 $a 先命中）
     */
    public static function compare(self $a, self $b): int
    {
        return ($b->priority <=> $a->priority)
            ?: ($b->literalWeight() <=> $a->literalWeight())
            ?: ($a->tokenCount() <=> $b->tokenCount())
            ?: ($a->id <=> $b->id);
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }

        $normalized = strtolower(trim((string) $value));

        return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
    }
}
