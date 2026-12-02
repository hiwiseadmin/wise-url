<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 方案（Scheme）值对象
 *
 * 一个方案 = 前缀 + 后缀 + 一组「类型 → 变体 → 模板」。
 * rules 结构：
 *
 * ```php
 * [
 *   'content'  => ['detail' => '/article/{catdir}/{slug}.html'],
 *   'category' => [
 *       'list'    => '/category/{catdir}/',
 *       'archive' => '/category/{catdir}/list_{page}.html',
 *   ],
 * ]
 * ```
 */
final class Scheme
{
    public const MODE_STATELESS = 'stateless';
    public const MODE_TRACKED   = 'tracked';
    public const MODE_INDEXED   = 'indexed';

    /**
     * @param array<string, array<string, string>> $rules
     */
    public function __construct(
        public readonly int $id,
        public readonly string $app,
        public readonly string $prefix,
        public readonly string $name,
        public readonly string $mode = self::MODE_TRACKED,
        public readonly string $suffix = '.html',
        public readonly array $rules = [],
        public readonly int $version = 1,
        public readonly string $sourcePreset = '',
    ) {
    }

    /**
     * 从库行 + 规则行构造
     *
     * @param array<string, mixed>              $row
     * @param array<int, array<string, mixed>>  $ruleRows
     */
    public static function fromRows(array $row, array $ruleRows): self
    {
        $rules = [];
        foreach ($ruleRows as $rule) {
            $type    = (string) ($rule['type'] ?? '');
            $variant = (string) ($rule['variant'] ?? RuleParser::DETAIL);
            $pattern = (string) ($rule['pattern'] ?? '');

            if ($type === '' || $pattern === '') {
                continue;
            }

            $rules[$type][$variant] = $pattern;
        }

        return new self(
            id: (int) ($row['id'] ?? 0),
            app: (string) ($row['app'] ?? ''),
            prefix: (string) ($row['prefix'] ?? '/'),
            name: (string) ($row['name'] ?? ''),
            mode: (string) ($row['mode'] ?? self::MODE_TRACKED),
            suffix: (string) ($row['suffix'] ?? '.html'),
            rules: $rules,
            version: (int) ($row['version'] ?? 1),
            sourcePreset: (string) ($row['source_preset'] ?? ''),
        );
    }

    /**
     * 从 preset 定义构造（用于「预览」与「入库前试算」）
     *
     * @param array<string, mixed> $preset
     */
    public static function fromPreset(array $preset, string $id, string $prefix = '/', RuleParser $parser = new RuleParser()): self
    {
        $rules = [];
        foreach ((array) ($preset['rules'] ?? []) as $type => $rule) {
            $parsed = $parser->parse((string) $type, (string) $rule);
            if ($parsed !== []) {
                $rules[(string) $type] = $parsed;
            }
        }

        return new self(
            id: 0,
            app: '',
            prefix: $prefix,
            name: (string) ($preset['label'] ?? $id),
            mode: (string) ($preset['mode'] ?? self::MODE_TRACKED),
            suffix: (string) ($preset['suffix'] ?? '.html'),
            rules: $rules,
            version: 1,
            sourcePreset: $id,
        );
    }

    public function patternFor(string $type, string $variant): ?string
    {
        $pattern = $this->rules[$type][$variant] ?? null;

        return is_string($pattern) && $pattern !== '' ? $pattern : null;
    }

    public function hasVariant(string $type, string $variant): bool
    {
        return $this->patternFor($type, $variant) !== null;
    }

    /**
     * 第 1 页应使用哪个变体
     *
     * 有独立 list 模板 → list；只有 archive → archive；否则 detail。
     */
    public function firstPageVariant(string $type): ?string
    {
        if ($this->hasVariant($type, RuleParser::LIST)) {
            return RuleParser::LIST;
        }
        if ($this->hasVariant($type, RuleParser::ARCHIVE)) {
            return RuleParser::ARCHIVE;
        }
        if ($this->hasVariant($type, RuleParser::DETAIL)) {
            return RuleParser::DETAIL;
        }

        return null;
    }

    /**
     * 是否只有 archive 模板（第 1 页需保留页码）
     */
    public function archiveOnly(string $type): bool
    {
        return $this->hasVariant($type, RuleParser::ARCHIVE)
            && !$this->hasVariant($type, RuleParser::LIST)
            && !$this->hasVariant($type, RuleParser::DETAIL);
    }

    public function tracked(): bool
    {
        return $this->mode !== self::MODE_STATELESS;
    }

    public function indexed(): bool
    {
        return $this->mode === self::MODE_INDEXED;
    }

    /**
     * 该方案用到的全部模板
     *
     * @return array<int, string>
     */
    public function allPatterns(): array
    {
        $patterns = [];
        foreach ($this->rules as $variants) {
            foreach ($variants as $pattern) {
                $patterns[] = $pattern;
            }
        }

        return array_values(array_unique($patterns));
    }
}
