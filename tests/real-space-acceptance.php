<?php

/**
 * URL 空间能力 — 真实环境验收脚本
 *
 * 用法（在 src 目录）：
 *   php packages/wiseadmin/wise-url/tests/real-space-acceptance.php
 *
 * 特点：
 *   - 直连宿主真实数据库（config/database.php + .env），不使用内存模拟
 *   - 会真实写入 wise_url_* 表；**运行结束后不清理数据**，供审核
 *   - 幂等：同名空间已存在则复用（host 前缀 space- / *.wild）
 *   - 退出码 0 = 全部通过，1 = 存在失败项
 *
 * 覆盖：
 *   表结构 / 校验 / 空间 CRUD / 空间专属方案 / 解析优先级 / 生成 / 调度 /
 *   历史 301 / 墓碑 410 / canonical 301 目标 / 删除保护
 */

declare(strict_types=1);

use think\facade\Db;
use wise\plugin\PluginContainerKeys;
use wise\url\core\Space;
use wise\url\core\SpaceResolver;
use wise\url\exception\UrlException;
use wise\url\http\HandlerRegistry;
use wise\url\http\SpaceDispatcher;
use wise\url\Url;

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';

$app = new think\App();
$app->initialize();

final class SpaceAcceptance
{
    /** @var array<int, array{name:string,pass:bool,detail:string}> */
    private array $results = [];

    private int $passed = 0;

    private int $failed = 0;

    private int $siteId = 1;

    private string $app = 'wisecms';

    private string $tablePrefix = '';

    public function run(): int
    {
        $this->tablePrefix = (string) Db::connect()->getConfig('prefix');

        echo "== wise-url URL 空间真实环境验收 ==\n";
        echo 'DB=' . Db::connect()->getConfig('database')
            . ' prefix=' . $this->tablePrefix
            . ' site_id=' . $this->siteId
            . ' app=' . $this->app . "\n\n";

        $this->bootPlugin();

        $this->checkSchema();
        $this->checkConfig();

        $spaces = $this->ensureSpaces();

        $this->checkValidator($spaces);
        $this->checkSchemeBinding($spaces);
        $this->checkResolver($spaces);
        $this->checkGenerator($spaces);
        $this->checkDispatch($spaces);
        $this->checkHistory($spaces);
        $this->checkCanonical($spaces);
        $this->checkSchemeSwitch($spaces);
        $this->checkUpdateAndDelete($spaces);

        return $this->report();
    }

    private function bootPlugin(): void
    {
        try {
            $manager = app(PluginContainerKeys::MANAGER);
            $manager->initServiceProvider($this->app);
            $all      = Url::handlers()->all();
            $handlers = array_keys($all['handlers']);
            $entries  = array_keys($all['entries'][$this->app] ?? []);

            $this->check(
                '插件注册表：wisecms 实体处理器 / 入口 / 兜底',
                $handlers !== [] && $entries !== [] && ($all['fallbacks'][$this->app] ?? null) !== null,
                'handlers=' . implode(',', $handlers)
                . ' entries=' . implode(',', $entries)
            );
        } catch (\Throwable $e) {
            $this->check('插件注册表：wisecms 初始化', false, get_class($e) . ': ' . $e->getMessage());
        }
    }

    private function checkSchema(): void
    {
        $table = $this->tablePrefix . 'wise_url_prefix';

        try {
            $columns = array_column(Db::query("SHOW COLUMNS FROM `{$table}`"), 'Field');
            $indexes = array_unique(array_column(Db::query("SHOW INDEX FROM `{$table}`"), 'Key_name'));

            $this->check(
                '表结构：host / canonical / status 三列',
                in_array('host', $columns, true)
                && in_array('canonical', $columns, true)
                && in_array('status', $columns, true),
                implode(',', $columns)
            );

            $this->check(
                '唯一键：已升级为 (host, site_id, prefix)，旧键已移除',
                in_array('uniq_space', $indexes, true) && !in_array('uniq_site_prefix', $indexes, true),
                implode(',', $indexes)
            );
        } catch (\Throwable $e) {
            $this->check('表结构检查', false, $e->getMessage());
        }
    }

