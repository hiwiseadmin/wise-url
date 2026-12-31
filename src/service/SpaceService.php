<?php

declare(strict_types=1);

namespace wise\url\service;

use think\facade\Db;
use wise\url\core\Preset;
use wise\url\core\Space;
use wise\url\core\SpaceResolver;
use wise\url\core\SpaceValidator;
use wise\url\core\UrlContext;
use wise\url\exception\UrlException;
use wise\url\storage\repository\SchemeRepository;
use wise\url\storage\repository\SpaceRepository;

/**
 * 空间服务（唯一写入入口）
 *
 * 负责空间 CRUD、冲突校验、按请求解析与上下文构造；
 * 规则、别名、301、方案切换不在本服务职责内（属于插件页）。
 */
class SpaceService
{
    /** @var callable|null 空间变更监听（消费方注册，用于清理自身缓存） */
    private $changeListener = null;

    /**
     * @var callable|null 空间配置守卫（消费方注册，返回「重复内容」类问题）
     *
     * 框架不知道「site_id = 插件内部哪个站点/项目」这类业务约定，无法判断两个不同
     * 前缀/域名的空间是否指向同一份内容；由消费方声明，与 onChange 同风格。
     */
    private $spaceGuard = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private SpaceRepository $spaces,
        private SchemeRepository $schemes,
        private Preset $presets,
        private array $config = [],
    ) {
    }

    /**
     * 注册空间变更监听：`fn(string $action, Space $space): void`
     *
     * 调用方（消费方插件）用它清理页面/URL 缓存；包本身不依赖任何插件。
     */
    public function onChange(callable $listener): void
    {
        $this->changeListener = $listener;
    }

    /**
     * 注册空间配置守卫：`fn(Space $candidate, Space[] $siblings): string[]`
     *
     * 返回的每条消息都是「重复内容」类问题，与框架规则同样由
     * `space.unique_content` 决定是提示还是拒绝。守卫自身异常一律忽略，
     * 不能因为消费方 bug 导致空间完全无法保存。
     */
    public function onValidate(callable $guard): void
    {
        $this->spaceGuard = $guard;
    }

    private function notifyChange(string $action, Space $space, string $operator = ''): void
    {
        if ($operator === '') {
            try {
                $operator = (string) (\think\facade\Session::get('admin_username') ?? '');
            } catch (\Throwable) {
                $operator = '';
            }
        }

        if ($operator !== '') {
            try {
                \wise\support\context\ContextualLogger::info('URL 空间变更', [
                    'action'   => $action,
                    'space_id' => $space->id,
                    'host'     => $space->host,
                    'prefix'   => $space->prefix,
                    'app'      => $space->app,
                    'operator' => $operator,
                ]);
            } catch (\Throwable) {
            }
        }

        if ($this->changeListener === null) {
            return;
        }

        try {
            ($this->changeListener)($action, $space);
        } catch (\Throwable) {
        }
    }

    /**
     * 获取空间列表
     *
     * @param int $siteId 站点 ID
     * @param string $app 应用名
     *
     * @return Space[]
     */
    public function list(int $siteId = 0, string $app = ''): array
    {
        return $this->spaces->list($siteId, $app);
    }

    public function get(int $id): ?Space
    {
        return $this->spaces->find($id);
    }

    /**
     * 插件页空间选择器数据
     *
     * @return array<int, array<string, mixed>>
     */
    public function options(int $siteId, string $app = ''): array
    {
        return array_map(static fn (Space $space): array => [
            'value'      => $space->id,
            'id'         => $space->id,
            'label'      => $space->label(),
            'host'       => $space->host,
            'prefix'     => $space->prefix,
            'site_id'    => $space->siteId,
            'app'        => $space->app,
            'scheme_id'  => $space->schemeId,
            'canonical'  => $space->canonical,
            'status'     => $space->status,
        ], $this->spaces->list($siteId, $app));
    }

    /**
     * 创建空间，并在同一事务内生成专属方案 + 写激活指针
     *
     * @param array<string, mixed> $payload
     */
    public function create(array $payload, string $operator = ''): Space
    {
        return $this->createWithWarnings($payload, $operator)['space'];
    }

    /**
     * 创建并返回运维告警
     *
     * 例：绑定域名后使用 /admin 等系统保留前缀只在该域名下生效，
     * 校验层放行但需提示"别和同域名的后台冲突"。
     *
     * @param array<string, mixed> $payload
     *
     * @return array{space: Space, warnings: array<int, string>}
     */
    public function createWithWarnings(array $payload, string $operator = ''): array
    {
        $candidate = $this->hydrate($payload);
        $result    = $this->inspect($candidate);

        if ($result['errors'] !== []) {
            $this->fail($result['errors']);
        }

        $warnings = $result['warnings'];

        $presetId = $this->resolvePresetId($payload);
        $preset   = $this->presets->get($presetId);
        if ($preset === null) {
            throw UrlException::code(
                UrlException::SCHEME_MISSING,
                sprintf('方案预设不存在：%s', $presetId),
                ['preset' => $presetId, 'app' => $candidate->app]
            );
        }

        $id = (int) Db::transaction(function () use ($candidate, $presetId, $preset): int {
            $spaceId = $this->spaces->create([
                'site_id'   => $candidate->siteId,
                'host'      => $candidate->host,
                'app'       => $candidate->app,
                'prefix'    => $candidate->prefix,
                'canonical' => $candidate->canonical,
                'status'    => $candidate->status,
            ]);

            $ctx      = $this->contextFor($candidate);
            $schemeId = $this->schemes->importPreset($ctx, $presetId, $preset);

            $this->spaces->update($spaceId, ['active_scheme_id' => $schemeId]);

            return $spaceId;
        });

        $space = $this->spaces->find($id);
        if ($space === null) {
            throw UrlException::code(UrlException::NOT_FOUND, '空间创建后读取失败', ['id' => $id]);
        }

        $this->notifyChange('created', $space, $operator);

        return [
            'space'    => $space,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function update(int $id, array $payload, string $operator = ''): Space
    {
        return $this->updateWithWarnings($id, $payload, $operator)['space'];
    }

    /**
     * 更新并返回运维警告（改 host/prefix 时提示历史 URL 口径）
     *
     * 空间按请求解析，消费方通过 onChange 清理自身缓存，因此不需要重启 worker。
     *
     * @param array<string, mixed> $payload
     *
     * @return array{space: Space, warnings: array<int, string>}
     */
    public function updateWithWarnings(int $id, array $payload, string $operator = ''): array
    {
        $current = $this->spaces->find($id);
        if ($current === null) {
            throw UrlException::code(UrlException::NOT_FOUND, '空间不存在', ['id' => $id]);
        }

        $candidate = $this->hydrate($payload, $current);
        $result    = $this->inspect($candidate);

        if ($result['errors'] !== []) {
            $this->fail($result['errors']);
        }

        $warnings = $result['warnings'];

        if ($candidate->app !== $current->app && $current->schemeId > 0) {
            throw UrlException::code(
                UrlException::SPACE_CONFLICT,
                '空间已绑定方案，不允许直接变更归属插件（请先处理已绑定方案）',
                ['id' => $id, 'from' => $current->app, 'to' => $candidate->app]
            );
        }

        if ($candidate->host !== $current->host || $candidate->prefix !== $current->prefix) {
            $warnings[] = '空间已保存：框架按请求读取空间，接入 onChange 的插件会自动清缓存，无需重启 worker';
            $warnings[] = '历史 URL / 别名 / 301 按旧的 (host, 前缀) 留存，不会随空间改写：'
                . '新前缀的当前索引请执行 `php think wise:url:rebuild --host=... --prefix=...` 重建，'
                . '已有链接要继续 301 需保留原空间';
        }

        $this->spaces->update($id, [
            'site_id'   => $candidate->siteId,
            'host'      => $candidate->host,
            'app'       => $candidate->app,
            'prefix'    => $candidate->prefix,
            'canonical' => $candidate->canonical,
            'status'    => $candidate->status,
        ]);

        $updated = $this->spaces->find($id) ?? $candidate;
        $this->notifyChange('updated', $updated, $operator);

        return [
            'space'    => $updated,
            'warnings' => $warnings,
        ];
    }

    /**
     * 删除空间（已绑定方案时需显式 force，避免误删正在服务的入口）
     */
    public function delete(int $id, bool $force = false, string $operator = ''): void
    {
        $space = $this->spaces->find($id);
        if ($space === null) {
            throw UrlException::code(UrlException::NOT_FOUND, '空间不存在', ['id' => $id]);
        }

        if ($space->schemeId > 0 && !$force) {
            throw UrlException::code(
                UrlException::SPACE_CONFLICT,
                '空间已绑定方案，确认删除请显式传 force=true',
                ['id' => $id, 'scheme_id' => $space->schemeId]
            );
        }

        $this->spaces->delete($id);
        $this->notifyChange('deleted', $space, $operator);
    }

    /**
     * 预检：不落库，返回 errors / warnings / duplicates
     *
     * @param array<string, mixed> $payload
     *
     * @return array{errors: array<int, string>, warnings: array<int, string>, duplicates: array<int, string>, space: array<string, mixed>}
     */
    public function check(array $payload): array
    {
        $candidate = $this->hydrate($payload);
        $result    = $this->inspect($candidate);

        return $result + ['space' => $candidate->toArray()];
    }

    /**
     * 校验 + 消费方守卫 + 按 `space.unique_content` 落地
     *
     * 三档：
     *   - off     ：重复内容问题忽略（仅保留结构性错误）
     *   - warn    ：降级为 warning（便于存量数据平滑过渡）
     *   - enforce ：并入 errors，直接拒绝保存（默认）
     *
     * @return array{errors: array<int, string>, warnings: array<int, string>, duplicates: array<int, string>}
     */
    private function inspect(Space $candidate): array
    {
        $result = SpaceValidator::validate(
            $candidate,
            $this->spaces->listByHost($candidate->host),
            $this->spaceConfig(),
            $this->spaces->list($candidate->siteId)
        );

        $duplicates = array_values(array_unique(array_merge(
            $result['duplicates'],
            $this->guardIssues($candidate)
        )));

        $mode     = (string) ($this->spaceConfig()['unique_content'] ?? 'enforce');
        $errors   = $result['errors'];
        $warnings = $result['warnings'];

        if ($mode === 'enforce') {
            $errors = array_merge($errors, $duplicates);
        } elseif ($mode !== 'off') {
            $warnings = array_merge($warnings, array_map(
                static fn (string $item): string => '[重复内容] ' . $item,
                $duplicates
            ));
        }

        return [
            'errors'     => array_values(array_unique($errors)),
            'warnings'   => array_values(array_unique($warnings)),
            'duplicates' => $duplicates,
        ];
    }

    /**
     * 消费方守卫返回的问题（守卫异常 / 返回非字符串一律丢弃）
     *
     * @return array<int, string>
     */
    private function guardIssues(Space $candidate): array
    {
        if ($this->spaceGuard === null) {
            return [];
        }

        try {
            $issues = ($this->spaceGuard)($candidate, $this->spaces->list($candidate->siteId));
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn ($item): string => trim((string) $item), (array) $issues),
            static fn (string $item): bool => $item !== ''
        ));
    }

    /**
     * 按请求解析空间
     *
     * primary_host 来自宿主 config/wise-url.php，通常取 app.app_host。
     * 主域名请求会被映射成空串，从而命中 host='' 的根空间；
     * 其它域名只认显式绑定的空间。
     */
    public function resolve(string $host, string $path, int $siteId = 0): ?Space
    {
        $primaryHost = (string) ($this->spaceConfig()['primary_host'] ?? '');
        if ($primaryHost === '' && function_exists('config')) {
            $primaryHost = (string) config('app.app_host', '');
        }

        return SpaceResolver::resolve(
            $host,
            $path,
            $this->spaces->list($siteId),
            $primaryHost
        );
    }

    /**
     * 构造该空间的生成/解析上下文
     */
    public function context(Space $space, string $base = ''): UrlContext
    {
        if ($base === '' && $space->host !== '') {
            $scheme = (string) ($this->spaceConfig()['scheme'] ?? 'https');
            $base   = $scheme . '://' . $space->host;
        }

        return UrlContext::make($space->app, $space->siteId, $space->prefix, $space->host, $base);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function hydrate(array $payload, ?Space $base = null): Space
    {
        return new Space(
            (int) ($payload['id'] ?? $base?->id ?? 0),
            (string) ($payload['host'] ?? $base?->host ?? ''),
            (string) ($payload['prefix'] ?? $base?->prefix ?? '/'),
            (int) ($payload['site_id'] ?? $base?->siteId ?? 0),
            (string) ($payload['app'] ?? $base?->app ?? ''),
            (int) ($payload['active_scheme_id'] ?? $payload['scheme_id'] ?? $base?->schemeId ?? 0),
            $this->toBool($payload['canonical'] ?? $base?->canonical ?? false),
            $this->toBool($payload['status'] ?? $base?->status ?? true),
        );
    }

    /**
     * 严格布尔归一：字符串 `'false'` / `'0'` / `'off'` 或 0 都视为 false，避免 `(bool)'false'` 为 true
     *
     * @param mixed $value
     */
    private function toBool($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }

        return (bool) $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolvePresetId(array $payload): string
    {
        $presetId = trim((string) ($payload['preset'] ?? ''));

        if ($presetId === '') {
            $presetId = (string) ($this->spaceConfig()['default_preset'] ?? 'system.html');
        }
        if ($presetId === '') {
            $presetId = 'system.html';
        }

        return $presetId;
    }

    private function contextFor(Space $space): UrlContext
    {
        return UrlContext::make($space->app, $space->siteId, $space->prefix, $space->host);
    }

    /**
     * @return array<string, mixed>
     */
    private function spaceConfig(): array
    {
        return (array) ($this->config['space'] ?? []);
    }

    /**
     * @param array<int, string> $errors
     */
    private function fail(array $errors): void
    {
        $first = (string) ($errors[0] ?? '空间配置不合法');

        throw UrlException::code(
            $this->errorCode($first),
            $first,
            ['errors' => $errors]
        );
    }

    private function errorCode(string $message): string
    {
        return match (true) {
            str_contains($message, '保留路径') => UrlException::PREFIX_RESERVED,
            str_contains($message, 'canonical') => UrlException::CANONICAL_REQUIRED,
            str_contains($message, '白名单'),
            str_contains($message, '通配'),
            str_contains($message, '域名格式') => UrlException::HOST_NOT_ALLOWED,
            str_contains($message, '根空间独占'),
            str_contains($message, '根目录已被') => UrlException::SPACE_CONFLICT,
            str_contains($message, '已被插件') => UrlException::SPACE_TAKEN,
            default => UrlException::SPACE_CONFLICT,
        };
    }
}
