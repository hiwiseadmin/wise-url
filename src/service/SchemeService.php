<?php

declare(strict_types=1);

namespace wise\url\service;

use wise\url\core\Compiler;
use wise\url\core\Normalizer;
use wise\url\core\Preset;
use wise\url\core\Rule;
use wise\url\core\RuleNormalizer;
use wise\url\core\RuleParser;
use wise\url\core\RuleRegex;
use wise\url\core\Scheme;
use wise\url\core\Shape;
use wise\url\core\Template;
use wise\url\core\Token;
use wise\url\core\UrlContext;
use wise\url\exception\UrlException;
use wise\url\http\Dispatcher;
use wise\url\http\EntityRegistry;
use wise\url\http\SiteScopedEntityProviderInterface;
use wise\url\service\dto\SwitchReport;
use wise\url\service\dto\SwitchResult;
use wise\url\storage\repository\AliasRepository;
use wise\url\storage\repository\RedirectRepository;
use wise\url\storage\repository\SchemeRepository;

/**
 * 方案服务（消费方唯一写入口）
 *
 * 护栏全部在服务端：
 *   - 预演发确认令牌，跳过预演无法切换；
 *   - 切换走事务 + 行锁，同一前缀串行；
 *   - 支持回滚，prev/active 互换，可来回切。
 */
class SchemeService
{
    private RuleParser $parser;
    private RuleNormalizer $normalizer;

    /**
     * 方案未显式声明 mode 时取此默认值。
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        private SchemeRepository $schemes,
        private EntityRegistry $entities,
        private Preset $presets,
        private array $config = [],
    ) {
        $this->parser     = new RuleParser();
        $this->normalizer = new RuleNormalizer($this->parser);
    }


    public function active(UrlContext $ctx): ?Scheme
    {
        return $this->schemes->active($ctx);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(UrlContext $ctx): array
    {
        return $this->schemes->allFor($ctx);
    }

    /**
     * 可用的内置方案（只读）
     *
     * @return array<string, array<string, mixed>>
     */
    public function presets(): array
    {
        $out  = [];
        $mode = $this->defaultMode();

        foreach ($this->presets->all() as $id => $definition) {
            $out[$id] = [
                'id'      => $id,
                'owner'   => (string) ($definition['owner'] ?? ''),
                'label'   => (string) ($definition['label'] ?? $id),
                'version' => (string) ($definition['version'] ?? ''),
                'mode'    => trim((string) ($definition['mode'] ?? '')) ?: $mode,
                'suffix'  => (string) ($definition['suffix'] ?? $this->suffix()),
                'tokens'  => $this->presets->tokens($id),
                'rules'   => $this->presets->rules($id),
            ];
        }

        return $out;
    }


