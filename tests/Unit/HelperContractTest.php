<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\http\EntityProviderInterface;
use wise\url\http\SiteScopedEntityProviderInterface;
use wise\url\Url;

require_once __DIR__ . '/../../src/helper.php';

/**
 * helper 与站点级实体契约的最小护栏
 */
final class HelperContractTest extends TestCase
{
    protected function setUp(): void
    {
        Url::reset();
        Url::boot([]);
    }

    public function testSiteScopedProviderIsAnEntityProvider(): void
    {
        $provider = new DummySiteScopedProvider();

        self::assertInstanceOf(EntityProviderInterface::class, $provider);
        self::assertInstanceOf(SiteScopedEntityProviderInterface::class, $provider);
    }

    public function testUrlSchemeDefaultsToHttps(): void
    {
        self::assertSame('https', wise_url_scheme());
    }

    public function testSpaceRefRejectsInvalidContextWithoutDatabase(): void
    {
        self::assertNull(wise_url_space_ref('', 1));
        self::assertNull(wise_url_space_ref('wisedocs', -1));
        self::assertNull(wise_url_context_for('wisedocs', -1));
    }

    public function testEntryWithExplicitRefComposesPrefixAndBase(): void
    {
        $ref = [
            'app'     => 'wisedocs',
            'site_id' => 2,
            'prefix'  => '/docs/framework/',
            'host'    => 'docs.example.com',
            'base'    => 'https://docs.example.com',
        ];

        self::assertSame(
            '/docs/framework/overview.html',
            wise_url_entry('overview.html', [], '', $ref, false)
        );
        self::assertSame(
            'https://docs.example.com/docs/framework/overview.html',
            wise_url_entry('overview.html', [], '', $ref, true)
        );
    }

    public function testEntryWithInvalidBusinessRefReturnsEmpty(): void
    {
        self::assertSame(
            '',
            wise_url_entry('overview.html', [], '', ['app' => 'wisedocs', 'site_id' => -1], false)
        );
    }
}

/**
 * 验证 SiteScopedEntityProviderInterface 可被正常实现
 */
final class DummySiteScopedProvider implements SiteScopedEntityProviderInterface
{
    public function type(): string
    {
        return 'doc';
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

    public function idsForSite(int $siteId): iterable
    {
        return [];
    }

    public function countForSite(int $siteId): int
    {
        return 0;
    }
}