    private function checkConfig(): void
    {
        $config = (array) config('wise-url.space', []);

        $this->check(
            '配置：space.enable=true 且 scheme 有效',
            (bool) ($config['enable'] ?? false) && in_array((string) ($config['scheme'] ?? ''), ['http', 'https'], true),
            'enable=' . var_export($config['enable'] ?? null, true)
            . ' scheme=' . ($config['scheme'] ?? '')
            . ' allow_wildcard=' . var_export($config['allow_wildcard'] ?? null, true)
        );
    }

    /**
     * 创建（或复用）测试空间：覆盖精确域、同域多前缀、通配域、非规范域
     *
     * @return array<string, Space>
     */
    private function ensureSpaces(): array
    {
        $definitions = [
            'root'     => ['host' => 'space-a.test', 'prefix' => '/', 'canonical' => true],
            'secondary'=> ['host' => 'space-b.test', 'prefix' => '/', 'canonical' => false],
            'blog'     => ['host' => 'space-a.test', 'prefix' => '/blog/', 'canonical' => false],
            'wild'     => ['host' => '*.wild.test', 'prefix' => '/', 'canonical' => false],
        ];

        $spaces = [];

        foreach ($definitions as $key => $definition) {
            $payload = [
                'site_id'   => $this->siteId,
                'app'       => $this->app,
                'host'      => $definition['host'],
                'prefix'    => $definition['prefix'],
                'canonical' => $definition['canonical'],
                'preset'    => 'system.html',
            ];

            $existing = Url::spaces()->findByHostPrefix($definition['host'], $this->siteId, $definition['prefix']);
            if ($existing !== null) {
                $spaces[$key] = $existing;
                $this->check(
                    "空间复用：{$key} " . $existing->label(),
                    true,
                    'id=' . $existing->id . ' scheme_id=' . $existing->schemeId . ' canonical=' . (int) $existing->canonical
                );
                continue;
            }

            try {
                $space        = Url::space()->create($payload, 'acceptance-script');
                $spaces[$key] = $space;
                $this->check(
                    "空间创建：{$key} " . $space->label(),
                    $space->id > 0 && $space->schemeId > 0,
                    'id=' . $space->id . ' scheme_id=' . $space->schemeId . ' canonical=' . (int) $space->canonical
                );
            } catch (\Throwable $e) {
                $this->check("空间创建：{$key}", false, get_class($e) . ': ' . $e->getMessage());
            }
        }

        if (isset($spaces['root']) && !$spaces['root']->canonical) {
            try {
                Url::space()->update($spaces['root']->id, ['canonical' => true]);
                $spaces['root'] = Url::spaces()->find($spaces['root']->id) ?? $spaces['root'];
            } catch (\Throwable) {
            }
        }

        return $spaces;
    }

