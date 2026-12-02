<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\url\core\UrlContext;
use wise\url\exception\UrlException;
use wise\url\Url;

/**
 * 面向 AI Agent / 脚本的命令基类
 *
 * 约定：
 *   - `--json`：stdout 只输出一个 JSON 对象，其余信息一律走 stderr；
 *   - 退出码：0 成功 / 1 参数或环境错误 / 2 校验失败 / 3 需要人工确认；
 *   - 永不交互提问。
 */
abstract class AwareCommand extends Command
{
    public const EXIT_OK      = 0;
    public const EXIT_ARG     = 1;
    public const EXIT_INVALID = 2;
    public const EXIT_CONFIRM = 3;

    /**
     * 统一上下文参数（所有命令一致）
     */
    protected function addContextOptions(): void
    {
        $this->addOption('app', null, Option::VALUE_REQUIRED, '消费方标识，如 wisecms', '')
            ->addOption('site', null, Option::VALUE_REQUIRED, '站点 ID', '0')
            ->addOption('prefix', null, Option::VALUE_REQUIRED, 'URL 前缀，留空取配置', '')
            ->addOption('host', null, Option::VALUE_REQUIRED, '空间域名，留空=兜底空间/不限域名', '')
            ->addOption('json', null, Option::VALUE_NONE, '以 JSON 输出（供 Agent / 脚本消费）');
    }

    protected function jsonMode(Input $input): bool
    {
        return $input->hasOption('json') && (bool) $input->getOption('json');
    }

    protected function contextFrom(Input $input): UrlContext
    {
        $prefix = (string) $input->getOption('prefix');
        if ($prefix === '') {
            $prefix = (string) (Url::config()['web']['prefix'] ?? '');
        }

        return UrlContext::make(
            (string) $input->getOption('app'),
            (int) $input->getOption('site'),
            $prefix,
            (string) $input->getOption('host')
        );
    }

    /**
     * 成功输出
     *
     * @param array<string, mixed> $data
     */
    protected function ok(Input $input, Output $output, string $code, string $message, array $data = []): int
    {
        if ($this->jsonMode($input)) {
            return $this->emit($output, [
                'ok'      => true,
                'code'    => $code,
                'message' => $message,
                'data'    => $data,
            ], self::EXIT_OK);
        }

        $output->writeln('<info>' . $message . '</info>');

        return self::EXIT_OK;
    }

    /**
     * 失败输出
     *
     * @param array<string, mixed> $data
     */
    protected function fail(
        Input $input,
        Output $output,
        string $code,
        string $message,
        array $data = [],
        int $exit = self::EXIT_INVALID
    ): int {
        if ($this->jsonMode($input)) {
            return $this->emit($output, [
                'ok'      => false,
                'code'    => $code,
                'message' => $message,
                'data'    => $data,
            ], $exit);
        }

        $output->writeln(sprintf('<error>%s: %s</error>', $code, $message));

        return $exit;
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function emit(Output $output, array $payload, int $exit): int
    {
        $output->writeln((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $exit;
    }

    /**
     * 解析 target：数字 = 方案 ID（校验归属）；否则 preset id（必要时导入）
     *
     * @throws UrlException 方案不存在
     */
    protected function resolveTarget(
        UrlContext $ctx,
        string $target,
        Input $input,
        Output $output,
        bool $allowImport = true
    ): int
    {
        $target = trim($target);
        if ($target === '') {
            return 0;
        }

        if (ctype_digit($target)) {
            $scheme = Url::schemes()->findForContext($ctx, (int) $target);

            return $scheme === null ? 0 : $scheme->id;
        }

        if (Url::presets()->get($target) === null) {
            return 0;
        }

        $existing = Url::schemes()->findByPreset($ctx, $target);
        if ($existing !== null) {
            return $existing->id;
        }

        if (!$allowImport) {
            return 0;
        }

        if (!$this->jsonMode($input)) {
            $output->writeln(sprintf('<info>导入内置方案 %s（复制入库，后续可自由编辑）</info>', $target));
        }

        return Url::scheme()->importPreset($ctx, $target);
    }
}
