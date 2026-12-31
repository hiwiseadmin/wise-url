<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\RedirectTarget;

final class RedirectTargetTest extends TestCase
{
    public function testRenderInternalPathEncodesTokens(): void
    {
        self::assertSame(
            '/new/a%20b.html',
            RedirectTarget::render('/new/{slug}.html', ['slug' => 'a b'])
        );

        self::assertSame(
            '/news/tech/a%20b.html',
            RedirectTarget::render('/{catdir}/{slug}.html', ['catdir' => 'news/tech', 'slug' => 'a b'])
        );
    }

    public function testRenderPreservesTargetQueryAndFragment(): void
    {
        self::assertSame(
            '/new/a.html?x=1#top',
            RedirectTarget::render('/new/{slug}.html?x=1#top', ['slug' => 'a'])
        );
    }

    public function testRenderExternalHttpAndRejectsProtocolRelative(): void
    {
        self::assertSame(
            'https://example.com/news/a%20b',
            RedirectTarget::render('https://example.com/{catdir}/{slug}', ['catdir' => 'news', 'slug' => 'a b'])
        );
        self::assertNull(RedirectTarget::render('//cdn.example.com/{slug}.html', ['slug' => 'a']));
        self::assertNull(RedirectTarget::render('/\\evil.com/x', ['slug' => 'a']));
    }

    public function testKeepQueryOnlyWhenTargetHasNoQuery(): void
    {
        self::assertSame(
            '/new/a.html?ref=1',
            RedirectTarget::render('/new/{slug}.html', ['slug' => 'a'], 'ref=1', true)
        );

        self::assertSame(
            '/new/a.html?x=1',
            RedirectTarget::render('/new/{slug}.html?x=1', ['slug' => 'a'], 'ref=1', true)
        );

        self::assertSame(
            '/new/a.html',
            RedirectTarget::render('/new/{slug}.html', ['slug' => 'a'], 'ref=1', false)
        );

        self::assertSame(
            '/new/a.html?ref=1#top',
            RedirectTarget::render('/new/{slug}.html#top', ['slug' => 'a'], 'ref=1', true)
        );
    }

    public function testRejectsUnsafeOrIncompleteTargets(): void
    {
        self::assertNull(RedirectTarget::render('', ['slug' => 'a']));
        self::assertNull(RedirectTarget::render('javascript:alert(1)', ['slug' => 'a']));
        self::assertNull(RedirectTarget::render('data:text/html,1', ['slug' => 'a']));
        self::assertNull(RedirectTarget::render('/new/{missing}.html', ['slug' => 'a']));
        self::assertNull(RedirectTarget::render('/new/{slug}.html', []));
        self::assertNull(RedirectTarget::render("/new/a\r\nSet-Cookie: x", ['slug' => 'a']));
        self::assertNull(RedirectTarget::render('relative/path.html', ['slug' => 'a']));
    }

    public function testSelfLoopDetection(): void
    {
        self::assertTrue(RedirectTarget::isSelfLoop('/news', '/news/'));
        self::assertTrue(RedirectTarget::isSelfLoop('/news', '/news?page=2'));
        self::assertFalse(RedirectTarget::isSelfLoop('/news', '/news2'));
        self::assertFalse(RedirectTarget::isSelfLoop('/news', '/other'));
        self::assertFalse(RedirectTarget::isSelfLoop('/news', 'https://example.com/news'));
        self::assertFalse(RedirectTarget::isSelfLoop('/news', '//example.com/news'));
    }

    public function testIsExternal(): void
    {
        self::assertTrue(RedirectTarget::isExternal('https://example.com/x'));
        self::assertTrue(RedirectTarget::isExternal('http://example.com/x'));
        self::assertFalse(RedirectTarget::isExternal('//example.com/x'));
        self::assertFalse(RedirectTarget::isExternal('/x'));
        self::assertFalse(RedirectTarget::isExternal('x'));
    }
}