    /**
     * @param array<string, Space> $spaces
     */
    private function checkValidator(array $spaces): void
    {
        $this->expectError('校验：非法域名 → URL_HOST_NOT_ALLOWED', UrlException::HOST_NOT_ALLOWED, [
            'site_id' => $this->siteId,
            'app'     => $this->app,
            'host'    => 'bad host!',
            'prefix'  => '/bad-host/',
        ]);

        $this->expectError('校验：未绑定域名时保留前缀 /admin/ → URL_PREFIX_RESERVED', UrlException::PREFIX_RESERVED, [
            'site_id' => $this->siteId,
            'app'     => $this->app,
            'host'    => '',
            'prefix'  => '/admin/',
        ]);

        $boundReserved = Url::space()->check([
            'site_id' => $this->siteId,
            'app'     => $this->app,
            'host'    => 'space-reserved.test',
            'prefix'  => '/admin/',
        ]);
        $this->check(
            '校验：绑定域名时保留前缀 /admin/ 放行并提示',
            ($boundReserved['errors'] ?? []) === []
                && str_contains(implode(' ', (array) ($boundReserved['warnings'] ?? [])), '保留路径'),
            'errors=' . implode(' | ', (array) ($boundReserved['errors'] ?? []))
        );

        $this->expectError('校验：同 (host,prefix) 跨消费方占用 → URL_SPACE_TAKEN', UrlException::SPACE_TAKEN, [
            'site_id' => $this->siteId,
            'app'     => 'other-plugin',
            'host'    => 'space-a.test',
            'prefix'  => '/blog/',
        ]);

        $this->expectError('校验：跨消费方抢根（根空间独占）→ URL_SPACE_CONFLICT', UrlException::SPACE_CONFLICT, [
            'site_id' => $this->siteId,
            'app'     => 'other-plugin',
            'host'    => 'space-a.test',
            'prefix'  => '/',
        ]);

        $nested = Url::space()->check([
            'site_id' => $this->siteId,
            'app'     => 'other-plugin',
            'host'    => 'space-a.test',
            'prefix'  => '/other/',
        ]);

        $this->check(
            '校验：根空间下可挂其它消费方前缀空间',
            ($nested['errors'] ?? []) === [],
            'errors=' . implode(' | ', (array) ($nested['errors'] ?? []))
        );

        $this->expectError('校验：canonical 绑定空 host → URL_CANONICAL_REQUIRED', UrlException::CANONICAL_REQUIRED, [
            'site_id'   => $this->siteId,
            'app'       => $this->app,
            'host'      => '',
            'prefix'    => '/canonical-test/',
            'canonical' => true,
        ]);

        $result = Url::space()->check([
            'site_id' => $this->siteId,
            'app'     => $this->app,
            'host'    => 'space-ok.test',
            'prefix'  => '/blog/',
        ]);

        $this->check(
            '校验：合法配置预检无 error',
            ($result['errors'] ?? []) === [],
            'warnings=' . implode(' | ', (array) ($result['warnings'] ?? []))
        );

        $this->check(
            '校验：通配域名在 allow_wildcard=true 下合法',
            isset($spaces['wild']) && (Url::space()->check([
                'site_id' => $this->siteId,
                'app'     => $this->app,
                'host'    => '*.another-wild.test',
                'prefix'  => '/',
            ])['errors'] ?? []) === [],
            'wild space=' . ($spaces['wild']->label() ?? 'missing')
        );
    }

    /**
     * 每个空间必须有自己的方案（导入 preset 并写规则）
     *
     * @param array<string, Space> $spaces
     */
    private function checkSchemeBinding(array $spaces): void
    {
        foreach ($spaces as $key => $space) {
            $scheme = Url::schemes()->find($space->schemeId);
            $rules  = $scheme === null ? [] : $scheme->rules;
            $count  = 0;
            foreach ($rules as $variants) {
                $count += count((array) $variants);
            }

            $this->check(
                "方案绑定：{$key} 空间有独立方案且规则非空",
                $scheme !== null && $count >= 4,
                'scheme_id=' . $space->schemeId . ' name=' . ($scheme->name ?? '-') . ' rules=' . $count
            );
        }
    }

