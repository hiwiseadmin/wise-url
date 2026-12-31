# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.10] - 2026-12-31

### 新增
- 虚拟根目录根文件能力：`Url::rootDir($app, $relative|callable)` 注册插件虚拟根目录（默认约定 `root`，只接受插件内相对子目录）、`Url::rootDirFor()` / `Url::rootDirInspect()` 解析与诊断、`Url::DEFAULT_ROOT_DIR`；新增 `RootContext`（空间 / 插件路由入口上下文）、`RootFile`（miss / hit / denied / too_large 状态）与 `RootFileLocator`（文件名与扩展名校验、目录边界与文件大小判定）；`Url::reset()` 同步清理已注册根目录。
- `config/wise-url.php` 新增 `root_file` 配置：`extensions`（扩展名 => Content-Type 白名单，默认不含 svg）、`max_size`（默认 10 MiB，0 为不限制）、`cache_control`（按扩展名覆盖，`*` 为默认值）。
- `HandlerRegistry::entryPaths()` 返回已注册入口路径清单（普通 + 精确入口），供诊断命令检查 `public/` 根物理文件是否遮蔽空间入口。

### 变更
- `wise:url:space:doctor` 新增虚拟根目录与根文件诊断：提示 `public/` 根遗留 `sitemap*.xml` 实体文件、`public/` 根物理文件遮蔽空间入口或虚拟根文件、插件虚拟根目录配置非法 / 缺失 / 越界 / 不可读，以及根文件覆盖同名空间入口；框架侧 `SpaceDispatch` 与 `/plugin/{ident}/<file>` 入口按上述配置输出根文件。

## [1.0.9] - 2026-12-30

### 新增
- 规则引擎 2.0：`ws_wise_url_rule` 增量扩展富规则列（`name` / `kind` / `regex` / `constraints` / `target` / `status_code` / `keep_query` / `generate` / `stop`）与 `archived` 归档列，新增迁移 `20261229120000_extend_wise_url_rule_columns.php`、`20261229180000_add_archived_to_wise_url_rule.php`（幂等，已有列 / 索引跳过）；旧 1.0 规则默认值保持不变。
- 规则 `kind` 三种形态：`entity`（默认，解析到实体）/ `handler`（直接交处理器并透传捕获 token）/ `redirect`（3xx 跳转）；新增 `Rule` / `RuleNormalizer` / `RuleRegex` / `RedirectTarget`，规则定义支持 1.0 字符串映射与 2.0 规则数组列表混用。
- 规则排序与生成控制：解析按 `priority DESC → 字面量权重 DESC → token 数 ASC → id ASC` 依次尝试；`stop` 控制实体未命中时终止（404）或继续下一条；`generate` 控制是否参与链接生成（`redirect` / `handler` 强制为 0），同类型 / 变体取优先级最高且可渲染者；第 1 页优先非 `archive` 规则（无则回落 `archive`），第 N 页只用 `archive` 规则。
- 规则级整路径正则 `regex`（完整 PCRE，须 `^...$` 锚定，长度上限 `rule.regex_max_length`；命名组须为已注册 token，与 `pattern` 并存时命名组需覆盖模板 token）与逐 token 约束 `constraints`（捕获后校验，不拼进主正则）。
- `redirect` 规则：支持 `301/302/303/307/308`、站内路径（`/...`，不支持协议相对 `//`）与 `http(s)://` 外链、`keep_query`（目标无查询串时携带原请求查询串）、`{token}` 渲染（段内 rawurlencode，`catdir` 保留分段编码）；保存期与运行期均拒绝控制字符 / 反斜杠 / 自环目标。
- 自定义 token：`Url::token($name, $regex)`、`config/wise-url.php` 的 `tokens` 与预设 `tokens` 声明；token 名限 `a-z` 与下划线、不可与内置重名、重复注册同正则幂等；`Token` 新增 `register()` / `registerMany()` / `custom()` / `reset()` / `constraintRegex()` / `matchesConstraint()`。
- 同段多 token 规则放宽：仅当相邻 token 之间无字面量分隔符，或分隔符可被任一侧 token 字符类（含 `constraints` 收窄后的字符类）吞掉时判冲突（`{catid}-{id}` 可放行，`{catdir}-{id}` 需约束 `catdir`）。
- 单条规则读写与排序：`SchemeService::addRule()` / `updateRule()` / `deleteRule()` / `reorderRules()` 与 `SchemeRepository` 对应实现（事务内递增方案版本；重排支持有序 ID 列表或 `{ruleId: priority}` 映射，按列表重排须包含方案下全部规则；至少保留一条启用规则、不能删最后一条）；`Scheme::toArray()` 同时输出 1.0 兼容 `rules` 与 2.0 `rule_list`。
- URL 测试与匹配轨迹：`Url::testUrl()` / `SchemeService::testUrl()` / `traceUrl()` 返回解析结果与逐条候选规则轨迹（`pattern_miss` / `regex_miss` / `constraint_miss` / `provider_miss` / `stop` / `self_loop` / `redirect` / `handler` / `matched` 等）；`wise:url:check` 新增 `--url=` / `--query=` / `--trace`，`--file` 同时支持 1.0 映射与 2.0 规则数组，`--json` 增加 `details`。
- `wise:url:rules --json` 的 `rules` 改为 2.0 有序富规则列表（含 `kind` / `priority` / `target`），保留 1.0 兼容 `rule_map`；文本输出展示 `kind`、`priority`、`pattern|regex` 与跳转目标。
- 新增 `wise:url:redirect:import`：把手工 301（`ws_wise_url_redirect`）导入为方案 `kind=redirect` 规则，默认 dry-run，`--apply` 写入，支持 `--scheme=` / `--json`；停用行跳过、非法行逐条报错不中断。
- 新增内置预设 `system.clean`（无前缀方案：内容 / 单页 / 栏目去前缀，tag 保持）与 `system.flex`（2.0 示例：自定义 token `{code}`、短链 redirect、`constraints`、`priority`），内置预设增至 5 套；预设 `tokens` 仅在 `Scheme::fromPreset()` 解析该预设时登记，避免未使用预设与宿主同名 token 冲突。
- `Url::resolve()` 新增 `$query` 与 `$trace` 回调参数；`Url::entry()` 新增 `$exact` 精确入口（`HandlerRegistry` 区分前缀入口与精确入口，如 `tag` 只命中 `/tag`）；`ResolvedUrl` 增加 `kind` / `tokens` 与 `handler()` 构造；`Url::reset()` 同步清理自定义 token。
- 新增配置项 `tokens`、`rule.regex_max_length`（默认 `255`）、`shape.overlap_policy`（`warn` / `error` / `off`，默认 `warn`）。

