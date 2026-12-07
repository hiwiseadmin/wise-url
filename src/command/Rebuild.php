<?php

declare(strict_types=1);

namespace wise\url\command;

use think\console\Input;
use think\console\Output;
use wise\url\core\Normalizer;
use wise\url\http\SiteScopedEntityProviderInterface;
use wise\url\Url;

/**
 * 重建当前 URL 索引（indexed 模式）
 *
 * current 是派生态，可随时 TRUNCATE 重建；history 不受影响。
 */
class Rebuild extends AwareCommand
{
    protected function configure(): void
    {
        $this->setName('wise:url:rebuild')
            ->setDescription('重建当前 URL 索引（派生数据，不影响历史 301）');

        $this->addContextOptions();
    }

    protected function execute(Input $input, Output $output): int
    {
        $ctx    = $this->contextFrom($input);
        $prefix = $ctx->prefix;

        $scheme = Url::schemes()->activeByPrefix($ctx->siteId, $prefix, $ctx->host);
        if ($scheme === null) {
            return $this->fail($input, $output, 'URL_SCHEME_MISSING', '该前缀没有生效方案，未执行重建', [
                'prefix' => $prefix,
                'host'   => $ctx->host,
            ], self::EXIT_ARG);
        }

        $generator = Url::generator($ctx->siteId, $prefix, null, $ctx->host);
        $stats     = [];

        try {
            $purged = Url::aliases()->purgeCurrent($ctx->siteId, $prefix, $ctx->host);
        } catch (\Throwable $e) {
            return $this->fail($input, $output, 'URL_REBUILD_FAILED', '清空旧索引失败，未执行重建', [
                'prefix' => $prefix,
                'host'   => $ctx->host,
                'error'  => $e->getMessage(),
            ], self::EXIT_ARG);
        }

        foreach (Url::registry()->all() as $type => $provider) {
            $count = 0;

            $ids = $provider instanceof SiteScopedEntityProviderInterface
                ? $provider->idsForSite($ctx->siteId)
                : $provider->ids();

            foreach ($ids as $id) {
                $entity = $provider->find((int) $id);
                if ($entity === null) {
                    continue;
                }

                $path = $generator->path($type, $entity);
                if ($path === '' || str_contains($path, '?')) {
                    continue;
                }

                $rest = Normalizer::stripPrefix($path, $prefix);
                if ($rest === null || $rest === '') {
                    continue;
                }

                Url::aliases()->saveCurrent($ctx->siteId, $prefix, $type, (int) $id, $rest, $scheme->version, $ctx->host);
                $count++;
            }

            $stats[$type] = $count;
        }

        $data = [
            'prefix' => $prefix,
            'purged' => $purged,
            'stats'  => $stats,
            'total'  => array_sum($stats),
        ];

        if ($this->jsonMode($input)) {
            return $this->ok($input, $output, 'URL_REBUILD_DONE', '当前 URL 索引重建完成', $data);
        }

        foreach ($stats as $type => $count) {
            $output->writeln(sprintf('<info>%s: %d</info>', $type, $count));
        }

        $output->writeln(sprintf(
            '<info>当前 URL 索引重建完成，共 %d 条（prefix=%s）</info>',
            $data['total'],
            $prefix
        ));

        return self::EXIT_OK;
    }
}