    /**
     * @param array<string, Space> $spaces
     */
    private function checkResolver(array $spaces): void
    {
        $list = Url::spaces()->list($this->siteId);

        $cases = [
            ['space-a.test', '/category/news/', 'root', '精确 host + 根前缀'],
            ['SPACE-A.TEST', '/category/news/', 'root', 'host 大小写归一'],
            ['space-b.test', '/category/news/', 'secondary', '第二个精确 host'],
            ['space-a.test', '/blog/category/news/', 'blog', '同 host 最长前缀优先'],
            ['space-a.test', '/blog/', 'blog', '前缀完全相等'],
            ['x.wild.test', '/', 'wild', '通配 host 命中'],
            ['unknown.test', '/category/news/', '', '未知域名不匹配任何空间'],
        ];

        foreach ($cases as [$host, $path, $expectKey, $label]) {
            $space    = SpaceResolver::resolve($host, $path, $list);
            $expected = $expectKey === '' ? null : ($spaces[$expectKey] ?? null);

            $pass = $expectKey === ''
                ? $space === null
                : ($space !== null && $expected !== null && $space->id === $expected->id);

            $this->check(
                "解析：{$label}",
                $pass,
                $host . $path . ' → ' . ($space === null ? 'null' : '#' . $space->id . ' ' . $space->label())
            );
        }

        $blog = $spaces['blog'] ?? null;
        if ($blog !== null) {
            try {
                Url::space()->update($blog->id, ['status' => false]);
                $disabled = SpaceResolver::resolve('space-a.test', '/blog/category/news/', Url::spaces()->list($this->siteId));
                $this->check(
                    '解析：停用空间不参与命中（回落到根空间）',
                    $disabled !== null && $disabled->id !== $blog->id,
                    $disabled === null ? 'null' : '#' . $disabled->id . ' ' . $disabled->label()
                );
            } finally {
                Url::space()->update($blog->id, ['status' => true]);
            }
        }
    }

    /**
     * @param array<string, Space> $spaces
     */
    private function checkGenerator(array $spaces): void
    {
        $category = Db::name('wisecms_category')->where('id', 1)->find();
        if (!is_array($category)) {
            $this->check('生成：读取测试栏目', false, 'wisecms_category#1 不存在');
            return;
        }

        $root = $spaces['root'] ?? null;
        $blog = $spaces['blog'] ?? null;

        if ($root === null || $blog === null) {
            $this->check('生成：空间未就绪', false, 'root/blog 缺失');
            return;
        }

        $ctxRoot = Url::space()->context($root);
        $ctxBlog = Url::space()->context($blog);

        $pathRoot = Url::pathFor($ctxRoot, 'category', $category);
        $pathBlog = Url::pathFor($ctxBlog, 'category', $category);
        $urlRoot  = Url::toFor($ctxRoot, 'category', $category);
        $paged    = Url::paginationPath($ctxRoot, 'category', $category, '2');

        $this->check('生成：根空间相对路径', $pathRoot === 'category/news', $pathRoot);
        $this->check('生成：/blog/ 空间自动带前缀', $pathBlog === 'blog/category/news', $pathBlog);
        $this->check(
            '生成：绝对地址使用空间 host + 配置协议',
            $urlRoot === 'http://space-a.test/category/news',
            $urlRoot
        );
        $this->check(
            '生成：分页模板（archive 规则）',
            $paged === 'category/news/list_2.html',
            is_string($paged) ? $paged : 'null'
        );

        $this->check(
            '上下文：app / site / prefix / host / base 与空间一致',
            $ctxRoot->app === $this->app
            && $ctxRoot->siteId === $this->siteId
            && $ctxRoot->prefix === '/'
            && $ctxRoot->host === 'space-a.test'
            && $ctxRoot->base === 'http://space-a.test',
            'app=' . $ctxRoot->app . ' site=' . $ctxRoot->siteId
            . ' prefix=' . $ctxRoot->prefix . ' host=' . $ctxRoot->host . ' base=' . $ctxRoot->base
        );
    }