### 变更
- 规则校验增强（`validateRules()` 兼容 1.0 / 2.0 并返回 `errors` / `warnings` / `details`）：模板长度与 `|` 禁用、第 1 页模板不得含 `{page}`、未知 token、同段歧义、前缀重复；`regex` 合法性与锚定、命名组 token、命名组覆盖模板 token；`constraints` 合法性与 token 覆盖；redirect 目标校验（长度 / 控制字符 / 反斜杠 / 协议 / 未知 token / 模板外 token / 自环）；模板渲染→反解往返校验；同优先级重复模板报错、同模板低优先级被遮蔽告警；形状交叠按 `shape.overlap_policy` 降级为告警 / 拒绝 / 关闭；含自定义 token 或 `regex` 的规则跳过静态形状互判并告警；停用规则不参与校验。
- `ws_wise_url_rule.status` 只表达规则启停（后台可恢复），`replaceRules()` 覆盖方案时把旧行标记 `archived=1` 而非 `status=0`；读取与运行期只加载 `archived=0` 的行（含 `status=0` 供后台恢复）。
- `Dispatcher::activeRuleTypes()` 纳入 `handler` 与仅 `regex` 的实体规则类型，`redirect` 规则不参与「空间已 Provider 化」判定；解析时先匹配（`regex` 优先于 `pattern`）再校验 `constraints` 再按 `kind` 分派。
- `Generator` 生成链接改为遍历方案有序规则按优先级取可渲染者；必填 token（含 `catdir`）为空视为不可渲染；`paginationPath()` 同样按规则列表选择可渲染的 `archive` 规则。
- `Scheme::fromRows()` 跳过归档行与空规则；1.0 兼容映射 `rules` 仅保留启用实体规则（同类型 / 变体优先 `generate=1` 且高优先级）；`Scheme` 构造时按规则排序语义规范化 `ruleList`。
- `config/wise-url.php` 的 `fallback` 默认值改为空数组（不再硬编码 wisecms 路由），由各消费方在宿主配置中声明自身传输层兜底地址。
- 补充规则引擎 2.0 单测：`CompilerTest` / `DispatcherTest` / `GeneratorBaseTest` / `HandlerRegistryTest` / `PresetTest` / `RedirectTargetTest` / `SchemeRepositoryTest` / `SchemeServiceRuleTest` / `ShapeTest` / `TemplateTest` / `TokenTest`。

