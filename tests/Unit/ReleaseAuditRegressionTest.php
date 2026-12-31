<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\BackfillPlan;
use wise\url\core\Preset;
use wise\url\core\Scheme;
use wise\url\core\UrlContext;
use wise\url\exception\UrlException;
use wise\url\http\Dispatcher;
use wise\url\http\EntityRegistry;
use wise\url\http\Generator;
use wise\url\http\HandlerRegistry;
use wise\url\http\ResolvedUrl;
use wise\url\service\SchemeService;
use wise\url\storage\repository\AliasRepository;
use wise\url\storage\repository\RedirectRepository;
use wise\url\storage\repository\SchemeRepository;

/**
 * 模式与总开关 / 回填冲突顺序等
 */
final class ReleaseAuditRegressionTest extends TestCase
{
    public function testGlobalEntryFallsBackToAppSpace(): void
    {
        $registry = new HandlerRegistry();
        $registry->entry('search', 'Global@search');
        $registry->entry('', 'Global@home');
        $registry->entry('search', 'Cms@search', 'wisecms');

        self::assertSame('Cms@search', $registry->findEntry('search', 'wisecms'));
        self::assertSame('Global@search', $registry->findEntry('search', 'wisedocs'));
        self::assertSame('Global@home', $registry->findEntry('', 'wisedocs'));
        self::assertNull($registry->findEntry('missing', 'wisedocs'));
    }

    public function testGeneratorDisabledFallsBackToQueryStringWithoutSchemeLookup(): void
    {
        $repository = $this->createMock(SchemeRepository::class);
        $repository->expects(self::never())->method('activeByPrefix');

        $generator = new Generator(
            $repository,
            new EntityRegistry(),
            ['content' => 'cms/content/detail'],
            1,
            '/cms/',
            '',
            '',
            '',
            false
        );

        self::assertSame('cms/content/detail?slug=hello', $generator->path('content', ['id' => 1, 'slug' => 'hello']));
        self::assertSame('cms/content/detail?slug=hello&page=2', $generator->path('content', ['id' => 1, 'slug' => 'hello'], 2));
        self::assertNull($generator->paginationPath('content', ['id' => 1, 'slug' => 'hello']));
    }

    public function testDispatcherDisabledRefusesResolution(): void
    {
        $schemes = $this->createMock(SchemeRepository::class);
        $schemes->expects(self::never())->method('allPrefixes');
        $schemes->expects(self::never())->method('activeByPrefix');

        $aliases = $this->createMock(AliasRepository::class);
        $aliases->expects(self::never())->method('findAlias');
        $aliases->expects(self::never())->method('findCurrent');
        $aliases->expects(self::never())->method('findHistory');

        $redirects = $this->createMock(RedirectRepository::class);
        $redirects->expects(self::never())->method('match');

        $dispatcher = new Dispatcher($schemes, $aliases, $redirects, new EntityRegistry(), null, false);

        self::assertSame(404, $dispatcher->resolve('/article/x.html', 1, 'a.test', 'wisecms')->status);
        self::assertSame([], $dispatcher->activeRuleTypes(1, '/', 'a.test'));
    }

    public function testDispatcherStatelessOnlyUsesRules(): void
    {
        $scheme = new Scheme(1, 'wisecms', '/', '状态无关', Scheme::MODE_STATELESS, '.html', []);

        $schemes = $this->modeRepository($scheme);
        $aliases = $this->createMock(AliasRepository::class);
        $aliases->expects(self::never())->method('findAlias');
        $aliases->expects(self::never())->method('findCurrent');
        $aliases->expects(self::never())->method('findHistory');

        $redirects = $this->createMock(RedirectRepository::class);
        $redirects->expects(self::never())->method('match');

        $dispatcher = new Dispatcher($schemes, $aliases, $redirects, new EntityRegistry());

        $result = $dispatcher->resolve('/article/x.html', 1, 'a.test', 'wisecms');
        self::assertSame(404, $result->status);
    }

    public function testDispatcherTrackedSkipsCurrentButUsesLedger(): void
    {
        $scheme = new Scheme(1, 'wisecms', '/', '轨道', Scheme::MODE_TRACKED, '.html', []);

        $schemes = $this->modeRepository($scheme);

        $aliases = $this->createMock(AliasRepository::class);
        $aliases->expects(self::once())->method('findAlias')->willReturn(null);
        $aliases->expects(self::never())->method('findCurrent');
        $aliases->expects(self::once())->method('findHistory')->willReturn(null);

        $redirects = $this->createMock(RedirectRepository::class);
        $redirects->expects(self::once())->method('match')->willReturn(null);

        $dispatcher = new Dispatcher($schemes, $aliases, $redirects, new EntityRegistry());

        self::assertSame(404, $dispatcher->resolve('/article/x.html', 1, 'a.test', 'wisecms')->status);
    }

