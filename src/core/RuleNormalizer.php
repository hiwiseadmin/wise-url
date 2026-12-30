<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 规则输入规范化（兼容 1.0 与 2.0 两种规则定义形态）
 *
 * 输入支持两种形态（可混用）：
 *   1) 1.0 字符串映射：`['content' => '/article/{catdir}/{slug}.html', 'category' => 'a|b']`
 *      —— 沿用 `|` 拆分第 1 页 / 第 N 页；
 *   2) 2.0 规则数组列表：`[ ['type'=>'content','pattern'=>'...','priority'=>100, ...], ... ]`
 *      —— 一条定义只对应一个模板（不支持 `|`，请拆成多条）。
 *
 * 本类只做结构归一（类型/默认值/枚举/JSON 解码），不做语义校验（未知 token、
 * 正则编译、形状交叠、往返测试等由 SchemeService 负责），返回的 errors/warnings
 * 用于保存前提示，rules 中仍保留尽量完整的条目便于逐行高亮。
 */
final class RuleNormalizer
{
    private RuleParser $parser;

    public function __construct(?RuleParser $parser = null)
    {
        $this->parser = $parser ?? new RuleParser();
    }

    /**
     * @param array<int|string, mixed> $input
     * @return array{
     *     rules: array<int, array<string, mixed>>,
     *     errors: array<int, string>,
     *     warnings: array<int, string>,
     *     details: array<int, array<string, mixed>>
     * }
     */
    public function normalize(array $input, string $owner = ''): array
    {
        $rules    = [];
        $errors   = [];
        $warnings = [];
        $details  = [];
        $position = 0;

        foreach ($input as $key => $value) {
            if (is_string($value)) {
                $this->normalizeLegacy((string) $key, $value, $owner, $position, $rules, $errors, $warnings, $details);
                $position++;
                continue;
            }

            if (!is_array($value)) {
                $message = sprintf('第 %d 条规则定义无效（需为字符串或规则对象）', $position + 1);
                $errors[] = $message;
                $details[] = $this->detail($position, '', '', '', 'error', $message);
                $position++;
                continue;
            }

            $fallbackType = is_string($key) ? trim($key) : '';
            $this->normalizeRich($value, $fallbackType, $owner, $position, $rules, $errors, $warnings, $details);
            $position++;
        }

        return [
            'rules'    => $rules,
            'errors'   => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
            'details'  => $details,
        ];
    }

    /**
     * 1.0 旧格式：type => 字符串规则（支持 `|` 拆分）
     *
     * @param array<int, array<string, mixed>> $rules
     * @param array<int, string>               $errors
     * @param array<int, string>               $warnings
     * @param array<int, array<string, mixed>> $details
     */
    private function normalizeLegacy(
        string $type,
        string $rule,
        string $owner,
        int $position,
        array &$rules,
        array &$errors,
        array &$warnings,
        array &$details
    ): void {
        $type = trim($type);
        $rule = trim($rule);

        if ($type === '') {
            $message = sprintf('第 %d 条规则缺少 type', $position + 1);
            $errors[] = $message;
            $details[] = $this->detail($position, '', '', '', 'error', $message);
            return;
        }
        if ($rule === '') {
            $message = sprintf('[%s] 规则为空', $type);
            $errors[] = $message;
            $details[] = $this->detail($position, $type, '', '', 'error', $message);
            return;
        }

        try {
            $parsed = $this->parser->parse($type, $rule);
        } catch (\InvalidArgumentException $e) {
            $message = sprintf('[%s] %s', $type, $e->getMessage());
            $errors[] = $message;
            $details[] = $this->detail($position, $type, '', '', 'error', $message);
            return;
        }

        foreach ($this->parser->warnings($type, $rule) as $warning) {
            $message = sprintf('[%s] %s', $type, $warning);
            $warnings[] = $message;
            $details[] = $this->detail($position, $type, '', '', 'warning', $message);
        }

        foreach ($parsed as $variant => $pattern) {
            $variant = (string) $variant;
            $rules[] = $this->makeRule([
                'type'     => $type,
                'variant'  => $variant,
                'pattern'  => (string) $pattern,
                'pair_key' => $type . ':default',
            ], $owner);
        }
    }

