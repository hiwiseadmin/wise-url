<?php

declare(strict_types=1);

namespace wise\url\storage\repository;

use think\facade\Db;
use wise\url\core\Normalizer;
use wise\url\core\Rule;
use wise\url\core\RuleNormalizer;
use wise\url\core\RuleParser;
use wise\url\core\Scheme;
use wise\url\core\UrlContext;
use wise\url\exception\UrlException;
use wise\url\storage\model\PrefixModel;
use wise\url\storage\model\RuleModel;
use wise\url\storage\model\SchemeModel;

/**
 * 方案仓库
 *
 * 两类查询必须区分：
 *   - 消费方视角（*For / active）→ 带 app 约束，实现配置隔离
 *   - 解析侧（activeByPrefix / allPrefixes）→ 不带 app 约束
 *     因为 URL 空间是全局的，一个前缀只能有一个生效方案
 */
class SchemeRepository
{
    private RuleParser $parser;

    public function __construct(?RuleParser $parser = null)
    {
        $this->parser = $parser ?? new RuleParser();
    }


    /**
     * 按前缀取生效方案
     *
     * host 查询语义：精确 host 优先，`host=''` 兜底；host 为空时只看兜底行。
     */
    public function activeByPrefix(int $siteId, string $prefix, string $host = ''): ?Scheme
    {
        $prefix = Normalizer::prefix($prefix);

        try {
            $binding = $this->findBinding($siteId, $prefix, $host);
            if ($binding === null || (int) $binding->active_scheme_id <= 0) {
                return null;
            }

            return $this->find((int) $binding->active_scheme_id);
        } catch (\Throwable $e) {
            error_log('[wise-url] SchemeRepository::activeByPrefix 失败：' . $e->getMessage());

            return null;
        }
    }

    /**
     * 某站点全部前缀绑定（精确 host + 空 host 兜底，同一前缀精确行优先）
     *
     * @return array<int, array<string, mixed>>
     */
    public function allPrefixes(int $siteId = 0, string $host = ''): array
    {
        $host = Normalizer::host($host);

        $rows = null;

        foreach ([['status', 'host'], ['status'], ['host'], []] as $columns) {
            try {
                $query = PrefixModel::where('site_id', $siteId);

                if (in_array('host', $columns, true)) {
                    $query->whereIn('host', $host === '' ? [''] : [$host, '']);
                }
                if (in_array('status', $columns, true)) {
                    $query->where('status', 1);
                }

                $rows = $query->select()->toArray();
                break;
            } catch (\Throwable) {
                continue;
            }
        }

        if ($rows === null) {
            return [];
        }

        $map = [];
        foreach ($rows as $row) {
            $prefix = (string) ($row['prefix'] ?? '');
            if ($prefix === '') {
                continue;
            }

            $rowHost = (string) ($row['host'] ?? '');
            if (!isset($map[$prefix]) || ($host !== '' && $rowHost === $host)) {
                $map[$prefix] = $row;
            }
        }

        return array_values($map);
    }


