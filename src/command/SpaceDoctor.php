<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use wise\url\core\Normalizer;
use wise\url\core\Space;
use wise\url\core\SpaceValidator;
use wise\url\Url;

/**
 * 空间诊断（只读）
 *
 * 检查：表/列是否就绪、空间冲突、根空间独占、canonical、方案绑定、
 * 白名单配置、301 目标安全、别名前缀孤儿。
 *
 * 退出码：0 健康 / 2 存在 error（warning 不影响退出码）。
 */
class SpaceDoctor extends AwareCommand
{
    protected function configure(): void
    {
        $this->setName('wise:url:space:doctor')
            ->setDescription('诊断 URL 空间（冲突 / 白名单 / canonical / 方案 / 301）')
            ->addOption('site', null, Option::VALUE_OPTIONAL, '仅检查指定站点（0=全部）', '0')
            ->addOption('json', null, Option::VALUE_NONE, 'JSON 输出');
    }

    protected function execute(Input $input, Output $output): int
    {
        $siteId   = (int) $input->getOption('site');
        $errors   = [];
        $warnings = [];

        if (!$this->hasTable('wise_url_prefix')) {
            return $this->emitIssue($input, $output, 'URL_SPACE_TABLE_MISSING', 'wise_url_prefix 不存在，请先执行迁移');
        }

        foreach (['host', 'canonical', 'status'] as $column) {
            if (!$this->hasColumn('wise_url_prefix', $column)) {
                $errors[] = "wise_url_prefix 缺少列 {$column}（请执行 20261106090200 建表迁移）";
            }
        }

        $spaces = Url::spaces()->list($siteId);

        $seen      = [];
        $roots     = [];
        $canonical = [];

        foreach ($spaces as $space) {
            $label = '#' . $space->id . ' ' . $space->label();

            if ($space->siteId < 0) {
                $errors[] = "{$label} site_id 非法（负数）";
            }
            if ($space->app === '') {
                $errors[] = "{$label} app 为空";
            }
            if ($space->prefix !== '/' && preg_match('#^/[a-z0-9][a-z0-9_\-]*(?:/[a-z0-9][a-z0-9_\-]*)*/$#', $space->prefix) !== 1) {
                $errors[] = "{$label} 前缀格式非法：{$space->prefix}";
            }
            if (!SpaceValidator::isValidHost($space->host)) {
                $errors[] = "{$label} 域名格式非法：{$space->host}";
            }

            $key = $space->host . '|' . $space->prefix;
            if (isset($seen[$key])) {
                $errors[] = "{$label} 与空间 #{$seen[$key]} 冲突（host + prefix 重复）";
            } else {
                $seen[$key] = $space->id;
            }

            if ($space->prefix === '/') {
                if (isset($roots[$space->host])) {
                    $errors[] = "域名 {$space->host} 存在多个根空间";
                }
                $roots[$space->host] = true;
            }

            if ($space->canonical && $space->host === '') {
                $errors[] = "{$label} canonical 不能绑定空 host";
            }
            if ($space->canonical) {
                $canonical[$space->siteId . '|' . $space->app][] = $space->id;
            }

            if (!$space->status) {
                $warnings[] = "{$label} 已停用";
            }

            if ($space->schemeId <= 0) {
                $warnings[] = "{$label} 未绑定方案";
            } elseif (Url::schemes()->find($space->schemeId) === null) {
                $errors[] = "{$label} 激活方案 #{$space->schemeId} 不存在";
            }
        }

        foreach ($canonical as $key => $ids) {
            if (count($ids) > 1) {
                [$sid, $app] = array_pad(explode('|', (string) $key, 2), 2, '');
                $warnings[] = "站点 {$sid} 的插件 {$app} 有多个 canonical 空间：" . implode(',', $ids);
            }
        }

        if ((bool) config('wise-url.space.enable', false)) {
            $primary = (string) config('wise-url.space.primary_host', '');
            if ($primary === '') {
                $primary = (string) config('app.app_host', '');
            }
            if (trim($primary) === '') {
                $warnings[] = 'space.enable=true 但 primary_host / app.app_host 均为空：host="" 根空间无法被主域名请求命中';
            }
        }

        $this->checkRedirects($siteId, $errors, $warnings);
        $this->checkAliasPrefixes($siteId, $spaces, $warnings);
        $this->checkLedgerHosts($siteId, $spaces, $warnings);
        $native = $this->nativeReport($spaces, $warnings);

        $data = [
            'site_id'  => $siteId,
            'spaces'   => count($spaces),
            'native'   => $native,
            'errors'   => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
        ];

        $ok = $data['errors'] === [];

        if ($this->jsonMode($input)) {
            return $this->emit($output, [
                'ok'      => $ok,
                'code'    => $ok ? 'URL_SPACE_OK' : 'URL_SPACE_ISSUES',
                'message' => $ok ? '未发现问题' : '存在需要处理的问题',
                'data'    => $data,
            ], $ok ? self::EXIT_OK : self::EXIT_INVALID);
        }

        $output->writeln(sprintf('<info>空间 %d 个（站点 %s）</info>', count($spaces), $siteId > 0 ? $siteId : '全部'));

        foreach ($data['native'] as $row) {
            $output->writeln(sprintf(
                '  [%s] #%d %s  方案类型=%s  handler=%s  fallback=%s',
                $row['native'] ? 'native' : 'legacy',
                (int) $row['id'],
                ($row['host'] === '' ? '主域名' : $row['host']) . $row['prefix'],
                $row['rule_types'] === [] ? '-' : implode(',', $row['rule_types']),
                $row['handler_types'] === [] ? '-' : implode(',', $row['handler_types']),
                $row['fallback'] ? 'yes' : 'no'
            ));
        }

        foreach ($data['errors'] as $item) {
            $output->writeln('  <error>[error]</error> ' . $item);
        }
        foreach ($data['warnings'] as $item) {
            $output->writeln('  <comment>[warn]</comment> ' . $item);
        }

        $output->writeln($ok ? '<info>未发现 error</info>' : '<error>存在需要处理的 error</error>');

        return $ok ? self::EXIT_OK : self::EXIT_INVALID;
    }

