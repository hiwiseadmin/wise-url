# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.2] - 2026-11-24

P1「URL 空间能力」：把 `(host, prefix)` 作为独立隔离维度接入引擎，为插件去 `plugin/` 前缀与多形态切换打底。

### 新增

- Core
  - `Space`：空间只读 DTO（host / prefix / site_id / app / active_scheme_id / canonical / status）
  - `SpaceResolver`：纯函数解析，精确 host > 通配 host > 空 host 兜底，同 host 下最长前缀优先
  - `SpaceValidator`：host 格式与白名单、保留前缀、同键占用、根空间独占、canonical 约束
  - `Normalizer::host()` / `Normalizer::hostMatches()`：主机名归一与 `*.example.com` 匹配
  - `UrlContext` 追加 `host`、`base`（及 `withHost/withBase`）
- Storage
  - `SpaceRepository`：空间 CRUD、按 host 列表、按 `(host, site_id, prefix)` 查找
  - `SchemeRepository` 全部前缀查询/写入支持 host：读走「精确 host → 空 host 兜底」，写走精确行
  - 迁移 `20261106000008`：`wise_url_prefix` 增加 `host/canonical/status`，唯一键改为 `(host, site_id, prefix)`
- Service
  - `SpaceService`：list/get/options/create/update/delete/check/resolve/context
  - 创建空间时同一事务内生成专属方案并写激活指针；改 host/prefix 返回重启警告
- 配置 `space`：`enable`（默认关闭）/`scheme`/`default_preset`/`allow_wildcard`/`allowed_hosts`/`reserved_prefixes`
- 异常码：`SPACE_TAKEN` / `SPACE_CONFLICT` / `HOST_NOT_ALLOWED` / `CANONICAL_REQUIRED` / `PREFIX_RESERVED` / `SPACE_NOT_BOUND`
- Http（P2 前台接入）
  - `HandlerRegistry`：实体 type handler / 空间固定 entry（按 app）/ 兜底 fallback（按 app）
  - `SpaceAction`：调度决策 DTO（处理器 / 301 / 410 / 404）
  - `SpaceDispatcher`：entry → 规则反解 → type handler → fallback → 404；另含 `canonicalTarget()` 纯函数
  - 门面：`Url::handler()` / `Url::entry()` / `Url::fallback()` / `Url::handlers()`
- 控制台（P3a）
  - `RouteRegistrar`：`admin/url` 分组，注册 `/admin/url/space/*`
  - `MenuProvider`：声明「URL 空间」菜单与 `admin.url.space.*` 权限点（`php think menu:sync` 落库）
  - `controller/admin/Space`：列表 / 选项 / 冲突预检 / 保存 / 删除；**只写空间**
  - `view/admin/space/index.html` + `public/js/admin/space.js`（发布到 `/statics/plugins/wise-url/js/admin/space.js`）
  - 配置：`web.enable=true`、`web.groups.admin.enable=true`、`space.host_options`

### 插件接入（P3b-B1，wisecms 侧）

- `plugin\wisecms\service\url\SpaceContextService`：向插件后台页提供只读空间列表与当前空间
- `plugins/wisecms/view/admin/common/space_context_bar.html`：空间选择器 + 无空间引导 + 未启用提示
- `UrlRule` / `Redirect` 列表页接入：无空间（且空间能力启用）时禁用列表操作，避免写入无归属的旧表
- 规则/301 的写入口仍走旧实现；按空间隔离依赖 P4 数据迁移（P3b-B2）

### 引擎迁移（P4，wisecms 侧）

- **S1 实体接入**：`plugin\wisecms\provider\CmsEntityProvider`（content/category/tag/page）
  注册到 `Url::extend()`；同时注册 `Url::handler()` 四类处理器
- **S2 生成切换**：`UrlService` 的 content/category/tag/page 路径在「根空间（prefix=/）」下改走
  `Url::pathFor()`；分页改走新增的 `Url::paginationPath()`（archive 规则 + `__PAGE__` 占位）
- **S3/S4/S5 数据迁移**：新增 `php think wisecms:url:migrate`（默认 dry-run）
  - 规则：按 type 取有效优先级最高一条，scope 规则丢弃并在报告计数
  - 别名：当前行 → `wise_url_alias`，历史行 → `wise_url_history`
  - 301：`wisecms_redirect` → `wise_url_redirect`（补 prefix，幂等）
- **灰度口径**：`SpaceDispatcher` 仅当 `prefix='/'` 且已注册 handler 时走新引擎，
  旧 `/cms/` 空间继续由插件自己的解析器处理
- **安全**：`SpaceDispatch` 对 301 目标增加协议白名单（http(s) 或站内相对路径）

### 写入口切换（P3b-B2/B3/B4，wisecms 侧）

