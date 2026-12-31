<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\RootContext;
use wise\url\core\Space;

final class RootContextTest extends TestCase
{
    public function testConstructorNormalizesHostAndPrefix(): void
    {
        $ctx = new RootContext('wisecms', 'WWW.Example.com:8080', 'docs', RootContext::ENTRY_SPACE, 2, 5);

        self::assertSame('wisecms', $ctx->app);
        self::assertSame('www.example.com', $ctx->host);
        self::assertSame('/docs/', $ctx->prefix);
        self::assertSame(RootContext::ENTRY_SPACE, $ctx->entry);
        self::assertSame(2, $ctx->siteId);
        self::assertSame(5, $ctx->spaceId);
    }

    public function testUnknownEntryFallsBackToSpace(): void
    {
        $ctx = new RootContext('wisecms', '', '/', 'weird');

        self::assertSame(RootContext::ENTRY_SPACE, $ctx->entry);
    }

    public function testForSpaceCopiesSpaceFields(): void
    {
        $space = new Space(7, 'docs.example.com', '/docs/', 3, 'wisedocs');
        $ctx   = RootContext::forSpace($space);

        self::assertSame('wisedocs', $ctx->app);
        self::assertSame('docs.example.com', $ctx->host);
        self::assertSame('/docs/', $ctx->prefix);
        self::assertSame(RootContext::ENTRY_SPACE, $ctx->entry);
        self::assertSame(3, $ctx->siteId);
        self::assertSame(7, $ctx->spaceId);
    }

    public function testForPluginUsesMountPrefix(): void
    {
        $ctx = RootContext::forPlugin('demo', 'example.com');

        self::assertSame('demo', $ctx->app);
        self::assertSame('example.com', $ctx->host);
        self::assertSame('/plugin/demo/', $ctx->prefix);
        self::assertSame(RootContext::ENTRY_PLUGIN, $ctx->entry);
        self::assertSame(0, $ctx->siteId);
        self::assertSame(0, $ctx->spaceId);
    }

    public function testKeyDiffersByEntryAndSpace(): void
    {
        $a = new RootContext('demo', 'a.com', '/', RootContext::ENTRY_SPACE, 1, 2);
        $b = new RootContext('demo', 'a.com', '/', RootContext::ENTRY_PLUGIN, 1, 2);
        $c = new RootContext('demo', 'a.com', '/', RootContext::ENTRY_SPACE, 1, 3);

        self::assertNotSame($a->key(), $b->key());
        self::assertNotSame($a->key(), $c->key());
    }
}
