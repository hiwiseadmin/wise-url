<?php

declare(strict_types=1);

namespace wise\url\controller\admin;

use wise\url\core\Space as SpaceDto;
use wise\url\exception\UrlException;
use wise\url\Url;

/**
 * URL 空间控制台（L1，唯一写空间入口）
 *
 * 只做「域名 / 前缀 ↔ 插件 / 站点」的绑定与冲突裁决：
 *   - 不编辑规则、别名、单页 301（属插件页）
 *   - 不切换方案（属插件页）
 *
 * 权限：菜单声明派生 `admin.url.space.*`，由 admin 应用全局 RBAC 统一校验。
 */
class Space extends \app\admin\controller\BaseController
{
    protected const VIEW_SCOPE = 'wise-url';

    protected function initialize()
    {
        parent::initialize();

        try {
            if (defined('WISEADMIN')) {
                \app\common\view\ViewScope::activate(self::VIEW_SCOPE);
            } else {
                $this->request->view_scope = self::VIEW_SCOPE;
            }
        } catch (\Throwable) {
        }
    }

    /**
     * 控制台页面
     */
    public function index()
    {
        return $this->fetch('admin/space/index');
    }

    /**
     * 空间列表 + 表单选项
     */
    public function spaces()
    {
        $siteId = (int) $this->request->param('site_id', 0);
        $app    = trim((string) $this->request->param('app', ''));

        $rows = array_map(
            fn (SpaceDto $space): array => $this->present($space),
            Url::space()->list($siteId, $app)
        );

        return $this->success('ok', [
            'list'           => $rows,
            'total'          => count($rows),
            'host_options'   => $this->hostOptions(),
            'apps'           => $this->appOptions(),
            'presets'        => $this->presetOptions(),
            'default_preset' => $this->defaultPreset(),
            'space_enable'   => (bool) config('wise-url.space.enable', false),
        ]);
    }

    /**
     * 插件页空间选择器（只读）
     */
    public function options()
    {
        $siteId = (int) $this->request->param('site_id', 0);
        $app    = trim((string) $this->request->param('app', ''));

        $items = Url::space()->options($siteId, $app);

        return $this->success('ok', [
            'list'  => $items,
            'total' => count($items),
        ]);
    }

    /**
     * 冲突预检（不落库）
     */
    public function check()
    {
        return $this->success('ok', Url::space()->check($this->payload()));
    }

    /**
     * 新建 / 更新空间
     */
    public function save()
    {
        $payload = $this->payload();
        $id      = (int) ($payload['id'] ?? 0);

        try {
            if ($id > 0) {
                $result = Url::space()->updateWithWarnings($id, $payload);
                $space  = $result['space'];

                return $this->success('已保存', [
                    'space'    => $this->present($space),
                    'warnings' => $result['warnings'],
                ]);
            }

            $result = Url::space()->createWithWarnings($payload);

            return $this->success('已创建', [
                'space'    => $this->present($result['space']),
                'warnings' => $result['warnings'],
            ]);
        } catch (UrlException $e) {
            return $this->error($e->getMessage(), $e->toArray(), $this->statusOf($e->errorCode));
        }
    }

