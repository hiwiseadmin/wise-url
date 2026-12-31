<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\Token;

final class TokenTest extends TestCase
{
    protected function setUp(): void
    {
        Token::reset();
    }

    protected function tearDown(): void
    {
        Token::reset();
    }

    public function testBuiltinTokensExist(): void
    {
        self::assertTrue(Token::exists('id'));
        self::assertTrue(Token::exists('catdir'));
        self::assertTrue(Token::exists('suffix'));
        self::assertTrue(Token::isBuiltin('catdir'));
        self::assertFalse(Token::isBuiltin('content'));
        self::assertFalse(Token::exists('content'));
        self::assertFalse(Token::isCustom('catdir'));
        self::assertSame('\d+', Token::pattern('id'));
        self::assertSame('[^/]+', Token::pattern('slug'));
    }

    public function testRegisterCustomToken(): void
    {
        Token::register('sku', '[A-Z0-9-]{4,20}');

        self::assertTrue(Token::exists('sku'));
        self::assertTrue(Token::isCustom('sku'));
        self::assertFalse(Token::isBuiltin('sku'));
        self::assertSame('[A-Z0-9-]{4,20}', Token::pattern('sku'));
        self::assertSame(['sku' => '[A-Z0-9-]{4,20}'], Token::custom());
    }

    public function testRegisterRejectsBuiltinAndInvalidNames(): void
    {
        try {
            Token::register('id', '[a-z]+');
            self::fail('不应允许覆盖内置 token');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('内置', $e->getMessage());
        }

        foreach (['', 'Sku', 'sku1', 'a-b'] as $bad) {
            try {
                Token::register($bad, '[a-z]+');
                self::fail('非法 token 名应被拒绝：' . $bad);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('自定义 token 名', $e->getMessage());
            }
        }
    }

    public function testRegisterRejectsInvalidRegex(): void
    {
        foreach (['', '[a-z+', '(unclosed'] as $bad) {
            try {
                Token::register('bad_' . md5($bad), $bad);
                self::fail('非法正则应被拒绝：' . $bad);
            } catch (\InvalidArgumentException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testRegisterIsIdempotentButRejectsConflictingRegex(): void
    {
        Token::register('sku', '[A-Z0-9-]+');
        Token::register('sku', '[A-Z0-9-]+');

        self::assertSame('[A-Z0-9-]+', Token::pattern('sku'));

        $this->expectException(\InvalidArgumentException::class);
        Token::register('sku', '[a-z]+');
    }

    public function testRegisterManyAndReset(): void
    {
        Token::registerMany(['sku' => '[A-Z0-9-]+', 'lang' => '[a-z]{2}']);

        self::assertSame(['sku', 'lang'], array_keys(Token::custom()));

        Token::reset();
        self::assertSame([], Token::custom());
        self::assertFalse(Token::exists('sku'));
    }

    public function testConstraintRegexCompileAndMatch(): void
    {
        $regex = Token::constraintRegex('[a-z0-9-]+');

        self::assertNotNull($regex);
        self::assertTrue(Token::isValidConstraint('[a-z0-9-]+'));
        self::assertFalse(Token::isValidConstraint('[a-z+'));
        self::assertNull(Token::constraintRegex(''));

        self::assertTrue(Token::matchesConstraint('[a-z0-9-]+', 'hello-1'));
        self::assertFalse(Token::matchesConstraint('[a-z0-9-]+', 'Hello'));
        self::assertTrue(Token::matchesConstraint('[a-z#]+', 'a#b'));
        self::assertFalse(Token::matchesConstraint('[a-z+', 'abc'));
    }

    public function testShapeOfUsesCustomRegex(): void
    {
        Token::register('digits', '\d+');
        Token::register('yeartoken', '\d{4}');
        Token::register('sku', '[A-Z0-9-]{4,20}');

        self::assertSame(['numeric' => true, 'min' => 1, 'max' => null], Token::shapeOf('digits'));
        self::assertSame(['numeric' => true, 'min' => 4, 'max' => 4], Token::shapeOf('yeartoken'));
        self::assertSame(['numeric' => false, 'min' => 1, 'max' => null], Token::shapeOf('sku'));
    }
}
