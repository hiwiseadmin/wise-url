<?php
/**
 * wise-url 辅助函数
 *
 * 常驻运行时 boot 会重复 include，必须 function_exists 包裹。
 */

if (!function_exists('wise_url')) {
    /**
     * 生成绝对 URL（等价于 Url::to()）
     *
     * 用法示例：
     *   wise_url('content', $content);                             // https://example.com/article/news/hello.html
     *   wise_url('content', $content, 2);                          // 第 2 页（需 archive 规则）
     *   wise_url('category', ['catid' => 3, 'catdir' => 'news']);  // 数组实体亦可
     *
     * @param string $type   实体类型，如 `content` / `category` / `tag`
     * @param mixed  $entity 实体对象或数组，由对应 Provider 的 tokens() 取值
     * @param int    $page   页码，1 为首页（默认）
     *
     * @return string 绝对 URL；未配置站点基址时退化为相对路径
     */
    function wise_url(string $type, $entity, int $page = 1): string
    {
        return \wise\url\Url::to($type, $entity, $page);
    }
}

if (!function_exists('wise_url_path')) {
    /**
     * 生成相对路径（等价于 Url::path()）
     *
     * 用法示例：
     *   wise_url_path('content', $content);            // article/news/hello.html
     *   wise_url_path('content', $content, 2);         // 第 2 页路径
     *   wise_url_path('page', ['alias' => 'about']);   // 单页
     *
     * @param string $type   实体类型，如 `content` / `category` / `page`
     * @param mixed  $entity 实体对象或数组
     * @param int    $page   页码，1 为首页（默认）
     *
     * @return string 含前缀的相对路径，如 `article/news/hello.html`
     */
    function wise_url_path(string $type, $entity, int $page = 1): string
    {
        return \wise\url\Url::path($type, $entity, $page);
    }
}

if (!function_exists('wise_url_resolve')) {
    /**
     * 解析路径为实体（等价于 Url::resolve()）
     *
     * 用法示例：
     *   $r = wise_url_resolve('article/news/hello.html');
     *   // $r->type = 'content'; $r->id = 12; $r->status = 200
     *
     *   $r = wise_url_resolve('article/news/hello.html', 0, 'www.example.com');
     *   // 多域名站点必须传 host，否则可能命中其它域名的同名前缀空间
     *
     *   if ($r->isRedirect()) { return redirect($r->redirect, $r->status); }
     *
     * @param string $path   待解析路径，不含查询串与锚点
     * @param int    $siteId 站点 ID，0=默认站点
     * @param string $host   当前请求域名；多域名站点必须传入，空串=任意域名兜底
     *
     * @return \wise\url\http\ResolvedUrl|null 解析结果（含 type / id / page / status）
     */
    function wise_url_resolve(string $path, int $siteId = 0, string $host = ''): ?\wise\url\http\ResolvedUrl
    {
        return \wise\url\Url::resolve($path, $siteId, $host);
    }
}
