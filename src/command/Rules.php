<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\url\exception\UrlException;
use wise\url\Url;

/**
 * 导出方案规则（Agent 用于理解当前 URL 形态）
 */
class Rules extends AwareCommand
{
    protected function configure(): void
    {
        $this->setName('wise:url:rules')
            ->addOption('scheme', null, Option::VALUE_REQUIRED, '方案 ID，留空取当前激活方案', '0')
            ->setDescription('导出 URL 方案规则（默认当前激活方案）');

        $this->addContextOptions();
    }

    protected function execute(Input $input, Output $output): int
    {
        $ctx = $this->contextFrom($input);

        try {
            $schemeId = (int) $input->getOption('scheme');
            $scheme   = $schemeId > 0
                ? Url::schemes()->findForContext($ctx, $schemeId)
                : Url::scheme()->active($ctx);

            if ($scheme === null) {
                return $this->fail($input, $output, 'URL_SCHEME_MISSING', '该上下文没有生效方案', [
                    'app'    => $ctx->app,
                    'prefix' => $ctx->prefix,
                ], self::EXIT_ARG);
            }

            $ruleList = [];
            foreach ($scheme->ruleList as $rule) {
                $ruleList[] = $rule->toArray();
            }

            $data = [
                'scheme_id' => $scheme->id,
                'name'      => $scheme->name,
                'app'       => $scheme->app,
                'mode'      => $scheme->mode,
                'suffix'    => $scheme->suffix,
                'version'   => $scheme->version,
                'rules'     => $ruleList,
                'rule_map'  => $scheme->rules,
            ];

            if ($this->jsonMode($input)) {
                return $this->ok($input, $output, 'URL_RULES', '规则导出完成', $data);
            }

            $output->writeln(sprintf(
                '方案 #%d %s（app=%s mode=%s suffix=%s v%d）',
                $scheme->id,
                $scheme->name,
                $scheme->app === '' ? '*' : $scheme->app,
                $scheme->mode,
                $scheme->suffix,
                $scheme->version
            ));

            foreach ($scheme->ruleList as $rule) {
                $expr = $rule->pattern !== '' ? $rule->pattern : (string) ($rule->regex ?? '');
                $output->writeln(sprintf(
                    '  %-10s %-8s %-8s p%-4d %s%s',
                    $rule->type,
                    $rule->variant,
                    $rule->kind,
                    $rule->priority,
                    $expr,
                    $rule->isRedirect() && $rule->target !== null ? ' → ' . $rule->target : ''
                ));
            }

            return self::EXIT_OK;
        } catch (UrlException $e) {
            return $this->fail($input, $output, $e->errorCode, $e->getMessage(), $e->context);
        }
    }
}
