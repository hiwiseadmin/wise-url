<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 内置方案（Preset）
 *
 * 只读、不入库；id 形如 `{owner}.{name}`（如 `system.html`）。
 * 消费方注册时只写 name，owner 由注册来源自动注入。
 */
final class Preset
{
    /** @var array<string, array<string, mixed>> */
    private array $presets;

    private RuleParser $parser;

    /**
     * @param array<string, array<string, mixed>> $presets
     */
    public function __construct(array $presets = [], ?RuleParser $parser = null)
    {
        $this->presets = $presets;
        $this->parser  = $parser ?? new RuleParser();
    }

    /**
     * 注册（消费方只写 name，owner 自动拼接）
     *
     * 注意：预设声明的自定义 token 不在构造/注册阶段全局登记（避免未使用的预设
     * 与宿主插件同名 token 冲突），而是在 `Scheme::fromPreset()` 真正解析该预设时登记。
     *
     * @param array<string, mixed> $definition
     */
    public function register(string $owner, string $name, array $definition): void
    {
        $owner = $this->normalizeOwner($owner);
        $name  = $this->normalizeName($name);

        $definition['owner'] = $owner;

        $this->presets[$owner . '.' . $name] = $definition;
    }

    public function has(string $id): bool
    {
        return isset($this->presets[$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $id): ?array
    {
        return $this->presets[$id] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        return $this->presets;
    }

    /**
     * 解析为 Scheme（含 | 拆分）
     */
    public function toScheme(string $id, string $prefix = '/'): ?Scheme
    {
        $preset = $this->get($id);
        if ($preset === null) {
            return null;
        }

        return Scheme::fromPreset($preset, $id, $prefix, $this->parser);
    }

    /**
     * 解析后的规则（规范化富规则列表；兼容 1.0 字符串映射与 2.0 数组格式）
     *
     * @return array<int, array<string, mixed>>
     */
    public function rules(string $id): array
    {
        $preset = $this->get($id);
        if ($preset === null) {
            return [];
        }

        return (new RuleNormalizer($this->parser))
            ->normalize((array) ($preset['rules'] ?? []), '')['rules'];
    }

    /**
     * 预设声明的自定义 token（name => 正则）
     *
     * @return array<string, string>
     */
    public function tokens(string $id): array
    {
        $preset = $this->get($id);
        if ($preset === null || !isset($preset['tokens']) || !is_array($preset['tokens'])) {
            return [];
        }

        $tokens = [];
        foreach ($preset['tokens'] as $name => $regex) {
            if (is_string($name) && is_string($regex)) {
                $tokens[$name] = $regex;
            }
        }

        return $tokens;
    }

    /**
     * 校验 name：不允许分隔符 `.`
     */
    public function normalizeName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException('preset name 不能为空');
        }
        if (str_contains($name, '.')) {
            throw new \InvalidArgumentException('preset name 不允许包含 "."：' . $name);
        }
        if (preg_match('/^[a-z0-9_-]+$/', $name) !== 1) {
            throw new \InvalidArgumentException('preset name 只允许 a-z 0-9 _ -：' . $name);
        }

        return $name;
    }

    private function normalizeOwner(string $owner): string
    {
        $owner = trim($owner);
        if ($owner === '') {
            return 'system';
        }
        if (preg_match('/^[a-z0-9_-]+$/', $owner) !== 1) {
            throw new \InvalidArgumentException('preset owner 只允许 a-z 0-9 _ -：' . $owner);
        }

        return $owner;
    }
}
