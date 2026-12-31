<?php

declare(strict_types=1);

namespace wise\url\http;

use wise\url\core\Normalizer;
use wise\url\core\Space;

/**
 * 空间调度器（纯逻辑）
 *
 * 输入：已选定的空间 + 去掉空间前缀后的路径
 * 输出：SpaceAction（调用处理器 / 301 / 410 / 404）
 *
 * 不实例化控制器、不读 Request、不写 Response——这些由宿主 dispatch 负责。
 */
class SpaceDispatcher
{
    public function __construct(
        private Dispatcher $resolver,
        private HandlerRegistry $handlers,
    ) {
    }

    public function dispatch(Space $space, string $rest, int $siteId = 0, string $query = ''): SpaceAction
    {
        $rest = Normalizer::path($rest);

        $entry = $this->handlers->findEntry($rest, $space->app);
        if ($entry !== null) {
            return SpaceAction::call($entry, ['path' => $rest], 'entry');
        }

        $siteId    = $siteId > 0 ? $siteId : $space->siteId;
        $fallback  = $this->handlers->findFallback($space->app);
        $ruleTypes = $this->resolver->activeRuleTypes($siteId, $space->prefix, $space->host);

        $useNative = $ruleTypes === []
            ? $this->handlers->types($space->app) !== []
            : array_intersect($this->handlers->types($space->app), $ruleTypes) !== [];

        if ($fallback !== null && !$useNative) {
            return SpaceAction::call($fallback, ['path' => $rest]);
        }

        $fullPath = Normalizer::path($space->prefix . '/' . $rest);

        if ($query !== '') {
            $resolved = $this->resolver->resolve(
                '/' . $fullPath,
                $siteId,
                $space->host,
                $space->app,
                $query
            );
        } else {
            $resolved = $this->resolver->resolve(
                '/' . $fullPath,
                $siteId,
                $space->host,
                $space->app
            );
        }

        if ($resolved->isRedirect()) {
            return SpaceAction::redirect((string) $resolved->redirect, $resolved->status);
        }

        if ($resolved->status === 410) {
            return SpaceAction::gone();
        }

        if ($resolved->isFound()) {
            $handler = $this->handlers->findHandler($resolved->type, $space->app)
                ?? $this->handlers->findFallback($space->app);

            if ($handler === null) {
                return SpaceAction::notFound();
            }

            $params = [
                'id'    => $resolved->id,
                'page'  => $resolved->page,
                'type'  => $resolved->type,
                'path'  => $rest,
            ];
            if ($resolved->tokens !== []) {
                $params['tokens'] = $resolved->tokens;
            }

            return SpaceAction::call(
                $handler,
                $params,
                $resolved->type,
                $resolved->id,
                $resolved->page
            );
        }

        $fallback = $this->handlers->findFallback($space->app);
        if ($fallback !== null) {
            return SpaceAction::call($fallback, ['path' => $rest]);
        }

        return SpaceAction::notFound();
    }

    /**
     * 非规范域 301 目标
     *
     * 规则：同站点、**同消费方（app）**、`canonical=1`、host 非空且与当前 host 不同、
     * 前缀匹配当前路径。多个候选取最长前缀。返回 null 表示无需跳转。
     *
     * 为什么必须限同 app：canonical 表达的是「同一份内容有多个域名，归一到其中一个」。
     * 一个站点下可以并存多个插件的空间（官网根空间 `www.example.com` +
     * 文档独立域名 `docs.example.com`，二者常用同一个 site_id），此时文档域的
     * canonical 会把官网域名整体 301 到文档域 —— 访问 www 被带到 docs。
     * 归一因此只在「同站点 + 同插件」内生效，跨插件域名互不接管。
     *
     * @param Space[] $spaces
     */
    public function canonicalTarget(
        Space $space,
        string $host,
        string $path,
        array $spaces,
        string $scheme = 'https'
    ): ?string {
        if ($space->canonical) {
            return null;
        }

        $host = Normalizer::host($host);
        $origin  = '/' . ltrim($path, '/');
        $path    = '/' . ltrim(Normalizer::path($path), '/');

        $best    = null;
        $bestLen = -1;

        foreach ($spaces as $candidate) {
            if (!$candidate instanceof Space || !$candidate->status || !$candidate->canonical) {
                continue;
            }
            if ($candidate->host === '' || $candidate->siteId !== $space->siteId) {
                continue;
            }
            if ($candidate->app !== $space->app) {
                continue;
            }
            if (Normalizer::host($candidate->host) === $host) {
                continue;
            }
            if (Normalizer::stripPrefix($path, $candidate->prefix) === null) {
                continue;
            }

            $length = strlen(Normalizer::prefix($candidate->prefix));
            if ($length > $bestLen) {
                $best    = $candidate;
                $bestLen = $length;
            }
        }

        return $best === null ? null : $scheme . '://' . $best->host . $origin;
    }
}
