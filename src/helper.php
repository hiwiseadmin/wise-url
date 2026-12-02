<?php

declare(strict_types=1);

/**
 * wise-url 辅助函数
 *
 * 常驻运行时 boot 会重复 include，必须 function_exists 包裹。
 *
 * 这一组函数是「请求感知」的一层糖：视图与插件代码用它生成链接，
 * 就会自动跟随**当前请求命中的 URL 空间**（`request->url_space`）与**伪静态方案**，
 * 不需要在模板里写死 `/features`、`/tag` 这类路径，也不需要每次换前缀都改模板。
 *
 * 两类产物分工（`$absolute` 决定「绝对地址 / 路径」，两个函数默认都返回绝对地址）：
 *   - {@see wise_url()}：实体 URL（内容 / 栏目 / 标签 / 单页），
 *     按空间的生效方案渲染，伪静态与分页差异由方案决定；
 *   - {@see wise_url_entry()}：空间内固定入口（首页 / tag / search / feed / 插件自有页面），
 *     不参与规则渲染，只跟随空间前缀。
 *
 * 空间引用（`$space`）三种形态：`null`=当前请求空间；`string`=当前空间且 app 匹配；
 * `array`=完全显式（app / site_id / prefix / host / base），不读 Request，CLI 可用。
 */

if (!function_exists('wise_url_space')) {
    /**
     * 当前请求命中的 URL 空间
     *
     * 由宿主的 `SpaceDispatch` 在调用插件处理器前写入 `request->url_space`；
     * 控制台 / 队列 / 无空间请求返回 null（调用方据此回落旧行为）。
     *
     * @param string|null $app 期望的消费方标识（如 `wisecms`）；null/空串 = 任意插件空间
     *
     * @return array{app:string,site_id:int,prefix:string,host:string}|null
     */
    function wise_url_space(?string $app = null): ?array
    {
        $space = null;

        try {
            if (function_exists('request')) {
                $request = request();

                if (isset($request->url_space) && is_array($request->url_space)) {
                    $space = $request->url_space;
                }
            }
        } catch (\Throwable) {
            // 无请求上下文（CLI / 队列 / 常驻运行时初始化阶段）：退化为「无空间」
        }

        return \wise\url\core\SpaceLink::match($space, $app);
    }
}

if (!function_exists('wise_url_prefix')) {
    /**
     * 当前空间前缀（`/` 或 `/xxx/`）；未命中空间返回 `/`
     *
     * @param string|null $app 期望的消费方标识
     */
    function wise_url_prefix(?string $app = null): string
    {
        return \wise\url\core\SpaceLink::prefix(wise_url_space($app));
    }
}

if (!function_exists('wise_url_entry')) {
    /**
     * 空间内固定入口地址
     *
     * 模板里凡是「站点自己的页面」都走它，不要手写路径：
     *
     *   wise_url_entry();                            // 空间首页：https://a.com/blog/
     *   wise_url_entry('features');                  // https://a.com/blog/features
     *   wise_url_entry('features#crud');              // 带锚点
     *   wise_url_entry('search', ['keyword'=>'x']);   // 带查询参数
     *   wise_url_entry('features', [], '', null, false);              // 只要路径：/blog/features
     *   wise_url_entry('features', [], '', ['prefix' => '/docs/', 'host' => 'docs.a.com']);
     *
     * 未命中空间（wise-url 未启用 / 请求不在空间内）时按根空间输出，
     * 与改造前手写路径完全一致，便于灰度回滚。
     *
     * `$absolute = true`（默认）的基址规则：
     *   - 当前空间 → **当前请求的 origin**（同前缀不同域名时天然正确），无请求上下文时退到配置 `site_base`；
     *   - 显式空间 → 只用 `base` / `https://{host}`，都没有就返回路径（**不猜域名**，避免指错域）。
     *
     * @param string                                  $path     空间内入口路径（相对），`''` = 空间首页；可带 `#锚点`
     * @param array<string, mixed>                    $query    查询参数
     * @param string                                  $fragment 锚点（不含 `#`；`$path` 已带 `#` 时可省略）
     * @param string|array<string, mixed>|null        $space    null=当前空间；string=按 app 过滤当前空间；array=显式空间
     * @param bool                                    $absolute true=绝对地址（默认）；false=只返回路径
     */
    function wise_url_entry(
        string $path = '',
        array $query = [],
        string $fragment = '',
        string|array|null $space = null,
        bool $absolute = true
    ): string {
        if (is_array($space)) {
            // 显式空间：给多少用多少，不与当前空间合并
            $ref  = \wise\url\core\SpaceLink::fromArray($space);
            $base = $ref['base'];

            if ($base === '' && $ref['host'] !== '') {
                $base = 'https://' . $ref['host'];
            }
        } else {
            $ref  = wise_url_space($space);
            $base = '';

            if ($absolute) {
                try {
                    $base = rtrim((string) request()->domain(), '/');
                } catch (\Throwable) {
                    // 无请求上下文（CLI / 队列）：退到配置基址
                }

                if ($base === '') {
                    $base = rtrim((string) (\wise\url\Url::config()['site_base'] ?? ''), '/');
                }
            }
        }

        $url = \wise\url\core\SpaceLink::entry($ref, $path, $query, $fragment);

        return $absolute ? \wise\url\core\SpaceLink::absolute($url, $base) : $url;
    }
}

