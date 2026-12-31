<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 方案（Scheme）值对象
 *
 * 规则引擎 2.0 起，一个方案 = 前缀 + 后缀 + 一组有序规则条目（{@see Rule}）。
 * 为兼容 1.0 调用方，仍保留 `rules` 旧形态（`type => variant => pattern`，仅实体规则）
 * 与 `patternFor()/hasVariant()/firstPageVariant()/allPatterns()` 访问方法；
 * 2.0 新字段与多条规则、redirect/handler 规则从 `ruleList` 读取。
 */
final class Scheme
{
    public const MODE_STATELESS = 'stateless';
    public const MODE_TRACKED   = 'tracked';
    public const MODE_INDEXED   = 'indexed';

    /**
     * 2.0 有序规则列表（按 Rule::compare 排序）
     *
     * @var array<int, Rule>
     */
    public readonly array $ruleList;

    /**
     * @param array<string, array<string, string>> $rules 1.0 兼容形态（实体规则 pattern 映射）
     * @param array<int, Rule>                     $ruleList 2.0 富规则列表；为空时由 $rules 派生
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
        array $ruleList = [],
    ) {
        $this->ruleList = $ruleList !== []
            ? self::sortRules($ruleList)
            : self::rulesFromLegacyMap($rules);
    }

    /**
     * 方案转数组（与 Space::toArray() / Rule::toArray() 对齐）
     *
     * `rules` 保留 1.0 兼容映射；2.0 有序规则列表放在 `rule_list`。
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'            => $this->id,
            'app'           => $this->app,
            'prefix'        => $this->prefix,
            'name'          => $this->name,
            'mode'          => $this->mode,
            'suffix'        => $this->suffix,
            'version'       => $this->version,
            'source_preset' => $this->sourcePreset,
            'rules'         => $this->rules,
            'rule_list'     => array_map(static fn (Rule $rule): array => $rule->toArray(), $this->ruleList),
        ];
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
            $type = trim((string) ($rule['type'] ?? ''));
            if ($type === '') {
                continue;
            }
            if ((int) ($rule['archived'] ?? 0) === 1) {
                continue;
            }

            $item = Rule::fromArray($rule);
            if ($item->pattern === '' && ($item->regex === null || $item->regex === '')) {
                continue;
            }

            $rules[] = $item;
        }

        $legacy = self::legacyMap($rules);
        $rules  = self::sortRules($rules);

        return new self(
            id: (int) ($row['id'] ?? 0),
            app: (string) ($row['app'] ?? ''),
            prefix: (string) ($row['prefix'] ?? '/'),
            name: (string) ($row['name'] ?? ''),
            mode: (string) ($row['mode'] ?? self::MODE_TRACKED),
            suffix: (string) ($row['suffix'] ?? '.html'),
            rules: $legacy,
            version: (int) ($row['version'] ?? 1),
            sourcePreset: (string) ($row['source_preset'] ?? ''),
            ruleList: $rules,
        );
    }

    /**
     * 从 preset 定义构造（用于「预览」与「入库前试算」）
     *
     * 预设可声明 `tokens`（name => 正则），构造时注册到 Token 运行时注册表；
     * `rules` 同时兼容 1.0 字符串映射与 2.0 规则数组列表。
     *
     * @param array<string, mixed> $preset
     */
    public static function fromPreset(array $preset, string $id, string $prefix = '/', RuleParser $parser = new RuleParser()): self
    {
        if (isset($preset['tokens']) && is_array($preset['tokens'])) {
            Token::registerMany($preset['tokens']);
        }

        $normalized = (new RuleNormalizer($parser))->normalize((array) ($preset['rules'] ?? []), '');

        $ruleList = [];
        foreach ($normalized['rules'] as $item) {
            $rule = Rule::fromArray($item);
            if ($rule->type === '') {
                continue;
            }
            $ruleList[] = $rule;
        }

        $legacy = self::legacyMap($ruleList);
        $ruleList = self::sortRules($ruleList);

        return new self(
            id: 0,
            app: '',
            prefix: $prefix,
            name: (string) ($preset['label'] ?? $id),
            mode: (string) ($preset['mode'] ?? self::MODE_TRACKED),
            suffix: (string) ($preset['suffix'] ?? '.html'),
            rules: $legacy,
            version: 1,
            sourcePreset: $id,
            ruleList: $ruleList,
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
        foreach ($this->ruleList as $rule) {
            if ($rule->pattern !== '') {
                $patterns[] = $rule->pattern;
            }
        }

        if ($patterns === []) {
            foreach ($this->rules as $variants) {
                foreach ($variants as $pattern) {
                    $patterns[] = $pattern;
                }
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * 按 type 取实体规则（用于生成侧 Phase 3 升级；当前旧运行期仍读 $rules 映射）
     *
     * @return array<int, Rule>
     */
    public function rulesOfType(string $type): array
    {
        $out = [];
        foreach ($this->ruleList as $rule) {
            if ($rule->type === $type) {
                $out[] = $rule;
            }
        }

        return $out;
    }

    /**
     * @param array<int, Rule> $rules
     * @return array<int, Rule>
     */
    private static function sortRules(array $rules): array
    {
        $rules = array_values($rules);
        usort($rules, static fn (Rule $a, Rule $b): int => Rule::compare($a, $b));

        return $rules;
    }

    /**
     * 由 1.0 兼容映射派生规则列表（直接 new Scheme(..., rules) 的旧调用方 / 测试）
     *
     * @param array<string, array<string, string>> $map
     * @return array<int, Rule>
     */
    private static function rulesFromLegacyMap(array $map): array
    {
        $rules = [];
        foreach ($map as $type => $variants) {
            if (!is_array($variants)) {
                continue;
            }
            foreach ($variants as $variant => $pattern) {
                if (!is_string($pattern) || $pattern === '') {
                    continue;
                }
                $rules[] = new Rule(
                    type: (string) $type,
                    variant: (string) $variant,
                    pattern: $pattern,
                    pairKey: $type . ':default',
                );
            }
        }

        return self::sortRules($rules);
    }

    /**
     * 由富规则列表构建 1.0 兼容映射（仅实体规则，优先 generate=1 / 高优先级）
     *
     * @param array<int, Rule> $rules 已排序
     * @return array<string, array<string, string>>
     */
    private static function legacyMap(array $rules): array
    {
        $map      = [];
        $generate = [];

        foreach ($rules as $rule) {
            if (!$rule->isEntity() || !$rule->status || $rule->pattern === '') {
                continue;
            }

            $type    = $rule->type;
            $variant = $rule->variant;

            if (!isset($map[$type][$variant])) {
                $map[$type][$variant]      = $rule->pattern;
                $generate[$type][$variant] = $rule->generate;
                continue;
            }

            if ($rule->generate && !($generate[$type][$variant] ?? false)) {
                $map[$type][$variant]      = $rule->pattern;
                $generate[$type][$variant] = true;
            }
        }

        return $map;
    }
}
