<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 回填计划（纯逻辑，便于单测）
 *
 * 输入：迁移前索引快照 + 迁移后（已 rebuild）的当前索引；
 * 输出：逐条动作（301 / 410 / 不变 / 被新实体占用 / 跳过）。
 *
 * 判定顺序：
 *   1. 实体在新索引里、同类型同路径 → unchanged；
 *   2. 旧路径已被**别的实体**占用 → conflict（解析侧 current/规则优先，写 history 也不会生效）；
 *   3. 实体已不在索引里 → gone（写墓碑 410）；
 *   4. 实体还在（可能换了类型/路径）→ redirect，目标是该实体现有的规范路径。
 */
final class BackfillPlan
{
    public const ACTION_REDIRECT  = 'redirect';
    public const ACTION_GONE      = 'gone';
    public const ACTION_UNCHANGED = 'unchanged';
    public const ACTION_CONFLICT  = 'conflict';
    public const ACTION_SKIPPED   = 'skipped';

    /**
     * @param array<int, array<string, mixed>> $snapshot 迁移前索引行
     * @param array<int, array<string, mixed>> $current  迁移后当前索引行
     *
     * @return array{items: array<int, array<string, mixed>>, counts: array<string, int>}
     */
    public static function diff(array $snapshot, array $current): array
    {
        $byEntity  = [];
        $pathIndex = [];

        foreach ($current as $row) {
            $row = self::normalize($row);
            if ($row === null) {
                continue;
            }

            $byEntity[self::entityKey($row)][] = $row;
            $pathIndex[self::spaceKey($row)][$row['url_path']][] = [
                'type' => $row['entity_type'],
                'id'   => $row['entity_id'],
            ];
        }

        $items  = [];
        $counts = [
            self::ACTION_REDIRECT  => 0,
            self::ACTION_GONE      => 0,
            self::ACTION_UNCHANGED => 0,
            self::ACTION_CONFLICT  => 0,
            self::ACTION_SKIPPED   => 0,
        ];

        $seen = [];

        foreach ($snapshot as $row) {
            $row = self::normalize($row);
            if ($row === null || $row['url_path'] === '') {
                $counts[self::ACTION_SKIPPED]++;
                continue;
            }

            $dedup = self::spaceKey($row) . '|' . $row['url_path'];
            if (isset($seen[$dedup])) {
                $counts[self::ACTION_SKIPPED]++;
                continue;
            }
            $seen[$dedup] = true;

            $entity = $byEntity[self::entityKey($row)] ?? [];
            $unchanged = false;
            $sameType  = null;

            foreach ($entity as $candidate) {
                if ($candidate['entity_type'] === $row['entity_type']) {
                    $sameType ??= $candidate;

                    if ($candidate['url_path'] === $row['url_path']) {
                        $unchanged = true;
                    }
                }
            }

            if ($unchanged) {
                $counts[self::ACTION_UNCHANGED]++;
                $items[] = self::item(self::ACTION_UNCHANGED, $row, $row);

                continue;
            }

            $owners = $pathIndex[self::spaceKey($row)][$row['url_path']] ?? [];
            $others = array_values(array_filter(
                $owners,
                static fn (array $owner): bool => $owner['id'] !== $row['entity_id']
            ));

            if ($others !== []) {
                $counts[self::ACTION_CONFLICT]++;
                $items[] = self::item(self::ACTION_CONFLICT, $row, null);

                continue;
            }

            if ($entity === []) {
                $counts[self::ACTION_GONE]++;
                $items[] = self::item(self::ACTION_GONE, $row, null);

                continue;
            }

            $target = $sameType ?? $entity[0];
            $counts[self::ACTION_REDIRECT]++;
            $items[] = self::item(self::ACTION_REDIRECT, $row, $target);
        }

        usort($items, static function (array $a, array $b): int {
            return [$a['site_id'], $a['host'], $a['prefix'], $a['old_path']]
                <=> [$b['site_id'], $b['host'], $b['prefix'], $b['old_path']];
        });

        return ['items' => $items, 'counts' => $counts];
    }

    /**
     * 动作行（供 CLI 输出 / 写入 history）
     *
     * @param array<string, mixed>      $old
     * @param array<string, mixed>|null $target
     *
     * @return array<string, mixed>
     */    private static function item(string $action, array $old, ?array $target): array
    {
        return [
            'action'    => $action,
            'site_id'   => $old['site_id'],
            'prefix'    => $old['prefix'],
            'host'      => $old['host'],
            'old_path'  => $old['url_path'],
            'new_path'  => $target['url_path'] ?? '',
            'type'      => $target['entity_type'] ?? $old['entity_type'],
            'old_type'  => $old['entity_type'],
            'id'        => $old['entity_id'],
            'version'   => (int) ($target['scheme_version'] ?? $old['scheme_version'] ?? 1),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    private static function normalize(array $row): ?array
    {
        $siteId = (int) ($row['site_id'] ?? 0);
        $id     = (int) ($row['entity_id'] ?? $row['id'] ?? 0);
        $type   = trim((string) ($row['entity_type'] ?? $row['type'] ?? ''));
        $path   = Normalizer::path((string) ($row['url_path'] ?? $row['path'] ?? ''));

        if ($siteId < 0 || $id <= 0 || $type === '' || $path === '') {
            return null;
        }

        return [
            'site_id'        => $siteId,
            'prefix'         => Normalizer::prefix((string) ($row['prefix'] ?? '/')),
            'host'           => Normalizer::host((string) ($row['host'] ?? '')),
            'entity_type'    => $type,
            'entity_id'      => $id,
            'url_path'       => $path,
            'scheme_version' => (int) ($row['scheme_version'] ?? 1),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function entityKey(array $row): string
    {
        return self::spaceKey($row) . '|' . $row['entity_id'];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function spaceKey(array $row): string
    {
        return $row['site_id'] . '|' . $row['host'] . '|' . $row['prefix'];
    }
}
