<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\Preset;
use wise\url\core\Rule;
use wise\url\core\RuleParser;
use wise\url\core\Scheme;
use wise\url\core\Token;
use wise\url\core\UrlContext;
use wise\url\exception\UrlException;
use wise\url\http\EntityProviderInterface;
use wise\url\http\EntityRegistry;
use wise\url\service\SchemeService;
use wise\url\storage\repository\SchemeRepository;

final class SchemeServiceRuleTest extends TestCase
{
    protected function setUp(): void
    {
        Token::reset();
    }

    protected function tearDown(): void
    {
        Token::reset();
    }

    public function testLegacyRulesValidateWithoutErrorsOrWarnings(): void
    {
        $report = $this->service()->validateRules($this->ctx(), [
            'content'  => '/article/{catdir}/{slug}.html',
            'page'     => '/page/{alias}.html',
            'category' => '/category/{catdir}/|/category/{catdir}/list_{page}.html',
            'tag'      => '/tag/{alias}/|/tag/{alias}/list_{page}.html',
        ]);

        self::assertSame([], $report['errors']);
        self::assertSame([], $report['warnings']);
        self::assertIsArray($report['details']);
    }

    public function testRichRulesValidateAndRoundTrip(): void
    {
        $report = $this->service()->validateRules($this->ctx(), [
            [
                'type'        => 'content',
                'pattern'     => '/a/{catdir}/{slug}.html',
                'constraints' => ['slug' => '[a-z0-9-]+'],
                'priority'    => 20,
            ],
            ['type' => 'page', 'pattern' => '/p/{alias}.html', 'priority' => 10],
            ['type' => 'category', 'variant' => 'list', 'pattern' => '/c/{catdir}/', 'priority' => 5],
            ['type' => 'category', 'variant' => 'archive', 'pattern' => '/c/{catdir}/page/{page}/', 'priority' => 5],
        ]);

        self::assertSame([], $report['errors']);
        self::assertSame([], $report['warnings']);
    }

    public function testMixedFormatsAndConstraintsJsonNormalization(): void
    {
        $mixed = $this->service()->validateRules($this->ctx(), [
            ['type' => 'page', 'pattern' => '/p/{alias}.html'],
            'content' => '/a/{catdir}/{slug}.html',
        ]);
        self::assertSame([], $mixed['errors']);
        self::assertSame([], $mixed['warnings']);

        $redirect = $this->service()->validateRules($this->ctx(), [
            [
                'type'        => 'go',
                'kind'        => 'redirect',
                'pattern'     => '/go/{slug}',
                'target'      => '/new/{slug}.html',
                'generate'    => true,
                'constraints' => '{"slug":"[a-z-]+"}',
            ],
        ]);
        self::assertSame([], $redirect['errors']);
        self::assertStringContainsString('已强制 generate=false', implode("\n", $redirect['warnings']));
    }

    public function testOverlapPolicyWarnErrorOff(): void
    {
        $rules = [
            ['type' => 'page', 'pattern' => '/{alias}.html'],
            ['type' => 'category', 'pattern' => '/{catdir}/'],
        ];

        $warn = $this->service()->validateRules($this->ctx(), $rules);
        self::assertSame([], $warn['errors']);
        self::assertNotEmpty($warn['warnings']);
        self::assertStringContainsString('规则形状交叠', implode("\n", $warn['warnings']));
        self::assertStringContainsString('priority', implode("\n", $warn['warnings']));

        $error = $this->service(['shape' => ['overlap_policy' => 'error']])->validateRules($this->ctx(), $rules);
        self::assertNotEmpty($error['errors']);
        self::assertStringContainsString('规则形状交叠', implode("\n", $error['errors']));

        $off = $this->service(['shape' => ['overlap_policy' => 'off']])->validateRules($this->ctx(), $rules);
        self::assertSame([], $off['errors']);
        self::assertSame([], $off['warnings']);
    }

