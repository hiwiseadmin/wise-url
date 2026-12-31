<?php

declare(strict_types=1);

namespace wise\url;

use wise\url\core\Normalizer;
use wise\url\core\Preset;
use wise\url\core\RootContext;
use wise\url\core\RootFileLocator;
use wise\url\core\UrlContext;
use wise\url\http\Dispatcher;
use wise\url\http\EntityProviderInterface;
use wise\url\http\EntityRegistry;
use wise\url\http\Generator;
use wise\url\http\HandlerRegistry;
use wise\url\http\ResolvedUrl;
use wise\url\service\SchemeService;
use wise\url\service\SpaceService;
use wise\url\storage\repository\AliasRepository;
use wise\url\storage\repository\RedirectRepository;
use wise\url\storage\repository\SchemeRepository;
use wise\url\storage\repository\SpaceRepository;

/**
 * URL 引擎门面
 *
 * 只承载「配置与注册表」（进程级、启动期写入），
 * 请求级数据（siteId / prefix）一律通过参数传入，避免常驻运行时串号。
 */
final class Url
{
    private static ?EntityRegistry $registry = null;
    private static ?SchemeService $schemeService = null;
    private static ?SpaceService $spaceService = null;
    private static ?SchemeRepository $schemes = null;
    private static ?SpaceRepository $spaces = null;
    private static ?HandlerRegistry $handlerRegistry = null;
    private static ?AliasRepository $aliases = null;
    private static ?RedirectRepository $redirects = null;
    private static ?Preset $presets = null;

    /** 默认虚拟根目录（未注册解析器的插件使用；相对插件根目录） */
    public const DEFAULT_ROOT_DIR = 'root';

    /** @var array<string, string|callable> app => 相对路径 | 解析器(RootContext): ?string */
    private static array $rootDirs = [];

    /** @var array<string, mixed> */
    private static array $config = [];

    /**
     * 初始化引擎配置（进程级；通常在服务提供者启动阶段调用一次）
     *
     * 常用键：`enabled` 总开关、`presets` 内置方案、`fallback` 查询串兜底路由、
     * `web.prefix` 默认前缀、`site_base` 绝对 URL 基址、`mode` 默认运行模式。
     *
     * @param array<string, mixed> $config wise-url 配置，见 config/wise-url.php
     */
    public static function boot(array $config = []): void
    {
        self::$config   = $config;
        self::$registry = self::$registry ?? new EntityRegistry();

        if (isset($config['tokens']) && is_array($config['tokens'])) {
            \wise\url\core\Token::registerMany($config['tokens']);
        }

        self::$presets = new Preset((array) ($config['presets'] ?? []));
    }

    /**
     * 注册自定义 token（name => 正则，正则体不含定界符）
     *
     * 例如 `Url::token('sku', '[A-Z0-9-]{4,20}')`，规则模板即可使用 `{sku}`。
     * 同名校验与正则编译在注册期完成；重复注册相同正则幂等。
     *
     * @throws \InvalidArgumentException 名称非法 / 与内置冲突 / 正则非法 / 重名不同正则
     */
    public static function token(string $name, string $regex): void
    {
        \wise\url\core\Token::register($name, $regex);
    }

    /**
     * 注册实体类型提供者（插件在 ServiceProvider::boot() 中调用）
     *
     * @param EntityProviderInterface $provider 实体类型提供者，提供 token 取值、反解与实体读取能力
     * @param string                  $app     消费方标识（wisecms / wisedocs / 空=全局）
     */
    public static function extend(EntityProviderInterface $provider, string $app = ''): void
    {
        self::registry()->register($provider, $app);
    }

    /**
     * 注册内置方案（只写 name，owner 自动注入，id = {owner}.{name}）
     *
     * @param string               $name       方案名，如 `html` / `directory`；最终 id 为 `{owner}.{name}`
     * @param array<string, mixed> $definition 方案定义，含 `rules`（type => 规则）、`suffix`、`label` 等
     * @param string               $owner      归属来源，默认 `system`；消费方插件传自己的 app 标识
     */
    public static function preset(string $name, array $definition, string $owner = 'system'): void
    {
        self::presets()->register($owner, $name, $definition);
    }

    /**
     * 构造消费方上下文（配置读写的隔离键）
     *
     * @param string $app    消费方标识（wisecms / wisedocs / 空=全局）
     * @param int    $siteId 站点 ID，0 表示默认站点
     * @param string $prefix URL 前缀（同时是 URL 空间边界），统一规范化为 `/xxx/`
     * @param string $host   请求域名，用于空间隔离；空串=主域名空间标识
     * @param string $base   绝对 URL 的协议 + 域名基址；空串=只输出路径
     */
    public static function context(string $app = '', int $siteId = 0, string $prefix = '/', string $host = '', string $base = ''): UrlContext
    {
        return UrlContext::make($app, $siteId, $prefix, $host, $base);
    }

