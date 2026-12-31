<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\RootContext;
use wise\url\core\RootFile;
use wise\url\core\RootFileLocator;
use wise\url\Url;

final class RootFileLocatorTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        Url::reset();
        Url::boot([]);

        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wise-url-root-' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        Url::reset();
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            $this->removeDir($this->tmp);
        }
    }

    public function testNormalizeRootAcceptsRelativeSubdirectory(): void
    {
        self::assertSame('root', RootFileLocator::normalizeRoot('root'));
        self::assertSame('root', RootFileLocator::normalizeRoot('  root/  '));
        self::assertSame('root/space-1', RootFileLocator::normalizeRoot('root/space-1'));
        self::assertSame('root/a_b.c', RootFileLocator::normalizeRoot('root/a_b.c'));
    }

    public function testNormalizeRootRejectsInvalidValues(): void
    {
        foreach ([
            null,
            '',
            '   ',
            '.',
            './',
            '/root',
            'root/..',
            '../root',
            'root/./x',
            'root\\x',
            "root\0x",
            'C:/x',
            'root//x',
            'root/.hidden',
        ] as $invalid) {
            self::assertNull(RootFileLocator::normalizeRoot($invalid), 'should reject: ' . var_export($invalid, true));
        }
    }

    public function testFilenameValidation(): void
    {
        self::assertSame('verify.html', RootFileLocator::filename('verify.html'));
        self::assertSame('sitemap.xml', RootFileLocator::filename('sitemap.xml'));
        self::assertSame('baidu_verify-codeva-abc123.html', RootFileLocator::filename('baidu_verify-codeva-abc123.html'));

        foreach (['', '.env', 'about', 'a/b.xml', 'a\\b.xml', "x\0.html", '_bad.html', 'bad name.html'] as $invalid) {
            self::assertNull(RootFileLocator::filename($invalid), 'should reject: ' . $invalid);
        }
    }

    public function testLocateHit(): void
    {
        file_put_contents($this->tmp . '/sitemap.xml', '<urlset/>');

        $result = RootFileLocator::locate($this->tmp, 'sitemap.xml', RootFileLocator::defaultExtensions());

        self::assertSame(RootFile::STATUS_HIT, $result->status);
        self::assertTrue($result->isHit());
        self::assertSame('sitemap.xml', $result->name);
        self::assertSame('xml', $result->ext);
        self::assertSame(9, $result->size);
        self::assertSame(realpath($this->tmp . '/sitemap.xml'), $result->path);
        self::assertGreaterThan(0, $result->mtime);
    }

    public function testLocateMissPassesThrough(): void
    {
        file_put_contents($this->tmp . '/sitemap.xml', '<urlset/>');

        foreach (['missing.xml', '', 'a/b.xml', 'about', '.env', 'nested/verify.html'] as $rest) {
            $result = RootFileLocator::locate($this->tmp, $rest, RootFileLocator::defaultExtensions());
            self::assertTrue($result->isMiss(), 'should miss: ' . $rest);
        }
    }

    public function testLocateDeniesFileWithBlockedExtension(): void
    {
        file_put_contents($this->tmp . '/evil.php', '<?php echo 1;');
        file_put_contents($this->tmp . '/icon.svg', '<svg/>');

        $php = RootFileLocator::locate($this->tmp, 'evil.php', RootFileLocator::defaultExtensions());
        self::assertSame(RootFile::STATUS_DENIED, $php->status);

        $svg = RootFileLocator::locate($this->tmp, 'icon.svg', RootFileLocator::defaultExtensions());
        self::assertSame(RootFile::STATUS_DENIED, $svg->status);

        $extensions = RootFileLocator::defaultExtensions();
        $extensions['svg'] = 'image/svg+xml';
        $allowed = RootFileLocator::locate($this->tmp, 'icon.svg', $extensions);
        self::assertSame(RootFile::STATUS_HIT, $allowed->status);
    }

    public function testLocateExtensionConfigIsCaseInsensitive(): void
    {
        file_put_contents($this->tmp . '/verify.HTML', 'ok');

        $result = RootFileLocator::locate($this->tmp, 'verify.HTML', ['HTML' => 'text/html; charset=utf-8']);

        self::assertSame(RootFile::STATUS_HIT, $result->status);
        self::assertSame('html', $result->ext);
        self::assertSame('text/html; charset=utf-8', RootFileLocator::mimeType(['HTML' => 'text/html; charset=utf-8'], 'html'));
    }

    public function testLocateTooLarge(): void
    {
        file_put_contents($this->tmp . '/big.html', str_repeat('a', 20));

        $tooLarge = RootFileLocator::locate($this->tmp, 'big.html', RootFileLocator::defaultExtensions(), 10);
        self::assertSame(RootFile::STATUS_TOO_LARGE, $tooLarge->status);
        self::assertSame(20, $tooLarge->size);

        $unlimited = RootFileLocator::locate($this->tmp, 'big.html', RootFileLocator::defaultExtensions(), 0);
        self::assertSame(RootFile::STATUS_HIT, $unlimited->status);
    }

    public function testLocateRejectsSymlinkEscape(): void
    {
        $outside = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wise-url-outside-' . bin2hex(random_bytes(6)) . '.txt';
        file_put_contents($outside, 'secret');
        $link = $this->tmp . '/escape.txt';

        if (!function_exists('symlink') || !@\symlink($outside, $link)) {
            @unlink($outside);
            self::markTestSkipped('当前环境不支持创建符号链接');
        }

        try {
            $result = RootFileLocator::locate($this->tmp, 'escape.txt', RootFileLocator::defaultExtensions());
            self::assertSame(RootFile::STATUS_DENIED, $result->status);
        } finally {
            @unlink($link);
            @unlink($outside);
        }
    }

    public function testLocateMissingRootDirMisses(): void
    {
        $result = RootFileLocator::locate($this->tmp . '/nope', 'sitemap.xml', RootFileLocator::defaultExtensions());

        self::assertTrue($result->isMiss());
    }

    public function testCacheControlByExtensionOverride(): void
    {
        $map = [
            '*'    => 'public, max-age=3600',
            'HTML' => 'public, max-age=86400',
        ];

        self::assertSame('public, max-age=86400', RootFileLocator::cacheControl($map, 'html'));
        self::assertSame('public, max-age=3600', RootFileLocator::cacheControl($map, 'xml'));
        self::assertSame(RootFileLocator::DEFAULT_CACHE_CONTROL, RootFileLocator::cacheControl([], 'xml'));
        self::assertSame(RootFileLocator::DEFAULT_CACHE_CONTROL, RootFileLocator::cacheControl(['*' => '  '], 'xml'));
    }

    public function testRegistryUsesDefaultRootWhenNotRegistered(): void
    {
        $ctx = new RootContext('demo', 'example.com', '/');

        self::assertSame('root', Url::rootDirFor('demo', $ctx));
        self::assertNull(Url::rootDirFor('', $ctx));
    }

    public function testRegistryIsolatesByAppAndSupportsPerSpaceCallback(): void
    {
        Url::rootDir('wisedocs', static function (RootContext $ctx): ?string {
            return $ctx->spaceId > 0 ? 'root/' . $ctx->spaceId : null;
        });
        Url::rootDir('wisecms', 'root/cms');

        $docsCtx = new RootContext('wisedocs', 'docs.example.com', '/', RootContext::ENTRY_SPACE, 1, 3);
        $other   = new RootContext('other', 'example.com', '/');

        self::assertSame('root/3', Url::rootDirFor('wisedocs', $docsCtx));
        self::assertNull(Url::rootDirFor('wisedocs', new RootContext('wisedocs', 'docs.example.com')));
        self::assertSame('root/cms', Url::rootDirFor('wisecms', $other));
        self::assertSame('root', Url::rootDirFor('other', $other));
    }

    public function testRegistryFailsClosedOnInvalidOrThrowingProvider(): void
    {
        Url::rootDir('bad-path', static fn (): string => '../outside');
        Url::rootDir('throws', static function (): ?string {
            throw new \RuntimeException('boom');
        });
        Url::rootDir('non-string', static fn (): ?string => null);

        $ctx = new RootContext('bad-path');

        self::assertNull(Url::rootDirFor('bad-path', $ctx));
        self::assertNull(Url::rootDirFor('throws', $ctx));
        self::assertNull(Url::rootDirFor('non-string', $ctx));
    }

    public function testRegistryResetRestoresDefaultRoot(): void
    {
        $ctx = new RootContext('wisedocs', '', '/', RootContext::ENTRY_SPACE, 1, 3);
        Url::rootDir('wisedocs', 'root/custom');

        self::assertSame('root/custom', Url::rootDirFor('wisedocs', $ctx));

        Url::reset();
        Url::boot([]);

        self::assertSame('root', Url::rootDirFor('wisedocs', $ctx));
    }

    public function testRootDirInspectDistinguishesDefaultRegisteredNullAndInvalid(): void
    {
        $ctx = new RootContext('demo', 'example.com', '/');

        $default = Url::rootDirInspect('demo', $ctx);
        self::assertSame('default', $default['source']);
        self::assertSame('root', $default['raw']);
        self::assertTrue($default['valid']);
        self::assertSame('root', $default['relative']);
        self::assertNull($default['error']);

        Url::rootDir('wisedocs', static fn (RootContext $c): string => 'root/' . $c->spaceId);
        $registered = Url::rootDirInspect('wisedocs', new RootContext('wisedocs', '', '/', RootContext::ENTRY_SPACE, 1, 7));
        self::assertSame('registered', $registered['source']);
        self::assertSame('root/7', $registered['relative']);

        Url::rootDir('none', static fn (): ?string => null);
        $none = Url::rootDirInspect('none', $ctx);
        self::assertSame('registered', $none['source']);
        self::assertTrue($none['valid']);
        self::assertNull($none['relative']);

        Url::rootDir('bad', static fn (): string => '../x');
        $bad = Url::rootDirInspect('bad', $ctx);
        self::assertSame('registered', $bad['source']);
        self::assertFalse($bad['valid']);
        self::assertNotNull($bad['error']);

        Url::rootDir('boom', static function (): ?string {
            throw new \RuntimeException('boom');
        });
        $boom = Url::rootDirInspect('boom', $ctx);
        self::assertFalse($boom['valid']);
        self::assertStringContainsString('boom', (string) $boom['error']);

        $empty = Url::rootDirInspect('', $ctx);
        self::assertSame('none', $empty['source']);
        self::assertFalse($empty['valid']);
    }

    public function testConfigDefaultExtensionsMatchLocatorDefaults(): void
    {
        $config = require __DIR__ . '/../../config/wise-url.php';
        $root   = (array) ($config['root_file'] ?? []);

        self::assertSame(RootFileLocator::defaultExtensions(), $root['extensions'] ?? []);
        self::assertSame(
            RootFileLocator::DEFAULT_CACHE_CONTROL,
            $root['cache_control']['*'] ?? null
        );
    }

    public function testRegisterRejectsEmptyApp(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Url::rootDir('', 'root');
    }

    private function removeDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
