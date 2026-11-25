<?php

declare(strict_types=1);

namespace wise\url\storage\repository;

use wise\url\core\Normalizer;
use wise\url\core\Space;
use wise\url\storage\model\PrefixModel;

/**
 * 空间仓库
 *
 * 与 SchemeRepository 的分工：
 *   - 本类只负责空间行（host / prefix / app / canonical / status）的 CRUD
 *   - 方案绑定与切换仍由 SchemeRepository 负责
 */
class SpaceRepository
{
    /**
     * @return Space[]
     */
    public function list(int $siteId = 0, string $app = ''): array
    {
        try {
            $query = PrefixModel::order('site_id', 'asc')->order('host', 'asc')->order('prefix', 'asc');
            if ($siteId > 0) {
                $query->where('site_id', $siteId);
            }
            if ($app !== '') {
                $query->where('app', $app);
            }

            return array_map(
                static fn (array $row): Space => Space::fromRow($row),
                $query->select()->toArray()
            );
        } catch (\Throwable $e) {
            error_log('[wise-url] SpaceRepository::list 失败：' . $e->getMessage());

            return [];
        }
    }

    public function find(int $id): ?Space
    {
        try {
            $row = PrefixModel::find($id);

            return $row === null ? null : Space::fromRow($row->toArray());
        } catch (\Throwable) {
            return null;
        }
    }

    public function findByHostPrefix(string $host, int $siteId, string $prefix): ?Space
    {
        try {
            $row = PrefixModel::where('site_id', $siteId)
                ->where('host', Normalizer::host($host))
                ->where('prefix', Normalizer::prefix($prefix))
                ->find();

            return $row === null ? null : Space::fromRow($row->toArray());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 同 host 下全部空间（用于根目录互斥与同前缀冲突判定）
     *
     * @return Space[]
     */
    public function listByHost(string $host): array
    {
        try {
            $rows = PrefixModel::where('host', Normalizer::host($host))
                ->order('id', 'asc')
                ->select()
                ->toArray();
        } catch (\Throwable) {
            return [];
        }

        return array_map(static fn (array $row): Space => Space::fromRow($row), $rows);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $payload = [
            'site_id'          => (int) ($data['site_id'] ?? 0),
            'host'             => Normalizer::host((string) ($data['host'] ?? '')),
            'app'              => trim((string) ($data['app'] ?? '')),
            'prefix'           => Normalizer::prefix((string) ($data['prefix'] ?? '/')),
            'active_scheme_id' => (int) ($data['active_scheme_id'] ?? 0),
            'prev_scheme_id'   => 0,
            'canonical'        => (int) ($data['canonical'] ?? 0) === 1 ? 1 : 0,
            'status'           => (int) ($data['status'] ?? 1) === 1 ? 1 : 0,
            'updated_at'       => date('Y-m-d H:i:s'),
        ];

        return (int) PrefixModel::create($payload)->id;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        $row = PrefixModel::find($id);
        if ($row === null) {
            return false;
        }

        $patch = ['updated_at' => date('Y-m-d H:i:s')];

        if (array_key_exists('host', $data)) {
            $patch['host'] = Normalizer::host((string) $data['host']);
        }
        if (array_key_exists('prefix', $data)) {
            $patch['prefix'] = Normalizer::prefix((string) $data['prefix']);
        }
        if (array_key_exists('app', $data)) {
            $patch['app'] = trim((string) $data['app']);
        }
        if (array_key_exists('site_id', $data)) {
            $patch['site_id'] = (int) $data['site_id'];
        }
        if (array_key_exists('canonical', $data)) {
            $patch['canonical'] = (int) $data['canonical'] === 1 ? 1 : 0;
        }
        if (array_key_exists('status', $data)) {
            $patch['status'] = (int) $data['status'] === 1 ? 1 : 0;
        }
        if (array_key_exists('active_scheme_id', $data)) {
            $patch['active_scheme_id'] = (int) $data['active_scheme_id'];
        }

        return (bool) $row->save($patch);
    }

    public function delete(int $id): bool
    {
        try {
            return PrefixModel::where('id', $id)->delete() > 0;
        } catch (\Throwable) {
            return false;
        }
    }
}
