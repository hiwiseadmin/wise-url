<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\RuleParser;

final class RuleParserTest extends TestCase
{
    public function testPipeSplitsListAndArchive(): void
    {
        $parsed = (new RuleParser())->parse('category', '/{catdir}/|/{catdir}/list_{page}.html');

        self::assertSame('/{catdir}/', $parsed[RuleParser::LIST]);
        self::assertSame('/{catdir}/list_{page}.html', $parsed[RuleParser::ARCHIVE]);
    }

    public function testDetailTypeWithoutPage(): void
    {
        $parsed = (new RuleParser())->parse('content', '/{catdir}/{id}.html');

        self::assertSame(['detail' => '/{catdir}/{id}.html'], $parsed);
    }

    public function testPaginatedTypeWithoutPipeBecomesList(): void
    {
        $parsed = (new RuleParser())->parse('category', '/{catdir}/');

        self::assertSame(['list' => '/{catdir}/'], $parsed);
    }

    public function testOnlyArchiveWhenContainsPage(): void
    {
        $parsed = (new RuleParser())->parse('content', '/{catdir}/list_{page}.html');

        self::assertSame(['archive' => '/{catdir}/list_{page}.html'], $parsed);
    }

    public function testLeftSideMustNotContainPage(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new RuleParser())->parse('category', '/{catdir}/{page}/|/{catdir}/list_{page}.html');
    }

    public function testRightSideMustContainPage(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new RuleParser())->parse('category', '/{catdir}/|/{catdir}/list.html');
    }

    public function testMultiplePipesRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new RuleParser())->parse('category', '/a/|/b/|/c/');
    }

    public function testWarningWhenLiteralHeadDiffers(): void
    {
        $warnings = (new RuleParser())->warnings('category', '/news/{catdir}/|/article/{catdir}/list_{page}.html');

        self::assertNotEmpty($warnings);
    }

    public function testNoWarningWhenLiteralHeadSame(): void
    {
        $warnings = (new RuleParser())->warnings('category', '/category/{catdir}/|/category/{catdir}/list_{page}.html');

        self::assertSame([], $warnings);
    }
}
