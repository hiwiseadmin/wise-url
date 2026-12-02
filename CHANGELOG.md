# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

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

[Unreleased]: https://github.com/hiwiseadmin/wise-url/compare/v1.0.5...HEAD
[1.0.5]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.5