    /**
     * 按上下文生成相对路径（含前缀）
     *
     * @param UrlContext $ctx    消费方上下文（提供 siteId / prefix / base / host）
     * @param string     $type   实体类型，如 `content` / `category` / `tag`
     * @param mixed      $entity 实体对象或数组，由对应 Provider 的 tokens() 取值
     * @param int        $page   页码，1 为首页；>1 走 archive 规则，无规则回落 `?page=`
     *
     * @return string 相对路径，如 `article/news/hello.html`
     */
    public static function pathFor(UrlContext $ctx, string $type, $entity, int $page = 1): string
    {
        return self::generator($ctx->siteId, $ctx->prefix, $ctx->base, $ctx->host, $ctx->app)->path($type, $entity, $page);
    }

    /**
     * 按上下文生成绝对 URL
     *
     * @param UrlContext $ctx    消费方上下文（base 为空时只输出路径）
     * @param string     $type   实体类型，如 `content` / `category`
     * @param mixed      $entity 实体对象或数组
     * @param int        $page   页码，1 为首页
     *
     * @return string 绝对 URL，如 `https://example.com/article/news/hello.html`
     */
    public static function toFor(UrlContext $ctx, string $type, $entity, int $page = 1): string
    {
        return self::generator($ctx->siteId, $ctx->prefix, $ctx->base, $ctx->host, $ctx->app)->to($type, $entity, $page);
    }

    /**
     * 生成分页路径模板（archive 规则渲染，页码替换为占位符）
     *
     * @param UrlContext $ctx         消费方上下文（提供 siteId / prefix / host）
     * @param string     $type        实体类型
     * @param mixed      $entity      实体对象或数组
     * @param string     $placeholder 页码占位符，默认 `__PAGE__`，由调用方替换为真实页码
     *
     * @return string|null 含前缀的分页路径模板；无 archive 规则时返回 null
     */
    public static function paginationPath(UrlContext $ctx, string $type, $entity, string $placeholder = '__PAGE__'): ?string
    {
        return self::generator($ctx->siteId, $ctx->prefix, $ctx->base, $ctx->host, $ctx->app)
            ->paginationPath($type, $entity, $placeholder);
    }

    /**
     * 生成相对路径（不传上下文参数时使用 boot 配置的默认值）
     *
     * @param string      $type   实体类型
     * @param mixed       $entity 实体对象或数组
     * @param int         $page   页码，1 为首页
     * @param int|null    $siteId 站点 ID；null=使用配置默认（0）
     * @param string|null $prefix URL 前缀；null=使用 `web.prefix` 配置
     * @param string|null $base   绝对 URL 基址；相对路径不使用，可省略
     * @param string|null $host   请求域名，用于空间隔离；null=空串兜底
     */
    public static function path(string $type, $entity, int $page = 1, ?int $siteId = null, ?string $prefix = null, ?string $base = null, ?string $host = null, string $app = ''): string
    {
        return self::generator($siteId, $prefix, $base, $host, $app)->path($type, $entity, $page);
    }

    /**
     * 生成绝对 URL（base 为空时退化为相对路径）
     *
     * @param string      $type   实体类型
     * @param mixed       $entity 实体对象或数组
     * @param int         $page   页码，1 为首页
     * @param int|null    $siteId 站点 ID；null=配置默认（0）
     * @param string|null $prefix URL 前缀；null=`web.prefix` 配置
     * @param string|null $base   绝对 URL 基址（协议+域名）；null=`site_base` 配置，空串=只输出路径
     * @param string|null $host   请求域名，用于空间隔离；null=空串兜底
     */
    public static function to(string $type, $entity, int $page = 1, ?int $siteId = null, ?string $prefix = null, ?string $base = null, ?string $host = null, string $app = ''): string
    {
        return self::generator($siteId, $prefix, $base, $host, $app)->to($type, $entity, $page);
    }

    /**
     * 解析路径为实体（host 用于空间隔离，空串=主域名空间标识）
     *
     * @param string $path   待解析路径，不含查询串与锚点，如 `article/news/hello.html`
     * @param int    $siteId 站点 ID，0=默认站点
     * @param string $host   当前请求域名；多域名站点必须传入，空串=主域名空间标识
     *
     * @param string        $query 原请求查询串（keep_query 的 redirect 规则使用）
     * @param callable|null $trace 轨迹回调：每尝试一条规则调用一次
     *
     * @return ResolvedUrl 解析结果（含 type / id / page / status；301/410/404 亦封装在内）
     */
    public static function resolve(
        string $path,
        int $siteId = 0,
        string $host = '',
        string $app = '',
        string $query = '',
        ?callable $trace = null
    ): ResolvedUrl {
        return self::dispatcher()->resolve($path, $siteId, $host, $app, $query, $trace);
    }

