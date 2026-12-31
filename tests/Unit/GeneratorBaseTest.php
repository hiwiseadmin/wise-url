<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\RuleParser;
use wise\url\core\Scheme;
use wise\url\http\EntityRegistry;
use wise\url\http\Generator;
use wise\url\storage\repository\SchemeRepository;

final class GeneratorBaseTest extends TestCase
{
    public function testEmptyBaseOutputsPathOnlyWithoutDoubleSlash(): void
    {
        $generator = $this->generator(null);

        $to = $generator->to('content', ['id' => 1, 'slug' => 'hello']);

        self::assertSame('cms/content/detail?slug=hello', $to);
        self::assertStringNotContainsString('//', $to);
    }

    public function testBaseIsPrependedExactlyOnce(): void
    {
        $generator = $this->generator(null)->withBase('https://a.com/');

        $to = $generator->to('content', ['id' => 1, 'slug' => 'hello']);

        self::assertSame('https://a.com/cms/content/detail?slug=hello', $to);
    }

    public function testPathKeepsContextPrefix(): void
    {
        $generator = $this->generator($this->scheme());

        self::assertSame(
            'cms/article/news/hello.html',
            $generator->path('content', ['id' => 1, 'slug' => 'hello', 'catdir' => 'news'])
        );
    }

    public function testAbsoluteUrlKeepsContextPrefix(): void
    {
        $generator = $this->generator($this->scheme())->withBase('https://a.com');

        self::assertSame(
            'https://a.com/cms/article/news/hello.html',
            $generator->to('content', ['id' => 1, 'slug' => 'hello', 'catdir' => 'news'])
        );
    }

    public function testPaginationPathUsesArchiveVariant(): void
    {
        $preset = [
            'label'   => 'test',
            'mode'    => 'tracked',
            'suffix'  => '.html',
            'version' => '1.0',
            'rules'   => [
                'category' => '/category/{catdir}/|/category/{catdir}/list_{page}.html',
            ],
        ];
        $scheme = Scheme::fromPreset($preset, 'system.html', '/', new RuleParser());

        $repository = $this->createMock(SchemeRepository::class);
        $repository->method('activeByPrefix')->willReturn($scheme);

        $generator = new Generator($repository, new EntityRegistry(), [], 1, '/');

        self::assertSame(
            'category/news/list___PAGE__.html',
            $generator->paginationPath('category', ['id' => 1, 'alias' => 'news', 'catdir' => 'news'], '__PAGE__')
        );

        self::assertNull($generator->paginationPath('content', ['id' => 1, 'slug' => 'hello']));
    }

    public function testWithContextResetsBaseWhenGiven(): void
    {
        $generator = $this->generator($this->scheme())->withBase('https://a.com');
        $next      = $generator->withContext(1, '/cms/', 'http://b.com/');

        self::assertSame('http://b.com/cms/article/news/hello.html', $next->to(
            'content',
            ['id' => 1, 'slug' => 'hello', 'catdir' => 'news']
        ));
    }

    public function testGenerateSelectsHighestPriorityRenderableRule(): void
    {
        $scheme = Scheme::fromPreset([
            'label'  => 'test',
            'mode'   => 'tracked',
            'suffix' => '.html',
            'rules'  => [
                ['type' => 'page', 'pattern' => '/old/{alias}.html', 'priority' => 10],
                ['type' => 'page', 'pattern' => '/{alias}.html', 'priority' => 20],
                ['type' => 'page', 'pattern' => '/disabled/{alias}.html', 'priority' => 99, 'generate' => false],
                ['type' => 'go', 'kind' => 'redirect', 'pattern' => '/go/{slug}', 'target' => '/x/{slug}', 'priority' => 100],
                ['type' => 'promo', 'kind' => 'handler', 'pattern' => '/promo/{slug}.html', 'priority' => 50],
            ],
        ], 'test.priority', '/', new RuleParser());

        $repository = $this->createMock(SchemeRepository::class);
        $repository->method('activeByPrefix')->willReturn($scheme);
        $generator = new Generator($repository, new EntityRegistry(), [], 0, '/');

        self::assertSame('about.html', $generator->path('page', ['alias' => 'about']));
        self::assertSame('/?id=1', $generator->path('go', ['id' => 1]));
        self::assertSame('/?id=1', $generator->path('promo', ['id' => 1]));
    }