### 修复
- 修复 `SchemeRepository::find()` 只加载 `status=1` 规则导致停用规则无法在后台恢复：改为按 `archived=0` 加载（含停用行）；旧库尚未执行 `archived` 迁移时自动退回不带归档过滤的查询，避免整个方案读取失败、全站链接静默退化为查询串。
- 修复 `replaceRules()` 覆盖方案把旧规则置 `status=0` 与用户主动停用混在一起的问题：归档改用独立 `archived` 列。
- 修复 `handler` 规则或仅 `regex` 实体规则的空间被误判为未 Provider 化、整段走 fallback 的问题（`activeRuleTypes()` 补齐类型）。
- 修复自定义 token 正则含 `#` 时编译与形状分析被正则定界符截断的问题（`Compiler` / `Shape` / `Token` 统一转义）。
- 修复 `SpaceDispatcher` 调度未透传查询串导致 `keep_query` 的 redirect 规则拿不到原查询串；`HandlerRegistry` 最长匹配在精确入口与同长度前缀入口并存时顺序不确定的问题。
- 修复后台 URL 空间表单：站点 ID 输入允许 `0`（全局空间）；保存 / 删除失败优先展示后端返回的具体原因，错误码文案仅作兜底。

## [1.0.8] - 2026-12-26

### 安全修复
- 方案切换护栏加固：`switchScheme()` 始终校验目标方案归属与规则合法性；`force` 仅在 CLI 非协程应急时跳过确认令牌（仍校验规则/归属并写审计日志），HTTP/Web 传入 force 会被忽略；`SchemeRepository::activate()/rollback()` 增加目标方案 `app` 归属校验。
- `SchemeService::runtimeSecret()`（确认令牌密钥文件）改用独占创建 + 失败回读，避免并发首写产生不同密钥，权限收紧为 0600。

### 新增
- `wise-url.enabled` 总开关在包内核生效：`false` 时生成回落查询串兜底形态（不查方案），分发返回未命中。
- 方案运行模式落地：`stateless` 只做规则生成/正则反解（不读写账本与手工 301）；`tracked` 读写 alias/history 与手工 301；`indexed` 额外读写 current（`wise:url:rebuild` 仅 indexed 写入）；顶层 `mode` 作为方案未显式声明 mode 时的默认值，`importPreset()` 拒绝非法/空规则。

### 变更
- `Url::extend()` / `Url::handler()` / `HandlerRegistry` 增加 `app` 维度，provider 与 handler 按 `(app, type)` 隔离，同名类型不再跨插件互相覆盖；全局注册（`app=''`）仍兼容旧调用。
- `url-api.js` / `url-preview.js` 全量透传 `host`，默认读取页面 `<meta name="csrf-token">` 注入 `X-CSRF-TOKEN`；`switchScheme()` 移除 `force` 字段。
- `wise:url:rebuild` JSON 增加 `mode/skipped` 字段；`SpaceService` 禁止直接变更已绑定方案空间的归属插件；`MenuProvider` 在后台入口关闭时不再声明菜单；`Diagnose` 统计按 `site_id` 过滤。
- 移除未使用的 `web.groups.front` 配置；`config/wise-url.php` 补齐 `site_base` / `space.primary_host` / `space.unique_content` / `legacy` 等配置项。

### 修复
- 修复 wisecms 与 wisedocs 各自注册 `type=category` 的 provider 时后者顶掉前者，导致 wisecms 栏目 URL `catdir` 为空、回落成查询串的问题。
- `TracksUrlAlias` 写入 history 后自动清理旧 current；删除从未改名的实体时补 orphan 墓碑并清理 current，旧链按契约返回 410。
- `RedirectRepository::match()` 同优先级下精确 host 优先于空 host 兜底行；未添加 `host` 列的历史库不再因排序引用不存在的列而失败。
- `AliasRepository::saveCurrent()` 返回实际写入结果，`Rebuild` 仅统计成功写入；`BackfillPlan` 判定顺序调整为 unchanged → conflict → gone → redirect，实体已删但旧路径被新实体占用时不再写 orphan 墓碑。
- `Check` 命令对 `--file` 不存在/JSON 损坏给出明确错误；`SpaceDoctor` 前缀正则与 `SpaceValidator` 对齐，`primary_host` 判空回落 `app.app_host`；`wise:url:cleanup` 输出清理范围。
- 迁移 down 改为先恢复旧唯一索引成功后再删新索引与 host 列，避免不可逆丢失 host 维度；`LICENSE` 抬头修正为 `wise-url (wiseadmin/wise-url)`。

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

[1.0.7]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.7

[1.0.8]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.8

[1.0.9]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.9

[Unreleased]: https://github.com/hiwiseadmin/wise-url/compare/v1.0.10...HEAD
[1.0.10]: https://github.com/hiwiseadmin/wise-url/releases/tag/v1.0.10
