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
 *
 * 空间维度（host）：写入带精确 host；读取「精确 host 优先、空 host 兜底」
 * （空 host 作为未区分空间的历史数据兼容兜底）。旧库未添加 host 列时自动降级。
 */
class RedirectRepository
{
    private Compiler $compiler;

    /**
     * host 列是否已迁移（null=未探测）
     *
     * 静态缓存：一次探测服务整个请求 / 常驻进程，避免每次 404 都发 SHOW COLUMNS。
     */
    private static ?bool $hostColumn = null;

    public function __construct(?Compiler $compiler = null)
    {
        $this->compiler = $compiler ?? new Compiler();
    }

    /**
     * 命中一条手工 301
     *
     * @return array{target:string,status:int}|null
     */
    public function match(int $siteId, string $prefix, string $path, string $host = ''): ?array
    {
        $path = Normalizer::path($path);
        if ($path === '') {
            return null;
        }

        try {
            $query = RedirectModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix))
                ->where('status', 1)
                ->where(function ($q) use ($path): void {
                    $q->whereIn('from_pattern', [$path, '/' . $path, $path . '/', '/' . $path . '/'])
                        ->whereOr('from_pattern', 'like', '%{%');
                });

            $withHost = $this->hasHost();
            if ($withHost) {
                $query->whereIn('host', $this->hostCandidates($host));
            }

            $order = $query->order('priority', 'desc');
            if ($withHost) {
                $order->order('host', 'desc');
            }
            $rows = $order->order('id', 'asc')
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
                'target' => $target,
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
            $payload = [
                'site_id'      => (int) ($data['site_id'] ?? 0),
                'prefix'       => Normalizer::prefix((string) ($data['prefix'] ?? '/')),
                'from_pattern' => (string) ($data['from_pattern'] ?? ''),
                'to_pattern'   => (string) ($data['to_pattern'] ?? ''),
                'status_code'  => (int) ($data['status_code'] ?? 301),
                'priority'     => (int) ($data['priority'] ?? 100),
                'hits'         => 0,
                'status'       => (int) ($data['status'] ?? 1),
            ];

            if ($this->hasHost()) {
                $payload['host'] = Normalizer::host((string) ($data['host'] ?? ''));
            }

            $row = RedirectModel::create($payload);

            return (int) $row->id;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 按空间列出规则（后台列表）
     *
     * @param string|null $host null=不限域名（列出该前缀下全部规则）
     *
     * @return array<int, array<string, mixed>>
     */
    public function listByPrefix(int $siteId, string $prefix, ?string $host = null): array
    {
        try {
            $query = RedirectModel::where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix));

            if ($host !== null && $this->hasHost()) {
                $query->whereIn('host', $this->hostCandidates($host));
            }

            return $query->order('priority', 'desc')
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

    /**
     * @param string|null $host null=不校验域名（按 id + 站点 + 前缀删除）
     */
    public function delete(int $id, int $siteId, string $prefix, ?string $host = null): bool
    {
        try {
            $query = RedirectModel::where('id', $id)
                ->where('site_id', $siteId)
                ->where('prefix', Normalizer::prefix($prefix));

            if ($host !== null && $this->hasHost()) {
                $query->whereIn('host', $this->hostCandidates($host));
            }

            return $query->delete() > 0;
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

    /**
     * 读取时的 host 候选：精确域名优先，空 host（未区分空间的兼容数据）兜底
     *
     * @return array<int, string>
     */
    private function hostCandidates(string $host): array
    {
        $host = Normalizer::host($host);

        return $host === '' ? [''] : [$host, ''];
    }

    /**
     * host 列是否可用（未添加 host 列时降级为不带 host 查询/写入）
     */
    private function hasHost(): bool
    {
        if (self::$hostColumn !== null) {
            return self::$hostColumn;
        }

        try {
            $physical         = (string) Db::name('wise_url_redirect')->getTable();
            self::$hostColumn = Db::query("SHOW COLUMNS FROM `{$physical}` LIKE 'host'") !== [];
        } catch (\Throwable) {
            self::$hostColumn = false;
        }

        return self::$hostColumn;
    }
}