    /**
     * @param array<string, Space> $spaces
     */
    private function checkDispatch(array $spaces): void
    {
        $root = $spaces['root'] ?? null;
        if ($root === null) {
            $this->check('调度：根空间未就绪', false, 'root 缺失');
            return;
        }

        $dispatcher = new SpaceDispatcher(Url::dispatcher(), Url::handlers());

        $entry = $dispatcher->dispatch($root, 'feed', $this->siteId);
        $this->check(
            '调度：固定入口 feed 优先于规则',
            $entry->isFound() && $entry->type === 'entry' && str_contains((string) $entry->handler, 'Feed@index'),
            'handler=' . (is_string($entry->handler) ? $entry->handler : gettype($entry->handler))
        );

        $home = $dispatcher->dispatch($root, '', $this->siteId);
        $this->check(
            '调度：空路径命中首页入口',
            $home->isFound() && $home->type === 'entry' && str_contains((string) $home->handler, 'Index@index'),
            'handler=' . (is_string($home->handler) ? $home->handler : gettype($home->handler))
        );

        $category = $dispatcher->dispatch($root, 'category/news/', $this->siteId);
        $this->check(
            '调度：规则反解 category → 实体处理器',
            $category->isFound() && $category->type === 'category' && $category->id === 1,
            'type=' . $category->type . ' id=' . $category->id
            . ' handler=' . (is_string($category->handler) ? $category->handler : gettype($category->handler))
        );

        Url::aliases()->saveAlias($this->siteId, '/', 'content', 1, '/article/news/test-content.html');
        $content = $dispatcher->dispatch($root, 'article/news/test-content.html', $this->siteId);
        $this->check(
            '调度：手工别名 → content 实体处理器',
            $content->isFound() && $content->type === 'content' && $content->id === 1,
            'type=' . $content->type . ' id=' . $content->id
            . ' handler=' . (is_string($content->handler) ? $content->handler : gettype($content->handler))
        );

        $fallback = $dispatcher->dispatch($root, 'no-such-page-xyz', $this->siteId);
        $this->check(
            '调度：规则未命中 → 插件 fallback',
            $fallback->isFound() && str_contains((string) $fallback->handler, 'Url@dispatch'),
            'handler=' . (is_string($fallback->handler) ? $fallback->handler : gettype($fallback->handler))
        );

        $blog = $spaces['blog'] ?? null;
        if ($blog !== null) {
            $blogAction = $dispatcher->dispatch($blog, 'category/news/', $this->siteId);
            $this->check(
                '调度：非根空间走插件 fallback（过渡期灰度口径）',
                $blogAction->isFound() && str_contains((string) $blogAction->handler, 'Url@dispatch'),
                'handler=' . (is_string($blogAction->handler) ? $blogAction->handler : gettype($blogAction->handler))
            );
        }

        $bare = new SpaceDispatcher(Url::dispatcher(), new HandlerRegistry());
        $this->check(
            '调度：无处理器且无兜底 → 404',
            $bare->dispatch($root, 'nothing-here', $this->siteId)->isNotFound(),
            'status=' . $bare->dispatch($root, 'nothing-here', $this->siteId)->status
        );
    }

    /**
     * @param array<string, Space> $spaces
     */
    private function checkHistory(array $spaces): void
    {
        $root = $spaces['root'] ?? null;
        if ($root === null) {
            return;
        }

        $dispatcher = new SpaceDispatcher(Url::dispatcher(), Url::handlers());

        Url::aliases()->pushHistory($this->siteId, '/', 'category', 1, '/category/old-news/', 1);
        $old = $dispatcher->dispatch($root, 'category/old-news/', $this->siteId);
        $this->check(
            '历史 URL：命中 → 301 到当前规范地址（站内绝对路径）',
            $old->isRedirect() && $old->status === 301 && $old->redirect === '/category/news',
            'status=' . $old->status . ' redirect=' . ($old->redirect ?? 'null')
        );

        Url::aliases()->pushHistory($this->siteId, '/', 'category', 999999, '/category/gone-news/', 1, true);
        $gone = $dispatcher->dispatch($root, 'category/gone-news/', $this->siteId);
        $this->check(
            '墓碑历史：orphan=1 → 410',
            $gone->isGone(),
            'status=' . $gone->status
        );
    }

