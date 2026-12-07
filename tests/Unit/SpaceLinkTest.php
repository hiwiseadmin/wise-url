<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\SpaceLink;

final class SpaceLinkTest extends TestCase
{
    private const ROOT = ['app' => 'wisecms', 'site_id' => 1, 'prefix' => '/', 'host' => ''];

    private const SUB = ['app' => 'wisecms', 'site_id' => 2, 'prefix' => '/blog', 'host' => 'blog.a.com'];

    public function testMatchNormalizesAndFiltersByApp(): void
    {
        self::assertSame(
            ['app' => 'wisecms', 'site_id' => 2, 'prefix' => '/blog/', 'host' => 'blog.a.com'],
            SpaceLink::match(self::SUB, 'wisecms')
        );

        self::assertNull(SpaceLink::match(self::SUB, 'wisedocs'));
        self::assertNull(SpaceLink::match(null));
        self::assertNull(SpaceLink::match([]));
        self::assertSame('', SpaceLink::match(self::ROOT)['host']);
    }

    public function testPrefixFallsBackToRootWithoutSpace(): void
    {
        self::assertSame('/', SpaceLink::prefix(null));
        self::assertSame('/blog/', SpaceLink::prefix(self::SUB));
    }

    public function testEntryOnRootSpace(): void
    {
        self::assertSame('/', SpaceLink::entry(self::ROOT));
        self::assertSame('/features', SpaceLink::entry(self::ROOT, 'features'));
        self::assertSame('/feed/category?catid=3', SpaceLink::entry(self::ROOT, 'feed/category', ['catid' => 3]));
        self::assertSame('/#start', SpaceLink::entry(self::ROOT, '#start'));
        self::assertSame('/features#crud', SpaceLink::entry(self::ROOT, 'features#crud'));
    }

    public function testEntryFollowsSubPrefixSpace(): void
    {
        self::assertSame('/blog/', SpaceLink::entry(self::SUB));
        self::assertSame('/blog/features', SpaceLink::entry(self::SUB, '/features'));
        self::assertSame('/blog/features#crud', SpaceLink::entry(self::SUB, 'features#crud'));
        self::assertSame('/blog/search?keyword=a&page=2', SpaceLink::entry(self::SUB, 'search', ['keyword' => 'a', 'page' => 2]));
    }

    public function testEntryKeepsExplicitFragmentArgument(): void
    {
        self::assertSame('/blog/features#crud', SpaceLink::entry(self::SUB, 'features', [], 'crud'));
    }

    public function testEntryDoesNotDoublePrefix(): void
    {
        self::assertSame('/blog/features', SpaceLink::entry(self::SUB, '/blog/features'));
        self::assertSame('/blog/', SpaceLink::entry(self::SUB, 'blog'));
    }

    public function testEntryLeavesExternalUrlsUntouched(): void
    {
        foreach (['https://github.com/x', 'mailto:a@b.com', '//cdn.a.com/x.js'] as $url) {
            self::assertSame($url, SpaceLink::entry(self::SUB, $url));
        }
    }

    public function testEntryWithoutSpaceFallsBackToRoot(): void
    {
        self::assertSame('/features', SpaceLink::entry(null, 'features'));
        self::assertSame('/', SpaceLink::entry(null));
    }

    /**
     * 显式空间引用：给多少用多少，缺失键取固定默认，**不与当前空间合并**
     */
    public function testFromArrayDoesNotMergeWithCurrent(): void
    {
        $ref = SpaceLink::fromArray(['prefix' => '/docs']);

        self::assertSame('/docs/', $ref['prefix']);
        self::assertSame('', $ref['app']);
        self::assertSame(0, $ref['site_id']);
        self::assertSame('', $ref['host']);
        self::assertSame('', $ref['base']);
    }

    public function testFromArrayNormalizesAndKeepsBase(): void
    {
        $ref = SpaceLink::fromArray([
            'app'     => ' wisedocs ',
            'site_id' => '3',
            'prefix'  => 'docs',
            'host'    => 'HTTPS://Docs.A.com/',
            'base'    => 'https://docs.a.com/',
        ]);

        self::assertSame('wisedocs', $ref['app']);
        self::assertSame(3, $ref['site_id']);
        self::assertSame('/docs/', $ref['prefix']);
        self::assertSame('docs.a.com', $ref['host']);
        self::assertSame('https://docs.a.com', $ref['base']);

        self::assertSame('https://cdn.a.com', SpaceLink::fromArray(['base' => 'https://docs.a.com'], 'https://cdn.a.com')['base']);
    }

    public function testAbsoluteJoin(): void
    {
        self::assertSame('https://a.com/blog/features', SpaceLink::absolute('/blog/features', 'https://a.com'));
        self::assertSame('https://a.com/blog/features', SpaceLink::absolute('/blog/features', 'https://a.com/'));
        self::assertSame('/blog/features', SpaceLink::absolute('/blog/features', ''));
        self::assertSame('https://github.com/x', SpaceLink::absolute('https://github.com/x', 'https://a.com'));
    }
}
