<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\Space;
use wise\url\core\SpaceResolver;

final class SpaceResolverTest extends TestCase
{
    public function testExactHostWinsOverFallback(): void
    {
        $spaces = [
            new Space(1, '', '/', 1, 'wisecms'),
            new Space(2, 'a.com', '/', 1, 'wisecms'),
        ];

        $space = SpaceResolver::resolve('a.com', '/article/x.html', $spaces);

        self::assertNotNull($space);
        self::assertSame(2, $space->id);
    }

    public function testWildcardBeatsFallbackAndExactBeatsWildcard(): void
    {
        $spaces = [
            new Space(1, '', '/', 1, 'wisecms'),
            new Space(2, '*.example.com', '/', 1, 'wisecms'),
            new Space(3, 'docs.example.com', '/', 2, 'wisedocs'),
        ];

        self::assertSame(3, SpaceResolver::resolve('docs.example.com', '/guide', $spaces)?->id);
        self::assertSame(2, SpaceResolver::resolve('blog.example.com', '/guide', $spaces)?->id);
        self::assertNull(SpaceResolver::resolve('other.com', '/guide', $spaces));
        self::assertSame(1, SpaceResolver::resolve('main.com', '/guide', $spaces, 'main.com')?->id);
    }

    public function testEmptyHostOnlyMatchesPrimaryDomain(): void
    {
        $spaces = [new Space(1, '', '/', 1, 'wisecms')];

        self::assertNull(SpaceResolver::resolve('other.com', '/x', $spaces, 'main.com'));
        self::assertSame(1, SpaceResolver::resolve('main.com', '/x', $spaces, 'main.com')?->id);
        self::assertSame(1, SpaceResolver::resolve('', '/x', $spaces)?->id);
    }

    public function testLongestPrefixWins(): void
    {
        $spaces = [
            new Space(1, '', '/', 1, 'wisecms'),
            new Space(2, '', '/cms/', 1, 'wisecms'),
            new Space(3, '', '/cms/shop/', 1, 'wisecms'),
        ];

        self::assertSame(2, SpaceResolver::resolve('', '/cms/article/x.html', $spaces)?->id);
        self::assertSame(3, SpaceResolver::resolve('', '/cms/shop/x.html', $spaces)?->id);
        self::assertSame(1, SpaceResolver::resolve('', '/article/x.html', $spaces)?->id);
    }

    public function testPrefixMismatchReturnsNull(): void
    {
        $spaces = [new Space(1, 'a.com', '/cms/', 1, 'wisecms')];

        self::assertNull(SpaceResolver::resolve('a.com', '/article/x.html', $spaces));
        self::assertNull(SpaceResolver::resolve('b.com', '/cms/article/x.html', $spaces));
    }

    public function testInactiveSpaceIsIgnored(): void
    {
        $spaces = [new Space(1, 'a.com', '/', 1, 'wisecms', 0, false, false)];

        self::assertNull(SpaceResolver::resolve('a.com', '/article/x.html', $spaces));
    }

    public function testHostIsNormalized(): void
    {
        $spaces = [new Space(1, 'A.com', '/', 1, 'wisecms')];

        self::assertSame(1, SpaceResolver::resolve('a.com:8080', '/x', $spaces)?->id);
    }

    public function testRestStripsPrefix(): void
    {
        $space = new Space(1, '', '/cms/', 1, 'wisecms');

        self::assertSame('article/x.html', SpaceResolver::rest($space, '/cms/article/x.html'));
        self::assertNull(SpaceResolver::rest($space, '/article/x.html'));
    }
}
