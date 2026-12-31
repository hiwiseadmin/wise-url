<?php

declare(strict_types=1);

namespace wise\url\storage\repository;

use think\facade\Db;
use wise\url\core\Normalizer;
use wise\url\storage\model\AliasModel;
use wise\url\storage\model\CurrentModel;
use wise\url\storage\model\HistoryModel;

/**
 * URL 账本仓库
 *
 * 三张表分工：
 *   - current : 派生索引（可重建）
 *   - history : 契约账本（只增不删，orphan=1 为墓碑）
 *   - alias   : 手工别名
 *
 * 空间维度（host）：
 *   - 写入带精确 host（同一 站点+前缀 可绑多个域名，账本各自独立）；
 *   - 读取「精确 host 优先、空 host 兜底」：空 host 作为未区分空间的历史数据兼容兜底；
 *   - 旧库尚未添加 host 列时自动降级为不带 host 的查询/写入，不抛错。
 */
class AliasRepository
{
    /**
     * @var array<string, bool> 逻辑表名 => host 列是否可用
     *
     * 进程内静态缓存：一次探测服务整个请求（常驻运行时为整个进程），
     * 避免每次解析都发一条 SHOW COLUMNS。迁移后需重启进程（与新代码发布同批）。
     */
    private static array $hostColumns = [];

    public function findAlias(int $siteId, string $prefix, string $path, string $host = ''): ?array
    {
        return $this->findOne('wise_url_alias', AliasModel::class, $siteId, $prefix, $path, $host);
    }

    public function findHistory(int $siteId, string $prefix, string $path, string $host = ''): ?array
    {
        return $this->findOne('wise_url_history', HistoryModel::class, $siteId, $prefix, $path, $host);
    }

    /**
     * 当前索引走精确 host：它是派生态，跨域名兜底会解析到别的域名实体，
     * 旧行可通过 `wise:url:rebuild --host=...` 一次性补齐。
     */
    public function findCurrent(int $siteId, string $prefix, string $path, string $host = ''): ?array
    {
        return $this->findOne('wise_url_current', CurrentModel::class, $siteId, $prefix, $path, $host, false);
    }

