<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\Scheme;
use wise\url\core\Space;
use wise\url\http\Dispatcher;
use wise\url\http\EntityRegistry;
use wise\url\http\HandlerRegistry;
use wise\url\http\ResolvedUrl;
use wise\url\http\SpaceDispatcher;
use wise\url\storage\repository\AliasRepository;
use wise\url\storage\repository\RedirectRepository;
use wise\url\storage\repository\SchemeRepository;

final class SpaceDispatcherTest extends TestCase
{
    public function testEntryWinsWithoutCallingResolver(): void
    {
        $resolver = $this->createMock(Dispatcher::class);
        $resolver->expects(self::never())->method('resolve');

        $handlers = new HandlerRegistry();
        $handlers->entry('feed', 'Feed@index', 'wisecms');

        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($this->space(), 'feed/2');

        self::assertTrue($action->isFound());
        self::assertSame('Feed@index', $action->handler);
        self::assertSame(['path' => 'feed/2'], $action->params);
    }

    public function testRootEntryHandlesHome(): void
    {
        $resolver = $this->createMock(Dispatcher::class);
        $resolver->expects(self::never())->method('resolve');

        $handlers = new HandlerRegistry();
        $handlers->entry('', 'Index@index', 'wisecms');

        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($this->space(), '');

        self::assertTrue($action->isFound());
        self::assertSame('Index@index', $action->handler);
        self::assertSame('', $action->params['path']);
    }

    public function testTypeHandlerReceivesEntityParams(): void
    {
        $resolver = $this->resolver(ResolvedUrl::ok('content', 12, 2));

        $handlers = new HandlerRegistry();
        $handlers->handler('content', 'Content@detail');

        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($this->space(), 'article/news/hello.html');

        self::assertTrue($action->isFound());
        self::assertSame('Content@detail', $action->handler);
        self::assertSame('content', $action->type);
        self::assertSame(12, $action->id);
        self::assertSame(2, $action->page);
        self::assertSame(12, $action->params['id']);
        self::assertSame(2, $action->params['page']);
        self::assertSame('article/news/hello.html', $action->params['path']);
    }

    public function testMissingTypeHandlerFallsBack(): void
    {
        $resolver = $this->resolver(ResolvedUrl::ok('content', 12));

        $handlers = new HandlerRegistry();
        $handlers->fallback('wisecms', 'Url@dispatch');

        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($this->space(), 'article/x.html');

        self::assertSame('Url@dispatch', $action->handler);
        self::assertSame('article/x.html', $action->params['path']);
    }

    public function testNotFoundFallsBackWhenRegistered(): void
    {
        $resolver = $this->resolver(ResolvedUrl::notFound());

        $handlers = new HandlerRegistry();
        $handlers->fallback('wisecms', 'Url@dispatch');

        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($this->space(), 'unknown/path');

        self::assertTrue($action->isFound());
        self::assertSame('Url@dispatch', $action->handler);
    }

    /**
     * 回归：非根前缀空间必须把「空间前缀」拼回给解析器
     *
     * Dispatcher::resolve() 会自行剥离前缀并用它查别名/当前索引/历史；
     * 只传已剥离的 rest 会让非根空间的历史 301 / 手工别名永远匹配不到。
     */
    public function testNonRootSpacePassesPrefixedPathToResolver(): void
    {
        $resolver = $this->createMock(Dispatcher::class);
        $resolver->expects(self::once())
            ->method('resolve')
            ->with('/cms/article/x.html', 1, '')
            ->willReturn(ResolvedUrl::ok('content', 7));

        $handlers = new HandlerRegistry();
        $handlers->handler('content', 'Content@detail');

        $space  = new Space(1, '', '/cms/', 1, 'wisecms');
        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($space, 'article/x.html');

        self::assertTrue($action->isFound());
        self::assertSame(7, $action->id);
    }

