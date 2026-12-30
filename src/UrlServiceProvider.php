<?php

declare(strict_types=1);

namespace wise\url;

use think\Service;
use wise\support\traits\RegistersMigrations;
use wise\support\traits\ServiceTrait;
use wise\url\command\Backfill;
use wise\url\command\Check;
use wise\url\command\Cleanup;
use wise\url\command\Diagnose;
use wise\url\command\SpaceDoctor;
use wise\url\command\Preview;
use wise\url\command\Rebuild;
use wise\url\command\RedirectImport;
use wise\url\command\Rules;
use wise\url\command\SwitchScheme;
use wise\url\service\SpaceService;
use wise\url\storage\repository\AliasRepository;
use wise\url\storage\repository\RedirectRepository;
use wise\url\storage\repository\SchemeRepository;
use wise\url\storage\repository\SpaceRepository;

class UrlServiceProvider extends Service
{
    use ServiceTrait;
    use RegistersMigrations;

    public function register(): void
    {
        $config = $this->mergeConfig('wise-url');

        Url::boot($config);

        $this->app->bind(SchemeRepository::class, static fn () => Url::schemes());
        $this->app->bind(SpaceRepository::class, static fn () => Url::spaces());
        $this->app->bind(SpaceService::class, static fn () => Url::space());
        $this->app->bind(AliasRepository::class, static fn () => Url::aliases());
        $this->app->bind(RedirectRepository::class, static fn () => Url::redirects());

        $this->commands([
            Rebuild::class,
            Cleanup::class,
            Backfill::class,
            SwitchScheme::class,
            Preview::class,
            Rules::class,
            Check::class,
            Diagnose::class,
            SpaceDoctor::class,
            RedirectImport::class,
        ]);
    }

    public function boot(): void
    {
        $this->registerMigrations();

        if (defined('WISEADMIN')) {
            \wise\support\ExtPoint::register(\wise\support\ExtPoints::MENU_ITEM, 'wise-url', MenuProvider::class);
        }

        RouteRegistrar::register();
    }
}
