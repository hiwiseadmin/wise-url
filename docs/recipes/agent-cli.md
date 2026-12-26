# 配方：AI Agent 调用链

所有命令支持 `--json`，**永不交互提问**。Agent 只需解析 stdout 的一个 JSON 对象并读退出码。

## 命令表

| 命令 | 作用 | 副作用 |
|---|---|---|
| `wise:url:diagnose` | 诊断方案与账本规模 | 无 |
| `wise:url:rules` | 导出当前方案规则 | 无 |
| `wise:url:check` | 校验规则 | 无 |
| `wise:url:preview <target>` | 预演切换（只读，不导入 preset） | 无（需先用 switch 导入 preset） |
| `wise:url:switch <target>` | 执行切换（内部先预演取令牌） | 改激活指针；目标为 preset 时先导入 |
| `wise:url:rebuild` | 重建当前索引 | indexed 模式重写 current；其它模式清理旧索引后跳过 |
| `wise:url:backfill` | 快照/映射回填 history 或手工 301 | 默认 dry-run，`--apply` 才写 |
| `wise:url:cleanup` | 清理历史 | 默认 dry-run，`--apply` 才删 |
| `wise:url:space:doctor` | 空间诊断 | 无 |

`wise:url:switch --force` 仅限 CLI 非协程应急：跳过确认令牌，但仍校验规则、目标方案归属并写审计日志；HTTP/前端不接受 force 绕过。

## 通用参数

```bash
--app=wisecms       # 消费方标识（隔离键）
--site=0            # 站点
--prefix=/cms/      # URL 前缀
--host=             # 空间域名（留空=主域名/兜底空间；cleanup 留空=不限域名）
--json              # 机器可读输出
```

## 响应契约

```json
{
  "ok": true,
  "code": "URL_SWITCH_DONE",
  "message": "切换完成",
  "data": { "from_scheme_id": 3, "to_scheme_id": 4, "duration_ms": 26 }
}
```

| 退出码 | 含义 | Agent 应对 |
|---|---|---|
| `0` | 成功 | 继续 |
| `1` | 参数或环境错误（方案不存在、未迁移） | 修正参数后重试 |
| `2` | 校验失败（规则冲突、缺 token 等硬错误） | **不要重试**，读 `data.errors` 修正规则 |
| `3` | 需要人工确认 | 暂停，上报 |

## 典型链路

```bash
# 1. 先看现状：有没有规则冲突、账本多大
php think wise:url:diagnose --app=wisecms --prefix=/cms/ --json

# 2. 改规则前自检（单条）
php think wise:url:check --app=wisecms \
    --type=content --pattern="/article/{catdir}/{slug}.html" --json

# 3. 预演：拿影响面与令牌
php think wise:url:preview system.archive --app=wisecms --prefix=/cms/ --json

# 4. 执行切换（命令内部会先预演取令牌再切换）
php think wise:url:switch system.archive --app=wisecms --prefix=/cms/ --json

# 5. indexed 模式重建索引
php think wise:url:rebuild --app=wisecms --prefix=/cms/ --json

# 6. 历史清理（先 dry-run 看量，再 apply；--host 不传会清理全部域名空间）
php think wise:url:cleanup --app=wisecms --json
php think wise:url:cleanup --app=wisecms --host=www.example.com --apply --json
```

## 关键输出示例

### preview

```json
{
  "ok": true,
  "code": "URL_PREVIEW_READY",
  "message": "预演完成，可执行切换",
  "data": {
    "app": "wisecms",
    "prefix": "/cms/",
    "from_scheme_id": 3,
    "target_scheme_id": 4,
    "rule_diff": [
      { "type": "content", "variant": "detail",
        "from": "/article/{catdir}/{slug}.html",
        "to": "/archive/{year}/{month}/{id}.html" }
    ],
    "affected": 12034,
    "errors": [],
    "warnings": [],
    "can_switch": true,
    "confirm_token": "MTc5...",
    "expires_at": 1793948133
  }
}
```

### switch（规则不合法时）

```json
{
  "ok": false,
  "code": "URL_RULE_INVALID",
  "message": "规则校验未通过，无法切换",
  "data": {
    "errors": ["规则形状冲突：[category/list] ... 与 [tag/list] ... 可能匹配同一路径"],
    "can_switch": false
  }
}
```

### check（未知占位符）

```json
{
  "ok": false,
  "code": "URL_RULE_INVALID",
  "data": { "valid": false, "errors": ["[content/detail] 未知占位符 {unknown}：/{unknown}/{id}.html"] }
}
```

## Agent 注意事项

| # | 事项 |
|---|---|
| 1 | **不要并行切换**同一 `(app, site, prefix)`，服务端有行锁，但排队会拖长响应 |
| 2 | `preview` 的 token 绑定上下文 + 目标 + 10 分钟，不能跨上下文复用 |
| 3 | 退出码 `2` 表示规则问题，**重试无用**，必须改规则 |
| 4 | `switch` 内部已自动预演；只想看影响面时用 `preview` 或加 `--dry-run` |
| 5 | `rebuild` 是可重复执行的安全操作（只重写派生表） |
| 6 | `cleanup` 默认 dry-run；`--apply` 前先看 `candidates` 数量 |
| 7 | 所有命令 stdout 只有一行 JSON，日志走 stderr，可直接 `| jq` |
| 8 | 目标用 preset id（`system.html`）时会复用已导入方案，不会重复创建 |

## 与 HTTP 的关系

CLI 与 HTTP 控制器**走同一套服务层与校验**，两条路径行为一致：

```
CLI ─┐
     ├─→ SchemeService → Repository → DB
HTTP ┘
```

因此 Agent 在无 HTTP 环境（CI、运维机）也能完成全部操作。