    public function testNotFoundWithoutFallback(): void
    {
        $resolver = $this->resolver(ResolvedUrl::notFound());

        $action = (new SpaceDispatcher($resolver, new HandlerRegistry()))->dispatch($this->space(), 'unknown');

        self::assertTrue($action->isNotFound());
    }

    /**
     * 非根前缀空间同样走新引擎（不限前缀）
     *
     * 旧策略是「只有 prefix=/ 才走规则」，导致 /blog/ 空间只能退回插件自己的解析器，
     * 生成与解析口径分裂。现在改为：只要插件已 Provider 化（注册了 type handler）就走新引擎。
     */
    public function testNonRootSpaceUsesNativeEngineWhenHandlersRegistered(): void
    {
        $resolver = $this->createMock(Dispatcher::class);
        $resolver->method('activeRuleTypes')->willReturn(['content']);
        $resolver->expects(self::once())
            ->method('resolve')
            ->with('/cms/article/x.html', 1, '')
            ->willReturn(ResolvedUrl::ok('content', 9));

        $handlers = new HandlerRegistry();
        $handlers->handler('content', 'Content@detail');
        $handlers->fallback('wisecms', 'Url@dispatch');

        $space  = new Space(1, '', '/cms/', 1, 'wisecms');
        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($space, 'article/x.html');

        self::assertTrue($action->isFound());
        self::assertSame('Content@detail', $action->handler);
        self::assertSame(9, $action->id);
    }

    /**
     * 回归：别的插件注册 handler 不得把本插件空间推进规则引擎
     *
     * handler 注册表按 type 全局存储、没有 app 维度。全局 hasHandlers() 时代，
     * wisecms 注册 `content` 后，尚未 Provider 化的 wisedocs 空间会绕过 fallback，
     * 被 wisecms 的规则反解出别人的实体再 301。判定必须按「本空间生效方案」。
     */
    public function testForeignHandlersDoNotMakeSpaceNative(): void
    {
        $resolver = $this->createMock(Dispatcher::class);
        $resolver->method('activeRuleTypes')->willReturn(['doc', 'api']);
        $resolver->expects(self::never())->method('resolve');

        $handlers = new HandlerRegistry();
        $handlers->handler('content', 'Content@detail');
        $handlers->fallback('wisedocs', 'Docs@dispatch');

        $space  = new Space(2, 'docs.a.com', '/', 2, 'wisedocs');
        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($space, 'guide/install');

        self::assertSame('Docs@dispatch', $action->handler);
        self::assertSame('guide/install', $action->params['path']);
    }

    /**
     * 同一插件、方案类型与 handler 匹配 → 走规则引擎（不回落 fallback）
     */
    public function testMatchingSchemeTypeUsesNativeEngine(): void
    {
        $resolver = $this->createMock(Dispatcher::class);
        $resolver->method('activeRuleTypes')->willReturn(['doc', 'api']);
        $resolver->method('resolve')->willReturn(ResolvedUrl::ok('doc', 5));

        $handlers = new HandlerRegistry();
        $handlers->handler('doc', 'Index@spaceDetail');
        $handlers->fallback('wisedocs', 'Docs@dispatch');

        $space  = new Space(2, 'docs.a.com', '/', 2, 'wisedocs');
        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($space, 'overview.html');

        self::assertTrue($action->isFound());
        self::assertSame('Index@spaceDetail', $action->handler);
        self::assertSame(5, $action->id);
    }

