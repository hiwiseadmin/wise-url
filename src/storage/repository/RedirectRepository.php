<?php

declare(strict_types=1);

namespace wise\url\storage\repository;

use think\facade\Db;
use wise\url\core\Compiler;
use wise\url\core\Normalizer;
use wise\url\storage\model\RedirectModel;

/**
 * 手工 301 仓库
 *
 * 优先级高于规则反解；支持精确路径与模板对模板。
 */
class RedirectRepository
{
    private Compiler $compiler;

    public function __construct(?Compiler $compiler = null)
    {
        $this->compiler = $compiler ?? new Compiler();
    }

    /**
     * 命中一条手工 301
     *
     * @return array{target:string,status:int}|null
     */
    public function match(int $siteId, string $prefix, string $path): ?array
    {
        $path = Normalizer::path($path);
        if ($path === '') {
            return null;
        }

        try {
            $rows = RedirectModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('status', 1)
                ->where(function ($q) use ($path): void {
                    $q->whereIn('from_pattern', [$path, '/' . $path, $path . '/', '/' . $path . '/'])
                        ->whereOr('from_pattern', 'like', '%{%');
                })
                ->order('priority', 'desc')
                ->order('id', 'asc')
                ->select()
                ->toArray();
        } catch (\Throwable) {
            return null;
        }

        foreach ($rows as $row) {
            $from = (string) ($row['from_pattern'] ?? '');
            if ($from === '') {
                continue;
            }

            $tokens = null;

            if (!str_contains($from, '{')) {
                if (Normalizer::path($from) === $path) {
                    $tokens = [];
                }
            } else {
                $tokens = $this->compiler->match($from, $path);
            }

            if ($tokens === null) {
                continue;
            }

            $target = (string) ($row['to_pattern'] ?? '');
            if ($target === '') {
                continue;
            }

            if (str_contains($target, '{')) {
                $target = (string) preg_replace_callback(
                    '/\{([a-z_]+)\}/',
                    static fn (array $m): string => (string) ($tokens[$m[1]] ?? ''),
                    $target
                );
            }

            $this->touch((int) $row['id']);

            return [
                'target' => Normalizer::path($target),
                'status' => (int) ($row['status_code'] ?? 301),
            ];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        try {
            $row = RedirectModel::create([
                'site_id'      => (int) ($data['site_id'] ?? 0),
                'prefix'       => Normalizer::prefix((string) ($data['prefix'] ?? '/')),
                'from_pattern' => (string) ($data['from_pattern'] ?? ''),
                'to_pattern'   => (string) ($data['to_pattern'] ?? ''),
                'status_code'  => (int) ($data['status_code'] ?? 301),
                'priority'     => (int) ($data['priority'] ?? 100),
                'hits'         => 0,
                'status'       => (int) ($data['status'] ?? 1),
            ]);

            return (int) $row->id;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 按空间列出规则（后台列表）
     *
     * @return array<int, array<string, mixed>>
     */
    public function listByPrefix(int $siteId, string $prefix): array
    {
        try {
            return RedirectModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->order('priority', 'desc')
                ->order('id', 'desc')
                ->select()
                ->toArray();
        } catch (\Throwable) {
            return [];
        }
    }

    public function find(int $id): ?array
    {
        try {
            $row = RedirectModel::find($id);

            return $row === null ? null : $row->toArray();
        } catch (\Throwable) {
            return null;
        }
    }

    public function update(int $id, array $data): bool
    {
        try {
            $row = RedirectModel::find($id);
            if ($row === null) {
                return false;
            }

            $patch = [];
            foreach (['from_pattern', 'to_pattern', 'status_code', 'priority', 'status'] as $key) {
                if (array_key_exists($key, $data)) {
                    $patch[$key] = $data[$key];
                }
            }
            if ($patch === []) {
                return false;
            }

            return (bool) $row->save($patch);
        } catch (\Throwable) {
            return false;
        }
    }

    public function delete(int $id, int $siteId, string $prefix): bool
    {
        try {
            return RedirectModel::where('id', $id)
                ->where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->delete() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    private function touch(int $id): void
    {
        try {
            RedirectModel::where('id', $id)->update([
                'hits'        => Db::raw('hits + 1'),
                'last_hit_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
        }
    }
}
