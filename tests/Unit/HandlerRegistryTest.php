<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\http\HandlerRegistry;

final class HandlerRegistryTest extends TestCase
{
    public function testHandlerRegistrationAndOverride(): void
    {
        $registry = new HandlerRegistry();
        $registry->handler('content', 'A@detail');
        $registry->handler('content', 'B@detail');

        self::assertSame('B@detail', $registry->findHandler('content'));
        self::assertNull($registry->findHandler('missing'));
    }

    public function testEntryMatchesLongestPathAndKeepsAppIsolation(): void
    {
        $registry = new HandlerRegistry();
        $registry->entry('feed', 'Feed@index', 'wisecms');
        $registry->entry('feed/special', 'Feed@special', 'wisecms');
        $registry->entry('feed', 'Other@index', 'wisedocs');

        self::assertSame('Feed@index', $registry->findEntry('feed', 'wisecms'));
        self::assertSame('Feed@index', $registry->findEntry('feed/2', 'wisecms'));
        self::assertSame('Feed@special', $registry->findEntry('feed/special/3', 'wisecms'));
        self::assertSame('Other@index', $registry->findEntry('feed', 'wisedocs'));
        self::assertNull($registry->findEntry('feed', 'unknown'));
    }

    public function testRootEntry(): void
    {
        $registry = new HandlerRegistry();
        $registry->entry('', 'Index@index', 'wisecms');

        self::assertSame('Index@index', $registry->findEntry('', 'wisecms'));
        self::assertSame('Index@index', $registry->findEntry('/', 'wisecms'));
        self::assertNull($registry->findEntry('', 'wisedocs'));
    }

    public function testEntryDoesNotMatchSegmentPrefix(): void
    {
        $registry = new HandlerRegistry();
        $registry->entry('feed', 'Feed@index', 'wisecms');

        self::assertNull($registry->findEntry('feedx', 'wisecms'));
    }

    /**
     * 精确入口只命中自身，不接管子路径（tag 标签云 vs /tag/{alias}/ 规则）
     */
    public function testExactEntryDoesNotShadowSubPaths(): void
    {
        $registry = new HandlerRegistry();
        $registry->entry('tag', 'Tag@cloud', 'wisecms', true);
        $registry->entry('feed', 'Feed@index', 'wisecms');

        self::assertSame('Tag@cloud', $registry->findEntry('tag', 'wisecms'));
        self::assertNull($registry->findEntry('tag/php', 'wisecms'));
        self::assertNull($registry->findEntry('tag/php/list_2.html', 'wisecms'));
        self::assertSame('Feed@index', $registry->findEntry('feed/2', 'wisecms'));
    }

    public function testFallbackPerApp(): void
    {
        $registry = new HandlerRegistry();
        $registry->fallback('wisecms', 'Url@dispatch');

        self::assertSame('Url@dispatch', $registry->findFallback('wisecms'));
        self::assertNull($registry->findFallback('wisedocs'));
    }

    /**
     * app 专属注册优先于全局，且不会互相覆盖
     */
    public function testAppScopedHandlerOverridesGlobal(): void
    {
        $registry = new HandlerRegistry();
        $registry->handler('doc', 'Global@detail');
        $registry->handler('doc', 'Docs@detail', 'wisedocs');
        $registry->handler('tag', 'Tag@index', 'newapp');

        self::assertSame('Docs@detail', $registry->findHandler('doc', 'wisedocs'));
        self::assertSame('Global@detail', $registry->findHandler('doc', 'wisecms'));
        self::assertSame('Global@detail', $registry->findHandler('doc'));
        self::assertSame('Tag@index', $registry->findHandler('tag', 'newapp'));
        self::assertNull($registry->findHandler('tag', 'wisedocs'));

        self::assertSame(['doc'], $registry->types());
        self::assertSame(['doc', 'tag'], $registry->types('newapp'));
    }

    public function testTypesListsRegisteredHandlerTypes(): void
    {
        $registry = new HandlerRegistry();
        self::assertSame([], $registry->types());

        $registry->handler('content', 'A@detail');
        $registry->handler('doc', 'B@detail');

        self::assertSame(['content', 'doc'], $registry->types());
        self::assertSame([], (new HandlerRegistry())->types());
    }

    public function testEntryPathsListsRegisteredEntriesWithoutRoot(): void
    {
        $registry = new HandlerRegistry();
        $registry->entry('', 'Index@index', 'wisecms');
        $registry->entry('feed', 'Feed@index', 'wisecms');
        $registry->entry('sitemap.xml', 'Sitemap@index', 'wisecms', true);
        $registry->entry('sitemap.xml', 'DocsSitemap@index', 'wisedocs', true);

        $paths = $registry->entryPaths();
        sort($paths);

        self::assertSame(['feed', 'sitemap.xml'], $paths);
    }

    public function testResetClearsAll(): void
    {
        $registry = new HandlerRegistry();
        $registry->handler('content', 'A@detail');
        $registry->entry('feed', 'Feed@index', 'wisecms');
        $registry->fallback('wisecms', 'Url@dispatch');

        $registry->reset();

        self::assertNull($registry->findHandler('content'));
        self::assertNull($registry->findEntry('feed', 'wisecms'));
        self::assertNull($registry->findFallback('wisecms'));
        self::assertSame(['handlers' => [], 'entries' => [], 'fallbacks' => []], $registry->all());
    }
}
