<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\Preset;
use wise\url\core\Scheme;
use wise\url\core\Token;

final class PresetTest extends TestCase
{
    protected function setUp(): void
    {
        Token::reset();
    }

    protected function tearDown(): void
    {
        Token::reset();
    }

    public function testBuiltinPresetsKeepLegacyBehavior(): void
    {
        $config  = require __DIR__ . '/../../config/wise-url.php';
        $preset  = new Preset((array) $config['presets']);
        $scheme  = $preset->toScheme('system.html');

        self::assertInstanceOf(Scheme::class, $scheme);
        self::assertSame('/article/{catdir}/{slug}.html', $scheme->patternFor('content', 'detail'));
        self::assertSame('/page/{alias}.html', $scheme->patternFor('page', 'detail'));
        self::assertSame('/category/{catdir}/', $scheme->patternFor('category', 'list'));
        self::assertSame('/category/{catdir}/list_{page}.html', $scheme->patternFor('category', 'archive'));
        self::assertSame('/tag/{alias}/', $scheme->patternFor('tag', 'list'));
        self::assertSame('/tag/{alias}/list_{page}.html', $scheme->patternFor('tag', 'archive'));
        self::assertCount(6, $scheme->ruleList);

        foreach ($scheme->ruleList as $rule) {
            self::assertSame('entity', $rule->kind);
            self::assertTrue($rule->generate);
            self::assertSame(0, $rule->priority);
        }

        self::assertCount(6, $preset->rules('system.directory'));
        self::assertCount(5, $preset->rules('system.archive'));
    }

    public function testCleanPresetIsPrefixFree(): void
    {
        $config = require __DIR__ . '/../../config/wise-url.php';
        $preset = new Preset((array) $config['presets']);
        $scheme = $preset->toScheme('system.clean');

        self::assertInstanceOf(Scheme::class, $scheme);
        self::assertSame('/{catdir}/{slug}.html', $scheme->patternFor('content', 'detail'));
        self::assertSame('/{alias}.html', $scheme->patternFor('page', 'detail'));
        self::assertSame('/{catdir}/', $scheme->patternFor('category', 'list'));
        self::assertSame('/{catdir}/page/{page}/', $scheme->patternFor('category', 'archive'));
        self::assertSame('/tag/{alias}/', $scheme->patternFor('tag', 'list'));
        self::assertSame('/tag/{alias}/list_{page}.html', $scheme->patternFor('tag', 'archive'));
        self::assertCount(6, $scheme->ruleList);

        $tag = null;
        foreach ($scheme->ruleList as $rule) {
            if ($rule->type === 'tag' && $rule->variant === 'list') {
                $tag = $rule;
            }
        }
        self::assertNotNull($tag);
        self::assertGreaterThan(200, $tag->priority);
    }

    public function testRichPresetWithTokensAndRedirect(): void
    {
        $config = require __DIR__ . '/../../config/wise-url.php';
        $preset = new Preset((array) $config['presets']);

        self::assertFalse(Token::isCustom('code'));
        self::assertSame(['code' => '[a-z0-9]{4,10}'], $preset->tokens('system.flex'));

        $scheme = $preset->toScheme('system.flex');
        self::assertInstanceOf(Scheme::class, $scheme);
        self::assertTrue(Token::isCustom('code'));
        self::assertCount(7, $scheme->ruleList);

        $first = $scheme->ruleList[0];
        self::assertSame('go', $first->type);
        self::assertTrue($first->isRedirect());
        self::assertSame(1000, $first->priority);
        self::assertSame('/{code}.html', $first->target);
        self::assertFalse($first->generate);
        self::assertSame(['code' => '[a-z0-9]{4,10}'], $first->constraints);

        self::assertNull($scheme->patternFor('go', 'redirect'));
    }

    public function testNewStringFormatStillSplitsPipe(): void
    {
        $preset = new Preset([
            'demo' => [
                'label' => 'demo',
                'rules' => [
                    'category' => '/{catdir}/|/{catdir}/page/{page}/',
                ],
            ],
        ]);

        $scheme = $preset->toScheme('demo');
        self::assertInstanceOf(Scheme::class, $scheme);
        self::assertSame('/{catdir}/', $scheme->patternFor('category', 'list'));
        self::assertSame('/{catdir}/page/{page}/', $scheme->patternFor('category', 'archive'));
        self::assertCount(2, $scheme->ruleList);
    }

    public function testRegisterRegistersTokensAndRejectsInvalid(): void
    {
        $preset = new Preset();
        $preset->register('system', 'custom', [
            'label' => 'custom',
            'tokens' => ['sku' => '[A-Z0-9-]{4,20}'],
            'rules' => [
                ['type' => 'product', 'pattern' => '/p/{sku}.html'],
            ],
        ]);

        self::assertFalse(Token::isCustom('sku'));
        self::assertSame(['sku' => '[A-Z0-9-]{4,20}'], $preset->tokens('system.custom'));

        $scheme = $preset->toScheme('system.custom');
        self::assertInstanceOf(Scheme::class, $scheme);
        self::assertTrue(Token::isCustom('sku'));

        $bad = new Preset([
            'bad' => [
                'label' => 'bad',
                'tokens' => ['id' => '[a-z]+'],
                'rules' => ['content' => '/{id}.html'],
            ],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $bad->toScheme('bad');
    }
}
