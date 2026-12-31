<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\UrlContext;

final class UrlContextTest extends TestCase
{
    public function testMakeNormalizesHostAndPrefix(): void
    {
        $ctx = UrlContext::make('wisecms', 3, 'cms', 'A.com:8080', 'https://a.com/');

        self::assertSame('wisecms', $ctx->app);
        self::assertSame(3, $ctx->siteId);
        self::assertSame('/cms/', $ctx->prefix);
        self::assertSame('a.com', $ctx->host);
        self::assertSame('https://a.com', $ctx->base);
    }

    public function testKeyKeepsLegacyShapeWhenHostIsEmpty(): void
    {
        $ctx = UrlContext::make('wisecms', 3, '/cms/');

        self::assertSame('wisecms|3|/cms/', $ctx->key());
    }

    public function testKeyIncludesHostWhenSet(): void
    {
        $ctx = UrlContext::make('wisecms', 3, '/', 'a.com');

        self::assertSame('wisecms|3|/|a.com', $ctx->key());
    }

    public function testWithHostAndBasePreserveOtherFields(): void
    {
        $ctx = UrlContext::make('wisecms', 3, '/cms/', 'a.com', 'https://a.com');

        $next = $ctx->withHost('b.com')->withBase('http://b.com/');

        self::assertSame('b.com', $next->host);
        self::assertSame('http://b.com', $next->base);
        self::assertSame('wisecms', $next->app);
        self::assertSame(3, $next->siteId);
        self::assertSame('/cms/', $next->prefix);
        self::assertSame('a.com', $ctx->host);
    }

    public function testToArrayContainsHost(): void
    {
        $ctx = UrlContext::make('wisecms', 1, '/', 'a.com');

        self::assertSame(
            ['app' => 'wisecms', 'site_id' => 1, 'prefix' => '/', 'host' => 'a.com'],
            $ctx->toArray()
        );
    }
}
