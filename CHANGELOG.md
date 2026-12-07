# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.7] - 2026-12-07

### Changed
- 空间列表排序改为 `host → site_id → prefix`（原先 `site_id` 在前）：同一站点的多域名空间相邻展示，后台「URL 空间」列表顺序随之变化。

## [1.0.6] - 2026-12-07

### Added
- 新增 `wise:url:backfill`：迁移 / 批量导入后补 history。`--snapshot` 导出索引快照，`--from` 对比快照写 301 / 墓碑 410，`--map` 按外部映射写手工 301；默认 dry-run，`--all-spaces` 可一次导出该站点全部空间。
- 新增 `BackfillPlan`（纯逻辑 + 单测）：实体仍在且同路径 → 不变；路径或类型变化 → 301 到当前规范路径；实体消失 → 410；旧路径被别的实体占用 → 跳过。
- `AliasRepository` 新增 `allCurrent()`（快照 / 回填读取）与 `deleteHistory()`（回填时翻转墓碑与 301）。
- `AliasRepository::purgeCurrentEntity($siteId, $prefix, $type, $id, $host)`：删除单个实体的当前索引行。
  实体改名后必须调用它 —— 解析瀑布是 `current → 规则 → history`，旧 current 行还在时旧 URL 会一直 200，history 的 301 永远轮不到。
- `HandlerRegistry::handler()/findHandler()/types()` 增加 `app` 维度（同名 type 不再跨插件互相覆盖）；`Dispatcher::activeRuleTypes()` 按空间生效方案判断 Provider 化；`SpaceDispatcher` 不再用全局 `hasHandlers()` 做调度决策。
- `wise:url:space:doctor` 输出逐空间 `[native]/[legacy]` 与「方案类型与本插件不匹配 / 未注册 handler / 无 fallback」告警（JSON 增加 `data.native`）。
- 新增 `wise_url_space_ref($app, $siteId, $base)` / `wise_url_context_for()` / `wise_url_scheme()`：按「消费方 + 业务站点 id」解析不透明空间引用，不读 Request（CLI / 队列可用）；同一站点多空间优先 canonical，`site_id=0`（插件默认首页）也能解析。`wise_url_entry()` / `wise_url()` 的 `$space` 现支持只传 `['app' => 'wisedocs', 'site_id' => 2]`，由引擎查表补齐前缀与域名，未命中返回空串。
- `Url::handler($type, $handler, string $app = '')` 增加消费方维度：空串仍是全局注册，传 app 时只对该插件空间生效且优先于全局注册，同名 type 不再互相覆盖。
- 新增 `SiteScopedEntityProviderInterface`（`idsForSite()` / `countForSite()`）：`wise:url:rebuild` 与方案切换预演优先按当前 `site_id` 取数，避免多站点插件把 A 站实体写进 B 站索引。
- 空间重复内容校验：`SpaceValidator::validate()` 新增 `duplicates` 返回值，识别「同一 app + site_id 出现多条 canonical」「同前缀跨域名」「跨域名前缀互为覆盖」；`SpaceService::onValidate()` 允许消费方注册业务守卫（异常一律忽略）；由 `space.unique_content` 决定 off / warn / enforce，校验函数本身不带策略。
- 配置新增 `space.unique_content`、顶层 `site_base`（无请求上下文时补全绝对地址）与 `legacy.mode`（旧入口归一开关：`redirect` / `log` / `off`）。

### Changed
- `SpaceValidator` 放宽 `site_id`：`0` 合法（= 全局 / 插件默认站点，如 wisedocs 的 portal），只拒绝负数；`wise:url:space:doctor` 同步不再把 `site_id=0` 判为 error。原来的「必须大于 0」把插件层面的 portal 语义强加给了框架。
- `space.unique_content` 默认值由 `warn` 调整为 `enforce`（与宿主默认一致，避免包 / 宿主漂移）：存量站点如需先观察再拦截，请显式配置 `warn`；`off` 则完全忽略重复内容问题。

### Fixed
- 普通插件 URL 的 301 丢失查询参数：`CanonicalEntityProvider` 改为整体保留（只剔除已进路径的 `slug`/`project` 与路由键 `plugin`/`path`），并支持 `?project=` 缺省时按默认项目推断、301 强制绝对地址、自跳闸门改为比较路径 + 查询串。
- `SpaceDispatcher` 无方案时的调度判定不再用全局 `hasHandlers()`（只看全局表、漏掉 app 专属 handler）：改为 `types($space->app) !== []`。修复「本插件只用 app 专属方式注册 handler 时，无方案空间被误判为未 Provider 化、别名/历史/手工 301 被一起跳过」。
- `wise:url:cleanup` 增加 `--days` / `--zero-hits` 严格校验：拒绝非纯数字与负数（`(int)'abc'` 曾得到 0 → 阈值=现在 → 一条 typo 删光全部历史）。
- `AliasRepository::pushHistory()/markOrphan()/deleteHistory()` 从 `void` 改为返回 `int`（实际影响行数，异常/空路径/已存在返回 0）；`wise:url:backfill` 的 `applyPlan` 按真实结果计数，JSON 输出新增 `failed` 字段（此前无条件 `$written++`，底层吞异常导致计数不可信）。
- `wise_url_entry()` / `wise_url()` 处理显式 host 引用时不再硬编码 `https://`，改由 `wise_url_scheme()` 读 `wise-url.space.scheme`（缺省 https），需要 http 的站点可配置。

