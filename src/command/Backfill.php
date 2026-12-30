<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\url\core\BackfillPlan;
use wise\url\core\Normalizer;
use wise\url\core\Space;
use wise\url\Url;

/**
 * 迁移 / 批量导入后补 history
 *
 * 直接写库（seeder、SQL、导入脚本）不会触发模型事件，旧地址不会自动 301 / 410。
 * 本命令提供两种来源：
 *
 *   1. 快照对比（推荐，无需手工整理映射）
 *       迁移前：wise:url:backfill --snapshot
 *       迁移后：wise:url:rebuild ... && wise:url:backfill --from=<快照> --apply
 *       → 旧路径写 history（301）；实体已消失的写墓碑（410）；被新实体占用的跳过
 *
 *   2. 外部映射（旧系统路径 → 新站路径）
 *       wise:url:backfill --map=map.json [--apply]
 *       → 写手工 301（`wise_url_redirect`），支持外链目标
 *
 * 默认 dry-run，必须显式 `--apply` 才写库。
 */
class Backfill extends AwareCommand
{
    protected function configure(): void
    {
        $this->setName('wise:url:backfill')
            ->addOption('snapshot', null, Option::VALUE_NONE, '导出当前索引快照（迁移前执行）')
            ->addOption('out', null, Option::VALUE_REQUIRED, '快照输出路径（默认 runtime/url-snapshot-<时间>.json）', '')
            ->addOption('from', null, Option::VALUE_REQUIRED, '按快照回填（迁移 + rebuild 之后执行）', '')
            ->addOption('map', null, Option::VALUE_REQUIRED, '按映射回填手工 301：JSON {旧路径: 新路径}', '')
            ->addOption('all-spaces', null, Option::VALUE_NONE, '快照导出该站点全部启用空间（忽略 --prefix）')
            ->addOption('apply', null, Option::VALUE_NONE, '实际写入（默认 dry-run）')
            ->setDescription('迁移/导入后补 history：快照对比写 301/410，或按映射写手工 301');

        $this->addContextOptions();
    }

    protected function execute(Input $input, Output $output): int
    {
        $ctx  = $this->contextFrom($input);
        $from = trim((string) $input->getOption('from'));
        $map  = trim((string) $input->getOption('map'));

        try {
            if ((bool) $input->getOption('snapshot')) {
                return $this->snapshot($ctx, $input, $output);
            }

            if ($from !== '') {
                return $this->fromSnapshot($ctx, $from, $input, $output);
            }

            if ($map !== '') {
                return $this->fromMap($ctx, $map, $input, $output);
            }
        } catch (\Throwable $e) {
            return $this->fail($input, $output, 'URL_BACKFILL_FAILED', $e->getMessage(), [], self::EXIT_INVALID);
        }

        return $this->fail(
            $input,
            $output,
            'URL_BACKFILL_ARG',
            '需要 --snapshot / --from=<文件> / --map=<文件> 之一',
            [],
            self::EXIT_ARG
        );
    }


