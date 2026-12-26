<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\Compiler;
use wise\url\core\Template;

final class TemplateTest extends TestCase
{
    public function testRenderBasic(): void
    {
        $template = new Template('.html');

        self::assertSame(
            'article/news/hello.html',
            $template->render('/article/{catdir}/{slug}.html', [
                'catdir' => 'news',
                'slug'   => 'hello',
            ])
        );
    }

    /**
     * 回归：token 值必须段内编码，且「生成 → 反解」可还原原文
     *
     * 不编码时 '?' / '#' 会被 Normalizer::path 当作查询串/锚点静默截断
     * （/article/a?b.html → /article/a），含空格/中文则产生非规范 URL。
     */
    public function testRenderEncodesTokensAndRoundTrips(): void
    {
        $template = new Template('.html');
        $compiler = new Compiler('.html');
        $pattern  = '/article/{catdir}/{slug}.html';
        $tokens   = ['catdir' => '新闻/热点', 'slug' => 'a b?c#d'];

        $path = $template->render($pattern, $tokens);

        self::assertStringNotContainsString('?', $path);
        self::assertStringNotContainsString('#', $path);
        self::assertStringContainsString('%3F', $path);

        self::assertSame($tokens, $compiler->match($pattern, $path));
    }

    public function testCatdirEmptyFoldsSlash(): void
    {
        $template = new Template('.html');

        self::assertSame(
            'article/hello.html',
            $template->render('/article/{catdir}/{slug}.html', [
                'catdir' => '',
                'slug'   => 'hello',
            ])
        );
    }

    public function testMonthPadded(): void
    {
        $template = new Template('.html');

        self::assertSame(
            'archive/2026/05/9.html',
            $template->render('/archive/{year}/{month}/{id}.html', [
                'year'  => '2026',
                'month' => '5',
                'id'    => '9',
            ])
        );
    }

    public function testSuffixPlaceholder(): void
    {
        $template = new Template('.htm');

        self::assertSame(
            'news/1.htm',
            $template->render('/news/{id}{suffix}', ['id' => '1'])
        );
    }

    public function testRequiredTokensExcludesPageAndSuffix(): void
    {
        $template = new Template('.html');

        self::assertSame(
            ['catdir', 'slug'],
            $template->requiredTokens('/{catdir}/{slug}{suffix}?page={page}')
        );
    }

    public function testPipeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Template())->render('/a/|/a/list_{page}.html', []);
    }
}