    public function testDispatcherIndexedUsesCurrentIndex(): void
    {
        $scheme = new Scheme(1, 'wisecms', '/', '索引', Scheme::MODE_INDEXED, '.html', []);

        $schemes = $this->modeRepository($scheme);

        $aliases = $this->createMock(AliasRepository::class);
        $aliases->expects(self::once())->method('findAlias')->willReturn(null);
        $aliases->expects(self::once())->method('findCurrent')->willReturn(['entity_type' => 'content', 'entity_id' => 7]);
        $aliases->expects(self::never())->method('findHistory');

        $redirects = $this->createMock(RedirectRepository::class);
        $redirects->expects(self::never())->method('match');

        $dispatcher = new Dispatcher($schemes, $aliases, $redirects, new EntityRegistry());

        $result = $dispatcher->resolve('/article/x.html', 1, 'a.test', 'wisecms');
        self::assertSame(200, $result->status);
        self::assertSame('content', $result->type);
        self::assertSame(7, $result->id);
    }

    public function testSwitchForceIgnoredForNonCliService(): void
    {
        $ctx     = new UrlContext('wisecms', 1, '/');
        $target  = $this->validScheme();
        $repo    = $this->createMock(SchemeRepository::class);
        $repo->method('findForContext')->willReturn($target);
        $repo->expects(self::never())->method('activate');

        $service = $this->schemeService($repo, false);

        try {
            $service->switchScheme($ctx, 9, '', true);
            self::fail('force 在 HTTP/非 CLI 下不应绕过确认令牌');
        } catch (UrlException $e) {
            self::assertSame('URL_CONFIRM_REQUIRED', $e->errorCode);
        }
    }

    public function testSwitchForceAllowedInCliStillValidatesAndActivates(): void
    {
        $ctx    = new UrlContext('wisecms', 1, '/');
        $target = $this->validScheme();
        $repo   = $this->createMock(SchemeRepository::class);
        $repo->method('findForContext')->willReturn($target);
        $repo->method('active')->willReturn(null);
        $repo->expects(self::once())->method('activate')->willReturn(true);

        $service = $this->schemeService($repo, true);
        $result  = $service->switchScheme($ctx, 9, '', true);

        self::assertTrue($result->ok);
        self::assertSame('URL_SWITCH_DONE', $result->code);
        self::assertTrue($result->data['force'] ?? false);
    }

    public function testSwitchRejectsForeignTargetAndInvalidRulesRegardlessOfForce(): void
    {
        $ctx = new UrlContext('wisecms', 1, '/');

        $repo = $this->createMock(SchemeRepository::class);
        $repo->method('findForContext')->willReturn(null);
        $repo->expects(self::never())->method('activate');

        $service = $this->schemeService($repo, true);
        try {
            $service->switchScheme($ctx, 9, '', true);
            self::fail('不存在/非本 app 目标方案应拒绝');
        } catch (UrlException $e) {
            self::assertSame(UrlException::NOT_FOUND, $e->errorCode);
        }

        $bad = new Scheme(9, 'wisecms', '/', 'bad', Scheme::MODE_TRACKED, '.html', [
            'content' => ['detail' => '/{unknown}'],
        ]);
        $repo2 = $this->createMock(SchemeRepository::class);
        $repo2->method('findForContext')->willReturn($bad);
        $repo2->expects(self::never())->method('activate');

        $service2 = $this->schemeService($repo2, true);
        try {
            $service2->switchScheme($ctx, 9, '', true);
            self::fail('规则非法时即使 force 也必须阻止');
        } catch (UrlException $e) {
            self::assertSame(UrlException::RULE_INVALID, $e->errorCode);
        }
    }

    public function testPreviewTokenThenSwitchSucceeds(): void
    {
        $ctx    = new UrlContext('wisecms', 1, '/');
        $target = $this->validScheme();
        $repo   = $this->createMock(SchemeRepository::class);
        $repo->method('findForContext')->willReturn($target);
        $repo->method('active')->willReturn(null);
        $repo->expects(self::once())->method('activate')->willReturn(true);

        $service = $this->schemeService($repo, false);
        $report  = $service->previewSwitch($ctx, 9);
        self::assertTrue($report->canSwitch());
        self::assertNotSame('', $report->confirmToken);

        $result = $service->switchScheme($ctx, 9, $report->confirmToken, true);
        self::assertTrue($result->ok);
        self::assertFalse($result->data['force'] ?? false);
    }

