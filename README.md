# wiseadmin/wise-url — 方案化 URL 规则引擎

> 适用：WiseAdmin 1.0+ / PHP 8.1+ / ThinkPHP 8
> 状态：稳定
> 可独立使用：是（生成/解析内核无框架依赖；宿主负责控制器与兜底路由）
> 一句话：插件只贡献「实体类型 + token 取值」，URL 形态由**方案（Scheme）**描述，可切换、可回滚

## 它解决什么问题

传统做法里每个插件自己拼 URL、自己写正则反解，换规则就要改代码，旧链接容易变成死链。`wise-url` 把这三件事收口：

- 生成与解析共用同一份模板，杜绝两套规则漂移；
- 前缀是唯一隔离键：应用隔离、站点隔离、URL 空间边界三合一；
- 规则改动走“预演 → 确认 → 切换 → 回滚”，旧 URL 自动 301；
- 提供无 UI 的前端 ES Module，方便宿主自建编辑页。

完整设计见 `docs/wise-url-design.md`；可复制片段见 `docs/recipes/`。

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
\wise\url\Url::extend(new ContentUrlProvider());
```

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

## 模板 / 视图里生成链接

视图里**不要手写路径**（`href="/features"`、`href="/cms/..."`）：一旦站点挂到子前缀空间（`/blog/`）或换了域名，硬编码路径会跳出空间。统一用下面这组 helper，它按当前请求命中的空间（`request->url_space`，由宿主 `SpaceDispatch` 写入）生成地址，模板零改动即可跟随空间与伪静态配置：

| 函数 | 产物 | 说明 |
|---|---|---|
| `wise_url_entry($path, $query, $fragment, $space, $absolute)` | 空间内固定入口 | 首页 `''`、`tag`、`search`、`feed`、插件自有页面；只跟随空间前缀，不走规则模板；`$absolute=true`（默认）绝对地址，`false` 路径 |
| `wise_url($type, $entity, $page, $space, $absolute)` | 实体 URL | 按空间生效方案渲染（伪静态 / 分页）；`$absolute=true`（默认）绝对地址，`false` 相对路径 |
| `wise_url_resolve($path, $siteId, $host)` | `ResolvedUrl` | 默认按当前空间站点 / 域名解析 |
| `wise_url_space($app)` | 空间数组 / null | 判断「当前是否在空间内」；`$app` 用于避免套用别的插件空间 |
| `wise_url_prefix($app)` | `/` 或 `/blog/` | 需要自行拼路径时用 |
| `wise_url_context(...)` | `UrlContext` | 需要直接调 `Url::pathFor()` 等底层 API 时用，已带上当前空间上下文 |

`$space` 三种形态（**语义互斥**）：

| 形态 | 含义 | 读 `request` |
|---|---|---|
| `null` | 当前请求命中的空间 | 是 |
| `'wisecms'` | 当前空间且 `app` 必须匹配（不匹配 → 根路径） | 是 |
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
<!-- 跨空间：必须显式给 base 或 host，否则只返回路径 -->
<a href="{:wise_url_entry('features', [], '', ['prefix' => '/docs/', 'host' => 'docs.example.com'])}">文档中心</a>
```

约定与边界：

- `wise_url_entry()` 未命中空间（`space.enable=false` / 未走空间入口）时按根空间输出，与手写路径完全一致，可直接灰度回滚；
- 外链（`https://`、`mailto:`、`//cdn`）原样返回；已写全前缀的路径不会重复拼接；
- 后台路由（`/plugin/...`、`/admin/...`）**不属于空间**，不要用这些函数；
- 传 `'wisecms'` 是「当前空间必须属于该 app」，**不是**切换空间：不匹配时按根空间输出；要生成**别的插件空间**的地址，用 `array` 形态（`['prefix' => '/docs/', 'host' => 'docs.example.com']`），并自行保证三元组与空间行一致；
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
| 跳过预演直接切 | 校验 HMAC 令牌，缺失/过期 → `URL_CONFIRM_REQUIRED` |
| 并发切换 | 事务 + `SELECT ... FOR UPDATE` 行锁，同一前缀串行 |
| 误操作回滚 | `prev_scheme_id` 与 `active_scheme_id` 互换 |
| 跨消费方越权 | `URL_SCOPE_DENIED` |
| 规则自身冲突 | 预演阶段 `canSwitch=false`，不签发令牌 |
| 导入即上线 | 不会：前缀已绑定时导入只创建方案，需显式切换 |
| 清空全部规则 | `updateRules([])` 拒绝（`URL_RULE_INVALID`），避免全站 404 |
| 写入中断 | 停用 + 写入 + 版本递增同事务，失败保留旧规则 |

