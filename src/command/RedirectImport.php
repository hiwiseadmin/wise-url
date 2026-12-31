<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\url\exception\UrlException;
use wise\url\Url;

/**
 * 把运维手工 301（ws_wise_url_redirect）导入为方案规则（kind=redirect）
 *
 * 默认 dry-run 只输出计划；带 `--apply` 才写入当前方案。
 * 导入后的规则随方案版本化/回滚，排序与约束走规则引擎。
 */
class RedirectImport extends AwareCommand
{
    protected function configure(): void
    {
        $this->setName('wise:url:redirect:import')
            ->addOption('scheme', null, Option::VALUE_REQUIRED, '目标方案 ID，留空取当前激活方案', '0')
            ->addOption('apply', null, Option::VALUE_NONE, '真正写入方案（默认 dry-run 只预览）')
            ->setDescription('导入手工 301 为方案 redirect 规则（默认 dry-run，--apply 写入）');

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
                return $this->fail(
                    $input,
                    $output,
                    'URL_SCHEME_MISSING',
                    '该上下文没有生效方案，无法导入',
                    ['app' => $ctx->app, 'prefix' => $ctx->prefix],
                    self::EXIT_ARG
                );
            }

            $apply = (bool) $input->getOption('apply');
            $rows  = Url::redirects()->listByPrefix($ctx->siteId, $ctx->prefix, $ctx->host);

            $candidates = [];
            $imported   = 0;
            $errors     = [];

            foreach ($rows as $row) {
                if ((int) ($row['status'] ?? 1) !== 1) {
                    continue;
                }

                $from   = trim((string) ($row['from_pattern'] ?? ''));
                $to     = trim((string) ($row['to_pattern'] ?? ''));
                if ($from === '' || $to === '') {
                    continue;
                }

                $pattern = str_starts_with($from, '/') ? $from : '/' . ltrim($from, '/');
                $target  = preg_match('#^(?:https?:)?//#i', $to) === 1 || str_starts_with($to, '/')
                    ? $to
                    : '/' . ltrim($to, '/');

                $rule = [
                    'name'        => '导入301: ' . $from,
                    'type'        => 'redirect',
                    'variant'     => 'redirect',
                    'kind'        => 'redirect',
                    'pattern'     => $pattern,
                    'target'      => $target,
                    'status_code' => (int) ($row['status_code'] ?? 301),
                    'priority'    => (int) ($row['priority'] ?? 100),
                    'generate'    => false,
                    'stop'        => true,
                    'owner'       => $ctx->app,
                ];

                $candidates[] = ['id' => (int) ($row['id'] ?? 0), 'rule' => $rule];

                if (!$apply) {
                    continue;
                }

                try {
                    Url::scheme()->addRule($ctx, $scheme->id, $rule);
                    $imported++;
                } catch (UrlException $e) {
                    $errors[] = sprintf('#%d %s：%s', (int) ($row['id'] ?? 0), $from, $e->getMessage());
                }
            }

            $data = [
                'scheme_id'  => $scheme->id,
                'dry_run'    => !$apply,
                'candidates' => $candidates,
                'imported'   => $imported,
                'errors'     => $errors,
            ];

            if ($this->jsonMode($input)) {
                return $this->ok(
                    $input,
                    $output,
                    $apply ? 'URL_REDIRECT_IMPORTED' : 'URL_REDIRECT_IMPORT_PLAN',
                    $apply ? '导入完成' : '导入计划（dry-run）',
                    $data
                );
            }

            $output->writeln(sprintf(
                '方案 #%d %s：待导入 %d 条手工 301%s',
                $scheme->id,
                $scheme->name,
                count($candidates),
                $apply ? '' : '（dry-run，加 --apply 写入）'
            ));

            foreach ($candidates as $candidate) {
                $rule = $candidate['rule'];
                $output->writeln(sprintf(
                    '  #%d %s → %s（%d，priority=%d）',
                    $candidate['id'],
                    $rule['pattern'],
                    $rule['target'],
                    $rule['status_code'],
                    $rule['priority']
                ));
            }

            foreach ($errors as $error) {
                $output->writeln('<error>  跳过：' . $error . '</error>');
            }

            if ($apply) {
                $output->writeln(sprintf('<info>已导入 %d 条</info>', $imported));
            }

            return self::EXIT_OK;
        } catch (UrlException $e) {
            return $this->fail($input, $output, $e->errorCode, $e->getMessage(), $e->context);
        } catch (\Throwable $e) {
            return $this->fail($input, $output, 'URL_REDIRECT_IMPORT_FAILED', $e->getMessage(), [], self::EXIT_ARG);
        }
    }
}
