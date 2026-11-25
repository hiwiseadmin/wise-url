<?php

declare(strict_types=1);

namespace wise\url;

use think\facade\Route;
use wise\support\router\RouteRegistrar as BaseRouteRegistrar;

/**
 * wise-url 路由注册器
 *
 * 只注册「全局 URL 控制台」：`/admin/url/space/*`。
 * 规则/别名/301 的配置页仍属各消费方（插件），本包不提供写入口。
 *
 * 前缀与开关全部来自 `config('wise-url.web')`：
 *   web.enable             总开关
 *   web.groups.admin.enable  控制台开关（默认 false，安装后按需开启）
 *   web.groups.admin.prefix  默认 admin/url
 */
class RouteRegistrar extends BaseRouteRegistrar
{
    protected string $configKey = 'wise-url';

    /** 显式归属 admin 应用（前缀首段同样可嗅探，这里固定避免误判） */
    protected string $targetApp = 'admin';

    protected function define(array $config): void
    {
        $this->group('admin', static function (): void {
            if (!class_exists(\app\admin\controller\BaseController::class)) {
                return;
            }

            Route::get('space/index',   'wise\url\controller\admin\Space@index');
            Route::get('space/spaces',  'wise\url\controller\admin\Space@spaces');
            Route::get('space/options', 'wise\url\controller\admin\Space@options');
            Route::post('space/check',  'wise\url\controller\admin\Space@check');
            Route::post('space/save',   'wise\url\controller\admin\Space@save');
            Route::post('space/delete', 'wise\url\controller\admin\Space@delete');
        });
    }
}