> 生产部署：`token_secret` 未配置且 `app.app_key` 为空时，包会首次生成随机密钥写入 `runtime/wise-url.secret`。多机负载均衡下各机密钥不同、令牌不通用，**必须显式配置 `token_secret`**。

## 配置项速查

| 键 | 默认 | 说明 |
|---|---|---|
| `token_secret` | 空（回落 `app.app_key`，再回落随机文件） | 方案切换确认令牌 HMAC 密钥，多机部署必须显式配置 |
| `mode` | `tracked` | `stateless` / `tracked` / `indexed` |
| `space.enable` | `false` | URL 空间能力；启用后前缀可按 host + site + prefix 隔离 |
| `space.allowed_hosts` | `[]` | 运行时 Host 白名单；非空时未知域名回落默认插件并标记 `X-Url-Space: fallback` |

## CLI（Agent 友好）

所有命令支持 `--json`：stdout 只输出一个 JSON 对象，退出码 `0` 成功 / `1` 参数或环境错误 / `2` 校验失败 / `3` 需要确认。命令**永不交互提问**。

| 命令 | 作用 |
|---|---|
| `wise:url:rules --app= --json` | 导出当前方案规则 |
| `wise:url:check --pattern="/{catdir}/{slug}.html" --json` | 单条规则校验；批量 `--file=rules.json` |
| `wise:url:diagnose --app= --json` | 方案诊断 + 账本规模 |
| `wise:url:preview <target> --json` | 预演切换，返回 `confirm_token` |
| `wise:url:switch <target> --json` | 执行切换（内部自动预演取令牌） |
| `wise:url:switch <target> --dry-run --json` | 只预演 |
| `wise:url:rebuild --json` | 重建当前索引 |
| `wise:url:cleanup --apply --json` | 清理历史（默认 dry-run） |

典型链路：

```bash
php think wise:url:diagnose --app=wisecms --json
php think wise:url:check    --app=wisecms --pattern="/{catdir}/{id}.html" --json
php think wise:url:preview  system.archive --app=wisecms --json
php think wise:url:switch   system.archive --app=wisecms --json
php think wise:url:rebuild  --app=wisecms --json
```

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
    type: 'content',
    id: 123,
    onError: (err) => console.warn(err.code, err.message),
});
</script>
```

端点约定写在 `url-api.js` 头部注释里；包不提供控制器，消费方自建路由或对 `base` 指向自己的实现。

## 规则语法

PHPCMS v9 风格，`|` 分隔“第 1 页 | 第 N 页”：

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

保存期约束：模板不含前缀；`{catdir}` 只能出现在开头且最多一次；同段不允许两个同字符类 token；同前缀内形状不得重叠。

## 三种运行模式

| 模式 | 落库 | 能力 |
|---|---|---|
| `stateless` | 无 | 生成 + 正则反解 |
| `tracked`（默认） | history + alias | 上述 + 旧 URL 301 |
| `indexed` | 上述 + current | 上述 + O(1) 解析 |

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
        $model->urlTrackSync();          // 更新后写入 history（old → new）
    }

    protected static function onAfterDelete($model): void
    {
        // ... 模型原有 after_delete 逻辑
        $model->urlTrackOrphan();        // 删除后标记墓碑，命中返回 410
    }
}
```

> 为什么 trait 不直接定义钩子：PHP 中类自身方法会静默覆盖 trait 同名方法，TP8 又只对模型做一次 `method_exists('onAfterWrite')` 判断。一旦模型有自己的钩子，trait 钩子既不执行也不回落全局事件，记账会静默失效，旧链 301 / 410 随之失效且无报错。

记账失败不影响业务写入。

## 边界

- 不采集 404 日志（用 Nginx access log / 站长平台）；
- 不提供全库扫描命令（需要基线，与轻量目标冲突）；
- 不生成静态 HTML 文件（静态化由独立模块消费 `Url::path()`）；
- 不做“静态/动态两套规则”：查询串是固定兜底。

## 与其他 wise-* 包的关系

- `wise-support`：扩展点、配置、鉴权等底座；
- `wisecms` 等插件：实现 `EntityProviderInterface` 注册实体类型，消费生成/解析 API；
- AI Agent：通过 `--json` CLI 与 `docs/recipes/agent-cli.md` 的契约调用本包。

## 接入配方

`docs/recipes/` 提供四份可直接复制的片段：

| 文件 | 内容 |
|---|---|
| `controller-example.md` | 9 个控制器方法 + 路由 + 权限点 |
| `scheme-edit-page.md` | 方案编辑页（BS5）：实时校验 + 样例预览 |
| `switch-button.md` | 切换按钮：预演 → 确认 → 执行 → 回滚 |
| `agent-cli.md` | AI Agent 调用链、JSON 契约、退出码 |

## 许可证

Apache-2.0