- **B2 规则写入口**：`urlRule/index` 改为「方案规则」编辑页，读写 `wise_url_rule`（`Url::scheme()->updateRules`）
- **B3 方案切换**：规则页支持预演（`previewSwitch`）、执行（`switchScheme` + 确认令牌）、回滚（`rollback`）
- **B4 301 写入口**：`redirect/index` 改为读写 `wise_url_redirect`（按站点 + 空间前缀隔离）
  - `RedirectRepository` 新增 `listByPrefix/find/update/delete`
  - 保留协议白名单（`UrlGuard::isSafeScheme`）
- 旧接口（`urlRule/create|edit|delete|toggleStatus`、`redirect/create|edit|delete|import`）保留但不从新页面调用，兼容旧书签

### 双跑校验与入口收口（P4 收尾）

- 新增 `php think wisecms:url:verify`（只读）：四类实体新旧路径比对 + 旧/新路径反解校验 + 301 迁移校验
  - `--site=` / `--limit=` / `--format=summary|json|csv` / `--output=`；存在差异返回 1
- `HandlerRegistry` 支持**根入口**（空路径 → 首页），`SpaceDispatcher` 空 rest 直接命中 `Index@index`
- wisecms 补齐空间入口：`''`（首页）、`tag`、`link`、`feed`、`search`
- 生成侧收口：`UrlService::home/tagIndex/searchIndex/feed/link` 按引擎分支；
  `Base::assignFrontData` 的 tag/search/feed/友链入口、首页分页模板、Sitemap base 与首页均改走统一入口

### 链接收口（P0，wisecms 侧）

- 预览：`UrlService::preview()` + `PreviewService` 改用引擎分支；注册空间入口 `preview`
- Feed：`UrlService::feedCategory()/feedTag()`；`FeedService` 的 self URL 改走统一入口；
  注册 `feed/category`、`feed/tag`（最长匹配优先于 `feed`）
- 结构化数据：SearchAction target 改用 `searchIndex()`
- 友链页 canonical 改用 `link()`
- legacy 输出保持逐字一致（`/cms/preview/index`、`/cms/feed/*`、`/cms/search/index`、`/cms/link/index`）

### 防护收口（P0）

- `SpaceDispatch` 运行时 Host 白名单：`space.allowed_hosts` 非空时，未知域名回落默认插件，
  响应头标记 `X-Url-Space: fallback`，并写 info 日志（不 404、不接管空间）
- 权限覆盖核实：manifest 的 `urlRule/*` 与 `redirect/*` 通配已覆盖 B2/B3/B4 新增动作；
  新增回归脚本 `plugins/wisecms/tests/verify-url-space-permissions.php`（9 个动作，CI 可跑）
- manifest 权限描述补充高危动作说明（方案切换/回滚、空间 301 读写）

### 稳定性与可观测（P1）

- `SpaceService::onChange()`：空间创建/更新/删除后通知消费方；wisecms 注册后自动 `CacheService::flush()`
- 规则保存、方案切换/回滚、空间 301 写入后，wisecms 侧同步清缓存
- 新增诊断命令 `php think wise:url:space:doctor`（只读，`--json`）
  - 表/列就绪、host+prefix 冲突、同域名多根空间、canonical 绑定、方案不存在、白名单为空、301 目标协议、别名前缀孤儿
  - error 退出码 2，warning 不影响退出码
- 新增集成测试 `plugins/wisecms/tests/integration/url-space.php`（事务回滚；未迁移时 SKIP）
- 日志：canonical 301（info）、301 目标拦截（warning）、空间回落（info）均可观测

### 真实环境验收修复（1.0.2 发布前）

- `app\plugin\dispatch\SpaceDispatch` 缺 `init()`，框架 `Route::dispatch()` 调用时直接 500 → 补容器注入，且不在 init 阶段解析参数（保持关闭开关时逐字节回落）
- 迁移 `20261106000008` 的 `SHOW COLUMNS / SHOW INDEX / ALTER` 未带表前缀，`DB_PREFIX` 非空宿主的列/索引检测恒为 false（旧唯一键删不掉）→ 统一走物理表名
- `wise:url:space:doctor` 的 `SHOW TABLES / SHOW COLUMNS` 未带表前缀，误报 `URL_SPACE_TABLE_MISSING` → 统一走物理表名
- 历史 / 手工 301 目标缺前导斜杠，被宿主 `isSafeRedirect` 判为非站内地址 → 真实请求 404；`Dispatcher` 改为输出站内绝对路径
- `SpaceDispatcher::canonicalTarget()` 输出丢尾斜杠，301 后需再解析一跳 → 保留原请求路径形态
- 跨消费方抢根空间被误报 `URL_SPACE_TAKEN` → 修正为 `URL_SPACE_CONFLICT`
- CLI 缺 `--host`，Agent 无法读取/切换非兜底空间的方案 → `AwareCommand` 全命令支持 `--host`
- 新增真实环境验收脚本 `tests/real-space-acceptance.php`（51 项，直连宿主库，保留数据供审核）

### 宿主接入（P2，不在包内）