    /**
     * 从内置方案复制入库（可编辑副本）
     *
     * @throws UrlException preset 不存在 / 前缀被占用 / 规则非法
     */
    public function importPreset(UrlContext $ctx, string $presetId): int
    {
        $definition = $this->presets->get($presetId);
        if ($definition === null) {
            throw UrlException::code(
                UrlException::NOT_FOUND,
                '内置方案不存在：' . $presetId,
                ['preset' => $presetId]
            );
        }

        if (trim((string) ($definition['mode'] ?? '')) === '') {
            $definition['mode'] = $this->defaultMode();
        }

        try {
            $scheme = Scheme::fromPreset($definition, $presetId, $ctx->prefix, $this->parser);
        } catch (\InvalidArgumentException $e) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                $e->getMessage(),
                ['preset' => $presetId, 'app' => $ctx->app]
            );
        }

        $rules = $this->definitionsOf($scheme);
        if ($rules === []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '方案规则为空：拒绝导入（否则导入后全站 URL 不可解析）',
                ['preset' => $presetId, 'app' => $ctx->app]
            );
        }

        $report = $this->validateRules($ctx, (array) ($definition['rules'] ?? []), $scheme->suffix);
        if ($report['errors'] !== []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '规则校验未通过',
                [
                    'errors'   => $report['errors'],
                    'warnings' => $report['warnings'],
                    'details'  => $report['details'] ?? [],
                    'preset'   => $presetId,
                ]
            );
        }

        return $this->schemes->importPreset($ctx, $presetId, $definition);
    }

    /**
     * 保存规则（先校验，再落库）
     *
     * 兼容 1.0 的 `type => 规则字符串` 与 2.0 的规则数组列表（可混用）。
     *
     * @param array<int|string, mixed> $rules
     *
     * @throws UrlException 校验不通过
     */
    public function updateRules(UrlContext $ctx, int $schemeId, array $rules): void
    {
        $scheme = $this->findSchemeForContext($ctx, $schemeId);

        $filtered = [];
        foreach ($rules as $key => $rule) {
            if (is_string($rule) && trim($rule) === '') {
                continue;
            }
            $filtered[$key] = $rule;
        }

        $normalized = $this->normalizer->normalize($filtered, '');
        if ($normalized['rules'] === []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '规则集为空：拒绝保存（否则全站 URL 不可解析）',
                ['scheme_id' => $schemeId, 'errors' => $normalized['errors']]
            );
        }

        $report = $this->validateRules($ctx, $filtered, $scheme->suffix);
        if ($report['errors'] !== []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '规则校验未通过',
                [
                    'errors'   => $report['errors'],
                    'warnings' => $report['warnings'],
                    'details'  => $report['details'] ?? [],
                ]
            );
        }

        $this->schemes->replaceRules($schemeId, $filtered, $ctx->app);
    }

    /**
     * 新增一条规则（校验整份规则集后落库）
     *
     * @param array<string, mixed> $rule 单条规则定义（2.0 数组格式）
     *
     * @throws UrlException 方案不存在 / 校验不通过
     */
    public function addRule(UrlContext $ctx, int $schemeId, array $rule): int
    {
        $scheme   = $this->findSchemeForContext($ctx, $schemeId);
        $existing = $this->definitionsOf($scheme);
        $candidate = array_merge($existing, [$rule]);

        $report = $this->validateRules($ctx, $candidate, $scheme->suffix);
        if ($report['errors'] !== []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '规则校验未通过',
                [
                    'errors'   => $report['errors'],
                    'warnings' => $report['warnings'],
                    'details'  => $report['details'] ?? [],
                ]
            );
        }

        return $this->schemes->addRule($schemeId, $rule, $ctx->app);
    }

    /**
     * 更新一条规则（支持局部字段覆盖，校验整份规则集后落库）
     *
     * @param array<string, mixed> $rule
     *
     * @return bool 规则不存在返回 false
     *
     * @throws UrlException 方案不存在 / 校验不通过
     */
    public function updateRule(UrlContext $ctx, int $schemeId, int $ruleId, array $rule): bool
    {
        $scheme   = $this->findSchemeForContext($ctx, $schemeId);
        $existing = $this->definitionsOf($scheme);

        $found    = false;
        $merged   = [];
        foreach ($existing as $i => $definition) {
            if ((int) ($definition['id'] ?? 0) !== $ruleId) {
                continue;
            }
            $merged    = array_merge($definition, $rule, ['id' => $ruleId]);
            $existing[$i] = $merged;
            $found     = true;
            break;
        }

        if (!$found) {
            return false;
        }

        if ((int) ($merged['status'] ?? 1) !== 1) {
            $otherActive = 0;
            foreach ($existing as $definition) {
                if ((int) ($definition['id'] ?? 0) === $ruleId) {
                    continue;
                }
                if ((int) ($definition['status'] ?? 1) === 1) {
                    $otherActive++;
                }
            }
            if ($otherActive === 0) {
                throw UrlException::code(
                    UrlException::RULE_INVALID,
                    '至少保留一条启用规则：不能停用最后一条启用规则',
                    ['scheme_id' => $schemeId, 'rule_id' => $ruleId]
                );
            }
        }

        $report = $this->validateRules($ctx, $existing, $scheme->suffix);
        if ($report['errors'] !== []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '规则校验未通过',
                [
                    'errors'   => $report['errors'],
                    'warnings' => $report['warnings'],
                    'details'  => $report['details'] ?? [],
                ]
            );
        }

        return $this->schemes->updateRule($schemeId, $ruleId, $merged, $ctx->app);
    }

    /**
     * 删除一条规则（物理删除；启停请用 updateRule/status）
     *
     * 至少保留一条规则；若删除的是启用规则，删除后必须仍有其它启用规则。
     *
     * @return bool 规则不存在返回 false
     *
     * @throws UrlException 方案不存在 / 只剩最后一条规则或最后一条启用规则
     */
    public function deleteRule(UrlContext $ctx, int $schemeId, int $ruleId): bool
    {
        $scheme   = $this->findSchemeForContext($ctx, $schemeId);
        $existing = $this->definitionsOf($scheme);

        $remaining     = 0;
        $otherActive   = 0;
        $found         = false;
        $targetStatus  = 1;
        foreach ($existing as $definition) {
            if ((int) ($definition['id'] ?? 0) === $ruleId) {
                $found        = true;
                $targetStatus = (int) ($definition['status'] ?? 1);
                continue;
            }
            $remaining++;
            if ((int) ($definition['status'] ?? 1) === 1) {
                $otherActive++;
            }
        }

        if (!$found) {
            return false;
        }
        if ($remaining <= 0) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '不能删除最后一条规则：至少保留一条可用规则',
                ['scheme_id' => $schemeId, 'rule_id' => $ruleId]
            );
        }
        if ($targetStatus === 1 && $otherActive === 0) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '不能删除最后一条启用规则：请先启用其它规则',
                ['scheme_id' => $schemeId, 'rule_id' => $ruleId]
            );
        }

        return $this->schemes->deleteRule($schemeId, $ruleId);
    }

    /**
     * 调整规则顺序 / 优先级
     *
     * @param array<int, int> $order 有序 ID 列表（高→低，自动分配 priority）或 {ruleId: priority} 映射
     *
     * @throws UrlException 方案不存在 / ID 不属于该方案
     */
    public function reorderRules(UrlContext $ctx, int $schemeId, array $order): void
    {
        $scheme = $this->findSchemeForContext($ctx, $schemeId);
        $ids    = [];
        foreach ($scheme->ruleList as $rule) {
            $ids[$rule->id] = true;
        }

        $isList = array_is_list($order);
        $seen   = [];
        foreach (array_keys($order) as $key) {
            $id = $isList ? (int) $order[$key] : (int) $key;
            if (!isset($ids[$id])) {
                throw UrlException::code(
                    UrlException::RULE_INVALID,
                    sprintf('规则 #%d 不属于方案 #%d', $id, $schemeId),
                    ['scheme_id' => $schemeId, 'rule_id' => $id]
                );
            }
            $seen[$id] = true;
        }

        if ($isList && count($seen) !== count($ids)) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '按列表重排时必须包含方案下全部规则（避免优先级冲突）',
                ['scheme_id' => $schemeId, 'expected' => count($ids), 'given' => count($seen)]
            );
        }

        $this->schemes->reorderRules($schemeId, $order);
    }

    /**
     * 规则校验（兼容 1.0 字符串映射与 2.0 规则数组列表）
     *
     * @param array<int|string, mixed> $rules
     * @return array{
     *     errors: array<int, string>,
     *     warnings: array<int, string>,
     *     details: array<int, array<string, mixed>>
     * }
     */
    public function validateRules(UrlContext $ctx, array $rules, ?string $suffix = null): array
    {
        $suffix     = $suffix ?? $this->suffix();
        $normalized = $this->normalizer->normalize($rules, '');

        $errors   = $normalized['errors'];
        $warnings = $normalized['warnings'];
        $details  = $normalized['details'];

        $items = [];
        foreach ($normalized['rules'] as $i => $item) {
            $items[] = ['index' => $i, 'rule' => Rule::fromArray($item)];
        }

        $checked = $this->validateRuleObjects($ctx, $items, $suffix);

        return [
            'errors'   => array_values(array_unique(array_merge($errors, $checked['errors']))),
            'warnings' => array_values(array_unique(array_merge($warnings, $checked['warnings']))),
            'details'  => array_merge($details, $checked['details']),
        ];
    }

    /**
     * 测试一条 URL：返回解析结果 + 规则匹配轨迹（不写库、不产生副作用）
     *
     * 供后台「测试 URL」、CLI `--trace`、其它插件复用；轨迹包含每条候选规则
     * 的 outcome（pattern_miss / regex_miss / constraint_miss / provider_miss /
     * stop / self_loop / redirect / handler / matched）。
     *
     * @return array{
     *     path: string,
     *     result: array<string, mixed>,
     *     trace: array<int, array<string, mixed>>
     * }
     *
     * @throws UrlException 路径为空
     */
    public function testUrl(UrlContext $ctx, string $path, string $query = ''): array
    {
        $raw = trim($path);
        if ($raw === '') {
            throw UrlException::code('URL_PATH_INVALID', '测试路径不能为空');
        }

        if (str_contains($raw, '#')) {
            $raw = substr($raw, 0, (int) strpos($raw, '#'));
        }
        if ($query === '' && str_contains($raw, '?')) {
            [$raw, $query] = explode('?', $raw, 2);
        }

        $normPath = Normalizer::path($raw);
        $prefix   = trim(Normalizer::prefix($ctx->prefix), '/');
        if ($prefix !== '' && $normPath !== $prefix && !str_starts_with($normPath, $prefix . '/')) {
            $normPath = $prefix . '/' . $normPath;
        }

        $dispatcher = new Dispatcher(
            $this->schemes,
            new AliasRepository(),
            new RedirectRepository(),
            $this->entities
        );

        $resolved = $dispatcher->resolve(
            '/' . ltrim($normPath, '/'),
            $ctx->siteId,
            $ctx->host,
            $ctx->app,
            ltrim($query, '?')
        );

        return [
            'path'   => '/' . ltrim($normPath, '/'),
            'result' => [
                'type'        => $resolved->type,
                'id'          => $resolved->id,
                'page'        => $resolved->page,
                'redirect'    => $resolved->redirect,
                'status'      => $resolved->status,
                'kind'        => $resolved->kind,
                'tokens'      => $resolved->tokens,
                'found'       => $resolved->isFound(),
                'is_redirect' => $resolved->isRedirect(),
            ],
            'trace'  => $dispatcher->trace(),
        ];
    }

    /**
     * testUrl 的别名（语义更贴近 trace 调试场景）
     *
     * @return array{path:string,result:array<string,mixed>,trace:array<int,array<string,mixed>>}
     */
    public function traceUrl(UrlContext $ctx, string $path, string $query = ''): array
    {
        return $this->testUrl($ctx, $path, $query);
    }

    /**
     * 校验已拆分的模板（旧接口兼容；保存前 / 预演仍可调用）
     *
     * @param array<int, array{type:string,variant:string,pattern:string}> $patterns
     * @return array{errors:array<int,string>,warnings:array<int,string>}
     */
    public function validatePatterns(UrlContext $ctx, array $patterns, ?string $suffix = null): array
    {
        $rules = [];
        foreach ($patterns as $pattern) {
            $rules[] = [
                'type'    => (string) ($pattern['type'] ?? ''),
                'variant' => (string) ($pattern['variant'] ?? RuleParser::DETAIL),
                'pattern' => (string) ($pattern['pattern'] ?? ''),
            ];
        }

        $report = $this->validateRules($ctx, $rules, $suffix);

        return ['errors' => $report['errors'], 'warnings' => $report['warnings']];
    }


    /**
     * @param array<int, array{index:int,rule:Rule}> $items
     * @return array{errors:array<int,string>,warnings:array<int,string>,details:array<int,array<string,mixed>>}
     */
    private function validateRuleObjects(UrlContext $ctx, array $items, string $suffix): array
    {
        $errors   = [];
        $warnings = [];
        $details  = [];

        $template   = new Template($suffix);
        $compiler   = new Compiler($suffix);
        $shape      = new Shape($this->catdirDepth(), $suffix);
        $policy     = $this->overlapPolicy();
        $regexMax   = $this->regexMaxLength();
        $generateBy = [];
        $skipShape  = [];

        foreach ($items as $position => $entry) {
            $rule  = $entry['rule'];
            if (!$rule->status) {
                continue;
            }
            $index = (int) $entry['index'];
            $type  = trim($rule->type);

            if ($type === '') {
                $this->addIssue($errors, $warnings, $details, $entry, 'error', '规则缺少 type');
                continue;
            }
            if (!in_array($rule->kind, Rule::KINDS, true)) {
                $this->addIssue(
                    $errors,
                    $warnings,
                    $details,
                    $entry,
                    'error',
                    sprintf('%s 未知规则类型 kind=%s', $rule->label(), $rule->kind)
                );
                continue;
            }
            if (mb_strlen($rule->name) > 100) {
                $this->addIssue($errors, $warnings, $details, $entry, 'error', sprintf('%s name 过长（上限 100 字符）', $rule->label()));
            }

            $pattern = $rule->pattern;
            $regex   = $rule->regex;

            if ($pattern === '' && ($regex === null || $regex === '')) {
                $this->addIssue($errors, $warnings, $details, $entry, 'error', sprintf('%s 需提供 pattern 或 regex', $rule->label()));
            }
            if ($rule->isEntity() && $rule->generate && $pattern === '') {
                $this->addIssue($errors, $warnings, $details, $entry, 'error', sprintf('%s entity 生成规则必须提供 pattern', $rule->label()));
            }

            $patternTokens = [];
            if ($pattern !== '') {
                if (mb_strlen($pattern) > 255) {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $entry,
                        'error',
                        sprintf('%s 模板过长（%d 字符，上限 255）：请精简规则', $rule->label(), mb_strlen($pattern))
                    );
                }
                if (str_contains($pattern, '|')) {
                    $this->addIssue($errors, $warnings, $details, $entry, 'error', sprintf('%s 模板不能包含 "|"：%s', $rule->label(), $pattern));
                }
                if ($template->hasPage($pattern) && $rule->variant === RuleParser::LIST) {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $entry,
                        'error',
                        sprintf('%s 第 1 页模板不应包含 {page}：%s', $rule->label(), $pattern)
                    );
                }
                foreach ($template->unknownTokens($pattern) as $token) {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $entry,
                        'error',
                        sprintf('%s 未知占位符 {%s}：%s', $rule->label(), $token, $pattern)
                    );
                }
                foreach ($template->sameClassConflicts($pattern, $rule->constraints) as $conflict) {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $entry,
                        'error',
                        sprintf('%s 同一段内 token 无法可靠区分（%s）：%s', $rule->label(), $conflict, $pattern)
                    );
                }
                if ($this->containsPrefix($ctx, $pattern)) {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $entry,
                        'error',
                        sprintf('%s 模板不应包含 URL 前缀 %s：%s', $rule->label(), $ctx->prefix, $pattern)
                    );
                }
                $patternTokens = $template->tokens($pattern);
            }

            $namedGroups = [];
            if ($regex !== null && $regex !== '') {
                if (strlen($regex) > $regexMax) {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $entry,
                        'error',
                        sprintf('%s regex 过长（%d 字符，上限 %d）', $rule->label(), strlen($regex), $regexMax)
                    );
                }
                if (!RuleRegex::isValid($regex)) {
                    $this->addIssue($errors, $warnings, $details, $entry, 'error', sprintf('%s regex 不是合法的 PCRE：%s', $rule->label(), $regex));
                } else {
                    if (!RuleRegex::isAnchored($regex)) {
                        $this->addIssue(
                            $errors,
                            $warnings,
                            $details,
                            $entry,
                            'error',
                            sprintf('%s regex 必须使用 ^...$ 锚定：%s', $rule->label(), $regex)
                        );
                    }
                    $namedGroups = RuleRegex::namedGroups($regex);
                    foreach ($namedGroups as $group) {
                        if (!Token::exists($group)) {
                            $this->addIssue(
                                $errors,
                                $warnings,
                                $details,
                                $entry,
                                'error',
                                sprintf('%s regex 命名组 {%s} 不是已注册 token', $rule->label(), $group)
                            );
                        }
                    }
                }
            }

            $hasRegex    = $regex !== null && $regex !== '';
            $matchTokens = $hasRegex ? $namedGroups : $patternTokens;

            if ($hasRegex && $pattern !== '') {
                foreach ($patternTokens as $token) {
                    if ($token === 'suffix') {
                        continue;
                    }
                    if (!in_array($token, $namedGroups, true)) {
                        $this->addIssue(
                            $errors,
                            $warnings,
                            $details,
                            $entry,
                            'error',
                            sprintf('%s regex 未捕获模板中的 token {%s}', $rule->label(), $token)
                        );
                    }
                }
            }

            foreach ($rule->constraints as $token => $body) {
                if (!Token::exists($token)) {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $entry,
                        'error',
                        sprintf('%s constraints 引用了未注册的 token {%s}', $rule->label(), $token)
                    );
                    continue;
                }
                if (Token::constraintRegex($body) === null) {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $entry,
                        'error',
                        sprintf('%s constraints.%s 正则非法：%s', $rule->label(), $token, $body)
                    );
                    continue;
                }
                if (!in_array($token, $matchTokens, true)) {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $entry,
                        'error',
                        sprintf('%s constraints 引用了规则匹配未捕获的 token {%s}', $rule->label(), $token)
                    );
                }
            }

            if ($rule->isRedirect()) {
                if ($rule->generate) {
                    $this->addIssue($errors, $warnings, $details, $entry, 'error', sprintf('%s redirect 规则不能参与生成（generate 必须为 false）', $rule->label()));
                }
                if (!in_array($rule->statusCode, Rule::STATUS_CODES, true)) {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $entry,
                        'error',
                        sprintf('%s 不支持的跳转状态码：%d', $rule->label(), $rule->statusCode)
                    );
                }
                $this->validateRedirectTarget($rule, $pattern, $patternTokens, $matchTokens, $suffix, $entry, $errors, $warnings, $details);
            } elseif ($rule->isHandler()) {
                if ($rule->generate) {
                    $this->addIssue($errors, $warnings, $details, $entry, 'error', sprintf('%s handler 规则不能参与生成（generate 必须为 false）', $rule->label()));
                }
            } elseif ($rule->generate) {
                $generateBy[$type . '|' . $rule->variant][] = $entry;
            }

            if ($pattern !== '' && !str_contains($pattern, '|')) {
                $this->validateRoundTrip($rule, $pattern, $patternTokens, $template, $compiler, $suffix, $entry, $errors, $warnings, $details);
            }

            $hasCustom = false;
            foreach ($patternTokens as $token) {
                if (Token::isCustom($token)) {
                    $hasCustom = true;
                    break;
                }
            }
            if ($hasCustom || ($regex !== null && $regex !== '')) {
                $skipShape[$position] = true;
                $this->addIssue(
                    $errors,
                    $warnings,
                    $details,
                    $entry,
                    'warning',
                    sprintf(
                        '%s 含自定义 token/正则匹配，跳过静态形状互判（由运行期优先级裁决）：%s',
                        $rule->label(),
                        $pattern !== '' ? $pattern : (string) $regex
                    )
                );
            }
        }

        $activeItems = array_values(array_filter(
            $items,
            static fn (array $entry): bool => $entry['rule']->status !== 0
        ));
        $byKey = [];
        foreach ($activeItems as $position => $entry) {
            $key = $this->rulePatternKey($entry['rule']);
            if ($key === '') {
                continue;
            }
            $byKey[$key][] = $position;
        }

        foreach ($byKey as $key => $positions) {
            if (count($positions) < 2) {
                continue;
            }

            usort($positions, static function (int $a, int $b) use ($activeItems): int {
                return Rule::compare($activeItems[$a]['rule'], $activeItems[$b]['rule']);
            });

            $winnerPos = $positions[0];
            $winner    = $activeItems[$winnerPos]['rule'];

            foreach (array_slice($positions, 1) as $pos) {
                $loser = $activeItems[$pos]['rule'];
                if ($loser->priority === $winner->priority) {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $activeItems[$pos],
                        'error',
                        sprintf(
                            '同一优先级（priority=%d）存在重复规则模板：%s 与 %s',
                            $loser->priority,
                            $winner->label(),
                            $loser->label()
                        )
                    );
                } else {
                    $this->addIssue(
                        $errors,
                        $warnings,
                        $details,
                        $activeItems[$pos],
                        'warning',
                        sprintf(
                            '规则 %s 被 %s 完全遮蔽（模板相同，priority %d < %d）',
                            $loser->label(),
                            $winner->label(),
                            $loser->priority,
                            $winner->priority
                        )
                    );
                }
            }
        }

        $total = count($activeItems);
        for ($i = 0; $i < $total; $i++) {
            for ($j = $i + 1; $j < $total; $j++) {
                $a = $activeItems[$i]['rule'];
                $b = $activeItems[$j]['rule'];

                if ($a->pattern === '' || $b->pattern === '') {
                    continue;
                }
                if (isset($skipShape[$i]) || isset($skipShape[$j])) {
                    continue;
                }
                if ($this->rulePatternKey($a) === $this->rulePatternKey($b)) {
                    continue;
                }
                if ($this->isPaginationPairRules($a, $b)) {
                    continue;
                }
                if (!$shape->overlaps($a->pattern, $b->pattern)) {
                    continue;
                }

                $winner = Rule::compare($a, $b) <= 0 ? $a : $b;
                $loser  = $winner === $a ? $b : $a;
                $message = sprintf(
                    '规则形状交叠：%s %s 与 %s %s 可能匹配同一路径；按当前排序将先命中 %s（priority=%d），如不符预期请调整 priority 或增加 constraints/regex',
                    $a->label(),
                    $a->pattern,
                    $b->label(),
                    $b->pattern,
                    $winner->label(),
                    $winner->priority
                );

                $loserEntry = $winner === $a ? $activeItems[$j] : $activeItems[$i];
                if ($policy === 'error') {
                    $this->addIssue($errors, $warnings, $details, $loserEntry, 'error', $message);
                } elseif ($policy !== 'off') {
                    $this->addIssue($errors, $warnings, $details, $loserEntry, 'warning', $message);
                }
            }
        }

        foreach ($generateBy as $typeVariant => $entries) {
            if (count($entries) < 2) {
                continue;
            }
            $entry = $entries[0];
            $this->addIssue(
                $errors,
                $warnings,
                $details,
                $entry,
                'warning',
                sprintf(
                    '%s 存在 %d 条 generate=1 规则，将按优先级取最高且可渲染者生成链接',
                    $entry['rule']->label(),
                    count($entries)
                )
            );
        }

        return [
            'errors'   => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
            'details'  => $details,
        ];
    }

    /**
     * 保存期 redirect 目标校验
     *
     * @param array<int, string>               $patternTokens
     * @param array<int, string>               $sourceTokens
     * @param array{index:int,rule:Rule}       $entry
     * @param array<int, string>               $errors
     * @param array<int, string>               $warnings
     * @param array<int, array<string, mixed>> $details
     */
    private function validateRedirectTarget(
        Rule $rule,
        string $pattern,
        array $patternTokens,
        array $sourceTokens,
        string $suffix,
        array $entry,
        array &$errors,
        array &$warnings,
        array &$details
    ): void {
        $target = $rule->target;
        if ($target === null || trim($target) === '') {
            $this->addIssue($errors, $warnings, $details, $entry, 'error', sprintf('%s redirect 规则必须提供 target', $rule->label()));
            return;
        }

        $target = trim($target);
        if (mb_strlen($target) > 255) {
            $this->addIssue(
                $errors,
                $warnings,
                $details,
                $entry,
                'error',
                sprintf('%s redirect target 过长（%d 字符，上限 255）', $rule->label(), mb_strlen($target))
            );
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $target) === 1) {
            $this->addIssue($errors, $warnings, $details, $entry, 'error', sprintf('%s redirect target 含控制字符', $rule->label()));
        }
        if (str_contains($target, '\\')) {
            $this->addIssue(
                $errors,
                $warnings,
                $details,
                $entry,
                'error',
                sprintf('%s redirect target 不能包含反斜杠：%s', $rule->label(), $target)
            );
        }
        $isInternal = str_starts_with($target, '/') && !str_starts_with($target, '//');
        $isHttp     = preg_match('#^https?://#i', $target) === 1;
        if (!$isInternal && !$isHttp) {
            $this->addIssue(
                $errors,
                $warnings,
                $details,
                $entry,
                'error',
                sprintf(
                    '%s redirect target 必须为站内路径（/...，不支持协议相对 //）或 http(s) 外链：%s',
                    $rule->label(),
                    $target
                )
            );
        }

        preg_match_all('/\{([a-z_]+)\}/', $target, $m);
        foreach (array_values(array_unique($m[1] ?? [])) as $token) {
            if (!Token::exists($token)) {
                $this->addIssue(
                    $errors,
                    $warnings,
                    $details,
                    $entry,
                    'error',
                    sprintf('%s redirect target 引用了未注册的 token {%s}', $rule->label(), $token)
                );
                continue;
            }
            if (!in_array($token, $sourceTokens, true)) {
                $this->addIssue(
                    $errors,
                    $warnings,
                    $details,
                    $entry,
                    'error',
                    sprintf('%s redirect target 引用了规则中不存在的 token {%s}', $rule->label(), $token)
                );
            }
        }

        $samples = $this->buildSampleTokens($sourceTokens, $rule->constraints, $suffix);
        if ($samples === null) {
            $this->addIssue(
                $errors,
                $warnings,
                $details,
                $entry,
                'warning',
                sprintf('%s 无法为自定义 token 生成样例，跳过 redirect target 往返校验', $rule->label())
            );
            return;
        }

        $rendered = $this->renderRedirectTarget($target, $samples);
        if (str_contains($rendered, '{')) {
            $this->addIssue(
                $errors,
                $warnings,
                $details,
                $entry,
                'error',
                sprintf('%s redirect target 渲染后仍残留占位符：%s', $rule->label(), $rendered)
            );
            return;
        }

        if ($pattern !== '' && str_starts_with($rendered, '/') && !str_starts_with($rendered, '//')) {
            $sourcePath = $this->renderPatternPath($pattern, $patternTokens, $samples, $suffix);
            if ($sourcePath !== null && Normalizer::path($sourcePath) === Normalizer::path($rendered)) {
                $this->addIssue(
                    $errors,
                    $warnings,
                    $details,
                    $entry,
                    'error',
                    sprintf('%s redirect target 与源路径相同（会形成循环跳转）：%s', $rule->label(), $rendered)
                );
            }
        }
    }

    /**
     * 模板渲染→反解往返校验
     *
     * @param array<int, string>               $patternTokens
     * @param array<int, string>               $errors
     * @param array<int, string>               $warnings
     * @param array<int, array<string, mixed>> $details
     */
    private function validateRoundTrip(
        Rule $rule,
        string $pattern,
        array $patternTokens,
        Template $template,
        Compiler $compiler,
        string $suffix,
        array $entry,
        array &$errors,
        array &$warnings,
        array &$details
    ): void {
        $tokens = array_values(array_filter(
            $patternTokens,
            static fn (string $token): bool => $token !== 'suffix'
        ));

        $samples = [];
        foreach ($tokens as $token) {
            if (!Token::exists($token)) {
                return;
            }
            $value = $this->sampleValue($token, $rule->constraints[$token] ?? null);
            if ($value === null) {
                $this->addIssue(
                    $errors,
                    $warnings,
                    $details,
                    $entry,
                    'warning',
                    sprintf('%s 无法为 token {%s} 生成样例，跳过往返校验', $rule->label(), $token)
                );
                return;
            }
            $samples[$token] = $value;
        }

        try {
            $rendered = $template->render($pattern, $samples);
        } catch (\Throwable $e) {
            $this->addIssue(
                $errors,
                $warnings,
                $details,
                $entry,
                'error',
                sprintf('%s 模板渲染失败：%s', $rule->label(), $e->getMessage())
            );
            return;
        }

        $matched = $compiler->match($pattern, $rendered);
        if ($matched === null) {
            $this->addIssue(
                $errors,
                $warnings,
                $details,
                $entry,
                'error',
                sprintf('%s 模板渲染→反解往返失败：%s 渲染为 %s 后无法反解', $rule->label(), $pattern, $rendered)
            );
            return;
        }

        foreach ($samples as $token => $expected) {
            $actual = $matched[$token] ?? null;
            if ($actual !== $expected) {
                $this->addIssue(
                    $errors,
                    $warnings,
                    $details,
                    $entry,
                    'error',
                    sprintf(
                        '%s 模板往返校验不一致：{%s} 期望 %s 实际 %s',
                        $rule->label(),
                        $token,
                        $expected,
                        $actual === null ? '(未捕获)' : (string) $actual
                    )
                );
                return;
            }
        }
    }

    /**
     * 为规则涉及的 token 生成满足约束的样例值；无法生成返回 null
     *
     * @param array<int, string>   $sourceTokens
     * @param array<string, string> $constraints
     * @return array<string, string>|null
     */
    private function buildSampleTokens(array $sourceTokens, array $constraints, string $suffix): ?array
    {
        $samples = [];
        foreach ($sourceTokens as $token) {
            if ($token === 'suffix') {
                $samples[$token] = $suffix;
                continue;
            }
            $value = $this->sampleValue($token, $constraints[$token] ?? null);
            if ($value === null) {
                return null;
            }
            $samples[$token] = $value;
        }

        return $samples;
    }

    private function sampleValue(string $token, ?string $constraint): ?string
    {
        $candidates = match ($token) {
            'id'     => ['101', '1'],
            'catid'  => ['202', '2'],
            'model'  => ['303', '3'],
            'page'   => ['4', '2'],
            'year'   => ['2026'],
            'month'  => ['05'],
            'day'    => ['06'],
            'slug'   => ['sample-slug', 'sample', '1'],
            'alias'  => ['sample-alias', 'sample', '1'],
            'tag'    => ['sample-tag', 'sample', '1'],
            'catdir' => ['sample-catdir', 'sample/child', 'sample'],
            default  => ['sample', 'sample1', 'sample-value', '1234', 'A1B2', 'ABC123', 'SAMPLE1', 'a-b'],
        };

        $class = Token::pattern($token);
        $classRegex = null;
        if ($class !== null) {
            $classRegex = '#^(?:' . str_replace('#', '\\#', $class) . ')$#u';
            if (@preg_match($classRegex, '') === false) {
                $classRegex = null;
            }
        }

        foreach ($candidates as $candidate) {
            if ($constraint !== null && trim($constraint) !== '' && !Token::matchesConstraint($constraint, $candidate)) {
                continue;
            }
            if ($classRegex !== null && @preg_match($classRegex, $candidate) !== 1) {
                continue;
            }
            return $candidate;
        }

        return null;
    }

    /**
     * 渲染模板样例路径（供 redirect 自环检测）
     *
     * @param array<int, string>    $patternTokens
     * @param array<string, string> $samples
     */
    private function renderPatternPath(string $pattern, array $patternTokens, array $samples, string $suffix): ?string
    {
        $tokens = [];
        foreach ($patternTokens as $token) {
            if ($token === 'suffix') {
                continue;
            }
            $tokens[$token] = $samples[$token] ?? '';
        }

        try {
            return (new Template($suffix))->render($pattern, $tokens);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * redirect target 样例渲染（段内 rawurlencode；保留协议/查询串/锚点）
     *
     * @param array<string, string> $tokens
     */
    private function renderRedirectTarget(string $target, array $tokens): string
    {
        return (string) preg_replace_callback(
            '/\{([a-z_]+)\}/',
            static function (array $m) use ($tokens): string {
                $value = (string) ($tokens[$m[1]] ?? '');
                if ($value === '') {
                    return '';
                }

                return implode('/', array_map('rawurlencode', explode('/', $value)));
            },
            $target
        );
    }

    /**
     * 规则模板唯一键（用于重复/遮蔽检测）
     */
    private function rulePatternKey(Rule $rule): string
    {
        if ($rule->pattern !== '') {
            $normalized = (string) preg_replace('#/+#', '/', trim($rule->pattern));

            return 'p:' . trim($normalized, '/');
        }
        if ($rule->regex !== null && $rule->regex !== '') {
            return 'r:' . $rule->regex;
        }

        return '';
    }

    /**
     * @param array{index:int,rule:Rule}       $entry
     * @param array<int, string>               $errors
     * @param array<int, string>               $warnings
     * @param array<int, array<string, mixed>> $details
     */
    private function addIssue(
        array &$errors,
        array &$warnings,
        array &$details,
        array $entry,
        string $level,
        string $message
    ): void {
        if ($level === 'error') {
            $errors[] = $message;
        } else {
            $warnings[] = $message;
        }

        $rule = $entry['rule'] ?? null;
        $details[] = [
            'index'   => (int) ($entry['index'] ?? 0),
            'type'    => $rule instanceof Rule ? $rule->type : '',
            'variant' => $rule instanceof Rule ? $rule->variant : '',
            'name'    => $rule instanceof Rule ? $rule->name : '',
            'level'   => $level,
            'message' => $message,
        ];
    }

    private function overlapPolicy(): string
    {
        $policy = strtolower(trim((string) ($this->config['shape']['overlap_policy'] ?? 'warn')));

        return in_array($policy, ['warn', 'error', 'off'], true) ? $policy : 'warn';
    }

    private function regexMaxLength(): int
    {
        return max(1, (int) ($this->config['rule']['regex_max_length'] ?? 255));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function definitionsOf(Scheme $scheme): array
    {
        $out = [];
        foreach ($scheme->ruleList as $rule) {
            $out[] = $rule->toArray();
        }

        return $out;
    }

    private function isPaginationPairRules(Rule $a, Rule $b): bool
    {
        if ($a->type !== $b->type) {
            return false;
        }

        $variants = [$a->variant, $b->variant];
        sort($variants);

        return $variants === [RuleParser::ARCHIVE, RuleParser::LIST];
    }


    /**
     * 预演：返回影响面 + 确认令牌
     *
     * @throws UrlException 目标方案不存在
     */
    public function previewSwitch(UrlContext $ctx, int $targetSchemeId): SwitchReport
    {
        $from   = $this->schemes->active($ctx);
        $target = $this->schemes->findForContext($ctx, $targetSchemeId);

        if ($target === null) {
            throw UrlException::code(
                UrlException::NOT_FOUND,
                '目标方案不存在或不属于该消费方',
                ['scheme_id' => $targetSchemeId, 'app' => $ctx->app]
            );
        }

        $rules  = $this->definitionsOf($target);
        $report = $rules === []
            ? ['errors' => ['目标方案没有可用规则'], 'warnings' => []]
            : $this->validateRules($ctx, $rules, $target->suffix);
        $diff   = $this->diff($from, $target);

        $affected = 0;
        if ($diff !== []) {
            foreach ($this->entities->all($ctx->app) as $provider) {
                try {
                    $affected += $provider instanceof SiteScopedEntityProviderInterface
                        ? $provider->countForSite($ctx->siteId)
                        : $provider->count();
                } catch (\Throwable) {
                }
            }
        }

        $expiresAt = time() + $this->tokenTtl();
        $token     = $report['errors'] === []
            ? $this->makeToken($ctx, $targetSchemeId, $expiresAt)
            : '';

        return new SwitchReport(
            $ctx->app,
            $ctx->siteId,
            $ctx->prefix,
            $from?->id ?? 0,
            $targetSchemeId,
            $diff,
            $affected,
            $report['errors'],
            $report['warnings'],
            $token,
            $expiresAt,
        );
    }

    /**
     * 执行切换（必须带预演令牌；force 仅 CLI 非协程应急生效并写审计日志）
     *
     * @throws UrlException 缺少令牌 / 方案不存在 / 无权操作 / 规则非法
     */
    public function switchScheme(UrlContext $ctx, int $targetSchemeId, string $token = '', bool $force = false): SwitchResult
    {
        $start = microtime(true);

        $target = $this->schemes->findForContext($ctx, $targetSchemeId);
        if ($target === null) {
            throw UrlException::code(
                UrlException::NOT_FOUND,
                '目标方案不存在或不属于该消费方',
                ['scheme_id' => $targetSchemeId, 'app' => $ctx->app]
            );
        }

        $rules = $this->definitionsOf($target);
        if ($rules === []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '目标方案没有可用规则，拒绝切换',
                ['target_scheme_id' => $targetSchemeId]
            );
        }

        $report = $this->validateRules($ctx, $rules, $target->suffix);
        if ($report['errors'] !== []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '规则校验未通过',
                [
                    'errors'   => $report['errors'],
                    'warnings' => $report['warnings'],
                    'details'  => $report['details'] ?? [],
                ]
            );
        }

        $force = $force && $this->forceAllowed();
        if (!$force && !$this->verifyToken($ctx, $targetSchemeId, $token)) {
            throw UrlException::code(
                'URL_CONFIRM_REQUIRED',
                '缺少或过期的确认令牌，请先调用预演',
                ['target_scheme_id' => $targetSchemeId]
            );
        }

        if ($force) {
            $this->auditForceSwitch($ctx, $targetSchemeId);
        }

        $from = $this->schemes->active($ctx);

        if (!$this->schemes->activate($ctx, $targetSchemeId, $ctx->app)) {
            throw UrlException::code(
                UrlException::SCHEME_MISSING,
                '切换失败：方案不存在或前缀未绑定',
                ['target_scheme_id' => $targetSchemeId, 'prefix' => $ctx->prefix]
            );
        }

        return SwitchResult::done(
            $from?->id ?? 0,
            $targetSchemeId,
            (int) round((microtime(true) - $start) * 1000),
            ['force' => $force]
        );
    }

    /**
     * 回滚到上一方案
     *
     * @throws UrlException 无可回滚方案 / 无权操作
     */
    public function rollback(UrlContext $ctx): SwitchResult
    {
        $start = microtime(true);

        $from = $this->schemes->active($ctx);
        $to   = $this->schemes->rollback($ctx, $ctx->app);

        if ($to <= 0) {
            throw UrlException::code(
                UrlException::NOT_FOUND,
                '没有可回滚的方案',
                ['prefix' => $ctx->prefix, 'app' => $ctx->app]
            );
        }

        return SwitchResult::done(
            $from?->id ?? 0,
            $to,
            (int) round((microtime(true) - $start) * 1000)
        );
    }


    /**
     * @return array<string, string> "type:variant[#n]" => pattern（regex 规则取 regex 文本）
     */
    private function flatten(Scheme $scheme): array
    {
        $out  = [];
        $seen = [];

        foreach ($scheme->ruleList as $rule) {
            $key = $rule->type . ':' . $rule->variant;
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            if ($seen[$key] > 1) {
                $key .= '#' . $seen[$key];
            }

            $out[$key] = $rule->pattern !== '' ? $rule->pattern : (string) ($rule->regex ?? '');
        }

        return $out;
    }

    /**
     * @return array<int, array{type:string,variant:string,from:string,to:string}>
     */
    private function diff(?Scheme $from, Scheme $target): array
    {
        $old = $from === null ? [] : $this->flatten($from);
        $new = $this->flatten($target);

        $keys = array_values(array_unique(array_merge(array_keys($old), array_keys($new))));
        sort($keys);

        $out = [];
        foreach ($keys as $key) {
            $before = (string) ($old[$key] ?? '');
            $after  = (string) ($new[$key] ?? '');

            if ($before === $after) {
                continue;
            }

            [$type, $variant] = array_pad(explode(':', $key, 2), 2, '');

            $out[] = ['type' => $type, 'variant' => $variant, 'from' => $before, 'to' => $after];
        }

        return $out;
    }

    /**
     * 取当前上下文可操作的方案（不存在 / 归属不符抛 NOT_FOUND）
     *
     * @throws UrlException
     */
    private function findSchemeForContext(UrlContext $ctx, int $schemeId): Scheme
    {
        $scheme = $this->schemes->findForContext($ctx, $schemeId);
        if ($scheme === null) {
            throw UrlException::code(
                UrlException::NOT_FOUND,
                '方案不存在或不属于该消费方',
                ['scheme_id' => $schemeId, 'app' => $ctx->app]
            );
        }

        return $scheme;
    }

    private function containsPrefix(UrlContext $ctx, string $pattern): bool
    {
        $prefix = trim($ctx->prefix, '/');
        if ($prefix === '') {
            return false;
        }

        $norm = Normalizer::path($pattern);

        return $norm === $prefix || str_starts_with($norm, $prefix . '/');
    }

    private function suffix(): string
    {
        return (string) ($this->config['suffix'] ?? '.html');
    }

    private function catdirDepth(): int
    {
        return max(1, (int) ($this->config['shape']['catdir_max_depth'] ?? 5));
    }

    private function tokenTtl(): int
    {
        return max(60, (int) ($this->config['token_ttl'] ?? 600));
    }

    private function makeToken(UrlContext $ctx, int $target, int $expiresAt): string
    {
        $payload = $ctx->key() . '|' . $target . '|' . $expiresAt;
        $sig     = hash_hmac('sha256', $payload, $this->secret());

        return rtrim(strtr(base64_encode($expiresAt . '.' . $sig), '+/', '-_'), '=');
    }

    private function verifyToken(UrlContext $ctx, int $target, string $token): bool
    {
        $token = trim($token);
        if ($token === '') {
            return false;
        }

        $pad = strlen($token) % 4;
        if ($pad > 0) {
            $token .= str_repeat('=', 4 - $pad);
        }

        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        if ($raw === false || !str_contains($raw, '.')) {
            return false;
        }

        [$exp, $sig] = explode('.', $raw, 2);
        if ((int) $exp < time()) {
            return false;
        }

        $payload = $ctx->key() . '|' . $target . '|' . (int) $exp;

        return hash_equals(hash_hmac('sha256', $payload, $this->secret()), $sig);
    }

    private function secret(): string
    {
        $secret = (string) ($this->config['token_secret'] ?? '');
        if ($secret !== '') {
            return $secret;
        }

        if (function_exists('config')) {
            $appKey = (string) config('app.app_key', '');
            if ($appKey !== '') {
                return $appKey;
            }
        }

        return $this->runtimeSecret();
    }

    private function defaultMode(): string
    {
        $mode = strtolower(trim((string) ($this->config['mode'] ?? Scheme::MODE_TRACKED)));

        return in_array($mode, [Scheme::MODE_STATELESS, Scheme::MODE_TRACKED, Scheme::MODE_INDEXED], true)
            ? $mode
            : Scheme::MODE_TRACKED;
    }

    /**
     * force 仅允许在真正的 CLI 命令行应急切换中生效
     *
     * 除 CLI SAPI + 非协程外，还要求原始命令行含 `--force`，避免 Workerman 等
     * 常驻 HTTP 进程（同样运行在 CLI SAPI 下）把请求参数 force 当成应急通道。
     */
    protected function forceAllowed(): bool
    {
        if (PHP_SAPI !== 'cli') {
            return false;
        }

        $argv = $_SERVER['argv'] ?? [];
        if (!is_array($argv) || !in_array('--force', $argv, true)) {
            return false;
        }

        try {
            if (class_exists(\wise\support\runtime\Runtime::class)
                && \wise\support\runtime\Runtime::inCoroutine()) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    private function auditForceSwitch(UrlContext $ctx, int $target): void
    {
        try {
            if (class_exists(\wise\support\context\ContextualLogger::class)) {
                \wise\support\context\ContextualLogger::info('URL 方案切换（CLI force 跳过确认令牌）', [
                    'app'              => $ctx->app,
                    'site_id'          => $ctx->siteId,
                    'prefix'           => $ctx->prefix,
                    'host'             => $ctx->host,
                    'target_scheme_id' => $target,
                ]);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * 运行时密钥：首次生成随机值并落盘复用
     *
     * 不使用可预测的固定串（否则任何人都能伪造确认令牌），
     * 也不强依赖宿主必须配置 app_key，保证开箱可用。
     * 多机负载均衡场景请显式配置 token_secret，否则各机密钥不同、令牌不通用。
     */
    private function runtimeSecret(): string
    {
        $dir  = function_exists('runtime_path') ? runtime_path() : sys_get_temp_dir();
        $file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'wise-url.secret';

        $existing = $this->readRuntimeSecret($file);
        if ($existing !== null) {
            return $existing;
        }

        $value = bin2hex(random_bytes(32));

        $handle = @fopen($file, 'xb');
        if ($handle !== false) {
            $ok = @fwrite($handle, $value) !== false;
            @fclose($handle);

            if ($ok) {
                @chmod($file, 0600);

                return $value;
            }

            @unlink($file);
        }

        clearstatcache(true, $file);
        $existing = $this->readRuntimeSecret($file);
        if ($existing !== null) {
            return $existing;
        }

        $ok = @file_put_contents($file, $value, LOCK_EX);
        if ($ok !== false) {
            @chmod($file, 0600);

            return $value;
        }

        throw UrlException::code(
            'URL_TOKEN_SECRET_MISSING',
            '无法生成或持久化确认令牌密钥：请配置 wise-url.token_secret，或确保 runtime 目录可写',
            ['file' => $file]
        );
    }

    private function readRuntimeSecret(string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }

        $value = trim((string) @file_get_contents($file));

        return strlen($value) >= 32 ? $value : null;
    }
}
