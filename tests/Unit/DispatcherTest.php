<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\RuleParser;
use wise\url\core\Scheme;
use wise\url\core\Space;
use wise\url\http\Dispatcher;
use wise\url\http\EntityProviderInterface;
use wise\url\http\EntityRegistry;
use wise\url\http\HandlerRegistry;
use wise\url\http\SpaceDispatcher;
use wise\url\storage\repository\AliasRepository;
use wise\url\storage\repository\RedirectRepository;
use wise\url\storage\repository\SchemeRepository;

final class DispatcherTest extends TestCase
{
    public function testPriorityOrderDeterminesWinner(): void
    {
        $scheme = $this->scheme([
            ['type' => 'content', 'pattern' => '/{catdir}/{slug}.html', 'priority' => 10],
            ['type' => 'page', 'pattern' => '/{catdir}/{slug}.html', 'priority' => 20],
        ], [
            'content' => fn (): ?array => ['id' => 1],
            'page'    => fn (): ?array => ['id' => 2],
        ]);

        $dispatcher = $this->dispatcher($scheme);
        $result     = $dispatcher->resolve('/news/hello.html', 1, '', 'app');

        self::assertSame('page', $result->type);
        self::assertSame(2, $result->id);

        $scheme2 = $this->scheme([
            ['type' => 'content', 'pattern' => '/{catdir}/{slug}.html', 'priority' => 30],
            ['type' => 'page', 'pattern' => '/{catdir}/{slug}.html', 'priority' => 20],
        ], [
            'content' => fn (): ?array => ['id' => 1],
            'page'    => fn (): ?array => ['id' => 2],
        ]);

        $result2 = $this->dispatcher($scheme2)->resolve('/news/hello.html', 1, '', 'app');
        self::assertSame('content', $result2->type);
        self::assertSame(1, $result2->id);
    }

    public function testConstraintMissFallsThroughToNextRule(): void
    {
        $scheme = $this->scheme([
            [
                'type'        => 'content',
                'pattern'     => '/{catdir}/{slug}.html',
                'priority'    => 20,
                'constraints' => ['slug' => '[a-z]+'],
            ],
            ['type' => 'category', 'pattern' => '/{catdir}/', 'priority' => 10],
        ], [
            'content'  => fn (): ?array => ['id' => 5],
            'category' => fn (): ?array => ['id' => 9],
        ]);

        $dispatcher = $this->dispatcher($scheme);
        $result     = $dispatcher->resolve('/news/123.html', 1, '', 'app');

        self::assertSame('category', $result->type);
        self::assertSame(9, $result->id);

        $outcomes = array_column($dispatcher->trace(), 'outcome');
        self::assertContains('constraint_miss', $outcomes);
        self::assertSame('matched', $outcomes[count($outcomes) - 1]);
    }

    public function testStopTerminatesWithoutFallingThrough(): void
    {
        $scheme = $this->scheme([
            ['type' => 'page', 'pattern' => '/x/{slug}.html', 'priority' => 20, 'stop' => true],
            ['type' => 'content', 'pattern' => '/x/{slug}.html', 'priority' => 10],
        ], [
            'page'    => fn (): ?array => null,
            'content' => fn (): ?array => ['id' => 5],
        ]);

        $dispatcher = $this->dispatcher($scheme);
        $result     = $dispatcher->resolve('/x/foo.html', 1, '', 'app');

        self::assertSame(404, $result->status);
        self::assertSame('stop', $dispatcher->trace()[0]['outcome']);
        self::assertCount(1, $dispatcher->trace());
    }

    public function testRedirectRuleRendersAndKeepsQuery(): void
    {
        $scheme = $this->scheme([
            [
                'type'       => 'go',
                'kind'       => 'redirect',
                'pattern'    => '/go/{slug}',
                'target'     => '/new/{slug}.html',
                'status_code' => 302,
                'keep_query' => true,
                'priority'   => 20,
            ],
        ], []);

        $dispatcher = $this->dispatcher($scheme);
        $result     = $dispatcher->resolve('/go/hello', 1, '', 'app', 'ref=1');

        self::assertTrue($result->isRedirect());
        self::assertSame('/new/hello.html?ref=1', $result->redirect);
        self::assertSame(302, $result->status);

        $entry = $dispatcher->trace()[0];
        self::assertSame('redirect', $entry['outcome']);
        self::assertSame('/new/hello.html?ref=1', $entry['target']);
        self::assertSame(302, $entry['status']);
    }

    public function testSelfLoopRedirectIsSkippedAndFallsThrough(): void
    {
        $scheme = $this->scheme([
            [
                'type'     => 'loop',
                'kind'     => 'redirect',
                'pattern'  => '/{slug}.html',
                'target'   => '/{slug}.html',
                'priority' => 30,
            ],
            ['type' => 'page', 'pattern' => '/{slug}.html', 'priority' => 10],
        ], [
            'page' => fn (): ?array => ['id' => 3],
        ]);

        $dispatcher = $this->dispatcher($scheme);
        $result     = $dispatcher->resolve('/x.html', 1, '', 'app');

        self::assertSame(200, $result->status);
        self::assertSame('page', $result->type);
        self::assertSame(3, $result->id);
        self::assertSame('self_loop', $dispatcher->trace()[0]['outcome']);
    }