    /**
     * 测试一条 URL 并返回解析结果与规则匹配轨迹（供后台 / CLI / 其它插件复用）
     *
     * @return array{path:string,result:array<string,mixed>,trace:array<int,array<string,mixed>>}
     */
    public static function testUrl(UrlContext $ctx, string $path, string $query = ''): array
    {
        return self::scheme()->testUrl($ctx, $path, $query);
    }

    /**
     * 引擎总开关（`wise-url.enabled`）
     *
     * false 时生成侧回落查询串兜底形态，解析侧不按规则反解/不读账本。
     */
    public static function enabled(): bool
    {
        return (bool) (self::$config['enabled'] ?? true);
    }

    /**
     * 构造 URL 生成器（请求级，每次新建，避免常驻运行时串号）
     *
     * @param int|null    $siteId 站点 ID；null=配置默认（0）
     * @param string|null $prefix URL 前缀；null=`web.prefix` 配置
     * @param string|null $base   绝对 URL 基址；null=`site_base` 配置，空串=只输出路径
     * @param string|null $host   请求域名，用于空间隔离；null=空串兜底
     */
    public static function generator(?int $siteId = null, ?string $prefix = null, ?string $base = null, ?string $host = null, string $app = ''): Generator
    {
        $config = self::$config;

        return new Generator(
            self::schemes(),
            self::registry(),
            (array) ($config['fallback'] ?? []),
            $siteId ?? 0,
            Normalizer::prefix($prefix ?? (string) ($config['web']['prefix'] ?? '')),
            $base ?? (string) ($config['site_base'] ?? ''),
            $host ?? '',
            $app,
            self::enabled(),
        );
    }

    /**
     * 构造路径解析器（每次新建，避免常驻运行时缓存失效问题）
     */
    public static function dispatcher(): Dispatcher
    {
        return new Dispatcher(
            self::schemes(),
            self::aliases(),
            self::redirects(),
            self::registry(),
            self::generator(),
            self::enabled(),
        );
    }

    /**
     * 实体提供者注册表（进程级）
     */
    public static function registry(): EntityRegistry
    {
        return self::$registry ??= new EntityRegistry();
    }

    /**
     * 方案仓库（只读查询）
     */
    public static function schemes(): SchemeRepository
    {
        return self::$schemes ??= new SchemeRepository();
    }

    /**
     * 方案服务（消费方读写配置的唯一入口）
     */
    public static function scheme(): SchemeService
    {
        return self::$schemeService ??= new SchemeService(
            self::schemes(),
            self::registry(),
            self::presets(),
            self::$config,
        );
    }

    /**
     * 空间仓库（只读查询）
     */
    public static function spaces(): SpaceRepository
    {
        return self::$spaces ??= new SpaceRepository();
    }

    /**
     * 空间服务（唯一写入入口）
     */
    public static function space(): SpaceService
    {
        return self::$spaceService ??= new SpaceService(
            self::spaces(),
            self::schemes(),
            self::presets(),
            self::$config,
        );
    }

    /**
     * 前台处理器注册表（消费方在 register() 阶段写入）
     */
    public static function handlers(): HandlerRegistry
    {
        return self::$handlerRegistry ??= new HandlerRegistry();
    }

    /**
     * 注册实体类型处理器（规则反解成功后调用）
     *
     * @param string          $type    实体类型，如 `content`
     * @param string|callable $handler 处理器，`Class@method` 字符串或 callable
     * @param string          $app     消费方标识；空串 = 全局（所有空间共用），
     *                                 传 app 时只对该插件的空间生效且优先于全局注册
     */
    public static function handler(string $type, string|callable $handler, string $app = ''): void
    {
        self::handlers()->handler($type, $handler, $app);
    }

    /**
     * 注册空间内固定入口（feed / search / preview），按 app 隔离
     *
     * @param string          $path    入口路径（规范化后比较），空串=空间根入口（首页）
     * @param string|callable $handler 处理器，`Class@method` 字符串或 callable
     * @param string          $app     消费方标识；空串=全局入口
     * @param bool            $exact   true=只精确匹配该路径，不接管子路径（如 tag）
     */
    public static function entry(string $path, string|callable $handler, string $app = '', bool $exact = false): void
    {
        self::handlers()->entry($path, $handler, $app, $exact);
    }