    /**
     * 取本消费方在某前缀上的生效方案
     *
     * 绑定行属于其他 app 时视为「无方案」，从而无法读取他人配置。
     */
    public function active(UrlContext $ctx): ?Scheme
    {
        $scheme = $this->activeByPrefix($ctx->siteId, $ctx->prefix, $ctx->host);
        if ($scheme === null) {
            return null;
        }

        $binding = $this->binding($ctx);
        if ($binding === null) {
            return null;
        }

        if (!$ctx->owns((string) ($binding['app'] ?? '')) || !$ctx->owns(trim((string) $scheme->app))) {
            return null;
        }

        return $scheme;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function prefixesFor(UrlContext $ctx): array
    {
        try {
            $query = PrefixModel::where('site_id', $ctx->siteId)
                ->whereIn('host', $ctx->host === '' ? [''] : [$ctx->host, '']);

            if (!$ctx->isGlobal()) {
                $query->where(function ($q) use ($ctx): void {
                    $q->where('app', $ctx->app)->whereOr('app', '');
                });
            }

            return $query->select()->toArray();
        } catch (\Throwable) {
            try {
                $query = PrefixModel::where('site_id', $ctx->siteId);
                if (!$ctx->isGlobal()) {
                    $query->where(function ($q) use ($ctx): void {
                        $q->where('app', $ctx->app)->whereOr('app', '');
                    });
                }

                return $query->select()->toArray();
            } catch (\Throwable) {
                return [];
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function allFor(UrlContext $ctx): array
    {
        try {
            $query = SchemeModel::order('id', 'asc');
            if (!$ctx->isGlobal()) {
                $query->where(function ($q) use ($ctx): void {
                    $q->where('app', $ctx->app)->whereOr('app', '');
                });
            }

            return $query->select()->toArray();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * 取方案并校验归属（消费方读取他人方案时返回 null）
     */
    public function findForContext(UrlContext $ctx, int $id): ?Scheme
    {
        try {
            $row = SchemeModel::find($id);
            if ($row === null) {
                return null;
            }

            $owner = (string) $row->app;
            if ($owner !== '' && !$ctx->isGlobal() && $owner !== $ctx->app) {
                return null;
            }

            return $this->find($id);
        } catch (\Throwable) {
            return null;
        }
    }


    public function find(int $id): ?Scheme
    {
        try {
            $row = SchemeModel::find($id);
            if ($row === null) {
                return null;
            }

            $rules = $this->rulesForScheme($id);
            if ($rules === null) {
                return null;
            }

            return Scheme::fromRows($row->toArray(), $rules);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 读取方案规则行（旧库缺 archived 列时退回不带归档过滤的查询）
     *
     * 缺列时不能让整个方案读取失败：读取失败会被生成侧视为「无方案」，
     * 全站链接静默退化为查询串兜底，而前台规则解析也随之失效。
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function rulesForScheme(int $id): ?array
    {
        try {
            return RuleModel::where('scheme_id', $id)
                ->where('archived', 0)
                ->order('priority', 'desc')
                ->order('id', 'asc')
                ->select()
                ->toArray();
        } catch (\Throwable $e) {
            if (!$this->isMissingColumn($e)) {
                return null;
            }
        }

        try {
            return RuleModel::where('scheme_id', $id)
                ->order('priority', 'desc')
                ->order('id', 'asc')
                ->select()
                ->toArray();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 按来源 preset 查找本消费方已导入的方案（避免重复导入）
     */
    public function findByPreset(UrlContext $ctx, string $presetId): ?Scheme
    {
        if ($presetId === '') {
            return null;
        }

        try {
            $query = SchemeModel::where('source_preset', $presetId);
            if (!$ctx->isGlobal()) {
                $query->where('app', $ctx->app);
            }

            $row = $query->order('id', 'desc')->find();

            return $row === null ? null : $this->find((int) $row->id);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        try {
            return SchemeModel::order('id', 'asc')->select()->toArray();
        } catch (\Throwable) {
            return [];
        }
    }


    /**
     * 把 preset 复制入库（`|` 在此展开为多行）
     *
     * @param array<string, mixed> $preset
     * @return int 新方案 ID
     *
     * @throws UrlException 前缀已被其他消费方占用
     */
    public function importPreset(UrlContext $ctx, string $presetId, array $preset): int
    {
        $this->assertPrefixWritable($ctx);

        if (!is_array($preset['rules'] ?? null) || $preset['rules'] === []) {
            throw UrlException::code(
                UrlException::RULE_INVALID,
                '方案规则为空：拒绝导入（否则导入后全站 URL 不可解析）',
                ['preset' => $presetId, 'app' => $ctx->app]
            );
        }

        return (int) Db::transaction(function () use ($ctx, $presetId, $preset): int {
            $scheme = SchemeModel::create([
                'app'            => $ctx->app,
                'name'           => (string) ($preset['label'] ?? $presetId),
                'mode'           => (string) ($preset['mode'] ?? Scheme::MODE_TRACKED),
                'suffix'         => (string) ($preset['suffix'] ?? '.html'),
                'source_preset'  => $presetId,
                'preset_version' => (string) ($preset['version'] ?? ''),
                'version'        => 1,
                'status'         => 1,
            ]);

            $schemeId = (int) $scheme->id;
            $this->writeRules($schemeId, (array) ($preset['rules'] ?? []), $ctx->app);

            if ($this->binding($ctx) === null) {
                $this->bindPrefix($ctx, $schemeId);
            }

            return $schemeId;
        });
    }

    /**
     * 写入规则（兼容 1.0 `type => 字符串` 与 2.0 规则数组列表）
     *
     * 非法条目跳过（调用方应先用 SchemeService::validateRules 校验）；
     * 不在事务内吞异常：写入失败必须让外层事务回滚。
     *
     * @param array<int|string, mixed> $rules
     */
    public function writeRules(int $schemeId, array $rules, string $owner = ''): void
    {
        $normalized = (new RuleNormalizer($this->parser))->normalize($rules, $owner);

        foreach ($normalized['rules'] as $item) {
            $rule = Rule::fromArray($item);
            if ($rule->type === '') {
                continue;
            }
            if ($rule->pattern === '' && ($rule->regex === null || $rule->regex === '')) {
                continue;
            }

            $row = $rule->toRow();
            $row['scheme_id'] = $schemeId;
            $row['owner']     = $rule->owner !== '' ? $rule->owner : $owner;
            $row['status']    = $rule->status ? 1 : 0;
            $row['archived']  = 0;

            RuleModel::create($row);
        }
    }

    /**
     * 覆盖方案的规则（旧规则归档而非物理删除，便于审计/回滚；不占用启停 status）
     *
     * @param array<int|string, mixed> $rules
     */
    public function replaceRules(int $schemeId, array $rules, string $owner = ''): void
    {
        Db::transaction(function () use ($schemeId, $rules, $owner): void {
            RuleModel::where('scheme_id', $schemeId)
                ->where('archived', 0)
                ->update(['archived' => 1]);

            $this->writeRules($schemeId, $rules, $owner);

            $this->bumpVersion($schemeId);
        });
    }

    /**
     * 新增一条规则（支持单条定义或含 `|` 的旧字符串自动展开）
     *
     * @param array<string, mixed> $rule 2.0 规则定义数组
     * @return int 新规则 ID（多条展开时返回第一条）
     *
     * @throws \InvalidArgumentException 规则定义无法规范化
     */
    public function addRule(int $schemeId, array $rule, string $owner = ''): int
    {
        $normalized = (new RuleNormalizer($this->parser))->normalize([$rule], $owner);
        if ($normalized['rules'] === []) {
            throw new \InvalidArgumentException('规则定义无效，无法新增');
        }

        $firstId = 0;
        Db::transaction(function () use ($schemeId, $normalized, $owner, &$firstId): void {
            foreach ($normalized['rules'] as $item) {
                $model = Rule::fromArray($item);
                if ($model->type === '') {
                    continue;
                }
                $row = $model->toRow();
                $row['scheme_id'] = $schemeId;
                $row['owner']     = $model->owner !== '' ? $model->owner : $owner;
                $row['status']    = $model->status ? 1 : 0;
                $row['archived']  = 0;

                $created = RuleModel::create($row);
                if ($firstId === 0) {
                    $firstId = (int) $created->id;
                }
            }

            $this->bumpVersion($schemeId);
        });

        if ($firstId <= 0) {
            throw new \InvalidArgumentException('规则定义无效，无法新增');
        }

        return $firstId;
    }

    /**
     * 更新一条规则（按 scheme_id + id 精确匹配）
     *
     * @param array<string, mixed> $rule
     */
    public function updateRule(int $schemeId, int $ruleId, array $rule, string $owner = ''): bool
    {
        $model = RuleModel::where('scheme_id', $schemeId)
            ->where('archived', 0)
            ->where('id', $ruleId)
            ->find();
        if ($model === null) {
            return false;
        }

        $existing   = Rule::fromArray($model->toArray())->toArray();
        $normalized = (new RuleNormalizer($this->parser))->normalize([array_merge($existing, $rule)], $owner);
        if ($normalized['rules'] === []) {
            return false;
        }

        $item = Rule::fromArray($normalized['rules'][0]);
        if ($item->type === '') {
            return false;
        }

        $row = $item->toRow();
        $row['owner'] = $item->owner !== '' ? $item->owner : ((string) $model->owner !== '' ? (string) $model->owner : $owner);
        $row['status'] = $item->status ? 1 : 0;
        $row['archived'] = 0;

        Db::transaction(function () use ($model, $row, $schemeId): void {
            $model->save($row);
            $this->bumpVersion($schemeId);
        });

        return true;
    }

    /**
     * 删除一条规则（物理删除；启停用 updateRule/status）
     */
    public function deleteRule(int $schemeId, int $ruleId): bool
    {
        $model = RuleModel::where('scheme_id', $schemeId)
            ->where('archived', 0)
            ->where('id', $ruleId)
            ->find();
        if ($model === null) {
            return false;
        }

        Db::transaction(function () use ($model, $schemeId): void {
            $model->delete();
            $this->bumpVersion($schemeId);
        });

        return true;
    }

    /**
     * 调整规则顺序 / 优先级
     *
     * @param array<int, int> $order 有序 ID 列表（高→低，自动分配 10 步长 priority）
     *                               或 {ruleId: priority} 映射（直接写入）
     */
    public function reorderRules(int $schemeId, array $order): void
    {
        if ($order === []) {
            return;
        }

        $models = [];
        $rows = RuleModel::where('scheme_id', $schemeId)->where('archived', 0)->select();
        foreach ($rows as $row) {
            $models[(int) $row->id] = $row;
        }

        Db::transaction(function () use ($schemeId, $order, $models): void {
            if (array_is_list($order)) {
                $count = count($order);
                foreach ($order as $index => $ruleId) {
                    $model = $models[(int) $ruleId] ?? null;
                    if ($model === null) {
                        continue;
                    }
                    $model->save(['priority' => ($count - $index) * 10]);
                }
            } else {
                foreach ($order as $ruleId => $priority) {
                    $model = $models[(int) $ruleId] ?? null;
                    if ($model === null) {
                        continue;
                    }
                    $model->save(['priority' => (int) $priority]);
                }
            }

            $this->bumpVersion($schemeId);
        });
    }

    /**
     * 规则变更后递增方案版本（用于缓存失效 / 切换预演比对）
     */
    private function bumpVersion(int $schemeId): void
    {
        $scheme = SchemeModel::find($schemeId);
        if ($scheme !== null) {
            $scheme->save(['version' => (int) $scheme->version + 1]);
        }
    }

    /**
     * 绑定前缀到方案（不存在则创建）
     *
     * @throws UrlException 前缀已被其他消费方占用
     */
    public function bindPrefix(UrlContext $ctx, int $schemeId): void
    {
        $this->assertPrefixWritable($ctx);

        try {
            $binding = $this->findBinding($ctx->siteId, $ctx->prefix, $ctx->host, false, false);

            if ($binding === null) {
                $payload = [
                    'site_id'          => $ctx->siteId,
                    'host'             => $ctx->host,
                    'app'              => $ctx->app,
                    'prefix'           => $ctx->prefix,
                    'active_scheme_id' => $schemeId,
                    'canonical'        => 0,
                    'status'           => 1,
                    'updated_at'       => date('Y-m-d H:i:s'),
                ];

                try {
                    PrefixModel::create($payload);
                } catch (\Throwable $e) {
                    if ($ctx->host !== '' || !$this->isMissingColumn($e)) {
                        throw $e;
                    }

                    unset($payload['host'], $payload['canonical'], $payload['status']);
                    PrefixModel::create($payload);
                }

                return;
            }

            $binding->save([
                'app'              => $ctx->app !== '' ? $ctx->app : (string) $binding->app,
                'active_scheme_id' => $schemeId,
                'updated_at'       => date('Y-m-d H:i:s'),
            ]);
        } catch (UrlException $e) {
            throw $e;
        }
    }

    /**
     * 切换方案：只改激活指针（事务 + 行锁，保证同一前缀串行）
     *
     * @throws UrlException 绑定的归属不属于本上下文
     */
    public function activate(UrlContext $ctx, int $schemeId, string $operator = ''): bool
    {
        try {
            $scheme = SchemeModel::find($schemeId);
            if ($scheme === null) {
                return false;
            }

            return (bool) Db::transaction(function () use ($ctx, $scheme, $schemeId, $operator): bool {
                $binding = $this->findBinding($ctx->siteId, $ctx->prefix, $ctx->host, true, false);

                if ($binding === null) {
                    return false;
                }

                $owner = (string) $binding->app;
                if ($owner !== '' && !$ctx->isGlobal() && $owner !== $ctx->app) {
                    throw UrlException::code(
                        UrlException::SCOPE_DENIED,
                        sprintf('前缀 %s 属于 %s，%s 无权切换', $ctx->prefix, $owner, $ctx->app),
                        ['prefix' => $ctx->prefix, 'owner' => $owner]
                    );
                }

                $schemeApp = trim((string) $scheme->app);
                if (!$ctx->owns($schemeApp)) {
                    throw UrlException::code(
                        UrlException::SCOPE_DENIED,
                        sprintf('方案 #%d 属于 %s，%s 无权切换到该方案', $schemeId, $schemeApp, $ctx->app),
                        ['scheme_id' => $schemeId, 'owner' => $schemeApp]
                    );
                }

                $from = (int) $binding->active_scheme_id;

                $binding->save([
                    'prev_scheme_id'   => $from > 0 ? $from : 0,
                    'active_scheme_id' => $schemeId,
                    'last_switched_at' => date('Y-m-d H:i:s'),
                    'last_switched_by' => $operator,
                    'updated_at'       => date('Y-m-d H:i:s'),
                ]);

                return true;
            });
        } catch (UrlException $e) {
            throw $e;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 回滚到上一方案（与 activate 互换 prev/active，可来回切）
     *
     * @return int 回滚后的 active 方案 ID；0 表示不可回滚
     */
    public function rollback(UrlContext $ctx, string $operator = ''): int
    {
        try {
            return (int) Db::transaction(function () use ($ctx, $operator): int {
                $binding = $this->findBinding($ctx->siteId, $ctx->prefix, $ctx->host, true, false);

                if ($binding === null) {
                    return 0;
                }

                $owner = (string) $binding->app;
                if ($owner !== '' && !$ctx->isGlobal() && $owner !== $ctx->app) {
                    throw UrlException::code(
                        UrlException::SCOPE_DENIED,
                        sprintf('前缀 %s 属于 %s，%s 无权回滚', $ctx->prefix, $owner, $ctx->app),
                        ['prefix' => $ctx->prefix, 'owner' => $owner]
                    );
                }

                $prev = (int) $binding->prev_scheme_id;
                $prevRow = $prev > 0 ? SchemeModel::find($prev) : null;
                if ($prev <= 0 || $prevRow === null) {
                    return 0;
                }

                $prevApp = trim((string) $prevRow->app);
                if (!$ctx->owns($prevApp)) {
                    throw UrlException::code(
                        UrlException::SCOPE_DENIED,
                        sprintf('上一方案 #%d 属于 %s，%s 无权回滚到该方案', $prev, $prevApp, $ctx->app),
                        ['scheme_id' => $prev, 'owner' => $prevApp]
                    );
                }

                $current = (int) $binding->active_scheme_id;

                $binding->save([
                    'active_scheme_id' => $prev,
                    'prev_scheme_id'   => $current,
                    'last_switched_at' => date('Y-m-d H:i:s'),
                    'last_switched_by' => $operator,
                    'updated_at'       => date('Y-m-d H:i:s'),
                ]);

                return $prev;
            });
        } catch (UrlException $e) {
            throw $e;
        } catch (\Throwable) {
            return 0;
        }
    }

    public function parser(): RuleParser
    {
        return $this->parser;
    }


    /**
     * @return array<string, mixed>|null
     */
    private function binding(UrlContext $ctx): ?array
    {
        try {
            $row = $this->findBinding($ctx->siteId, $ctx->prefix, $ctx->host, false, false);

            return $row === null ? null : $row->toArray();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 查询前缀绑定行：精确 host 优先，空 host 兜底；旧库缺 host 列时回退旧查询
     *
     * $allowFallback 只允许「读」路径开启（解析 / 生成）：写路径（绑定、切换、回滚、
     * 归属判定）必须命中精确 (site_id, host, prefix) 行，否则会把主域名空间的
     * 兜底行当成子域名的绑定，静默改写别人的激活指针。
     */
    private function findBinding(
        int $siteId,
        string $prefix,
        string $host = '',
        bool $lock = false,
        bool $allowFallback = true
    ): ?PrefixModel {
        $prefix = Normalizer::prefix($prefix);
        $host   = Normalizer::host($host);

        try {
            $query = PrefixModel::where('site_id', $siteId)->where('prefix', $prefix)->where('host', $host);
            if ($lock) {
                $query->lock(true);
            }
            $row = $query->find();
        } catch (\Throwable $e) {
            if (!$this->isMissingColumn($e)) {
                throw $e;
            }

            $query = PrefixModel::where('site_id', $siteId)->where('prefix', $prefix);
            if ($lock) {
                $query->lock(true);
            }

            return $query->find();
        }

        if ($row !== null || $host === '' || !$allowFallback) {
            return $row;
        }

        $query = PrefixModel::where('site_id', $siteId)->where('prefix', $prefix)->where('host', '');
        if ($lock) {
            $query->lock(true);
        }

        return $query->find();
    }

    private function isMissingColumn(\Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'unknown column') || str_contains($message, 'no such column');
    }

    /**
     * 前缀写入前的归属校验
     *
     * @throws UrlException
     */
    private function assertPrefixWritable(UrlContext $ctx): void
    {
        $binding = $this->binding($ctx);
        if ($binding === null) {
            return;
        }

        $owner = (string) ($binding['app'] ?? '');
        if ($owner !== '' && !$ctx->isGlobal() && $owner !== $ctx->app) {
            throw UrlException::code(
                UrlException::PREFIX_TAKEN,
                sprintf('前缀 %s 已被 %s 占用', $ctx->prefix, $owner),
                ['prefix' => $ctx->prefix, 'owner' => $owner, 'app' => $ctx->app]
            );
        }
    }
}
