<?php

namespace Zhylon\ZhylonIdService;

use Illuminate\Support\ServiceProvider;
use Zhylon\ZhylonIdService\Services\ZhylonIdManager;
use Zhylon\ZhylonIdService\Contracts\ZhylonIdGithubContract;
use Zhylon\ZhylonIdService\Contracts\ZhylonIdServiceContract;
use Zhylon\ZhylonIdService\Contracts\ZhylonIdRegistrationContract;
use Zhylon\ZhylonIdService\Contracts\ZhylonIdOrganizationsContract;
use Zhylon\ZhylonIdService\Console\Commands\SyncWithZhylonIdCommand;
use Zhylon\ZhylonIdService\Console\Commands\PushVerificationsCommand;

class ZhylonIdServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/zhylonid-service.php', 'zhylonid-service');

        $this->app->singleton(ZhylonIdServiceContract::class, ZhylonIdManager::class);
        $this->app->alias(ZhylonIdServiceContract::class, 'zhylonid-service');

        // Same instance: the manager implements all contracts (one token cache, one config).
        $this->app->alias(ZhylonIdServiceContract::class, ZhylonIdOrganizationsContract::class);
        $this->app->alias(ZhylonIdServiceContract::class, ZhylonIdGithubContract::class);
        $this->app->alias(ZhylonIdServiceContract::class, ZhylonIdRegistrationContract::class);
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/zhylonid-service.php' => config_path('zhylonid-service.php'),
        ], 'zhylonid-service-config');

        $this->commands([
            SyncWithZhylonIdCommand::class,
            PushVerificationsCommand::class,
        ]);
    }
}
