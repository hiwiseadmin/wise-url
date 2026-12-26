<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\url\exception\UrlException;
use wise\url\Url;

/**
 * 规则校验（保存前 / Agent 生成规则后自检）
 *
 * 两种输入：
 *   --type=content --pattern="/{catdir}/{slug}.html"
 *   --file=rules.json   # {"content": "...", "category": "..."}
 */
class Check extends AwareCommand
{
    protected function configure(): void
    {
        $this->setName('wise:url:check')
            ->addOption('type', null, Option::VALUE_REQUIRED, '实体类型（单条校验时使用）', 'content')
            ->addOption('pattern', null, Option::VALUE_REQUIRED, '规则模板（单条校验）', '')
            ->addOption('file', null, Option::VALUE_REQUIRED, '批量校验：JSON 文件，内容为 {type: rule}', '')
            ->setDescription('校验 URL 规则（未知 token / 字符类冲突 / 形状冲突 / 前缀重复）');

        $this->addContextOptions();
    }

    protected function execute(Input $input, Output $output): int
    {
        $ctx = $this->contextFrom($input);

        try {
            $rules = $this->collectRules($input);
            if ($rules === []) {
                return $this->fail($input, $output, 'URL_RULE_INVALID', '未提供规则（--pattern 或 --file）', [], self::EXIT_ARG);
            }

            $result = Url::scheme()->validateRules($ctx, $rules);
            $ok     = $result['errors'] === [];

            $data = [
                'valid'    => $ok,
                'errors'   => $result['errors'],
                'warnings' => $result['warnings'],
                'checked'  => array_keys($rules),
            ];

            if ($this->jsonMode($input)) {
                return $this->emit($output, [
                    'ok'      => $ok,
                    'code'    => $ok ? 'URL_RULE_VALID' : 'URL_RULE_INVALID',
                    'message' => $ok ? '规则校验通过' : '规则校验未通过',
                    'data'    => $data,
                ], $ok ? self::EXIT_OK : self::EXIT_INVALID);
            }

            foreach ($result['warnings'] as $warning) {
                $output->writeln('<comment>  警告：' . $warning . '</comment>');
            }
            foreach ($result['errors'] as $error) {
                $output->writeln('<error>  错误：' . $error . '</error>');
            }

            if ($ok) {
                $output->writeln(sprintf('<info>规则校验通过（%d 条）</info>', count($rules)));
            }

            return $ok ? self::EXIT_OK : self::EXIT_INVALID;
        } catch (UrlException $e) {
            return $this->fail($input, $output, $e->errorCode, $e->getMessage(), $e->context);
        } catch (\Throwable $e) {
            return $this->fail($input, $output, 'URL_CHECK_FAILED', $e->getMessage(), [], self::EXIT_ARG);
        }
    }

    /**
     * @return array<string, string>
     */
    private function collectRules(Input $input): array
    {
        $file = trim((string) $input->getOption('file'));
        if ($file !== '') {
            if (!is_file($file)) {
                throw new \RuntimeException('规则文件不存在：' . $file);
            }

            $raw  = (string) file_get_contents($file);
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                throw new \RuntimeException('规则文件 JSON 解析失败：' . $file);
            }

            $rules = [];
            foreach ($data as $type => $rule) {
                if (is_string($rule)) {
                    $rules[(string) $type] = $rule;
                }
            }

            return $rules;
        }

        $pattern = trim((string) $input->getOption('pattern'));
        if ($pattern === '') {
            return [];
        }

        return [(string) $input->getOption('type') => $pattern];
    }
}
