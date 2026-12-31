<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\url\Url;

/**
 * 清理历史 URL
 *
 * 默认 dry-run；不内建定时，由消费方挂 crontab 或由 Agent 调度。
 * 墓碑行（orphan=1）永不清理，否则 410 会退化为 404。
 */
class Cleanup extends AwareCommand
{
    protected function configure(): void
    {
        $this->setName('wise:url:cleanup')
            ->addOption('apply', null, Option::VALUE_NONE, '实际执行（默认只统计）')
            ->addOption('days', null, Option::VALUE_REQUIRED, '有命中的历史行保留天数', '')
            ->addOption('zero-hits', null, Option::VALUE_REQUIRED, '零命中历史行保留天数', '')
            ->setDescription('清理历史 URL（默认 dry-run）');

        $this->addContextOptions();
    }

    protected function execute(Input $input, Output $output): int
    {
        $config = (array) (Url::config()['history'] ?? []);

        $days     = (string) $input->getOption('days');
        $zeroHits = (string) $input->getOption('zero-hits');

        foreach (['days' => $days, 'zero-hits' => $zeroHits] as $label => $raw) {
            if ($raw !== '' && preg_match('/^\d+$/', $raw) !== 1) {
                return $this->fail(
                    $input,
                    $output,
                    'URL_CLEANUP_ARG',
                    "--{$label} 必须是非负整数（如 180），收到「{$raw}」；拒绝执行以免误删全部历史",
                    [],
                    self::EXIT_ARG
                );
            }
        }

        $retainDays = $days !== '' ? (int) $days : (int) ($config['retain_days'] ?? 180);
        $zeroDays   = $zeroHits !== '' ? (int) $zeroHits : (int) ($config['retain_zero_hits'] ?? 30);
        $keepOrphan = (bool) ($config['keep_orphan'] ?? true);

        $host = $this->contextFrom($input)->host;
        $host = $host !== '' ? $host : null;

        $apply  = (bool) $input->getOption('apply');
        $result = Url::aliases()->cleanup($retainDays, $zeroDays, $keepOrphan, $apply, $host);

        $data = [
            'dry_run'         => $result['dry_run'],
            'candidates'      => $result['candidates'],
            'affected'        => $result['affected'],
            'retain_days'     => $retainDays,
            'retain_zero_hits' => $zeroDays,
            'keep_orphan'     => $keepOrphan,
            'host'            => $host,
        ];

        if ($this->jsonMode($input)) {
            return $this->ok(
                $input,
                $output,
                $apply ? 'URL_CLEANUP_DONE' : 'URL_CLEANUP_DRY_RUN',
                $apply ? '历史清理完成' : '历史清理预演（未执行）',
                $data
            );
        }

        $scope = $host === null ? '全部域名' : $host;

        if ($result['dry_run']) {
            $output->writeln(sprintf(
                '<comment>[dry-run] 将删除 %d 条历史记录（范围：%s；有命中保留 %d 天 / 零命中保留 %d 天 / 墓碑保留 %s）</comment>',
                $result['candidates'],
                $scope,
                $retainDays,
                $zeroDays,
                $keepOrphan ? '是' : '否'
            ));
            $output->writeln('加 --apply 实际执行。');

            return self::EXIT_OK;
        }

        $output->writeln(sprintf('<info>已删除 %d 条历史记录（范围：%s）</info>', $result['affected'], $scope));

        return self::EXIT_OK;
    }
}