    public function testDuplicatePatternSamePriorityErrorAndShadowWarning(): void
    {
        $dup = $this->service()->validateRules($this->ctx(), [
            ['type' => 'page', 'pattern' => '/{alias}.html', 'priority' => 10],
            ['type' => 'page', 'pattern' => '/{alias}.html', 'priority' => 10],
        ]);
        self::assertStringContainsString('重复规则模板', implode("\n", $dup['errors']));

        $shadow = $this->service()->validateRules($this->ctx(), [
            ['type' => 'page', 'pattern' => '/{alias}.html', 'priority' => 10],
            ['type' => 'page', 'pattern' => '/{alias}.html', 'priority' => 5],
        ]);
        self::assertSame([], $shadow['errors']);
        self::assertStringContainsString('完全遮蔽', implode("\n", $shadow['warnings']));
    }

    public function testSameSegmentConstraintsValidation(): void
    {
        $ok = $this->service()->validateRules($this->ctx(), [
            ['type' => 'content', 'pattern' => '/x/{catid}-{id}.html'],
        ]);
        self::assertSame([], $ok['errors']);

        $bad = $this->service()->validateRules($this->ctx(), [
            ['type' => 'content', 'pattern' => '/x/{catdir}-{id}.html'],
        ]);
        self::assertStringContainsString('无法可靠区分', implode("\n", $bad['errors']));

        $fixed = $this->service()->validateRules($this->ctx(), [
            [
                'type'        => 'content',
                'pattern'     => '/x/{catdir}-{id}.html',
                'constraints' => ['catdir' => '[^-]+'],
            ],
        ]);
        self::assertSame([], $fixed['errors']);
    }

    public function testRegexRuleValidation(): void
    {
        $valid = $this->service()->validateRules($this->ctx(), [
            [
                'type'  => 'category',
                'kind'  => 'handler',
                'regex' => '#^/old/(?P<catdir>[a-z]+)/(?P<page>\d+)\.html$#u',
            ],
        ]);
        self::assertSame([], $valid['errors']);
        self::assertStringContainsString('跳过静态形状互判', implode("\n", $valid['warnings']));

        $unanchored = $this->service()->validateRules($this->ctx(), [
            ['type' => 'category', 'kind' => 'handler', 'regex' => '#/old/(?P<catdir>[a-z]+)#'],
        ]);
        self::assertStringContainsString('锚定', implode("\n", $unanchored['errors']));

        $invalid = $this->service()->validateRules($this->ctx(), [
            ['type' => 'category', 'kind' => 'handler', 'regex' => '#^([invalid#'],
        ]);
        self::assertStringContainsString('不是合法的 PCRE', implode("\n", $invalid['errors']));

        $unknownGroup = $this->service()->validateRules($this->ctx(), [
            ['type' => 'category', 'kind' => 'handler', 'regex' => '#^/a/(?P<nope>[a-z]+)$#u'],
        ]);
        self::assertStringContainsString('命名组', implode("\n", $unknownGroup['errors']));

        $constraintMissing = $this->service()->validateRules($this->ctx(), [
            [
                'type'        => 'category',
                'kind'        => 'handler',
                'regex'       => '#^/a/(?P<slug>[a-z]+)$#u',
                'constraints' => ['page' => '\d+'],
            ],
        ]);
        self::assertStringContainsString('未捕获', implode("\n", $constraintMissing['errors']));
    }

    public function testPatternWithRegexRequiresRegexCapturesAllPatternTokens(): void
    {
        $missing = $this->service()->validateRules($this->ctx(), [
            [
                'type'    => 'content',
                'kind'    => 'entity',
                'pattern' => '/old/{catdir}/{slug}.html',
                'regex'   => '#^/old/(?P<catdir>[a-z]+)/(?P<slug>[a-z]+)\.html$#u',
            ],
        ]);
        self::assertSame([], $missing['errors']);

        $incomplete = $this->service()->validateRules($this->ctx(), [
            [
                'type'    => 'content',
                'kind'    => 'entity',
                'pattern' => '/old/{catdir}/{slug}.html',
                'regex'   => '#^/old/(?P<catdir>[a-z]+)/[a-z]+\.html$#u',
            ],
        ]);
        self::assertStringContainsString('regex 未捕获模板中的 token {slug}', implode("\n", $incomplete['errors']));
    }

