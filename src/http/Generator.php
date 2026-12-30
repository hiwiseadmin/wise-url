<?php

declare(strict_types=1);

namespace wise\url\http;

use wise\url\core\Normalizer;
use wise\url\core\Rule;
use wise\url\core\RuleParser;
use wise\url\core\Scheme;
use wise\url\core\Template;
use wise\url\storage\repository\SchemeRepository;

/**
 * URL 生成器
 *
 * 全站唯一生成入口：插件不得自行拼接 URL 字符串。
 *
 * 两种产物：
 *   - path()     ：含前缀的相对路径（对外）
 *   - relative() ：不含前缀的模板产物（供 Dispatcher 组装 301 目标）
 */
class Generator
{
    /** 单实例内缓存生效方案：列表页逐条生成时避免 N 次重复查库 */
    private ?Scheme $cachedScheme = null;

    public function __construct(
        private SchemeRepository $schemes,
        private EntityRegistry $entities,
        private array $fallbackMap = [],
        private int $siteId = 0,
        private string $prefix = '/',
        private string $siteBase = '',
        private string $host = '',
        private string $app = '',
        private bool $enabled = true,
    ) {
    }

    /**
     * 相对路径（含前缀；伪静态不可用时返回查询串形态）
     */
    public function path(string $type, $entity, int $page = 1): string
    {
        $page     = max(1, $page);
        $relative = $this->relative($type, $entity, $page);

        if ($relative === null) {
            if ($page > 1) {
                $base = $this->path($type, $entity, 1);

                return $base . (str_contains($base, '?') ? '&' : '?') . 'page=' . $page;
            }

            return $this->queryFallback($type, $entity, $page);
        }

        return Normalizer::join($this->prefix, $relative);
    }

