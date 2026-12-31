<?php

declare(strict_types=1);

namespace wise\url;

use wise\support\contracts\MenuItemProvider;

/**
 * wise-url 后台菜单声明（ExtPoints::MENU_ITEM）
 *
 * 菜单不硬编码 INSERT；由宿主 `app\admin\service\MenuItemSync` 扫描扩展点幂等落地，
 * 执行 `php think menu:sync` 刷新。子项路径同时派生 RBAC 权限点：
 * `admin.url.space.{action}`。
 *
 * 注意：本菜单只覆盖「URL 空间」。规则、别名、单页 301、方案切换仍由
 * 各消费方插件自己的后台页面承载。
 */
class MenuProvider implements MenuItemProvider
{
    public function ident(): string
    {
        return 'wise-url';
    }

    public function containers(): array
    {
        return [
            [
                'key'    => 'plugin',
                'name'   => '插件管理',
                'anchor' => '插件管理',
            ],
        ];
    }

    public function items(): array
    {
        $prefix = 'admin/url';
        if (function_exists('config')) {
            $enabled = config('wise-url.web.groups.admin.enable', true);
            if ($enabled === false || $enabled === 0 || $enabled === '0') {
                return [];
            }

            $prefix = (string) (config('wise-url.web.groups.admin.prefix') ?: $prefix);
        }
        $base = '/' . trim($prefix, '/');

        return [
            [
                'name'        => 'URL 空间',
                'icon'        => 'bi bi-diagram-3',
                'path'        => $base . '/space/index',
                'sort'        => 76,
                'type'        => 'menu',
                'status'      => 1,
                'description' => 'URL 空间：域名 / 前缀与插件的绑定；根目录、独立域名、目录三种形态',
                'child'       => [
                    ['name' => '空间列表',   'path' => $base . '/space/spaces',  'type' => 'button'],
                    ['name' => '空间选项',   'path' => $base . '/space/options', 'type' => 'button'],
                    ['name' => '冲突预检',   'path' => $base . '/space/check',   'type' => 'button'],
                    ['name' => '保存空间',   'path' => $base . '/space/save',    'type' => 'button'],
                    ['name' => '删除空间',   'path' => $base . '/space/delete',  'type' => 'button'],
                ],
            ],
        ];
    }
}
