<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\Space;
use wise\url\core\SpaceValidator;

final class SpaceValidatorTest extends TestCase
{
    public function testValidSpaceHasNoErrors(): void
    {
        $result = SpaceValidator::validate(new Space(0, 'a.com', '/', 1, 'wisecms'));

        self::assertSame([], $result['errors']);
    }

    /**
     * 补充观察：app 标识格式必须与 wise_url_prefix.app（varchar 50）对齐
     *
     * 拼错（含空格/斜杠/大写）会创建出无人认领的空间，该前缀下所有 URL 静默 404。
     */
    public function testInvalidAppIdentIsRejected(): void
    {
        $result = SpaceValidator::validate(new Space(0, 'a.com', '/', 1, 'Wise CMS/1'));

        self::assertNotEmpty($result['errors']);
        self::assertStringContainsString('app', implode(' ', $result['errors']));
    }

    /**
     * 未绑定域名（host 为空）的空间会参与所有域名匹配，占用系统路径会截胡后台
     */
    public function testReservedPrefixIsRejectedWhenHostIsEmpty(): void
    {
        $result = SpaceValidator::validate(new Space(0, '', '/admin/', 1, 'wisecms'));

        self::assertNotEmpty($result['errors']);
        self::assertStringContainsString('保留路径', implode(' ', $result['errors']));
    }

    /**
     * 绑定域名后只在该域名下生效：允许使用 /admin 等保留前缀，仅给 warning
     *
     * 场景：独立后台域名（admin.a.com）由某插件承载，与主站域名互不干扰。
     */
    public function testReservedPrefixIsAllowedOnBoundHost(): void
    {
        $result = SpaceValidator::validate(new Space(0, 'a.com', '/admin/', 1, 'wisecms'));

        self::assertSame([], $result['errors'], '绑定域名的空间不应再被保留路径拦截');
        self::assertStringContainsString('保留路径', implode(' ', $result['warnings']));
    }

    public function testInvalidHostIsRejected(): void
    {
        $result = SpaceValidator::validate(new Space(0, 'bad_host!', '/', 1, 'wisecms'));

        self::assertNotEmpty($result['errors']);
        self::assertStringContainsString('域名格式不合法', implode(' ', $result['errors']));
    }

    /**
     * 同一域名只允许一个根空间：双方都占根时后者永远拿不到流量
     */
    public function testRootConflictInSameHost(): void
    {
        $occupied = [new Space(9, 'a.com', '/', 2, 'wisedocs')];
        $result   = SpaceValidator::validate(new Space(0, 'a.com', '/', 1, 'wisecms'), $occupied);

        self::assertNotEmpty($result['errors']);
        self::assertStringContainsString('根空间独占', implode(' ', $result['errors']));
    }

    /**
     * 根空间 + 其它消费方的前缀空间可共存：SpaceResolver 最长前缀优先，
     */
    public function testCrossAppPrefixUnderExistingRootIsAllowed(): void
    {
        $occupied = [new Space(9, '', '/', 1, 'wisecms')];
        $result   = SpaceValidator::validate(new Space(0, '', '/docs/', 1, 'wisedocs'), $occupied);

        self::assertSame([], $result['errors'], '官网根空间下挂 /docs 是受支持的形态');
        self::assertStringContainsString('只接管 /docs/ 前缀', implode(' ', $result['warnings']), '共存时必须提示 URL 归属');
    }

    /**
     * 反向同理：已有前缀空间时，另建一个不同 app 的根空间也不冲突
     */
    public function testRootUnderExistingCrossAppPrefixIsAllowed(): void
    {
        $occupied = [new Space(9, 'a.com', '/docs/', 2, 'wisedocs')];
        $result   = SpaceValidator::validate(new Space(0, 'a.com', '/', 1, 'wisecms'), $occupied);

        self::assertSame([], $result['errors']);
    }

    public function testSameAppCanOwnRootAndPrefixInSameHost(): void
    {
        $occupied = [new Space(9, 'a.com', '/', 1, 'wisecms')];
        $result   = SpaceValidator::validate(new Space(0, 'a.com', '/cms/', 1, 'wisecms'), $occupied);

        self::assertSame([], $result['errors']);
    }

    public function testSameHostAndPrefixIsRejected(): void
    {
        $occupied = [new Space(9, 'a.com', '/cms/', 2, 'wisedocs')];
        $result   = SpaceValidator::validate(new Space(0, 'a.com', '/cms/', 1, 'wisecms'), $occupied);

        self::assertNotEmpty($result['errors']);
        self::assertStringContainsString('已被插件', implode(' ', $result['errors']));
    }

    public function testDifferentHostsWithRootAreAllowed(): void
    {
        $occupied = [new Space(9, 'docs.a.com', '/', 2, 'wisedocs')];
        $result   = SpaceValidator::validate(new Space(0, 'a.com', '/', 1, 'wisecms'), $occupied);

        self::assertSame([], $result['errors']);
    }

    public function testCanonicalRequiresConcreteHost(): void
    {
        $result = SpaceValidator::validate(new Space(0, '', '/', 1, 'wisecms', 0, true));

        self::assertNotEmpty($result['errors']);
        self::assertStringContainsString('canonical', implode(' ', $result['errors']));
    }

    public function testWildcardRejectedWhenDisabled(): void
    {
        $result = SpaceValidator::validate(
            new Space(0, '*.a.com', '/', 1, 'wisecms'),
            [],
            ['allow_wildcard' => false]
        );

        self::assertNotEmpty($result['errors']);
        self::assertStringContainsString('通配域名', implode(' ', $result['errors']));
    }

    public function testHostWhitelist(): void
    {
        $result = SpaceValidator::validate(
            new Space(0, 'b.com', '/', 1, 'wisecms'),
            [],
            ['allowed_hosts' => ['a.com', '*.example.com']]
        );

        self::assertNotEmpty($result['errors']);
        self::assertStringContainsString('白名单', implode(' ', $result['errors']));
    }

    public function testMissingSiteAndAppAreRejected(): void
    {
        $result = SpaceValidator::validate(new Space(0, '', '/', -1, ''));

        self::assertCount(2, $result['errors']);
    }

    /**
     * site_id = 0 合法：表示「全局 / 插件默认首页（portal）」
     *
     * 框架不知道消费方的业务绑定键，只拒绝负数；0 交给插件约定
     * （wisedocs 用 0 表示教程总入口空间）。
     */
    public function testPortalSiteIdZeroIsAllowed(): void
    {
        $result = SpaceValidator::validate(new Space(0, '', '/docs/', 0, 'wisedocs'));

        self::assertSame([], $result['errors']);
    }
}
