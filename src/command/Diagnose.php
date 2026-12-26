<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Input;
use think\console\Output;
use think\facade\Db;
use wise\url\Url;

/**
 * 诊断：当前方案规则 + URL 账本统计
 *
 * 只做静态检查（规则形状、账本规模），不扫描业务实体（那是消费方的事）。
 */
class Diagnose extends AwareCommand
{
    protected function configure(): void
    {
        $this->setName('wise:url:diagnose')
            ->setDescription('诊断当前 URL 方案（规则冲突与账本规模）');

        $this->addContextOptions();
    }

    protected function execute(Input $input, Output $output): int
    {
        $ctx    = $this->contextFrom($input);
        $scheme = Url::scheme()->active($ctx);

        $patterns = [];
        if ($scheme !== null) {
            foreach ($scheme->rules as $type => $variants) {
                foreach ($variants as $variant => $pattern) {
                    $patterns[] = [
                        'type'    => (string) $type,
                        'variant' => (string) $variant,
                        'pattern' => (string) $pattern,
                    ];
                }
            }
        }

        $check = $patterns === []
            ? ['errors' => [], 'warnings' => []]
            : Url::scheme()->validatePatterns($ctx, $patterns, $scheme !== null ? $scheme->suffix : null);

        $data = [
            'app'       => $ctx->app,
            'site_id'   => $ctx->siteId,
            'prefix'    => $ctx->prefix,
            'scheme_id' => $scheme?->id ?? 0,
            'mode'      => $scheme?->mode ?? '',
            'stats'     => [
                'rules'     => count($patterns),
                'history'   => $this->count('wise_url_history', $ctx->siteId, $ctx->prefix, $ctx->host),
                'alias'     => $this->count('wise_url_alias', $ctx->siteId, $ctx->prefix, $ctx->host),
                'current'   => $this->count('wise_url_current', $ctx->siteId, $ctx->prefix, $ctx->host),
                'redirect'  => $this->count('wise_url_redirect', $ctx->siteId, $ctx->prefix, $ctx->host),
            ],
            'errors'   => $check['errors'],
            'warnings' => $check['warnings'],
        ];

        $healthy = $scheme !== null && $check['errors'] === [];

        $exit = $healthy
            ? self::EXIT_OK
            : ($scheme === null ? self::EXIT_ARG : self::EXIT_INVALID);

        if ($this->jsonMode($input)) {
            return $this->emit($output, [
                'ok'      => $healthy,
                'code'    => $scheme === null
                    ? 'URL_SCHEME_MISSING'
                    : ($healthy ? 'URL_DIAGNOSE_OK' : 'URL_DIAGNOSE_ISSUES'),
                'message' => $scheme === null
                    ? '该上下文没有生效方案'
                    : ($healthy ? '未发现问题' : '存在需要处理的问题'),
                'data'    => $data,
            ], $exit);
        }

        if ($scheme === null) {
            $output->writeln('<error>该上下文没有生效方案</error>');
            $output->writeln('<comment>提示：先导入内置方案（如 php think wise:url:switch system.html）或指定 --app/--site/--prefix</comment>');
        } else {
            $output->writeln(sprintf(
                '方案 #%d（mode=%s）规则 %d 条',
                $scheme->id,
                $scheme->mode,
                count($patterns)
            ));
        }

        $output->writeln(sprintf(
            '账本：history=%d alias=%d current=%d redirect=%d',
            $data['stats']['history'],
            $data['stats']['alias'],
            $data['stats']['current'],
            $data['stats']['redirect']
        ));

        foreach ($check['warnings'] as $warning) {
            $output->writeln('<comment>  警告：' . $warning . '</comment>');
        }
        foreach ($check['errors'] as $error) {
            $output->writeln('<error>  错误：' . $error . '</error>');
        }

        if ($healthy) {
            $output->writeln('<info>诊断通过</info>');
        }

        return $exit;
    }

    private function count(string $table, int $siteId, string $prefix, string $host = ''): int
    {
        try {
            return (int) Db::name($table)
                ->where('site_id', $siteId)
                ->where('prefix', $prefix)
                ->where('host', $host)
                ->count();
        } catch (\Throwable) {
            try {
                return (int) Db::name($table)
                    ->where('site_id', $siteId)
                    ->where('prefix', $prefix)
                    ->count();
            } catch (\Throwable) {
                return 0;
            }
        }
    }
}
