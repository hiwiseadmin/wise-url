# 配方：控制器（对齐 url-api.js 端点）

包不提供控制器。下面是消费方自建的完整示例，路径与 `public/js/url-api.js` 的默认 `base` 一致。

```php
<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\admin\controller\BaseController;
use think\Response;
use wise\url\core\UrlContext;
use wise\url\exception\UrlException;
use wise\url\Url;

class UrlController extends BaseController
{
    /**
     * 统一把请求参数收敛为上下文
     */
    private function ctx(): UrlContext
    {
        return UrlContext::make(
            (string) $this->request->param('app', ''),
            (int) $this->request->param('site_id', 0),
            (string) $this->request->param('prefix', '/'),
            (string) $this->request->param('host', '')
        );
    }

    /**
     * 统一成功响应：{ok, code, message, data}
     */
    private function ok(string $code, string $message, array $data = []): Response
    {
        return json(['ok' => true, 'code' => $code, 'message' => $message, 'data' => $data]);
    }

    /**
     * 统一失败响应：业务码 → HTTP 状态的映射由这里决定
     */
    private function fail(UrlException $e, int $status = 409): Response
    {
        return json($e->toArray(), $status);
    }

    // ── GET /preview ─────────────────────────────────────

    public function preview(): Response
    {
        $ctx      = $this->ctx();
        $type     = (string) $this->request->param('type', '');
        $id       = (int) $this->request->param('id', 0);
        $provider = Url::registry()->get($type);

        if ($provider === null || $id <= 0) {
            return json(['ok' => false, 'code' => 'URL_NOT_FOUND', 'message' => '实体不存在', 'data' => []], 404);
        }

        $entity = $provider->find($id);
        if ($entity === null) {
            return json(['ok' => false, 'code' => 'URL_NOT_FOUND', 'message' => '实体不存在', 'data' => []], 404);
        }

        $path = Url::pathFor($ctx, $type, $entity);

        return $this->ok('URL_PREVIEW_OK', '', [
            'path'   => $path,
            'url'    => $this->request->domain() . '/' . ltrim($path, '/'),
            'status' => 200,
        ]);
    }

    // ── GET /presets ─────────────────────────────────────

    public function presets(): Response
    {
        return $this->ok('URL_PRESETS', '', ['items' => array_values(Url::scheme()->presets())]);
    }

    // ── GET /rules ───────────────────────────────────────

    public function rules(): Response
    {
        $ctx    = $this->ctx();
        $scheme = (int) $this->request->param('scheme_id', 0) > 0
            ? Url::schemes()->findForContext($ctx, (int) $this->request->param('scheme_id'))
            : Url::scheme()->active($ctx);

        if ($scheme === null) {
            return json(['ok' => false, 'code' => 'URL_SCHEME_MISSING', 'message' => '没有生效方案', 'data' => []], 404);
        }

        return $this->ok('URL_RULES', '', [
            'scheme_id' => $scheme->id,
            'mode'      => $scheme->mode,
            'suffix'    => $scheme->suffix,
            'rules'     => $scheme->rules,
        ]);
    }

    // ── POST /rule/check ─────────────────────────────────

    public function checkRule(): Response
    {
        $ctx     = $this->ctx();
        $type    = (string) $this->request->param('type', 'content');
        $pattern = (string) $this->request->param('pattern', '');

        $result = Url::scheme()->validateRules($ctx, [$type => $pattern]);
        $valid  = $result['errors'] === [];

        return json([
            'ok'      => $valid,
            'code'    => $valid ? 'URL_RULE_VALID' : 'URL_RULE_INVALID',
            'message' => $valid ? '规则可用' : '规则未通过校验',
            'data'    => ['valid' => $valid] + $result,
        ], $valid ? 200 : 409);
    }

    // ── POST /scheme/rules ───────────────────────────────

    public function saveRules(): Response
    {
        $ctx      = $this->ctx();
        $schemeId = (int) $this->request->param('scheme_id', 0);
        $rules    = (array) $this->request->param('rules', []);

        try {
            Url::scheme()->updateRules($ctx, $schemeId, $rules);

            return $this->ok('URL_RULES_SAVED', '规则已保存');
        } catch (UrlException $e) {
            return $this->fail($e);
        }
    }

    // ── POST /scheme/preview ─────────────────────────────

    public function previewSwitch(): Response
    {
        $ctx    = $this->ctx();
        $target = (int) $this->request->param('target_scheme_id', 0);

        try {
            $report = Url::scheme()->previewSwitch($ctx, $target);

            return json([
                'ok'      => $report->canSwitch(),
                'code'    => $report->canSwitch() ? 'URL_PREVIEW_READY' : 'URL_RULE_INVALID',
                'message' => $report->canSwitch() ? '可以切换' : '规则校验未通过',
                'data'    => $report->toArray(),
            ], $report->canSwitch() ? 200 : 409);
        } catch (UrlException $e) {
            return $this->fail($e);
        }
    }

    // ── POST /scheme/switch ──────────────────────────────

    public function switchScheme(): Response
    {
        $ctx    = $this->ctx();
        $target = (int) $this->request->param('target_scheme_id', 0);
        $token  = (string) $this->request->param('token', '');

        try {
            // HTTP 路径不可跳过确认令牌；force 只允许 CLI 非协程应急使用
            $result = Url::scheme()->switchScheme($ctx, $target, $token);

            return $this->ok($result->code, '切换完成', [
                'from_scheme_id' => $result->fromSchemeId,
                'to_scheme_id'   => $result->toSchemeId,
                'duration_ms'    => $result->durationMs,
            ]);
        } catch (UrlException $e) {
            return $this->fail($e);
        }
    }

    // ── POST /scheme/rollback ────────────────────────────

    public function rollback(): Response
    {
        try {
            $result = Url::scheme()->rollback($this->ctx());

            return $this->ok($result->code, '已回滚', [
                'from_scheme_id' => $result->fromSchemeId,
                'to_scheme_id'   => $result->toSchemeId,
                'duration_ms'    => $result->durationMs,
            ]);
        } catch (UrlException $e) {
            return $this->fail($e);
        }
    }

    // ── POST /alias ──────────────────────────────────────

    public function alias(): Response
    {
        $ctx  = $this->ctx();
        $type = (string) $this->request->param('type', '');
        $id   = (int) $this->request->param('id', 0);
        $path = (string) $this->request->param('path', '');

        if ($type === '' || $id <= 0 || $path === '') {
            return json(['ok' => false, 'code' => 'URL_RULE_INVALID', 'message' => '参数不完整', 'data' => []], 400);
        }

        $repo = Url::aliases();
        $old  = $repo->aliasPath($ctx->siteId, $ctx->prefix, $type, $id, $ctx->host);

        // 旧别名先入历史，改别名后旧链自动 301
        if ($old !== null && $old !== $path) {
            $repo->pushHistory($ctx->siteId, $ctx->prefix, $type, $id, $old, 1, false, $ctx->host);
        }

        $repo->saveAlias($ctx->siteId, $ctx->prefix, $type, $id, $path, $ctx->host);

        return $this->ok('URL_ALIAS_SAVED', '别名已保存', ['path' => $path]);
    }
}
```