    private function snapshot(\wise\url\core\UrlContext $ctx, Input $input, Output $output): int
    {
        $spaces = $this->targetSpaces($ctx, (bool) $input->getOption('all-spaces'));

        if ($spaces === []) {
            return $this->fail($input, $output, 'URL_SPACE_MISSING', '没有可导出的启用空间', [
                'app'     => $ctx->app,
                'site_id' => $ctx->siteId,
                'prefix'  => $ctx->prefix,
            ], self::EXIT_ARG);
        }

        $rows = [];
        foreach ($spaces as $space) {
            foreach (Url::aliases()->allCurrent($space->siteId, $space->prefix, $space->host) as $row) {
                $rows[] = $row;
            }
        }

        if ($rows === []) {
            return $this->fail($input, $output, 'URL_BACKFILL_EMPTY', '该空间没有当前索引（先执行 wise:url:rebuild）', [
                'spaces' => array_map(static fn (Space $space): string => $space->label(), $spaces),
            ], self::EXIT_ARG);
        }

        $path    = (string) $input->getOption('out');
        $path    = $path !== '' ? $path : $this->defaultSnapshotPath();
        $payload = [
            'version'    => 1,
            'created_at' => date('c'),
            'app'        => $ctx->app,
            'site_id'    => $ctx->siteId,
            'spaces'     => array_map(static fn (Space $space): array => [
                'site_id' => $space->siteId,
                'host'    => $space->host,
                'prefix'  => $space->prefix,
            ], $spaces),
            'rows'       => $rows,
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        if ($json === false || @file_put_contents($path, $json) === false) {
            return $this->fail($input, $output, 'URL_BACKFILL_WRITE', '快照写入失败', ['path' => $path], self::EXIT_ARG);
        }

        return $this->ok($input, $output, 'URL_BACKFILL_SNAPSHOT', '快照已导出', [
            'path'   => $path,
            'spaces' => count($spaces),
            'rows'   => count($rows),
        ]);
    }


    private function fromSnapshot(\wise\url\core\UrlContext $ctx, string $file, Input $input, Output $output): int
    {
        $payload = $this->readJson($file);
        $rows    = $payload['rows'] ?? null;

        if (!is_array($rows) || $rows === []) {
            return $this->fail($input, $output, 'URL_BACKFILL_FILE', '快照为空或不含 rows', ['path' => $file], self::EXIT_ARG);
        }

        $groups = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $key          = (int) ($row['site_id'] ?? 0) . '|' . (string) ($row['host'] ?? '') . '|' . (string) ($row['prefix'] ?? '/');
            $groups[$key] = [
                'site_id' => (int) ($row['site_id'] ?? 0),
                'host'    => (string) ($row['host'] ?? ''),
                'prefix'  => (string) ($row['prefix'] ?? '/'),
            ];
        }

        $current = [];
        foreach ($groups as $group) {
            foreach (Url::aliases()->allCurrent($group['site_id'], $group['prefix'], $group['host']) as $row) {
                $current[] = $row;
            }
        }

        $plan   = BackfillPlan::diff($rows, $current);
        $apply  = (bool) $input->getOption('apply');
        $result = ['written' => 0, 'failed' => 0];

        if ($apply) {
            $result = $this->applyPlan($plan['items']);
        }

        $data = [
            'snapshot'      => $file,
            'dry_run'       => !$apply,
            'snapshot_rows' => count($rows),
            'current_rows'  => count($current),
            'counts'        => $plan['counts'],
            'written'       => $result['written'],
            'failed'        => $result['failed'],
            'items'         => array_slice($plan['items'], 0, 20),
        ];

        if ($this->jsonMode($input)) {
            return $this->ok($input, $output, 'URL_BACKFILL_DONE', $apply ? '回填完成' : '预演完成（未写入）', $data);
        }

        $this->printCounts($output, $plan['counts']);

        foreach (array_slice($plan['items'], 0, 10) as $item) {
            $output->writeln(sprintf(
                '  · %s %s%s → %s',
                $item['action'],
                $item['host'] === '' ? '主域名' : $item['host'],
                $item['prefix'] . $item['old_path'],
                $item['action'] === BackfillPlan::ACTION_REDIRECT
                    ? $item['prefix'] . $item['new_path']
                    : ($item['action'] === BackfillPlan::ACTION_GONE ? '410' : '-')
            ));
        }

        if ($apply) {
            $output->writeln(sprintf(
                '<info>已写入 %d 条（history / 墓碑）</info>%s',
                $result['written'],
                $result['failed'] > 0
                    ? '<comment>；' . $result['failed'] . ' 条未写入（history 已存在或底层异常）</comment>'
                    : ''
            ));
        } else {
            $output->writeln('<comment>[dry-run] 未写入；确认后加 --apply</comment>');
        }

        return self::EXIT_OK;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     *
     * @return array{written:int,failed:int}
     */
    private function applyPlan(array $items): array
    {
        $written = 0;
        $failed  = 0;

        foreach ($items as $item) {
            $action = (string) ($item['action'] ?? '');

            if (!in_array($action, [BackfillPlan::ACTION_REDIRECT, BackfillPlan::ACTION_GONE], true)) {
                continue;
            }

            $site   = (int) $item['site_id'];
            $prefix = (string) $item['prefix'];
            $host   = (string) $item['host'];
            $old    = (string) $item['old_path'];
            $id     = (int) $item['id'];

            Url::aliases()->deleteHistory($site, $prefix, $old, $host);

            $ok = false;

            if ($action === BackfillPlan::ACTION_REDIRECT) {
                $ok = Url::aliases()->pushHistory(
                    $site,
                    $prefix,
                    (string) $item['type'],
                    $id,
                    $old,
                    (int) $item['version'],
                    false,
                    $host
                ) > 0;
            } else {
                $marked = Url::aliases()->markOrphan($site, $prefix, (string) $item['old_type'], $id, $host);
                $pushed = Url::aliases()->pushHistory(
                    $site,
                    $prefix,
                    (string) $item['old_type'],
                    $id,
                    $old,
                    (int) $item['version'],
                    true,
                    $host
                );

                $ok = $marked > 0 || $pushed > 0;
            }

            if ($ok) {
                $written++;
            } else {
                $failed++;
            }
        }

        return ['written' => $written, 'failed' => $failed];
    }


    private function fromMap(\wise\url\core\UrlContext $ctx, string $file, Input $input, Output $output): int
    {
        $payload = $this->readJson($file);
        $pairs   = $this->normalizeMap($payload);

        if ($pairs === []) {
            return $this->fail($input, $output, 'URL_BACKFILL_FILE', '映射为空或格式不对（支持 {旧:新} 或 [{old,new,status}]）', ['path' => $file], self::EXIT_ARG);
        }

        $apply   = (bool) $input->getOption('apply');
        $created = 0;
        $skipped = 0;
        $items   = [];

        $existing = [];
        foreach (Url::redirects()->listByPrefix($ctx->siteId, $ctx->prefix, $ctx->host) as $row) {
            $existing[(string) ($row['from_pattern'] ?? '')] = true;
        }

        $prefix = Normalizer::prefix($ctx->prefix);

        foreach ($pairs as $pair) {
            $old = $pair['old'];
            $new = $pair['new'];

            if ($prefix !== '/' && str_starts_with($old, $prefix)) {
                $old = '/' . ltrim(substr($old, strlen($prefix)), '/');
            }

            $isExternal = str_starts_with($new, 'http://')
                || str_starts_with($new, 'https://')
                || str_starts_with($new, '//');

            if (!$isExternal && $prefix !== '/' && str_starts_with($new, $prefix)) {
                $new = '/' . ltrim(substr($new, strlen($prefix)), '/');
            }

            $item = [
                'old'    => $old,
                'new'    => $new,
                'status' => $pair['status'],
            ];

            if (isset($existing[$old])) {
                $skipped++;
                $item['result'] = 'exists';
                $items[]        = $item;

                continue;
            }

            if ($apply) {
                $id = Url::redirects()->create([
                    'site_id'     => $ctx->siteId,
                    'prefix'      => $ctx->prefix,
                    'host'        => $ctx->host,
                    'from_pattern'=> $old,
                    'to_pattern'  => $new,
                    'status_code' => $pair['status'],
                    'priority'    => 10,
                ]);

                if ($id <= 0) {
                    $skipped++;
                    $item['result'] = 'failed';
                    $items[]        = $item;

                    continue;
                }
            }

            $created++;
            $item['result'] = $apply ? 'created' : 'planned';
            $items[]        = $item;
        }

        $data = [
            'map'     => $file,
            'dry_run' => !$apply,
            'created' => $created,
            'skipped' => $skipped,
            'items'   => $items,
        ];

        if ($this->jsonMode($input)) {
            return $this->ok($input, $output, 'URL_BACKFILL_DONE', $apply ? '映射回填完成' : '预演完成（未写入）', $data);
        }

        foreach (array_slice($items, 0, 15) as $item) {
            $output->writeln(sprintf('  · %s → %s  [%s]', $item['old'], $item['new'], $item['status'] . ' ' . $item['result']));
        }

        $output->writeln($apply
            ? '<info>已写入 ' . $created . ' 条手工 301（跳过 ' . $skipped . '）</info>'
            : '<comment>[dry-run] 未写入；确认后加 --apply</comment>');

        return self::EXIT_OK;
    }


    /**
     * @return Space[]
     */
    private function targetSpaces(\wise\url\core\UrlContext $ctx, bool $all): array
    {
        if (!$all) {
            return [new Space(0, $ctx->host, $ctx->prefix, $ctx->siteId, $ctx->app)];
        }

        return array_values(array_filter(
            Url::spaces()->list($ctx->siteId, $ctx->app),
            static fn ($space): bool => $space instanceof Space && $space->status
        ));
    }

    private function defaultSnapshotPath(): string
    {
        $root = function_exists('runtime_path')
            ? runtime_path()
            : sys_get_temp_dir() . DIRECTORY_SEPARATOR;

        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'url-snapshot-' . date('YmdHis') . '.json';
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $file): array
    {
        if (!is_file($file)) {
            throw new \RuntimeException('文件不存在：' . $file);
        }

        $raw     = (string) file_get_contents($file);
        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            throw new \RuntimeException('JSON 解析失败：' . $file);
        }

        return $decoded;
    }

