# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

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

[Unreleased]: https://github.com/hiwiseadmin/wise-url/compare/v1.0.2...HEAD
[1.0.2]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.2