    public function testHandlerRuleReturnsTokens(): void
    {
        $scheme = $this->scheme([
            [
                'type'     => 'promo',
                'kind'     => 'handler',
                'pattern'  => '/promo/{alias}.html',
                'priority' => 20,
            ],
        ], []);

        $dispatcher = $this->dispatcher($scheme);
        $result     = $dispatcher->resolve('/promo/abc.html', 1, '', 'app');

        self::assertSame(200, $result->status);
        self::assertSame('promo', $result->type);
        self::assertTrue($result->isHandler());
        self::assertSame(['alias' => 'abc'], $result->tokens);
        self::assertSame('handler', $dispatcher->trace()[0]['outcome']);

        $handlers = new HandlerRegistry();
        $handlers->handler('promo', 'Promo@show', 'app');
        $space  = new Space(1, '', '/', 1, 'app');
        $action = (new SpaceDispatcher($dispatcher, $handlers))->dispatch($space, 'promo/abc.html', 1);

        self::assertTrue($action->isFound());
        self::assertSame('Promo@show', $action->handler);
        self::assertSame(['alias' => 'abc'], $action->params['tokens'] ?? null);
    }

    public function testRegexRuleMatchesWithNamedGroupsAndPage(): void
    {
        $scheme = $this->scheme([
            [
                'type'     => 'category',
                'kind'     => 'entity',
                'regex'    => '#^/old/(?P<catdir>[a-z]+)/(?P<page>\d+)\.html$#u',
                'priority' => 20,
            ],
        ], [
            'category' => fn (): ?array => ['id' => 8],
        ]);

        $dispatcher = $this->dispatcher($scheme);
        $result     = $dispatcher->resolve('/old/news/2.html', 1, '', 'app');

        self::assertSame(200, $result->status);
        self::assertSame('category', $result->type);
        self::assertSame(8, $result->id);
        self::assertSame(2, $result->page);
        self::assertSame('matched', $dispatcher->trace()[0]['outcome']);
    }

    public function testTraceCallbackReceivesSameEntriesAsTrace(): void
    {
        $scheme = $this->scheme([
            ['type' => 'page', 'pattern' => '/{alias}.html'],
        ], [
            'page' => fn (): ?array => ['id' => 4],
        ]);

        $captured   = [];
        $dispatcher = $this->dispatcher($scheme);
        $result     = $dispatcher->resolve('/about.html', 1, '', 'app', '', static function (array $entry) use (&$captured): void {
            $captured[] = $entry;
        });

        self::assertSame(200, $result->status);
        self::assertSame($captured, $dispatcher->trace());
        self::assertSame('matched', $captured[0]['outcome']);
        self::assertSame(4, $captured[0]['entity_id']);
    }

    public function testActiveRuleTypesIncludesHandlerTypesNotRedirect(): void
    {
        $scheme = $this->scheme([
            ['type' => 'content', 'pattern' => '/{catdir}/{slug}.html'],
            ['type' => 'promo', 'kind' => 'handler', 'pattern' => '/promo/{slug}.html'],
            ['type' => 'go', 'kind' => 'redirect', 'pattern' => '/go/{slug}', 'target' => '/{slug}'],
        ], [
            'content' => fn (): ?array => ['id' => 1],
        ]);

        $dispatcher = $this->dispatcher($scheme);

        self::assertSame(['content', 'promo'], $dispatcher->activeRuleTypes(1, '/', ''));
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     * @param array<string, callable>          $providers type => resolver closure
     */
    private function scheme(array $rules, array $providers): Scheme
    {
        $scheme = Scheme::fromPreset([
            'label'  => 'test',
            'mode'   => Scheme::MODE_TRACKED,
            'suffix' => '.html',
            'rules'  => $rules,
        ], 'test.dispatcher', '/', new RuleParser());

        $this->providers = $providers;

        return $scheme;
    }

    /** @var array<string, callable> */
    private array $providers = [];

    private function dispatcher(Scheme $scheme): Dispatcher
    {
        $schemes = $this->createMock(SchemeRepository::class);
        $schemes->method('allPrefixes')->willReturn([['prefix' => '/']]);
        $schemes->method('activeByPrefix')->willReturn($scheme);

        $aliases = $this->createMock(AliasRepository::class);
        $aliases->method('findAlias')->willReturn(null);
        $aliases->method('findCurrent')->willReturn(null);
        $aliases->method('findHistory')->willReturn(null);

        $redirects = $this->createMock(RedirectRepository::class);
        $redirects->method('match')->willReturn(null);

        $registry = new EntityRegistry();
        foreach ($this->providers as $type => $resolver) {
            $registry->register($this->provider($type, $resolver), 'app');
        }

        return new Dispatcher($schemes, $aliases, $redirects, $registry);
    }

    private function provider(string $type, callable $resolver): EntityProviderInterface
    {
        return new class($type, $resolver) implements EntityProviderInterface {
            public function __construct(private string $type, private $resolver)
            {
            }

            public function type(): string
            {
                return $this->type;
            }

            public function tokens($entity): array
            {
                return (array) $entity;
            }

            public function resolve(array $tokens, int $siteId = 0): ?array
            {
                return ($this->resolver)($tokens, $siteId);
            }

            public function find(int $id)
            {
                return null;
            }

            public function paginated(): bool
            {
                return in_array($this->type, ['category', 'tag'], true);
            }

            public function ids(): iterable
            {
                return [];
            }

            public function count(): int
            {
                return 0;
            }
        };
    }
}