    public function testRedirectRuleValidation(): void
    {
        $ok = $this->service()->validateRules($this->ctx(), [
            [
                'type'        => 'go',
                'kind'        => 'redirect',
                'pattern'     => '/go/{slug}',
                'target'      => '/new/{slug}.html',
                'status_code' => 302,
                'keep_query'  => true,
            ],
        ]);
        self::assertSame([], $ok['errors']);

        $missingTarget = $this->service()->validateRules($this->ctx(), [
            ['type' => 'go', 'kind' => 'redirect', 'pattern' => '/go/{slug}'],
        ]);
        self::assertStringContainsString('必须提供 target', implode("\n", $missingTarget['errors']));

        $unsafe = $this->service()->validateRules($this->ctx(), [
            ['type' => 'go', 'kind' => 'redirect', 'pattern' => '/go/{slug}', 'target' => 'javascript:alert(1)'],
        ]);
        self::assertStringContainsString('站内路径', implode("\n", $unsafe['errors']));

        $protocolRelative = $this->service()->validateRules($this->ctx(), [
            ['type' => 'go', 'kind' => 'redirect', 'pattern' => '/go/{slug}', 'target' => '//example.com/{slug}'],
        ]);
        self::assertStringContainsString('不支持协议相对', implode("\n", $protocolRelative['errors']));

        $backslash = $this->service()->validateRules($this->ctx(), [
            ['type' => 'go', 'kind' => 'redirect', 'pattern' => '/go/{slug}', 'target' => '/\\example.com/{slug}'],
        ]);
        self::assertStringContainsString('反斜杠', implode("\n", $backslash['errors']));

        $loop = $this->service()->validateRules($this->ctx(), [
            ['type' => 'go', 'kind' => 'redirect', 'pattern' => '/go/{slug}', 'target' => '/go/{slug}'],
        ]);
        self::assertStringContainsString('循环跳转', implode("\n", $loop['errors']));

        $unknownToken = $this->service()->validateRules($this->ctx(), [
            ['type' => 'go', 'kind' => 'redirect', 'pattern' => '/go/{slug}', 'target' => '/new/{missing}.html'],
        ]);
        self::assertStringContainsString('未注册', implode("\n", $unknownToken['errors']));

        $badStatus = $this->service()->validateRules($this->ctx(), [
            [
                'type'        => 'go',
                'kind'        => 'redirect',
                'pattern'     => '/go/{slug}',
                'target'      => '/new/{slug}.html',
                'status_code' => 999,
            ],
        ]);
        self::assertStringContainsString('状态码', implode("\n", $badStatus['errors']));

        $control = $this->service()->validateRules($this->ctx(), [
            [
                'type'    => 'go',
                'kind'    => 'redirect',
                'pattern' => '/go/{slug}',
                'target'  => "/new/{slug}.html\r\nX: 1",
            ],
        ]);
        self::assertStringContainsString('控制字符', implode("\n", $control['errors']));
    }

    public function testRoundTripFailureDetected(): void
    {
        $report = $this->service()->validateRules($this->ctx(), [
            ['type' => 'content', 'pattern' => '/{slug}/{slug}.html'],
        ]);

        self::assertStringContainsString('往返失败', implode("\n", $report['errors']));
    }

    public function testCustomTokenValidation(): void
    {
        $unknown = $this->service()->validateRules($this->ctx(), [
            ['type' => 'product', 'pattern' => '/p/{sku}.html'],
        ]);
        self::assertStringContainsString('未知占位符', implode("\n", $unknown['errors']));

        \wise\url\Url::token('sku', '[A-Z0-9-]{4,20}');

        $ok = $this->service()->validateRules($this->ctx(), [
            [
                'type'        => 'product',
                'pattern'     => '/p/{sku}.html',
                'constraints' => ['sku' => '[A-Z0-9-]{4,20}'],
            ],
        ]);
        self::assertSame([], $ok['errors']);
        self::assertStringContainsString('自定义 token', implode("\n", $ok['warnings']));
    }

