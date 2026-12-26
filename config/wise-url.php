<?php
/**
 * wise-url 默认配置
 *
 * 宿主在 config/wise-url.php 中覆盖，mergeConfig() 递归合并且宿主优先。
 */
return [
    // 总开关：false 时生成侧直接回落查询串形态（Generator 不查方案），
    // 解析侧不按规则反解 / 不读账本（Dispatcher 返回 notFound，由宿主的旧路由承接）。
    'enabled' => true,

    // 绝对 URL 基址（协议 + 域名，无尾斜杠）。
    // 仅在「无请求上下文（CLI / 队列）」时作为兜底：`wise_url(..., true)` /
    // `Url::to()` 在拿不到请求 origin 时用它补全，否则「绝对地址」会静默退化为相对路径。
    // 宿主按需覆盖为 `https://www.example.com`；留空 = 只输出路径（保持旧行为）。
    'site_base' => '',

    // ── 路由挂载 ──────────────────────────────────────────────
    // 包不自动注册 catch-all（避免全局副作用），由宿主在应用 route 文件调用：
    //   \wise\url\http\CatchAllRoute::register($prefix, $handler);
    'web' => [
        // 包路由总开关：仅控制 RouteRegistrar，不影响生成/解析
        'enable' => true,
        'app'    => '',
        'prefix' => '',
        'groups' => [
            // 全局 URL 控制台（唯一写空间入口）
            'admin' => [
                'enable' => true,
                'prefix' => 'admin/url',
            ],
        ],
    ],

    // ── URL 空间（host + prefix）──────────────────────────────
    // 一个空间 = 一个对外入口（域名 + 前缀），归属唯一消费方（app）。
    // 空间是前台 URL 的唯一入口：未命中空间的请求一律 404（不再回落“默认插件”）。
    'space' => [
        // 总开关：false 时前台不做空间解析（等于前台 404），宿主仍可显式调用 SpaceService
        'enable'            => false,
        // 主域名标识：宿主应覆盖为 app.app_host。空 host 根空间只服务该域名，
        // 其它域名必须显式绑定 host 才能命中；www / 非 www 归一由服务器处理。
        'primary_host'      => '',
        // 生成绝对 URL 时使用的协议
        'scheme'            => 'https',
        // 创建空间时自动导入的方案（找不到则回落到 system.html）
        'default_preset'    => 'system.html',
        // 是否允许 `*.example.com` 通配域名
        'allow_wildcard'    => true,
        // 域名白名单（空 = 不限制；生产建议显式配置）
        'allowed_hosts'     => [],
        // 系统保留前缀：仅对主域名空间（空 host）禁止占用，避免截胡后台/接口；
        // 绑定具体域名后允许使用（只在该域名下生效），校验层只给 warning 提示。
        // 实现见 SpaceValidator，与宿主注释保持一致。
        'reserved_prefixes' => ['admin', 'api', 'plugin', 'member', 'install', 'captcha', 'statics'],
        // 控制台域名候选（宿主/插件覆盖；留空时使用已存在空间里的域名）
        'host_options'      => [],

        // ── 重复内容校验 ──────────────────────────────────────
        // 同一份内容不得有两个可达入口（同项目多域名 / 同前缀跨域 / 多条 canonical）。
        //   off     关闭
        //   warn    只提示，允许保存
        //   enforce 直接拒绝保存（默认；与宿主默认一致，避免包/宿主漂移）
        'unique_content'    => 'enforce',    ],

    // ── 运行模式 ──────────────────────────────────────────────
    // 方案级 mode 决定该方案的解析/落库行为（方案未显式声明 mode 时取此默认值）：
    //   stateless : 不落账本，仅规则生成 + 正则反解（不读 alias/current/history/手工 301）
    //   tracked   : 落 history + alias，支持旧 URL 301 / 410 与手工 301（不依赖 current）
    //   indexed   : tracked + current 索引（O(1) 解析，解析时优先查 current）
    'mode' => 'tracked',

    // ── 常规插件 URL 归一（/plugin/{ident}/... → URL 空间地址）──
    // 只作用于声明了 #[Canonical] 的前台方法，后台控制器不受影响。
    //   redirect：满足条件即 301（默认）
    //   log     ：只记日志不跳，用于上线前核验目标是否合理
    //   off     ：完全不处理
    'legacy' => [
        'mode' => 'redirect',
    ],

    // 默认后缀（规则模板中的 {suffix} 取此值；为空表示无后缀）
    'suffix' => '.html',

    // ── 切换确认令牌 ──────────────────────────────────────────
    // 预演后签发，切换时必须携带；为空时回落到 app.app_key
    'token_secret' => '',
    'token_ttl'    => 600,

    // ── 形状冲突检测 ──────────────────────────────────────────
    'shape' => [
        // {catdir} 允许的最大跨段深度，用于保存期冲突检测
        'catdir_max_depth' => 5,
    ],

    // ── 历史 URL 清理 ─────────────────────────────────────────
    'history' => [
        // 有命中的历史行保留天数
        'retain_days'      => 180,
        // hit_count=0 的历史行保留天数，0 = 立即清理
        'retain_zero_hits' => 30,
        // 墓碑行（orphan=1）永不清理，否则 410 会退化为 404
        'keep_orphan'      => true,
    ],

    // ── 查询串兜底 ────────────────────────────────────────────
    // 伪静态不可用（无 rewrite）时输出的动态形态，固定不可配置模板段，
    // 这里只声明各类型的路由地址。
    //
    // 必须是消费方的**插件传输层**地址（`plugin/{ident}/{controller}/{action}`），
    // 不能是插件自建的全局前缀路由。
    'fallback' => [
        'content'  => 'plugin/wisecms/content/detail',
        'category' => 'plugin/wisecms/category/index',
        'tag'      => 'plugin/wisecms/tag/index',
        'page'     => 'plugin/wisecms/page/detail',
    ],

    // ── 内置方案（Preset）─────────────────────────────────────
    // id = {owner}.{name}；只读，选中后复制入库；升级不覆盖已入库方案。
    // 规则写法：| 左边为第 1 页（不含 {page}），右边为第 N 页（必须含 {page}）。
    'presets' => [
        'system.html' => [
            'owner'   => 'system',
            'version' => '1.0',
            'label'   => '伪静态 .html',
            'mode'    => 'tracked',
            'suffix'  => '.html',
            'rules'   => [
                'content'  => '/article/{catdir}/{slug}.html',
                'page'     => '/page/{alias}.html',
                'category' => '/category/{catdir}/|/category/{catdir}/list_{page}.html',
                'tag'      => '/tag/{alias}/|/tag/{alias}/list_{page}.html',
            ],
        ],
        'system.directory' => [
            'owner'   => 'system',
            'version' => '1.0',
            'label'   => '目录式',
            'mode'    => 'tracked',
            'suffix'  => '',
            'rules'   => [
                'content'  => '/article/{catdir}/{slug}/',
                'page'     => '/page/{alias}/',
                'category' => '/category/{catdir}/|/category/{catdir}/page/{page}/',
                'tag'      => '/tag/{alias}/|/tag/{alias}/page/{page}/',
            ],
        ],
        'system.archive' => [
            'owner'   => 'system',
            'version' => '1.0',
            'label'   => '归档式（年/月）',
            'mode'    => 'tracked',
            'suffix'  => '.html',
            'rules'   => [
                'content'  => '/archive/{year}/{month}/{id}.html',
                'category' => '/category/{catdir}/|/category/{catdir}/list_{page}.html',
                'tag'      => '/tag/{alias}/|/tag/{alias}/list_{page}.html',
            ],
        ],
    ],
];
