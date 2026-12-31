<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;
use wise\url\exception\UrlException;
use wise\url\Url;

/**
 * 切换方案
 *
 * 走服务端协议：先预演（校验规则 + 生成确认令牌），再执行。
 * `--force` 仅用于 CLI 非协程应急：跳过确认令牌，但仍校验规则、目标方案归属，
 * 并写入审计日志；HTTP / 协程内传入 force 会被忽略。
 */
class SwitchScheme extends AwareCommand
{
    protected function configure(): void
    {
        $this->setName('wise:url:switch')
            ->addArgument('target', Argument::REQUIRED, '方案 ID 或 preset id（如 system.html）')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只预演，不执行')
            ->addOption('force', null, Option::VALUE_NONE, 'CLI 应急：跳过确认令牌（仍校验规则/归属并写审计日志）')
            ->setDescription('切换 URL 方案（预演 → 执行，只改激活指针）');

        $this->addContextOptions();
    }

    protected function execute(Input $input, Output $output): int
    {
        $ctx = $this->contextFrom($input);

        try {
            $schemeId = $this->resolveTarget($ctx, (string) $input->getArgument('target'), $input, $output);
            if ($schemeId <= 0) {
                return $this->fail($input, $output, 'URL_SCHEME_MISSING', '未找到可切换的方案', [
                    'app'    => $ctx->app,
                    'prefix' => $ctx->prefix,
                ], self::EXIT_ARG);
            }

            $report = Url::scheme()->previewSwitch($ctx, $schemeId);

            if (!$report->canSwitch()) {
                return $this->fail(
                    $input,
                    $output,
                    'URL_RULE_INVALID',
                    '规则校验未通过，无法切换',
                    $report->toArray(),
                    self::EXIT_INVALID
                );
            }

            if ((bool) $input->getOption('dry-run')) {
                if ($this->jsonMode($input)) {
                    return $this->ok($input, $output, 'URL_SWITCH_DRY_RUN', '预演完成（未执行）', $report->toArray());
                }

                $this->printReport($output, $report);
                $output->writeln('<comment>[dry-run] 未执行切换</comment>');

                return self::EXIT_OK;
            }

            $result = Url::scheme()->switchScheme(
                $ctx,
                $schemeId,
                $report->confirmToken,
                (bool) $input->getOption('force')
            );

            if ($this->jsonMode($input)) {
                return $this->ok($input, $output, $result->code, '切换完成', [
                    'from_scheme_id' => $result->fromSchemeId,
                    'to_scheme_id'   => $result->toSchemeId,
                    'duration_ms'    => $result->durationMs,
                ]);
            }

            $this->printReport($output, $report);
            $output->writeln(sprintf(
                '<info>已切换 prefix=%s → scheme #%d（耗时 %dms，旧 URL 由 history 兜底 301）</info>',
                $ctx->prefix,
                $result->toSchemeId,
                $result->durationMs
            ));

            return self::EXIT_OK;
        } catch (UrlException $e) {
            return $this->fail($input, $output, $e->errorCode, $e->getMessage(), $e->context);
        }
    }

    private function printReport(Output $output, \wise\url\service\dto\SwitchReport $report): void
    {
        $output->writeln(sprintf(
            '预演：scheme #%d → #%d（受影响实体估算 %d）',
            $report->fromSchemeId,
            $report->targetSchemeId,
            $report->affectedEntities
        ));

        foreach ($report->ruleDiff as $item) {
            $output->writeln(sprintf(
                '  · %s/%s: %s → %s',
                $item['type'],
                $item['variant'],
                $item['from'] === '' ? '(无)' : $item['from'],
                $item['to'] === '' ? '(移除)' : $item['to']
            ));
        }

        foreach ($report->warnings as $warning) {
            $output->writeln('<comment>  警告：' . $warning . '</comment>');
        }
    }
}