    public function testImportPresetRejectsEmptyAndInvalidRules(): void
    {
        $ctx = new UrlContext('wisecms', 1, '/');

        $presets = new Preset([
            'empty' => ['owner' => 'system', 'version' => '1.0', 'label' => '空', 'mode' => 'tracked', 'rules' => []],
            'invalid' => ['owner' => 'system', 'version' => '1.0', 'label' => '坏', 'mode' => 'tracked', 'rules' => ['content' => '/{unknown}']],
            'good' => ['owner' => 'system', 'version' => '1.0', 'label' => '好', 'rules' => ['content' => '/article/{slug}.html']],
        ]);

        $repo = $this->createMock(SchemeRepository::class);
        $repo->expects(self::never())->method('importPreset');
        $service = new SchemeService($repo, new EntityRegistry(), $presets, ['mode' => 'stateless', 'suffix' => '.html', 'token_secret' => 'test-secret']);

        foreach (['empty', 'invalid'] as $id) {
            try {
                $service->importPreset($ctx, $id);
                self::fail('应拒绝导入非法/空规则方案：' . $id);
            } catch (UrlException $e) {
                self::assertSame(UrlException::RULE_INVALID, $e->errorCode);
            }
        }

        $repo2 = $this->createMock(SchemeRepository::class);
        $repo2->expects(self::once())
            ->method('importPreset')
            ->with($ctx, 'good', self::callback(static function (array $definition): bool {
                return ($definition['mode'] ?? '') === 'stateless';
            }))
            ->willReturn(12);

        $service2 = new SchemeService($repo2, new EntityRegistry(), $presets, ['mode' => 'stateless', 'suffix' => '.html', 'token_secret' => 'test-secret']);
        self::assertSame(12, $service2->importPreset($ctx, 'good'));
    }

    public function testUrlContextOwnsSemantics(): void
    {
        $ctx = new UrlContext('wisecms', 1, '/');
        self::assertTrue($ctx->owns('wisecms'));
        self::assertTrue($ctx->owns(''));
        self::assertFalse($ctx->owns('wisedocs'));

        $global = new UrlContext('', 1, '/');
        self::assertTrue($global->owns('wisedocs'));
    }

    public function testGoneEntityWithReclaimedPathIsConflict(): void
    {
        $snapshot = [[
            'site_id'     => 1,
            'prefix'      => '/',
            'host'        => '',
            'entity_type' => 'content',
            'entity_id'   => 1,
            'url_path'    => 'article/old.html',
        ]];
        $current = [[
            'site_id'     => 1,
            'prefix'      => '/',
            'host'        => '',
            'entity_type' => 'content',
            'entity_id'   => 2,
            'url_path'    => 'article/old.html',
        ]];

        $plan = BackfillPlan::diff($snapshot, $current);

        self::assertSame([BackfillPlan::ACTION_CONFLICT], array_column($plan['items'], 'action'));
        self::assertSame(1, $plan['counts'][BackfillPlan::ACTION_CONFLICT]);
    }

    private function modeRepository(Scheme $scheme): SchemeRepository
    {
        $mock = $this->createMock(SchemeRepository::class);
        $mock->method('allPrefixes')->willReturn([['prefix' => '/']]);
        $mock->method('activeByPrefix')->willReturn($scheme);

        return $mock;
    }

    private function validScheme(): Scheme
    {
        return new Scheme(9, 'wisecms', '/', 'target', Scheme::MODE_TRACKED, '.html', [
            'content' => ['detail' => '/article/{slug}.html'],
        ]);
    }

    private function schemeService(SchemeRepository $repo, bool $allowForce): SchemeService
    {
        return new class($repo, new EntityRegistry(), new Preset(), [
            'suffix'       => '.html',
            'token_secret' => 'test-secret',
            'token_ttl'    => 600,
            'shape'        => ['catdir_max_depth' => 5],
            'mode'         => 'tracked',
        ], $allowForce) extends SchemeService {
            public function __construct(
                SchemeRepository $schemes,
                EntityRegistry $entities,
                Preset $presets,
                array $config,
                private bool $allowForce
            ) {
                parent::__construct($schemes, $entities, $presets, $config);
            }

            protected function forceAllowed(): bool
            {
                return $this->allowForce;
            }
        };
    }
}