    /**
     * 2.0 富规则数组
     *
     * @param array<string, mixed>             $item
     * @param array<int, array<string, mixed>> $rules
     * @param array<int, string>               $errors
     * @param array<int, string>               $warnings
     * @param array<int, array<string, mixed>> $details
     */
    private function normalizeRich(
        array $item,
        string $fallbackType,
        string $owner,
        int $position,
        array &$rules,
        array &$errors,
        array &$warnings,
        array &$details
    ): void {
        $type = trim((string) ($item['type'] ?? ''));
        if ($type === '') {
            $type = $fallbackType;
        }
        if ($type === '') {
            $message = sprintf('第 %d 条规则缺少 type', $position + 1);
            $errors[] = $message;
            $details[] = $this->detail($position, '', '', '', 'error', $message);
            return;
        }

        $kind = strtolower(trim((string) ($item['kind'] ?? Rule::KIND_ENTITY)));
        if ($kind === '') {
            $kind = Rule::KIND_ENTITY;
        }
        if (!in_array($kind, Rule::KINDS, true)) {
            $message = sprintf('[%s] 未知规则类型 kind=%s（可选：%s）', $type, $kind, implode('/', Rule::KINDS));
            $errors[] = $message;
            $details[] = $this->detail($position, $type, '', '', 'error', $message);
            return;
        }

        $name    = trim((string) ($item['name'] ?? ''));
        $pattern = trim((string) ($item['pattern'] ?? ''));
        $regex   = trim((string) ($item['regex'] ?? ''));
        $regex   = $regex === '' ? null : $regex;

        if ($pattern !== '' && str_contains($pattern, '|')) {
            $message = sprintf('[%s] 富规则不支持 "|" 模板，请拆分为多条规则：%s', $type, $pattern);
            $errors[] = $message;
            $details[] = $this->detail($position, $type, '', $name, 'error', $message);
            return;
        }

        $variant = trim((string) ($item['variant'] ?? ''));
        if ($variant === '') {
            if ($kind === Rule::KIND_REDIRECT) {
                $variant = Rule::VARIANT_REDIRECT;
            } elseif ($kind === Rule::KIND_ENTITY && $pattern !== '') {
                try {
                    $parsed  = $this->parser->parse($type, $pattern);
                    $first   = array_key_first($parsed);
                    $variant = $first !== null ? (string) $first : RuleParser::DETAIL;
                } catch (\InvalidArgumentException) {
                    $variant = RuleParser::DETAIL;
                }
            } else {
                $variant = RuleParser::DETAIL;
            }
        }

        $constraints = [];
        $rawConstraints = $item['constraints'] ?? [];
        if (is_string($rawConstraints)) {
            $raw = trim($rawConstraints);
            if ($raw === '') {
                $rawConstraints = [];
            } else {
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    $message = sprintf('[%s] constraints JSON 解析失败', $type);
                    $errors[] = $message;
                    $details[] = $this->detail($position, $type, $variant, $name, 'error', $message);
                    $decoded = [];
                }
                $rawConstraints = $decoded;
            }
        }
        if ($rawConstraints !== [] && $rawConstraints !== null) {
            if (!is_array($rawConstraints)) {
                $message = sprintf('[%s] constraints 必须为 {token: 正则} 对象', $type);
                $errors[] = $message;
                $details[] = $this->detail($position, $type, $variant, $name, 'error', $message);
            } else {
                foreach ($rawConstraints as $token => $constraint) {
                    $token = is_string($token) ? trim($token) : '';
                    if ($token === '' || !is_string($constraint)) {
                        $message = sprintf('[%s] constraints 必须为 {token: 正则} 字符串映射', $type);
                        $errors[] = $message;
                        $details[] = $this->detail($position, $type, $variant, $name, 'error', $message);
                        continue;
                    }
                    $constraint = trim($constraint);
                    if ($constraint === '') {
                        continue;
                    }
                    $constraints[$token] = $constraint;
                }
            }
        }

        $priority = 0;
        if (array_key_exists('priority', $item) && $item['priority'] !== '' && $item['priority'] !== null) {
            if (!is_numeric($item['priority'])) {
                $message = sprintf('[%s] priority 必须为整数', $type);
                $errors[] = $message;
                $details[] = $this->detail($position, $type, $variant, $name, 'error', $message);
            } else {
                $priority = (int) $item['priority'];
            }
        }

        $generate = $kind === Rule::KIND_ENTITY;
        if (array_key_exists('generate', $item)) {
            $generate = self::toBool($item['generate']);
            if ($kind !== Rule::KIND_ENTITY && $generate) {
                $message = sprintf('[%s] %s 规则不参与链接生成，已强制 generate=false', $type, $kind);
                $warnings[] = $message;
                $details[] = $this->detail($position, $type, $variant, $name, 'warning', $message);
            }
        }
        if ($kind !== Rule::KIND_ENTITY) {
            $generate = false;
        }

