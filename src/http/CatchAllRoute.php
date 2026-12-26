<?php

declare(strict_types=1);

namespace wise\url\http;

use think\facade\Route as ThinkRoute;

/**
 * 伪静态兜底路由注册器
 *
 * 包**不自动注册**（catch-all 有全局副作用），由宿主在自己应用的 route 文件中显式调用：
 *
 * ```php
 * // route/app.php（必须位于所有精确路由之后）
 * \wise\url\http\CatchAllRoute::register('cms', 'plugin\wisecms\controller\index\Url@dispatch');
 * ```
 *
 * 铁律：catch-all 的作用域必须由**前缀**隔离，不能依赖注册顺序
 * （包生态内跨包注册顺序不可控）。
 */
final class CatchAllRoute
{
    /**
     * 注册 `<prefix>/<path>` 兜底路由
     *
     * @param string               $prefix  前缀，空串表示挂到应用根
     * @param string|callable      $handler 控制器地址或闭包
     */
    public static function register(string $prefix, $handler, string $name = ''): void
    {
        $prefix = trim($prefix, '/');
        $rule   = $prefix === '' ? '<path>' : $prefix . '/<path>';

        if ($name === '') {
            $name = 'wise.url.dispatch.' . ($prefix === '' ? 'root' : str_replace('/', '.', $prefix));
        }

        $route = ThinkRoute::get($rule, $handler)
            ->pattern(['path' => '[^/]+(?:/[^/]+)*']);

        if ($name !== '') {
            $route->name($name);
        }
    }
}