    /**
     * @param string[] $errors
     * @param string[] $warnings
     */
    private function checkRedirects(int $siteId, array &$errors, array &$warnings): void
    {
        try {
            $query = Db::name('wise_url_redirect');
            if ($siteId > 0) {
                $query->where('site_id', $siteId);
            }
            $rows = $query->select()->toArray();
        } catch (\Throwable) {
            $warnings[] = 'wise_url_redirect 读取失败（是否已迁移？）';

            return;
        }

        foreach ($rows as $row) {
            $id   = (int) ($row['id'] ?? 0);
            $from = trim((string) ($row['from_pattern'] ?? ''));
            $to   = trim((string) ($row['to_pattern'] ?? ''));

            if ($from === '') {
                $errors[] = "301 #{$id} 来源路径为空";
            }
            if ($to === '') {
                $errors[] = "301 #{$id} 目标为空";
            } else {
                $isExternal = preg_match('#^(?:https?:)?//#i', $to) === 1;
                $isInternal = str_starts_with($to, '/') && !str_starts_with($to, '//');
                if (!$isExternal && !$isInternal) {
                    $errors[] = "301 #{$id} 目标协议非法：{$to}";
                }
            }

            if (!in_array((int) ($row['status_code'] ?? 301), [301, 302, 307, 308, 410], true)) {
                $warnings[] = "301 #{$id} 状态码异常：" . ($row['status_code'] ?? '');
            }
        }
    }

    /**
     * 每个空间是否已 Provider 化（规则引擎可用）
     *
     * 判定与 `SpaceDispatcher` 完全一致：
     *   - 有生效方案 → 「方案覆盖的类型 ∩ 已注册 handler 类型」非空即 native；
     *   - 没有生效方案 → 看本 app 可用 handler（`types($space->app)`，含 app 专属 ∪ 全局；
     *     与 SpaceDispatcher 同口径，不再用只查全局表的 `hasHandlers()`）。
     *
     * 有方案但没有任何 handler 时给出 warning：注册了 fallback 的空间会**整段**
     * 走插件自己的旧解析器（规则 / 别名 / 历史都不生效）；没有 fallback 则命中即 404。
     *
     * @param Space[]  $spaces
     * @param string[] $warnings
     *
     * @return array<int, array<string, mixed>>
     */
    private function nativeReport(array $spaces, array &$warnings): array
    {
        try {
            $dispatcher = Url::dispatcher();
            $handlers   = Url::handlers();
        } catch (\Throwable $e) {
            $warnings[] = 'URL 引擎不可用，跳过 Provider 化诊断：' . $e->getMessage();

            return [];
        }

        $report = [];

        foreach ($spaces as $space) {
            $appTypes     = $handlers->types($space->app);
            $ruleTypes    = $dispatcher->activeRuleTypes($space->siteId, $space->prefix, $space->host);
            $handlerTypes = array_values(array_intersect($appTypes, $ruleTypes));
            $hasFallback  = $handlers->findFallback($space->app) !== null;
            $native       = $ruleTypes === [] ? $appTypes !== [] : $handlerTypes !== [];

            $report[] = [
                'id'            => $space->id,
                'app'           => $space->app,
                'host'          => $space->host,
                'prefix'        => $space->prefix,
                'rule_types'    => $ruleTypes,
                'handler_types' => $handlerTypes,
                'fallback'      => $hasFallback,
                'native'        => $native,
            ];

            if (!$space->status || $ruleTypes === [] || $handlerTypes !== []) {
                continue;
            }

            $label = '#' . $space->id . ' ' . $space->label();
            $types = implode(',', $ruleTypes);

            if ($appTypes === []) {
                $warnings[] = $hasFallback
                    ? "{$label} 所属插件未向 URL 引擎注册任何 handler：该空间将全部走 fallback"
                    : "{$label} 所属插件未注册 handler 且无 fallback：命中规则的路径会 404";

                continue;
            }

            $warnings[] = sprintf(
                '%s 方案类型（%s）与本插件不匹配（本插件支持 %s）：请到「URL 方案」导入并切换到本插件方案%s',
                $label,
                $types,
                implode(',', $appTypes),
                $hasFallback ? '；当前将全部走 fallback' : '；当前命中即 404'
            );
        }

        return $report;
    }

