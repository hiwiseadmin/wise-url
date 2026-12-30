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

    public function testMatchAppliesTokenConstraints(): void
    {
        $compiler = new Compiler('.html');
        $pattern  = '/{catdir}/{slug}.html';

        $tokens = $compiler->match($pattern, 'news/hello.html', ['slug' => '[a-z]+']);
        self::assertSame(['catdir' => 'news', 'slug' => 'hello'], $tokens);

        self::assertNull($compiler->match($pattern, 'news/123.html', ['slug' => '[a-z]+']));
        self::assertNull($compiler->match($pattern, 'news/hello.html', ['slug' => '[0-9]+']));
        self::assertNotNull($compiler->match($pattern, 'news/hello.html', ['catdir' => '[a-z]+']));
    }

    public function testMatchRegexWithAnchoredPatternAndLeadingSlashVariants(): void
    {
        $compiler = new Compiler('.html');
        $regex    = '#^/old/(?P<catdir>[a-z]+)/(?P<page>\d+)\.html$#u';

        $tokens = $compiler->matchRegex($regex, 'old/news/2.html');
        self::assertSame(['catdir' => 'news', 'page' => '2'], $tokens);

        $tokens2 = $compiler->matchRegex($regex, '/old/news/2.html');
        self::assertSame($tokens, $tokens2);
    }

    public function testMatchRegexAppliesConstraintsAndRejectsInvalid(): void
    {
        $compiler = new Compiler('.html');
        $regex    = '#^/old/(?P<catdir>[a-z]+)/(?P<page>\d+)\.html$#u';

        self::assertNull($compiler->matchRegex($regex, 'old/news/0.html', ['page' => '[1-9]\d*']));
        self::assertNotNull($compiler->matchRegex($regex, 'old/news/2.html', ['page' => '[1-9]\d*']));
        self::assertNull($compiler->matchRegex($regex, 'old/news/abc.html'));
        self::assertNull($compiler->matchRegex('#([invalid#', 'old/news/2.html'));
    }

    public function testCustomTokenRegexWithHashDoesNotBreakCompiler(): void
    {
        \wise\url\core\Token::reset();
        \wise\url\core\Token::register('hashy', '[A-Z#]+');

        try {
            $compiler = new Compiler('.html');
            $tokens   = $compiler->match('/{hashy}.html', 'ABC.html');
            self::assertSame(['hashy' => 'ABC'], $tokens);
        } finally {
            \wise\url\core\Token::reset();
        }
    }
}