if (!function_exists('wise_url_context')) {
    /**
     * 构造当前请求的消费方上下文
     *
     * 命中空间时用空间上的 `site_id` / `prefix` / `host`；
     * 未命中时回落到 `wise-url` 配置（`web.prefix` / `site_base`），
     * 也就是改造前 `Url::path()/to()` 的默认行为。
     *
     * @param string|null $app    消费方标识；null = 取当前空间归属（无空间则空串）
     * @param int|null    $siteId 站点 ID；null = 当前空间站点（无空间则 0）
     * @param string|null $prefix URL 前缀；null = 当前空间前缀（无空间则配置默认）
     * @param string|null $host   域名维度；null = 当前空间域名
     * @param string|null $base   绝对地址基址；null = 配置 `site_base`
     * 
     * @return \wise\url\core\UrlContext
     */
    function wise_url_context(
        ?string $app = null,
        ?int $siteId = null,
        ?string $prefix = null,
        ?string $host = null,
        ?string $base = null
    ): \wise\url\core\UrlContext {
        $space  = wise_url_space($app);
        $config = \wise\url\Url::config();

        return \wise\url\Url::context(
            $app ?? (string) ($space['app'] ?? ''),
            $siteId ?? (int) ($space['site_id'] ?? 0),
            $prefix ?? (string) ($space['prefix'] ?? ($config['web']['prefix'] ?? '/')),
            $host ?? (string) ($space['host'] ?? ''),
            $base ?? (string) ($config['site_base'] ?? '')
        );
    }
}

if (!function_exists('wise_url')) {
    /**
     * 生成实体 URL（绝对地址 / 相对路径，默认按当前请求空间取上下文）
     *
     * 用法示例：
     *   wise_url('content', $content);                            // https://example.com/blog/article/news/hello.html
     *   wise_url('content', $content, 1, null, false);             // blog/article/news/hello.html（相对路径）
     *   wise_url('content', $content, 2);                          // 第 2 页（需 archive 规则）
     *   wise_url('category', ['catid' => 3, 'catdir' => 'news']);  // 数组实体亦可
     *   wise_url('content', $content, 1, 'wisecms');                // 只认 wisecms 的空间上下文
     *   wise_url('content', $content, 1, [                          // 显式空间（跨空间 / CLI）
     *       'site_id' => 2, 'prefix' => '/blog/', 'host' => 'b.com', 'base' => 'https://b.com',
     *   ]);
     *
     * @param string                             $type     实体类型，如 `content` / `category` / `tag`
     * @param mixed                              $entity   实体对象或数组，由对应 Provider 的 tokens() 取值
     * @param int                                $page     页码，1 为首页（默认）
     * @param string|array<string, mixed>|null   $space    空间引用：null=当前空间；string=按 app 过滤；array=显式空间
     * @param bool                               $absolute true=绝对地址（默认）；false=含前缀的相对路径（无前导斜杠）
     *
     * 基址（`$absolute=true`）：显式空间用 `base` / `https://{host}`（都没有则返回路径，不猜域名）；
     * 当前空间用请求 origin，无请求上下文时退到配置 `site_base`。
     */
    function wise_url(
        string $type,
        $entity,
        int $page = 1,
        string|array|null $space = null,
        bool $absolute = true
    ): string {
        if (is_array($space)) {
            // 显式空间：基址只认 base / https://{host}，都没有就返回路径（不猜域名）
            $ref  = \wise\url\core\SpaceLink::fromArray($space);
            $base = $ref['base'];

            if ($base === '' && $ref['host'] !== '') {
                $base = 'https://' . $ref['host'];
            }

            $ctx = \wise\url\Url::context($ref['app'], $ref['site_id'], $ref['prefix'], $ref['host'], $base);
        } else {
            $ctx = wise_url_context($space);

            // 当前空间要绝对地址时：请求 origin 优先（同前缀不同域名天然正确），
            // 无请求上下文（CLI / 队列）再退到配置 site_base —— 否则「绝对地址」会静默退化为路径。
            if ($absolute && $ctx->base === '') {
                try {
                    $base = rtrim((string) request()->domain(), '/');
                } catch (\Throwable) {
                    $base = '';
                }

                if ($base === '') {
                    $base = rtrim((string) (\wise\url\Url::config()['site_base'] ?? ''), '/');
                }

                if ($base !== '') {
                    $ctx = $ctx->withBase($base);
                }
            }
        }

        return $absolute
            ? \wise\url\Url::toFor($ctx, $type, $entity, $page)
            : \wise\url\Url::pathFor($ctx, $type, $entity, $page);
    }
}

if (!function_exists('wise_url_resolve')) {
    /**
     * 解析路径为实体（等价于 `Url::resolve()`，默认按当前请求空间解析）
     *
     * 用法示例：
     *   $r = wise_url_resolve('article/news/hello.html');
     *   // $r->type = 'content'; $r->id = 12; $r->status = 200
     *
     *   $r = wise_url_resolve('article/news/hello.html', 0, 'www.example.com');
     *   // 多域名站点跨站解析时显式传 host，否则默认取当前空间域名
     *
     *   if ($r->isRedirect()) { return redirect($r->redirect, $r->status); }
     *
     * @param string $path   待解析路径，不含查询串与锚点
     * @param int    $siteId 站点 ID，0=当前空间站点（无空间时 0=默认站点）
     * @param string $host   当前请求域名；空串=当前空间域名（空空间标识=主域名）
     *
     * @return \wise\url\http\ResolvedUrl 解析结果（含 type / id / page / status）
     */
    function wise_url_resolve(string $path, int $siteId = 0, string $host = ''): \wise\url\http\ResolvedUrl
    {
        $space = wise_url_space();

        return \wise\url\Url::resolve(
            $path,
            $siteId > 0 ? $siteId : (int) ($space['site_id'] ?? 0),
            $host !== '' ? $host : (string) ($space['host'] ?? '')
        );
    }
}