    public function testTestUrlReturnsResultAndTrace(): void
    {
        $scheme = Scheme::fromPreset([
            'label'  => 'test',
            'mode'   => Scheme::MODE_STATELESS,
            'suffix' => '.html',
            'rules'  => [
                ['type' => 'page', 'pattern' => '/page/{alias}.html'],
            ],
        ], 'test.testurl', '/', new RuleParser());

        $repo = $this->createMock(SchemeRepository::class);
        $repo->method('allPrefixes')->willReturn([['prefix' => '/']]);
        $repo->method('activeByPrefix')->willReturn($scheme);

        $registry = new EntityRegistry();
        $registry->register($this->provider('page', fn (): ?array => ['id' => 3]), 'app');

        $service = new SchemeService($repo, $registry, new Preset(), [
            'suffix'       => '.html',
            'token_secret' => 'test-secret',
        ]);

        $data = $service->testUrl($this->ctx('app'), '/page/features.html');

        self::assertSame('/page/features.html', $data['path']);
        self::assertSame(200, $data['result']['status']);
        self::assertSame('page', $data['result']['type']);
        self::assertSame(3, $data['result']['id']);
        self::assertTrue($data['result']['found']);
        self::assertSame('matched', $data['trace'][0]['outcome']);

        $data2 = $service->traceUrl($this->ctx('app'), 'page/features.html?x=1');
        self::assertSame($data['path'], $data2['path']);
        self::assertSame($data['result']['id'], $data2['result']['id']);
    }

    public function testAddUpdateDeleteReorderRulesViaService(): void
    {
        $scheme = $this->schemeWithRules([
            new Rule(id: 5, type: 'page', variant: 'detail', pattern: '/{alias}.html', priority: 10),
            new Rule(id: 6, type: 'content', variant: 'detail', pattern: '/{catdir}/{slug}.html', priority: 5),
        ]);

        $repo = $this->createMock(SchemeRepository::class);
        $repo->method('findForContext')->willReturn($scheme);
        $repo->expects(self::once())->method('addRule')->willReturn(99);

        $service = new SchemeService($repo, new EntityRegistry(), new Preset(), ['suffix' => '.html', 'token_secret' => 's']);
        $id = $service->addRule($this->ctx(), 1, [
            'type'     => 'go',
            'kind'     => 'redirect',
            'pattern'  => '/go/{slug}',
            'target'   => '/new/{slug}.html',
            'priority' => 50,
        ]);
        self::assertSame(99, $id);

        $repo2 = $this->createMock(SchemeRepository::class);
        $repo2->method('findForContext')->willReturn($scheme);
        $repo2->expects(self::never())->method('addRule');
        $service2 = new SchemeService($repo2, new EntityRegistry(), new Preset(), ['suffix' => '.html', 'token_secret' => 's']);

        try {
            $service2->addRule($this->ctx(), 1, ['type' => 'page', 'pattern' => '/{unknown}.html']);
            self::fail('非法规则应被拒绝');
        } catch (UrlException $e) {
            self::assertSame(UrlException::RULE_INVALID, $e->errorCode);
        }

        $repo3 = $this->createMock(SchemeRepository::class);
        $repo3->method('findForContext')->willReturn($scheme);
        $repo3->expects(self::once())->method('updateRule')->willReturn(true);
        $service3 = new SchemeService($repo3, new EntityRegistry(), new Preset(), ['suffix' => '.html', 'token_secret' => 's']);

        self::assertTrue($service3->updateRule($this->ctx(), 1, 5, ['pattern' => '/p/{alias}.html']));
        self::assertFalse($service3->updateRule($this->ctx(), 1, 999, ['pattern' => '/x/{alias}.html']));

        $repo4 = $this->createMock(SchemeRepository::class);
        $repo4->method('findForContext')->willReturn($scheme);
        $repo4->expects(self::once())->method('deleteRule')->willReturn(true);
        $service4 = new SchemeService($repo4, new EntityRegistry(), new Preset(), ['suffix' => '.html', 'token_secret' => 's']);

        self::assertTrue($service4->deleteRule($this->ctx(), 1, 6));

        $single = $this->schemeWithRules([
            new Rule(id: 5, type: 'page', variant: 'detail', pattern: '/{alias}.html'),
        ]);
        $repo5 = $this->createMock(SchemeRepository::class);
        $repo5->method('findForContext')->willReturn($single);
        $repo5->expects(self::never())->method('deleteRule');
        $service5 = new SchemeService($repo5, new EntityRegistry(), new Preset(), ['suffix' => '.html', 'token_secret' => 's']);

        try {
            $service5->deleteRule($this->ctx(), 1, 5);
            self::fail('不能删除最后一条规则');
        } catch (UrlException $e) {
            self::assertSame(UrlException::RULE_INVALID, $e->errorCode);
        }

        $repo6 = $this->createMock(SchemeRepository::class);
        $repo6->method('findForContext')->willReturn($scheme);
        $repo6->expects(self::once())->method('reorderRules');
        $service6 = new SchemeService($repo6, new EntityRegistry(), new Preset(), ['suffix' => '.html', 'token_secret' => 's']);

        try {
            $service6->reorderRules($this->ctx(), 1, [6]);
            self::fail('缺少规则 ID 应被拒绝');
        } catch (UrlException $e) {
            self::assertSame(UrlException::RULE_INVALID, $e->errorCode);
        }

        $service6->reorderRules($this->ctx(), 1, [6, 5]);
    }

