<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\http\EntityProviderInterface;
use wise\url\http\EntityRegistry;

final class EntityRegistryTest extends TestCase
{
    public function testRegisterAndGetByType(): void
    {
        $registry = new EntityRegistry();
        $registry->register($this->provider('content'));

        self::assertSame('content', $registry->get('content')?->type());
        self::assertNull($registry->get('missing'));
        self::assertTrue($registry->has('content'));
        self::assertFalse($registry->has('missing'));
    }

    /**
     * 核心缺陷回归：同一 type 在不同 app 下注册互不覆盖，
     * 后 boot() 的插件不再抢走先注册插件同 type 的 provider。
     */
    public function testSameTypeAcrossAppsDoesNotOverride(): void
    {
        $registry = new EntityRegistry();
        $cms      = $this->provider('category');
        $docs     = $this->provider('category');

        $registry->register($cms, 'wisecms');
        $registry->register($docs, 'wisedocs');

        self::assertSame($cms, $registry->get('category', 'wisecms'));
        self::assertSame($docs, $registry->get('category', 'wisedocs'));
        self::assertNotSame($cms, $docs);
    }

    /**
     * app 专属优先于全局，其它 app 回落全局注册（向后兼容旧调用）
     */
    public function testAppScopedProviderOverridesGlobal(): void
    {
        $registry = new EntityRegistry();
        $global   = $this->provider('doc');
        $docs     = $this->provider('doc');

        $registry->register($global);
        $registry->register($docs, 'wisedocs');

        self::assertSame($docs, $registry->get('doc', 'wisedocs'));
        self::assertSame($global, $registry->get('doc', 'wisecms'));
        self::assertSame($global, $registry->get('doc'));
    }

    public function testAllFiltersByApp(): void
    {
        $registry = new EntityRegistry();
        $global   = $this->provider('page');
        $cms      = $this->provider('category');
        $docs     = $this->provider('doc');

        $registry->register($global);
        $registry->register($cms, 'wisecms');
        $registry->register($docs, 'wisedocs');

        $cmsProviders = $registry->all('wisecms');
        self::assertArrayHasKey('page', $cmsProviders);
        self::assertArrayHasKey('category', $cmsProviders);
        self::assertArrayNotHasKey('doc', $cmsProviders);

        $docsProviders = $registry->all('wisedocs');
        self::assertArrayHasKey('page', $docsProviders);
        self::assertArrayHasKey('doc', $docsProviders);
        self::assertArrayNotHasKey('category', $docsProviders);

        $all = $registry->all();
        self::assertArrayHasKey('page', $all);
        self::assertArrayHasKey('category', $all);
        self::assertArrayHasKey('doc', $all);
    }

    public function testClear(): void
    {
        $registry = new EntityRegistry();
        $registry->register($this->provider('content'));
        $registry->register($this->provider('doc'), 'wisedocs');

        $registry->clear();

        self::assertNull($registry->get('content'));
        self::assertNull($registry->get('doc', 'wisedocs'));
        self::assertSame([], $registry->all());
    }

    private function provider(string $type): EntityProviderInterface
    {
        return new class($type) implements EntityProviderInterface {
            public function __construct(private string $type)
            {
            }

            public function type(): string
            {
                return $this->type;
            }

            public function tokens($entity): array
            {
                return [];
            }

            public function resolve(array $tokens, int $siteId = 0): ?array
            {
                return null;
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