    /**
     * 删除空间（已绑定方案时要求 force）
     */
    public function delete()
    {
        $id    = (int) $this->request->param('id', 0);
        $force = (bool) filter_var($this->request->param('force', false), FILTER_VALIDATE_BOOLEAN);

        try {
            Url::space()->delete($id, $force);

            return $this->success('已删除');
        } catch (UrlException $e) {
            return $this->error($e->getMessage(), $e->toArray(), $this->statusOf($e->errorCode));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SpaceDto $space): array
    {
        return $space->toArray() + [
            'label'         => $space->label(),
            'is_root'       => $space->isRoot(),
            'status_text'   => $space->status ? '启用' : '停用',
            'canonical_text' => $space->canonical ? '规范域' : '—',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        $input = $this->request->param();

        $payload = [];
        foreach (['id', 'host', 'prefix', 'site_id', 'app', 'canonical', 'status', 'preset'] as $key) {
            if (array_key_exists($key, $input)) {
                $payload[$key] = $input[$key];
            }
        }

        return $payload;
    }

    /**
     * @return array<int, string>
     */
    private function hostOptions(): array
    {
        $configured = (array) config('wise-url.space.host_options', []);
        $configured = array_map(static fn ($item): string => (string) $item, $configured);

        $used = array_map(
            static fn (SpaceDto $space): string => $space->host,
            Url::space()->list()
        );

        $hosts = array_values(array_unique(array_filter(array_merge($configured, $used))));
        sort($hosts);

        return $hosts;
    }

    /**
     * 可用的内置方案（preset），供「初始方案」下拉使用。
     *
     * preset 是只读模板（`id` 形如 `{owner}.{name}`，如 `system.html`）：
     * 选中后由创建流程复制入库，得到该空间专属的可编辑方案。
     * 插件可通过 `Url::preset()` 追加自己的方案，owner 自动注入。
     *
     * @return array<int, array<string, mixed>>
     */
    private function presetOptions(): array
    {
        try {
            $presets = Url::scheme()->presets();
        } catch (\Throwable) {
            return [];
        }

        $options = [];

        foreach ($presets as $id => $preset) {
            $label = trim((string) ($preset['label'] ?? ''));

            $options[] = [
                'id'         => (string) ($preset['id'] ?? $id),
                'label'      => $label !== '' ? $label : (string) $id,
                'owner'      => (string) ($preset['owner'] ?? ''),
                'version'    => (string) ($preset['version'] ?? ''),
                'mode'       => (string) ($preset['mode'] ?? ''),
                'suffix'     => (string) ($preset['suffix'] ?? ''),
                'rule_count' => is_array($preset['rules'] ?? null) ? count($preset['rules']) : 0,
            ];
        }

        return $options;
    }

    /**
     * 新建空间默认选中的方案（`wise-url.space.default_preset`）。
     */
    private function defaultPreset(): string
    {
        $preset = trim((string) config('wise-url.space.default_preset', ''));

        return $preset !== '' ? $preset : 'system.html';
    }

    /**
     * 可选插件（空间的所有权方），供表单下拉使用。
     *
     * 只列「已安装」的插件：标识手输极易拼错，拼出来的空间没人认领 ——
     * 该前缀下所有 URL 会静默 404。启用状态与版本随行下发，
     * 由前端作为副标题展示（未启用的插件仍可选，便于先配空间后启用）。
     *
     * 空间里已存在、但当前检测不到安装的 app 追加在末尾并标记 installed=false：
     * 历史绑定必须仍能显示与保存，不能因为插件下线就让空间编辑失败。
     *
     * @return array<int, array<string, mixed>>
     */
    private function appOptions(): array
    {
        $apps = [];

        foreach ($this->installedPlugins() as $plugin) {
            $apps[$plugin['ident']] = $plugin;
        }

        foreach (Url::space()->list() as $space) {
            $ident = (string) $space->app;

            if ($ident === '' || isset($apps[$ident])) {
                continue;
            }

            $apps[$ident] = [
                'ident'     => $ident,
                'title'     => $ident,
                'version'   => '',
                'installed' => false,
                'enabled'   => false,
            ];
        }

        $apps = array_values($apps);

        usort($apps, static function (array $a, array $b): int {
            if ($a['installed'] !== $b['installed']) {
                return $a['installed'] ? -1 : 1;
            }

            return strcmp((string) $a['title'], (string) $b['title']);
        });

        return $apps;
    }

    /**
     * 插件注册表中的「已安装」插件。
     *
     * 插件子系统是宿主（WiseAdmin）能力，本包只软依赖：缺失时返回空数组，
     * 表单退化为只能沿用已有空间的 app（见 {@see self::appOptions()}）。
     *
     * @return array<int, array{ident: string, title: string, version: string, installed: bool, enabled: bool}>
     */
    private function installedPlugins(): array
    {
        if (!class_exists(\wise\plugin\PluginContainerKeys::class)
            || !class_exists(\wise\plugin\PluginManager::class)) {
            return [];
        }

        try {
            $manager = app(\wise\plugin\PluginContainerKeys::MANAGER);
        } catch (\Throwable) {
            return [];
        }

        if (!is_object($manager)
            || !method_exists($manager, 'getAllPlugins')
            || !method_exists($manager, 'getPluginState')) {
            return [];
        }

        try {
            $all = $manager->getAllPlugins();
        } catch (\Throwable) {
            return [];
        }

        $plugins = [];

        foreach ($all as $name => $metadata) {
            $key   = (string) $name;
            $ident = method_exists($metadata, 'getIdent') ? (string) $metadata->getIdent() : $key;
            $ident = $ident !== '' ? $ident : $key;

            try {
                $state = (string) $manager->getPluginState($key);
            } catch (\Throwable) {
                continue;
            }

            if ($state === \wise\plugin\PluginManager::STATE_NOT_INSTALLED
                || $state === \wise\plugin\PluginManager::STATE_INCONSISTENT) {
                continue;
            }

            $title = method_exists($metadata, 'getDisplayName')
                ? (string) $metadata->getDisplayName()
                : '';

            $plugins[] = [
                'ident'     => $ident,
                'title'     => $title !== '' ? $title : $ident,
                'version'   => method_exists($metadata, 'getVersion') ? (string) $metadata->getVersion() : '',
                'installed' => true,
                'enabled'   => $state === \wise\plugin\PluginManager::STATE_ENABLED,
            ];
        }

        return $plugins;
    }

    private function statusOf(string $errorCode): int
    {
        return match ($errorCode) {
            UrlException::SPACE_TAKEN,
            UrlException::SPACE_CONFLICT => 409,
            UrlException::HOST_NOT_ALLOWED,
            UrlException::PREFIX_RESERVED,
            UrlException::CANONICAL_REQUIRED => 422,
            UrlException::NOT_FOUND => 404,
            default => 400,
        };
    }
}