    /**
     * 实体的当前规范路径
     */
    public function currentPath(int $siteId, string $prefix, string $type, int $id, string $host = ''): ?string
    {
        try {
            $query = CurrentModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('entity_type', $type)
                ->where('entity_id', $id);

            if ($this->hasHost('wise_url_current')) {
                $query->where('host', Normalizer::host($host));
            }

            $row = $query->find();

            return $row === null ? null : (string) $row->url_path;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 清空某 (站点, 域名, 前缀) 的当前索引（重建前调用）
     *
     * current 是派生态：重建必须「先清后写」，否则已删除实体 / 已变更路径
     * 留下的旧行会残留，并因解析瀑布里 current 先于 history 而被优先命中
     * （旧 URL 返回错实体、410 墓碑失效）。
     *
     * 必须带 host：只清本空间的派生行，不能把另一域名同前缀的索引一起删掉。
     *
     * @return int 被清理的行数
     */
    public function purgeCurrent(int $siteId, string $prefix, string $host = ''): int
    {
        $withHost = $this->hasHost('wise_url_current');

        try {
            $query = CurrentModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix));

            if ($withHost) {
                $query->where('host', Normalizer::host($host));
            }

            return (int) $query->delete();
        } catch (\Throwable $e) {
            throw new \RuntimeException('清空当前 URL 索引失败：' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * 列出某空间的当前索引行（快照 / 回填用）
     *
     * @return array<int, array<string, mixed>>
     */
    public function allCurrent(int $siteId, string $prefix = '/', string $host = ''): array
    {
        try {
            $query = CurrentModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix));

            if ($this->hasHost('wise_url_current')) {
                $query->where('host', Normalizer::host($host));
            }

            return $query->order('entity_type', 'asc')
                ->order('entity_id', 'asc')
                ->select()
                ->toArray();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * 删除指定路径的历史行（回填时用于把「墓碑 / 旧 301」重置成新结论）
     *
     * pushHistory 遇到已存在的行会跳过且不覆盖 orphan 标记；回填需要
     * 「旧行 → 新结论」的翻转能力，因此先精确删除再由调用方重新写入。
     */
    public function deleteHistory(int $siteId, string $prefix, string $path, string $host = ''): int
    {
        $path = Normalizer::path($path);
        if ($path === '') {
            return 0;
        }

        try {
            $query = HistoryModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('url_path', $path);

            if ($this->hasHost('wise_url_history')) {
                $query->where('host', Normalizer::host($host));
            }

            return (int) $query->delete();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 删除某实体的当前索引行（实体 URL 变更后调用）
     *
     * 只删 (site, prefix, host, type, id)：new 路径本来就能由方案规则反解，
     * 而旧的 current 行会在解析瀑布里**先于 history** 命中，导致改名后的旧 URL
     * 仍返回 200（重复内容），history 里的 301 永远轮不到。
     *
     * 失败不抛：这是记账链路，不能影响业务写入；下次 rebuild 会纠正。
     */
    public function purgeCurrentEntity(
        int $siteId,
        string $prefix,
        string $type,
        int $id,
        string $host = ''
    ): int {
        if ($id <= 0 || $type === '') {
            return 0;
        }

        try {
            $query = CurrentModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('entity_type', $type)
                ->where('entity_id', $id);

            if ($this->hasHost('wise_url_current')) {
                $query->where('host', Normalizer::host($host));
            }

            return (int) $query->delete();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 写入当前索引（同实体只保留一条）
     */
    public function saveCurrent(
        int $siteId,
        string $prefix,
        string $type,
        int $id,
        string $path,
        int $version,
        string $host = ''
    ): bool {
        $prefix = Normalizer::prefix($prefix);
        $path   = Normalizer::path($path);
        $host   = Normalizer::host($host);

        if ($path === '') {
            return false;
        }

        $withHost = $this->hasHost('wise_url_current');

        try {
            $query = CurrentModel::where('site_id', $siteId)
                ->where('prefix', $prefix)
                ->where('entity_type', $type)
                ->where('entity_id', $id);

            if ($withHost) {
                $query->where('host', $host);
            }

            $query->delete();

            $payload = [
                'site_id'        => $siteId,
                'prefix'         => $prefix,
                'entity_type'    => $type,
                'entity_id'      => $id,
                'url_path'       => $path,
                'scheme_version' => $version,
            ];

            if ($withHost) {
                $payload['host'] = $host;
            }

            CurrentModel::create($payload);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 写入历史（已存在则跳过；不覆盖 orphan 标记）
     */
    public function pushHistory(
        int $siteId,
        string $prefix,
        string $type,
        int $id,
        string $path,
        int $version,
        bool $orphan = false,
        string $host = ''
    ): int {
        $prefix = Normalizer::prefix($prefix);
        $path   = Normalizer::path($path);
        $host   = Normalizer::host($host);

        if ($path === '') {
            return 0;
        }

        $withHost = $this->hasHost('wise_url_history');

        try {
            $query = HistoryModel::where('site_id', $siteId)
                ->where('prefix', $prefix)
                ->where('url_path', $path);

            if ($withHost) {
                $query->where('host', $host);
            }

            if ($query->find() !== null) {
                return 0;
            }

            $payload = [
                'site_id'        => $siteId,
                'prefix'         => $prefix,
                'entity_type'    => $type,
                'entity_id'      => $id,
                'url_path'       => $path,
                'orphan'         => $orphan ? 1 : 0,
                'scheme_version' => $version,
                'hit_count'      => 0,
            ];

            if ($withHost) {
                $payload['host'] = $host;
            }

            HistoryModel::create($payload);

            return 1;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 历史命中计数（用于清理决策）
     */
    public function touchHistory(int $id): void
    {
        try {
            HistoryModel::where('id', $id)->update([
                'hit_count'   => Db::raw('hit_count + 1'),
                'last_hit_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
        }
    }

    /**
     * 实体删除后把其历史行标记为墓碑（命中返回 410）
     *
     * 同一实体的历史行可能分散在「精确域名」与空 host 兼容行上，一并置墓碑。
     */
    public function markOrphan(int $siteId, string $prefix, string $type, int $id, string $host = ''): int
    {
        try {
            $query = HistoryModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('entity_type', $type)
                ->where('entity_id', $id);

            if ($this->hasHost('wise_url_history')) {
                $query->whereIn('host', $this->hostCandidates($host));
            }

            return (int) $query->update(['orphan' => 1]);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 实体的手工别名（无则 null）
     */
    public function aliasPath(int $siteId, string $prefix, string $type, int $id, string $host = ''): ?string
    {
        try {
            $query = AliasModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('entity_type', $type)
                ->where('entity_id', $id);

            if ($this->hasHost('wise_url_alias')) {
                $query->whereIn('host', $this->hostCandidates($host))->order('host', 'desc');
            }

            $row = $query->find();

            return $row === null ? null : (string) $row->url_path;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 写入/更新手工别名
     */
    public function saveAlias(int $siteId, string $prefix, string $type, int $id, string $path, string $host = ''): void
    {
        $prefix = Normalizer::prefix($prefix);
        $path   = Normalizer::path($path);
        $host   = Normalizer::host($host);

        if ($path === '') {
            return;
        }

        $withHost = $this->hasHost('wise_url_alias');

        try {
            $query = AliasModel::where('site_id', $siteId)
                ->where('prefix', $prefix)
                ->where('entity_type', $type)
                ->where('entity_id', $id);

            if ($withHost) {
                $query->whereIn('host', $this->hostCandidates($host))->order('host', 'desc');
            }

            $row = $query->find();

            if ($row !== null) {
                $patch = ['url_path' => $path];
                if ($withHost) {
                    $patch['host'] = $host;
                }

                $row->save($patch);

                return;
            }

            $payload = [
                'site_id'     => $siteId,
                'prefix'      => $prefix,
                'entity_type' => $type,
                'entity_id'   => $id,
                'url_path'    => $path,
            ];

            if ($withHost) {
                $payload['host'] = $host;
            }

            AliasModel::create($payload);
        } catch (\Throwable) {
        }
    }

    public function deleteAlias(int $siteId, string $prefix, string $type, int $id, string $host = ''): void
    {
        try {
            $query = AliasModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('entity_type', $type)
                ->where('entity_id', $id);

            if ($this->hasHost('wise_url_alias')) {
                $query->whereIn('host', $this->hostCandidates($host));
            }

            $query->delete();
        } catch (\Throwable) {
        }
    }

    /**
     * 清理历史
     *
     * @param string|null $host null=不限域名（清理全部空间）
     *
     * @return array{dry_run:bool,candidates:int,affected:int}
     */
    public function cleanup(
        int $retainDays,
        int $zeroHitDays,
        bool $keepOrphan,
        bool $apply = false,
        ?string $host = null
    ): array {
        $result = ['dry_run' => !$apply, 'candidates' => 0, 'affected' => 0];

        try {
            $hitCut  = date('Y-m-d H:i:s', time() - max(0, $retainDays) * 86400);
            $zeroCut = date('Y-m-d H:i:s', time() - max(0, $zeroHitDays) * 86400);

            $query = HistoryModel::where(function ($q) use ($hitCut, $zeroCut): void {
                $q->where(function ($q2) use ($zeroCut): void {
                    $q2->where('hit_count', 0)->whereTime('create_time', '<', $zeroCut);
                })->whereOr(function ($q2) use ($hitCut): void {
                    $q2->where('hit_count', '>', 0)->whereTime('last_hit_at', '<', $hitCut);
                });
            });

            if ($keepOrphan) {
                $query->where('orphan', 0);
            }

            if ($host !== null && $this->hasHost('wise_url_history')) {
                $query->where('host', Normalizer::host($host));
            }

            $result['candidates'] = (int) $query->count();

            if ($apply && $result['candidates'] > 0) {
                $result['affected'] = (int) $query->delete();
            }
        } catch (\Throwable) {
        }

        return $result;
    }

    /**
     * @param string       $name  逻辑表名（用于探测 host 列）
     * @param class-string $model
     * @return array<string, mixed>|null
     */
    private function findOne(
        string $name,
        string $model,
        int $siteId,
        string $prefix,
        string $path,
        string $host,
        bool $legacyFallback = true
    ): ?array {
        $path = Normalizer::path($path);
        if ($path === '') {
            return null;
        }

        try {
            $query = $model::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('url_path', $path);

            if ($this->hasHost($name)) {
                $query->whereIn('host', $this->hostCandidates($host, $legacyFallback));

                if ($legacyFallback) {
                    $query->order('host', 'desc');
                }
            }

            $row = $query->find();

            return $row === null ? null : $row->toArray();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 读取时的 host 候选：精确域名优先，空 host 兜底
     *
     * @return array<int, string>
     */
    private function hostCandidates(string $host, bool $legacyFallback = true): array
    {
        $host = Normalizer::host($host);

        if ($host === '' || !$legacyFallback) {
            return [$host];
        }

        return [$host, ''];
    }

    /**
     * host 列是否可用（未添加 host 列时降级为不带 host 查询/写入）
     */
    private function hasHost(string $name): bool
    {
        if (array_key_exists($name, self::$hostColumns)) {
            return self::$hostColumns[$name];
        }

        try {
            $physical                 = (string) Db::name($name)->getTable();
            self::$hostColumns[$name] = Db::query("SHOW COLUMNS FROM `{$physical}` LIKE 'host'") !== [];
        } catch (\Throwable) {
            self::$hostColumns[$name] = false;
        }

        return self::$hostColumns[$name];
    }
}