### 说明
- `wise_url_entry()` / `wise_url()` 的 helper 注释示例整理为 Markdown 代码块（纯文档，无行为变化）。

## [1.0.5] - 2026-12-02

### Fixed
- 非规范域 301 目标限定「同站点 + 同消费方（`app`）」：`SpaceDispatcher::canonicalTarget()` 跳过属于其它插件的空间。此前同一站点下官网（wisecms）与文档（wisedocs）共存时，文档域的 canonical 会把官网域名整体 301 到文档域（访问 `www.example.com` 被带到 `docs.example.com`）。
- `wise:url:space:doctor` 的 canonical 冲突告警按 `(site_id, app)` 分组，提示文案带上站点与插件；同一站点下不同插件各自持有规范域不再误报「一个站点有多个 canonical 空间」。
- 后台空间表单的规范域说明补充「只归一同一插件的其它域名，不会把同站点的其它插件域名跳到这里」。

## [1.0.4] - 2026-12-01

### Changed
- 空间保存告警口径调整：空间按请求从库解析、消费方插件通过 `onChange` 自行清缓存，修改域名或前缀后不再提示「必须清理路由缓存并重启 worker」，后台空间页脚文案同步更新；历史 URL / 别名 / 301 仍按旧 `(host, prefix)` 留存，需 `wise:url:rebuild` 重建。

## [1.0.3] - 2026-11-30

### Added
- 空间管理新增 `SpaceService::createWithWarnings()`：创建成功同时返回运维告警（如绑定域名后使用系统保留前缀）。
- URL 账本（history / current / alias / redirect）新增空间维度 `host`：迁移 `20261128000001`，
  唯一键扩为 `(site_id, host, prefix, url_path)`，同站点同前缀绑多个域名不再共享账本。
- 新增 `space.primary_host` 配置（留空时回落宿主 `app.app_host`）：主域名请求映射为空 host 参与匹配，`host` 为空的根空间只服务主域名。

### Changed
- 系统保留路径改为按是否绑定域名区分：未绑定域名时仍拒绝 `/admin` 等前缀；已绑定域名时仅告警（空间只在该域名下生效），便于独立后台域名 / 多站点部署。
- 空间表单与后台服务同步展示校验告警；前台调度与根入口处理随之更新。
- 解析瀑布改为「规则反解 → 历史 301」，被新实体回收的路径不再被旧 history 记录截胡；手工 301 支持外链目标（原样透传）。
- `TracksUrlAlias` 写入账本时按「请求空间 → 唯一空间」推导 `host`/`prefix`，`wise:url:rebuild` / `diagnose` / `cleanup` 支持 `--host`。
- 读取账本时「精确 host 优先、空 host 兜底」；旧库未执行 host 列迁移时自动降级，不会 500。
- 空 host 空间不再作为任意域名兜底：其它域名必须显式绑定 host 或通配 host 才能命中（与宿主 `HostGuard` 配套，未绑定域名的路径直接 403）。

### Fixed
- `activate()` / `rollback()` / `bindPrefix()` 不再把 `host=''` 兜底行当作本域名的绑定（避免 `--host` 切换改写主域名激活指针）。
- URL 前缀校验拒绝空段与结尾斜杠（`/a//b` 保存后曾导致该空间永远 404）。

## [1.0.2] - 2026-11-25

### Added
- 新增 URL 空间能力：按 `(host, prefix)` 隔离方案、规则、别名与 301，支持通配域名与根空间。
- 新增空间管理页面、CLI 迁移/校验/诊断命令，以及前台调度入口与根入口处理。

### Changed
- 生成器与解析器支持 `host` 参数；`host` 为空时保持旧行为。空间相关确认令牌需重新预演。
- `TracksUrlAlias` 不再声明模型事件钩子，宿主模型需自行实现两个钩子并调用对应同步方法。

### Fixed
- 修复带表前缀环境的迁移与诊断误报、301 站内绝对路径、多前缀路由名冲突等问题。

## [1.0.0] - 2024-01-01

- 首个版本：URL 方案/规则/别名/301 的生成与解析能力从 wisecms 上移为公共包。

[1.0.0]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.0

[1.0.2]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.2

[1.0.3]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.3

[1.0.4]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.4

[1.0.5]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.5

[1.0.6]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.6

[Unreleased]: https://github.com/hiwiseadmin/wise-url/compare/v1.0.7...HEAD
[1.0.7]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.7
