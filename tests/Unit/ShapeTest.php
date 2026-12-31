<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\Shape;

final class ShapeTest extends TestCase
{
    public function testNumericTokensOverlap(): void
    {
        $shape = new Shape(5, '.html');

        self::assertTrue($shape->overlaps('/{catid}/{id}.html', '/{year}/{month}.html'));
    }

    public function testDifferentSegmentCountDoesNotOverlap(): void
    {
        $shape = new Shape(5, '.html');

        self::assertFalse($shape->overlaps('/article/{id}.html', '/archive/{year}/{month}/{id}.html'));
    }

    public function testDifferentLiteralHeadDoesNotOverlap(): void
    {
        $shape = new Shape(5, '.html');

        self::assertFalse($shape->overlaps('/news/{slug}.html', '/article/{id}.html'));
    }

    public function testCatdirAndAliasOverlap(): void
    {
        $shape = new Shape(5, '');

        self::assertTrue($shape->overlaps('/category/{catdir}/', '/category/{alias}/'));
    }

    public function testSameTemplateOverlapsItself(): void
    {
        $shape = new Shape(5, '.html');

        self::assertTrue($shape->overlaps('/article/{id}.html', '/article/{id}.html'));
    }

    public function testListAndDetailOverlapWhenSlugCanBeList(): void
    {
        $shape = new Shape(5, '.html');

        self::assertTrue($shape->overlaps('/{catdir}/{slug}.html', '/{catdir}/list_{page}.html'));
    }

    public function testSuffixTokenNormalizedBeforeCompare(): void
    {
        $shape = new Shape(5, '.html');

        self::assertTrue($shape->overlaps('/news/{id}{suffix}', '/news/{id}.html'));
    }

    public function testCustomTokenRegexWithHashDoesNotBreakShape(): void
    {
        \wise\url\core\Token::reset();
        \wise\url\core\Token::register('sku', '[A-Z#]+');

        try {
            $shape = new Shape(5, '.html');
            self::assertTrue($shape->overlaps('/p/{sku}.html', '/p/{slug}.html'));
            self::assertFalse($shape->overlaps('/p/{sku}.html', '/x/{slug}.html'));
        } finally {
            \wise\url\core\Token::reset();
        }
    }

    public function testConflictReasonIsNullWhenNoOverlap(): void
    {
        $shape = new Shape(5, '.html');

        self::assertNull($shape->conflictReason('/news/{id}.html', '/article/{id}.html'));
    }
}