    /**
     * activeRuleTypes() 只认本空间生效方案，并在同一实例内复用查询
     */
    public function testActiveRuleTypesFollowsActiveSchemeAndCaches(): void
    {
        $scheme = Scheme::fromPreset(
            [
                'label'  => '文档',
                'mode'   => 'tracked',
                'suffix' => '.html',
                'rules'  => [
                    'doc' => '/{slug}.html',
                    'api' => '/api/{slug}.html',
                ],
            ],
            'wisedocs.html',
            '/docs/'
        );

        $repository = $this->createMock(SchemeRepository::class);
        $repository->expects(self::once())
            ->method('activeByPrefix')
            ->with(2, '/docs/', 'docs.a.com')
            ->willReturn($scheme);

        $dispatcher = new Dispatcher(
            $repository,
            $this->createMock(AliasRepository::class),
            $this->createMock(RedirectRepository::class),
            new EntityRegistry()
        );

        self::assertSame(['doc', 'api'], $dispatcher->activeRuleTypes(2, '/docs/', 'docs.a.com'));
        self::assertSame(['doc', 'api'], $dispatcher->activeRuleTypes(2, '/docs/', 'docs.a.com'));
    }

    /**
     * 同 type 有本 app 专属 handler 时优先用它（不串到别的插件）
     */
    public function testAppScopedHandlerWinsOverGlobal(): void
    {
        $resolver = $this->createMock(Dispatcher::class);
        $resolver->method('activeRuleTypes')->willReturn(['doc']);
        $resolver->method('resolve')->willReturn(ResolvedUrl::ok('doc', 3));

        $handlers = new HandlerRegistry();
        $handlers->handler('doc', 'Global@detail');
        $handlers->handler('doc', 'Docs@detail', 'wisedocs');

        $space  = new Space(2, 'docs.a.com', '/', 2, 'wisedocs');
        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($space, 'x.html');

        self::assertTrue($action->isFound());
        self::assertSame('Docs@detail', $action->handler);
    }

    /**
     * 空间没有生效方案 → 保持原行为：引擎先处理别名 / 历史 / 手工 301，未命中再 fallback
     *
     * 若直接按「方案类型 ∩ handler」判空把这种空间交给 fallback，
     * 这些不依赖方案的 301 会一起失效。
     */
    public function testSpaceWithoutSchemeStillRunsEngineThenFallback(): void
    {
        $resolver = $this->createMock(Dispatcher::class);
        $resolver->method('activeRuleTypes')->willReturn([]);
        $resolver->expects(self::once())
            ->method('resolve')
            ->willReturn(ResolvedUrl::notFound());

        $handlers = new HandlerRegistry();
        $handlers->handler('content', 'Content@detail');
        $handlers->fallback('wisecms', 'Url@dispatch');

        $space  = new Space(1, '', '/', 1, 'wisecms');
        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($space, 'article/x.html');

        self::assertSame('Url@dispatch', $action->handler);
        self::assertSame('article/x.html', $action->params['path']);
    }

    /**
     * 回归 H8：无方案 + 本 app 专属 handler 也要走引擎（别名/历史/手工 301 不依赖方案）
     *
     * 此前用 hasHandlers()（只看全局表）判断，本 app 只用专属方式注册 handler 时
     * 会被误判为「未 Provider 化」，直接 fallback，别名/历史/手工 301 被一起跳过。
     */
    public function testAppScopedHandlerWithoutSchemeStillRunsEngine(): void
    {
        $resolver = $this->createMock(Dispatcher::class);
        $resolver->method('activeRuleTypes')->willReturn([]);
        $resolver->expects(self::once())
            ->method('resolve')
            ->willReturn(ResolvedUrl::notFound());

        $handlers = new HandlerRegistry();
        $handlers->handler('content', 'Content@detail', 'wisecms');
        $handlers->fallback('wisecms', 'Url@dispatch');

        $space  = new Space(1, '', '/', 1, 'wisecms');
        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($space, 'article/x.html');

        self::assertSame('Url@dispatch', $action->handler);
    }

    /**
     * 没有生效方案 → 空数组（交给 fallback）
     */
    public function testActiveRuleTypesEmptyWithoutScheme(): void
    {
        $repository = $this->createMock(SchemeRepository::class);
        $repository->method('activeByPrefix')->willReturn(null);

        $dispatcher = new Dispatcher(
            $repository,
            $this->createMock(AliasRepository::class),
            $this->createMock(RedirectRepository::class),
            new EntityRegistry()
        );

        self::assertSame([], $dispatcher->activeRuleTypes(9, '/missing/'));
    }

