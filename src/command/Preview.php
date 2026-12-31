<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Input;
use think\console\input\Argument;
use think\console\Output;
use wise\url\exception\UrlException;
use wise\url\Url;

/**
 * 切换预演
 *
 * Agent 调用链：diagnose → check → preview（拿 token）→ switch --token
 */
class Preview extends AwareCommand
{
    protected function configure(): void
    {
        $this->setName('wise:url:preview')
            ->addArgument('target', Argument::REQUIRED, '方案 ID 或 preset id')
            ->setDescription('预演方案切换（返回影响面与确认令牌）');

        $this->addContextOptions();
    }

    protected function execute(Input $input, Output $output): int
    {
        $ctx = $this->contextFrom($input);

        try {
            $schemeId = $this->resolveTarget($ctx, (string) $input->getArgument('target'), $input, $output, false);
            if ($schemeId <= 0) {
                return $this->fail(
                    $input,
                    $output,
                    'URL_SCHEME_MISSING',
                    '未找到可切换的方案（预演不写库，内置方案需先通过 wise:url:switch 导入）',
                    ['app' => $ctx->app, 'prefix' => $ctx->prefix],
                    self::EXIT_ARG
                );
            }

            $report = Url::scheme()->previewSwitch($ctx, $schemeId);

            $data = $report->toArray();

            if ($this->jsonMode($input)) {
                return $this->emit($output, [
                    'ok'      => $report->canSwitch(),
                    'code'    => $report->canSwitch() ? 'URL_PREVIEW_READY' : 'URL_RULE_INVALID',
                    'message' => $report->canSwitch() ? '预演完成，可执行切换' : '规则校验未通过，无法切换',
                    'data'    => $data,
                ], $report->canSwitch() ? self::EXIT_OK : self::EXIT_INVALID);
            }

            $output->writeln(sprintf(
                '预演：%s  scheme #%d → #%d',
                $ctx->prefix,
                $report->fromSchemeId,
                $report->targetSchemeId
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

            $output->writeln(sprintf('  · 受影响实体（估算）：%d', $report->affectedEntities));

            foreach ($report->warnings as $warning) {
                $output->writeln('<comment>  警告：' . $warning . '</comment>');
            }

            foreach ($report->errors as $error) {
                $output->writeln('<error>  错误：' . $error . '</error>');
            }

            if ($report->canSwitch()) {
                $output->writeln(sprintf(
                    '<info>确认令牌：%s（%d 秒内有效）</info>',
                    $report->confirmToken,
                    max(0, $report->expiresAt - time())
                ));

                return self::EXIT_OK;
            }

            return self::EXIT_INVALID;
        } catch (UrlException $e) {
            return $this->fail($input, $output, $e->errorCode, $e->getMessage(), $e->context);
        }
    }
}