    public function testGenerateFallsThroughWhenHigherPriorityRuleCannotRender(): void
    {
        $scheme = Scheme::fromPreset([
            'label'  => 'test',
            'mode'   => 'tracked',
            'suffix' => '.html',
            'rules'  => [
                ['type' => 'content', 'pattern' => '/nested/{catdir}/{slug}.html', 'priority' => 30],
                ['type' => 'content', 'pattern' => '/{slug}.html', 'priority' => 10],
            ],
        ], 'test.fallback', '/', new RuleParser());

        $repository = $this->createMock(SchemeRepository::class);
        $repository->method('activeByPrefix')->willReturn($scheme);
        $generator = new Generator($repository, new EntityRegistry(), [], 0, '/');

        self::assertSame('hello.html', $generator->path('content', ['catdir' => '', 'slug' => 'hello']));
        self::assertSame('nested/news/hello.html', $generator->path('content', ['catdir' => 'news', 'slug' => 'hello']));
    }

    public function testCatdirEmptyFallsBackToQueryString(): void
    {
        $scheme = Scheme::fromPreset([
            'label'  => 'test',
            'mode'   => 'tracked',
            'suffix' => '.html',
            'rules'  => [
                ['type' => 'content', 'pattern' => '/{catdir}/{slug}.html'],
            ],
        ], 'test.catdir', '/', new RuleParser());

        $repository = $this->createMock(SchemeRepository::class);
        $repository->method('activeByPrefix')->willReturn($scheme);
        $generator = new Generator(
            $repository,
            new EntityRegistry(),
            ['content' => 'plugin/wisecms/content/detail'],
            0,
            '/'
        );

        self::assertSame(
            'plugin/wisecms/content/detail?slug=hello',
            $generator->path('content', ['catdir' => '', 'slug' => 'hello'])
        );
        self::assertSame(
            'news/hello.html',
            $generator->path('content', ['catdir' => 'news', 'slug' => 'hello'])
        );
    }

    public function testArbitraryPrefixAndSuffixPatterns(): void
    {
        $scheme = Scheme::fromPreset([
            'label'  => 'test',
            'mode'   => 'tracked',
            'suffix' => '.html',
            'rules'  => [
                ['type' => 'page', 'pattern' => '/p-{id}.shtm'],
                ['type' => 'content', 'pattern' => '/{catdir}/{slug}.shtml'],
            ],
        ], 'test.literal', '/', new RuleParser());

        $repository = $this->createMock(SchemeRepository::class);
        $repository->method('activeByPrefix')->willReturn($scheme);
        $generator = new Generator($repository, new EntityRegistry(), [], 0, '/');

        self::assertSame('p-7.shtm', $generator->path('page', ['id' => 7]));
        self::assertSame('news/hello.shtml', $generator->path('content', ['catdir' => 'news', 'slug' => 'hello']));
    }

    public function testPaginationUsesHighestPriorityArchiveGenerateRule(): void
    {
        $scheme = Scheme::fromPreset([
            'label'  => 'test',
            'mode'   => 'tracked',
            'suffix' => '.html',
            'rules'  => [
                ['type' => 'category', 'variant' => 'archive', 'pattern' => '/old/{catdir}/list_{page}.html', 'priority' => 10],
                ['type' => 'category', 'variant' => 'archive', 'pattern' => '/{catdir}/page/{page}/', 'priority' => 20],
                ['type' => 'category', 'variant' => 'archive', 'pattern' => '/disabled/{catdir}/{page}.html', 'priority' => 99, 'generate' => false],
                ['type' => 'category', 'variant' => 'list', 'pattern' => '/{catdir}/', 'priority' => 5],
            ],
        ], 'test.page', '/', new RuleParser());

        $repository = $this->createMock(SchemeRepository::class);
        $repository->method('activeByPrefix')->willReturn($scheme);
        $generator = new Generator($repository, new EntityRegistry(), [], 0, '/');

        self::assertSame('news/page/__PAGE__', $generator->paginationPath('category', ['catdir' => 'news']));
        self::assertNull($generator->paginationPath('category', ['catdir' => '']));
    }

    /**
     * @param Scheme|null $scheme null 时走查询串兜底
     */
    private function generator(?Scheme $scheme): Generator
    {
        $repository = $this->createMock(SchemeRepository::class);
        $repository->method('activeByPrefix')->willReturn($scheme);

        return new Generator(
            $repository,
            new EntityRegistry(),
            ['content' => 'cms/content/detail'],
            1,
            '/cms/',
        );
    }

    private function scheme(): Scheme
    {
        return Scheme::fromPreset(
            [
                'label'   => 'test',
                'mode'    => 'tracked',
                'suffix'  => '.html',
                'version' => '1.0',
                'rules'   => ['content' => '/article/{catdir}/{slug}.html'],
            ],
            'system.html',
            '/cms/',
            new RuleParser()
        );
    }
}