    /**
     * @param array<string, Space> $spaces
     */
    private function checkCanonical(array $spaces): void
    {
        $root     = $spaces['root'] ?? null;
        $secondary= $spaces['secondary'] ?? null;

        if ($root === null || $secondary === null) {
            return;
        }

        $dispatcher = new SpaceDispatcher(Url::dispatcher(), Url::handlers());
        $all        = Url::spaces()->list($this->siteId);

        $target = $dispatcher->canonicalTarget($secondary, 'space-b.test', '/category/news/', $all, 'http');
        $this->check(
            'canonical：非规范域 → 301 到规范域（保留原路径形态）',
            $target === 'http://space-a.test/category/news/',
            'target=' . ($target ?? 'null')
        );

        $self = $dispatcher->canonicalTarget($root, 'space-a.test', '/category/news/', $all, 'http');
        $this->check('canonical：规范域自身不跳转', $self === null, 'target=' . ($self ?? 'null'));

        $blog = $spaces['blog'] ?? null;
        if ($blog !== null) {
            try {
                Url::space()->update($blog->id, ['canonical' => true]);
                $all = Url::spaces()->list($this->siteId);
                $prefixTarget = $dispatcher->canonicalTarget($secondary, 'space-b.test', '/blog/category/news/', $all, 'http');
                $this->check(
                    'canonical：优先选择前缀匹配的规范空间',
                    $prefixTarget === 'http://space-a.test/blog/category/news/',
                    'target=' . ($prefixTarget ?? 'null')
                );
            } finally {
                Url::space()->update($blog->id, ['canonical' => false]);
            }
        }
    }