    /**
     * 不含前缀的路径（模板渲染产物）
     */
    public function relative(string $type, $entity, int $page = 1, ?Scheme $scheme = null): ?string
    {
        if (!$this->enabled) {
            return null;
        }

        $page   = max(1, $page);
        $scheme = $scheme ?? ($this->cachedScheme ??= $this->schemes->activeByPrefix($this->siteId, $this->prefix, $this->host));

        if ($scheme === null) {
            return null;
        }

        $rules = $this->generationRules($scheme, $type, $page);
        if ($rules === []) {
            return null;
        }

        $provider = $this->entities->get($type, $this->app);
        $tokens   = $provider !== null ? $provider->tokens($entity) : (array) $entity;
        $tokens['page'] = $page;

        $template = new Template($scheme->suffix);
        foreach ($rules as $rule) {
            $path = $this->renderRule($rule, $template, $tokens);
            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    /**
     * 某 type 参与生成的规则（按优先级/具体度排序，仅 kind=entity、generate=1、有 pattern）
     *
     * 第 1 页优先非 archive（list/detail）；只有 archive 时才用 archive（archiveOnly 语义）。
     * 第 N 页只用 archive 规则。
     *
     * @return array<int, Rule>
     */
    private function generationRules(Scheme $scheme, string $type, int $page): array
    {
        $nonArchive = [];
        $archive    = [];

        foreach ($scheme->ruleList as $rule) {
            if (!$rule->status || !$rule->generate || !$rule->isEntity()) {
                continue;
            }
            if ($rule->type !== $type || $rule->pattern === '') {
                continue;
            }
            if ($rule->variant === RuleParser::ARCHIVE) {
                $archive[] = $rule;
            } else {
                $nonArchive[] = $rule;
            }
        }

        if ($page <= 1) {
            return $nonArchive !== [] ? $nonArchive : $archive;
        }

        return $archive;
    }

    /**
     * 渲染单条规则：必填 token（含 catdir）为空视为不可渲染
     *
     * @param array<string, mixed> $tokens
     */
    private function renderRule(Rule $rule, Template $template, array $tokens): ?string
    {
        foreach ($template->requiredTokens($rule->pattern) as $token) {
            if ((string) ($tokens[$token] ?? '') === '') {
                return null;
            }
        }

        try {
            $path = $template->render($rule->pattern, $tokens);
        } catch (\Throwable) {
            return null;
        }

        return $path === '' ? null : $path;
    }

    /**
     * 分页路径（archive 规则渲染，页码替换为占位符）
     *
     * 供消费方生成「list_{page}.html」这类分页模板；无 archive 规则时返回 null，
     * 由调用方回落「规范路径 + ?page=」。
     */
    public function paginationPath(string $type, $entity, string $placeholder = '__PAGE__'): ?string
    {
        if (!$this->enabled) {
            return null;
        }

        $scheme = $this->cachedScheme ??= $this->schemes->activeByPrefix($this->siteId, $this->prefix, $this->host);

        if ($scheme === null) {
            return null;
        }

        $rules = [];
        foreach ($scheme->ruleList as $rule) {
            if (!$rule->status || !$rule->generate || !$rule->isEntity()) {
                continue;
            }
            if ($rule->type !== $type || $rule->variant !== RuleParser::ARCHIVE || $rule->pattern === '') {
                continue;
            }
            $rules[] = $rule;
        }
        if ($rules === []) {
            return null;
        }

        $provider = $this->entities->get($type, $this->app);
        $tokens   = $provider !== null ? $provider->tokens($entity) : (array) $entity;
        $tokens['page'] = $placeholder;

        $template = new Template($scheme->suffix);
        foreach ($rules as $rule) {
            $missing = false;
            foreach ($template->requiredTokens($rule->pattern) as $token) {
                if ($token === 'page') {
                    continue;
                }
                if ((string) ($tokens[$token] ?? '') === '') {
                    $missing = true;
                    break;
                }
            }
            if ($missing) {
                continue;
            }

            try {
                $path = $template->render($rule->pattern, $tokens);
            } catch (\Throwable) {
                continue;
            }

            if ($path === '' || str_contains($path, '{')) {
                continue;
            }

            return Normalizer::join($this->prefix, $path);
        }

        return null;
    }

    /**
     * 绝对 URL
     */
    public function to(string $type, $entity, int $page = 1): string
    {
        $path = $this->path($type, $entity, $page);

        if (preg_match('#^https?://#i', $path) === 1) {
            return $path;
        }

        $base = rtrim(trim($this->siteBase), '/');

        return $base === '' ? $path : $base . '/' . ltrim($path, '/');
    }

    /**
     * 查询串兜底形态（固定，不参与规则配置）
     *
     * fallback 路由是「应用内完整路径」，不再叠加 URL 前缀。
     */
    public function queryFallback(string $type, $entity, int $page = 1): string
    {
        $route    = trim((string) ($this->fallbackMap[$type] ?? ''), '/');
        $provider = $this->entities->get($type, $this->app);
        $tokens   = $provider !== null ? $provider->tokens($entity) : (array) $entity;

        switch ($type) {
            case 'content':
                $slug   = (string) ($tokens['slug'] ?? $tokens['alias'] ?? '');
                $params = $slug !== ''
                    ? ['slug' => $slug]
                    : ['id' => (int) ($tokens['id'] ?? 0)];
                break;
            case 'category':
                $params = ['catid' => (int) ($tokens['catid'] ?? $tokens['id'] ?? 0)];
                break;
            case 'tag':
                $params = ['id' => (int) ($tokens['id'] ?? 0)];
                break;
            default:
                $params = ['id' => (int) ($tokens['id'] ?? 0)];
        }

        if ($page > 1) {
            $params['page'] = $page;
        }

        $base  = $route === '' ? '' : $route;
        $query = http_build_query($params);

        return ($base === '' ? '/' : $base) . ($query !== '' ? '?' . $query : '');
    }

    /**
     * 复制到指定站点/前缀上下文
     */
    public function withContext(int $siteId, string $prefix, string $siteBase = '', string $host = ''): self
    {
        $clone              = clone $this;
        $clone->siteId      = $siteId;
        $clone->prefix      = Normalizer::prefix($prefix);
        $clone->siteBase    = $siteBase !== '' ? rtrim(trim($siteBase), '/') : $this->siteBase;
        $clone->host        = $host !== '' ? Normalizer::host($host) : $this->host;
        $clone->cachedScheme = null;

        return $clone;
    }

    /**
     * 切换空间维度（同一站点/前缀在不同域名下可有不同生效方案）
     */
    public function withHost(string $host): self
    {
        $clone              = clone $this;
        $clone->host        = Normalizer::host($host);
        $clone->cachedScheme = null;

        return $clone;
    }

    /**
     * 替换绝对地址基址（空串 = 只输出路径）
     */
    public function withBase(string $base): self
    {
        $clone           = clone $this;
        $clone->siteBase = rtrim(trim($base), '/');

        return $clone;
    }

    /**
     * 切换消费方标识（同名 type 的 provider 按 app 隔离）
     *
     * 只影响 provider 查找，不改变站点 / 前缀 / 域名，因此不需要重置方案缓存。
     */
    public function withApp(string $app): self
    {
        $clone      = clone $this;
        $clone->app = trim($app);

        return $clone;
    }
}
