<?php

declare(strict_types=1);

namespace wise\url\core;

/**
 * 虚拟根目录与根文件匹配（纯逻辑）
 *
 * 只做三件事，不接触 Request/Response、不拼绝对根目录：
 *   1. 校验插件返回的相对根目录（`root` / `root/space-1`）；
 *   2. 校验请求路径是否为合法的「单段带扩展名」根文件名；
 *   3. 在给定虚拟根目录内定位文件，判定 miss / hit / denied / too_large。
 */
final class RootFileLocator
{
    public const DEFAULT_MAX_SIZE = 10 * 1024 * 1024;

    public const DEFAULT_CACHE_CONTROL = 'public, max-age=3600';

    /**
     * 默认可服务扩展名（与 config/wise-url.php 的 root_file.extensions 保持一致；
     * 此处仅作为宿主未加载配置时的兜底）。
     *
     * @return array<string, string>
     */
    public static function defaultExtensions(): array
    {
        return [
            'xml'  => 'application/xml; charset=utf-8',
            'txt'  => 'text/plain; charset=utf-8',
            'html' => 'text/html; charset=utf-8',
            'htm'  => 'text/html; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'ico'  => 'image/x-icon',
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
        ];
    }

    /**
     * 规范化插件返回的相对根目录
     *
     * 规则：相对路径、仅正斜杠、非空真子目录、段级字符白名单；非法返回 null。
     */
    public static function normalizeRoot(mixed $relative): ?string
    {
        if (!is_string($relative)) {
            return null;
        }

        $path = trim($relative);
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\')) {
            return null;
        }

        if (str_starts_with($path, '/') || preg_match('#^[A-Za-z]:#', $path) === 1) {
            return null;
        }

        $path = rtrim($path, '/');
        if ($path === '') {
            return null;
        }

        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $segment) !== 1) {
                return null;
            }
        }

        return implode('/', $segments);
    }

    /**
     * 校验根文件名：单段、带扩展名、不以点开头；不合法返回 null
     */
    public static function filename(string $rest): ?string
    {
        if ($rest === '' || str_contains($rest, "\0") || str_contains($rest, '/') || str_contains($rest, '\\')) {
            return null;
        }

        if (str_starts_with($rest, '.')) {
            return null;
        }

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.[A-Za-z0-9]+$/', $rest) !== 1) {
            return null;
        }

        return $rest;
    }

    /**
     * 在虚拟根目录中定位根文件
     *
     * @param string               $rootDir    已校验的虚拟根目录绝对路径
     * @param string               $rest       去掉空间/插件前缀后的请求路径
     * @param array<string,string> $extensions 扩展名 => Content-Type 白名单
     * @param int                  $maxSize    大小上限（<=0 表示不限制）
     */
    public static function locate(string $rootDir, string $rest, array $extensions = [], int $maxSize = 0): RootFile
    {
        $name = self::filename($rest);
        if ($name === null) {
            return RootFile::miss();
        }

        $rootReal = realpath($rootDir);
        if ($rootReal === false || !is_dir($rootReal)) {
            return RootFile::miss();
        }

        $candidate = $rootReal . DIRECTORY_SEPARATOR . $name;
        if (!is_file($candidate)) {
            return RootFile::miss();
        }

        $fileReal = realpath($candidate);
        if ($fileReal === false) {
            return RootFile::miss();
        }

        $boundary = rtrim($rootReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($fileReal, $boundary)) {
            return RootFile::denied($name);
        }

        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '' || !array_key_exists($ext, self::lowerKeys($extensions))) {
            return RootFile::denied($name, $ext);
        }

        $size  = @filesize($fileReal);
        $mtime = @filemtime($fileReal);
        if ($size === false || $mtime === false) {
            return RootFile::miss();
        }

        if ($maxSize > 0 && $size > $maxSize) {
            return RootFile::tooLarge($name, $ext, (int) $size, (int) $mtime);
        }

        return RootFile::hit($fileReal, $name, $ext, (int) $size, (int) $mtime);
    }

    /**
     * 取扩展名对应的 Content-Type（大小写不敏感）
     *
     * @param array<string,string> $extensions
     */
    public static function mimeType(array $extensions, string $ext): ?string
    {
        $map = self::lowerKeys($extensions);
        $mime = $map[strtolower($ext)] ?? null;

        return is_string($mime) && trim($mime) !== '' ? $mime : null;
    }

    /**
     * 按扩展名取 Cache-Control（未配置时回落 `'*'`，再回落默认值）
     *
     * @param array<string,string> $cacheControl
     */
    public static function cacheControl(array $cacheControl, string $ext): string
    {
        $map = self::lowerKeys($cacheControl);
        $value = $map[strtolower($ext)] ?? $map['*'] ?? self::DEFAULT_CACHE_CONTROL;

        return is_string($value) && trim($value) !== '' ? trim($value) : self::DEFAULT_CACHE_CONTROL;
    }

    /**
     * @param array<string, mixed> $map
     * @return array<string, mixed>
     */
    private static function lowerKeys(array $map): array
    {
        $out = [];
        foreach ($map as $key => $value) {
            $out[strtolower((string) $key)] = $value;
        }

        return $out;
    }
}
