<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\Space;
use wise\url\http\Dispatcher;
use wise\url\http\HandlerRegistry;
use wise\url\http\ResolvedUrl;
use wise\url\http\SpaceDispatcher;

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