    /**
     * @param Space[] $spaces
     * @param string[] $warnings
     */
    private function checkAliasPrefixes(int $siteId, array $spaces, array &$warnings): void
    {
        try {
            $query = Db::name('wise_url_alias');
            if ($siteId > 0) {
                $query->where('site_id', $siteId);
            }
            $prefixes = $query->distinct(true)->column('prefix');
        } catch (\Throwable) {
            return;
        }

        $known = [];
        foreach ($spaces as $space) {
            $known[$space->prefix] = true;
        }

        foreach ((array) $prefixes as $prefix) {
            $prefix = (string) $prefix;
            if ($prefix !== '' && !isset($known[$prefix])) {
                $warnings[] = "别名引用了不存在的空间前缀：{$prefix}";
            }
        }
    }

    private function hasTable(string $table): bool
    {
        try {
            $physical = $this->physicalTable($table);

            return Db::query("SHOW TABLES LIKE '{$physical}'") !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    private function hasColumn(string $table, string $column): bool
    {
        try {
            $physical = $this->physicalTable($table);

            return Db::query("SHOW COLUMNS FROM `{$physical}` LIKE '{$column}'") !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 账本 host 维度检查
     *
     * 双域名共前缀部署必须靠账本表的 host 列隔离，否则两个空间共享同一份
     * history / alias / 301（跨域名串用）。迁移未执行、或账本里出现空间表中
     * 不存在的域名（删除空间后残留）时在此告警。
     *
     * @param Space[]  $spaces
     * @param string[] $warnings
     */
    private function checkLedgerHosts(int $siteId, array $spaces, array &$warnings): void
    {
        $known = ['' => true];
        foreach ($spaces as $space) {
            $known[$space->host] = true;
        }

        foreach (['wise_url_history', 'wise_url_current', 'wise_url_alias', 'wise_url_redirect'] as $table) {
            if (!$this->hasTable($table)) {
                continue;
            }

            if (!$this->hasColumn($table, 'host')) {
                if ($table === 'wise_url_history') {
                    $warnings[] = 'URL 账本未执行 host 维度建表迁移（20261106090400 等）：'
                        . '同站点同前缀绑多个域名时会共享同一份账本（301 / 别名跨域名串用）';
                }
                continue;
            }

            try {
                $query = Db::name($table);
                if ($siteId > 0) {
                    $query->where('site_id', $siteId);
                }
                $hosts = $query->distinct(true)->column('host');
            } catch (\Throwable) {
                continue;
            }

            foreach ((array) $hosts as $host) {
                $host = Normalizer::host((string) $host);

                if (!isset($known[$host])) {
                    $warnings[] = "{$table} 引用了不存在的空间域名：{$host}（空间已删除或域名已变更）";
                }
            }
        }
    }

    /**
     * 物理表名（含宿主配置的表前缀，如 ws_）
     *
     * `SHOW TABLES / SHOW COLUMNS` 不经过查询构造器，必须显式补前缀，
     * 否则在带前缀的宿主里会永远判定为「表不存在」。
     */
    private function physicalTable(string $table): string
    {
        return (string) Db::name($table)->getTable();
    }

    private function emitIssue(Input $input, Output $output, string $code, string $message): int
    {
        if ($this->jsonMode($input)) {
            return $this->emit($output, [
                'ok'      => false,
                'code'    => $code,
                'message' => $message,
                'data'    => [],
            ], self::EXIT_INVALID);
        }

        $output->writeln('<error>' . $code . ': ' . $message . '</error>');

        return self::EXIT_INVALID;
    }
}
