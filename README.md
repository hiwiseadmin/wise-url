# wiseadmin/wise-url — 方案化 URL 规则引擎

> 适用：WiseAdmin 1.0+ / PHP 8.1+ / ThinkPHP 8
> 状态：稳定
> 可独立使用：是（生成/解析内核无框架依赖；宿主负责控制器与兜底路由）
> 一句话：插件只贡献「实体类型 + token 取值」，URL 形态由**方案（Scheme）**描述，可切换、可回滚
> 直接依赖：`topthink/framework`、`topthink/think-orm`、`wiseadmin/wise-support`、`ext-mbstring`
> 可选依赖：`topthink/think-migration`
> 生态入口：[WiseAdmin 框架](https://www.wiseadmin.top/) · [文档](https://docs.wiseadmin.top/) · Demo：`composer create-project wiseadmin/framework`

## 它解决什么问题

传统做法里每个插件自己拼 URL、自己写正则反解，换规则就要改代码，已有链接容易变成死链。`wise-url` 把这三件事收口：

- 生成与解析共用同一份模板，杜绝两套规则漂移；
- 空间由 `host + prefix + site_id` 唯一确定：域名、应用、站点隔离与 URL 空间边界统一收口；
- 规则改动走“预演 → 确认 → 切换 → 回滚”，旧 URL 自动 301；
- 提供无 UI 的前端 ES Module，方便宿主自建编辑页。

完整设计见开发仓 `docs/wise-url-design.md`（不随发布包分发）；可复制片段见 `docs/recipes/`（开发仓目录，发布包内不包含）。

## 核心特性

| 能力 | 说明 |
|---|---|
| 方案化规则 | PHPCMS v9 风格 `{token}` 模板，内置方案可导入、可自定义 |
| 前缀隔离 | `app + site_id + prefix` 唯一确定一个 URL 空间 |
| 历史 301 | 改 slug / 换栏目写入 history，旧链 301 到新地址 |
| 墓碑 410 | 删除实体保留墓碑行，命中返回 410 而非 404 |
| 方案切换协议 | 服务端强制预演 + HMAC 确认令牌 + 行锁 + 可反复回滚 |
| Agent 友好 CLI | 所有命令支持 `--json`、固定退出码、永不交互提问 |
| 无 UI 前端模块 | 仅提供请求封装与预览挂载，不注入样式/布局/CSS 类 |

## 安装

```bash
composer require wiseadmin/wise-url
php think migrate:run
```

## 5 分钟最小示例

### 1. 注册实体类型

```php
use wise\url\http\EntityProviderInterface;

final class ContentUrlProvider implements EntityProviderInterface
{
    public function type(): string { return 'content'; }

    public function tokens($entity): array
    {
        return [
            'id'     => $entity->id,
            'catid'  => $entity->catid,
            'slug'   => $entity->slug,
            'catdir' => $this->catdir((int) $entity->catid),
            'year'   => date('Y', strtotime($entity->create_time)),
            'month'  => date('m', strtotime($entity->create_time)),
        ];
    }

    public function resolve(array $tokens, int $siteId = 0): ?array
    {
        $row = isset($tokens['id'])
            ? Content::find((int) $tokens['id'])
            : Content::where('slug', $tokens['slug'] ?? '')->find();
        return $row?->toArray();
    }

    public function find(int $id) { return Content::find($id); }
    public function paginated(): bool { return false; }
    public function ids(): iterable { return Content::whereNull('delete_time')->column('id'); }
    public function count(): int { return Content::whereNull('delete_time')->count(); }
}

// 插件 ServiceProvider::boot()
// 第二参写自己的插件 ident：provider 表按 (app, type) 隔离，同 type 不会与别的插件互相覆盖
\wise\url\Url::extend(new ContentUrlProvider(), 'myplugin');
```

多站点插件建议同时实现 `wise\url\http\SiteScopedEntityProviderInterface`（继承
`EntityProviderInterface`，额外提供 `idsForSite($siteId)` / `countForSite($siteId)`）。
`wise:url:rebuild` 和方案切换预演会优先按当前 `site_id` 取数，避免把 A 站实体写进 B 站索引。

### 2. 生成与解析

```php
Url::path('content', $content);        // article/news/hello.html
Url::to('content', $content);          // https://example.com/article/news/hello.html
wise_url('content', $content);         // helper

$r = Url::resolve('article/news/hello.html');
// ResolvedUrl { type: content, id: 12, page: 1, status: 200 }
// 历史 URL → status 301 + redirect；已删除实体 → status 410
```

forward 到控制器由宿主完成：

```php
$r = Url::resolve($path);
if ($r->isRedirect()) {
    return redirect($r->redirect, $r->status);
}
return match ($r->type) {
    'content' => app(ContentController::class)->detail($r->id),
};
```

### 3. 挂载兜底路由

包**不自动注册** catch-all，宿主在自己的 route 文件末尾声明：

```php
\wise\url\http\CatchAllRoute::register('cms', 'plugin\wisecms\controller\index\Url@dispatch');
```

### 4. 第三方插件接入清单

按下面顺序接入即可；`wisedocs` 是完整参考实现：

1. **定 `site_id` 语义**：插件内部站点 id；`0` 保留给插件默认首页（portal）。空间行只描述 `app + site_id + host + prefix`，插件不读 `prefix` 做业务归属判断。框架校验只拒绝**负数**（`0` 合法 = 全局 / 插件默认站点）。
2. **建空间**：seeder / 控制台写 `app=插件ident`、`site_id=业务站点`、`host/prefix`、`preset`。多站点插件务必实现 `SiteScopedEntityProviderInterface`，否则重建索引会跨站串数据。
3. **注册前台处理器**（`BootServiceProvider::boot()`）：
   ```php
   Url::extend(new DocEntityProvider('doc'), 'myplugin');   // 第二参写插件 ident，避免同名 type 互相覆盖
   Url::preset('html', [
       'suffix' => '.html',
       'rules'  => ['doc' => '/{slug}.html'],
   ], 'myplugin');
   Url::handler('doc', Index::class . '@spaceDetail', 'myplugin');   // 按 app 注册，避免同名 type 互相覆盖
   Url::entry('search', Index::class . '@search', 'myplugin');
   Url::fallback('myplugin', Index::class . '@spaceDispatch');
   ```
   实体走规则，固定入口走 `entry()`，未命中才走 fallback。
  注册了 fallback 且**本空间生效方案里没有任何「已注册 handler 的类型」**时，整段交给 fallback（未 Provider 化的插件不会误走规则引擎）；判定按空间生效方案，**不是**全局 `hasHandlers()`。
4. **生成链接**：实体页用 `wise_url('doc', $entity)` / `Url::pathFor()`；固定入口用 `wise_url_entry()`。跨站/后台传 `['app'=>'myplugin','site_id'=>$siteId]` 或 `wise_url_space_ref()`，不传 `prefix`。
5. **常规插件 URL 的 301**：实现 `plugin\contract\CanonicalEntityInterface`，在只读方法上写 `#[CanonicalEntity(Provider::class)]`；provider 只返回 `site_id`、前缀后路径、查询参数，框架负责合成目标 URL。
   `query()` **整体保留**请求参数，只剔除已经进入目标路径的 `slug` / `project` 与框架路由键 `plugin` / `path`；
   不要维护「页面消费哪些参数」的白名单（新增参数漏同步 = 301 后状态静默丢失）。301 目标是绝对地址。
6. **后台方案编辑**：复用 `/statics/plugins/wise-url/js/url-api.js` 与 `url-preview.js`；包不提供控制器，按 `docs/recipes/controller-example.md` 自建 API。`wisedocs` 插件的 URL 编辑页是参考实现（控制器 + provider + 视图 + 菜单权限）。
7. **验证**：`php scripts/run-package-tests.php --only=wise-url`、`php think wise:url:rebuild --app=... --site=... --prefix=...`，并用 `curl -I` 检查旧入口 301。

参考实现：`wisedocs` 插件的 `BootServiceProvider`、`provider/DocEntityProvider`、`provider/CategoryEntityProvider`、`service/CanonicalEntityProvider`、`controller/Url` 与 `view/index/category.html`（均在 `wisedocs` 插件源码内，不在本包发布范围）。

## 模板 / 视图里生成链接

视图里**不要手写路径**（`href="/features"`、`href="/cms/..."`）：一旦站点挂到子前缀空间（`/blog/`）或换了域名，硬编码路径会跳出空间。统一用下面这组 helper，它按当前请求命中的空间（`request->url_space`，由宿主 `SpaceDispatch` 写入）生成地址，模板零改动即可跟随空间与伪静态配置：

| 函数 | 产物 | 说明 |
|---|---|---|
| `wise_url_entry($path, $query, $fragment, $space, $absolute)` | 空间内固定入口 | 首页 `''`、`tag`、`search`、`feed`、插件自有页面；只跟随空间前缀，不走规则模板；`$absolute=true`（默认）绝对地址，`false` 路径 |
| `wise_url($type, $entity, $page, $space, $absolute)` | 实体 URL | 按空间生效方案渲染（伪静态 / 分页）；`$absolute=true`（默认）绝对地址，`false` 相对路径 |
| `wise_url_resolve($path, $siteId, $host)` | `ResolvedUrl` | 默认按当前空间站点 / 域名解析 |
| `wise_url_space($app)` | 空间数组 / null | 判断「当前是否在空间内」；`$app` 用于避免套用别的插件空间 |
| `wise_url_space_ref($app, $siteId, $base)` | 不透明空间引用 / null | **按 `app + site_id` 查表**，插件不读 `prefix`；`site_id=0` = 插件默认首页 |
| `wise_url_prefix($app)` | `/` 或 `/blog/` | 仅兼容旧代码；新代码不要用它拼业务 URL |
| `wise_url_context(...)` / `wise_url_context_for($app, $siteId)` | `UrlContext` | 需要直接调 `Url::pathFor()` 等底层 API 时用；后者按 `app + site_id` 解析 |
| `wise_url_scheme()` | `http` / `https` | 读取 `wise-url.space.scheme` |

`$space` 四种形态（**语义互斥**）：

| 形态 | 含义 | 读 `request` |
|---|---|---|
| `null` | 当前请求命中的空间 | 是 |
| `'wisecms'` | 当前空间且 `app` 必须匹配（不匹配 → 根路径） | 是 |
| `['app'=>'wisedocs', 'site_id'=>2]` | **业务引用（推荐）**：引擎按 `app + site_id` 查表补齐 `prefix` / `host`；未命中返回空串 | 否（CLI / 队列可用） |
| `['app'=>?, 'site_id'=>?, 'prefix'=>?, 'host'=>?, 'base'=>?]` | **完全显式**：缺失键取固定默认（`''`/`0`/`'/'`/`''`/`''`），绝不拿当前空间补齐 | 否（CLI / 队列可用） |

`$absolute = true` 的基址规则：

| 空间 | 基址来源 | 缺失时 |
|---|---|---|
| 当前空间（`null` / `'app'`） | 当前请求的 origin（同前缀多域名时天然正确） | 退到配置 `site_base`，仍为空则返回路径 |
| 显式 `array` | `base`，其次 `https://{host}` | **只返回路径**（不猜域名，避免指错域） |

```html
<!-- ThinkPHP 模板：同一套模板适配 `/`、`/blog/`、独立域名三种形态（默认都输出绝对地址） -->
<a href="{:wise_url_entry()}">首页</a>
<a href="{:wise_url_entry('features')}">产品特性</a>
<a href="{:wise_url_entry('features#crud')}">判定规则</a>
<a href="{:wise_url_entry('search', ['keyword' => $kw])}">搜索</a>
<a href="{:wise_url('content', $item)}">{$item.title}</a>
<!-- 只要路径（如 data-href / 前端二次拼装 / 站内相对链接） -->
<a href="{:wise_url_entry('features', [], '', null, false)}">产品特性（相对）</a>
<a href="{:wise_url('content', $item, 1, null, false)}">{$item.title}（相对）</a>
<!-- 跨空间：推荐只传 app + site_id，前缀与域名由引擎查表补齐 -->
<a href="{:wise_url_entry('features', [], '', ['app' => 'wisedocs', 'site_id' => 2])}">文档中心</a>
<!-- 完全显式引用（旧写法）仍然支持 -->
<a href="{:wise_url_entry('features', [], '', ['prefix' => '/docs/', 'host' => 'docs.example.com'])}">文档中心</a>
```

约定与边界：

- `wise_url_entry()` 未命中空间（`space.enable=false` / 未走空间入口）时按根空间输出，与手写路径完全一致，可直接灰度回滚；
- 外链（`https://`、`mailto:`、`//cdn`）原样返回；已写全前缀的路径不会重复拼接；
- 后台路由（`/plugin/...`、`/admin/...`）**不属于空间**，不要用这些函数；
- 传 `'wisecms'` 是「当前空间必须属于该 app」，**不是**切换空间：不匹配时按根空间输出；要生成**别的插件空间**的地址，优先用 `['app'=>'wisedocs','site_id'=>2]`（引擎查表，插件不读前缀），完全显式数组仍兼容但需要自行保证三元组与空间行一致；
- 只做「合成」、不读 Request 的纯逻辑在 `wise\url\core\SpaceLink`，可在无请求上下文（CLI / 单测）里直接使用。

> 迁移：原 `wise_url_path($type, $entity, $page, $space)` 已并入 `wise_url(..., $absolute: false)`；
> 绝对地址仍用 `wise_url($type, $entity, $page, $space)`（`$absolute` 默认 `true`）。

## 消费方隔离

所有**配置类**读写通过 `UrlContext` 收敛（`app` + `site_id` + `prefix`）：

```php
$ctx = Url::context('wisecms', 0, '/cms/');

Url::pathFor($ctx, 'content', $content);
$scheme = Url::schemes()->active($ctx);                       // 只读自己的（或全局）方案
Url::schemes()->importPreset($ctx, 'system.html', $preset);   // 前缀被占用 → URL_PREFIX_TAKEN
Url::schemes()->activate($ctx, $schemeId);                    // 非本消费方 → URL_SCOPE_DENIED
```

| 数据 | 按 app 隔离 | 原因 |
|---|---|---|
| `scheme` / `rule` / `prefix` | 是 | 配置属于消费方，跨方读写应拒绝 |
| `alias` / `history` / `current` | 否 | 同一 URL 空间内一个路径只能对应一个实体，再按 app 切分会产生解析歧义 |

解析侧（`activeByPrefix` / `allPrefixes`）不带 app 约束，因为请求进来时只有路径，没有消费方身份。

## 方案切换协议

切换**不能跳过预演**，护栏在服务层而非界面：

```php
$ctx = Url::context('wisecms', 0, '/cms/');

$report = Url::scheme()->previewSwitch($ctx, $targetSchemeId);
// $report->ruleDiff / affectedEntities / errors / canSwitch() / confirmToken

if (!$report->canSwitch()) {
    // 渲染 $report->errors 给操作者
}
$result = Url::scheme()->switchScheme($ctx, $targetSchemeId, $report->confirmToken);
// $result->code = URL_SWITCH_DONE

Url::scheme()->rollback($ctx);   // 回到上一方案，可反复回滚
```

| 保障 | 实现 |
|---|---|
| 跳过预演直接切 | HTTP/Web 与服务调用一律校验 HMAC 令牌，缺失/过期 → `URL_CONFIRM_REQUIRED`；`force` 仅在 CLI 非协程应急时跳过令牌（仍校验规则、目标方案归属并写审计日志），HTTP 传入会被忽略 |
| 并发切换 | 事务 + `SELECT ... FOR UPDATE` 行锁，同一前缀串行 |
| 误操作回滚 | `prev_scheme_id` 与 `active_scheme_id` 互换 |
| 跨消费方越权 | 绑定行或目标方案的 `app` 不属于当前上下文 → `URL_SCOPE_DENIED` |
| 规则自身冲突 | 预演与执行阶段均校验规则，冲突时 `canSwitch=false` 不签发令牌 |
| 导入即上线 | 不会：前缀已绑定时导入只创建方案，需显式切换 |
| 清空全部规则 | `updateRules([])` / `importPreset()` 拒绝空规则（`URL_RULE_INVALID`） |
| 写入中断 | 停用 + 写入 + 版本递增同事务，失败保留旧规则 |

> 生产部署：`token_secret` 未配置且 `app.app_key` 为空时，包会首次生成随机密钥写入 `runtime/wise-url.secret`。多机负载均衡下各机密钥不同、令牌不通用，**必须显式配置 `token_secret`**。

## 虚拟根目录与根级文件（sitemap / robots / 站长验证）

多域名绑定不同插件时，`public/` 根只有一份：把 `sitemap.xml`、`robots.txt`、百度/谷歌验证文件写进 `public/` 会被 Web 服务器直接返回（`.htaccess` 的 `!-f` / Nginx `try_files`），既无法按域名隔离，也会遮蔽空间入口。这类**按空间分叉的根级文件**由插件提供**虚拟根目录**，在 URL 空间调度内输出。

**约定**

- 目录物理位置必须在插件目录内（`plugins/{ident}/` 的**真子目录**）；wise-url 不存配置、不提供后台 UI。
- 默认目录：`plugins/{ident}/root/`（未注册解析器即生效；目录不存在视为无根目录并放行，**无需为目录注册**）。
- 需要自定义或按空间区分时，在插件 `BootServiceProvider::register()` 注册解析器，返回**相对插件根目录的相对路径**（正斜杠、禁前导 `/` / `..` / `\`；`null` = 本空间无根目录）：

```php
// 所有空间共用 plugins/myplugin/root/
\wise\url\Url::rootDir('myplugin', 'root');

// 按空间区分：插件自己保存映射（config / 自有表均可），wise-url 不关心存储方式
\wise\url\Url::rootDir('myplugin', static function (\wise\url\core\RootContext $ctx): ?string {
    return $ctx->spaceId > 0 ? 'root/space-' . $ctx->spaceId : 'root';
});
```

`RootContext` 字段：`app`、`host`、`prefix`、`entry`（`space` = URL 空间入口 / `plugin` = `/plugin/{ident}/` 入口）、`siteId`、`spaceId`。`/plugin/{ident}/<file>` 与绑定域名的空间入口共用同一解析器。

**匹配与优先级**

- 只接管**单段、带扩展名、文件名合规且真实存在**于虚拟根目录的文件；目录请求、多段路径、不存在文件一律放行。
- 优先级：空间侧 `根文件 → entries → 规则 → fallback`；插件路由侧 `根文件 → 控制器路由`。根目录放了 `sitemap.xml` 实体文件时会覆盖同名 `Url::entry('sitemap.xml', ...)`。
- 框架响应：`GET/HEAD` 否则 `405`；扩展名白名单（`wise-url.root_file.extensions`，默认不含 `svg`，按需配置并自行审查安全）；超 `max_size` 返回 `413`；支持 `ETag` / `Last-Modified` → `304`；`Cache-Control` 按扩展名覆盖（`root_file.cache_control`）；`X-Content-Type-Options: nosniff`；只读输出，永不 `include`。
- 根目录不可越出插件目录（`realpath` 校验，防 `../` 与软链逃逸、禁止指向插件根目录本身）。

**物理文件限制**

- `public/` 根只放全局共享资产（`statics/`、`uploads/`、`favicon.ico` 等）；**不要**把按域名分叉的根文件写入 `public/` 根。
- 历史遗留的 `public/sitemap*.xml` 会被 Web 服务器直接返回、遮蔽空间入口，需删除（wisecms 可用 `php think wisecms:sitemap:regenerate` 清理）。
- `php think wise:url:space:doctor` 会诊断：相对路径非法 / 解析异常、显式注册目录缺失、目录越界、目录不可读、`public/` 物理文件遮蔽空间入口或虚拟根文件、遗留 `public/sitemap*.xml`。

## 配置项速查

| 键 | 默认 | 说明 |
|---|---|---|
| `enabled` | `true` | 引擎总开关；`false` 时生成侧回落查询串形态、解析侧不按规则反解/不读账本（由宿主旧路由承接） |
| `site_base` | `''` | 绝对 URL 基址（无请求上下文 CLI/队列兜底） |
| `web.enable` | `true` | 包路由总开关（只控制 RouteRegistrar，不影响生成/解析） |
| `web.app` | `''` | 路由归属应用；留空按前缀嗅探 |
| `web.prefix` | `''` | 默认路由前缀；生成侧无上下文时的默认 URL 前缀 |
| `web.groups.admin.enable` | `true` | URL 空间控制台路由开关（关闭时菜单同步隐藏） |
| `web.groups.admin.prefix` | `admin/url` | 控制台挂载点（菜单/权限同步跟随） |
| `token_secret` | 空（回落 `app.app_key`，再回落 runtime 随机文件） | 方案切换确认令牌 HMAC 密钥，多机部署必须显式配置 |
| `token_ttl` | `600` | 确认令牌有效期（秒，最小 60） |
| `mode` | `tracked` | 方案未显式声明 mode 时的默认运行模式：`stateless` / `tracked` / `indexed` |
| `suffix` | `.html` | 默认后缀（规则模板 `{suffix}` 取值） |
| `space.enable` | `false` | URL 空间能力；启用后前缀可按 host + site + prefix 隔离 |
| `space.primary_host` | `''` | 主域名标识（空时回落 `app.app_host`）；空 host 根空间只服务该域名 |
| `space.scheme` | `https` | 生成绝对 URL 使用协议（`http` / `https`） |
| `space.default_preset` | `system.html` | 新建空间默认导入的方案 |
| `space.allow_wildcard` | `true` | 是否允许 `*.example.com` 通配域名 |
| `space.allowed_hosts` | `[]` | 运行时 Host 白名单；非空时未知域名回落默认插件并标记 `X-Url-Space: fallback` |
| `space.reserved_prefixes` | `['admin','api',...]` | 系统保留前缀（仅主域名空 host 根空间禁止占用，绑定域名后仅告警） |
| `space.host_options` | `[]` | 控制台域名候选列表 |
| `space.unique_content` | `enforce` | 重复内容校验：`off` / `warn` / `enforce`（多条 canonical、同前缀跨域等） |
| `legacy.mode` | `redirect` | 常规插件 URL 归一开关（宿主中间件消费）：`redirect` / `log` / `off` |
| `shape.catdir_max_depth` | `5` | `{catdir}` 形状检测最大跨段深度 |
| `history.retain_days` | `180` | 有命中历史行保留天数 |
| `history.retain_zero_hits` | `30` | 零命中历史行保留天数（0=立即清理） |
| `history.keep_orphan` | `true` | 墓碑行（orphan=1）是否永不清理（建议 true，否则 410 退化 404） |
| `fallback` | `[]` | 查询串兜底路由（由消费方按需配置） |
| `presets` | 5 套 `system.*` | 内置只读方案（`system.html` / `system.directory` / `system.archive` / 无前缀 `system.clean` / 2.0 示例 `system.flex`） |
| `tokens` | `[]` | 自定义 token 注册表（`name => 正则体`，或运行时 `Url::token()`） |
| `rule.regex_max_length` | `255` | 规则级 `regex` 最大长度 |
| `shape.overlap_policy` | `warn` | 形状交叠策略：`warn`（提示）/ `error`（拒绝）/ `off`（关闭） |
| `root_file.extensions` | xml/txt/html/htm/json/ico/png/jpg/jpeg/gif/webp | 根文件可服务扩展名 => Content-Type 白名单（大小写不敏感；默认不含 `svg`；显式配空数组表示关闭根文件服务，已存在的根文件返回 404） |
| `root_file.max_size` | `10485760` | 单个根文件大小上限（字节），超出返回 `413`；`0` = 不限制（响应流式输出，不整文件读入内存） |
| `root_file.cache_control` | `'*' => public, max-age=3600`，`html`/`txt` 1 天 | 根文件 `Cache-Control`：`'*'` 默认值，其余按扩展名覆盖（大小写不敏感） |

## CLI（Agent 友好）

所有命令支持 `--json`：stdout 只输出一个 JSON 对象，退出码 `0` 成功 / `1` 参数或环境错误 / `2` 校验失败 / `3` 需要确认。命令**永不交互提问**。

| 命令 | 作用 |
|---|---|
| `wise:url:rules --app= --json` | 导出当前方案有序富规则（`rules`）+ 1.0 兼容 `rule_map` |
| `wise:url:check --pattern="/{catdir}/{slug}.html" --json` | 单条规则校验；批量 `--file=rules.json`（支持 1.0 映射 / 2.0 数组） |
| `wise:url:check --type=... --pattern=... --trace --json` | 校验并输出逐条规则明细 `details`（含往返/交叠/遮蔽） |
| `wise:url:check --url=/page/features.html [--query=...] --json` | 测试 URL：返回解析结果与每条候选规则匹配轨迹 |
| `wise:url:redirect:import --app= --site= --prefix= [--apply] --json` | 把 `ws_wise_url_redirect` 手工 301 导入为方案 `kind=redirect` 规则（默认 dry-run） |
| `wise:url:diagnose --app= --json` | 方案诊断 + 账本规模 |
| `wise:url:space:doctor --site= --json` | 空间诊断：冲突 / canonical / 方案绑定 / Provider 化（`data.native` 逐空间 `native`\|`legacy`）/ 虚拟根目录与 `public/` 遮蔽 |
| `wise:url:preview <target> --json` | 预演切换，返回 `confirm_token` |
| `wise:url:switch <target> --json` | 执行切换（内部自动预演取令牌；CLI 非协程可加 `--force` 应急，仍校验规则/归属并记审计） |
| `wise:url:switch <target> --dry-run --json` | 只预演 |
| `wise:url:rebuild --json` | 重建当前索引（仅 indexed 模式写入；stateless/tracked 只清理残留 current 后跳过） |
| `wise:url:backfill --snapshot --out=snap.json` | 迁移前导出索引快照 |
| `wise:url:backfill --from=snap.json [--apply]` | 迁移后补 history：旧路径 301 / 消失实体 410 |
| `wise:url:backfill --map=map.json [--apply]` | 按外部映射写手工 301 |
| `wise:url:cleanup --apply --json` | 清理历史（默认 dry-run；不传 `--host` 时清理全部域名空间） |

典型链路：

```bash
php think wise:url:diagnose --app=wisecms --json
php think wise:url:check    --app=wisecms --pattern="/{catdir}/{id}.html" --json
php think wise:url:preview  system.archive --app=wisecms --json
php think wise:url:switch   system.archive --app=wisecms --json
php think wise:url:rebuild  --app=wisecms --json
```

迁移 / 批量导入补 history（直接写库不会触发模型事件，旧链接不会自动 301）：

```bash
# 迁移前：把当前索引存成快照（--all-spaces 可一次覆盖该站点全部空间）
php think wise:url:backfill --snapshot --app=wisedocs --site=2 --prefix=/docs/ --out=snap.json

# 迁移（SQL / seeder / 导入脚本）+ 重建索引
php think wise:url:rebuild --app=wisedocs --site=2 --prefix=/docs/framework/ --host=

# 迁移后：对比快照，旧路径写 301，实体已消失的写 410；默认 dry-run
php think wise:url:backfill --from=snap.json --apply --json

# 外部旧系统路径映射（键值对或 [{old,new,status}]）→ 写手工 301
php think wise:url:backfill --map=map.json --apply
```

判定口径（`BackfillPlan`）：实体还在且同类型同路径 = 不变；实体还在但路径/类型变了 = 301；
实体已不在索引 = 410（墓碑）；旧路径被**别的实体**占用 = 跳过（解析侧 current / 规则优先，
history 不会生效）。`map` 的目标支持外链；站内目标写「含前缀的完整路径」也会被收敛成空间内相对路径。

## 前端（可选）

包只提供两个无框架依赖的 ES Module，**不含任何 UI**：不创建布局、不注入样式、不带 CSS 类。

| 文件 | 作用 |
|---|---|
| `/statics/plugins/wise-url/js/url-api.js` | 请求封装 `createUrlApi`，返回 `{ok, data, error}` |
| `/statics/plugins/wise-url/js/url-preview.js` | 预览挂载 `mountUrlPreview`，只读写传入的 `input` |

```html
<script type="module">
import { createUrlApi } from '/statics/plugins/wise-url/js/url-api.js';
import { mountUrlPreview } from '/statics/plugins/wise-url/js/url-preview.js';

const api = createUrlApi({ base: '/admin/url/api' });
mountUrlPreview(document.querySelector('#url-preview'), api, {
    app: 'wisecms',
    prefix: '/cms/',
    host: '',           // 多域名空间必须传 host；空串=主域名空间
    type: 'content',
    id: 123,
    onError: (err) => console.warn(err.code, err.message),
});
</script>
```

端点约定写在 `url-api.js` 头部注释里；包不提供控制器，消费方自建路由或对 `base` 指向自己的实现。
`url-api.js` 所有上下文方法都接受 `host`（`app/siteId/prefix/host`），并在浏览器中自动读取页面
`<meta name="csrf-token">` 注入 `X-CSRF-TOKEN`（也可通过 `headers` 覆盖）；`force` 不属于 HTTP 契约。
`wisedocs` 后台 `/plugin/wisedocs/url` 是完整参考实现（页面 + 插件侧 API + 菜单权限）。

## 规则语法

PHPCMS v9 风格，`|` 分隔“第 1 页 | 第 N 页”（1.0 兼容格式）：

```text
content:  /article/{catdir}/{slug}.html
category: /category/{catdir}/|/category/{catdir}/list_{page}.html
tag:      /tag/{alias}/|/tag/{alias}/page/{page}/
```

| token | 说明 |
|---|---|
| `{id}` `{catid}` `{model}` `{page}` | 数字 |
| `{year}` `{month}` `{day}` | 日期（月/日补零） |
| `{catdir}` | 栏目别名链，允许跨段 |
| `{slug}` `{alias}` `{tag}` | 别名 |
| `{suffix}` | 方案后缀 |

### 规则引擎 2.0（`ws_wise_url_rule` 富规则）

一条规则除 `pattern` 外还可带：

| 字段 | 说明 |
|---|---|
| `name` | 展示名 |
| `kind` | `entity`（默认，解析到实体）/ `handler`（直接交处理器，透传 tokens）/ `redirect`（3xx 跳转） |
| `regex` | 整路径 PCRE（需 `^...$` 锚定，如 `#^/old/(?P<catdir>[a-z0-9-]+)/(?P<page>\d+)\.html$#u`） |
| `constraints` | 逐 token 正则约束 `{token: 正则体}`（捕获后校验，不拼进主正则） |
| `target` | 仅 `redirect`：目标模板（站内 `/...` 或完整 `http(s)://`；不支持协议相对 `//`） |
| `status_code` | 仅 `redirect`：`301/302/303/307/308`，默认 `301` |
| `keep_query` | 仅 `redirect`：目标无查询串时携带原查询串 |
| `priority` | 匹配排序，越大越先（默认 0） |
| `generate` | 是否参与链接生成（`redirect`/`handler` 强制 0；同 type/variant 取优先级最高且可渲染者） |
| `stop` | `entity` 命中路径但实体不存在时：true=终止返回 404，false=继续下一条 |

- 前缀/后缀字面量自由写在 `pattern` 里（如 `/{catdir}/{slug}.shtml`、`/p-{id}.htm`）；不再限制统一后缀。
- 同段多 token 仅在分隔符可证明不被任一侧字符类吞掉时放行（如 `{catid}-{id}`）；可用 `constraints` 收窄字符类（如 `catdir: [^-]+`）。
- 自定义 token：`Url::token('sku', '[A-Z0-9-]{4,20}')` 或预设 `tokens` 声明，模板即可使用 `{sku}`。
- 保存期校验：未知 token、同段歧义、模板长度、约束/正则编译、模板往返（渲染→反解）、redirect 目标安全/自环、同优先级重复模板、遮蔽提示；形状交叠默认仅告警（`shape.overlap_policy = warn|error|off`），由 `priority` / `constraints` 裁决。

### 运行期顺序（规则引擎 2.0）

```text
固定入口 Url::entry()（默认最长前缀匹配；精确入口不接管子路径，如 tag）
  → 别名 / current 账本
  → 方案规则（status=1，按 priority DESC, 字面量权重 DESC, token 数 ASC, id ASC）
       1) regex 或 Compiler(pattern) 匹配
       2) constraints 逐 token 校验（不通过 → 未命中，继续下一条）
       3) kind 分派：
          entity   → Provider::resolve(tokens)，命中返回；未命中时 stop=1 终止（404），否则继续
          handler  → 透传 tokens 给处理器
          redirect → 渲染 target（保留 query/hash、自环跳过）→ 3xx
  → history 301/410
  → 手工 301（ws_wise_url_redirect）
  → 404
```

> `scheme redirect`（方案规则里的 `kind=redirect`）**先于** `ws_wise_url_redirect`（运维手工 301）执行：
> 前者随方案版本化/回滚、可排序与正则约束；后者继续作为兜底与运维级重定向表。两者都晚于实体规则与账本。

## 三种运行模式

| 模式 | 落库 / 读取 | 能力 |
|---|---|---|
| `stateless` | 不读写账本（不查 alias/current/history/手工 301） | 规则生成 + 正则反解 |
| `tracked`（默认） | 读 alias + history，写 history/alias，不依赖 current | 上述 + 旧 URL 301 / 410 + 手工 301 |
| `indexed` | 上述 + 读写 current 索引 | 上述 + O(1) 解析与快速 diff（`wise:url:rebuild` 写入 current） |

引擎总开关 `enabled=false` 时：生成侧直接回落查询串兜底形态，解析侧返回 404（不按规则反解、不读账本）。

## 实体模型记账

`TracksUrlAlias` 只提供记账方法，**不提供事件钩子**。宿主模型必须自行实现 `onAfterWrite` / `onAfterDelete` 并显式转发：

```php
class Content extends Model
{
    use \wise\url\traits\TracksUrlAlias;

    protected function urlTrackType(): string { return 'content'; }

    protected static function onAfterWrite($model): void
    {
        // ... 模型原有 after_write 逻辑
        $model->urlTrackSync();          // 更新后写入 history（old → new）并清旧 current
    }

    protected static function onAfterDelete($model): void
    {
        // ... 模型原有 after_delete 逻辑
        $model->urlTrackOrphan();        // 删除后标墓碑（含从未改名实体补 orphan 行）并清 current，命中返回 410
    }
}
```

> 为什么 trait 不直接定义钩子：PHP 中类自身方法会静默覆盖 trait 同名方法，TP8 又只对模型做一次 `method_exists('onAfterWrite')` 判断。一旦模型有自己的钩子，trait 钩子既不执行也不回落全局事件，记账会静默失效，旧链 301 / 410 随之失效且无报错。

记账失败不影响业务写入。`stateless` 模式的方案只做规则生成/反解，不写 history/current（trait 自动跳过）；`tracked`/`indexed` 模式写入 history 并自动清理旧 `current` 行，无需宿主再手工调用分页清除。

`urlTrackSync()` 写入 history 后会自动清理该实体旧的 `current` 行（解析瀑布里 current 先于 history，旧行残留会让旧 URL 一直 200）；`urlTrackOrphan()` 会先标记已有历史行，并为从未改过名的实体补一条 orphan 墓碑行，再清理 current，保证删除后旧链返回 410 而非 404。多类型/子树场景仍由宿主自行按类型/子树逐条处理。

### 一个模型多种 URL 类型 / 一条记录影响整棵子树

- 一个实体按字段决定类型（如 wisedocs 的 `doc`/`doc_tree`/`api`/`api_tree`）：history 的
  `entity_type` 要写**目标类型**（解析侧用它取 provider 重算新地址），旧类型只用于清 current；
- 父级改名会连带改变所有后代 URL（后代自身并没有保存）：需要在该记录的钩子里算出
  「子树旧链 → 子树新链」并逐条记账。`wisedocs` 插件的 `UrlTrackService` 是参考实现（不在本包发布范围）。
- `ids()/idsForSite()` 必须**按本类型的形状过滤**：同一张表注册多个 type（`doc` 与 `doc_tree`）时，
  不过滤会让重建把一条记录同时写进两种规则，产生不可达的冗余索引行
  （如 `doc/overview.html`）。相对路径含 `/` 与否通常就是判断依据。

跨 URL 空间迁移（换 `site_id`/项目）无法用 history 跨空间 301，正确做法是把旧空间的
history 标墓碑（410）+ 清旧 current，迁移完成后再 rebuild 并在需要时配手工 301。

## 边界

- 不采集 404 日志（用 Nginx access log / 站长平台）；
- 不提供全库扫描命令（需要基线，与轻量目标冲突）；
- 不生成静态 HTML 文件（静态化由独立模块消费 `Url::path()`）；
- 不做“静态/动态两套规则”：查询串是固定兜底。

## 与其他 wise-* 包的关系

- `wise-support`：扩展点、配置、鉴权等底座；
- `wisecms` / `wisedocs` 等插件：实现 `EntityProviderInterface` 注册实体类型；多站点再实现 `SiteScopedEntityProviderInterface`，消费生成/解析 API；
- AI Agent：通过 `--json` CLI 与 `docs/recipes/agent-cli.md` 的契约调用本包（recipes 位于开发仓）。

## 接入配方

`docs/recipes/` 提供四份可直接复制的片段（位于开发仓，不随发布包分发）：

| 文件 | 内容 |
|---|---|
| `controller-example.md` | 9 个控制器方法 + 路由 + 权限点 |
| `scheme-edit-page.md` | 方案编辑页（BS5）：实时校验 + 样例预览 |
| `switch-button.md` | 切换按钮：预演 → 确认 → 执行 → 回滚 |
| `agent-cli.md` | AI Agent 调用链、JSON 契约、退出码 |

## 许可证

Apache-2.0