    public function testNonRootSpaceKeepsFallbackWhenPluginNotProviderized(): void
    {
        $resolver = $this->createMock(Dispatcher::class);
        $resolver->expects(self::never())->method('resolve');

        $handlers = new HandlerRegistry();
        $handlers->fallback('wisecms', 'Url@dispatch');

        $space  = new Space(1, '', '/cms/', 1, 'wisecms');
        $action = (new SpaceDispatcher($resolver, $handlers))->dispatch($space, 'article/x.html');

        self::assertSame('Url@dispatch', $action->handler);
        self::assertSame('article/x.html', $action->params['path']);
    }

    public function testRedirectAndGone(): void
    {
        $handlers = new HandlerRegistry();

        $redirect = (new SpaceDispatcher(
            $this->resolver(ResolvedUrl::redirect('/article/new.html', 301)),
            $handlers
        ))->dispatch($this->space(), 'article/old.html');

        self::assertTrue($redirect->isRedirect());
        self::assertSame('/article/new.html', $redirect->redirect);
        self::assertSame(301, $redirect->status);

        $gone = (new SpaceDispatcher(
            $this->resolver(ResolvedUrl::gone()),
            $handlers
        ))->dispatch($this->space(), 'article/removed.html');

        self::assertTrue($gone->isGone());
    }

    public function testCanonicalTarget(): void
    {
        $current = new Space(1, 'b.com', '/', 1, 'wisecms', 0, false);
        $spaces  = [
            $current,
            new Space(2, 'a.com', '/', 1, 'wisecms', 0, true),
            new Space(3, 'docs.a.com', '/', 2, 'wisedocs', 0, true),
        ];

        $dispatcher = new SpaceDispatcher($this->createMock(Dispatcher::class), new HandlerRegistry());

        self::assertSame(
            'https://a.com/article/x.html',
            $dispatcher->canonicalTarget($current, 'b.com', '/article/x.html', $spaces)
        );

        self::assertNull($dispatcher->canonicalTarget($spaces[1], 'a.com', '/article/x.html', $spaces));

        self::assertNull($dispatcher->canonicalTarget($spaces[2], 'docs.a.com', '/guide', $spaces));
    }

    /**
     * 回归：跨插件的 canonical 不得接管本插件域名
     *
     * 复现场景：官网 `www.wiseadmin.top`（wisecms 根空间，host 为空 = 主域名空间）
     * 与文档 `docs.wiseadmin.top`（wisedocs 独立域名空间）共用 site_id=1，
     * 文档空间的 canonical=1 曾把官网域名整体 301 到文档域（访问 www 跳到 docs）。
     * 规范域归一必须限定在「同站点 + 同插件」内。
     */
    public function testCanonicalDoesNotCrossAppsOnSameSite(): void
    {
        $primary = new Space(1, '', '/', 1, 'wisecms', 0, false);
        $docs    = new Space(2, 'docs.wiseadmin.top', '/', 1, 'wisedocs', 0, true);

        $dispatcher = new SpaceDispatcher($this->createMock(Dispatcher::class), new HandlerRegistry());

        self::assertNull(
            $dispatcher->canonicalTarget($primary, 'www.wiseadmin.top', '/', [$primary, $docs])
        );

        $mirror = new Space(3, 'www.wiseadmin.top', '/', 1, 'wisecms', 0, true);

        self::assertSame(
            'https://www.wiseadmin.top/',
            $dispatcher->canonicalTarget($primary, 'wiseadmin.top', '/', [$primary, $docs, $mirror])
        );
    }

    private function space(): Space
    {
        return new Space(1, '', '/', 1, 'wisecms');
    }

    private function resolver(ResolvedUrl $result): Dispatcher
    {
        $resolver = $this->createMock(Dispatcher::class);
        $resolver->method('resolve')->willReturn($result);

        return $resolver;
    }
}