    /**
     * 空间独立方案：预演 → 切换 → 生成形态变化 → 回滚
     *
     * @param array<string, Space> $spaces
     */
    private function checkSchemeSwitch(array $spaces): void
    {
        $root = $spaces['root'] ?? null;
        if ($root === null) {
            return;
        }

        $content = Db::name('wisecms_content')->where('id', 1)->find();
        if (!is_array($content)) {
            $this->check('方案切换：测试内容存在', false, 'wisecms_content#1 不存在');
            return;
        }

        $ctx    = Url::space()->context($root);
        $target = Url::schemes()->findByPreset($ctx, 'system.archive');
        $targetId = $target?->id ?? 0;

        if ($targetId <= 0) {
            try {
                $targetId = Url::scheme()->importPreset($ctx, 'system.archive');
            } catch (\Throwable $e) {
                $this->check('方案切换：导入归档式方案', false, $e->getMessage());
                return;
            }
        }

        $before = Url::pathFor($ctx, 'content', $content);

        try {
            Url::scheme()->switchScheme($ctx, $targetId, '');
            $this->check('方案切换：缺少确认令牌被拒绝', false, '未抛出异常');
        } catch (UrlException $e) {
            $this->check(
                '方案切换：缺少确认令牌被拒绝',
                $e->errorCode === 'URL_CONFIRM_REQUIRED',
                $e->errorCode . ': ' . $e->getMessage()
            );
        } catch (\Throwable $e) {
            $this->check('方案切换：缺少确认令牌被拒绝', false, get_class($e) . ': ' . $e->getMessage());
        }

        $report = Url::scheme()->previewSwitch($ctx, $targetId);
        $this->check(
            '方案切换：预演返回差异与确认令牌',
            $report->canSwitch() && $report->confirmToken !== '',
            'from=' . $report->fromSchemeId . ' to=' . $report->targetSchemeId
            . ' diff=' . count($report->ruleDiff) . ' token=' . ($report->confirmToken !== '' ? 'issued' : 'missing')
        );

        if (!$report->canSwitch()) {
            return;
        }

        try {
            $result = Url::scheme()->switchScheme($ctx, $targetId, $report->confirmToken);
            $after  = Url::pathFor($ctx, 'content', $content);

            $this->check(
                '方案切换：执行成功且生成形态随之改变',
                $result->ok && $after === 'archive/2026/11/1.html',
                'code=' . $result->code . ' from=' . $before . ' to=' . $after
            );

            $rollback = Url::scheme()->rollback($ctx);
            $restored = Url::pathFor($ctx, 'content', $content);

            $this->check(
                '方案切换：回滚恢复原方案与生成形态',
                $rollback->ok && $restored === $before,
                'code=' . $rollback->code . ' from=' . $after . ' to=' . $restored
            );
        } catch (\Throwable $e) {
            $this->check('方案切换：执行/回滚', false, get_class($e) . ': ' . $e->getMessage());

            try {
                Url::scheme()->rollback($ctx);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * @param array<string, Space> $spaces
     */
    private function checkUpdateAndDelete(array $spaces): void
    {
        $blog = $spaces['blog'] ?? null;
        if ($blog !== null) {
            try {
                $result = Url::space()->updateWithWarnings($blog->id, ['canonical' => false]);
                $this->check(
                    '更新：同一 host 多前缀空间可独立更新',
                    $result['space']->id === $blog->id,
                    'canonical=' . (int) $result['space']->canonical
                );
            } catch (\Throwable $e) {
                $this->check('更新：同一 host 多前缀空间可独立更新', false, $e->getMessage());
            }
        }

        $root = $spaces['root'] ?? null;
        if ($root !== null) {
            try {
                Url::space()->delete($root->id);
                $this->check('删除保护：已绑定方案未 force → 拒绝', false, '未抛出异常');
            } catch (UrlException $e) {
                $this->check(
                    '删除保护：已绑定方案未 force → URL_SPACE_CONFLICT',
                    $e->errorCode === UrlException::SPACE_CONFLICT && Url::spaces()->find($root->id) !== null,
                    $e->errorCode . ': ' . $e->getMessage()
                );
            }
        }

        $temp = Url::spaces()->findByHostPrefix('space-temp.test', $this->siteId, '/');
        try {
            if ($temp === null) {
                $temp = Url::space()->create([
                    'site_id' => $this->siteId,
                    'app'     => $this->app,
                    'host'    => 'space-temp.test',
                    'prefix'  => '/',
                    'preset'  => 'system.html',
                ], 'acceptance-script');
            }
            Url::space()->delete($temp->id, true);
            $this->check(
                '删除：force=true 可删除空间',
                Url::spaces()->find($temp->id) === null,
                'deleted id=' . $temp->id
            );
        } catch (\Throwable $e) {
            $this->check('删除：force=true 可删除空间', false, get_class($e) . ': ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function expectError(string $name, string $expectedCode, array $payload): void
    {
        try {
            Url::space()->create($payload, 'acceptance-script');
            $this->check($name, false, '未抛出异常');
        } catch (UrlException $e) {
            $this->check($name, $e->errorCode === $expectedCode, $e->errorCode . ': ' . $e->getMessage());
        } catch (\Throwable $e) {
            $this->check($name, false, get_class($e) . ': ' . $e->getMessage());
        }
    }

    private function check(string $name, bool $pass, string $detail = ''): void
    {
        $this->results[] = ['name' => $name, 'pass' => $pass, 'detail' => $detail];

        if ($pass) {
            $this->passed++;
            echo "[PASS] {$name}\n";
        } else {
            $this->failed++;
            echo "[FAIL] {$name}\n";
        }

        if ($detail !== '') {
            echo "       {$detail}\n";
        }
    }

    private function report(): int
    {
        echo "\n== 汇总 ==\n";
        echo "通过 {$this->passed} / 失败 {$this->failed}\n";

        $spaces = Url::spaces()->list($this->siteId);
        echo '当前站点空间数：' . count($spaces) . "\n";
        foreach ($spaces as $space) {
            echo '  #' . $space->id . ' ' . $space->label()
                . ' app=' . $space->app
                . ' scheme=' . $space->schemeId
                . ' canonical=' . (int) $space->canonical
                . ' status=' . (int) $space->status . "\n";
        }

        echo "\n测试数据已保留（未清理），可在后台「URL 空间」页或 wise_url_prefix 表审核。\n";

        return $this->failed === 0 ? 0 : 1;
    }
}

exit((new SpaceAcceptance())->run());
