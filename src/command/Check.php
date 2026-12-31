<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\url\exception\UrlException;
use wise\url\Url;

/**
 * 规则校验 / URL 轨迹测试（保存前 / Agent 生成规则后自检）
 *
 * 三种用法：
 *   --type=content --pattern="/{catdir}/{slug}.html"   单条校验
 *   --file=rules.json                                   批量校验（1.0 {type: rule} 或 2.0 规则数组）
 *   --url=/page/features.html [--query=...]             测试一条 URL 并输出匹配轨迹
 *
 * 常用开关：`--json` 机器可读、`--trace` 输出逐条规则明细/匹配轨迹。
 */
class Check extends AwareCommand
{
    protected function configure(): void
    {
        $this->setName('wise:url:check')
            ->addOption('type', null, Option::VALUE_REQUIRED, '实体类型（单条校验时使用）', 'content')
            ->addOption('pattern', null, Option::VALUE_REQUIRED, '规则模板（单条校验）', '')
            ->addOption('file', null, Option::VALUE_REQUIRED, '批量校验：JSON 文件（{type: rule} 或 2.0 规则数组）', '')
            ->addOption('url', null, Option::VALUE_REQUIRED, '测试 URL：输出解析结果与规则匹配轨迹', '')
            ->addOption('query', null, Option::VALUE_REQUIRED, '测试 URL 时的查询串（不含 ?）', '')
            ->addOption('trace', null, Option::VALUE_NONE, '输出逐条规则明细 / 匹配轨迹')
            ->setDescription('校验 URL 规则（未知 token / 同段歧义 / 往返 / 形状交叠）或测试 URL 匹配轨迹');

        $this->addContextOptions();
    }

    protected function execute(Input $input, Output $output): int
    {
        $ctx = $this->contextFrom($input);

        try {
            $url = trim((string) $input->getOption('url'));
            if ($url !== '') {
                return $this->runUrlTest($input, $output, $ctx, $url);
            }

            $rules = $this->collectRules($input);
            if ($rules === []) {
                return $this->fail($input, $output, 'URL_RULE_INVALID', '未提供规则（--pattern / --file / --url）', [], self::EXIT_ARG);
            }

            $result = Url::scheme()->validateRules($ctx, $rules);
            $ok     = $result['errors'] === [];
            $trace  = (bool) $input->getOption('trace');

            $checked = array_is_list($rules) ? count($rules) : array_keys($rules);

            $data = [
                'valid'    => $ok,
                'errors'   => $result['errors'],
                'warnings' => $result['warnings'],
                'checked'  => $checked,
            ];
            if ($trace) {
                $data['details'] = $result['details'] ?? [];
            }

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

            if ($trace) {
                foreach (($result['details'] ?? []) as $detail) {
                    $output->writeln(sprintf(
                        '  [%s] #%s %s/%s %s',
                        (string) ($detail['level'] ?? ''),
                        (string) ($detail['index'] ?? '-'),
                        (string) ($detail['type'] ?? ''),
                        (string) ($detail['variant'] ?? ''),
                        (string) ($detail['message'] ?? '')
                    ));
                }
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
     * 测试 URL 并输出轨迹
     */
    private function runUrlTest(Input $input, Output $output, \wise\url\core\UrlContext $ctx, string $url): int
    {
        $query = (string) $input->getOption('query');
        $data  = Url::scheme()->testUrl($ctx, $url, $query);

        $payload = [
            'path'   => $data['path'],
            'result' => $data['result'],
            'trace'  => $data['trace'],
        ];

        if ($this->jsonMode($input)) {
            return $this->emit($output, [
                'ok'      => true,
                'code'    => 'URL_TRACE_OK',
                'message' => 'URL 轨迹测试完成',
                'data'    => $payload,
            ], self::EXIT_OK);
        }

        $result = $data['result'];
        $output->writeln(sprintf(
            '<info>%s</info> → status=%d type=%s id=%d page=%d kind=%s%s',
            $data['path'],
            (int) $result['status'],
            (string) ($result['type'] !== '' ? $result['type'] : '-'),
            (int) $result['id'],
            (int) $result['page'],
            (string) $result['kind'],
            $result['redirect'] ? ' redirect=' . $result['redirect'] : ''
        ));

        foreach ($data['trace'] as $entry) {
            $output->writeln(sprintf(
                '  · #%s %s/%s kind=%s priority=%s → %s%s',
                (string) ($entry['rule_id'] ?? 0),
                (string) ($entry['type'] ?? ''),
                (string) ($entry['variant'] ?? ''),
                (string) ($entry['kind'] ?? ''),
                (string) ($entry['priority'] ?? 0),
                (string) ($entry['outcome'] ?? ''),
                isset($entry['target']) ? ' target=' . $entry['target'] : ''
            ));
        }

        return self::EXIT_OK;
    }

    /**
     * @return array<int|string, mixed>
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

            return $data;
        }

        $pattern = trim((string) $input->getOption('pattern'));
        if ($pattern === '') {
            return [];
        }

        return [(string) $input->getOption('type') => $pattern];
    }
}