    /**
     * 注册未命中规则时的兜底入口（过渡期交给插件自己的解析器）
     *
     * @param string          $app     消费方标识
     * @param string|callable $handler 兜底处理器，`Class@method` 字符串或 callable
     */
    public static function fallback(string $app, string|callable $handler): void
    {
        self::handlers()->fallback($app, $handler);
    }

    /**
     * 注册插件的虚拟根目录（相对插件根目录）
     *
     * 插件在 `BootServiceProvider::register()` 阶段调用；目录物理位置必须位于
     * `plugins/{ident}/` 的子目录内，由框架在解析时强制校验边界。
     *
     * @param string          $app      插件标识
     * @param string|callable $provider 相对路径（如 `root`），或
     *                                  `function (RootContext $ctx): ?string` 解析器（按空间返回相对路径 / null）
     */
    public static function rootDir(string $app, string|callable $provider): void
    {
        $app = trim($app);
        if ($app === '') {
            throw new \InvalidArgumentException('Url::rootDir() app 不能为空');
        }

        self::$rootDirs[$app] = $provider;
    }

    /**
     * 解析插件的虚拟根目录相对路径
     *
     * 未注册解析器的插件使用约定目录 `root`（目录不存在由调用方按无根目录处理）；
     * 返回值已通过相对路径语法校验，非法或 `null` 返回 `null`。
     * 本方法不访问文件系统、不拼插件绝对路径（保持 wise-url 不依赖插件内核）。
     */
    public static function rootDirFor(string $app, RootContext $ctx): ?string
    {
        $info = self::rootDirInspect($app, $ctx);

        return $info['valid'] ? $info['relative'] : null;
    }

    /**
     * 诊断用：解析虚拟根目录并返回原始值与校验状态
     *
     * `rootDirFor()` 会把「插件明确返回 null」「相对路径非法」「解析器抛异常」
     * 统一收敛为 null；诊断命令需要区分这些情况，使用本方法。
     *
     * @return array{source:string, raw:mixed, relative:?string, valid:bool, error:?string}
     *               source: registered（插件注册）/ default（未注册走约定 root）/ none（app 为空）
     */
    public static function rootDirInspect(string $app, RootContext $ctx): array
    {
        $app = trim($app);
        if ($app === '') {
            return [
                'source'   => 'none',
                'raw'      => null,
                'relative' => null,
                'valid'    => false,
                'error'    => 'app 为空',
            ];
        }

        $result = [
            'source'   => $app !== '' && isset(self::$rootDirs[$app]) ? 'registered' : 'default',
            'raw'      => self::DEFAULT_ROOT_DIR,
            'relative' => null,
            'valid'    => false,
            'error'    => null,
        ];

        if (isset(self::$rootDirs[$app])) {
            $provider = self::$rootDirs[$app];

            if (is_string($provider)) {
                $raw = $provider;
            } elseif (is_callable($provider)) {
                try {
                    $raw = $provider($ctx);
                } catch (\Throwable $e) {
                    $result['raw']   = null;
                    $result['error'] = '解析器异常：' . $e->getMessage();

                    return $result;
                }
            } else {
                $result['raw']   = null;
                $result['error'] = '解析器类型非法';

                return $result;
            }
        } else {
            $raw = self::DEFAULT_ROOT_DIR;
        }

        $result['raw'] = $raw;

        if ($raw === null) {
            $result['valid'] = true;

            return $result;
        }

        $normalized = RootFileLocator::normalizeRoot($raw);
        if ($normalized === null) {
            $result['error'] = '相对路径非法（需为插件内相对子目录，如 root / root/space-1）';

            return $result;
        }

        $result['relative'] = $normalized;
        $result['valid']    = true;

        return $result;
    }

    /**
     * 别名仓库（手工别名 / history / current 索引）
     */
    public static function aliases(): AliasRepository
    {
        return self::$aliases ??= new AliasRepository();
    }

    /**
     * 手工跳转仓库（301 规则）
     */
    public static function redirects(): RedirectRepository
    {
        return self::$redirects ??= new RedirectRepository();
    }

    /**
     * 内置方案集合（只读）
     */
    public static function presets(): Preset
    {
        return self::$presets ??= new Preset((array) (self::$config['presets'] ?? []));
    }

    /**
     * 当前生效配置
     *
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        return self::$config;
    }

    /**
     * 测试隔离：清空进程内状态
     */
    public static function reset(): void
    {
        self::$registry      = null;
        self::$schemeService = null;
        self::$spaceService  = null;
        self::$schemes         = null;
        self::$spaces          = null;
        self::$handlerRegistry = null;
        self::$aliases         = null;
        self::$redirects     = null;
        self::$presets       = null;
        self::$rootDirs      = [];
        self::$config        = [];
        \wise\url\core\Token::reset();
    }
}