        $statusCode = 301;
        if (array_key_exists('status_code', $item) && $item['status_code'] !== '' && $item['status_code'] !== null) {
            if (!is_numeric($item['status_code'])) {
                $message = sprintf('[%s] status_code 必须为数字状态码', $type);
                $errors[] = $message;
                $details[] = $this->detail($position, $type, $variant, $name, 'error', $message);
            } else {
                $statusCode = (int) $item['status_code'];
            }
        }

        $target = trim((string) ($item['target'] ?? ''));

        $pairKey = trim((string) ($item['pair_key'] ?? ''));
        if ($pairKey === '') {
            $pairKey = $kind === Rule::KIND_ENTITY ? $type . ':default' : $type . ':' . $variant;
        }

        $ruleOwner = trim((string) ($item['owner'] ?? ''));
        if ($ruleOwner === '') {
            $ruleOwner = $owner;
        }

        $rules[] = $this->makeRule([
            'id'          => isset($item['id']) && is_numeric($item['id']) ? (int) $item['id'] : 0,
            'type'        => $type,
            'variant'     => $variant,
            'pattern'     => $pattern,
            'name'        => $name,
            'kind'        => $kind,
            'regex'       => $regex,
            'constraints' => $constraints,
            'target'      => $target === '' ? null : $target,
            'status_code' => $statusCode,
            'keep_query'  => array_key_exists('keep_query', $item) ? self::toBool($item['keep_query']) : false,
            'generate'    => $generate,
            'stop'        => array_key_exists('stop', $item) ? self::toBool($item['stop']) : false,
            'priority'    => $priority,
            'pair_key'    => $pairKey,
            'owner'       => $ruleOwner,
            'status'      => array_key_exists('status', $item) && is_numeric($item['status']) ? (int) $item['status'] : 1,
        ], $ruleOwner);
    }

    /**
     * 合并默认值并统一标量类型
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function makeRule(array $fields, string $owner): array
    {
        $defaults = [
            'id'          => 0,
            'type'        => '',
            'variant'     => RuleParser::DETAIL,
            'pattern'     => '',
            'name'        => '',
            'kind'        => Rule::KIND_ENTITY,
            'regex'       => null,
            'constraints' => [],
            'target'      => null,
            'status_code' => 301,
            'keep_query'  => false,
            'generate'    => true,
            'stop'        => false,
            'priority'    => 0,
            'pair_key'    => '',
            'owner'       => $owner,
            'status'      => 1,
        ];

        $rule = array_merge($defaults, $fields);

        $rule['id']          = (int) $rule['id'];
        $rule['type']        = trim((string) $rule['type']);
        $rule['variant']     = trim((string) $rule['variant']) ?: RuleParser::DETAIL;
        $rule['pattern']     = trim((string) $rule['pattern']);
        $rule['name']        = trim((string) $rule['name']);
        $rule['kind']        = (string) $rule['kind'];
        $rule['regex']       = is_string($rule['regex']) && trim($rule['regex']) !== '' ? trim($rule['regex']) : null;
        $rule['constraints'] = is_array($rule['constraints']) ? $rule['constraints'] : [];
        $rule['target']      = is_string($rule['target']) && trim($rule['target']) !== '' ? trim($rule['target']) : null;
        $rule['status_code'] = (int) $rule['status_code'];
        $rule['keep_query']  = self::toBool($rule['keep_query']);
        $rule['generate']    = self::toBool($rule['generate']);
        $rule['stop']        = self::toBool($rule['stop']);
        $rule['priority']    = (int) $rule['priority'];
        $rule['pair_key']    = trim((string) $rule['pair_key']);
        $rule['owner']       = trim((string) $rule['owner']);
        $rule['status']      = (int) $rule['status'];

        if ($rule['kind'] !== Rule::KIND_ENTITY) {
            $rule['generate'] = false;
        }
        if ($rule['pair_key'] === '') {
            $rule['pair_key'] = $rule['kind'] === Rule::KIND_ENTITY
                ? $rule['type'] . ':default'
                : $rule['type'] . ':' . $rule['variant'];
        }

        return $rule;
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(int $index, string $type, string $variant, string $name, string $level, string $message): array
    {
        return [
            'index'   => $index,
            'type'    => $type,
            'variant' => $variant,
            'name'    => $name,
            'level'   => $level,
            'message' => $message,
        ];
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
