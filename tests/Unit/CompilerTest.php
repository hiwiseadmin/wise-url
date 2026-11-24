<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\Compiler;

final class CompilerTest extends TestCase
{
    public function testMatchCatdirIsGreedy(): void
    {
        $compiler = new Compiler('.html');
        $tokens   = $compiler->match('/{catdir}/{slug}.html', 'news/tech/hello.html');

        self::assertNotNull($tokens);
        self::assertSame('news/tech', $tokens['catdir']);
        self::assertSame('hello', $tokens['slug']);
    }

    public function testMatchNumericToken(): void
    {
        $compiler = new Compiler('.html');
        $tokens   = $compiler->match('/{id}.html', '123.html');

        self::assertNotNull($tokens);
        self::assertSame('123', $tokens['id']);
    }

    public function testNumericTokenRejectsNonDigit(): void
    {
        $compiler = new Compiler('.html');

        self::assertNull($compiler->match('/{id}.html', 'abc.html'));
    }

    public function testRenderAndCompileAreConsistent(): void
    {
        $compiler = new Compiler('.html');
        $tokens   = $compiler->match('/category/{catdir}/list_{page}.html', 'category/news/tech/list_2.html');

        self::assertNotNull($tokens);
        self::assertSame('news/tech', $tokens['catdir']);
        self::assertSame('2', $tokens['page']);
    }

    public function testPipeReturnsNull(): void
    {
        self::assertNull((new Compiler())->toRegex('/a/|/a/list_{page}.html'));
    }
}