    /**
     * 统一映射格式为 [['old'=>..,'new'=>..,'status'=>301], ...]
     *
     * @param array<string, mixed> $payload
     *
     * @return array<int, array{old:string,new:string,status:int}>
     */
    private function normalizeMap(array $payload): array
    {
        $out = [];

        $isList = array_keys($payload) === range(0, count($payload) - 1);

        if (!$isList) {
            foreach ($payload as $old => $new) {
                $status = 301;
                if (is_array($new)) {
                    [$new, $status] = [(string) ($new[0] ?? ''), (int) ($new[1] ?? 301)];
                }

                $pair = $this->pair((string) $old, (string) $new, (int) $status);
                if ($pair !== null) {
                    $out[] = $pair;
                }
            }

            return $out;
        }

        foreach ($payload as $item) {
            if (!is_array($item)) {
                continue;
            }

            $pair = $this->pair(
                (string) ($item['old'] ?? ''),
                (string) ($item['new'] ?? ''),
                (int) ($item['status'] ?? 301)
            );

            if ($pair !== null) {
                $out[] = $pair;
            }
        }

        return $out;
    }

    /**
     * @return array{old:string,new:string,status:int}|null
     */
    private function pair(string $old, string $new, int $status): ?array
    {
        $old = trim($old);
        $new = trim($new);

        if ($old === '' || $new === '') {
            return null;
        }

        $old = '/' . ltrim(Normalizer::path($old), '/');
        $new = str_starts_with($new, 'http://') || str_starts_with($new, 'https://') || str_starts_with($new, '//')
            ? $new
            : '/' . ltrim($new, '/');

        return [
            'old'    => $old,
            'new'    => $new,
            'status' => in_array($status, [301, 302, 307, 308], true) ? $status : 301,
        ];
    }

    /**
     * @param array<string, int> $counts
     */
    private function printCounts(Output $output, array $counts): void
    {
        $output->writeln(sprintf(
            '计划：301 %d · 410 %d · 不变 %d · 路径被占用 %d · 跳过 %d',
            (int) ($counts[BackfillPlan::ACTION_REDIRECT] ?? 0),
            (int) ($counts[BackfillPlan::ACTION_GONE] ?? 0),
            (int) ($counts[BackfillPlan::ACTION_UNCHANGED] ?? 0),
            (int) ($counts[BackfillPlan::ACTION_CONFLICT] ?? 0),
            (int) ($counts[BackfillPlan::ACTION_SKIPPED] ?? 0)
        ));
    }
}
