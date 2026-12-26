<?php

declare(strict_types=1);

namespace wise\url\service;

use wise\url\core\Normalizer;
use wise\url\core\Preset;
use wise\url\core\RuleParser;
use wise\url\core\Scheme;
use wise\url\core\Shape;
use wise\url\core\Template;
use wise\url\core\UrlContext;
use wise\url\exception\UrlException;
use wise\url\http\EntityRegistry;
use wise\url\http\SiteScopedEntityProviderInterface;
use wise\url\service\dto\SwitchReport;
use wise\url\service\dto\SwitchResult;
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
        $this->parser = new RuleParser();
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
                'rules'   => $this->presets->rules($id),
            ];
        }

        return $out;
    }


    /**
     * 从内置方案复制入库（可编辑副本）
     *
     * @throws UrlException preset 不存在 / 前缀被占用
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

        $scheme   = Scheme::fromPreset($definition, $presetId, $ctx->prefix, $this->parser);
        $patterns = $this->patternsOf($scheme);
        if ($patterns === []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '方案规则为空：拒绝导入（否则导入后全站 URL 不可解析）',
                ['preset' => $presetId, 'app' => $ctx->app]
            );
        }

        $report = $this->validatePatterns($ctx, $patterns, $scheme->suffix);
        if ($report['errors'] !== []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '规则校验未通过',
                ['errors' => $report['errors'], 'warnings' => $report['warnings'], 'preset' => $presetId]
            );
        }

        return $this->schemes->importPreset($ctx, $presetId, $definition);
    }

    /**
     * 保存规则（先校验，再落库）
     *
     * @param array<string, string> $rules type => 规则字符串（支持 `|`）
     *
     * @throws UrlException 校验不通过
     */
    public function updateRules(UrlContext $ctx, int $schemeId, array $rules): void
    {
        $scheme = $this->schemes->findForContext($ctx, $schemeId);
        if ($scheme === null) {
            throw UrlException::code(
                UrlException::NOT_FOUND,
                '方案不存在或不属于该消费方',
                ['scheme_id' => $schemeId, 'app' => $ctx->app]
            );
        }

        $rules = array_filter(
            array_map(static fn ($rule): string => trim((string) $rule), $rules),
            static fn (string $rule): bool => $rule !== ''
        );

        if ($rules === []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '规则集为空：拒绝保存（否则全站 URL 不可解析）',
                ['scheme_id' => $schemeId]
            );
        }

        $report = $this->validateRules($ctx, $rules, $scheme->suffix);
        if ($report['errors'] !== []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '规则校验未通过',
                ['errors' => $report['errors'], 'warnings' => $report['warnings']]
            );
        }

        $this->schemes->replaceRules($schemeId, $rules, $ctx->app);
    }

    /**
     * 规则校验（消费方输入形态：type => 原始规则字符串）
     *
     * @param array<string, string> $rules
     * @return array{errors:array<int,string>,warnings:array<int,string>}
     */
    public function validateRules(UrlContext $ctx, array $rules, ?string $suffix = null): array
    {
        $errors   = [];
        $warnings = [];
        $patterns = [];

        foreach ($rules as $type => $rule) {
            $type = (string) $type;
            $rule = trim((string) $rule);

            if ($rule === '') {
                $errors[] = sprintf('类型 %s 的规则为空', $type);
                continue;
            }

            try {
                $parsed = $this->parser->parse($type, $rule);
            } catch (\InvalidArgumentException $e) {
                $errors[] = sprintf('[%s] %s', $type, $e->getMessage());
                continue;
            }

            foreach ($this->parser->warnings($type, $rule) as $warning) {
                $warnings[] = sprintf('[%s] %s', $type, $warning);
            }

            foreach ($parsed as $variant => $pattern) {
                $patterns[] = ['type' => $type, 'variant' => (string) $variant, 'pattern' => $pattern];
            }
        }

        $checked = $this->validatePatterns($ctx, $patterns, $suffix);

        return [
            'errors'   => array_values(array_unique(array_merge($errors, $checked['errors']))),
            'warnings' => array_values(array_unique(array_merge($warnings, $checked['warnings']))),
        ];
    }

    /**
     * 校验已拆分的模板（保存前 / 预演共用，不再二次 parse）
     *
     * @param array<int, array{type:string,variant:string,pattern:string}> $patterns
     * @return array{errors:array<int,string>,warnings:array<int,string>}
     */
    public function validatePatterns(UrlContext $ctx, array $patterns, ?string $suffix = null): array
    {
        $errors   = [];
        $warnings = [];
        $suffix   = $suffix ?? $this->suffix();
        $template = new Template($suffix);

        foreach ($patterns as $item) {
            $type    = $item['type'];
            $variant = $item['variant'];
            $pattern = (string) $item['pattern'];
            $label   = sprintf('[%s/%s]', $type, $variant);

            if ($template->hasPage($pattern) && $variant === RuleParser::LIST) {
                $errors[] = sprintf('%s 第 1 页模板不应包含 {page}：%s', $label, $pattern);
            }

            if (mb_strlen($pattern) > 255) {
                $errors[] = sprintf('%s 模板过长（%d 字符，上限 255）：请精简规则', $label, mb_strlen($pattern));
            }

            foreach ($template->unknownTokens($pattern) as $token) {
                $errors[] = sprintf('%s 未知占位符 {%s}：%s', $label, $token, $pattern);
            }

            foreach ($template->sameClassConflicts($pattern) as $conflict) {
                $errors[] = sprintf('%s 同一段内 token 字符类相同，无法区分（%s）：%s', $label, $conflict, $pattern);
            }

            if ($this->containsPrefix($ctx, $pattern)) {
                $errors[] = sprintf('%s 模板不应包含 URL 前缀 %s：%s', $label, $ctx->prefix, $pattern);
            }
        }

        $shape = new Shape($this->catdirDepth(), $suffix);
        $total = count($patterns);
        for ($i = 0; $i < $total; $i++) {
            for ($j = $i + 1; $j < $total; $j++) {
                if ($this->isPaginationPair($patterns[$i], $patterns[$j])) {
                    continue;
                }

                if (!$shape->overlaps($patterns[$i]['pattern'], $patterns[$j]['pattern'])) {
                    continue;
                }

                $errors[] = sprintf(
                    '规则形状冲突：[%s/%s] %s 与 [%s/%s] %s 可能匹配同一路径',
                    $patterns[$i]['type'],
                    $patterns[$i]['variant'],
                    $patterns[$i]['pattern'],
                    $patterns[$j]['type'],
                    $patterns[$j]['variant'],
                    $patterns[$j]['pattern']
                );
            }
        }

        return ['errors' => array_values(array_unique($errors)), 'warnings' => array_values(array_unique($warnings))];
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

        $patterns = $this->patternsOf($target);
        $report   = $patterns === []
            ? ['errors' => ['目标方案没有可用规则'], 'warnings' => []]
            : $this->validatePatterns($ctx, $patterns, $target->suffix);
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

        $patterns = $this->patternsOf($target);
        if ($patterns === []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '目标方案没有可用规则，拒绝切换',
                ['target_scheme_id' => $targetSchemeId]
            );
        }

        $report = $this->validatePatterns($ctx, $patterns, $target->suffix);
        if ($report['errors'] !== []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '规则校验未通过',
                ['errors' => $report['errors'], 'warnings' => $report['warnings']]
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
     * @return array<string, string> "type:variant" => pattern
     */
    private function flatten(Scheme $scheme): array
    {
        $out = [];

        foreach ($scheme->rules as $type => $variants) {
            foreach ($variants as $variant => $pattern) {
                $out[$type . ':' . $variant] = (string) $pattern;
            }
        }

        return $out;
    }

    /**
     * @return array<int, array{type:string,variant:string,pattern:string}>
     */
    private function patternsOf(Scheme $scheme): array
    {
        $out = [];

        foreach ($scheme->rules as $type => $variants) {
            foreach ($variants as $variant => $pattern) {
                $out[] = ['type' => (string) $type, 'variant' => (string) $variant, 'pattern' => (string) $pattern];
            }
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
     * 是否为同一分页族（同 type 的 list + archive）
     *
     * @param array{type:string,variant:string,pattern:string} $a
     * @param array{type:string,variant:string,pattern:string} $b
     */
    private function isPaginationPair(array $a, array $b): bool
    {
        if ($a['type'] !== $b['type']) {
            return false;
        }

        $variants = [$a['variant'], $b['variant']];
        sort($variants);

        return $variants === [RuleParser::ARCHIVE, RuleParser::LIST];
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