- `app\plugin\dispatch\SpaceDispatch`：全局 miss 入口，按 `(host, prefix)` 选空间并转发；关闭开关或空间未命中时回落 `IndexDispatch`
- `route/miss.php` 改为 `Route::miss(SpaceDispatch::class)`；开关在 dispatch 内判断，不影响路由缓存
- wisecms 最小接入：`fallback = index\Url@dispatch`，`entry = feed/search`，并将 `space_site_id` 注入站点解析

### 变更

- `Generator` 支持 `host` 维度，`to()` 在未提供 base 时只输出路径（不再产生 `//article/x.html`）
- `Dispatcher::resolve()` / `Url::resolve()` 追加可选 `host` 参数；前缀缓存键改为 `siteId|host`
- `UrlContext::key()` 在 host 非空时纳入 host：**升级后空间相关的确认令牌需重新预演**（host 为空时 key 与旧版一致）
- `TracksUrlAlias` 不再声明 `onAfterWrite` / `onAfterDelete`：宿主模型须自行实现两个钩子并调用 `$model->urlTrackSync()` / `$model->urlTrackOrphan()`（避免类方法覆盖 trait 钩子导致记账静默失效）

### 兼容

- 所有新增参数均为可选，`host` 为空时生成/解析行为与 1.0.0 一致
- `space.enable=false`（默认）时不参与任何自动解析，宿主需显式调用 `SpaceService`
- 未执行 `20261106000008` 迁移时，仓储自动回退旧查询，不阻断现有功能

## [1.0.0] - 2024-01-01

首个版本，从 `wisecms` 的 URL 实现上移为框架公共包。

### 新增

- Core 层（纯 PHP、零框架依赖）
  - `Template` 模板渲染、`Compiler` 正则编译与反解
  - `RuleParser` 支持 PHPCMS v9 风格 `|` 语法
  - `Shape` 形状冲突检测（`catdir` 深度展开）
  - `Normalizer` 路径/前缀规范化
  - `Scheme` / `Preset` 方案与内置方案
- Storage 层
  - 7 张表迁移：scheme / prefix / rule / current / history / alias / redirect
  - `SchemeRepository`（激活方案、preset 复制、切换指针）
  - `AliasRepository`（别名 / 历史 / 当前索引 / 清理）
  - `RedirectRepository`（手工 301，模板对模板）
- Http 层
  - `Generator`（生成路径与绝对 URL、查询串兜底）
  - `Dispatcher`（别名 → current → history → 规则反解 → 手工 301 → 404）
  - `ResolvedUrl` DTO、`EntityProviderInterface`、`EntityRegistry`
  - `CatchAllRoute`（宿主显式注册 catch-all）
- Service 层
  - `SchemeService`：预演（HMAC 确认令牌）/ 切换（事务行锁）/ 回滚 / 规则校验 / preset 导入
  - `SwitchReport` / `SwitchResult` 结构化 DTO
- 命令（全部支持 `--json`，面向 Agent）
  - `wise:url:preview` / `wise:url:rules` / `wise:url:check` / `wise:url:diagnose`
  - `wise:url:switch` / `wise:url:rebuild` / `wise:url:cleanup`
  - 退出码：0 成功 / 1 参数错误 / 2 校验失败 / 3 需要确认
- 前端（可选，无 UI）
  - `public/js/url-api.js`：请求封装（零依赖 ESM），统一 `{ok, code, message, data}`
  - `public/js/url-preview.js`：预览挂载，只读写调用方传入的 `input`
  - `extra.think.publish` 发布到 `/statics/plugins/wise-url`
- Trait
  - `TracksUrlAlias`：改 slug / 换栏目自动写 history

### 修复

- `TracksUrlAlias` 写入历史 URL 时带上前缀，导致旧链永远无法 301（改用 `relative()`）
- 确认令牌密钥回落到可预测固定串 → 改为首次随机生成并持久化到 `runtime/wise-url.secret`
- `updateRules()` 允许空规则集，会清空全站规则 → 显式拒绝
- 规则覆盖与 preset 导入无事务，失败会留下半成品 → `Db::transaction` 包裹
- 生成器逐条 URL 重复查库（列表页 3N 次）→ 单实例缓存生效方案
- `wise:url:preview` 会因解析 preset 而写库 → 只读命令禁止导入
- 兜底路由固定命名，多前缀互相覆盖 → 按前缀生成唯一路由名
- `Dispatcher::splitPrefix` 每请求全表扫描前缀 → 进程内缓存
- 跨段重复 token 被静默降级，反解取到错值 → 判为非法模板
- `PrefixModel` 关闭自动时间戳却声明 `updateTime` → 移除无效声明

### 设计要点

- 生成与解析同源；切换方案只改激活指针，零业务数据写入
- `current`（派生，可重建）与 `history`（契约，只增不删）分表
- 删除实体保留墓碑行，命中返回 410 而非 404

[Unreleased]: https://github.com/hiwiseadmin/wise-url/compare/v1.0.2...HEAD
[1.0.2]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.2
[1.0.0]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.0