## 路由

```php
// route/app.php（admin 应用内，相对前缀）
Route::group('admin/url', function () {
    Route::get('preview', 'app\admin\controller\UrlController@preview');
    Route::get('presets', 'app\admin\controller\UrlController@presets');
    Route::get('rules', 'app\admin\controller\UrlController@rules');

    Route::post('rule/check', 'app\admin\controller\UrlController@checkRule');
    Route::post('scheme/rules', 'app\admin\controller\UrlController@saveRules');
    Route::post('scheme/preview', 'app\admin\controller\UrlController@previewSwitch');
    Route::post('scheme/switch', 'app\admin\controller\UrlController@switchScheme');
    Route::post('scheme/rollback', 'app\admin\controller\UrlController@rollback');
    Route::post('alias', 'app\admin\controller\UrlController@alias');
});
```

## 权限

| 路径 | 建议权限点 |
|---|---|
| `preview` / `presets` / `rules` | `url.view` |
| `rule/check` / `scheme/rules` | `url.scheme.edit` |
| `scheme/preview` | `url.scheme.edit` |
| `scheme/switch` | **`url.scheme.switch`**（高危，单独授予） |
| `scheme/rollback` | `url.scheme.switch` |
| `alias` | `url.alias.edit` |

## 要点

- 控制器**只做参数收敛与错误映射**，不写业务判断
- `UrlException` 的 `code` 直接透出，前端按 code 决定提示
- 切换类接口一律 POST，避免被预取触发