    public function testCannotDisableOrDeleteLastActiveRuleAndDisabledSkippedByValidation(): void
    {
        $scheme = $this->schemeWithRules([
            new Rule(id: 5, type: 'page', variant: 'detail', pattern: '/{alias}.html', status: 1),
            new Rule(id: 6, type: 'content', variant: 'detail', pattern: '/{catdir}/{slug}.html', status: 0),
        ]);

        $repo = $this->createMock(SchemeRepository::class);
        $repo->method('findForContext')->willReturn($scheme);
        $repo->expects(self::never())->method('updateRule');
        $service = new SchemeService($repo, new EntityRegistry(), new Preset(), ['suffix' => '.html', 'token_secret' => 's']);

        try {
            $service->updateRule($this->ctx(), 1, 5, ['status' => 0]);
            self::fail('不应允许停用最后一条启用规则');
        } catch (UrlException $e) {
            self::assertSame(UrlException::RULE_INVALID, $e->errorCode);
        }

        $report = $this->service()->validateRules($this->ctx(), [
            ['id' => 1, 'type' => 'page', 'pattern' => '/{alias}.html', 'status' => 1],
            ['id' => 2, 'type' => 'page', 'pattern' => '/{unknown}.html', 'status' => 0],
        ]);
        self::assertSame([], $report['errors']);
    }

    public function testImportPresetWithRichRulesAndTokens(): void
    {
        $preset = new Preset([
            'rich' => [
                'label'  => 'rich',
                'mode'   => 'tracked',
                'suffix' => '.html',
                'tokens' => ['code' => '[a-z0-9]{4,10}'],
                'rules'  => [
                    [
                        'type'    => 'go',
                        'kind'    => 'redirect',
                        'pattern' => '/go/{code}',
                        'target'  => '/landing/{code}.html',
                    ],
                    ['type' => 'page', 'pattern' => '/{alias}.html'],
                ],
            ],
            'bad' => [
                'label' => 'bad',
                'rules' => ['content' => '/{unknown}.html'],
            ],
        ]);

        $ctx  = $this->ctx();
        $repo = $this->createMock(SchemeRepository::class);
        $repo->expects(self::once())
            ->method('importPreset')
            ->with($ctx, 'rich', self::callback(static fn (array $def): bool => isset($def['rules'])))
            ->willReturn(12);
        $service = new SchemeService($repo, new EntityRegistry(), $preset, ['suffix' => '.html', 'token_secret' => 's']);

        self::assertSame(12, $service->importPreset($ctx, 'rich'));
        self::assertTrue(Token::isCustom('code'));

        $repo2 = $this->createMock(SchemeRepository::class);
        $repo2->expects(self::never())->method('importPreset');
        $service2 = new SchemeService($repo2, new EntityRegistry(), $preset, ['suffix' => '.html', 'token_secret' => 's']);

        try {
            $service2->importPreset($ctx, 'bad');
            self::fail('非法预设应被拒绝');
        } catch (UrlException $e) {
            self::assertSame(UrlException::RULE_INVALID, $e->errorCode);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function service(array $config = []): SchemeService
    {
        $repo = $this->createMock(SchemeRepository::class);

        return new SchemeService($repo, new EntityRegistry(), new Preset(), array_merge([
            'suffix'       => '.html',
            'token_secret' => 'test-secret',
        ], $config));
    }

    private function ctx(string $app = 'app'): UrlContext
    {
        return new UrlContext($app, 1, '/');
    }

    /**
     * @param array<int, Rule> $rules
     */
    private function schemeWithRules(array $rules): Scheme
    {
        return new Scheme(
            id: 1,
            app: 'app',
            prefix: '/',
            name: 'test',
            mode: Scheme::MODE_TRACKED,
            suffix: '.html',
            rules: [],
            ruleList: $rules
        );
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
                return false;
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
