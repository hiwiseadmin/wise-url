<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\MenuProvider;

final class MenuProviderTest extends TestCase
{
    public function testIdent(): void
    {
        self::assertSame('wise-url', (new MenuProvider())->ident());
    }

    public function testMenuPointsAtConsoleAndDeclaresPermissions(): void
    {
        $items = (new MenuProvider())->items();

        self::assertCount(1, $items);

        $menu = $items[0];
        self::assertSame('/admin/url/space/index', $menu['path']);
        self::assertSame('menu', $menu['type']);
        self::assertNotEmpty($menu['child']);

        $paths = [];
        foreach ($menu['child'] as $child) {
            self::assertSame('button', $child['type']);
            self::assertStringStartsWith('/admin/url/space/', $child['path']);
            $paths[] = $child['path'];
        }

        self::assertSame($paths, array_values(array_unique($paths)), '权限路径不能重复');
    }

    public function testMenuBelongsToPluginContainer(): void
    {
        $containers = (new MenuProvider())->containers();

        self::assertNotEmpty($containers);
        self::assertSame('plugin', $containers[0]['key']);
    }
}
