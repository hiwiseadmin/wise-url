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
 */
class AliasRepository
{
    public function findAlias(int $siteId, string $prefix, string $path): ?array
    {
        return $this->findOne(AliasModel::class, $siteId, $prefix, $path);
    }

    public function findHistory(int $siteId, string $prefix, string $path): ?array
    {
        return $this->findOne(HistoryModel::class, $siteId, $prefix, $path);
    }

    public function findCurrent(int $siteId, string $prefix, string $path): ?array
    {
        return $this->findOne(CurrentModel::class, $siteId, $prefix, $path);
    }

    /**
     * 实体的当前规范路径
     */
    public function currentPath(int $siteId, string $prefix, string $type, int $id): ?string
    {
        try {
            $row = CurrentModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('entity_type', $type)
                ->where('entity_id', $id)
                ->find();

            return $row === null ? null : (string) $row->url_path;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 清空某 (站点, 前缀) 的当前索引（重建前调用）
     *
     * current 是派生态：重建必须「先清后写」，否则已删除实体 / 已变更路径
     * 留下的旧行会残留，并因解析瀑布里 current 先于 history 而被优先命中
     * （旧 URL 返回错实体、410 墓碑失效）。
     *
     * @return int 被清理的行数
     */
    public function purgeCurrent(int $siteId, string $prefix): int
    {
        try {
            return (int) CurrentModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->delete();
        } catch (\Throwable $e) {
            throw new \RuntimeException('清空当前 URL 索引失败：' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * 写入当前索引（同实体只保留一条）
     */
    public function saveCurrent(int $siteId, string $prefix, string $type, int $id, string $path, int $version): void
    {
        $prefix = Normalizer::prefix($prefix);
        $path   = Normalizer::path($path);

        if ($path === '') {
            return;
        }

        try {
            CurrentModel::where('site_id', $siteId)
                ->where('prefix', $prefix)
                ->where('entity_type', $type)
                ->where('entity_id', $id)
                ->delete();

            CurrentModel::create([
                'site_id'        => $siteId,
                'prefix'         => $prefix,
                'entity_type'    => $type,
                'entity_id'      => $id,
                'url_path'       => $path,
                'scheme_version' => $version,
            ]);
        } catch (\Throwable) {
        }
    }

    /**
     * 写入历史（已存在则跳过；不覆盖 orphan 标记）
     */
    public function pushHistory(int $siteId, string $prefix, string $type, int $id, string $path, int $version, bool $orphan = false): void
    {
        $prefix = Normalizer::prefix($prefix);
        $path   = Normalizer::path($path);

        if ($path === '') {
            return;
        }

        try {
            $exists = HistoryModel::where('site_id', $siteId)
                ->where('prefix', $prefix)
                ->where('url_path', $path)
                ->find();

            if ($exists !== null) {
                return;
            }

            HistoryModel::create([
                'site_id'        => $siteId,
                'prefix'         => $prefix,
                'entity_type'    => $type,
                'entity_id'      => $id,
                'url_path'       => $path,
                'orphan'         => $orphan ? 1 : 0,
                'scheme_version' => $version,
                'hit_count'      => 0,
            ]);
        } catch (\Throwable) {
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
     */
    public function markOrphan(int $siteId, string $prefix, string $type, int $id): void
    {
        try {
            HistoryModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('entity_type', $type)
                ->where('entity_id', $id)
                ->update(['orphan' => 1]);
        } catch (\Throwable) {
        }
    }

    /**
     * 实体的手工别名（无则 null）
     */
    public function aliasPath(int $siteId, string $prefix, string $type, int $id): ?string
    {
        try {
            $row = AliasModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('entity_type', $type)
                ->where('entity_id', $id)
                ->find();

            return $row === null ? null : (string) $row->url_path;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 写入/更新手工别名
     */
    public function saveAlias(int $siteId, string $prefix, string $type, int $id, string $path): void
    {
        $prefix = Normalizer::prefix($prefix);
        $path   = Normalizer::path($path);

        if ($path === '') {
            return;
        }

        try {
            $row = AliasModel::where('site_id', $siteId)
                ->where('prefix', $prefix)
                ->where('entity_type', $type)
                ->where('entity_id', $id)
                ->find();

            if ($row !== null) {
                $row->save(['url_path' => $path]);
                return;
            }

            AliasModel::create([
                'site_id'     => $siteId,
                'prefix'      => $prefix,
                'entity_type' => $type,
                'entity_id'   => $id,
                'url_path'    => $path,
            ]);
        } catch (\Throwable) {
        }
    }

    public function deleteAlias(int $siteId, string $prefix, string $type, int $id): void
    {
        try {
            AliasModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('entity_type', $type)
                ->where('entity_id', $id)
                ->delete();
        } catch (\Throwable) {
        }
    }

    /**
     * 清理历史
     *
     * @return array{dry_run:bool,candidates:int,affected:int}
     */
    public function cleanup(int $retainDays, int $zeroHitDays, bool $keepOrphan, bool $apply = false): array
    {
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

            $result['candidates'] = (int) $query->count();

            if ($apply && $result['candidates'] > 0) {
                $result['affected'] = (int) $query->delete();
            }
        } catch (\Throwable) {
        }

        return $result;
    }

    /**
     * @param class-string $model
     * @return array<string, mixed>|null
     */
    private function findOne(string $model, int $siteId, string $prefix, string $path): ?array
    {
        $path = Normalizer::path($path);
        if ($path === '') {
            return null;
        }

        try {
            $row = $model::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('url_path', $path)
                ->find();

            return $row === null ? null : $row->toArray();
        } catch (\Throwable) {
            return null;
        }
    }
}
